<?php

namespace App\Http\Controllers;

use App\Models\DocketDeadline;
use App\Models\DeadlineRuleDefinition;
use App\Models\AuditLog;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Models\User;
use App\Services\InventionFamilyService;
use App\Services\RenewalPaymentService;
use App\Services\RenewalScheduleService;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DocketController extends Controller
{
    /**
     * Events, deadlines and renewal schedule for one project's application.
     */
    public function show(Request $request, $projectId)
    {
        $project = Project::with('patentApplication.renewals')->findOrFail($projectId);
        $this->authorize('view', $project);
        $app = $project->patentApplication;

        $deadlines = DocketDeadline::with(['event', 'reviewer:id,name', 'ruleDefinition.approver:id,name'])
            ->where(function ($q) use ($project, $app) {
                $q->where('project_id', $project->id);
                if ($app) {
                    $q->orWhere('patent_application_id', $app->id);
                }
            })
            ->orderByRaw("CASE WHEN status = 'Open' THEN 0 ELSE 1 END")
            ->orderBy('due_date')
            ->get();

        $events = \App\Models\DocketEvent::with('creator:id,name')
            ->where(function ($q) use ($project, $app) {
                $q->where('project_id', $project->id);
                if ($app) {
                    $q->orWhere('patent_application_id', $app->id);
                }
            })
            ->orderByDesc('event_date')
            ->get();

        return response()->json([
            'application' => $app,
            'events'      => $events,
            'deadlines'   => $deadlines,
            'renewals'    => $app?->renewals ?? [],
            'event_types' => DocketRules::eventTypesFor(DocketRules::jurisdictionOf($project, $app)),
            'rule_engine' => [
                'jurisdiction' => strtoupper((string) ($project->patent_office_code ?: $app?->jurisdiction ?: 'IN')),
                'approved_rules' => DeadlineRuleDefinition::where('jurisdiction', strtoupper((string) ($project->patent_office_code ?: $app?->jurisdiction ?: 'IN')))->where('status', 'Approved')->count(),
                'draft_rules' => DeadlineRuleDefinition::where('jurisdiction', strtoupper((string) ($project->patent_office_code ?: $app?->jurisdiction ?: 'IN')))->where('status', 'Draft')->count(),
                'reviewer' => $project->docketReviewer()->first(['id', 'name']),
            ],
            'capabilities' => [
                'can_manage' => ! $request->user()->isClientRole()
                    && $request->user()->can('update', $project),
                'can_approve_rules' => Gate::allows('approve-deadline-rules'),
                'can_review_deadlines' => Gate::allows('review-docket-deadline', $project),
            ],
        ]);
    }

    /**
     * Record a docket event; statutory deadlines are generated automatically.
     */
    public function storeEvent(Request $request, $projectId)
    {
        $validated = $request->validate([
            'event_type' => 'required|string|in:' . implode(',', array_keys(DocketRules::allEventTypes())),
            'event_date' => 'required|date',
            'notes'      => 'nullable|string|max:2000',
        ]);

        $project = Project::findOrFail($projectId);
        $this->authorize('update', $project);

        $eventDate = Carbon::parse($validated['event_date']);
        $event = DB::transaction(function () use ($validated, $eventDate, $project, $request) {
            $event = DocketRules::recordEvent(
                $validated['event_type'], $eventDate, $project->id, $project->patent_application_id,
                $validated['notes'] ?? null, $request->user()->id
            );
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'record_docket_event',
                'subject_type' => 'DocketEvent', 'subject_id' => $event->id,
                'metadata' => ['project_id' => $project->id, 'event_type' => $event->event_type, 'event_date' => $eventDate->toDateString(), 'deadlines_created' => $event->deadlines()->count()],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
            return $event;
        });

        return response()->json($event->load('deadlines'), 201);
    }

    /**
     * Staff-side shortcut for recording a renewal/maintenance fee payment directly —
     * additional to (not a replacement for) the client-portal approve/invoice/pay loop
     * (RenewalActionController). Marks the application's RenewalSchedule rows Paid up
     * through the given year, anchors every later year's due date to the payment date
     * (an "anniversary of payment" rule that only kicks in prospectively, from an actual
     * payment — it never touches an already Paid/Waived row), advances the resolved
     * project's own renewal ProjectStage rows to match, and — if this is the first-ever
     * renewal payment recorded on a granted application with no REN/RNF engagement yet —
     * auto-creates that successor engagement via the existing elevation mechanism.
     */
    public function storeRenewalPaid(Request $request, $projectId)
    {
        $validated = $request->validate([
            'paid_through_year' => 'required|integer|min:1|max:30',
            'paid_date'         => 'required|date',
            'notes'             => 'nullable|string|max:2000',
        ]);

        $project = Project::with('patentApplication')->findOrFail($projectId);
        $this->authorize('update', $project);

        $app = $project->patentApplication;
        if (! $app) {
            return response()->json(['message' => 'This case has no linked patent application yet — link an application number before docketing a renewal payment.'], 422);
        }

        $paidDate = Carbon::parse($validated['paid_date']);
        $paidThroughYear = (int) $validated['paid_through_year'];
        $user = $request->user();

        $service = app(RenewalPaymentService::class);
        if (DocketRules::jurisdictionOf($project, $app) === 'US') {
            if (! in_array($paidThroughYear, [4, 8, 12], true)) {
                throw ValidationException::withMessages([
                    'paid_through_year' => 'For a US patent choose the maintenance fee paid: 3.5, 7.5 or 11.5 years (4, 8 or 12).',
                ]);
            }
            $target = $service->recordUsMaintenance($project, $app, $paidThroughYear, $paidDate, $validated['notes'] ?? null, $user, $request->ip(), $request->userAgent());
        } elseif (\App\Models\RenewalCalendar::configFor(DocketRules::jurisdictionOf($project, $app)) !== null && DocketRules::jurisdictionOf($project, $app) !== 'IN') {
            // Offices with an editor-managed renewal calendar (EP, GB, AU, NZ, SG, CA, any added office): rows keep their calendar dates.
            $cfg = \App\Models\RenewalCalendar::configFor(DocketRules::jurisdictionOf($project, $app));
            if ($paidThroughYear < (int) $cfg['first'] || $paidThroughYear > (int) $cfg['last']) {
                throw ValidationException::withMessages(['paid_through_year' => 'This office charges renewal fees for years '.$cfg['first'].' to '.$cfg['last'].'.']);
            }
            $service->recordOnCalendar($project, $app, $paidThroughYear, $paidDate, $validated['notes'] ?? null, $user, $request->ip(), $request->userAgent());
            $target = $project;
        } else {
            if ($paidThroughYear < 3 || $paidThroughYear > 20) {
                throw ValidationException::withMessages(['paid_through_year' => 'Indian renewal fees are paid for years 3 to 20.']);
            }
            $target = $service->record($project, $app, $paidThroughYear, $paidDate, $validated['notes'] ?? null, $user, $request->ip(), $request->userAgent());
        }

        return response()->json($target->fresh(['stages', 'patentApplication']));
    }

    public function updateEvent(Request $request, $eventId)
    {
        $validated = $request->validate([
            'event_type' => 'required|string|in:'.implode(',', array_keys(DocketRules::allEventTypes())),
            'event_date' => 'required|date',
            'notes' => 'nullable|string|max:2000',
        ]);
        $event = \App\Models\DocketEvent::with(['project', 'application'])->findOrFail($eventId);
        $project = $event->project ?? $event->application?->projects()->first();
        abort_unless($project, 404);
        $this->authorize('update', $project);

        DB::transaction(function () use ($request, $event, $project, $validated): void {
            // only untouched generated rows are replaced; Completed, Waived, edited or manual ones stay
            $event->deadlines()->where('status', 'Open')->where('operational_adjustment', 'none')->whereIn('source_type', ['Built-in Rule', 'System Rule'])->delete();
            $event->update($validated);
            DocketRules::generateDeadlines($event, $project, $event->application);
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'update_docket_event',
                'subject_type' => 'DocketEvent', 'subject_id' => $event->id,
                'metadata' => $validated + ['deadlines_regenerated' => $event->deadlines()->count()],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->json($event->fresh()->load('deadlines'));
    }

    public function destroyEvent(Request $request, $eventId)
    {
        $event = \App\Models\DocketEvent::with(['project', 'application.projects'])->findOrFail($eventId);
        $project = $event->project ?? $event->application?->projects->first();
        abort_unless($project, 404);
        $this->authorize('update', $project);
        DB::transaction(function () use ($request, $event): void {
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'delete_docket_event',
                'subject_type' => 'DocketEvent', 'subject_id' => $event->id,
                'metadata' => ['event_type' => $event->event_type, 'event_date' => $event->event_date?->toDateString()],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
            $event->delete();
        });
        return response()->json(['message' => 'Docket event deleted.']);
    }

    public function storeDeadline(Request $request, $projectId)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255', 'due_date' => 'required|date',
            'extended_due_date' => 'nullable|date|after_or_equal:due_date',
            'legal_basis' => 'nullable|string|max:500', 'notes' => 'nullable|string|max:2000',
            'risk_level' => 'required|string|in:Low,Medium,High,Critical',
        ]);
        $project = Project::with('patentApplication')->findOrFail($projectId);
        $this->authorize('update', $project);
        $deadline = DB::transaction(function () use ($request, $project, $validated): DocketDeadline {
            $deadline = DocketDeadline::create($validated + [
                'project_id' => $project->id, 'ip_record_id' => $project->ip_record_id,
                'patent_application_id' => $project->patentApplication?->id,
                'statutory_due_date' => $validated['due_date'], 'source_type' => 'Manual',
                'review_status' => 'Approved', 'status' => 'Open',
            ]);
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'create_docket_deadline',
                'subject_type' => 'DocketDeadline', 'subject_id' => $deadline->id,
                'metadata' => ['project_id' => $project->id, 'due_date' => $deadline->due_date->toDateString()],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
            return $deadline;
        });
        return response()->json($deadline, 201);
    }

    /**
     * Complete / waive / reopen a deadline.
     */
    public function updateDeadline(Request $request, $deadlineId)
    {
        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'due_date' => 'sometimes|required|date',
            'extended_due_date' => 'nullable|date',
            'legal_basis' => 'nullable|string|max:500',
            'risk_level' => 'sometimes|required|string|in:Low,Medium,High,Critical',
            'status' => 'sometimes|required|string|in:Open,Completed,Missed,Waived',
            'notes'  => 'nullable|string|max:2000',
        ]);

        $deadline = DocketDeadline::with(['project', 'application.projects'])->findOrFail($deadlineId);
        $project = $deadline->project ?? $deadline->application?->projects->first();
        abort_unless($project, 404);
        $this->authorize('update', $project);
        DB::transaction(function () use ($request, $deadline, $validated): void {
            $changes = $validated;
            // the statutory date is the law's date: set once, never overwritten by an operational edit
            if (isset($validated['due_date']) && ! $deadline->statutory_due_date) $changes['statutory_due_date'] = $validated['due_date'];
            if (isset($validated['status'])) $changes['completed_at'] = $validated['status'] === 'Completed' ? now() : null;
            $deadline->update($changes);
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'deadline_status_change', 'subject_type' => 'DocketDeadline',
                'subject_id' => $deadline->id, 'metadata' => ['status' => $deadline->status, 'notes' => $validated['notes'] ?? null],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->json($deadline);
    }

    public function destroyDeadline(Request $request, $deadlineId)
    {
        $deadline = DocketDeadline::with(['project', 'application.projects'])->findOrFail($deadlineId);
        $project = $deadline->project ?? $deadline->application?->projects->first();
        abort_unless($project, 404);
        $this->authorize('update', $project);
        DB::transaction(function () use ($request, $deadline): void {
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'delete_docket_deadline',
                'subject_type' => 'DocketDeadline', 'subject_id' => $deadline->id,
                'metadata' => ['title' => $deadline->title, 'due_date' => $deadline->due_date?->toDateString()],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
            $deadline->delete();
        });
        return response()->json(['message' => 'Deadline deleted.']);
    }

    public function rules(Request $request)
    {
        Gate::authorize('approve-deadline-rules');
        return response()->json(DeadlineRuleDefinition::with('approver:id,name')
            ->orderBy('jurisdiction')->orderBy('event_type')->orderBy('rule_code')->get());
    }

    public function approveRule(Request $request, $ruleId)
    {
        Gate::authorize('approve-deadline-rules');
        $validated = $request->validate(['status' => 'required|string|in:Approved,Retired']);

        return DB::transaction(function () use ($request, $validated, $ruleId) {
            $rule = DeadlineRuleDefinition::lockForUpdate()->findOrFail($ruleId);
            abort_if($validated['status'] === 'Approved' && (int) $rule->created_by === (int) $request->user()->id, 422, 'The rule creator cannot approve the same rule version.');
            $rule->update([
                'status' => $validated['status'],
                'approved_by' => $validated['status'] === 'Approved' ? $request->user()->id : null,
                'approved_at' => $validated['status'] === 'Approved' ? now() : null,
            ]);
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'deadline_rule_status_change',
                'subject_type' => 'DeadlineRuleDefinition', 'subject_id' => $rule->id,
                'metadata' => ['rule_code' => $rule->rule_code, 'version' => $rule->version, 'status' => $rule->status],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
            return response()->json($rule->fresh('approver:id,name'));
        });
    }

    public function copyRule(Request $request, $ruleId)
    {
        Gate::authorize('approve-deadline-rules');
        $validated = $request->validate(['version' => ['required', 'string', 'max:32'], 'effective_from' => ['required', 'date']]);
        return DB::transaction(function () use ($request, $validated, $ruleId) {
            $source = DeadlineRuleDefinition::lockForUpdate()->findOrFail($ruleId);
            $copy = $source->replicate(['status', 'approved_by', 'approved_at']);
            $copy->fill(['version' => $validated['version'], 'effective_from' => $validated['effective_from'],
                'status' => 'Draft', 'source_type' => 'Firm', 'parent_rule_id' => $source->id, 'created_by' => $request->user()->id]);
            $copy->save();
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'copy_deadline_rule', 'subject_type' => 'DeadlineRuleDefinition',
                'subject_id' => $copy->id, 'metadata' => ['source_rule_id' => $source->id, 'version' => $copy->version],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
            return response()->json($copy, 201);
        });
    }

    public function simulateRule(Request $request, $ruleId)
    {
        Gate::authorize('approve-deadline-rules');
        $validated = $request->validate(['anchor_date' => ['required', 'date']]);
        $rule = DeadlineRuleDefinition::findOrFail($ruleId);
        return response()->json(app(\App\Services\DeadlineRuleEngine::class)->simulateRule($rule, Carbon::parse($validated['anchor_date'])));
    }

    /**
     * Fields the IPO-style status view shows but nothing else in the docketing
     * engine auto-generates (no DocketRules event produces them) — staff enter
     * these by hand. Everything else on that view (filing/publication/RFE/grant
     * dates, application number) already comes from existing PatentApplication
     * fields kept in sync by DocketRules::recordEvent().
     */
    public function updateApplication(Request $request, $projectId)
    {
        $project = Project::with('patentApplication')->findOrFail($projectId);
        $this->authorize('update', $project);
        abort_unless($project->patentApplication, 422, 'This case has no linked patent application yet.');

        $validated = $request->validate([
            'application_type'         => 'nullable|string|max:100',
            'fer_reply_date'           => 'nullable|date',
            'certificate_issue_date'   => 'nullable|date',
            'post_grant_journal_date'  => 'nullable|date',
            'grant_number'             => 'nullable|string|max:100',
        ]);

        $project->patentApplication->update($validated);

        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'update_application_status_fields',
            'subject_type' => 'PatentApplication', 'subject_id' => $project->patentApplication->id,
            'metadata' => $validated,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return response()->json($project->patentApplication->fresh());
    }

    /**
     * Manually add a renewal-year row for a project's application.
     *
     * `DocketRules::generateRenewalSchedule()` auto-generates the full 3-20 year
     * schedule off a `granted` docket event, but that rule is India-S.53-specific.
     * For non-IN applications (or IN cases outside that auto-generation path)
     * staff add renewal-year rows here by hand — same table, same status
     * lifecycle (Unpaid/Paid/Waived/Lapsed), just entered manually instead of
     * computed from a statutory formula.
     */
    public function storeRenewal(Request $request, $projectId)
    {
        $validated = $request->validate([
            'renewal_year' => 'required|integer|min:1|max:30',
            'due_date'     => 'required|date',
        ]);

        $project = Project::with('patentApplication')->findOrFail($projectId);
        $this->authorize('update', $project);
        abort_unless($project->patentApplication, 422, 'This case has no linked patent application yet — set an application number first.');
        $range = DocketRules::renewalYearRange(DocketRules::jurisdictionOf($project, $project->patentApplication));
        abort_if($range && ! in_array((int) $validated['renewal_year'], $range['years'], true), 422, 'This office does not charge a renewal fee for year '.$validated['renewal_year'].'. Valid years: '.implode(', ', $range['years']).'.');

        // A year that already exists keeps its status, payment and dates unless it is re-dated through
        // setDueDate (which also locks it); only a missing year is created here, as a hand-entered row.
        $existing = \App\Models\RenewalSchedule::where('patent_application_id', $project->patentApplication->id)
            ->where('renewal_year', $validated['renewal_year'])->first();
        if ($existing) {
            $renewal = app(RenewalScheduleService::class)->setDueDate($existing, Carbon::parse($validated['due_date']),
                'Re-dated from Add renewal year', $request->user(), $request->ip(), $request->userAgent());

            return response()->json($renewal);
        }
        $renewal = \App\Models\RenewalSchedule::create([
            'patent_application_id' => $project->patentApplication->id, 'renewal_year' => $validated['renewal_year'],
            'due_date' => $validated['due_date'], 'computed_due_date' => $validated['due_date'], 'status' => 'Unpaid',
            'due_date_locked' => true, 'due_date_source' => 'manual',
        ]);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'renewal_year_added', 'subject_type' => 'Project', 'subject_id' => $project->id,
            'metadata' => ['renewal_year' => $renewal->renewal_year, 'due_date' => $validated['due_date']], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        \Illuminate\Support\Facades\Cache::increment('dashboard_v');

        return response()->json($renewal, 201);
    }

    /**
     * Mark a renewal year paid / waived.
     */
    public function updateRenewal(Request $request, $renewalId)
    {
        $validated = $request->validate([
            'status' => 'required|string|in:Unpaid,Paid,Waived,Lapsed',
        ]);

        $renewal = $this->authorizedRenewal($renewalId);
        $service = app(RenewalScheduleService::class);
        if ($validated['status'] === 'Paid') {
            return response()->json($service->markPaid($renewal, ['paid_date' => now()->toDateString()], $request->user(), $request->ip(), $request->userAgent()));
        }
        if ($renewal->status === 'Paid' && $validated['status'] === 'Unpaid') {
            return response()->json($service->markUnpaid($renewal, 'Toggled back to unpaid', $request->user(), $request->ip(), $request->userAgent()));
        }
        $renewal->update(['status' => $validated['status']]);
        \Illuminate\Support\Facades\Cache::increment('dashboard_v');

        return response()->json($renewal);
    }

    /** The renewal row, once the user is allowed to update the engagement it belongs to (the REN/RNF project first). */
    private function authorizedRenewal($renewalId): RenewalSchedule
    {
        $renewal = RenewalSchedule::with('application.projects')->findOrFail($renewalId);
        $projects = $renewal->application?->projects ?? collect();
        $project = $projects->first(fn (Project $p) => $p->isRenewal() || strtoupper((string) $p->service_code) === 'MFE') ?? $projects->first();
        abort_unless($project, 404);
        $this->authorize('update', $project);

        return $renewal;
    }

    public function setRenewalDueDate(Request $request, $renewalId)
    {
        $v = $request->validate(['due_date' => 'required|date', 'reason' => 'required|string|min:3|max:500']);
        $renewal = $this->authorizedRenewal($renewalId);

        return response()->json(app(RenewalScheduleService::class)->setDueDate($renewal, Carbon::parse($v['due_date']), $v['reason'], $request->user(), $request->ip(), $request->userAgent()));
    }

    public function unlockRenewalDueDate(Request $request, $renewalId)
    {
        $renewal = $this->authorizedRenewal($renewalId);

        return response()->json(app(RenewalScheduleService::class)->unlock($renewal, $request->user(), $request->ip(), $request->userAgent()));
    }

    public function markRenewalPaid(Request $request, $renewalId)
    {
        $v = $request->validate([
            'paid_date' => 'required|date|before_or_equal:today', 'amount' => 'nullable|numeric|min:0', 'currency' => 'nullable|string|size:3',
            'govt_fee' => 'nullable|numeric|min:0', 'professional_fee' => 'nullable|numeric|min:0',
            'reference' => 'nullable|string|max:120', 'notes' => 'nullable|string|max:2000',
        ]);
        $renewal = $this->authorizedRenewal($renewalId);

        return response()->json(app(RenewalScheduleService::class)->markPaid($renewal, $v, $request->user(), $request->ip(), $request->userAgent()));
    }

    public function markRenewalUnpaid(Request $request, $renewalId)
    {
        $v = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $renewal = $this->authorizedRenewal($renewalId);

        return response()->json(app(RenewalScheduleService::class)->markUnpaid($renewal, $v['reason'], $request->user(), $request->ip(), $request->userAgent()));
    }

    public function recordRenewalDecision(Request $request, $renewalId)
    {
        $v = $request->validate(['decision' => 'required|in:renew,lapse,ask', 'note' => 'nullable|string|max:2000']);
        $renewal = $this->authorizedRenewal($renewalId);

        return response()->json(app(RenewalScheduleService::class)->recordDecision($renewal, $v['decision'], $v['note'] ?? null, $request->user(), $request->ip(), $request->userAgent()));
    }

    /**
     * Firm-wide upcoming deadlines (docketing dashboard feed).
     */
    public function upcoming(Request $request)
    {
        $days = min((int) $request->input('days', 90), 365);

        $deadlines = DocketDeadline::with(['project:id,docket_number,project_name,client_id', 'project.client:id,company_name,legal_name'])
            ->where('status', 'Open')
            ->whereDate('due_date', '<=', now()->addDays($days))
            ->orderBy('due_date')
            ->limit(500)
            ->get()
            ->filter(fn (DocketDeadline $deadline) => $deadline->project
                && $request->user()->can('view', $deadline->project))
            ->take(200)
            ->values();

        return response()->json($deadlines);
    }
}
