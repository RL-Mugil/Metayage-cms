<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\JurisdictionLifecycleStage;
use App\Models\JurisdictionLifecycleTemplate;
use App\Models\Project;
use App\Models\ProjectStage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Adds, renames, removes and reorders workflow stages from the stage list a person sees on a case, for that case only or
 * for every open case of the same office and service. Progress is never reset: a stage that stays keeps its status and
 * dates. Each case's old stages are saved (project_stage_migration_snapshots) so the whole change can be undone.
 *
 * A row is ['name' => new name, 'from' => the stage's current name or null for a new stage,
 *           'project_status' => ?string (key absent = unchanged), 'advances_on_event_types' => string[] (key absent = unchanged)].
 */
class StageListService
{
    /** Open cases that share this case's office and service (the "all cases" audience), always including the case itself. */
    public function audience(Project $project): Collection
    {
        return Project::query()
            ->whereRaw('UPPER(patent_office_code) = ?', [strtoupper((string) $project->patent_office_code)])
            ->whereRaw('UPPER(service_code) = ?', [strtoupper((string) $project->service_code)])
            ->where(fn ($q) => $q->whereNotIn('status', \App\Support\CaseStatuses::finished())->orWhere('id', $project->id))
            ->orderBy('id')->get();
    }

    /** @return array{stages: array<int,array<string,mixed>>, cases: int, on_stage: array<string,int>} */
    public function describe(Project $project): array
    {
        $stages = $project->stages()->orderBy('sequence_order')->get();
        $onStage = [];
        foreach ($this->audience($project) as $p) {
            $active = $p->stages()->where('status', 'In Progress')->value('stage_name');
            if ($active) {
                $onStage[$active] = ($onStage[$active] ?? 0) + 1;
            }
        }

        return [
            'stages' => $stages->map(fn (ProjectStage $s) => ['name' => $s->stage_name, 'status' => $s->status, 'project_status' => $s->gate_criteria['project_status'] ?? null,
                'advances_on_event_types' => $s->gate_criteria['advances_on_event_types'] ?? [], 'requires_document' => $s->gate_criteria['requires_document'] ?? null,
                'pending_action' => $s->gate_criteria['pending_action'] ?? null, 'owner' => $s->gate_criteria['owner'] ?? null,
                'requires_mark_image' => (bool) ($s->gate_criteria['requires_mark_image'] ?? false)])->values()->all(),
            'cases' => $this->audience($project)->count(),
            'on_stage' => $onStage,
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $rows the full new list, in order
     * @return array{version: string, cases: int, template_id: ?int}
     */
    public function apply(Project $project, array $rows, string $scope, User $user, ?string $ip = null, ?string $agent = null): array
    {
        $version = 'sl-'.$project->id.'-'.now()->format('ymdHis');
        $before = $project->stages()->orderBy('sequence_order')->pluck('stage_name')->all();
        $removed = array_values(array_diff($before, array_filter(array_map(fn ($r) => $r['from'] ?? null, $rows))));

        return DB::transaction(function () use ($project, $rows, $scope, $user, $ip, $agent, $version, $before, $removed) {
            $templateId = null;
            $previousTemplateId = $project->jurisdiction_lifecycle_template_id;
            if ($scope === 'all') {
                [$templateId, $previousTemplateId] = $this->saveTemplate($project, $rows, $user);
                $targets = $this->audience($project);
            } else {
                $targets = collect([$project]);
            }

            foreach ($targets as $p) {
                $this->snapshot($p, $version, $previousTemplateId, $templateId);
                $this->restructure($p, $rows, $removed);
                if ($templateId) {
                    $p->update(['jurisdiction_lifecycle_template_id' => $templateId, 'lifecycle_template_version' => JurisdictionLifecycleTemplate::whereKey($templateId)->value('version')]);
                }
            }
            AuditLog::create([
                'user_id' => $user->id, 'action' => 'stage_list_changed', 'subject_type' => 'Project', 'subject_id' => $project->id,
                'metadata' => ['scope' => $scope, 'version' => $version, 'before' => $before, 'after' => array_column($rows, 'name'), 'cases' => $targets->count(),
                    'office' => $project->patent_office_code, 'service' => $project->service_code, 'template_id' => $templateId, 'previous_template_id' => $previousTemplateId],
                'ip_address' => $ip, 'user_agent' => $agent,
            ]);

            return ['version' => $version, 'cases' => $targets->count(), 'template_id' => $templateId];
        });
    }

    /** Puts every case changed by a version back as it was, and re-activates the template it replaced. */
    public function undo(string $version, User $user): int
    {
        $log = AuditLog::where('action', 'stage_list_changed')->where('metadata->version', $version)->first();
        abort_unless($log, 404, 'Nothing to undo.');
        $reverter = app(LifecycleReapplyService::class);
        $count = 0;
        foreach (DB::table('project_stage_migration_snapshots')->where('migration_version', $version)->pluck('project_id') as $pid) {
            $p = Project::find($pid);
            if ($p && $reverter->revert($p, $version, $user->id)) {
                $count++;
            }
        }
        $meta = $log->metadata;
        if (! empty($meta['template_id'])) {
            JurisdictionLifecycleTemplate::whereKey($meta['template_id'])->update(['is_active' => false]);
            if (! empty($meta['previous_template_id'])) {
                JurisdictionLifecycleTemplate::whereKey($meta['previous_template_id'])->update(['is_active' => true]);
            }
        }
        AuditLog::create(['user_id' => $user->id, 'action' => 'stage_list_undone', 'subject_type' => 'Project', 'subject_id' => $log->subject_id, 'metadata' => ['version' => $version, 'cases' => $count]]);

        return $count;
    }

    private function snapshot(Project $p, string $version, ?int $fromTemplate, ?int $toTemplate): void
    {
        $old = $p->stages()->orderBy('sequence_order')->get();
        DB::table('project_stage_migration_snapshots')->updateOrInsert(['project_id' => $p->id, 'migration_version' => $version], [
            'previous_stages' => json_encode($old->map->getAttributes()->values()),
            'mapping_summary' => json_encode(['from_template_id' => $p->jurisdiction_lifecycle_template_id, 'to_template_id' => $toTemplate, 'method' => 'stage_list_edit']),
        ]);
    }

    /**
     * New stage list for one case: rows in the given order; a row keeps the case's stage it came from (status, dates) and a
     * new row is added Pending, or Completed with no dates when the case is already past that point. Stages of the case
     * that are not in the list and were not removed stay where they were.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param string[] $removed names deleted by the editor
     */
    private function restructure(Project $p, array $rows, array $removed): void
    {
        $existing = $p->stages()->orderBy('sequence_order')->get();
        $byName = $existing->keyBy('stage_name');
        $activeOrder = $existing->firstWhere('status', 'In Progress')?->sequence_order;
        $used = [];
        $ordered = [];   // [ProjectStage|null, row]
        foreach ($rows as $row) {
            $stage = ($row['from'] ?? null) !== null ? $byName->get($row['from']) : null;
            if ($stage) {
                $used[$stage->id] = true;
            }
            $ordered[] = [$stage, $row];
        }
        // stages of this case the editor knows nothing about stay, placed after the stage that came before them
        foreach ($existing as $i => $stage) {
            if (isset($used[$stage->id]) || in_array($stage->stage_name, $removed, true)) {
                continue;
            }
            $prev = $i > 0 ? $existing[$i - 1] : null;
            $at = $prev ? collect($ordered)->search(fn ($pair) => $pair[0]?->id === $prev->id) : false;
            array_splice($ordered, $at === false ? count($ordered) : $at + 1, 0, [[$stage, null]]);
        }

        $removedActive = $existing->firstWhere(fn ($s) => $s->status === 'In Progress' && in_array($s->stage_name, $removed, true));
        foreach ($existing as $s) {
            if (isset($used[$s->id]) || ! in_array($s->stage_name, $removed, true)) {
                continue;
            }
            $s->delete();
        }

        // new rows: status relative to where the case is now
        $seq = 0;
        foreach ($ordered as $idx => [$stage, $row]) {
            if ($stage) {
                $changes = ['sequence_order' => $seq];
                if ($row) {
                    $changes['stage_name'] = $row['name'];
                    $gate = $stage->gate_criteria ?? [];
                    if (array_key_exists('project_status', $row)) {
                        $gate['project_status'] = $row['project_status'];
                    }
                    if (array_key_exists('advances_on_event_types', $row)) {
                        $gate['advances_on_event_types'] = array_values($row['advances_on_event_types'] ?? []);
                    }
                    if (array_key_exists('requires_document', $row)) {
                        $gate['requires_document'] = $row['requires_document'];
                    }
                    foreach (['pending_action', 'owner', 'requires_mark_image'] as $k) {
                        if (array_key_exists($k, $row)) {
                            $gate[$k] = $row[$k];
                        }
                    }
                    $changes['gate_criteria'] = array_filter($gate, fn ($v) => $v !== null && $v !== []);
                }
                $stage->update($changes);
            } else {
                $pastIt = $activeOrder !== null && collect($ordered)->slice(0, $idx)->contains(fn ($pair) => $pair[0] && $pair[0]->status === 'In Progress') === false
                    && collect($ordered)->slice($idx + 1)->contains(fn ($pair) => $pair[0] && $pair[0]->status === 'In Progress');
                ProjectStage::create([
                    'project_id' => $p->id, 'stage_name' => $row['name'], 'sequence_order' => $seq,
                    'status' => $pastIt ? 'Completed' : 'Pending', 'duration_days' => 0,
                    'gate_criteria' => array_filter(['pending_action' => $row['pending_action'] ?? null, 'owner' => $row['owner'] ?? null, 'requires_mark_image' => ! empty($row['requires_mark_image']) ? true : null, 'requires_document' => $row['requires_document'] ?? null, 'project_status' => $row['project_status'] ?? null, 'advances_on_event_types' => ! empty($row['advances_on_event_types']) ? array_values($row['advances_on_event_types']) : null]),
                ]);
            }
            $seq++;
        }

        // the stage the case was on was removed: the next one takes over
        if ($removedActive && ! $p->stages()->where('status', 'In Progress')->exists() && ! in_array($p->status, \App\Support\CaseStatuses::finished(), true)) {
            $next = $p->stages()->where('sequence_order', '>=', $removedActive->sequence_order)->where('status', 'Pending')->orderBy('sequence_order')->first()
                ?? $p->stages()->where('status', 'Pending')->orderBy('sequence_order')->first();
            if ($next) {
                $next->update(['status' => 'In Progress']);
            }
        }
        app(ProjectStatusSync::class)->sync($p->fresh());
    }

    /** @return array{0:int,1:?int} [new template id, previous template id] */
    private function saveTemplate(Project $project, array $rows, User $user): array
    {
        $office = strtoupper((string) $project->patent_office_code);
        $service = strtoupper((string) $project->service_code);
        $previous = JurisdictionLifecycleTemplate::with('stages')->where('jurisdiction', $office)->where('service_code', $service)->where('is_active', true)->orderByDesc('id')->first();
        $oldStages = $previous ? $previous->stages->keyBy('stage_name') : collect();
        if ($previous) {
            $previous->update(['is_active' => false, 'approved_at' => $previous->approved_at ?? now()]);
        }
        $n = JurisdictionLifecycleTemplate::where('jurisdiction', $office)->where('service_code', $service)->count() + 1;
        $template = JurisdictionLifecycleTemplate::create([
            'jurisdiction' => $office, 'service_code' => $service, 'name' => $previous?->name ?? ($office.' '.$service.' workflow'),
            'version' => 'S'.$n.'-'.now()->format('ymdHis'), 'effective_from' => now()->toDateString(), 'is_active' => true,
            'approved_by' => $user->id, 'approved_at' => now(), 'created_by' => $user->id, 'parent_template_id' => $previous?->id,
            'notes' => 'Changed from the case stage list by '.$user->name,
        ]);
        foreach (array_values($rows) as $i => $row) {
            $gate = $oldStages->get($row['from'] ?? '')?->gate_criteria ?? [];
            if (array_key_exists('project_status', $row)) {
                $gate['project_status'] = $row['project_status'];
            }
            if (array_key_exists('advances_on_event_types', $row)) {
                $gate['advances_on_event_types'] = array_values($row['advances_on_event_types'] ?? []);
            }
            if (array_key_exists('requires_document', $row)) {
                $gate['requires_document'] = $row['requires_document'];
            }
            foreach (['pending_action', 'owner', 'requires_mark_image'] as $k) {
                if (array_key_exists($k, $row)) {
                    $gate[$k] = $row[$k];
                }
            }
            JurisdictionLifecycleStage::create([
                'jurisdiction_lifecycle_template_id' => $template->id, 'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'stage_name' => $row['name'],
                'sequence_order' => $i, 'target_duration_days' => 0, 'gate_criteria' => array_filter($gate, fn ($v) => $v !== null && $v !== []),
            ]);
        }

        return [$template->id, $previous?->id];
    }
}
