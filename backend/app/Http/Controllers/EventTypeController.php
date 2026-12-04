<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\DocketRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Rules & Workflows → Events: the firm's own event types (e.g. "Client instructions received" at one office). They can be
 * recorded on a case, start deadline rules and complete workflow stages like the built-in ones. Super admin and partner.
 */
class EventTypeController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return response()->json(['custom' => DocketRules::customEventTypes(), 'built_in_count' => count(DocketRules::EVENT_TYPES)]);
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate([
            'custom' => ['present', 'array', 'max:100'],
            'custom.*.label' => ['required', 'string', 'max:80'],
            'custom.*.key' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{2,40}$/'],
            'custom.*.offices' => ['nullable', 'array'],
            'custom.*.offices.*' => ['string', 'regex:/^[A-Za-z]{2,3}$/'],
        ]);

        $before = DocketRules::customEventTypes();
        $existingKeys = array_column($before, 'key');
        $list = [];
        $seen = [];
        foreach ($v['custom'] as $c) {
            $label = trim($c['label']);
            $key = $c['key'] ?? null;
            if (! $key) {
                $key = 'x_'.trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_');
                $key = substr($key, 0, 41);
            }
            abort_if(array_key_exists($key, DocketRules::EVENT_TYPES), 422, "“{$label}” clashes with a built-in event name. Choose a different name.");
            abort_if(isset($seen[$key]), 422, "Two events are called “{$label}”. Give each its own name.");
            abort_if(mb_strlen($key) < 3, 422, 'Give the event a longer name.');
            $seen[$key] = true;
            $list[] = ['key' => $key, 'label' => $label, 'offices' => array_values(array_unique(array_map('strtoupper', $c['offices'] ?? [])))];
        }

        // An event type already used by a recorded event, a rule or a stage cannot be removed.
        foreach (array_diff($existingKeys, array_column($list, 'key')) as $gone) {
            $inUse = DB::table('docket_events')->where('event_type', $gone)->exists()
                || DB::table('deadline_rule_definitions')->where('event_type', $gone)->exists();
            abort_if($inUse, 422, "The event “{$gone}” is already used on a case or in a rule, so it cannot be removed.");
        }

        DB::transaction(function () use ($list, $before, $request) {
            DB::table('system_settings')->updateOrInsert(['key' => 'custom_event_types'], ['value' => json_encode($list), 'updated_at' => now()]);
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'event_types_changed', 'subject_type' => 'Settings', 'subject_id' => 0,
                'metadata' => ['before' => array_column($before, 'label'), 'after' => array_column($list, 'label')],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->json(['custom' => $list]);
    }
}
