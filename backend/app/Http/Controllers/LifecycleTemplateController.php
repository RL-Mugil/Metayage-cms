<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\JurisdictionLifecycleStage;
use App\Models\JurisdictionLifecycleTemplate;
use App\Models\Project;
use App\Services\LifecycleReapplyService;
use App\Support\CaseStatuses;
use App\Support\DocketRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Rules & Workflows editor: workflow (lifecycle) templates per office and service code. A new or edited template is a Draft
 * version; it becomes the one new cases use when a different super_admin or partner approves it. Existing cases are never
 * changed by an edit: they are moved explicitly from the re-stage preview, with a snapshot that can be reverted.
 */
class LifecycleTemplateController extends Controller
{
    /** Built-in statuses; the full list including the firm's own is CaseStatuses::selectable(). */
    public const STATUSES = \App\Support\CaseStatuses::SELECTABLE;

    private function payloadRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'stages' => ['required', 'array', 'min:1', 'max:60'],
            'stages.*.stage_name' => ['required', 'string', 'max:160'],
            'stages.*.target_duration_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'stages.*.project_status' => ['nullable', Rule::in(\App\Support\CaseStatuses::selectable())],
            'stages.*.requires_document' => ['nullable', Rule::in(['Draft Document', 'Forms', 'none'])],
            'stages.*.advances_on_event_types' => ['nullable', 'array'],
            'stages.*.advances_on_event_types.*' => ['string', Rule::in(array_keys(DocketRules::allEventTypes()))],
        ];
    }

    public function meta(): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return response()->json(['statuses' => \App\Support\CaseStatuses::selectable(), 'event_types' => DocketRules::allEventTypes()]);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $templates = JurisdictionLifecycleTemplate::with('stages')
            ->when($request->query('office'), fn ($q, $v) => $q->where('jurisdiction', strtoupper((string) $v)))
            ->when($request->query('service'), fn ($q, $v) => $q->where('service_code', strtoupper((string) $v)))
            ->orderBy('jurisdiction')->orderBy('service_code')->orderByDesc('id')->limit(600)->get();
        $counts = Project::query()->whereNotNull('jurisdiction_lifecycle_template_id')->select('jurisdiction_lifecycle_template_id', DB::raw('count(*) as n'))
            ->groupBy('jurisdiction_lifecycle_template_id')->pluck('n', 'jurisdiction_lifecycle_template_id');

        return response()->json($templates->map(fn ($t) => $this->present($t, (int) ($counts[$t->id] ?? 0)))->values());
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate(array_merge($this->payloadRules(), [
            'jurisdiction' => ['required', 'string', 'regex:/^([A-Za-z]{2,3}|\*)$/'],
            'service_code' => ['required', 'string', 'regex:/^([A-Za-z0-9]{2,5}|\*)$/'],
            'parent_template_id' => ['nullable', 'integer', 'exists:jurisdiction_lifecycle_templates,id'],
        ]));

        return DB::transaction(function () use ($request, $v) {
            $office = strtoupper($v['jurisdiction']);
            $service = strtoupper($v['service_code']);
            $n = JurisdictionLifecycleTemplate::where('jurisdiction', $office)->where('service_code', $service)->count() + 1;
            $template = JurisdictionLifecycleTemplate::create([
                'jurisdiction' => $office, 'service_code' => $service, 'name' => $v['name'], 'notes' => $v['notes'] ?? null,
                'version' => 'E'.$n.'-'.now()->format('ymdHis'), 'effective_from' => now()->toDateString(), 'is_active' => false,
                'created_by' => $request->user()->id, 'parent_template_id' => $v['parent_template_id'] ?? null,
            ]);
            $this->writeStages($template, $v['stages']);
            $this->audit($request, 'create_lifecycle_template', $template, ['office' => $office, 'service' => $service]);

            return response()->json($this->present($template->fresh('stages'), 0), 201);
        });
    }

    public function update(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate($this->payloadRules());

        return DB::transaction(function () use ($request, $v, $id) {
            $template = JurisdictionLifecycleTemplate::lockForUpdate()->findOrFail($id);
            abort_if($template->is_active || $template->approved_at, 422, 'An approved template cannot be edited. Create a new version from it instead.');
            $template->update(['name' => $v['name'], 'notes' => $v['notes'] ?? null]);
            $template->stages()->delete();
            $this->writeStages($template, $v['stages']);
            $this->audit($request, 'update_lifecycle_template', $template, ['stages' => count($v['stages'])]);

            return response()->json($this->present($template->fresh('stages'), 0));
        });
    }

    public function approve(Request $request, int $id, LifecycleReapplyService $reapply): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $moveExisting = $request->boolean('move_existing_cases');

        return DB::transaction(function () use ($request, $id, $moveExisting, $reapply) {
            $template = JurisdictionLifecycleTemplate::lockForUpdate()->findOrFail($id);
            abort_if($template->is_active, 422, 'This template is already active.');
            abort_if($template->created_by && (int) $template->created_by === (int) $request->user()->id, 422, 'The author of a template cannot approve it.');
            abort_if($template->stages()->count() === 0, 422, 'A template needs at least one stage.');
            // the template it replaces is marked superseded (kept, with its approval date, so it is never mistaken for a draft)
            foreach (JurisdictionLifecycleTemplate::where('jurisdiction', $template->jurisdiction)->where('service_code', $template->service_code)
                ->where('is_active', true)->where('id', '!=', $template->id)->get() as $old) {
                $old->update(['is_active' => false, 'approved_at' => $old->approved_at ?? now()]);
            }
            $template->update(['is_active' => true, 'approved_by' => $request->user()->id, 'approved_at' => now(), 'effective_from' => now()->toDateString()]);
            $this->audit($request, 'approve_lifecycle_template', $template, ['version' => $template->version, 'move_existing_cases' => $moveExisting]);

            // Optionally move the open cases at this office and service onto the new workflow in the same step. Each case's old
            // stages are saved under one migration version so the whole move can be undone. Finished cases keep their record.
            $moved = ['moved' => 0, 'migration_version' => null, 'project_ids' => []];
            if ($moveExisting && $template->service_code !== '*' && $template->jurisdiction !== '*') {
                $version = 'approve-'.$template->id.'-'.now()->format('YmdHis');
                Project::whereRaw('UPPER(patent_office_code) = ?', [$template->jurisdiction])->whereRaw('UPPER(service_code) = ?', [$template->service_code])
                    ->orderBy('id')->get()
                    ->reject(fn (Project $p) => CaseStatuses::isFinished($p->status))
                    ->each(function (Project $p) use ($reapply, $version, $request, &$moved) {
                        if ($reapply->reapply($p, $version, $request->user()->id)) {
                            $moved['moved']++;
                            $moved['project_ids'][] = $p->id;
                        }
                    });
                $moved['migration_version'] = $version;
                $this->audit($request, 'restage_cases', $template, ['moved' => $moved['moved'], 'migration_version' => $version, 'on_approval' => true]);
            }

            return response()->json($this->present($template->fresh('stages'), 0) + $moved);
        });
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return DB::transaction(function () use ($request, $id) {
            $template = JurisdictionLifecycleTemplate::lockForUpdate()->findOrFail($id);
            abort_if($template->is_active || $template->approved_at, 422, 'Only a Draft template can be deleted.');
            abort_if(Project::where('jurisdiction_lifecycle_template_id', $template->id)->exists(), 422, 'Cases use this template.');
            $this->audit($request, 'delete_lifecycle_template', $template, ['version' => $template->version]);
            $template->delete();

            return response()->json(['message' => 'Template deleted.']);
        });
    }

    /** Cases that would move onto this active template (preview only). */
    public function restagePreview(int $id, LifecycleReapplyService $service): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $template = JurisdictionLifecycleTemplate::findOrFail($id);
        abort_unless($template->is_active && $template->service_code !== '*' && $template->jurisdiction !== '*', 422, 'Only an active workflow made for one office and one service can re-stage cases.');
        $rows = [];
        Project::query()->with('lifecycleTemplate')->whereRaw('UPPER(patent_office_code) = ?', [$template->jurisdiction])->whereRaw('UPPER(service_code) = ?', [$template->service_code])
            ->orderBy('id')->each(function (Project $p) use ($service, $template, &$rows) {
                $plan = $service->plan($p);
                if ($plan && (int) $plan['template']->id === (int) $template->id) {
                    $rows[] = ['project_id' => $p->id, 'docket_number' => $p->docket_number, 'status' => $p->status, 'from' => $plan['from'], 'to' => $plan['to'],
                        'old_completed' => $plan['old_completed'], 'new_completed' => $plan['new_completed']];
                }
            });

        return response()->json($rows);
    }

    public function restageApply(Request $request, int $id, LifecycleReapplyService $service): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate(['project_ids' => ['required', 'array', 'min:1', 'max:500'], 'project_ids.*' => ['integer']]);
        $template = JurisdictionLifecycleTemplate::findOrFail($id);
        abort_unless($template->is_active && $template->service_code !== '*' && $template->jurisdiction !== '*', 422, 'Only an active workflow made for one office and one service can re-stage cases.');
        $version = 'editor-'.$template->id.'-'.now()->format('YmdHis');
        $moved = 0;
        foreach (Project::whereIn('id', $v['project_ids'])->whereRaw('UPPER(patent_office_code) = ?', [$template->jurisdiction])->whereRaw('UPPER(service_code) = ?', [$template->service_code])->get() as $p) {
            if ($service->reapply($p, $version, $request->user()->id)) {
                $moved++;
            }
        }
        $this->audit($request, 'restage_cases', $template, ['moved' => $moved, 'migration_version' => $version]);

        return response()->json(['moved' => $moved, 'migration_version' => $version]);
    }

    public function restageRevert(Request $request, LifecycleReapplyService $service): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate(['migration_version' => ['required', 'string', 'max:32'], 'project_ids' => ['required', 'array', 'min:1'], 'project_ids.*' => ['integer']]);
        $reverted = 0;
        foreach (Project::whereIn('id', $v['project_ids'])->get() as $p) {
            if ($service->revert($p, $v['migration_version'], $request->user()->id)) {
                $reverted++;
            }
        }

        return response()->json(['reverted' => $reverted]);
    }

    private function writeStages(JurisdictionLifecycleTemplate $template, array $stages): void
    {
        foreach (array_values($stages) as $i => $s) {
            $gate = array_filter(['requires_document' => $s['requires_document'] ?? null, 'project_status' => $s['project_status'] ?? null, 'advances_on_event_types' => ! empty($s['advances_on_event_types']) ? array_values($s['advances_on_event_types']) : null]);
            JurisdictionLifecycleStage::create([
                'jurisdiction_lifecycle_template_id' => $template->id, 'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'stage_name' => $s['stage_name'],
                'sequence_order' => $i, 'target_duration_days' => $s['target_duration_days'] ?? 0, 'gate_criteria' => $gate,
            ]);
        }
    }

    private function present(JurisdictionLifecycleTemplate $t, int $cases): array
    {
        return ['id' => $t->id, 'jurisdiction' => $t->jurisdiction, 'service_code' => $t->service_code, 'name' => $t->name, 'version' => $t->version, 'notes' => $t->notes,
            'is_active' => $t->is_active, 'status' => $t->is_active ? 'Active' : ($t->approved_at ? 'Superseded' : 'Draft'), 'created_by' => $t->created_by, 'approved_at' => $t->approved_at?->toIso8601String(),
            'cases' => $cases, 'stages' => $t->stages->map(fn ($s) => ['stage_name' => $s->stage_name, 'target_duration_days' => $s->target_duration_days,
                'project_status' => $s->gate_criteria['project_status'] ?? null, 'requires_document' => $s->gate_criteria['requires_document'] ?? null, 'advances_on_event_types' => $s->gate_criteria['advances_on_event_types'] ?? []])->values()];
    }

    private function audit(Request $request, string $action, $subject, array $meta): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'action' => $action, 'subject_type' => class_basename($subject), 'subject_id' => $subject->id,
            'metadata' => $meta, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }
}
