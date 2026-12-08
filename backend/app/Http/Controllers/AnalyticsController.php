<?php

namespace App\Http\Controllers;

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
}
