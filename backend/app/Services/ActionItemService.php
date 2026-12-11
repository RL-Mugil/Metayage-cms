<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Derives human-readable "what needs to happen next" action items for a set of
 * projects, from their active lifecycle stage / urgency / service code.
 *
 * This logic originally lived inline in PatentPortfolioController::stats()
 * (the `action_required` block). It's extracted here so the same derivation
 * powers both that existing read-only widget and the new role-specific,
 * interactive client dashboard (DashboardController), instead of drifting
 * into two copies.
 */
class ActionItemService
{
    public const TERMINAL_STATUSES = ['Granted', 'Refused', 'Abandoned', 'Closed', 'Completed', 'Archived']; // built-in; use CaseStatuses::finished() for the full list

    /**
     * Action items for an already-scoped (client/analyst/circle/etc.) Project
     * query builder — mirrors the query PatentPortfolioController::stats() ran
     * inline before this extraction.
     *
     * @return Collection<int, array>
     */
    public function forBase(Builder $base, ?int $limit = 100): Collection
    {
        $query = (clone $base)
            ->whereNotIn('status', \App\Support\CaseStatuses::finished())
            ->with(['stages' => fn ($q) => $q->where('status', 'In Progress')->orderBy('sequence_order')])
            // Urgency tier first, then a deterministic tiebreak (nearest deadline first,
            // undated last, then id) — without this, rows within the same urgency tier
            // come back in arbitrary DB order, which is unsafe to combine with a LIMIT.
            ->orderByRaw("CASE WHEN urgency='Critical' THEN 1 WHEN urgency='High' THEN 2 ELSE 3 END")
            ->orderByRaw('hard_deadline IS NULL')
            ->orderBy('hard_deadline')
            ->orderBy('id');

        if ($limit) {
            $query->limit($limit);
        }

        $projects = $query->get([
            'id', 'client_id', 'docket_number', 'project_name', 'filing_date',
            'status', 'urgency', 'hard_deadline', 'patent_office_code', 'service_code',
        ]);

        return $projects->map(fn (Project $p) => $this->mapProject($p));
    }

    /** Same mapping PatentPortfolioController::stats() used inline, unchanged. */
    public function mapProject(Project $p): array
    {
        $stage = $p->relationLoaded('stages') ? $p->stages->first() : null;
        $svcCode = strtoupper($p->service_code ?? substr($p->docket_number ?? '', -3));
        $stageName = $stage?->stage_name ?? '';

        $pendingAction = match (true) {
            $p->urgency === 'Critical' => 'Urgent — immediate action needed',
            $p->urgency === 'High' => 'High priority — review and respond',
            // Search / FTO
            str_contains($stageName, 'Disclosure Requested')
              || str_contains($stageName, 'Awaiting IDF') => 'Awaiting IDF',
            str_contains($stageName, 'Prior Art Search In Progress')
              || str_contains($stageName, 'Search Parameters') => 'Prior art search in progress',
            str_contains($stageName, 'Search Report Drafted') => 'Search report being drafted',
            str_contains($stageName, 'Search Report Reviewed') => 'Search report under internal review',
            str_contains($stageName, 'Search Report Shared') => 'Search report shared with client',
            // Drafting
            str_contains($stageName, 'Draft Started')
              || str_contains($stageName, 'Drafting Started')
              || str_contains($stageName, 'Specification Drafting Started') => 'Drafting in progress',
            str_contains($stageName, 'Internal Review') => 'Internal review underway',
            str_contains($stageName, 'Corrections Incorporated') => 'Corrections being incorporated',
            str_contains($stageName, 'Partner Review') => 'Partner review underway',
            str_contains($stageName, 'Claims Drafted')
              || str_contains($stageName, 'Claims Shared') => 'Claims — awaiting client approval',
            str_contains($stageName, 'Claims Approved') => 'Claims approved — drafting in progress',
            str_contains($stageName, 'Client Review')
              || str_contains($stageName, 'Shared with Client')
              || str_contains($stageName, 'Client Feedback') => 'Awaiting client approval',
            str_contains($stageName, 'Client Approved') => 'Client approved — preparing to file',
            // Filing
            str_contains($stageName, 'Forms Prepared')
              || str_contains($stageName, 'Government Fees') => 'Ready to file',
            str_contains($stageName, 'Filed with IPO')
              || str_contains($stageName, 'Filed at Receiving Office') => 'Filed — tracking',
            str_contains($stageName, 'Application Number Received') => 'Application number received',
            // Post-filing — examination
            str_contains($stageName, 'RFE Filed')
              || str_contains($stageName, 'Awaiting First Examination') => 'RFE filed — awaiting FER',
            str_contains($stageName, 'Examination Report Received') => 'FER received — attorney review needed',
            str_contains($stageName, 'Response Deadline Docketed') => 'FER received — response deadline running',
            str_contains($stageName, 'Objections Analyzed')
              || str_contains($stageName, 'Response Strategy') => 'FER — strategy being formulated',
            str_contains($stageName, 'Claims Amended')
              || str_contains($stageName, 'Arguments Drafted') => 'FER response being drafted',
            str_contains($stageName, 'Response Filed') => 'FER response filed — awaiting decision',
            // Hearing
            str_contains($stageName, 'Hearing Notice')
              || str_contains($stageName, 'Hearing Date') => 'Hearing scheduled',
            str_contains($stageName, 'Arguments Prepared')
              || str_contains($stageName, 'Prior Art / Documents') => 'Hearing — preparing arguments',
            str_contains($stageName, 'Written Arguments')
              || str_contains($stageName, 'Written Submissions')
              || str_contains($stageName, 'Hearing Attended') => 'Hearing attended — awaiting order',
            // Grant / renewal / post-grant
            str_contains($stageName, 'Patent Active')
              || str_contains($stageName, 'Grant Order') => 'Granted',
            str_contains($stageName, 'Renewal') => 'Renewal due',
            str_contains($stageName, 'Opposition') => 'Opposition pending',
            str_contains($stageName, 'Appeal') => 'Appeal in progress',
            str_contains($stageName, 'Abandonment')
              || str_contains($stageName, 'Restoration')
              || str_contains($stageName, 'Lapse')
              || str_contains($stageName, 'Restore') => 'Abandoned / lapsed — restoration pending',
            str_contains($stageName, 'Withdrawal') => 'Withdrawal in progress',
            // Fallback by service code
            in_array($svcCode, ['PAS', 'SRH', 'FTO']) => 'Prior art search / patentability assessment',
            in_array($svcCode, ['PRV']) => 'Provisional application — drafting or filing',
            in_array($svcCode, ['CPT', 'CPD', 'CVP', 'CPE']) => 'Complete specification — drafting or filing',
            in_array($svcCode, ['PCT']) => 'PCT — national/international filing',
            in_array($svcCode, ['NAP', 'NPE', 'NAF', 'NPA']) => 'PCT national phase entry',
            in_array($svcCode, ['FER', 'SER', 'TER']) => 'Examination — response to office action required',
            in_array($svcCode, ['HRG']) => 'Hearing — preparation or response required',
            in_array($svcCode, ['GRT']) => 'Granted',
            // Real project data uses 'REN'; 'RNF' is the code dictionary's name for the
            // same thing (see RenewalActionController's REN/RNF dual-lookup) — both must
            // be recognized or real renewal projects silently fall to the default arm.
            in_array($svcCode, ['RNF', 'REN'], true) => 'Renewal due',
            default => 'Awaiting next action',
        };

        // Wording and owner set on the stage itself (Add or change stages → options) win over the name-based defaults,
        // so a stage an admin renamed or added still reads correctly. Urgent cases keep their urgency wording.
        $gate = is_array($stage?->gate_criteria) ? $stage->gate_criteria : [];
        if (! empty($gate['pending_action']) && ! in_array($p->urgency, ['Critical', 'High'], true)) {
            $pendingAction = (string) $gate['pending_action'];
        }

        // Derived independently of $pendingAction — NOT `$pendingAction === 'Renewal due'`.
        // That chain's urgency arms (lines above) short-circuit before any stage check
        // runs, so a Critical/High-urgency renewal would otherwise report is_renewal as
        // false, silently dropping it from financeActionFeed()/the renewal-priority
        // sort and, via ownerFor()'s $isRenewal param, mis-attributing it to 'internal'
        // instead of 'client'. Mirrors the exact conditions that produce 'Renewal due'
        // above. Note: the renewal stage names themselves ("Not renewed", "Renewed till
        // Nth year") no longer contain the word "Renewal", so the RNF/REN service-code
        // check is now the only reliable signal here, not the str_contains fallback.
        $isRenewal = str_contains($stageName, 'Renewal') || in_array($svcCode, ['RNF', 'REN'], true);
        $owner = in_array($gate['owner'] ?? null, ['client', 'internal'], true) ? $gate['owner'] : $this->ownerFor($stageName, $svcCode, $isRenewal);
        $service = \App\Support\ServiceExplainer::for($svcCode, $p->patent_office_code) ?? \App\Support\ServiceExplainer::fromDocket($p->docket_number);

        // A renewal's deadline is its next unpaid renewal fee, never the matter's own deadline.
        $renewal = $isRenewal ? $this->nextRenewal($p) : null;

        return [
            'id' => $p->id,
            'client_id' => $p->client_id,
            'docket_number' => $p->docket_number ?? '—',
            'project_name' => $p->project_name,
            'filing_date' => $p->filing_date,
            'status' => $p->status,
            'current_stage' => $stage?->stage_name ?? null,
            'service_code' => $p->service_code ?? null,
            'urgency' => $p->urgency,
            'hard_deadline' => $isRenewal ? $renewal?->due_date?->toDateString() : $p->hard_deadline,
            'patent_office_code' => $p->patent_office_code,
            'pending_action' => $pendingAction,
            'is_renewal' => $isRenewal,
            'renewal_label' => $renewal?->display_label,
            'payment_state' => $renewal ? \App\Support\RenewalPaymentState::for($renewal) : null,
            'payment_state_label' => $renewal ? \App\Support\RenewalPaymentState::label(\App\Support\RenewalPaymentState::for($renewal)) : null,
            'owner' => $owner,
            // Who has to act next, in the words each side reads: 'you' (the client) or 'us' (the firm).
            'waiting_on' => $owner === 'client' ? 'you' : 'us',
            // What the service is and why it is being done, in plain words (the docket alone means nothing to a client).
            'service_label' => $service['label'] ?? null,
            'service_what' => $service['what'] ?? null,
            'service_why' => $service['why'] ?? null,
            'office_name' => $service['office'] ?? null,
            'finance_relevant' => $isRenewal,
            'action_target' => $this->actionTarget($p, $stageName, $svcCode, $pendingAction, $isRenewal),
            'plain_status' => $this->plainStatus($p, $stageName, $pendingAction, $isRenewal, $owner, $service['label'] ?? null),
        ];
    }

    /**
     * Who the case's next step is with ('client' or 'internal'), from its current step. The project must have its
     * 'In Progress' stages loaded. Used by DeadlineRisk to give a deadline the owner of its case.
     */
    public function ownerOfProject(Project $p): string
    {
        $stage = $p->relationLoaded('stages') ? $p->stages->first() : null;
        $svcCode = strtoupper($p->service_code ?? substr($p->docket_number ?? '', -3));
        $stageName = $stage?->stage_name ?? '';
        $isRenewal = str_contains($stageName, 'Renewal') || in_array($svcCode, ['RNF', 'REN'], true);
        $gate = is_array($stage?->gate_criteria) ? $stage->gate_criteria : [];
        if (in_array($gate['owner'] ?? null, ['client', 'internal'], true)) {
            return $gate['owner'];
        }

        return $this->ownerFor($stageName, $svcCode, $isRenewal);
    }

    /** @var array<int, \App\Models\RenewalSchedule|null> next unpaid renewal per application, for this request */
    private array $nextRenewals = [];

    /** The renewal case's next unpaid renewal fee with its quote / invoice and the client's instruction. */
    private function nextRenewal(Project $p): ?\App\Models\RenewalSchedule
    {
        $appId = $p->patent_application_id;
        if (! $appId) {
            return null;
        }
        if (! array_key_exists($appId, $this->nextRenewals)) {
            $this->nextRenewals[$appId] = \App\Models\RenewalSchedule::where('patent_application_id', $appId)->where('status', 'Unpaid')
                ->with(['invoice', 'decision'])->orderBy('due_date')->orderBy('id')->first();
        }

        return $this->nextRenewals[$appId];
    }

    /** One plain sentence a client understands: where the case is and who acts next. */
    public function plainStatus(Project $p, string $stageName, string $pendingAction, bool $isRenewal, ?string $owner, ?string $service = null): string
    {
        $action = lcfirst(trim($pendingAction));
        $for = $service ? ' for '.lcfirst($service) : '';
        if ($isRenewal) {
            $renewal = $this->nextRenewal($p);
            $rDue = $renewal?->due_date ? ' (due '.$renewal->due_date->format('j M Y').')' : '';
            $state = $renewal ? \App\Support\RenewalPaymentState::for($renewal) : 'not_raised';

            return match ($state) {
                'quote_sent' => "The renewal fee quote{$rDue} is with you. Approve it to keep the patent in force.",
                'client_approved' => "You approved the renewal{$rDue}. We are raising the invoice.",
                'invoiced' => "The renewal invoice{$rDue} is waiting for your payment.",
                'payment_received' => "Your payment is received{$rDue}. We are paying the fee to the patent office.",
                'lapse' => "You asked us to let this renewal lapse{$rDue}.",
                default => $renewal ? "The renewal fee is due{$rDue}. Approve it to keep the patent in force." : 'No renewal fee is scheduled yet.',
            };
        }
        $due = $p->hard_deadline ? ' (due '.\Carbon\Carbon::parse($p->hard_deadline)->format('j M Y').')' : '';
        if ($owner === 'client') {
            return "Waiting for you{$for}: {$action}{$due}. We continue as soon as we hear from you.";
        }
        if (str_contains($action, 'fer') || str_contains($action, 'examination') || str_contains($action, 'office action')) {
            return "The patent office has raised objections. We are preparing the response{$due}.";
        }
        if (str_contains($action, 'hearing')) {
            return "A hearing with the patent office is on. We are handling it{$due}.";
        }
        if (str_contains($action, 'granted')) {
            return 'Your patent has been granted.';
        }
        $stage = $stageName !== '' ? lcfirst($stageName) : $action;
        $what = $service ? lcfirst($service) : 'this matter';

        return "Nothing is needed from you right now. Our team is working on {$what}; the current step is {$stage}{$due}.";
    }

    /**
     * Where the row's next action is actually done (Patent Portfolio → Action Required):
     * the case page opened on the right tab, or Pending Payments for a renewal.
     *
     * @return array{tab: string, label: string, url: string}
     */
    public function actionTarget(Project $p, string $stageName, string $svcCode, string $pendingAction, bool $isRenewal): array
    {
        $stage = strtolower($stageName);
        $action = strtolower($pendingAction);
        $has = fn (array $words, string $text) => collect($words)->contains(fn ($w) => str_contains($text, $w));
        $case = fn (string $tab, string $label) => ['tab' => $tab, 'label' => $label, 'url' => "/projects/{$p->id}?tab={$tab}"];

        if ($isRenewal) {
            return ['tab' => 'payments', 'label' => 'Follow up renewal payment',
                'url' => '/pending-payments?search='.rawurlencode((string) ($p->docket_number ?? ''))];
        }
        if ($has(['idf', 'disclosure'], $stage) || $action === 'awaiting idf') {
            return $case('documents', 'Upload IDF / documents');
        }
        if ($has(['client review', 'shared with client', 'client feedback', 'claims shared', 'client approval'], $stage)
            || str_contains($action, 'awaiting client approval') || str_contains($action, 'claims — awaiting')) {
            return $case('discussion', 'Follow up with client');
        }
        if ($has(['forms prepared', 'government fees', 'forms and filing', 'ready to file'], $stage) || str_contains($action, 'ready to file')) {
            return strtoupper((string) $p->patent_office_code) === 'IN' || $p->patent_office_code === null
                ? $case('forms', 'Prepare forms')
                : $case('deadlines', 'Open deadline');
        }
        if (in_array($svcCode, ['FER', 'SER', 'TER', 'HRG', 'NFO', 'FOA', 'OAR', 'RRT', 'QOA', 'NOA', 'MFE'], true)
            || $has(['examination', 'office action', 'hearing', 'deadline', 'objection', 'response'], $stage)
            || in_array($p->urgency, ['Critical', 'High'], true)) {
            return $case('deadlines', 'Open deadline');
        }

        return $case('lifecycle', 'Update stage');
    }

    /**
     * Who the next action is actually owed by: 'client' or 'internal'.
     *
     * Deliberately a *separate* match(true) keyed on the same stage-name /
     * service-code conditions as mapProject()'s $pendingAction chain above —
     * not derived from $pendingAction's text — because that chain's first two
     * arms short-circuit on urgency ("Urgent — immediate action needed" /
     * "High priority...") before any stage check runs. Deriving owner from the
     * final label would lose stage information for every Critical/High item.
     * Keep this chain's conditions mirrored to the one above when either changes.
     */
    private function ownerFor(string $stageName, string $svcCode, bool $isRenewal): string
    {
        if ($isRenewal) {
            return 'client'; // renewal fee approval/payment is always a client action
        }

        return match (true) {
            // Search / FTO — client owes disclosure or is reviewing a shared report
            str_contains($stageName, 'Disclosure Requested')
              || str_contains($stageName, 'Awaiting IDF') => 'client',
            str_contains($stageName, 'Search Report Shared') => 'client',
            // Drafting — client owes approval on claims / shared drafts
            str_contains($stageName, 'Claims Drafted')
              || str_contains($stageName, 'Claims Shared') => 'client',
            str_contains($stageName, 'Client Review')
              || str_contains($stageName, 'Shared with Client')
              || str_contains($stageName, 'Client Feedback') => 'client',
            // Filing — client owes government fee payment
            str_contains($stageName, 'Forms Prepared')
              || str_contains($stageName, 'Government Fees') => 'client',
            // Grant / post-grant — client owes an abandonment/restoration decision
            str_contains($stageName, 'Abandonment')
              || str_contains($stageName, 'Restoration')
              || str_contains($stageName, 'Lapse')
              || str_contains($stageName, 'Restore') => 'client',
            // Renewal by service code (no stage record yet, e.g. fallback path)
            in_array($svcCode, ['RNF'], true) => 'client',
            // Everything else — search/drafting/examination/hearing work the firm
            // owes the client, or no signal at all — default to internal so the
            // client-facing "Action Required" feed doesn't over-flag firm work.
            default => 'internal',
        };
    }

    /**
     * Client-facing action feed: renewals first (abandonment risk if missed —
     * the priority the 397/269 pilot explicitly calls out), then urgency, then
     * nearest deadline. Windowed to items that are either undated (awaiting a
     * response, no calendar deadline yet) or due within ~35 days — pure
     * "someday" deadlines further out don't need to compete for attention on
     * the dashboard's first screen.
     *
     * @return Collection<int, array>
     */
    public function clientActionFeed(int $clientId, int $windowDays = 35): Collection
    {
        return $this->windowAndSort($this->forBase(Project::where('client_id', $clientId), null), $windowDays);
    }

    /**
     * Inventor-facing action feed: same windowing/ordering as clientActionFeed,
     * but scoped by the project_inventors pivot instead of client_id — an
     * inventor can be inventor-of-record across multiple different clients'
     * cases, so there's no single Client to key off (see User::isInventor()).
     *
     * @return Collection<int, array>
     */
    public function inventorActionFeed(int $userId, int $windowDays = 35): Collection
    {
        $base = Project::whereHas('inventors', fn ($q) => $q->where('inventors.user_id', $userId));
        return $this->windowAndSort($this->forBase($base, null), $windowDays);
    }

    /**
     * Internal-staff action feed — same windowing/ordering as the portal
     * feeds, but takes an already-scoped Project query builder instead of
     * re-deriving scope, since DashboardController::metrics() already applies
     * manager/associate role_filter and galvanizer circle scoping to its base
     * query before this is called. Full visibility, no owner/finance
     * filtering — just the same derivation surfaced as a feed (with owner/
     * finance_relevant included) instead of only aggregate counts, so the
     * staff dashboard can badge "waiting on client" vs "waiting on us" and
     * open the shared case-detail modal on an "upcoming due" row.
     *
     * @return Collection<int, array>
     */
    public function staffActionFeed(Builder $scopedProjects, int $windowDays = 60, int $limit = 50): Collection
    {
        // No SQL-level limit here — forBase()'s only ordering is a 3-tier urgency CASE
        // with no deterministic tiebreak, so capping at the DB layer before
        // windowAndSort()'s date-window filter runs (in PHP) could silently drop
        // legitimate near-deadline "Normal"-urgency items outside an arbitrary top-N.
        // Fetch everything in scope, filter/sort properly, then cap for display.
        return $this->windowAndSort($this->forBase($scopedProjects, null), $windowDays)->take($limit);
    }

    /**
     * Finance-facing action feed for the client_finance portal role: renewal
     * fees and other finance_relevant items only — never drafting/technical
     * action items, which client_finance has no visibility into
     * (RolePermissions::forRole('client_finance')). Wider default window than
     * clientActionFeed()'s 35 days since renewal-fee/cashflow planning
     * benefits from more lead time.
     *
     * @return Collection<int, array>
     */
    public function financeActionFeed(int $clientId, int $windowDays = 60): Collection
    {
        $items = $this->windowAndSort($this->forBase(Project::where('client_id', $clientId), null), $windowDays);

        return $items->filter(fn (array $item) => $item['finance_relevant'])->values();
    }

    /** @param Collection<int, array> $items */
    private function windowAndSort(Collection $items, int $windowDays): Collection
    {
        $cutoff = now()->addDays($windowDays);
        $items = $items->filter(function (array $item) use ($cutoff) {
            if ($item['is_renewal'] || in_array($item['urgency'], ['Critical', 'High'], true)) {
                return true;
            }
            if (empty($item['hard_deadline'])) {
                // No calendar deadline yet — still an open action item (e.g. awaiting
                // client approval), just not deadline-urgent. Keep it, dashboard sorts it last.
                return true;
            }
            return \Illuminate\Support\Carbon::parse($item['hard_deadline'])->lte($cutoff);
        });

        $urgencyRank = ['Critical' => 0, 'High' => 1];
        return $items->sortBy([
            fn ($item) => $item['is_renewal'] ? 0 : 1,
            fn ($item) => $urgencyRank[$item['urgency']] ?? 2,
            fn ($item) => $item['hard_deadline'] ?? '9999-12-31',
        ])->values();
    }
}
