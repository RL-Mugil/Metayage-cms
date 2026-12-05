<?php

namespace App\Services\Epo;

use App\Models\AuditLog;
use App\Models\ComplianceItem;
use App\Models\DocketEvent;
use App\Models\ExternalSyncProposal;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Looks up EP applications at the EPO and queues what it finds as proposals. Nothing changes a case until a staff member approves it. */
class EpoSyncService
{
    public function __construct(private EpoOpsClient $client) {}

    /** "EP21847781.8", "21847781.8" or "EP21847781" -> "EP21847781" (epodoc, no check digit); null when it is not an EP application number. */
    public static function epNumber(?string $raw): ?string
    {
        $raw = strtoupper(preg_replace('/\s+/', '', (string) $raw));

        return preg_match('/^(?:EP)?(\d{8})(?:\.\d)?$/', $raw, $m) ? 'EP'.$m[1] : null;
    }

    /** @return array{checked:int,proposed:int,unmatched:int,stopped:?string,report:array<int,string>} */
    public function run(bool $dry = false, ?string $only = null): array
    {
        $stats = ['checked' => 0, 'proposed' => 0, 'unmatched' => 0, 'stopped' => null, 'report' => []];
        $projects = Project::withoutGlobalScopes()->whereNull('deleted_at')->where('project_type', 'like', '%Patent%')
            ->whereNotNull('patent_application_id')->get()->groupBy('patent_application_id');

        foreach ($projects as $appId => $group) {
            $app = PatentApplication::withoutGlobalScopes()->find($appId);
            if (! $app) {
                continue;
            }
            $raw = $app->application_number ?: $group->first()->application_number;
            $ep = self::epNumber($raw);
            if ($only !== null && $ep !== self::epNumber($only) && $raw !== $only) {
                continue;
            }
            // A bare 8-digit number can be a US application (17/526,712) or an EP one; only trust it at a non-US, non-IN office or with an EP prefix / check digit.
            if ($ep && ! preg_match('/^\s*EP|\.\d\s*$/i', (string) $raw)
                && ! $group->contains(fn ($p) => ! in_array(strtoupper((string) $p->patent_office_code), ['US', 'IN', ''], true))) {
                continue;
            }
            if (! $ep) {
                // Only applications at an EP-family office are worth a "needs match" note.
                if ($group->contains(fn ($p) => in_array(strtoupper((string) $p->patent_office_code), ['EP', 'UP'], true))) {
                    $stats['unmatched']++;
                    $this->queue($dry, $app, $group->first(), 'needs_match', null, null, null, (string) ($raw ?: 'none'), ['reason' => 'Application number is not in EP form']);
                }

                continue;
            }
            $stats['checked']++;
            if (! $dry) {
                // The application number is now usable: close any "needs a manual match" note for this application.
                ExternalSyncProposal::withoutGlobalScopes()->where('patent_application_id', $app->id)->where('kind', 'needs_match')->where('status', 'pending')
                    ->update(['status' => 'resolved', 'decided_at' => now(), 'decision_note' => 'Application number corrected']);
            }
            $publications = $this->client->publications($ep);
            $register = $this->client->register($ep);
            if ($this->client->stopped()) {
                $stats['stopped'] = $this->client->stopReason;
                break;
            }
            $stats['report'][] = sprintf('%s %s: %s%s', $group->first()->docket_number, $ep, $register['status'] ?? 'no Register data', ($register['changed'] ?? null) ? ' ('.$register['changed'].')' : '');
            $stats['proposed'] += $this->grantProposals($dry, $app, $group, $publications);
            if ($register) {
                $stats['proposed'] += $this->legalStatusProposals($dry, $app, $group, $register);
                $stats['proposed'] += $this->renewalProposals($dry, $app, $group, $register, $publications);
            }
        }

        if (! $dry) {
            EpoNotifier::proposalsWaiting();
        }

        return $stats;
    }

    private function grantProposals(bool $dry, PatentApplication $app, $group, array $publications): int
    {
        $n = 0;
        foreach ($publications as $pub) {
            $m = EpoEventMapper::toEvent($pub);
            // Publication dates are not proposed yet: the docket's "published" rules are Indian (RFE etc.) and must not run on an EP case.
            if (! $m || $m['event'] !== 'granted') {
                continue;
            }
            $date = Carbon::parse($m['date']);
            $current = $app->grant_date ? Carbon::parse($app->grant_date) : null;
            if ($current && $current->isSameDay($date)) {
                continue;
            }
            if ($this->queue($dry, $app, $group->first(), 'event', 'granted', $date, $current, $m['reference'], ['project_ids' => $group->pluck('id')->all(), 'epo_number' => $pub['number'], 'kind_code' => $pub['kind']])) {
                $n++;
            }
        }

        return $n;
    }

    /** A refused or withdrawn application at the EPO that the portal still shows as live. */
    private function legalStatusProposals(bool $dry, PatentApplication $app, $group, array $register): int
    {
        $ended = EpoEventMapper::endedStatus($register['status']);
        if (! $ended || in_array($app->legal_status, ['Refused', 'Abandoned', 'Lapsed'], true) || ! $register['changed']) {
            return 0;
        }

        return $this->queue($dry, $app, $group->first(), 'legal_status', $ended, Carbon::parse($register['changed']), null, 'status-'.$register['code'].'-'.$register['changed'],
            ['project_ids' => $group->pluck('id')->all(), 'status_text' => $register['status'], 'portal_status' => $app->legal_status]) ? 1 : 0;
    }

    /** EP renewal-fee calendar while the application is pending, and renewal fees the EPO shows as paid but the portal shows as open. */
    private function renewalProposals(bool $dry, PatentApplication $app, $group, array $register, array $publications): int
    {
        $atEp = $group->contains(fn ($p) => strtoupper((string) $p->patent_office_code) === 'EP');
        $granted = EpoEventMapper::isGrantedStatus($register['status']) || collect($publications)->contains(fn ($p) => in_array($p['kind'], ['B1', 'B2'], true));
        if (! $atEp || $granted || EpoEventMapper::endedStatus($register['status'])) {
            return 0;
        }
        if (! $dry) {
            DocketRules::generateCalendarRenewals($app, 'EP');
        }
        $n = 0;
        $rows = RenewalSchedule::where('patent_application_id', $app->id)->where('status', 'Unpaid')->orderBy('due_date')->get();
        foreach (EpoEventMapper::renewalPaidDates($register['events']) as $paid) {
            $p = Carbon::parse($paid);
            // A fee may be paid up to 3 months before it is due, or in the 6 months after with a surcharge.
            $row = $rows->first(fn ($r) => $p->gte($r->due_date->copy()->subMonthsNoOverflow(3)) && $p->lte($r->due_date->copy()->addMonthsNoOverflow(6)));
            if ($row && $this->queue($dry, $app, $group->first(), 'renewal_paid', 'renewal_paid', $p, $row->due_date, 'rf-'.$paid, ['renewal_schedule_id' => $row->id, 'renewal_year' => $row->renewal_year])) {
                $n++;
            }
        }

        return $n;
    }

    private function queue(bool $dry, PatentApplication $app, Project $project, string $kind, ?string $event, ?Carbon $date, ?Carbon $current, string $reference, array $payload): bool
    {
        $exists = ExternalSyncProposal::withoutGlobalScopes()->where('patent_application_id', $app->id)->where('kind', $kind)
            ->where('event_type', $event)->where('reference', $reference)->whereIn('status', ['pending', 'rejected', 'approved'])->exists();
        if ($exists) {
            return false;
        }
        if (! $dry) {
            ExternalSyncProposal::create([
                'project_id' => $project->id, 'patent_application_id' => $app->id, 'source' => 'epo_ops', 'kind' => $kind,
                'event_type' => $event, 'proposed_date' => $date?->toDateString(), 'current_date' => $current?->toDateString(), 'reference' => $reference,
                'payload' => $payload, 'status' => 'pending', 'fetched_at' => now(),
            ]);
        }

        return true;
    }

    /** Approve (apply) or reject a pending proposal; rejections are audited too. */
    public static function decide(ExternalSyncProposal $p, bool $approve, int $userId, ?string $note = null, ?string $ip = null, ?string $agent = null): void
    {
        if ($approve) {
            self::apply($p, $userId, $ip, $agent);

            return;
        }
        DB::transaction(function () use ($p, $userId, $note, $ip, $agent) {
            $p->refresh();
            if ($p->status !== 'pending') {
                throw new \RuntimeException('This proposal is not waiting for a decision.');
            }
            $p->update(['status' => 'rejected', 'decided_by_id' => $userId, 'decided_at' => now(), 'decision_note' => $note]);
            AuditLog::create(['user_id' => $userId, 'action' => 'update', 'subject_type' => 'PatentApplication', 'subject_id' => $p->patent_application_id,
                'metadata' => ['source' => 'epo_ops', 'kind' => $p->kind, 'decision' => 'rejected', 'reference' => $p->reference], 'ip_address' => $ip, 'user_agent' => $agent]);
        });
    }

    /** Apply an approved proposal through the normal docket rules, inside one transaction with its audit entry. */
    public static function apply(ExternalSyncProposal $p, int $userId, ?string $ip = null, ?string $agent = null): void
    {
        DB::transaction(function () use ($p, $userId, $ip, $agent) {
            $p->refresh();
            if ($p->status !== 'pending' || $p->kind === 'needs_match') {
                throw new \RuntimeException('This proposal is not waiting for a decision.');
            }
            $app = PatentApplication::withoutGlobalScopes()->lockForUpdate()->findOrFail($p->patent_application_id);
            $ids = $p->payload['project_ids'] ?? [$p->project_id];
            $date = Carbon::parse($p->proposed_date);
            $note = 'From the EPO register ('.$p->reference.'), approved by staff';

            if ($p->kind === 'event') {
                if ($p->event_type === 'granted') {
                    $app->update(['grant_number' => 'EP'.($p->payload['epo_number'] ?? '')]);
                }
                foreach ($ids as $projectId) {
                    DocketRules::recordEvent($p->event_type, $date, (int) $projectId, $app->id, $note, $userId);
                }
            } elseif ($p->kind === 'legal_status') {
                if ($p->event_type === 'refused') {
                    foreach ($ids as $projectId) {
                        DocketRules::recordEvent('refused', $date, (int) $projectId, $app->id, $note, $userId);
                    }
                } else {
                    $app->update(['legal_status' => 'Abandoned']);
                }
                // The EPO ended this application, so its open deadlines and fees no longer apply.
                ComplianceItem::withoutGlobalScopes()->where('patent_application_id', $app->id)->where('source_type', '!=', 'manual')
                    ->where('status', '!=', 'Resolved')->update(['status' => 'Resolved', 'resolved_at' => now()]);
            } elseif ($p->kind === 'renewal_paid') {
                $row = RenewalSchedule::lockForUpdate()->findOrFail($p->payload['renewal_schedule_id'] ?? 0);
                if ($row->status === 'Unpaid') {
                    $row->update(['status' => 'Paid', 'paid_at' => $date->toDateString()]);
                }
            }
            $p->update(['status' => 'approved', 'decided_by_id' => $userId, 'decided_at' => now()]);
            AuditLog::create(['user_id' => $userId, 'action' => 'update', 'subject_type' => 'PatentApplication', 'subject_id' => $app->id,
                'metadata' => ['source' => 'epo_ops', 'kind' => $p->kind, 'event' => $p->event_type, 'date' => [$p->current_date?->toDateString(), $date->toDateString()], 'reference' => $p->reference],
                'ip_address' => $ip, 'user_agent' => $agent]);
        });
        EpoNotifier::grantConfirmed($p->refresh());
    }
}
