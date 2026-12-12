<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Forecasts each person's workload against their available hours for the next weeks.
 *
 * Capacity: weekly hours (their own setting or the firm default) x working days left after approved
 * leave and office holidays / 5 x the usable share.
 *
 * Demand: open tasks (estimate, else a default) in the week they fall due, plus the effort each open
 * docket deadline and unpaid renewal brings. Deadline effort is the median hours the firm has logged
 * on matters of that service (when there are enough), else a default; it goes to the matter's patent
 * engineer (else its manager) and is split between the due week and the week before. Open tasks
 * on the same matter may overlap with that effort, so demand can be slightly overstated.
 * Overdue work lands in the first week. Only leave dates and status are read, never the reason.
 */
class CapacityForecast
{
    public static function weekStart(CarbonImmutable $d): CarbonImmutable
    {
        return $d->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
    }

    /** Working days (Mon-Fri) in the week that are not holidays and not on approved leave. */
    public static function workingDays(CarbonImmutable $week, array $holidays, array $leave): array
    {
        $open = 0;
        $leaveDays = 0;
        for ($i = 0; $i < 5; $i++) {
            $day = $week->addDays($i)->toDateString();
            if (isset($holidays[$day])) {
                continue;
            }
            $onLeave = false;
            foreach ($leave as [$from, $to]) {
                if ($day >= $from && $day <= $to) {
                    $onLeave = true;
                    break;
                }
            }
            $onLeave ? $leaveDays++ : $open++;
        }

        return [$open, $leaveDays];
    }

    /** @return array<string, float> median hours logged per matter, by service code, where history is deep enough */
    public function serviceEffort(): array
    {
        $min = (int) config('capacity.min_history_samples');
        $perMatter = DB::table('time_entries as t')->join('projects as p', 'p.id', '=', 't.project_id')
            ->whereNotNull('p.service_code')->groupBy('p.id', 'p.service_code')
            ->selectRaw('p.service_code, sum(t.duration_hours) as h')->get()->groupBy('service_code');
        $out = [];
        foreach ($perMatter as $code => $rows) {
            if ($rows->count() >= $min) {
                $h = $rows->pluck('h')->map(fn ($v) => (float) $v)->sort()->values()->all();
                $out[strtoupper((string) $code)] = TurnaroundBenchmarks::percentile($h, 50);
            }
        }

        return $out;
    }

    /** @return Collection<int, array<string, mixed>> one row per person per week */
    public function compute(?CarbonImmutable $today = null): Collection
    {
        $cfg = config('capacity');
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $first = self::weekStart($today);
        $weeks = collect(range(0, $cfg['weeks'] - 1))->map(fn ($i) => $first->addWeeks($i));
        $lastDay = $weeks->last()->addDays(6)->toDateString();
        $weekIndex = function (string $date) use ($first, $cfg): int {
            $w = (int) floor($first->diffInDays(self::weekStart(CarbonImmutable::parse($date)), false) / 7);

            return max(0, min($cfg['weeks'] - 1, $w));      // overdue goes to week 1, far-future is clamped off below
        };
        $beyond = fn (string $date) => $date > $lastDay;

        $users = DB::table('users')->where('status', 'Active')->whereIn('role', $cfg['roles'])->get(['id'])->pluck('id')->all();
        if (! $users) {
            return collect();
        }
        $employee = DB::table('employees')->whereIn('user_id', $users)->get(['id', 'user_id', 'weekly_capacity_hours'])->keyBy('user_id');
        $holidays = DB::table('office_holidays')->where('office', $cfg['holiday_office'])->whereBetween('holiday_date', [$first->toDateString(), $lastDay])
            ->pluck('holiday_date')->mapWithKeys(fn ($d) => [substr((string) $d, 0, 10) => true])->all();
        $leaveByEmployee = DB::table('leave_requests')->where('status', 'Approved')->where('to_date', '>=', $first->toDateString())->where('from_date', '<=', $lastDay)
            ->get(['employee_id', 'from_date', 'to_date'])->groupBy('employee_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => [substr((string) $r->from_date, 0, 10), substr((string) $r->to_date, 0, 10)])->all());

        $demand = [];   // [user][weekIdx] => ['task' => h, 'deadline' => h]
        $add = function (int $user, int $w, string $kind, float $h) use (&$demand) {
            $demand[$user][$w][$kind] = ($demand[$user][$w][$kind] ?? 0) + $h;
        };

        // Open tasks
        DB::table('tasks')->whereIn('assignee_id', $users)->whereNotIn('status', ['Completed', 'Cancelled'])
            ->get(['assignee_id', 'due_date', 'estimated_hours', 'actual_hours'])->each(function ($t) use ($add, $weekIndex, $beyond, $cfg) {
                $due = $t->due_date ? substr((string) $t->due_date, 0, 10) : null;
                if ($due && $beyond($due)) {
                    return;
                }
                $left = max(0.0, (float) $t->estimated_hours - (float) $t->actual_hours);
                $hours = (float) $t->estimated_hours > 0 ? $left : (float) $cfg['default_task_hours'];
                $add((int) $t->assignee_id, $due ? $weekIndex($due) : 0, 'task', $hours);
            });

        // Open docket deadlines, on the matter's patent engineer (else manager)
        $effort = $this->serviceEffort();
        DB::table('docket_deadlines as d')->join('projects as p', 'p.id', '=', 'd.project_id')->whereNull('p.deleted_at')
            ->where('d.status', 'Open')->where(fn ($q) => $q->whereNull('d.supersession_status')->orWhere('d.supersession_status', 'Current'))
            ->where('d.due_date', '<=', $lastDay)
            ->get(['d.due_date', 'p.service_code', 'p.patent_engineer_id', 'p.assigned_manager_id', 'p.secondary_manager_id'])
            ->each(function ($d) use ($add, $weekIndex, $effort, $cfg, $users, $today) {
                $who = collect([$d->patent_engineer_id, $d->assigned_manager_id, $d->secondary_manager_id])->first(fn ($u) => $u && in_array((int) $u, $users, true));
                if (! $who) {
                    return;
                }
                $hours = $effort[strtoupper((string) $d->service_code)] ?? (float) $cfg['default_deadline_hours'];
                $due = substr((string) $d->due_date, 0, 10);
                $w = $weekIndex($due);
                $lead = $w > 0 && $due >= $today->toDateString() ? (float) $cfg['lead_share'] : 0.0;
                $add((int) $who, $w, 'deadline', $hours * (1 - $lead));
                if ($lead > 0) {
                    $add((int) $who, $w - 1, 'deadline', $hours * $lead);
                }
            });

        // Unpaid renewals, on a matter of the same application
        DB::table('renewal_schedules as r')->join('projects as p', 'p.patent_application_id', '=', 'r.patent_application_id')->whereNull('p.deleted_at')
            ->where('r.status', 'Unpaid')->where('r.due_date', '<=', $lastDay)->orderBy('p.id')
            ->get(['r.id as rid', 'r.due_date', 'p.assigned_manager_id', 'p.patent_engineer_id'])->unique('rid')
            ->each(function ($r) use ($add, $weekIndex, $cfg, $users) {
                $who = collect([$r->assigned_manager_id, $r->patent_engineer_id])->first(fn ($u) => $u && in_array((int) $u, $users, true));
                if ($who) {
                    $add((int) $who, $weekIndex(substr((string) $r->due_date, 0, 10)), 'deadline', (float) $cfg['renewal_hours']);
                }
            });

        $rows = collect();
        foreach ($users as $uid) {
            $emp = $employee->get($uid);
            $weekly = (float) ($emp->weekly_capacity_hours ?? $cfg['default_weekly_hours']);
            $leave = $emp ? ($leaveByEmployee->get($emp->id) ?? []) : [];
            foreach ($weeks as $i => $week) {
                [$open, $leaveDays] = self::workingDays($week, $holidays, $leave);
                $cap = round($weekly * ($open / 5) * (float) $cfg['usable_share'], 1);
                $task = round($demand[$uid][$i]['task'] ?? 0, 1);
                $dl = round($demand[$uid][$i]['deadline'] ?? 0, 1);
                $total = round($task + $dl, 1);
                $util = $cap > 0 ? (int) min(999, round($total / $cap * 100)) : ($total > 0 ? 999 : 0);
                $rows->push(['user_id' => $uid, 'week_start' => $week->toDateString(), 'capacity_hours' => $cap, 'task_hours' => $task, 'deadline_hours' => $dl,
                    'demand_hours' => $total, 'utilization' => $util, 'leave_days' => $leaveDays]);
            }
        }

        return $rows;
    }

    public function refresh(?CarbonImmutable $today = null): int
    {
        $rows = $this->compute($today);
        $now = now();
        DB::transaction(function () use ($rows, $now) {
            DB::table('analytics_capacity_weekly')->delete();
            foreach ($rows->chunk(500) as $chunk) {
                DB::table('analytics_capacity_weekly')->insert($chunk->map(fn ($r) => $r + ['computed_at' => $now])->all());
            }
        });

        return $rows->count();
    }

    /**
     * Who is overloaded (over the line in enough of the next 4 weeks) and whether the whole team is short.
     *
     * @param  Collection<int, object>  $rows analytics_capacity_weekly rows
     * @return array{overloaded: array<int, int[]>, team: array<string, mixed>}
     */
    public static function summarize(Collection $rows, ?CarbonImmutable $today = null): array
    {
        $cfg = config('capacity');
        $first = self::weekStart($today ?? CarbonImmutable::now())->toDateString();
        $cut = CarbonImmutable::parse($first)->addWeeks(4)->toDateString();
        $near = $rows->filter(fn ($r) => $r->week_start >= $first && $r->week_start < $cut);

        $overloaded = [];
        foreach ($near->groupBy('user_id') as $uid => $weeks) {
            $hot = $weeks->filter(fn ($r) => $r->utilization > $cfg['overload_over'])->pluck('week_start')->sort()->values()->all();
            if (count($hot) >= $cfg['overload_weeks']) {
                $overloaded[(int) $uid] = $hot;
            }
        }

        $cap = (float) $near->sum('capacity_hours');
        $dem = (float) $near->sum('demand_hours');
        $pct = $cap > 0 ? round($dem / $cap * 100) : 0;
        $people = max(1, $near->pluck('user_id')->unique()->count());
        $avgCap = $cap / $people / 4;
        $short = $pct > $cfg['team_signal_over'] && $avgCap > 0 ? (int) ceil(($dem - $cap) / 4 / $avgCap) : 0;

        return ['overloaded' => $overloaded, 'team' => ['capacity_hours' => round($cap, 1), 'demand_hours' => round($dem, 1), 'utilization' => $pct,
            'people_short' => $short, 'weeks' => 4]];
    }
}
