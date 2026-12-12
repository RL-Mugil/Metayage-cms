<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\DeadlineRuleDefinition;
use App\Models\OfficeHoliday;
use App\Services\DeadlineRuleEngine;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Rules & Workflows editor: deadline rules per office and service, and office holidays. Creating and editing needs the
 * same permission as approving (super_admin, partner); a rule only takes effect once a different person approves it
 * (DocketController::approveRule). An approved rule is never edited: copy it as a new version.
 */
class DeadlineRuleController extends Controller
{
    private function rules(?DeadlineRuleDefinition $existing = null): array
    {
        return [
            'jurisdiction' => ['required', 'string', 'regex:/^[A-Za-z]{2,3}$/'],
            'service_code' => ['nullable', 'string', 'min:2', 'max:5'],
            'event_type' => ['required', 'string', Rule::in(array_keys(DocketRules::allEventTypes()))],
            'title' => ['required', 'string', 'max:160'],
            'legal_basis' => ['nullable', 'string', 'max:2000'],
            'anchor_field' => ['required', Rule::in(array_keys(DeadlineRuleEngine::ANCHORS))],
            'offset_unit' => ['required', Rule::in(['days', 'months', 'years'])],
            'offset_value' => ['required', 'integer', 'min:0', 'max:1200'],
            'adjust_rule' => ['required', Rule::in(array_keys(DeadlineRuleEngine::ADJUSTMENTS))],
            'outer_offset_value' => ['nullable', 'integer', 'min:0', 'max:1200'],
            'outer_offset_unit' => ['nullable', Rule::in(['days', 'months', 'years'])],
            'risk_level' => ['required', Rule::in(['Low', 'Medium', 'High', 'Critical'])],
            'suppress_builtin' => ['sometimes', 'boolean'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'version' => ['sometimes', 'string', 'max:32'],
        ];
    }

    public function meta(): JsonResponse
    {
        Gate::authorize('view-rules');

        return response()->json([
            'anchors' => DeadlineRuleEngine::ANCHORS, 'adjustments' => DeadlineRuleEngine::ADJUSTMENTS,
            'units' => ['days', 'months', 'years'], 'risk_levels' => ['Low', 'Medium', 'High', 'Critical'],
            'event_types' => DocketRules::allEventTypes(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view-rules');
        $q = DeadlineRuleDefinition::with('approver:id,name')
            ->when($request->query('office'), fn ($q, $v) => $q->where('jurisdiction', strtoupper((string) $v)))
            ->when($request->query('service'), fn ($q, $v) => $q->where('service_code', strtoupper((string) $v)))
            ->when($request->query('event'), fn ($q, $v) => $q->where('event_type', $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->orderBy('jurisdiction')->orderBy('event_type')->orderBy('rule_code')->orderByDesc('version');

        return response()->json($q->limit(1000)->get());
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate($this->rules());

        return DB::transaction(function () use ($request, $v) {
            $office = strtoupper($v['jurisdiction']);
            $service = isset($v['service_code']) ? strtoupper($v['service_code']) : null;
            $code = $this->nextCode($office, $service, $v['event_type']);
            $rule = DeadlineRuleDefinition::create(array_merge($v, [
                'jurisdiction' => $office, 'service_code' => $service, 'rule_code' => $code, 'version' => $v['version'] ?? '1',
                'right_type' => 'Patent', 'status' => 'Draft', 'source_type' => 'Firm', 'created_by' => $request->user()->id,
            ]));
            $this->audit($request, 'create_deadline_rule', $rule, ['rule_code' => $rule->rule_code]);

            return response()->json($rule->fresh('approver:id,name'), 201);
        });
    }

    public function update(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate($this->rules());

        return DB::transaction(function () use ($request, $v, $id) {
            $rule = DeadlineRuleDefinition::lockForUpdate()->findOrFail($id);
            abort_unless($rule->status === 'Draft', 422, 'Only a Draft rule can be edited. Copy an approved rule as a new version instead.');
            $rule->update(array_merge($v, ['jurisdiction' => strtoupper($v['jurisdiction']), 'service_code' => isset($v['service_code']) ? strtoupper($v['service_code']) : null]));
            $this->audit($request, 'update_deadline_rule', $rule, ['rule_code' => $rule->rule_code]);

            return response()->json($rule->fresh('approver:id,name'));
        });
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return DB::transaction(function () use ($request, $id) {
            $rule = DeadlineRuleDefinition::lockForUpdate()->findOrFail($id);
            abort_unless($rule->status === 'Draft', 422, 'Only a Draft rule can be deleted. Retire an approved rule instead.');
            $this->audit($request, 'delete_deadline_rule', $rule, ['rule_code' => $rule->rule_code]);
            $rule->delete();

            return response()->json(['message' => 'Rule deleted.']);
        });
    }

    /** The rules built into the code for an office (India, US), computed from a sample event date, so they can be seen and copied. */
    public function builtin(Request $request): JsonResponse
    {
        Gate::authorize('view-rules');
        $office = strtoupper((string) $request->query('office', 'IN'));
        $base = Carbon::create(2026, 1, 1);
        $out = [];
        foreach (DocketRules::eventTypesFor($office) as $type => $label) {
            try {
                $defs = DocketRules::deadlinesFor($type, $base->copy(), null, $office);
            } catch (\Throwable) {
                continue;
            }
            foreach ($defs as $d) {
                $days = (int) $base->diffInDays($d['due_date'], false);
                $outer = $d['extended_due_date'] ? (int) $base->diffInDays($d['extended_due_date'], false) : null;
                $out[] = ['event_type' => $type, 'event' => $label, 'title' => $d['title'], 'legal_basis' => $d['legal_basis'],
                    'days_after_event' => $days, 'outer_days_after_event' => $outer,
                    'note' => sprintf('Created when "%s" is recorded on a %s case. Due about %d days (%s) after that date%s. Missing it can lose rights, so the portal also reminds the team before it.',
                        $label, $office, $days, $days >= 28 ? round($days / 30.4, 1).' months' : $days.' days',
                        $outer ? sprintf(', and it can be extended to about %d days on request', $outer) : '')];
            }
        }

        return response()->json($out);
    }

    public function holidays(Request $request): JsonResponse
    {
        Gate::authorize('view-rules');

        return response()->json(OfficeHoliday::when($request->query('office'), fn ($q, $o) => $q->where('office', strtoupper((string) $o)))
            ->orderBy('office')->orderBy('holiday_date')->limit(2000)->get());
    }

    public function storeHoliday(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate(['office' => ['required', 'string', 'regex:/^[A-Za-z]{2,3}$/'], 'holiday_date' => ['required', 'date'], 'name' => ['required', 'string', 'max:120']]);
        $v['office'] = strtoupper($v['office']);
        $h = OfficeHoliday::updateOrCreate(['office' => $v['office'], 'holiday_date' => $v['holiday_date']], ['name' => $v['name'], 'created_by' => $request->user()->id]);
        $this->audit($request, 'save_office_holiday', $h, ['office' => $h->office, 'date' => $v['holiday_date']]);

        return response()->json($h, 201);
    }

    public function destroyHoliday(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $h = OfficeHoliday::findOrFail($id);
        $this->audit($request, 'delete_office_holiday', $h, ['office' => $h->office, 'date' => $h->holiday_date->toDateString()]);
        $h->delete();

        return response()->json(['message' => 'Holiday removed.']);
    }

    private function nextCode(string $office, ?string $service, string $event): string
    {
        $stem = strtoupper($office.'.'.($service ?: 'ALL').'.'.$event);
        $n = DeadlineRuleDefinition::where('rule_code', 'like', $stem.'.%')->count() + 1;

        return $stem.'.'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }

    private function audit(Request $request, string $action, $subject, array $meta): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'action' => $action, 'subject_type' => class_basename($subject), 'subject_id' => $subject->id,
            'metadata' => $meta, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }
}
