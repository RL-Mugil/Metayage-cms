<?php

namespace App\Services\Reports;

use App\Models\Client;
use App\Models\Task;
use App\Models\User;
use App\Services\ActionItemService;
use App\Services\DeadlineRisk;
use App\Services\FinanceFigures;
use App\Support\ClientAccess;
use App\Support\DashboardScope;
use App\Support\DataAccess;
use App\Support\ServiceExplainer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The dashboard as a report: key figures, finance (billed vs collected, ageing, what is open), deadline risk
 * split between us and the client, what each side must do, the portfolio and tasks, for the signed / draft
 * PDF, Excel and CSV exports. Built from the same services as the dashboard so the numbers agree with it.
 *
 * A client's copy is about their own client only, shows only the sections their access boxes allow, and
 * never carries the firm's internal working (assignees, hours, rule codes).
 */
class DashboardReportData
{
    /** Row caps: the PDF stays readable, the sheets carry everything up to these. */
    private const LIMIT = 300;

    public function __construct(
        private readonly FinanceFigures $finance,
        private readonly DeadlineRisk $risk,
        private readonly ActionItemService $actions,
    ) {}

    /**
     * @return array{dashboard: array<string, mixed>}
     */
    public function build(User $user, ?int $clientId = null): array
    {
        $isClient = $user->isClientRole();
        $can = fn (string $box) => ! $isClient || ClientAccess::can($user, $box);
        $showFinance = $isClient ? $can('billing') : DataAccess::canOpenFinance($user);
        $showCases = $can('cases');
        $showTasks = $can('tasks');

        // A client is always scoped to their own client; staff may narrow to one client.
        $client = $isClient ? (request()->attributes->get('portal_client') ?? Client::forUser($user)) : ($clientId ? Client::find($clientId) : null);
        $scopeClientId = $client?->id;
        $projects = DashboardScope::activeProjects($user);
        if (! $isClient && $scopeClientId) {
            $projects->where('client_id', $scopeClientId);
        }
        $projectIds = $projects->pluck('id');

        $finance = $showFinance ? $this->finance($user, $isClient ? null : $scopeClientId) : null;
        $deadlines = $showCases ? $this->deadlines($user, $projectIds, $isClient) : null;
        $actions = $showCases ? $this->actions($user, $client, $projects) : null;
        $portfolio = $showCases ? $this->portfolio($user, $scopeClientId) : null;
        $tasks = $showTasks ? $this->tasks($user, $scopeClientId, $isClient) : null;

        $kpis = [['label' => 'Active cases', 'value' => $projectIds->count(), 'format' => 'number']];
        if ($finance) {
            $kpis[] = ['label' => 'Outstanding (incl. proformas)', 'value' => $finance['summary']['outstanding'], 'format' => 'inr'];
            $kpis[] = ['label' => 'Paid to date', 'value' => $finance['collection']['paid'], 'format' => 'inr'];
            $kpis[] = ['label' => 'Collection rate', 'value' => $finance['collection']['rate'], 'format' => 'percent'];
        }
        if ($deadlines) {
            $kpis[] = ['label' => 'Overdue deadlines', 'value' => $deadlines['summary']['overdue'], 'format' => 'number'];
        }
        if ($actions) {
            $kpis[] = ['label' => $isClient ? 'Waiting on you' : 'Waiting on us', 'value' => count($isClient ? $actions['on_client'] : $actions['on_us']), 'format' => 'number'];
        }

        return ['dashboard' => [
            'audience' => $isClient ? 'client' : 'staff',
            'client' => $client ? ($client->legal_name ?: $client->company_name).' ('.$client->client_code.')' : 'All clients',
            'generated_for' => $user->name,
            'kpis' => $kpis,
            'finance' => $finance,
            'deadlines' => $deadlines,
            'actions' => $actions,
            'portfolio' => $portfolio,
            'tasks' => $tasks,
        ]];
    }

    /**
     * The report as flat tables (one per sheet / block), the same for the PDF, Excel and CSV: each has a name,
     * column labels, rows of values and which columns are money.
     *
     * @param  array<string, mixed>  $d  the 'dashboard' part of build()
     * @return array<int, array{name: string, columns: array<int, string>, rows: array<int, array<int, mixed>>, money: array<int, int>}>
     */
    public static function tables(array $d): array
    {
        $client = ($d['audience'] ?? 'staff') === 'client';
        [$theirs, $ours] = $client ? ['you', 'us'] : ['client', 'us'];
        $out = [];
        $add = function (string $name, array $columns, array $rows, array $money = []) use (&$out) {
            $out[] = ['name' => $name, 'columns' => $columns, 'rows' => array_values($rows), 'money' => $money];
        };

        $add('Key figures', ['Figure', 'Value'], array_map(fn ($k) => [$k['label'], $k['value']], $d['kpis'] ?? []), []);
        if ($f = $d['finance'] ?? null) {
            $c = $f['collection'];
            $add('Collection rate', ['Part', 'Amount'], [
                ['Invoices billed', $c['invoiced']], ['Open quotes', $c['quoted']], ['Invoices + open quotes', $c['base']],
                ['Paid on invoices', $c['paid_invoices']], ['Paid on open quotes', $c['paid_quotes']], ['Total paid', $c['paid']], ['Collection rate %', $c['rate']],
            ], [1]);
            $add('Billed vs collected', ['Month', 'Billed', 'Collected'], array_map(fn ($m) => [$m['month'], $m['billed'], $m['collected']], $f['monthly']), [1, 2]);
            $add('Outstanding by age', ['Age', 'Invoices', 'Amount'], array_map(fn ($a) => [$a['label'], $a['count'], $a['amount']], $f['ageing']), [2]);
            if ($f['forecast']) {
                $add('Expected collections', ['Month', 'Invoices due', 'Renewal fees'], array_map(fn ($m) => [$m['month'], $m['invoices'], $m['renewals']], $f['forecast']), [1, 2]);
            }
            if ($f['breakdown']['services']) {
                $add('Billed by service', ['Service', 'Billed'], array_map(fn ($r) => [ServiceExplainer::for($r['code'])['label'] ?? $r['code'], $r['billed']], $f['breakdown']['services']), [1]);
                $add('Billed by office', ['Office', 'Billed'], array_map(fn ($r) => [$r['code'], $r['billed']], $f['breakdown']['offices']), [1]);
            }
            $add('Open invoices', ['Invoice', 'Client', 'For', 'Due', 'Billed', 'Outstanding', 'Status'],
                array_map(fn ($r) => [$r['number'], $r['client'], $r['service'], $r['due_date'], $r['billed'], $r['outstanding'], $r['status']], $f['open_invoices']), [4, 5]);
            $add('Open quotes', ['Quote', 'Client', 'For', 'Title', 'Date', 'Quoted', 'Paid', 'Still due'],
                array_map(fn ($r) => [$r['number'], $r['client'], $r['service'], $r['title'], $r['date'], $r['total'], $r['paid'], $r['due']], $f['open_quotes']), [5, 6, 7]);
        }
        if ($dl = $d['deadlines'] ?? null) {
            $by = $dl['summary']['by_owner'];
            $add('Deadline risk', ['Bucket', 'Total', ucfirst($theirs), 'Us'], [
                ['Overdue', $dl['summary']['overdue'], $by['overdue']['client'], $by['overdue']['us']],
                ['Next 7 days', $dl['summary']['next_7_days'], $by['next_7_days']['client'], $by['next_7_days']['us']],
                [$client ? 'Dates being verified' : 'Unreviewed', $dl['summary']['unreviewed'], $by['unreviewed']['client'], $by['unreviewed']['us']],
                ['Critical', $dl['summary']['critical'], $by['critical']['client'], $by['critical']['us']],
            ]);
            $add('Deadlines: overdue and next 30 days', ['What', 'Case', 'Docket', 'Client', 'Deadline', 'Due', 'Days', 'With', 'Risk', 'Date status'],
                array_map(fn ($r) => [$r['what'], $r['case'], $r['docket'], $r['client'], $r['deadline'], $r['due_date'], $r['days'], $r['owner'], $r['risk'], $r['date_status']], $dl['items']));
        }
        if ($a = $d['actions'] ?? null) {
            $cols = ['What', 'Case', 'Docket', 'To do', 'Status', 'Due', 'Urgency'];
            $row = fn ($r) => [$r['what'], $r['case'], $r['docket'], $r['to_do'], $r['status'], $r['due_date'], $r['urgency']];
            $add('Waiting on '.$theirs, $cols, array_map($row, $a['on_client']));
            $add('With '.$ours, $cols, array_map($row, $a['on_us']));
        }
        if ($t = $d['tasks'] ?? null) {
            $cols = ['Task', 'What', 'Case', 'Docket', 'Status', 'Due'];
            $row = fn ($r) => [$r['task'], $r['what'], $r['case'], $r['docket'], $r['status'], $r['due_date']];
            $add('Tasks on '.$theirs, $cols, array_map($row, $t['on_client']));
            $add('Tasks with '.$ours, $cols, array_map($row, $t['on_us']));
        }
        if ($p = $d['portfolio'] ?? null) {
            $add('Portfolio by status', ['Status', 'Cases'], array_map(fn ($r) => [$r['label'], $r['value']], $p['status']));
            $add('Portfolio by office', ['Office', 'Granted', 'Pending'], array_map(fn ($r) => [$r['office'], $r['granted'], $r['pending']], $p['offices']));
            $add('Prosecution pipeline', ['Stage', 'Cases'], array_map(fn ($r) => [$r['stage'], $r['count']], $p['stages']));
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function finance(User $user, ?int $clientId): array
    {
        $summary = $this->finance->summary($user, $clientId);
        $names = Client::whereIn('id', $this->finance->rows($user, $clientId)->pluck('client_id')->filter()->unique())->get(['id', 'legal_name', 'company_name'])
            ->mapWithKeys(fn ($c) => [$c->id => $c->legal_name ?: $c->company_name]);
        $open = $this->finance->rows($user, $clientId)->filter(fn ($r) => $r['outstanding'] > 0.009)->sortBy(fn ($r) => $r['due_date']?->timestamp ?? PHP_INT_MAX)->take(self::LIMIT)
            ->map(fn ($r) => [
                'number' => $r['number'], 'client' => $names[$r['client_id']] ?? null, 'service' => ServiceExplainer::fromDocket($r['number'])['label'] ?? null,
                'due_date' => $r['due_date']?->toDateString(), 'billed' => round($r['billed'], 2), 'outstanding' => round($r['outstanding'], 2), 'status' => $r['status'],
            ])->values()->all();
        $quotes = $this->finance->openQuoteBalances($user, $clientId)->take(self::LIMIT)->map(fn ($q) => [
            'number' => $q['quote']->invoice_uin ?: $q['quote']->zoho_number, 'client' => $names[$q['quote']->client_id] ?? null,
            'service' => ServiceExplainer::fromDocket($q['quote']->invoice_uin)['label'] ?? null, 'title' => $q['quote']->invention_title,
            'date' => $q['date']?->toDateString(), 'total' => $q['total'], 'paid' => $q['paid'], 'due' => $q['due'],
        ])->values()->all();
        $splitOk = $clientId === null || $user->isClientRole();   // forecast / breakdown are firm-or-own-scope only

        return [
            'summary' => $summary,
            'collection' => $this->finance->collection($user, $clientId, $summary),
            'monthly' => $this->finance->monthly($user, $clientId),
            'ageing' => $this->finance->ageing($user, $clientId),
            'forecast' => $splitOk ? $this->finance->forecast($user) : [],
            'breakdown' => $splitOk ? $this->finance->byServiceAndOffice($user) : ['services' => [], 'offices' => []],
            'open_invoices' => $open,
            'open_quotes' => $quotes,
        ];
    }

    /** @return array<string, mixed> */
    private function deadlines(User $user, Collection $projectIds, bool $isClient): array
    {
        $summary = $this->risk->summary($projectIds);
        $owners = $this->risk->owners($this->risk->open($projectIds)->distinct()->pluck('project_id'));
        $today = now()->startOfDay();
        $rows = $this->risk->open($projectIds)->with('project:id,docket_number,project_name,client_id', 'project.client:id,legal_name,company_name')
            ->where('due_date', '<=', now()->addDays(30)->endOfDay())->orderBy('due_date')->limit(self::LIMIT)->get()
            ->map(fn ($d) => [
                'what' => ServiceExplainer::fromDocket($d->project?->docket_number)['label'] ?? null, 'case' => $d->project?->project_name, 'docket' => $d->project?->docket_number,
                'client' => $d->project?->client?->legal_name ?: $d->project?->client?->company_name, 'deadline' => $d->title,
                'due_date' => $d->due_date?->toDateString(), 'days' => $d->due_date ? (int) $today->diffInDays($d->due_date->copy()->startOfDay(), false) : null,
                'owner' => ($owners[$d->project_id] ?? 'us') === 'client' ? ($isClient ? 'You' : 'Client') : 'Us',
                'risk' => $d->risk_level, 'date_status' => $isClient && $d->review_status === 'Unreviewed' ? 'Being verified' : $d->review_status,
            ])->all();
        foreach ($this->risk->renewals($projectIds)->with('application:id,application_number,client_id', 'application.client:id,legal_name,company_name', 'application.projects:id,patent_application_id,docket_number,project_name')
            ->where('due_date', '<=', now()->addDays(30)->endOfDay())->orderBy('due_date')->limit(100)->get() as $r) {
            $p = $r->application?->projects?->first();
            $rows[] = [
                'what' => 'Renewal (annual fee)', 'case' => $p?->project_name, 'docket' => $p?->docket_number ?? $r->application?->application_number,
                'client' => $r->application?->client?->legal_name ?: $r->application?->client?->company_name, 'deadline' => 'Renewal fee — '.$r->display_label,
                'due_date' => $r->due_date?->toDateString(), 'days' => $r->due_date ? (int) $today->diffInDays($r->due_date->copy()->startOfDay(), false) : null,
                'owner' => $isClient ? 'You' : 'Client', 'risk' => null, 'date_status' => 'Fee due',
            ];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $a['due_date'], (string) $b['due_date']));

        return ['summary' => $summary, 'items' => array_slice($rows, 0, self::LIMIT)];
    }

    /** @return array{on_client: array<int, array>, on_us: array<int, array>} */
    private function actions(User $user, ?Client $client, $projects): array
    {
        $feed = $user->isClientRole() || $client
            ? $this->actions->clientActionFeed((int) $client?->id)
            : $this->actions->staffActionFeed(clone $projects);
        $row = fn (array $i) => [
            'what' => $i['service_label'] ?? $i['docket_number'], 'case' => $i['project_name'], 'docket' => $i['docket_number'],
            'to_do' => $i['pending_action'], 'status' => $i['plain_status'], 'due_date' => $i['hard_deadline'] ? \Illuminate\Support\Carbon::parse($i['hard_deadline'])->toDateString() : null,
            'urgency' => $i['urgency'],
        ];

        return [
            'on_client' => $feed->filter(fn ($i) => $i['owner'] === 'client')->map($row)->values()->take(self::LIMIT)->all(),
            'on_us' => $feed->filter(fn ($i) => $i['owner'] !== 'client')->map($row)->values()->take(self::LIMIT)->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function portfolio(User $user, ?int $clientId): ?array
    {
        try {
            $request = Request::create('/api/patent-portfolio/stats', 'GET', $clientId && ! $user->isClientRole() ? ['client_id' => $clientId] : []);
            $request->setUserResolver(fn () => $user);
            $response = app(\App\Http\Controllers\PatentPortfolioController::class)->stats($request);
            $stats = $response->getStatusCode() === 200 ? (array) $response->getData(true) : null;
        } catch (\Throwable) {
            $stats = null;
        }
        if (! $stats) {
            return null;
        }
        $sum = fn (string $key) => (int) array_sum(array_map('intval', (array) ($stats[$key] ?? [])));
        $granted = (array) ($stats['granted_by_office'] ?? []);
        $active = (array) ($stats['active_by_office'] ?? []);
        $offices = [];
        foreach (array_unique(array_merge(array_keys($granted), array_keys($active))) as $code) {
            $offices[] = ['office' => (string) $code, 'granted' => (int) ($granted[$code] ?? 0), 'pending' => (int) ($active[$code] ?? 0)];
        }
        usort($offices, fn ($a, $b) => ($b['granted'] + $b['pending']) <=> ($a['granted'] + $a['pending']));

        return [
            'status' => [
                ['label' => 'Granted', 'value' => $sum('granted_by_office')], ['label' => 'Active / pending', 'value' => $sum('active_by_office')],
                ['label' => 'Refused / abandoned', 'value' => $sum('refused_by_office')], ['label' => 'Closed / completed', 'value' => $sum('closed_by_office')],
            ],
            'offices' => $offices,
            'stages' => collect((array) ($stats['pending_by_stage'] ?? []))->map(fn ($s) => ['stage' => $s['stage_name'] ?? '', 'count' => (int) ($s['count'] ?? 0)])->values()->all(),
        ];
    }

    /** @return array{on_client: array<int, array>, on_us: array<int, array>} */
    private function tasks(User $user, ?int $clientId, bool $isClient): array
    {
        $query = Task::query()->with('project:id,docket_number,project_name,client_id', 'documents:id,file_name')->visibleTo($user, request()->attributes->get('portal_client'))
            ->where('status', '!=', 'Completed')->orderBy('due_date')->limit(self::LIMIT);
        if (! $isClient && $clientId) {
            $query->whereHas('project', fn ($q) => $q->where('client_id', $clientId));
        }
        $rows = $query->get()->map(fn (Task $t) => [
            'task' => $t->title, 'what' => ServiceExplainer::fromDocket($t->project?->docket_number)['label'] ?? null, 'case' => $t->project?->project_name,
            'docket' => $t->project?->docket_number, 'status' => $t->status, 'due_date' => $t->due_date?->toDateString(), 'owner' => $t->owner === 'client' ? 'client' : 'firm',
        ]);

        return ['on_client' => $rows->where('owner', 'client')->values()->all(), 'on_us' => $rows->where('owner', 'firm')->values()->all()];
    }
}
