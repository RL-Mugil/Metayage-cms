<?php

namespace App\Http\Controllers;

use App\Services\Analytics\CapacityForecast;
use App\Support\DataAccess;
use Carbon\CarbonImmutable;
use App\Services\Analytics\TurnaroundBenchmarks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Staff-only analytics read models (written nightly by the analytics:* commands). */
class AnalyticsController extends Controller
{
    public function turnaround(Request $request, TurnaroundBenchmarks $benchmarks): JsonResponse
    {
        $q = DB::table('analytics_turnaround')->orderBy('office')->orderBy('service_code')->orderByDesc('samples');
        if ($office = $request->query('office')) {
            $q->where('office', strtoupper((string) $office));
        }

        return response()->json([
            'data' => $q->get(),
            'min_samples' => TurnaroundBenchmarks::MIN_SAMPLES,
            'window_months' => TurnaroundBenchmarks::WINDOW_MONTHS,
            'computed_at' => DB::table('analytics_turnaround')->max('computed_at'),
            'quality' => $benchmarks->dataQuality(),
        ]);
    }

    /** Open invoices ranked by who to chase first, with the expected inflow in the next 30 / 60 / 90 days. */
    public function collectionsForecast(Request $request): JsonResponse
    {
        abort_unless(DataAccess::seesAllFinance($request->user()), 403, 'You do not have access to the firm-wide collections forecast.');
        $base = DB::table('analytics_invoice_forecast as f')
            ->join('patent_invoices_in as i', 'i.id', '=', 'f.patent_invoice_in_id')
            ->join('clients as c', 'c.id', '=', 'f.client_id');
        $items = (clone $base)->orderByDesc('f.priority')->limit(300)->get([
            'f.patent_invoice_in_id as invoice_id', 'i.invoice_uin', 'i.invoice_date', 'f.client_id', 'c.client_code', 'c.company_name', 'c.legal_name',
            'f.amount_inr', 'f.due_on', 'f.predicted_date', 'f.slow_date', 'f.probability_late', 'f.confidence', 'f.basis', 'f.sample_size', 'f.promise_broken', 'f.priority',
        ]);

        $today = now()->toDateString();
        $inflow = [];
        foreach ([30, 60, 90] as $d) {
            $inflow[$d] = round((float) DB::table('analytics_invoice_forecast')->where('predicted_date', '<=', now()->addDays($d)->toDateString())->sum('amount_inr'), 2);
        }

        return response()->json([
            'items' => $items,
            'inflow' => $inflow,
            'totals' => [
                'open_amount' => round((float) DB::table('analytics_invoice_forecast')->sum('amount_inr'), 2),
                'overdue_amount' => round((float) DB::table('analytics_invoice_forecast')->where('due_on', '<', $today)->sum('amount_inr'), 2),
                'likely_late_amount' => round((float) DB::table('analytics_invoice_forecast')->where('probability_late', '>=', 0.5)->sum('amount_inr'), 2),
                'broken_promises' => DB::table('analytics_invoice_forecast')->where('promise_broken', true)->count(),
            ],
            'computed_at' => DB::table('analytics_invoice_forecast')->max('computed_at'),
        ]);
    }

    /** Staff-only client health: who may be drifting away and who is ready for more work. */
    public function clientHealth(Request $request): JsonResponse
    {
        $rows = DB::table('client_health_scores as h')->join('clients as c', 'c.id', '=', 'h.client_id')
            ->orderBy('h.score')->limit(500)
            ->get(['h.client_id', 'c.client_code', 'c.company_name', 'c.legal_name', 'h.score', 'h.previous_score', 'h.components', 'h.at_risk', 'h.growth_opportunity', 'h.reasons', 'h.computed_at'])
            ->map(function ($r) {
                $r->components = json_decode($r->components, true);
                $r->reasons = json_decode($r->reasons, true);

                return $r;
            });

        return response()->json([
            'data' => $rows,
            'summary' => ['at_risk' => $rows->where('at_risk', true)->count(), 'growth' => $rows->where('growth_opportunity', true)->count(), 'scored' => $rows->count()],
            'weights' => config('client_health.weights'),
            'computed_at' => $rows->max('computed_at'),
        ]);
    }

    /** Forecast workload against available hours per person for the coming weeks (managers and partners). */
    public function capacity(Request $request): JsonResponse
    {
        $rows = DB::table('analytics_capacity_weekly')->orderBy('week_start')->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique())->pluck('name', 'id');
        $roles = DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique())->pluck('role', 'id');
        $summary = CapacityForecast::summarize($rows);

        $people = $rows->groupBy('user_id')->map(fn ($weeks, $uid) => [
            'user_id' => (int) $uid, 'name' => $names[$uid] ?? 'User '.$uid, 'role' => $roles[$uid] ?? null,
            'overloaded' => isset($summary['overloaded'][(int) $uid]),
            'weeks' => $weeks->map(fn ($w) => [
                'week_start' => $w->week_start, 'capacity_hours' => (float) $w->capacity_hours, 'task_hours' => (float) $w->task_hours,
                'deadline_hours' => (float) $w->deadline_hours, 'demand_hours' => (float) $w->demand_hours, 'utilization' => (int) $w->utilization, 'leave_days' => (int) $w->leave_days,
            ])->values(),
        ])->sortByDesc(fn ($p) => max(array_column($p['weeks']->all(), 'utilization') ?: [0]))->values();

        return response()->json([
            'people' => $people,
            'weeks' => $rows->pluck('week_start')->unique()->values(),
            'team' => $summary['team'],
            'overload_over' => config('capacity.overload_over'),
            'computed_at' => DB::table('analytics_capacity_weekly')->max('computed_at'),
        ]);
    }

    /** Set how many hours a week someone works (part-time staff). Needs an employee record. */
    public function setCapacityHours(Request $request, int $userId): JsonResponse
    {
        $data = $request->validate(['weekly_capacity_hours' => 'nullable|numeric|min:1|max:80']);
        $updated = DB::table('employees')->where('user_id', $userId)->update(['weekly_capacity_hours' => $data['weekly_capacity_hours'] ?? null, 'updated_at' => now()]);
        abort_unless($updated, 422, 'This person has no employee record, so their weekly hours cannot be set.');
        \App\Models\AuditLog::create(['user_id' => $request->user()->id, 'action' => 'update', 'subject_type' => 'WeeklyCapacity', 'subject_id' => $userId,
            'metadata' => ['weekly_capacity_hours' => $data['weekly_capacity_hours'] ?? null], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json(['ok' => true]);
    }
}
