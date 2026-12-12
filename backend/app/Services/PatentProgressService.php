<?php

namespace App\Services;

use App\Models\Project;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * How far along one invention-in-one-office is: a milestone ladder (config/patent_progress.php) gives the
 * percent complete, and the days elapsed since priority/filing are set against a typical timeline.
 */
class PatentProgressService
{
    /**
     * @param  Collection<int, Project>  $projects  every engagement (provisional, complete, FER...) of the one invention in one office, with patentApplication loaded
     * @return array{percent:int, milestone:string, milestone_label:string, next_label:?string, elapsed_days:?int, typical_days:?int, timeline_percent:?int, milestones:array<int,array{key:string,label:string,percent:int,reached:bool}>}
     */
    public function forGroup(Collection $projects, string $office, ?CarbonInterface $today = null): array
    {
        $today ??= now();
        $ladder = config("patent_progress.ladder.{$office}") ?? config('patent_progress.ladder.*');
        $apps = $projects->map->patentApplication->filter();

        $codes = $projects->pluck('service_code')->filter()->map(fn ($c) => strtoupper((string) $c));
        $reached = [
            'instructed' => true,
            'filed' => $apps->contains(fn ($a) => $a->filing_date !== null) || $projects->contains(fn ($p) => $p->filing_date !== null),
            'published' => $apps->contains(fn ($a) => $a->publication_date !== null),
            'exam_requested' => $apps->contains(fn ($a) => $a->rfe_filed_date !== null),
            'fer_received' => $codes->intersect(config('patent_progress.fer_service_codes'))->isNotEmpty() || $apps->contains(fn ($a) => $a->fer_reply_date !== null),
            'fer_replied' => $apps->contains(fn ($a) => $a->fer_reply_date !== null),
            'hearing' => $codes->intersect(config('patent_progress.hearing_service_codes'))->isNotEmpty(),
            'granted' => $projects->contains(fn ($p) => $p->status === 'Granted' || $p->patent_granted) || $apps->contains(fn ($a) => $a->grant_date !== null),
        ];

        $percent = 0;
        $current = 'instructed';
        $milestones = [];
        foreach ($ladder as $key => $step) {
            $isReached = (bool) ($reached[$key] ?? false);
            $milestones[] = ['key' => $key, 'label' => $step['label'], 'percent' => $step['percent'], 'reached' => $isReached];
            if ($isReached && $step['percent'] >= $percent) {
                $percent = $step['percent'];
                $current = $key;
            }
        }
        $next = collect($milestones)->first(fn ($m) => ! $m['reached'] && $m['percent'] > $percent);

        $start = $apps->pluck('priority_date')->filter()->min()
            ?? $apps->pluck('filing_date')->filter()->min()
            ?? $projects->pluck('priority_date')->filter()->min()
            ?? $projects->pluck('filing_date')->filter()->min();
        $elapsed = $start ? max(0, (int) $start->diffInDays($today)) : null;
        $typical = config("patent_progress.typical_days.{$office}") ?? config('patent_progress.typical_days.*');
        $timeline = ($elapsed !== null && $typical) ? min(100, (int) round($elapsed / $typical * 100)) : null;

        return [
            'percent' => $percent,
            'milestone' => $current,
            'milestone_label' => $ladder[$current]['label'] ?? $current,
            'next_label' => $next['label'] ?? null,
            'elapsed_days' => $elapsed,
            'typical_days' => $typical ?: null,
            'timeline_percent' => $timeline,
            'milestones' => $milestones,
        ];
    }
}
