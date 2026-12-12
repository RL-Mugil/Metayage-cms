<?php

namespace App\Providers;

use App\Models\Client;
use App\Models\ComplianceItem;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\IpRecord;
use App\Models\Project;
use App\Models\Reminder;
use App\Models\Task;
use App\Models\User;
use App\Observers\UserObserver;
use App\Policies\ClientPolicy;
use App\Policies\ComplianceItemPolicy;
use App\Policies\EmployeePolicy;
use App\Policies\InvoicePolicy;
use App\Policies\IpRecordPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\ReminderPolicy;
use App\Policies\TaskPolicy;
use App\Support\FirmContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(FirmContext::class, fn () => new FirmContext());
    }

    public function boot(): void
    {
        User::observe(UserObserver::class);

        // When a scheduled command finishes successfully, whatever it had been failing with is over (this is what lets
        // the system send a "recovered" email for a problem that was in the morning report).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\ScheduledTaskFinished::class, function (\Illuminate\Console\Events\ScheduledTaskFinished $event): void {
            if (($event->task->exitCode ?? 1) === 0 && is_string($event->task->command) && preg_match("~'artisan' ([^\s']+)~", $event->task->command, $m)) {
                $this->app->make(\App\Services\OpsIncidentService::class)->commandSucceeded($m[1]);
            }
        });

        // A queue job that exhausts its retries is recorded as a problem for the morning report (it sends no email itself).
        if ($this->app->environment('production')) {
            \Illuminate\Support\Facades\Queue::failing(function (\Illuminate\Queue\Events\JobFailed $event): void {
                $this->app->make(\App\Services\OpsAlertService::class)->alert(
                    'Queue job failed: '.$event->job->resolveName(),
                    $event->exception->getMessage().PHP_EOL.PHP_EOL."Connection: {$event->connectionName}, queue: ".$event->job->getQueue(),
                    'job|'.$event->job->resolveName(),
                    60,
                );
            });
        }

        // Never emit http:// asset/route URLs in production, even if a proxy hides the TLS hop.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Per-IP cap on the public enquiry form, on top of the route's burst limit.
        RateLimiter::for('public-contact', fn (Request $request) => Limit::perHour(10)->by($request->ip()));

        // The AI Assistant: staff 20 questions a minute and 300 a day; client logins 10 and 100. Over the limit the
        // answer says how many seconds to wait (the chat shows a countdown).
        RateLimiter::for('ai', function (Request $request) {
            $user = $request->user();
            $client = $user?->isClientRole() ?? false;
            $reply = fn (Request $r, array $headers) => response()->json([
                'message' => 'You have asked a lot of questions. Please wait a moment.',
                'retry_after' => (int) ($headers['Retry-After'] ?? 60),
            ], 429, $headers);

            return [
                Limit::perMinute($client ? 10 : 20)->by('ai-m:'.($user?->id ?? $request->ip()))->response($reply),
                Limit::perDay($client ? 100 : 300)->by('ai-d:'.($user?->id ?? $request->ip()))->response($reply),
            ];
        });
        // Report files are expensive to render, but finance users must not be blocked by
        // the old one-size-fits-all 15/minute cap. Keep the key per authenticated user so
        // one busy office IP cannot consume another person's report allowance.
        RateLimiter::for('report-download', function (Request $request) {
            $user = $request->user();
            $limit = match ($user?->role) {
                'super_admin' => 60,
                'client_admin' => 45,
                'partner', 'finance' => 30,
                'client', 'client_finance' => 20,
                default => 20,
            };
            $key = 'report-download:'.($user?->id ?? $request->ip());
            $reply = fn (Request $r, array $headers) => response()->json([
                'message' => 'Report download limit reached. Please wait before trying again.',
                'retry_after' => (int) ($headers['Retry-After'] ?? 60),
            ], 429, $headers);

            return Limit::perMinute($limit)->by($key)->response($reply);
        });
        // Named limiters keep Zoho action limits separate from the general API counter.
        RateLimiter::for('zoho-refresh', fn (Request $request) => Limit::perMinute(10)->by($request->user()->id));
        RateLimiter::for('zoho-full-sync', fn (Request $request) => Limit::perHour(1)->by($request->user()->id));
        RateLimiter::for('integration-test', fn (Request $request) => Limit::perMinute(5)->by($request->user()->id));
        RateLimiter::for('zoho-read', fn (Request $request) => Limit::perMinute(30)->by($request->user()->id));
        RateLimiter::for('zoho-write', fn (Request $request) => Limit::perMinute(5)->by($request->user()->id));
        // The CSV import has its own counter: a plain throttle:10,1 shares one per-user counter with every other API call, so ordinary page traffic used it up.
        RateLimiter::for('zoho-export', fn (Request $request) => Limit::perMinute(10)->by('zoho-export|'.$request->user()->id));

        Gate::policy(Client::class,   ClientPolicy::class);
        Gate::policy(ComplianceItem::class, ComplianceItemPolicy::class);
        Gate::policy(Project::class,  ProjectPolicy::class);
        Gate::policy(Task::class,     TaskPolicy::class);
        Gate::policy(Invoice::class,  InvoicePolicy::class);
        Gate::policy(\App\Models\ZohoInvoice::class, \App\Policies\ZohoInvoicePolicy::class);
        Gate::policy(\App\Models\ZohoQuoteExport::class, \App\Policies\ZohoQuoteExportPolicy::class);
        Gate::policy(IpRecord::class, IpRecordPolicy::class);
        Gate::policy(Reminder::class, ReminderPolicy::class);
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(\App\Models\Inventor::class, \App\Policies\InventorPolicy::class);

        // Zoho Books → the portal's Indian Patents (UIN) register, the single source of truth:
        // every time the mirror saves a record (5-minute poll, nightly sync, manual link) or a
        // record's detail (line items) arrives, the register row is created or refreshed.
        $importZoho = function (\App\Models\ZohoInvoice $record): void {
            \Illuminate\Support\Facades\DB::afterCommit(fn () => rescue(
                fn () => app(\App\Services\ZohoRegisterImporter::class)->import($record->fresh() ?? \App\Models\ZohoInvoice::withTrashed()->find($record->id) ?? $record),
                null, true
            ));
        };
        \App\Models\ZohoInvoice::saved($importZoho);

        // TDS lines feed the TDS tracker (Form 26AS / 16A); a deleted line's tracker row goes with it (FK cascade).
        \App\Models\RegisterPayment::saved(function (\App\Models\RegisterPayment $p): void {
            if ($p->kind === \App\Models\RegisterPayment::TDS || $p->wasChanged('kind')) {
                rescue(fn () => app(\App\Services\TdsTracker::class)->syncPayment($p), null, true);
            }
            // The client is told a payment was received (recent ones only, so an import of old records stays quiet).
            if ($p->wasRecentlyCreated && $p->kind === \App\Models\RegisterPayment::CASH && $p->payment_date && $p->payment_date->gte(now()->subDays(7)->startOfDay())) {
                $invoice = $p->invoice;
                \App\Services\ClientNotifier::push($p->client_id ?: $invoice?->client_id, 'payment', 'Payment received',
                    'We received ₹'.number_format((float) $p->amount_bcy, 2).($invoice?->invoice_uin ? " against {$invoice->invoice_uin}" : '').'. Thank you.',
                    '/financial', ['payment_id' => $p->id]);
            }
        });
        // A new invoice raised for the client (recent ones only).
        \App\Models\PatentInvoiceIn::created(function (\App\Models\PatentInvoiceIn $doc): void {
            if ($doc->type === 'invoice' && $doc->client_id && ! in_array($doc->status, ['Draft', 'Cancelled'], true)
                && $doc->invoice_date && $doc->invoice_date->gte(now()->subDays(7)->startOfDay())) {
                $amount = ($doc->currency && $doc->currency !== 'INR' ? $doc->currency.' ' : '₹').number_format((float) $doc->invoice_amount, 2);
                \Illuminate\Support\Facades\DB::afterCommit(fn () => \App\Services\ClientNotifier::push($doc->client_id, 'invoice', "New invoice {$doc->invoice_uin}",
                    "Invoice {$doc->invoice_uin} for {$amount}".($doc->docket_number ? " ({$doc->docket_number})" : '').' is ready in Invoices & Payments.', '/financial', ['invoice_id' => $doc->id]));
            }
        });

        \App\Models\PatentInvoiceIn::saved(fn () => \App\Services\MatterProfitability::bump());
        // A quote sent to a client waits in the client's Approvals; moving on elsewhere closes it.
        \App\Models\PatentInvoiceIn::saved(function (\App\Models\PatentInvoiceIn $doc) {
            if ($doc->type !== 'quote' || ! ($doc->wasRecentlyCreated || $doc->wasChanged(['status', 'converted_invoice_id', 'client_id']))) {
                return;
            }
            // In its own savepoint: a failure here never breaks the save that triggered it.
            \Illuminate\Support\Facades\DB::afterCommit(fn () => rescue(fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($doc) {
                \App\Services\QuoteApprovals::ensure($doc);
                \App\Services\QuoteApprovals::sync($doc);
            }), null, true));
        });

        // Month close: a change that still reaches a locked month (a Zoho import) is flagged for review.
        \App\Models\PatentInvoiceIn::updated(function (\App\Models\PatentInvoiceIn $row): void {
            $changed = array_intersect(array_keys($row->getChanges()), ['invoice_amount', 'total_bcy', 'balance_due', 'status', 'invoice_date', 'waived_amount']);
            // A settlement made in the portal (dated in an open month) is not an import change.
            if ($changed && $row->type === 'invoice' && ! $row->wasChanged(['settlement', 'settled_at', 'zoho_writeback'])) {
                \App\Support\FinancePeriod::flag($row->invoice_date, 'PatentInvoiceIn', $row->id, 'Invoice changed: '.implode(', ', $changed), $row->invoice_uin, $row->client_id);
            }
        });
        foreach (['created' => 'added', 'updated' => 'changed', 'deleted' => 'removed'] as $event => $word) {
            \App\Models\RegisterPayment::{$event}(function (\App\Models\RegisterPayment $p) use ($word): void {
                if ($p->source === 'portal' && str_starts_with((string) $p->zoho_payment_id, 'portal:')) {
                    return;   // marked paid in the portal: its own date was checked against the close
                }
                if ($word !== 'changed' || array_intersect(array_keys($p->getChanges()), ['amount', 'amount_bcy', 'payment_date', 'kind'])) {
                    \App\Support\FinancePeriod::flag($p->payment_date, 'RegisterPayment', $p->id, ucfirst($p->kind ?? 'payment')." {$word}: ".number_format((float) $p->amount_bcy, 2),
                        $p->payment_number, $p->client_id);
                }
            });
        }
        \App\Models\ZohoInvoice::deleted($importZoho);
        // Zoho customer payments and credit notes → register lines (cash, TDS, credit note) → the
        // client's ledger (also the client of the Zoho customer: an unapplied advance touches no invoice).
        $importPayment = function (\App\Models\ZohoSnapshot $snapshot): void {
            // The payment index first: the ledger rebuild below reads advances from it.
            \App\Models\ZohoPaymentIndex::syncFrom($snapshot);
            \Illuminate\Support\Facades\DB::afterCommit(fn () => rescue(function () use ($snapshot) {
                $fresh = \App\Models\ZohoSnapshot::withTrashed()->find($snapshot->id) ?? $snapshot;
                $importer = app(\App\Services\RegisterPaymentsImporter::class);
                $touched = $fresh->resource === 'creditnotes' ? $importer->importCreditNote($fresh) : $importer->importPayment($fresh);
                \App\Services\ClientLedgerSync::queue(...$importer->clientsFor($fresh, $touched));
            }, null, true));
        };
        \App\Models\ZohoSnapshot::deleted(function (\App\Models\ZohoSnapshot $snapshot) use ($importPayment): void {
            if (in_array($snapshot->resource, ['customerpayments', 'creditnotes'], true)) {
                $importPayment($snapshot);
            }
        });

        \App\Models\ZohoSnapshot::saved(function (\App\Models\ZohoSnapshot $snapshot) use ($importZoho, $importPayment): void {
            if (in_array($snapshot->resource, ['customerpayments', 'creditnotes'], true)) {
                if ($snapshot->wasRecentlyCreated || $snapshot->wasChanged(['summary', 'detail'])) {
                    $importPayment($snapshot);
                }

                return;
            }
            if (! in_array($snapshot->resource, ['invoices', 'estimates'], true) || ! $snapshot->wasChanged('detail')) {
                return;
            }
            $record = \App\Models\ZohoInvoice::withTrashed()->where('scope', $snapshot->scope)
                ->where('zoho_type', $snapshot->resource === 'estimates' ? 'quote' : 'invoice')
                ->where('zoho_id', $snapshot->remote_id)->first();
            if ($record) {
                $importZoho($record);
            }
        });
        Gate::define('manage-site', fn (User $user): bool => $user->role === 'super_admin');
        // Client health scores, forecasts and client-facing drafts: partners and managers only, never clients.
        Gate::define('view-client-intelligence', fn (User $user): bool => in_array($user->role, ['super_admin', 'partner', 'director', 'manager'], true));
        Gate::define('view-client-tips', fn (User $user): bool => \App\Support\DataAccess::canViewClientTips($user));
        // Skills: every firm staff member keeps their own; managers and HR verify and import for the team.
        Gate::define('use-skills', fn (User $user): bool => in_array($user->role, User::FIRM_STAFF_ROLES, true));
        Gate::define('manage-skills', fn (User $user): bool => in_array($user->role, ['super_admin', 'partner', 'director', 'manager', 'hr'], true));
        // Sign in as another login (super admin only; the controller also refuses other super admins).
        Gate::define('impersonate-users', fn (User $user): bool => $user->role === 'super_admin');
        // Rules & Workflow: every firm staff member may read the rules and their notes; only super admin and partner change them.
        Gate::define('view-rules', fn (User $user): bool => in_array($user->role, User::FIRM_STAFF_ROLES, true));
        Gate::define('approve-deadline-rules', fn (User $user): bool => in_array($user->role, ['super_admin', 'partner'], true));
        Gate::define('review-docket-deadline', fn (User $user, Project $project): bool =>
            in_array($user->role, ['super_admin', 'partner'], true)
            || (int) $project->docket_reviewer_id === (int) $user->id
        );

        // Horizon's dashboard exposes job/queue payloads (can include PII) — package
        // default already denies non-local environments with no gate defined, but
        // that's an implicit safety net; make the control explicit.
        Gate::define('viewHorizon', fn (User $user): bool => $user->role === 'super_admin');

        // Secondary per-email login throttle, on top of routes/web.php's existing
        // IP-keyed `throttle:10,1` — the IP throttle alone doesn't stop a distributed
        // attacker (botnet/proxy rotation) from brute-forcing one known email address.
        RateLimiter::for('login-email', function (Request $request) {
            return Limit::perMinute(5)->by(Str::lower((string) $request->input('email')) . '|login');
        });

        // Queue-health alerting beyond the generic exception-reporting webhook —
        // mail only (no Slack incoming-webhook URL configured in this app; the
        // existing SLACK_BOT_USER_OAUTH_TOKEN is a bot token, not compatible with
        // Horizon's routeSlackNotificationsTo(), which needs an incoming webhook
        // URL, so it's deliberately not wired here). No-op until HORIZON_ALERT_EMAIL
        // is set — safe to leave unconfigured.
        if ($alertEmail = env('HORIZON_ALERT_EMAIL')) {
            Horizon::routeMailNotificationsTo($alertEmail);
        }
    }
}
