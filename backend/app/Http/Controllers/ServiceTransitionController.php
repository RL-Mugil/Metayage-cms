<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\PatentApplication;
use App\Models\ServiceTransitionRule;
use App\Support\DocketRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Rules & Workflows → Next services: which service a case may move on to at an office (e.g. at EP, after the filing
 * service the firm may open the examination service). Super admin and partner; effective at once, audited.
 */
class ServiceTransitionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $rules = ServiceTransitionRule::query()
            ->when($request->query('office'), fn ($q, $v) => $q->where('jurisdiction', strtoupper((string) $v)))
            ->orderBy('jurisdiction')->orderBy('from_service_code')->orderBy('to_service_code')->limit(1000)->get();

        return response()->json([
            'rules' => $rules,
            'event_types' => DocketRules::allEventTypes(),
            'application_statuses' => PatentApplication::LEGAL_STATUSES,
        ]);
    }

    private function rules(): array
    {
        return [
            'jurisdiction' => ['required', 'string', 'regex:/^[A-Za-z]{2,3}$/'],
            'from_service_code' => ['required', 'string', 'min:2', 'max:5'],
            'to_service_code' => ['required', 'string', 'min:2', 'max:5'],
            'required_event_type' => ['nullable', 'string', Rule::in(array_keys(DocketRules::allEventTypes()))],
            'required_application_status' => ['nullable', Rule::in(PatentApplication::LEGAL_STATUSES)],
            'description' => ['nullable', 'string', 'max:240'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate($this->rules());
        $v = $this->normalise($v);
        abort_if($v['from_service_code'] === $v['to_service_code'], 422, 'The next service must be a different service.');
        abort_if(ServiceTransitionRule::where(['jurisdiction' => $v['jurisdiction'], 'from_service_code' => $v['from_service_code'], 'to_service_code' => $v['to_service_code']])->exists(),
            422, 'This office already allows that move. Edit the existing one.');

        $rule = DB::transaction(function () use ($v, $request) {
            $rule = ServiceTransitionRule::create($v + ['is_active' => true]);
            $this->audit($request, 'service_transition_created', $rule);

            return $rule;
        });

        return response()->json($rule, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $rule = ServiceTransitionRule::findOrFail($id);
        $v = $this->normalise($request->validate($this->rules()));
        abort_if($v['from_service_code'] === $v['to_service_code'], 422, 'The next service must be a different service.');
        DB::transaction(function () use ($rule, $v, $request) {
            $rule->update($v);
            $this->audit($request, 'service_transition_updated', $rule);
        });

        return response()->json($rule->fresh());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $rule = ServiceTransitionRule::findOrFail($id);
        DB::transaction(function () use ($rule, $request) {
            $this->audit($request, 'service_transition_deleted', $rule);
            $rule->delete();
        });

        return response()->json(['deleted' => true]);
    }

    private function normalise(array $v): array
    {
        $v['jurisdiction'] = strtoupper($v['jurisdiction']);
        $v['from_service_code'] = strtoupper($v['from_service_code']);
        $v['to_service_code'] = strtoupper($v['to_service_code']);
        $v['description'] = trim((string) ($v['description'] ?? '')) ?: "After {$v['from_service_code']}, {$v['to_service_code']} may be opened.";
        $v['required_event_type'] = $v['required_event_type'] ?? null;
        $v['required_application_status'] = $v['required_application_status'] ?? null;

        return $v;
    }

    private function audit(Request $request, string $action, ServiceTransitionRule $rule): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => $action, 'subject_type' => 'ServiceTransitionRule', 'subject_id' => $rule->id,
            'metadata' => $rule->only(['jurisdiction', 'from_service_code', 'to_service_code', 'required_event_type', 'required_application_status']),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}
