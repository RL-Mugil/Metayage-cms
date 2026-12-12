<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\StageListService;
use App\Support\DocketRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * "Add or change stages" on a case: the stage list a person sees can be edited in place, for that case only or for every
 * open case of the same office and service. Super admin and partner only; no approval step, but every change is logged
 * and can be undone (StageListService).
 */
class StageListController extends Controller
{
    public function show(Project $project, StageListService $service): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return response()->json($service->describe($project) + [
            'office' => $project->patent_office_code, 'service' => $project->service_code,
            'statuses' => \App\Support\CaseStatuses::selectable(), 'event_types' => DocketRules::allEventTypes(),
        ]);
    }

    public function update(Request $request, Project $project, StageListService $service): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate([
            'scope' => ['required', Rule::in(['case', 'all'])],
            'rows' => ['required', 'array', 'min:1', 'max:80'],
            'rows.*.name' => ['required', 'string', 'max:160'],
            'rows.*.from' => ['nullable', 'string', 'max:160'],
            'rows.*.project_status' => ['nullable', Rule::in(\App\Support\CaseStatuses::selectable())],
            'rows.*.pending_action' => ['nullable', 'string', 'max:120'],
            'rows.*.owner' => ['nullable', Rule::in(['client', 'internal'])],
            'rows.*.requires_mark_image' => ['nullable', 'boolean'],
            'rows.*.requires_document' => ['nullable', Rule::in(['Draft Document', 'Forms', 'none'])],
            'rows.*.advances_on_event_types' => ['nullable', 'array'],
            'rows.*.advances_on_event_types.*' => ['string', Rule::in(array_keys(DocketRules::allEventTypes()))],
        ]);
        $rows = array_map(fn ($r) => array_merge($r, ['name' => trim($r['name'])]), $v['rows']);
        $names = array_map(fn ($r) => mb_strtolower($r['name']), $rows);
        abort_if(in_array('', $names, true), 422, 'Every stage needs a name.');
        abort_if(count($names) !== count(array_unique($names)), 422, 'Two stages have the same name. Give each stage its own name.');
        $froms = array_filter(array_column($rows, 'from'));
        abort_if(count($froms) !== count(array_unique($froms)), 422, 'The stage list is out of date. Close this window and open it again.');

        $result = $service->apply($project, $rows, $v['scope'], $request->user(), $request->ip(), $request->userAgent());

        return response()->json($result + ['stage_names' => $project->stages()->orderBy('sequence_order')->pluck('stage_name')->all()]);
    }

    public function undo(Request $request, Project $project, StageListService $service): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate(['version' => ['required', 'string', 'max:32']]);

        return response()->json(['reverted' => $service->undo($v['version'], $request->user())]);
    }
}
