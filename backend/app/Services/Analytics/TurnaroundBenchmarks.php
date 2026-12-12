<?php

namespace App\Services\Analytics;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How long each patent office and service really takes at each stage, from the firm's own
 * history: completed project stages with a real start and end date. Rows whose dates were filled
 * in automatically (the day someone updated the portal, not the day the office acted) are left out.
 */
class TurnaroundBenchmarks
{
    public const MIN_SAMPLES = 5;
    public const WINDOW_MONTHS = 24;

    /** Linear-interpolated percentile of a sorted list. */
    public static function percentile(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        if ($n === 1) {
            return (float) $sorted[0];
        }
        $rank = ($p / 100) * ($n - 1);
        $lo = (int) floor($rank);
        $hi = (int) ceil($rank);

        return (float) ($sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($rank - $lo));
    }

    /** @return Collection<int, array<string, mixed>> */
    public function compute(): Collection
    {
        $aliases = DB::table('stage_name_aliases')->pluck('canonical', 'alias')->all();
        $since = now()->subMonths(self::WINDOW_MONTHS);
        $groups = [];

        DB::table('project_stages as s')
            ->join('projects as p', 'p.id', '=', 's.project_id')
            ->whereNull('p.deleted_at')
            ->whereNotNull('s.actual_start_at')->whereNotNull('s.actual_end_at')
            ->where('s.actual_end_at', '>=', $since)
            ->whereColumn('s.actual_end_at', '>=', 's.actual_start_at')
            ->where(fn ($q) => $q->whereNull('s.start_source')->orWhere('s.start_source', '!=', 'auto'))
            ->where(fn ($q) => $q->whereNull('s.end_source')->orWhere('s.end_source', '!=', 'auto'))
            ->whereNotNull('p.patent_office_code')
            ->select('p.patent_office_code', 'p.service_code', 's.stage_name', 's.actual_start_at', 's.actual_end_at', 's.duration_days')
            ->orderBy('s.id')
            ->chunk(2000, function ($rows) use (&$groups, $aliases) {
                foreach ($rows as $r) {
                    $name = trim((string) preg_replace('/\s+/', ' ', (string) $r->stage_name));
                    $stage = $aliases[mb_strtolower($name)] ?? $name;
                    $key = strtoupper($r->patent_office_code).'|'.strtoupper((string) $r->service_code).'|'.$stage;
                    $days = max(0, (int) round((strtotime($r->actual_end_at) - strtotime($r->actual_start_at)) / 86400));
                    $groups[$key]['days'][] = $days;
                    if ($r->duration_days !== null) {
                        $groups[$key]['planned'][] = (int) $r->duration_days;
                    }
                }
            });

        $out = collect();
        foreach ($groups as $key => $g) {
            [$office, $service, $stage] = explode('|', $key, 3);
            $days = $g['days'];
            sort($days);
            $planned = $g['planned'] ?? [];
            $out->push([
                'office' => $office, 'service_code' => $service, 'stage' => $stage, 'samples' => count($days),
                'median_days' => round(self::percentile($days, 50), 1),
                'p25_days' => round(self::percentile($days, 25), 1),
                'p75_days' => round(self::percentile($days, 75), 1),
                'p90_days' => round(self::percentile($days, 90), 1),
                'planned_days' => $planned ? round(array_sum($planned) / count($planned), 1) : null,
            ]);
        }

        return $out;
    }

    /** Recompute and store. Rows below the minimum sample size are not stored. Returns rows stored. */
    public function refresh(): int
    {
        $rows = $this->compute()->filter(fn ($r) => $r['samples'] >= self::MIN_SAMPLES)->values();
        $now = now();

        DB::transaction(function () use ($rows, $now) {
            DB::table('analytics_turnaround')->delete();
            foreach ($rows->chunk(500) as $chunk) {
                DB::table('analytics_turnaround')->insert($chunk->map(fn ($r) => $r + ['computed_at' => $now])->all());
            }
        });

        return $rows->count();
    }

    /** Share of completed stages (last window) that have a real, non-automatic start and end date. */
    public function dataQuality(): array
    {
        $since = now()->subMonths(self::WINDOW_MONTHS);
        $completed = DB::table('project_stages as s')->join('projects as p', 'p.id', '=', 's.project_id')->whereNull('p.deleted_at')
            ->where('s.status', 'Completed');
        $total = (clone $completed)->count();
        $usable = (clone $completed)->whereNotNull('s.actual_start_at')->whereNotNull('s.actual_end_at')
            ->where('s.actual_end_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('s.start_source')->orWhere('s.start_source', '!=', 'auto'))
            ->where(fn ($q) => $q->whereNull('s.end_source')->orWhere('s.end_source', '!=', 'auto'))->count();

        return ['completed_stages' => $total, 'usable_stages' => $usable, 'usable_pct' => $total ? round($usable / $total * 100, 1) : 0.0];
    }
}
