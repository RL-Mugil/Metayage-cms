<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Project;
use App\Support\CaseStatuses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Rules & Workflows → Statuses: the firm's own case statuses (for example "Awaiting client", "Under appeal"), beside the
 * built-in ones. A status can be marked as one that ends the case. Super admin and partner; effective at once, audited.
 */
class CaseStatusController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return response()->json(['statuses' => CaseStatuses::all(), 'colours' => CaseStatuses::COLOUR_NAMES]);
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate([
            'custom' => ['present', 'array', 'max:40'],
            'custom.*.name' => ['required', 'string', 'min:2', 'max:40'],
            'custom.*.finished' => ['sometimes', 'boolean'],
            'custom.*.colour' => ['nullable', Rule::in(CaseStatuses::COLOUR_NAMES)],
        ]);

        $before = CaseStatuses::custom();
        $list = [];
        $seen = array_map('mb_strtolower', array_merge(CaseStatuses::SELECTABLE, CaseStatuses::FINISHED, ['Draft', 'Active']));
        foreach ($v['custom'] as $c) {
            $name = trim(preg_replace('/\s+/', ' ', $c['name']));
            abort_if(in_array(mb_strtolower($name), $seen, true), 422, "“{$name}” is already a status. Give it a different name.");
            $seen[] = mb_strtolower($name);
            $list[] = ['name' => $name, 'finished' => (bool) ($c['finished'] ?? false), 'colour' => $c['colour'] ?? 'slate'];
        }

        // A status that cases are using cannot be removed.
        foreach (array_diff(array_column($before, 'name'), array_column($list, 'name')) as $gone) {
            abort_if(Project::where('status', $gone)->exists(), 422, "Cases are still “{$gone}”. Move them to another status before removing it.");
        }

        DB::transaction(function () use ($list, $before, $request) {
            DB::table('system_settings')->updateOrInsert(['key' => 'custom_statuses'], ['value' => json_encode($list), 'updated_at' => now()]);
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'case_statuses_changed', 'subject_type' => 'Settings', 'subject_id' => 0,
                'metadata' => ['before' => array_column($before, 'name'), 'after' => array_column($list, 'name')], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json(['statuses' => CaseStatuses::all()]);
    }
}
