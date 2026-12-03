<?php

namespace App\Services;

use App\Models\DocketDeadline;
use App\Models\Project;
use App\Models\RenewalSchedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The dashboard's "Statutory deadline risk": open deadlines by bucket, split between what is on us
 * (the firm) and what is on the client.
 *
 * A deadline has no owner of its own, so it takes the owner of the case's current step (the same rule
 * the action feed uses: client approvals, search reports, fees and decisions are the client's; drafting,
 * filing, examination replies and hearings are ours). Unpaid renewal fees are always the client's to
 * approve and pay, so they count on the client side.
 * "Unreviewed" is an internal check on a computed date (nobody on our team has confirmed it yet);
 * to a client it reads "being verified".
 */
class DeadlineRisk
{
    public function __construct(private readonly ActionItemService $actions) {}

    /** Open, current (not superseded) deadlines on the given cases. */
    public function open(iterable $projectIds): Builder
    {
        return DocketDeadline::query()->whereIn('project_id', collect($projectIds)->all())->where('status', 'Open')
            ->where(fn ($q) => $q->whereNull('supersession_status')->orWhere('supersession_status', 'Current'));
    }

    /**
     * Who the next step on each case is with: project id to 'us' or 'client'.
     *
     * @return array<int, 'us'|'client'>
     */
    public function owners(iterable $projectIds): array
    {
        $ids = collect($projectIds)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return Project::whereIn('id', $ids)
            ->with(['stages' => fn ($q) => $q->where('status', 'In Progress')->orderBy('sequence_order')])
            ->get(['id', 'service_code', 'docket_number'])
            ->mapWithKeys(fn (Project $p) => [$p->id => $this->actions->ownerOfProject($p) === 'client' ? 'client' : 'us'])->all();
    }

    /** Unpaid renewal fees on the given cases (owed by the client). */
    public function renewals(iterable $projectIds): Builder
    {
        return RenewalSchedule::query()->where('status', 'Unpaid')
            ->whereHas('application.projects', fn ($q) => $q->whereIn('projects.id', collect($projectIds)->all()));
    }

    /**
     * @return array{
     *   overdue: int, next_7_days: int, unreviewed: int, critical: int,
     *   by_owner: array<string, array{us: int, client: int}>,
     *   renewals: array{overdue: int, next_7_days: int},
     *   next_due: ?string, due_30_days: int,
     *   unreviewed_detail: array{count: int, earliest_due: ?string, due_30_days: int}
     * }
     */
    public function summary(iterable $projectIds): array
    {
        $ids = collect($projectIds)->values();
        $today = now()->startOfDay();
        $in7 = now()->addDays(7)->endOfDay();
        $in30 = now()->addDays(30)->endOfDay();
        $owners = $this->owners($this->open($ids)->distinct()->pluck('project_id'));

        $by = ['overdue' => ['us' => 0, 'client' => 0], 'next_7_days' => ['us' => 0, 'client' => 0], 'unreviewed' => ['us' => 0, 'client' => 0], 'critical' => ['us' => 0, 'client' => 0]];
        $nextDue = null;
        $due30 = 0;
        $unreviewedEarliest = null;
        $unreviewed30 = 0;
        foreach ($this->open($ids)->get(['id', 'project_id', 'due_date', 'review_status', 'risk_level']) as $d) {
            $owner = $owners[$d->project_id] ?? 'us';
            $due = $d->due_date?->copy()->startOfDay();
            if ($due && $due->lt($today)) {
                $by['overdue'][$owner]++;
            } elseif ($due && $due->lte($in7)) {
                $by['next_7_days'][$owner]++;
            }
            if ($due && $due->gte($today)) {
                $nextDue = $nextDue === null || $due->lt($nextDue) ? $due : $nextDue;
                if ($due->lte($in30)) {
                    $due30++;
                }
            }
            if ($d->review_status === 'Unreviewed') {
                $by['unreviewed'][$owner]++;
                if ($due) {
                    $unreviewedEarliest = $unreviewedEarliest === null || $due->lt($unreviewedEarliest) ? $due : $unreviewedEarliest;
                    if ($due->gte($today) && $due->lte($in30)) {
                        $unreviewed30++;
                    }
                }
            }
            if ($d->risk_level === 'Critical') {
                $by['critical'][$owner]++;
            }
        }

        // Renewal fees: always the client's to approve and pay.
        $renewalBase = $this->renewals($ids);
        $renewals = [
            'overdue' => (clone $renewalBase)->whereDate('due_date', '<', $today)->count(),
            'next_7_days' => (clone $renewalBase)->whereBetween('due_date', [$today, $in7])->count(),
        ];
        $by['overdue']['client'] += $renewals['overdue'];
        $by['next_7_days']['client'] += $renewals['next_7_days'];

        $total = fn (string $k) => $by[$k]['us'] + $by[$k]['client'];

        return [
            'overdue' => $total('overdue'), 'next_7_days' => $total('next_7_days'), 'unreviewed' => $total('unreviewed'), 'critical' => $total('critical'),
            'by_owner' => $by, 'renewals' => $renewals,
            'next_due' => $nextDue?->toDateString(), 'due_30_days' => $due30,
            'unreviewed_detail' => ['count' => $total('unreviewed'), 'earliest_due' => $unreviewedEarliest?->toDateString(), 'due_30_days' => $unreviewed30],
        ];
    }
}
