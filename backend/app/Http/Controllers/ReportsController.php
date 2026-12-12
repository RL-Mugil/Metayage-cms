<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\RegisterPayment;
use App\Models\ReportExport;
use App\Models\TimeEntry;
use App\Models\Task;
use App\Models\TrackerRow;
use App\Models\ZohoInvoice;
use App\Models\DocketDeadline;
use App\Models\RenewalSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportsController extends Controller
{
    /** Firm staff: each sees the cases they may see (App\Support\DataAccess). */
    private const STAFF = ['super_admin', 'partner', 'director', 'manager', 'hr', 'finance', 'associate', 'paralegal', 'galvanizer'];

    /**
     * Reports a client's own logins may run (with the "Reports" access box), always about their
     * own client only; the finance ones also need "Invoices, payments & statement".
     */
    private const CLIENT_REPORTS = ['matter-status', 'ip-deadline', 'deadline-forecast', 'overdue-cases', 'financial-summary', 'payment-collection', 'dashboard-summary'];

    /** Columns about the firm's internal staffing, left out of a client's reports. */
    private const INTERNAL_COLUMN = '/manager|assignee|engineer|attorney|pcm|scm|owner|staff|internal|hours|rate/i';

    /** May this user run this report type? */
    private static function allowedFor(\App\Models\User $user, string $type): bool
    {
        if ($user->isClientRole()) {
            return in_array($type, self::CLIENT_REPORTS, true) && \App\Support\ClientAccess::can($user, 'reports')
                && (! in_array($type, self::FINANCE_REPORTS, true) || \App\Support\ClientAccess::can($user, 'billing'));
        }

        return in_array($user->role, self::REPORT_ACCESS[$type] ?? [], true)
            && (! in_array($type, self::FINANCE_REPORTS, true) || \App\Support\DataAccess::canOpenFinance($user));
    }

    /** Finance reports also need finance access (all finance, circle, or CM / SCM cases). */
    private const FINANCE_REPORTS = ['financial-summary', 'payment-collection', 'zoho-summary', 'finance-uin'];

    private const REPORT_ACCESS = [
        'client-portfolio' => self::STAFF,
        'matter-status' => self::STAFF,
        'financial-summary' => self::STAFF,
        'hrms' => ['super_admin', 'partner', 'hr'],
        'ip-deadline' => self::STAFF,
        'productivity' => self::STAFF,
        'tracker-workload' => self::STAFF,
        'overdue-cases' => self::STAFF,
        'deadline-forecast' => self::STAFF,
        'payment-collection' => self::STAFF,
        'zoho-summary' => self::STAFF,
        'finance-uin' => self::STAFF,
        // The dashboard as a report: each section is limited to what the user may see (finance, cases, tasks).
        'dashboard-summary' => self::STAFF,
        // Payroll/salary data — director (partner), accountant (finance), and
        // system admin only. See User::PAYROLL_ACCESS_ROLES.
        'payroll-cost-summary' => \App\Models\User::PAYROLL_ACCESS_ROLES,
        'tds-pf-esi-summary' => \App\Models\User::PAYROLL_ACCESS_ROLES,
    ];

    private const REPORT_NAMES = [
        'client-portfolio' => 'Client Portfolio Report',
        'matter-status' => 'Case Status Report',
        'financial-summary' => 'Financial Summary',
        'hrms' => 'HRMS Report',
        'ip-deadline' => 'IP Deadline Report',
        'productivity' => 'Productivity Report',
        'tracker-workload' => 'Team Workload Report',
        'overdue-cases' => 'Overdue Cases Report',
        'deadline-forecast' => 'Deadline Forecast',
        'payment-collection' => 'Payment Collection',
        'zoho-summary' => 'Zoho Books Summary',
        'finance-uin' => 'Finance UIN Statement',
        'dashboard-summary' => 'Dashboard Report',
        'payroll-cost-summary' => 'Payroll Cost Summary',
        'tds-pf-esi-summary' => 'TDS / PF / ESI Summary',
    ];

    public function getData(Request $request): JsonResponse
    {
        [$type, $user, $perPage, $page, $from, $to, $clientCode] = $this->resolveContext($request);
        $payload = $this->buildReportPayload($type, $user, $perPage, $page, $from, $to, $clientCode);

        return response()->json($payload);
    }

    public function generate(Request $request): JsonResponse
    {
        [$type, $user, , , $from, $to, $clientCode] = $this->resolveContext($request);
        $format = strtoupper((string) $request->input('format', 'PDF'));
        if (! in_array($format, ['PDF', 'CSV', 'EXCEL'], true)) {
            $format = 'PDF';
        }

        $payload = $this->buildCompleteReportPayload($type, $user, $from, $to, $clientCode);

        $export = ReportExport::create([
            'generated_by_id' => $user->id,
            'report_type' => $type,
            'report_name' => self::REPORT_NAMES[$type] ?? $type,
            'format' => $format,
            'filters' => [
                'from_date' => $from?->toDateString(),
                'to_date' => $to?->toDateString(),
                'client_code' => $clientCode,
            ],
            'row_count' => $payload['total'],
            'snapshot' => $payload['rows'],
        ]);

        $payload['export_id'] = $export->id;

        return response()->json($payload);
    }

    public function history(Request $request): JsonResponse
    {
        $exports = ReportExport::with('generatedBy:id,name')
            ->where('generated_by_id', $request->user()->id)
            ->where('report_type', '!=', 'payslip-statement')
            ->latest()
            ->limit(25)
            ->get()
            ->map(fn (ReportExport $export) => [
                'id' => $export->id,
                'name' => $export->report_name,
                'type' => $export->report_type,
                'generated_by' => $export->generatedBy?->name,
                'generated_at' => $export->created_at?->toDateTimeString(),
                'format' => strtoupper($export->format),
                'row_count' => $export->row_count,
                'filters' => $export->filters ?? [],
            ]);

        return response()->json($exports);
    }

    public function showHistory(Request $request, int $id): JsonResponse
    {
        $export = ReportExport::where('generated_by_id', $request->user()->id)->findOrFail($id);

        return response()->json([
            'id' => $export->id,
            'name' => $export->report_name,
            'type' => $export->report_type,
            'format' => strtoupper($export->format),
            'generated_at' => $export->created_at?->toDateTimeString(),
            'rows' => $export->snapshot ?? [],
            'filters' => $export->filters ?? [],
        ]);
    }

    private function resolveContext(Request $request): array
    {
        $validated = $request->validate([
            'type' => ['nullable', 'string', Rule::in(array_keys(self::REPORT_ACCESS))],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'page' => ['nullable', 'integer', 'min:1'],
            'format' => ['nullable', 'string', Rule::in(['PDF', 'CSV', 'Excel', 'EXCEL'])],
            'client_code' => ['nullable', 'string', 'max:50'],
            'date' => ['nullable', 'date'],
        ]);
        $user = $request->user();
        $type = (string) ($validated['type'] ?? 'matter-status');
        $perPage = (int) ($validated['per_page'] ?? 100);
        $page = (int) ($validated['page'] ?? 1);
        $from = isset($validated['from_date']) ? Carbon::parse($validated['from_date'])->startOfDay() : null;
        $to = isset($validated['to_date']) ? Carbon::parse($validated['to_date'])->endOfDay() : null;
        if (! empty($validated['date'])) {
            $from = Carbon::parse($validated['date'])->startOfDay();
            $to = Carbon::parse($validated['date'])->endOfDay();
        }
        $clientCode = filled($validated['client_code'] ?? null)
            ? strtoupper(trim((string) $validated['client_code']))
            : null;
        if ($type === 'deadline-forecast') {
            $from ??= now()->startOfDay();
            $to ??= now()->addDays(60)->endOfDay();
        } elseif ($type === 'ip-deadline') {
            $from ??= now()->startOfDay();
        }

        abort_if(! $user->isClientRole() && in_array($type, self::FINANCE_REPORTS, true) && in_array($user->role, self::REPORT_ACCESS[$type] ?? [], true)
            && ! \App\Support\DataAccess::canOpenFinance($user), 403, 'Finance reports need finance access (Settings → Financial access).');
        abort_unless(self::allowedFor($user, $type), 403, 'Forbidden');
        if ($user->isClientRole()) {
            // A client's report is always about their own client.
            $own = $request->attributes->get('portal_client') ?? Client::forUser($user);
            abort_unless($own && $own->client_code, 403, 'No client record linked to your account.');
            $clientCode = strtoupper((string) $own->client_code);
        }

        if ($clientCode && ! Client::query()->where('client_code', $clientCode)->exists()) {
            throw ValidationException::withMessages([
                'client_code' => ['No client exists with this client code.'],
            ]);
        }

        return [$type, $user, $perPage, $page, $from, $to, $clientCode];
    }

    private function buildCompleteReportPayload(string $type, $user, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $page = 1;
        $rows = [];
        do {
            $payload = $this->buildReportPayload($type, $user, 1000, $page, $from, $to, $clientCode);
            array_push($rows, ...$payload['rows']);
            $page++;
        } while ($page <= $payload['last_page']);

        $payload['rows'] = $rows;
        $payload['total'] = count($rows);
        $payload['per_page'] = count($rows);
        $payload['current_page'] = 1;
        $payload['last_page'] = 1;

        return $payload;
    }

    private function buildReportPayload(string $type, $user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $payload = $this->buildReportPayloadFor($type, $user, $perPage, $page, $from, $to, $clientCode);
        if ($user->isClientRole() && ! empty($payload['rows'])) {
            // A client's copy leaves out the firm's internal staffing columns.
            $payload['rows'] = collect($payload['rows'])->map(fn ($row) => is_array($row)
                ? array_filter($row, fn ($key) => ! preg_match(self::INTERNAL_COLUMN, (string) $key), ARRAY_FILTER_USE_KEY) : $row)->values()->all();
        }

        // Every paginated report row has a stable serial number. The offset keeps the
        // number continuous when the user moves between pages and when a full export
        // is assembled from multiple API pages.
        if (! empty($payload['rows'])) {
            $offset = max(0, (((int) ($payload['current_page'] ?? 1)) - 1) * ((int) ($payload['per_page'] ?? $perPage)));
            $payload['rows'] = collect($payload['rows'])->values()->map(function ($row, $index) use ($offset) {
                $row = (array) $row;
                return ['serial_no' => $offset + $index + 1] + $row;
            })->all();
        }

        return $payload;
    }

    private function buildReportPayloadFor(string $type, $user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $payload = match ($type) {
            'client-portfolio' => $this->clientPortfolio($user, $perPage, $page, $from, $to, $clientCode),
            'matter-status' => $this->matterStatus($user, $perPage, $page, $from, $to, $clientCode),
            'financial-summary' => $this->financialSummary($user, $perPage, $page, $from, $to, $clientCode),
            'hrms' => $this->hrmsReport($user, $perPage, $page, $from, $to),
            'ip-deadline' => $this->ipDeadline($user, $perPage, $page, $from, $to, $clientCode),
            'productivity' => $this->productivity($user, $perPage, $page, $from, $to),
            'tracker-workload' => $this->trackerWorkload($user, $perPage, $page, $from, $to),
            'overdue-cases' => $this->overdueCases($user, $perPage, $page, $from, $to, $clientCode),
            'deadline-forecast' => $this->deadlineForecast($user, $perPage, $page, $from, $to, $clientCode),
            'payment-collection' => $this->paymentCollection($user, $perPage, $page, $from, $to, $clientCode),
            'zoho-summary' => $this->zohoSummary($user, $perPage, $page, $from, $to, $clientCode),
            'finance-uin' => $this->financeUinStatement($user, $perPage, $page, $from, $to, $clientCode),
            'payroll-cost-summary' => $this->payrollCostSummary($perPage, $page, $from, $to),
            'tds-pf-esi-summary' => $this->tdsPfEsiSummary($perPage, $page, $from, $to),
            default => [
                'type' => $type,
                'rows' => [],
                'total' => 0,
                'per_page' => $perPage,
                'current_page' => 1,
                'last_page' => 1,
                'generated_at' => now()->toDateTimeString(),
            ],
        };

        $payload['rows'] = collect($payload['rows'])->map(function ($row) use ($type) {
            $row = (array) $row;
            if ($type !== 'finance-uin' && ! array_key_exists('Application Number', $row) && ! array_key_exists('application_number', $row)) {
                $row['Application Number'] = '';
            }
            $row['Notes'] = (string) ($row['Notes'] ?? '');
            return $row;
        })->values()->all();

        return $payload;
    }

    private function clientPortfolio($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $query = Client::with('contacts', 'accountManager')
            ->withCount([
                'projects as projects_count' => function ($q) use ($from, $to) {
                    $q->excludingRenewals();
                    $this->applyProjectOperationalDateRange($q, $from, $to);
                },
                'projects as active_projects_count' => function ($q) use ($from, $to) {
                    $q->excludingRenewals();
                    $this->applyProjectOperationalDateRange($q, $from, $to);
                    $q->whereNotIn('status', \App\Support\CaseStatuses::finished());
                },
            ])
            ->withSum(['invoices as total_billed' => function ($q) use ($from, $to) {
                $q->where('status', '<>', 'Cancelled');
                $this->applyDateRange($q, 'issue_date', $from, $to);
            }], 'total_amount')
            ->withSum(['invoices as total_outstanding' => function ($q) use ($from, $to) {
                $q->where('status', '<>', 'Cancelled');
                $this->applyDateRange($q, 'issue_date', $from, $to);
            }], 'balance_due');

        if ($from || $to) {
            $query->whereHas('projects', fn ($q) => $this->applyProjectOperationalDateRange($q, $from, $to));
        }
        $query->when($clientCode, fn ($q) => $q->where('client_code', $clientCode));

        if (self::caseScoped($user)) {
            $query->where(fn ($c) => $c->where('account_manager_id', $user->id)
                ->orWhereHas('projects', fn ($q) => \App\Support\DataAccess::scopeManagedCases($q, $user)));
        } elseif ($user->isGalvanizer()) {
            $user->applyClientScope($query);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $rows = $paginator->getCollection()->map(fn ($client) => [
            'client_code' => $client->client_code,
            'company_name' => $client->company_name,
            'entity_type' => $client->entity_type,
            'primary_jurisdiction' => $client->primary_jurisdiction,
            'gst_type' => $client->gst_type,
            'gstin_verification_status' => $client->gstin ? ($client->gstin_verification_status ?? 'Unverified') : null,
            'cin_verification_status' => $client->cin_number ? ($client->cin_verification_status ?? 'Unverified') : null,
            'status' => $client->status,
            'projects_count' => $client->projects_count,
            'active_projects_count' => $client->active_projects_count,
            'total_billed' => round((float) ($client->total_billed ?? 0), 2),
            'total_received' => round((float) ($client->total_billed ?? 0) - (float) ($client->total_outstanding ?? 0), 2),
            'total_outstanding' => round((float) ($client->total_outstanding ?? 0), 2),
            'account_manager' => $client->accountManager?->name,
        ]);

        return $this->paginatedResponse('client-portfolio', $rows, $paginator, $perPage);
    }

    private function matterStatus($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $query = Project::with('client', 'manager', 'stages', 'patentApplication')
            ->whereNotIn('status', \App\Support\CaseStatuses::finished());
        $this->applyProjectOperationalDateRange($query, $from, $to);
        $query->when($clientCode, fn ($q) => $q->whereHas('client', fn ($client) => $client->where('client_code', $clientCode)));
        if (self::caseScoped($user)) {
            \App\Support\DataAccess::scopeManagedCases($query, $user);
        } elseif ($user->isGalvanizer()) {
            $user->applyProjectScope($query);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $rows = $paginator->getCollection()->map(fn ($project) => [
            'project_code' => $project->project_code,
            'client_code' => $project->client?->client_code,
            'application_number' => $project->application_number ?? $project->patentApplication?->application_number,
            'project_name' => $project->project_name,
            'client' => $project->client?->company_name,
            'project_type' => $project->project_type,
            'status' => $project->status,
            'urgency' => $project->urgency,
            'current_stage' => $project->stages?->firstWhere('status', 'In Progress')?->stage_name ?? 'Invention Disclosure',
            'hard_deadline' => $project->hard_deadline,
            'manager' => $project->manager?->name,
        ]);

        return $this->paginatedResponse('matter-status', $rows, $paginator, $perPage);
    }

    private function financialSummary($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $data = app(\App\Services\Reports\PaymentReportData::class)->build($user, $from, $to, $this->clientIdFor($clientCode));
        $rows = collect($data['invoices'])->map(fn ($r) => [
            'Type' => $r['type'] ?? 'Invoice', 'Invoice' => $r['invoice'], 'Client' => $r['client'], 'Client code' => $r['client_code'], 'Case' => $r['case'],
            'Invoice date' => $r['invoice_date'], 'Due date' => $r['due_date'], 'Status' => $r['status'],
            'Billed' => $r['billed'], 'Received' => $r['received'], 'Waived' => $r['waived'], 'Balance' => $r['balance'],
        ]);

        return $this->collectionPaginatedResponse('financial-summary', $rows, $perPage, $page) + ['summary' => $data['summary']];
    }

    /**
     * Additive alongside (not replacing) financial-summary — a snapshot of the local
     * Zoho Books mirror (App\Models\ZohoInvoice, refreshed by the zoho:sync command).
     */
    private function zohoSummary($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $query = ZohoInvoice::with('client:id,client_code,company_name', 'project.patentApplication')->orderByDesc('txn_date');
        $this->applyDateRange($query, 'txn_date', $from, $to);
        $query->when($clientCode, fn ($q) => $q->whereHas('client', fn ($client) => $client->where('client_code', $clientCode)));
        if (self::caseScoped($user)) {
            $query->whereHas('project', fn ($q) => \App\Support\DataAccess::scopeManagedCases($q, $user));
        } elseif ($user->isGalvanizer()) {
            $query->whereHas('project', fn ($q) => $user->applyProjectScope($q));
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $rows = $paginator->getCollection()->map(fn ($r) => [
            'number' => $r->number,
            'type' => $r->zoho_type,
            'client' => $r->client?->company_name,
            'client_code' => $r->client?->client_code,
            'project_code' => $r->project?->project_code,
            'application_number' => $r->project?->application_number ?? $r->project?->patentApplication?->application_number,
            'docket_number' => $r->project?->docket_number,
            'date' => $r->txn_date,
            'status' => $r->status,
            'total' => $r->total,
            'balance' => $r->balance,
            'currency' => $r->currency,
            'synced_at' => $r->synced_at,
        ]);

        return $this->paginatedResponse('zoho-summary', $rows, $paginator, $perPage);
    }

    /**
     * Finance-only statement grouped at the invoice/UIN level. This intentionally does
     * not use the credit/debit ledger presentation: finance users get one row per UIN,
     * with the related application number shown underneath it in the same column.
     */
    private function financeUinStatement($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $clientId = $this->clientIdFor($clientCode);
        $query = app(\App\Services\FinanceFigures::class)
            ->registerInvoices($user, $this->clientIdFor($clientCode))
            ->with('project:id,application_number', 'client:id,client_code')
            ->orderBy('invoice_date')
            ->orderBy('id');
        $this->applyDateRange($query, 'invoice_date', $from, $to);

        $invoices = $query->get();
        $quoteQuery = PatentInvoiceIn::query()
            ->openQuotes()
            ->with('project:id,application_number', 'client:id,client_code');
        if ($user->isClientRole()) {
            $quoteQuery->whereIn('client_id', Client::query()->visibleToUser($user)->select('id'));
        } else {
            \App\Support\DataAccess::scopeFinance($quoteQuery, $user);
        }
        $quoteQuery->when($clientId, fn ($q) => $q->where('client_id', $clientId));
        $quotes = $quoteQuery->get()->filter(function (PatentInvoiceIn $quote) use ($from, $to) {
            return (! $from && ! $to)
                || (! $from || $quote->invoice_date?->gte($from->copy()->startOfDay()))
                && (! $to || $quote->invoice_date?->lte($to->copy()->endOfDay()));
        })->values();

        $allIds = $invoices->pluck('id')->merge($quotes->pluck('id'))->unique()->values()->all();
        $settlements = RegisterPayment::query()
            ->whereIn('patent_invoice_in_id', $allIds ?: [0])
            ->whereNull('voided_at')
            ->selectRaw("patent_invoice_in_id,
                COALESCE(SUM(CASE WHEN kind = 'cash' THEN COALESCE(amount_bcy, amount * COALESCE(exchange_rate, 1)) ELSE 0 END), 0) AS received,
                COALESCE(SUM(CASE WHEN kind = 'tds' THEN COALESCE(amount_bcy, amount * COALESCE(exchange_rate, 1)) ELSE 0 END), 0) AS tds")
            ->groupBy('patent_invoice_in_id')
            ->get()
            ->keyBy('patent_invoice_in_id');

        $financeFigures = app(\App\Services\FinanceFigures::class);
        $invoiceRows = $invoices->map(function (PatentInvoiceIn $invoice) use ($settlements, $financeFigures) {
            $total = (float) ($invoice->total_bcy ?? $invoice->invoice_amount ?? 0);
            $settlement = $settlements->get($invoice->id);
            $received = round((float) ($settlement?->received ?? 0), 2);
            $tds = round((float) ($settlement?->tds ?? 0), 2);
            $application = $invoice->project?->application_number ?: $invoice->patent_office_application_number;
            $uin = (string) ($invoice->invoice_uin ?: $invoice->zoho_number ?: $invoice->docket_number ?: '—');

            return [
                'document_type' => 'Invoice',
                'UIN' => $uin,
                'Application Number' => (string) ($application ?: ''),
                'total_amount' => round($total, 2),
                'amount_received' => $received,
                'tds' => $tds,
                // Keep this report aligned with the dashboard and Financial Suite:
                // balance_due is the register authority, not a second settlement calculation.
                'balance' => $financeFigures->registerInvoiceBalance($invoice),
            ];
        });

        $quoteRows = $quotes->map(function (PatentInvoiceIn $quote) use ($settlements) {
            $state = \App\Services\QuoteFirst::paidState($quote);
            $settlement = $settlements->get($quote->id);
            $tds = round((float) ($settlement?->tds ?? 0), 2);
            $application = $quote->project?->application_number ?: $quote->patent_office_application_number;
            $uin = (string) ($quote->invoice_uin ?: $quote->zoho_number ?: $quote->docket_number ?: '—');
            $total = round((float) $state['total'], 2);
            $received = round((float) $state['received'], 2);

            return [
                'document_type' => 'Open Quote',
                'UIN' => $uin,
                'Application Number' => (string) ($application ?: ''),
                'total_amount' => $total,
                'amount_received' => $received,
                'tds' => $tds,
                // Open quotes are receivables before invoicing; their due amount is total minus
                // recorded quote receipts, matching FinanceFigures::openQuoteReceivables().
                'balance' => round(max(0, (float) $state['due']), 2),
            ];
        });

        $rows = $invoiceRows->concat($quoteRows)->values();

        return $this->collectionPaginatedResponse('finance-uin', $rows, $perPage, $page);
    }

    private function hrmsReport($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to): array
    {
        // This report mixes HR data (attendance/leave — HR's domain) with a
        // payroll figure (latest_net_pay). Strip the payroll columns for
        // anyone outside User::PAYROLL_ACCESS_ROLES rather than blocking the
        // whole report, so HR keeps attendance/leave visibility.
        $canSeePayroll = in_array($user->role, \App\Models\User::PAYROLL_ACCESS_ROLES, true);

        $query = Employee::with('department', 'designation', 'user');
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $employeeIds = $paginator->getCollection()->pluck('id')->all();

        $attendance = DB::table('attendances')
            ->selectRaw("
                employee_id,
                SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) AS present_days,
                SUM(CASE WHEN status = 'Half Day' THEN 1 ELSE 0 END) AS half_days,
                SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) AS absent_days
            ")
            ->whereIn('employee_id', $employeeIds);
        $this->applyDateRange($attendance, 'attendance_date', $from, $to);
        $attendance = $attendance->groupBy('employee_id')->get()->keyBy('employee_id');

        $leaveFrom = $from?->toDateString() ?? '1900-01-01';
        $leaveTo = $to?->toDateString() ?? '9999-12-31';
        $leave = DB::table('leave_requests')
            ->selectRaw(
                'employee_id, COALESCE(SUM((LEAST(to_date, ?::date) - GREATEST(from_date, ?::date)) + 1), 0) AS approved_leave_days',
                [$leaveTo, $leaveFrom],
            )
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'Approved')
            ->when($from, fn ($q) => $q->whereDate('to_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->whereDate('from_date', '<=', $to->toDateString()))
            ->groupBy('employee_id')
            ->get()
            ->keyBy('employee_id');

        $payroll = DB::table('payslips as ps')
            ->join('payroll_runs as pr', 'pr.id', '=', 'ps.payroll_run_id')
            ->select('ps.employee_id', 'ps.lop_days', 'ps.net_pay', 'pr.period', 'pr.status')
            ->whereIn('ps.employee_id', $employeeIds)
            ->when($from, fn ($q) => $q->whereDate('pr.period', '>=', $from->copy()->startOfMonth()->toDateString()))
            ->when($to, fn ($q) => $q->whereDate('pr.period', '<=', $to->copy()->startOfMonth()->toDateString()))
            ->orderByDesc('pr.period')
            ->get()
            ->unique('employee_id')
            ->keyBy('employee_id');

        $rows = $paginator->getCollection()->map(function ($employee) use ($attendance, $leave, $payroll, $canSeePayroll) {
            $attendanceRow = $attendance->get($employee->id);
            $leaveRow = $leave->get($employee->id);
            $payrollRow = $payroll->get($employee->id);

            $row = [
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'department' => $employee->department?->name,
                'designation' => $employee->designation?->title,
                'employment_status' => $employee->employment_status,
                'present_days' => (int) ($attendanceRow->present_days ?? 0),
                'half_days' => (int) ($attendanceRow->half_days ?? 0),
                'absent_days' => (int) ($attendanceRow->absent_days ?? 0),
                'approved_leave_days' => (float) ($leaveRow->approved_leave_days ?? 0),
            ];

            if ($canSeePayroll) {
                $row['latest_payroll_period'] = $payrollRow->period ?? null;
                $row['latest_payroll_status'] = $payrollRow->status ?? null;
                $row['latest_net_pay'] = $payrollRow->net_pay ?? null;
                $row['lop_days'] = $payrollRow->lop_days ?? null;
            }

            return $row;
        });

        return $this->paginatedResponse('hrms', $rows, $paginator, $perPage);
    }

    private function payrollCostSummary(int $perPage, int $page, ?Carbon $from, ?Carbon $to): array
    {
        $query = \App\Models\PayrollRun::query()->orderByDesc('period');
        $this->applyDateRange($query, 'period', $from, $to);
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()->map(fn ($run) => [
            'period' => $run->period,
            'status' => $run->status,
            'employee_count' => $run->employee_count,
            'gross_total' => (float) $run->gross_total,
            'deductions_total' => (float) $run->deductions_total,
            'net_total' => (float) $run->net_total,
        ]);

        return $this->paginatedResponse('payroll-cost-summary', $rows, $paginator, $perPage);
    }

    private function tdsPfEsiSummary(int $perPage, int $page, ?Carbon $from, ?Carbon $to): array
    {
        $query = DB::table('payslips as ps')
            ->join('payroll_runs as pr', 'pr.id', '=', 'ps.payroll_run_id')
            ->selectRaw('
                pr.id as payroll_run_id,
                pr.period,
                pr.status,
                COUNT(ps.id) as employee_count,
                COALESCE(SUM(ps.tds), 0) as total_tds,
                COALESCE(SUM(ps.pf_employee), 0) as total_pf,
                COALESCE(SUM(ps.esi_employee), 0) as total_esi,
                COALESCE(SUM(ps.professional_tax), 0) as total_professional_tax,
                COALESCE(SUM(ps.educational_cess), 0) as total_educational_cess
            ')
            ->groupBy('pr.id', 'pr.period', 'pr.status')
            ->orderByDesc('pr.period');
        $this->applyDateRange($query, 'pr.period', $from, $to);

        $all = collect($query->get());
        $rows = $all->map(fn ($row) => [
            'period' => $row->period,
            'status' => $row->status,
            'employee_count' => (int) $row->employee_count,
            'total_tds' => (float) $row->total_tds,
            'total_pf' => (float) $row->total_pf,
            'total_esi' => (float) $row->total_esi,
            'total_professional_tax' => (float) $row->total_professional_tax,
            'total_educational_cess' => (float) $row->total_educational_cess,
        ]);

        return $this->collectionPaginatedResponse('tds-pf-esi-summary', $rows, $perPage, $page);
    }

    private function ipDeadline($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $from ??= now()->startOfDay();

        $projectQuery = Project::with('client', 'patentApplication')->whereNotNull('hard_deadline');
        $this->applyDateRange($projectQuery, 'hard_deadline', $from, $to);
        $projectQuery->when($clientCode, fn ($q) => $q->whereHas('client', fn ($client) => $client->where('client_code', $clientCode)));
        if (self::caseScoped($user)) {
            \App\Support\DataAccess::scopeManagedCases($projectQuery, $user);
        } elseif ($user->isGalvanizer()) {
            $user->applyProjectScope($projectQuery);
        }

        $rows = $projectQuery->get()->map(fn ($project) => [
            'source' => 'Matter hard deadline',
            'project_code' => $project->project_code,
            'client_code' => $project->client?->client_code,
            'application_number' => $project->application_number ?? $project->patentApplication?->application_number,
            'project_name' => $project->project_name,
            'client' => $project->client?->company_name,
            'project_type' => $project->project_type,
            'deadline' => $project->hard_deadline,
            'days_left' => Carbon::parse($project->hard_deadline)->diffInDays(now(), false) * -1,
            'urgency' => $project->urgency,
            'status' => $project->status,
        ]);

        $docketQuery = DocketDeadline::current()->with(['project.client'])
            ->whereNotIn('status', ['Completed', 'Waived']);
        $this->applyDateRange($docketQuery, 'due_date', $from, $to);
        $docketQuery->when($clientCode, fn ($q) => $q->whereHas('project.client', fn ($client) => $client->where('client_code', $clientCode)));
        if (self::caseScoped($user)) {
            $docketQuery->whereHas('project', fn ($q) => \App\Support\DataAccess::scopeManagedCases($q, $user));
        } elseif ($user->isGalvanizer()) {
            $docketQuery->whereHas('project', fn ($q) => $user->applyProjectScope($q));
        }
        $rows = $rows->concat($docketQuery->get()->map(fn ($deadline) => [
            'source' => 'Statutory docket deadline',
            'project_code' => $deadline->project?->project_code,
            'client_code' => $deadline->project?->client?->client_code,
            'application_number' => $deadline->project?->application_number,
            'project_name' => $deadline->title,
            'client' => $deadline->project?->client?->company_name,
            'project_type' => $deadline->legal_basis,
            'deadline' => $deadline->due_date?->toDateString(),
            'days_left' => $deadline->due_date ? now()->startOfDay()->diffInDays($deadline->due_date, false) : null,
            'urgency' => $deadline->risk_level,
            'status' => $deadline->status,
        ]));

        $renewalQuery = RenewalSchedule::with(['application.client', 'application.projects'])
            ->whereNotIn('status', ['Paid', 'Waived', 'Lapsed']);
        $this->applyDateRange($renewalQuery, 'due_date', $from, $to);
        $renewalQuery->when($clientCode, fn ($q) => $q->whereHas('application.client', fn ($client) => $client->where('client_code', $clientCode)));
        if (self::caseScoped($user)) {
            $renewalQuery->whereHas('application.projects', fn ($q) => \App\Support\DataAccess::scopeManagedCases($q, $user));
        } elseif ($user->isGalvanizer()) {
            $renewalQuery->whereHas('application.projects', fn ($q) => $user->applyProjectScope($q));
        }
        $rows = $rows->concat($renewalQuery->get()->map(function ($renewal) {
            $project = $renewal->application?->projects?->first();
            return [
                'source' => 'Patent renewal fee',
                'project_code' => $project?->project_code,
                'client_code' => $renewal->application?->client?->client_code,
                'application_number' => $renewal->application?->application_number,
                'project_name' => $renewal->display_label,
                'client' => $renewal->application?->client?->company_name,
                'project_type' => $renewal->application?->jurisdiction,
                'deadline' => $renewal->due_date?->toDateString(),
                'days_left' => $renewal->due_date ? now()->startOfDay()->diffInDays($renewal->due_date, false) : null,
                'urgency' => $renewal->due_date?->isBefore(now()->addDays(30)) ? 'High' : 'Normal',
                'status' => $renewal->status,
            ];
        }));

        return $this->collectionPaginatedResponse(
            'ip-deadline',
            $rows->sortBy('deadline')->values(),
            $perPage,
            $page,
        );
    }

    private function productivity($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to): array
    {
        $query = TimeEntry::with(['user', 'project.client', 'project.patentApplication', 'task', 'approvedBy']);
        $this->applyDateRange($query, 'entry_date', $from, $to);
        if (self::caseScoped($user)) {
            $query->whereHas('project', fn ($q) => \App\Support\DataAccess::scopeManagedCases($q, $user));
        } elseif ($user->isGalvanizer()) {
            $query->whereHas('project', fn ($q) => $user->applyProjectScope($q));
        }
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $rows = $paginator->getCollection()->map(fn ($entry) => [
            'entry_date' => $entry->entry_date?->toDateString(),
            'employee' => $entry->user?->name,
            'project_code' => $entry->project?->project_code,
            'client_code' => $entry->project?->client?->client_code,
            'application_number' => $entry->project?->application_number ?? $entry->project?->patentApplication?->application_number,
            'title' => $entry->project?->project_name,
            'task_title' => $entry->task?->title,
            'hours_logged' => $entry->duration_hours,
            'billable' => $entry->billable ? 'Yes' : 'No',
            'status' => $entry->status,
            'approved_by' => $entry->approvedBy?->name,
            'description' => $entry->description,
        ]);

        return $this->paginatedResponse('productivity', $rows, $paginator, $perPage);
    }

    private function trackerWorkload($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to): array
    {
        $params = [];
        $rangeSql = $this->trackerDateSql($from, $to, $params);
        $circleSql = $this->trackerCircleSql($user);

        $rows = collect(DB::select("
            SELECT u.name AS team_member,
                   SUM(is_pcm) AS pcm_cases,
                   SUM(is_scm) AS scm_cases,
                   SUM(is_pr) AS pr_cases,
                   SUM(is_pcm + is_scm + is_pr) AS total_cases,
                   SUM(is_overdue) AS overdue
            FROM (
                SELECT pcm_id AS uid, 1 AS is_pcm, 0 AS is_scm, 0 AS is_pr,
                       CASE WHEN delivery_due_date < CURRENT_DATE THEN 1 ELSE 0 END AS is_overdue
                FROM tracker_rows
                WHERE pcm_id IS NOT NULL {$rangeSql} {$circleSql}
                UNION ALL
                SELECT scm_id AS uid, 0 AS is_pcm, 1 AS is_scm, 0 AS is_pr,
                       CASE WHEN delivery_due_date < CURRENT_DATE THEN 1 ELSE 0 END AS is_overdue
                FROM tracker_rows
                WHERE scm_id IS NOT NULL {$rangeSql} {$circleSql}
                UNION ALL
                SELECT pr_id AS uid, 0 AS is_pcm, 0 AS is_scm, 1 AS is_pr,
                       CASE WHEN delivery_due_date < CURRENT_DATE THEN 1 ELSE 0 END AS is_overdue
                FROM tracker_rows
                WHERE pr_id IS NOT NULL {$rangeSql} {$circleSql}
            ) t
            JOIN users u ON u.id = t.uid
            GROUP BY u.id, u.name
            ORDER BY total_cases DESC
        ", array_merge($params, $params, $params)))->map(fn ($row) => [
            'Team Member' => $row->team_member,
            'Total Cases' => (int) $row->total_cases,
            'PCM Cases' => (int) $row->pcm_cases,
            'SCM Cases' => (int) $row->scm_cases,
            'PR Cases' => (int) $row->pr_cases,
            'Overdue' => (int) $row->overdue,
        ]);

        return $this->collectionPaginatedResponse('tracker-workload', $rows, $perPage, $page);
    }

    private function overdueCases($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $query = TrackerRow::with(['pcmUser:id,name', 'scmUser:id,name', 'prUser:id,name', 'project.client', 'project.patentApplication'])
            ->whereNotNull('delivery_due_date')
            ->whereDate('delivery_due_date', '<', now()->toDateString())
            ->orderBy('delivery_due_date');
        $this->applyDateRange($query, 'delivery_due_date', $from, $to);
        $query->when($clientCode, fn ($q) => $q->whereHas('project.client', fn ($client) => $client->where('client_code', $clientCode)));
        if ($user->isGalvanizer()) {
            $query->whereIn('circle_id', $this->allowedTrackerCircleIds($user));
        } elseif (self::caseScoped($user)) {
            $query->whereHas('project', fn ($q) => \App\Support\DataAccess::scopeManagedCases($q, $user));
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $rows = $paginator->getCollection()->map(fn ($row) => [
            'Docket #' => $row->docket_number ?? '—',
            'Client Code' => $row->project?->client?->client_code ?? '—',
            'Case Code' => $row->project?->project_code ?? '—',
            'Title' => $row->project?->project_name ?? '—',
            'Application Number' => $row->project?->application_number ?? $row->project?->patentApplication?->application_number ?? '',
            'Client' => $row->client_name ?? '—',
            'Record Type' => $row->record_type ?? '—',
            'PCM' => $row->pcmUser?->name ?? '—',
            'SCM' => $row->scmUser?->name ?? '—',
            'PR' => $row->prUser?->name ?? '—',
            'Due Date' => $row->delivery_due_date?->toDateString() ?? '—',
            'Days Overdue' => $row->delivery_due_date ? (int) Carbon::parse($row->delivery_due_date)->diffInDays(now()) : 0,
            'Status' => $row->status ?? '—',
            'Payment' => $row->payment_status ?? '—',
        ]);

        return $this->paginatedResponse('overdue-cases', $rows, $paginator, $perPage);
    }

    private function deadlineForecast($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $from ??= now()->startOfDay();
        $to ??= now()->addDays(60)->endOfDay();
        $query = TrackerRow::with(['pcmUser:id,name', 'project.client', 'project.patentApplication'])
            ->whereNotNull('delivery_due_date')
            ->whereDate('delivery_due_date', '>=', now()->toDateString())
            ->orderBy('delivery_due_date');
        $this->applyDateRange($query, 'delivery_due_date', $from, $to);
        $query->when($clientCode, fn ($q) => $q->whereHas('project.client', fn ($client) => $client->where('client_code', $clientCode)));
        if ($user->isGalvanizer()) {
            $query->whereIn('circle_id', $this->allowedTrackerCircleIds($user));
        } elseif (self::caseScoped($user)) {
            $query->whereHas('project', fn ($q) => \App\Support\DataAccess::scopeManagedCases($q, $user));
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $rows = $paginator->getCollection()->map(fn ($row) => [
            'Docket #' => $row->docket_number ?? '—',
            'Client Code' => $row->project?->client?->client_code ?? '—',
            'Case Code' => $row->project?->project_code ?? '—',
            'Title' => $row->project?->project_name ?? '—',
            'Application Number' => $row->project?->application_number ?? $row->project?->patentApplication?->application_number ?? '',
            'Client' => $row->client_name ?? '—',
            'Record Type' => $row->record_type ?? '—',
            'PCM' => $row->pcmUser?->name ?? '—',
            'Due Date' => $row->delivery_due_date?->toDateString() ?? '—',
            'Days Left' => $row->delivery_due_date ? (int) Carbon::parse($row->delivery_due_date)->diffInDays(now()) : '—',
            'Status' => $row->status ?? '—',
            '% Complete' => ($row->percentage_of_completion ?? 0) . '%',
            'Payment' => $row->payment_status ?? '—',
        ]);

        return $this->paginatedResponse('deadline-forecast', $rows, $paginator, $perPage);
    }

    private function paymentCollection($user, int $perPage, int $page, ?Carbon $from, ?Carbon $to, ?string $clientCode): array
    {
        $data = app(\App\Services\Reports\PaymentReportData::class)->build($user, $from, $to, $this->clientIdFor($clientCode));
        $rows = collect($data['pending'])->map(fn ($r) => [
            'Type' => $r['type'] ?? 'Invoice', 'Invoice' => $r['invoice'], 'Client' => $r['client'], 'Client code' => $r['client_code'], 'Contact' => $r['contact'],
            'Email' => $r['email'], 'Phone' => $r['phone'], 'Due date' => $r['due_date'], 'Days overdue' => $r['days_overdue'],
            'Status' => $r['status'], 'Billed' => $r['billed'], 'Balance' => $r['balance'], 'Last follow-up' => $r['follow_up'],
        ]);

        return $this->collectionPaginatedResponse('payment-collection', $rows, $perPage, $page) + ['summary' => $data['summary']];
    }

    private function clientIdFor(?string $clientCode): ?int
    {
        return $clientCode ? Client::query()->where('client_code', $clientCode)->value('id') : null;
    }

    /**
     * Signed, letterhead export of Payment Collection / Financial Summary: Excel (tabs, charts,
     * filter dropdowns), CSV (one consolidated sheet) or PDF (data sheet with charts).
     */
    /** Report types whose exports are rendered on the server (letterhead, charts, signature). */
    public const SIGNED_TYPES = ['payment-collection', 'financial-summary'];

    /** PDF keeps to a size dompdf lays out comfortably; Excel and CSV always carry every row. */
    private const PDF_LIMITS = ['pending' => 150, 'payments' => 150, 'waivers' => 100, 'by_client' => 60, 'invoices' => 150];

    /**
     * Any report, downloaded straight from the report module on the letterhead: PDF (data sheet),
     * Excel (Summary with chart + data tabs with filter dropdowns) or CSV, signed with the
     * generator's signature PIN or marked as an unsigned draft. Payment Collection / Financial
     * Summary use the register-based payment data; every other report its rows.
     */
    public function download(Request $request, \App\Services\Reports\PaymentReportData $reportData, \App\Services\Reports\ReportSigner $signer)
    {
        [$export, $data] = $this->createExport($request, $reportData, $signer);

        return $this->renderExport($request, $export, $data, (string) $request->input('file'));
    }

    /**
     * Build a report and save it to the user's Reports history (signed when a PIN is given).
     * Shared by the Reports tab and the Claude connector (App\Ai\Tools\GenerateReport).
     *
     * @return array{0: ReportExport, 1: array}
     */
    public function createExport(Request $request, \App\Services\Reports\PaymentReportData $reportData, \App\Services\Reports\ReportSigner $signer, array $extraFilters = []): array
    {
        $request->validate([
            'type' => ['required', Rule::in(array_keys(self::REPORT_ACCESS))],
            'file' => ['required', Rule::in(['xlsx', 'csv', 'pdf'])],
            'pin' => ['nullable', 'digits:4'],
        ]);
        @ini_set('memory_limit', '512M');
        [$type, $user, , , $from, $to, $clientCode] = $this->resolveContext($request);
        $file = (string) $request->input('file');
        $filters = ['from_date' => $from?->toDateString(), 'to_date' => $to?->toDateString(), 'client_code' => $clientCode] + $extraFilters;
        $buildData = function () use ($type, $user, $from, $to, $clientCode, $reportData): array {
            if ($type === 'dashboard-summary') {
                // The dashboard as at now: finance, deadline risk (us / client), actions, portfolio and tasks, each only where permitted.
                $data = app(\App\Services\Reports\DashboardReportData::class)->build($user, $this->clientIdFor($clientCode));
                $rowCount = collect(\App\Services\Reports\DashboardReportData::tables($data['dashboard']))->sum(fn ($t) => count($t['rows']));
            } elseif (in_array($type, self::SIGNED_TYPES, true)) {
                $data = $reportData->build($user, $from, $to, $this->clientIdFor($clientCode));
                $rowCount = count($data['pending']) + count($data['payments']) + count($data['invoices']);
            } else {
                $data = array_values($this->buildCompleteReportPayload($type, $user, $from, $to, $clientCode)['rows']);
                $rowCount = count($data);
            }

            return ['data' => $data, 'row_count' => $rowCount];
        };

        $create = function () use ($buildData, $request, $user, $type, $file, $filters, $signer): array {
            $built = $buildData();
            $data = (array) $built['data'];
            $rowCount = (int) $built['row_count'];
            $export = ReportExport::create([
                'generated_by_id' => $user->id, 'report_type' => $type, 'report_name' => self::REPORT_NAMES[$type] ?? $type,
                'format' => $file === 'xlsx' ? 'EXCEL' : strtoupper($file), 'filters' => $filters,
                'row_count' => $rowCount, 'snapshot' => $data,
            ]);
            if ($request->filled('pin')) {
                $signer->sign($export, $data, $user, (string) $request->input('pin'));
            }

            return [$export, $data];
        };

        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        if ($idempotencyKey === '') {
            return $create();
        }
        abort_if(strlen($idempotencyKey) > 128 || ! preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotencyKey), 422, 'Invalid Idempotency-Key.');
        $requestHash = hash('sha256', serialize([
            'type' => $type, 'file' => $file, 'filters' => $filters, 'signed' => $request->filled('pin'),
        ]));

        return $this->withIdempotency($user, $idempotencyKey, $requestHash, $create);
    }

    /**
     * Reuse the export created for a retried request and serialize concurrent submissions.
     *
     * @param callable(): array{0: ReportExport, 1: array} $producer
     * @return array{0: ReportExport, 1: array}
     */
    private function withIdempotency(\App\Models\User $user, string $idempotencyKey, string $requestHash, callable $producer): array
    {
        $cacheKey = 'reports:idempotency:'.$user->id.':'.hash('sha256', $idempotencyKey);
        $recentKey = 'reports:recent:'.$user->id.':'.$requestHash;
        $recentExportId = Cache::get($recentKey);
        if ($recentExportId) {
            $export = ReportExport::where('generated_by_id', $user->id)->find((int) $recentExportId);
            if ($export) {
                return [$export, (array) ($export->snapshot ?? [])];
            }
            Cache::forget($recentKey);
        }
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['export_id'], $cached['request_hash'])) {
            abort_if(! hash_equals((string) $cached['request_hash'], $requestHash), 409, 'This Idempotency-Key was already used for a different report request.');
            $export = ReportExport::where('generated_by_id', $user->id)->find((int) $cached['export_id']);
            if ($export) {
                return [$export, (array) ($export->snapshot ?? [])];
            }
            Cache::forget($cacheKey);
        }

        // Lock the normalized request, not only the browser's key: two tabs that start the
        // same report with different keys must still not build two identical exports together.
        $lock = Cache::lock($recentKey.':lock', 120);
        if (! $lock->get()) {
            throw new HttpResponseException(response()->json([
                'message' => 'This report request is already being processed. Please wait a moment.',
                'retry_after' => 2,
            ], 409, ['Retry-After' => '2']));
        }

        try {
            $recentExportId = Cache::get($recentKey);
            if ($recentExportId) {
                $export = ReportExport::where('generated_by_id', $user->id)->find((int) $recentExportId);
                if ($export) {
                    Cache::put($cacheKey, ['export_id' => $export->id, 'request_hash' => $requestHash], now()->addMinutes(10));

                    return [$export, (array) ($export->snapshot ?? [])];
                }
                Cache::forget($recentKey);
            }
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['export_id'], $cached['request_hash'])) {
                abort_if(! hash_equals((string) $cached['request_hash'], $requestHash), 409, 'This Idempotency-Key was already used for a different report request.');
                $export = ReportExport::where('generated_by_id', $user->id)->find((int) $cached['export_id']);
                if ($export) {
                    return [$export, (array) ($export->snapshot ?? [])];
                }
            }

            [$export, $data] = $producer();
            Cache::put($cacheKey, ['export_id' => $export->id, 'request_hash' => $requestHash], now()->addMinutes(10));
            Cache::put($recentKey, $export->id, now()->addSeconds(30));

            return [$export, $data];
        } finally {
            $lock->release();
        }
    }

    /** The report types and names a user may run (Claude connector: list_reports). @return array<string, string> */
    public static function availableTo(\App\Models\User $user): array
    {
        return collect(self::REPORT_NAMES)->filter(fn ($name, $type) => self::allowedFor($user, $type))->all();
    }

    /** Download a saved report again from its snapshot (keeps its signature; can be signed now). */
    public function downloadHistory(Request $request, int $id, \App\Services\Reports\PaymentReportData $reportData, \App\Services\Reports\ReportSigner $signer)
    {
        $request->validate(['file' => ['required', Rule::in(['xlsx', 'csv', 'pdf'])], 'pin' => ['nullable', 'digits:4']]);
        @ini_set('memory_limit', '512M');
        $user = $request->user();
        $export = ReportExport::where('generated_by_id', $user->id)->findOrFail($id);
        abort_unless(self::allowedFor($user, (string) $export->report_type), 403, 'Forbidden');
        $prepare = function () use ($request, $user, $export, $reportData, $signer): array {
            $data = (array) ($export->snapshot ?? []);
            if (in_array($export->report_type, self::SIGNED_TYPES, true) && ! isset($data['summary'])) {
                // Saved before the register-based version: rebuild from the same filters (no signature on it yet).
                $f = $export->filters ?? [];
                $data = $reportData->build($user, ! empty($f['from_date']) ? Carbon::parse($f['from_date'])->startOfDay() : null,
                    ! empty($f['to_date']) ? Carbon::parse($f['to_date'])->endOfDay() : null, $this->clientIdFor($f['client_code'] ?? null));
                if (! $this->signatureFor($export)) {
                    $export->update(['snapshot' => $data]);
                }
            }
            if ($request->filled('pin') && ! $signer->find((string) $this->signatureFor($export)?->verification_code)) {
                $signer->sign($export, $data, $request->user(), (string) $request->input('pin'));
            }

            return [$export, $data];
        };
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        if ($idempotencyKey !== '') {
            abort_if(strlen($idempotencyKey) > 128 || ! preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotencyKey), 422, 'Invalid Idempotency-Key.');
            $requestHash = hash('sha256', serialize(['history_id' => $id, 'file' => $request->input('file'), 'signed' => $request->filled('pin')]));
            [$export, $data] = $this->withIdempotency($user, $idempotencyKey, $requestHash, $prepare);
        } else {
            [$export, $data] = $prepare();
        }

        return $this->renderExport($request, $export, $data, (string) $request->input('file'));
    }

    private function signatureFor(ReportExport $export): ?\App\Models\InternalDocumentSignature
    {
        return \App\Models\InternalDocumentSignature::with('signedBy:id,name')
            ->where('document_type', \App\Services\Reports\ReportSigner::DOCUMENT_TYPE)->where('document_id', $export->id)->first();
    }

    /** Render one export and remember the fingerprint of the exact file when it is signed (for the public file check). */
    private function renderExport(Request $request, ReportExport $export, array $data, string $file)
    {
        return app(\App\Services\IssuedFileRegistry::class)->capture($this->renderExportFile($request, $export, $data, $file), $this->signatureFor($export), $file);
    }

    /** Render one export (PDF / Excel / CSV) with its signature, if any. */
    private function renderExportFile(Request $request, ReportExport $export, array $data, string $file)
    {
        $user = $request->user();
        $signed = $this->signatureFor($export);
        $seal = app(\App\Services\Reports\SignatureSeal::class);
        $signature = $signed ? [
            'name' => app(\App\Services\Reports\ReportSigner::class)->signerName($signed) ?? $user->name, 'role' => ucwords(str_replace('_', ' ', (string) $signed->signer_role)),
            'at' => $signed->signed_at?->timezone('Asia/Kolkata')->format('d M Y, H:i').' IST', 'code' => $signed->verification_code,
            'url' => rtrim((string) config('app.url'), '/').'/verify/'.$signed->verification_code,
        ] : null;
        AuditLog::create(['user_id' => $user->id, 'action' => 'report_download', 'subject_type' => 'ReportExport', 'subject_id' => $export->id,
            'metadata' => ['type' => $export->report_type, 'file' => $file, 'signed' => (bool) $signature, 'filters' => $export->filters],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        $title = $export->report_name;
        $head = app(\App\Services\Letterhead::class)->get();
        $clientCode = $export->filters['client_code'] ?? null;
        $name = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $title), '-').'-'.$export->created_at->format('Y-m-d').($clientCode ? "-{$clientCode}" : '');
        $sealUri = $seal->dataUri((bool) $signature);

        if (isset($data['dashboard'])) {
            return $this->renderDashboard($data['dashboard'], $file, $name, $title, $head, $signature, $seal);
        }
        if (! isset($data['summary'])) {
            return $this->renderGeneric($export, array_values($data), $file, $name, $title, $head, $signature, $seal);
        }
        if ($file === 'pdf') {
            $cut = [];
            $pdfData = $data;
            foreach (self::PDF_LIMITS as $key => $limit) {
                $rows = $data[$key] ?? [];
                $cut[$key] = max(0, count($rows) - $limit);
                $pdfData[$key] = array_slice($rows, 0, $limit);
            }
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::setOptions(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true])
                ->loadView('pdf.payment-report', ['title' => $title, 'data' => $pdfData, 'cut' => $cut, 'letterhead' => $head,
                    'signature' => $signature, 'seal' => $sealUri, 'financialSummary' => $export->report_type === 'financial-summary'])
                ->setPaper('a4', 'landscape');

            return $pdf->download("{$name}.pdf");
        }
        if ($file === 'xlsx') {
            $bytes = app(\App\Services\Reports\ExcelReport::class)->render($title, $data, $head, $signature, $export->report_type === 'financial-summary', $seal->png((bool) $signature));

            return response($bytes, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
            ]);
        }

        return response()->streamDownload(function () use ($data, $signature, $head) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");   // Excel reads UTF-8 (₹, names) correctly
            fputcsv($out, ['S.No.', 'Row type', 'Date', 'Invoice', 'Client', 'Client code', 'Contact', 'Email', 'Phone', 'Due date', 'Days overdue', 'Status', 'Billed', 'Received', 'Waived', 'Balance', 'Payment amount', 'Mode / reason', 'Note'], ',', '"', '');
            foreach ($data['pending'] as $r) {
                fputcsv($out, [$r['serial_no'] ?? '', 'Pending', $r['invoice_date'], $r['invoice'], $r['client'], $r['client_code'], $r['contact'], $r['email'], $r['phone'], $r['due_date'], $r['days_overdue'], $r['status'], $r['billed'], $r['received'], $r['waived'], $r['balance'], '', '', $r['follow_up']], ',', '"', '');
            }
            foreach ($data['payments'] as $p) {
                fputcsv($out, [$p['serial_no'] ?? '', 'Payment', $p['date'], $p['invoice'], $p['client'], $p['client_code'], '', '', '', '', '', '', '', '', '', '', $p['amount'], $p['mode'], $p['source']], ',', '"', '');
            }
            foreach ($data['waivers'] as $w) {
                fputcsv($out, [$w['serial_no'] ?? '', 'Waiver', $w['date'], $w['invoice'], $w['client'], $w['client_code'], '', '', '', '', '', '', '', '', $w['amount'], '', '', $w['reason'], $w['approved_by']], ',', '"', '');
            }
            fputcsv($out, [], ',', '"', '');
            fputcsv($out, [$signature ? "Digitally signed by {$signature['name']} ({$signature['role']}) on {$signature['at']} - verification code {$signature['code']} - {$signature['url']}" : 'UNSIGNED DRAFT'], ',', '"', '');
            fputcsv($out, [$head['company_name'].' - '.$head['address'].' - '.$head['phone'].' - '.$head['web']], ',', '"', '');
            fclose($out);
        }, "{$name}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** The dashboard report: letterhead PDF (key figures, charts, tables), Excel (Summary with charts + one sheet per table) or CSV (stacked tables), with the seal. */
    private function renderDashboard(array $d, string $file, string $name, string $title, array $head, ?array $signature, \App\Services\Reports\SignatureSeal $seal)
    {
        if ($file === 'pdf') {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::setOptions(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true])
                ->loadView('pdf.dashboard-report', ['title' => $title, 'd' => $d, 'letterhead' => $head, 'signature' => $signature, 'seal' => $seal->dataUri((bool) $signature)])
                ->setPaper('a4', 'landscape');

            return $pdf->download("{$name}.pdf");
        }
        if ($file === 'xlsx') {
            return response(app(\App\Services\Reports\DashboardExcel::class)->render($title, $d, $head, $signature, $seal->png((bool) $signature)), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
            ]);
        }

        return response()->streamDownload(function () use ($d, $signature, $head, $title) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [$title, 'Client: '.$d['client'], 'As at '.now()->format('d M Y H:i')], ',', '"', '');
            foreach (\App\Services\Reports\DashboardReportData::tables($d) as $t) {
                fputcsv($out, [], ',', '"', '');
                fputcsv($out, [$t['name']], ',', '"', '');
                fputcsv($out, $t['columns'], ',', '"', '');
                foreach ($t['rows'] as $row) {
                    fputcsv($out, array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), $row), ',', '"', '');
                }
            }
            fputcsv($out, [], ',', '"', '');
            fputcsv($out, [$signature ? "Digitally signed by {$signature['name']} ({$signature['role']}) on {$signature['at']} - verification code {$signature['code']} - {$signature['url']}" : 'UNSIGNED DRAFT'], ',', '"', '');
            fputcsv($out, [$head['company_name'].' - '.$head['address'].' - '.$head['phone'].' - '.$head['web']], ',', '"', '');
            fclose($out);
        }, "{$name}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Any non-payment report: letterhead PDF / Excel (Summary + Data) / CSV with the seal. */
    private function renderGeneric(ReportExport $export, array $rows, string $file, string $name, string $title, array $head, ?array $signature, \App\Services\Reports\SignatureSeal $seal)
    {
        $generic = app(\App\Services\Reports\GenericReport::class);
        $filters = $export->filters ?? [];
        if ($file === 'pdf') {
            $shape = $generic->shape($rows);
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::setOptions(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true])
                ->loadView('pdf.generic-report', [
                    'title' => $title, 'rows' => array_slice($rows, 0, \App\Services\Reports\GenericReport::PDF_ROW_LIMIT),
                    'cut' => max(0, count($rows) - \App\Services\Reports\GenericReport::PDF_ROW_LIMIT), 'total' => count($rows),
                    'columns' => $shape['columns'], 'numeric' => array_keys($shape['totals']), 'totals' => $shape['totals'],
                    'filterLine' => $generic->filterLine($filters), 'letterhead' => $head, 'signature' => $signature, 'seal' => $seal->dataUri((bool) $signature),
                ])
                ->setPaper('a4', count($shape['columns']) <= 5 ? 'portrait' : 'landscape');

            return $pdf->download("{$name}.pdf");
        }
        if ($file === 'xlsx') {
            return response($generic->excel($title, $rows, $filters, $head, $signature, $seal->png((bool) $signature)), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
            ]);
        }

        return response()->streamDownload(function () use ($rows, $generic, $signature, $head) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $columns = $generic->shape($rows)['columns'];
            fputcsv($out, array_map([\App\Services\Reports\GenericReport::class, 'heading'], $columns), ',', '"', '');
            foreach ($rows as $r) {
                fputcsv($out, array_map(fn ($c) => is_scalar($r[$c] ?? null) || ($r[$c] ?? null) === null ? ($r[$c] ?? '') : json_encode($r[$c]), $columns), ',', '"', '');
            }
            fputcsv($out, [], ',', '"', '');
            fputcsv($out, [$signature ? "Digitally signed by {$signature['name']} ({$signature['role']}) on {$signature['at']} - verification code {$signature['code']} - {$signature['url']}" : 'UNSIGNED DRAFT'], ',', '"', '');
            fputcsv($out, [$head['company_name'].' - '.$head['address'].' - '.$head['phone'].' - '.$head['web']], ',', '"', '');
            fclose($out);
        }, "{$name}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Is a signed export intact? Rebuilds the fingerprint from the saved export data. */
    public function verify(Request $request, string $code, \App\Services\Reports\ReportSigner $signer, \App\Services\InternalDocumentSignatureService $signatures): JsonResponse
    {
        $signature = $signer->find(strtoupper(trim($code)));
        abort_unless($signature, 404, 'No signed report has this verification code.');
        $export = ReportExport::with('generatedBy:id,name')->findOrFail($signature->document_id);
        $intact = $signatures->verify($signature, $signer->fingerprint($export, (array) $export->snapshot));

        return response()->json([
            'valid' => $intact, 'report' => $export->report_name, 'format' => $export->format, 'filters' => $export->filters,
            'signed_by' => $signer->signerName($signature) ?? $export->generatedBy?->name, 'signer_role' => $signature->signer_role,
            'signed_at' => $signature->signed_at?->toDateTimeString(), 'rows' => $export->row_count,
        ]);
    }

    private function paginatedResponse(string $type, Collection $rows, $paginator, int $perPage): array
    {
        return [
            'type' => $type,
            'rows' => $rows->values()->all(),
            'total' => $paginator->total(),
            'per_page' => $perPage,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    private function collectionPaginatedResponse(string $type, Collection $rows, int $perPage, int $page): array
    {
        $total = $rows->count();

        return [
            'type' => $type,
            'rows' => $rows->forPage($page, $perPage)->values()->all(),
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => (int) ceil(max($total, 1) / $perPage),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    private function applyDateRange($query, string $column, ?Carbon $from, ?Carbon $to): void
    {
        if ($from) {
            $query->whereDate($column, '>=', $from->toDateString());
        }

        if ($to) {
            $query->whereDate($column, '<=', $to->toDateString());
        }
    }

    private function trackerDateSql(?Carbon $from, ?Carbon $to, array &$params): string
    {
        $sql = '';
        if ($from) {
            $sql .= ' AND delivery_due_date >= ?';
            $params[] = $from->toDateString();
        }
        if ($to) {
            $sql .= ' AND delivery_due_date <= ?';
            $params[] = $to->toDateString();
        }

        return $sql;
    }

    private function trackerCircleSql($user): string
    {
        if (self::caseScoped($user)) {
            return ' AND project_id IN (SELECT id FROM projects WHERE assigned_manager_id = '.((int) $user->id).' OR secondary_manager_id = '.((int) $user->id).')';
        }

        if (! $user->isGalvanizer()) {
            return '';
        }

        $ids = implode(',', array_map('intval', $this->allowedTrackerCircleIds($user)));

        return $ids !== '' ? " AND circle_id IN ({$ids})" : ' AND 1=0';
    }

    private function allowedTrackerCircleIds($user): array
    {
        if (! $user->isGalvanizer()) {
            return [];
        }

        return DB::table('tracker_circles')
            ->whereIn('slug', $user->galvanizerCircleSlugs())
            ->pluck('id')
            ->all();
    }

    private function applyProjectOperationalDateRange($query, ?Carbon $from, ?Carbon $to): void
    {
        if (! $from && ! $to) {
            return;
        }

        if ($from) {
            $date = $from->toDateString();
            $query->where(function ($q) use ($date) {
                $q->whereDate('hard_deadline', '>=', $date)
                    ->orWhere(function ($fallback) use ($date) {
                        $fallback->whereNull('hard_deadline')
                            ->whereDate('filing_date', '>=', $date);
                    })
                    ->orWhere(function ($fallback) use ($date) {
                        $fallback->whereNull('hard_deadline')
                            ->whereNull('filing_date')
                            ->whereDate('created_at', '>=', $date);
                    });
            });
        }

        if ($to) {
            $date = $to->toDateString();
            $query->where(function ($q) use ($date) {
                $q->whereDate('hard_deadline', '<=', $date)
                    ->orWhere(function ($fallback) use ($date) {
                        $fallback->whereNull('hard_deadline')
                            ->whereDate('filing_date', '<=', $date);
                    })
                    ->orWhere(function ($fallback) use ($date) {
                        $fallback->whereNull('hard_deadline')
                            ->whereNull('filing_date')
                            ->whereDate('created_at', '<=', $date);
                    });
            });
        }
    }

    /** Staff who see only their CM / SCM cases (not all-case roles, not galvanizers — they use their circle). */
    private static function caseScoped($user): bool
    {
        return ! \App\Support\DataAccess::seesAllCases($user) && ! $user->isGalvanizer() && ! $user->isClientRole();
    }
}
