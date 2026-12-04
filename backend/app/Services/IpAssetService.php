<?php

namespace App\Services;

use App\Models\InventionShowcase;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * The client's patents as "assets": one entry per invention in one office, split into granted (the showcase)
 * and in progress (with percent complete). A showcase record is shared by every office of an invention.
 */
class IpAssetService
{
    private const TERMINAL = ['Granted', 'Refused', 'Abandoned', 'Closed', 'Completed', 'Archived'];

    public function __construct(private PatentProgressService $progress)
    {
    }

    /** The showcase key of an engagement: its invention number, or a per-row fallback for legacy rows without one. */
    public static function inventionKey(Project $project): string
    {
        return $project->invention_number ?: '_id_'.$project->id;
    }

    /** @return Collection<int, Project> */
    private function projects(int $clientId): Collection
    {
        return Project::query()
            ->where('client_id', $clientId)
            ->where(fn ($q) => $q->where('project_type', 'like', '%Patent%')->orWhereIn('project_type', ['Design', 'Trade Secret']))
            ->with('patentApplication')
            ->orderBy('id')
            ->limit(3000)
            ->get();
    }

    /**
     * @param  bool  $publishedOnly  clients only see showcase content staff have published
     * @return array{granted: array<int, array<string, mixed>>, in_progress: array<int, array<string, mixed>>}
     */
    public function forClient(int $clientId, bool $publishedOnly): array
    {
        $showcases = InventionShowcase::where('client_id', $clientId)->get()->keyBy('invention_number');
        $groups = $this->projects($clientId)->groupBy(fn (Project $p) => self::inventionKey($p).'|'.($p->patent_office_code ?: 'IN'));

        $granted = [];
        $inProgress = [];
        foreach ($groups as $group) {
            $office = $group->first()->patent_office_code ?: 'IN';
            $isGranted = $group->contains(fn ($p) => $p->status === 'Granted' || $p->patent_granted);
            $isActive = $group->contains(fn ($p) => ! \App\Support\CaseStatuses::isFinished($p->status));
            if (! $isGranted && ! $isActive) {
                continue;   // refused / closed: not an asset
            }
            $showcase = $showcases->get(self::inventionKey($group->first()));
            $visible = $showcase && (! $publishedOnly || $showcase->published) ? $showcase : null;
            $apps = $group->map->patentApplication->filter();
            $grantApp = $apps->first(fn ($a) => $a->grant_number || $a->grant_date);
            $rep = $isGranted ? ($group->first(fn ($p) => $p->status === 'Granted' || $p->patent_granted) ?? $group->last()) : $group->last();

            $entry = [
                'project_id' => $rep->id,
                'office' => $office,
                'invention_number' => $rep->invention_number,
                'title' => $rep->invention_title ?: $rep->project_name,
                'docket_number' => $rep->docket_number,
                'filing_date' => $apps->pluck('filing_date')->filter()->min()?->toDateString() ?? $group->pluck('filing_date')->filter()->min()?->toDateString(),
                'figure_url' => $visible?->figureUrl(),
                'has_showcase' => (bool) $visible,
            ];
            if ($isGranted) {
                $granted[] = $entry + [
                    'grant_number' => $grantApp?->grant_number,
                    'grant_date' => $grantApp?->grant_date?->toDateString(),
                ];
            } else {
                $inProgress[] = $entry + ['stage' => $rep->service_code] + ['progress' => $this->progress->forGroup($group, $office)];
            }
        }

        usort($granted, fn ($a, $b) => strcmp((string) ($b['grant_date'] ?? ''), (string) ($a['grant_date'] ?? '')));

        return ['granted' => $granted, 'in_progress' => $inProgress];
    }

    /**
     * The value page of one patent: showcase text plus every office the invention is in.
     *
     * @return array<string, mixed>
     */
    public function detail(Project $project, bool $publishedOnly): array
    {
        $key = self::inventionKey($project);
        $showcase = InventionShowcase::where('client_id', $project->client_id)->where('invention_number', $key)->first();
        $visible = $showcase && (! $publishedOnly || $showcase->published) ? $showcase : null;
        $visible?->load('figures');
        $all = $this->forClient($project->client_id, $publishedOnly);
        $offices = collect($all['granted'])->map(fn ($a) => $a + ['status' => 'Granted'])
            ->merge(collect($all['in_progress'])->map(fn ($a) => $a + ['status' => 'In progress']))
            ->filter(fn ($a) => ($a['invention_number'] ?: '_id_'.$a['project_id']) === $key)
            ->map(fn ($a) => ['office' => $a['office'], 'status' => $a['status'], 'grant_number' => $a['grant_number'] ?? null, 'grant_date' => $a['grant_date'] ?? null, 'project_id' => $a['project_id']])
            ->values();

        return [
            'project_id' => $project->id,
            'invention_number' => $project->invention_number,
            'title' => $project->invention_title ?: $project->project_name,
            'office' => $project->patent_office_code ?: 'IN',
            'technology_field' => $project->technology_field,
            'offices' => $offices,
            'showcase' => $visible ? [
                'figure_url' => $visible->figureUrl(),
                'abstract' => $visible->abstract,
                'applications' => $visible->applications,
                'advantages' => $visible->advantages,
                'uniqueness' => $visible->uniqueness,
                'claims' => $visible->claims,
                'figures' => $visible->figures->map(fn ($f) => ['id' => $f->id, 'url' => $f->url(), 'caption' => $f->caption])->values(),
                'published' => $visible->published,
                'ai_drafted_at' => $visible->ai_drafted_at?->toIso8601String(),
            ] : null,
        ];
    }
}
