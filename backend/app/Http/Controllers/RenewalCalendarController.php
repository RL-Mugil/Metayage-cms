<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\PatentApplication;
use App\Models\RenewalCalendar;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Rules & Workflows editor: annual renewal calendars of patent offices other than India and the US. A new office or a change
 * waits for a different super_admin or partner to approve it; Paid rows are never rewritten by a calendar change.
 */
class RenewalCalendarController extends Controller
{
    private function rules(): array
    {
        return [
            'first_year' => ['required', 'integer', 'min:1', 'max:30'],
            'last_year' => ['required', 'integer', 'gte:first_year', 'max:30'],
            'early_months' => ['required', 'integer', 'min:0', 'max:12'],
            'grace_months' => ['nullable', 'integer', 'min:0', 'max:24'],
            'due_rule' => ['nullable', Rule::in(['month_end'])],
            'stop_at_grant' => ['required', 'boolean'],
            'anchor' => ['sometimes', Rule::in(['filing', 'grant'])], 'starts' => ['sometimes', Rule::in(['pending', 'grant'])],
            'due_offset' => ['sometimes', 'integer', 'min:0', 'max:5'], 'source_url' => ['nullable', 'string', 'max:300'],
            'source' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function index(): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return response()->json(RenewalCalendar::orderBy('office')->get()->map(fn ($c) => $c->toArray() + ['status' => $c->approved_at ? ($c->pending_changes ? 'Change pending' : 'Approved') : 'Draft']));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate($this->rules() + ['office' => ['required', 'string', 'regex:/^[A-Za-z]{2,3}$/']]);
        $office = strtoupper($v['office']);
        abort_if($office === 'US', 422, 'The US has its own built-in maintenance schedule.');
        abort_if(RenewalCalendar::where('office', $office)->exists(), 422, 'This office already has a calendar. Edit it instead.');
        $c = RenewalCalendar::create(array_merge($v, ['office' => $office, 'pending_by' => $request->user()->id]));
        $this->audit($request, 'create_renewal_calendar', $c, ['office' => $office]);

        return response()->json($c, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate($this->rules());
        $c = RenewalCalendar::findOrFail($id);
        if ($c->approved_at) {
            $c->update(['pending_changes' => $v, 'pending_by' => $request->user()->id]);
        } else {
            $c->update(array_merge($v, ['pending_by' => $request->user()->id]));
        }
        $this->audit($request, 'update_renewal_calendar', $c, ['office' => $c->office]);

        return response()->json($c->fresh());
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');

        return DB::transaction(function () use ($request, $id) {
            $c = RenewalCalendar::lockForUpdate()->findOrFail($id);
            abort_if($c->approved_at && ! $c->pending_changes, 422, 'Nothing is waiting for approval.');
            abort_if($c->pending_by && (int) $c->pending_by === (int) $request->user()->id, 422, 'The person who made the change cannot approve it.');
            $changes = $c->pending_changes ?? [];
            $c->update(array_merge(array_intersect_key($changes, array_flip(RenewalCalendar::EDITABLE)), [
                'pending_changes' => null, 'pending_by' => null, 'approved_by' => $request->user()->id, 'approved_at' => now(),
            ]));
            $this->audit($request, 'approve_renewal_calendar', $c, ['office' => $c->office]);

            return response()->json($c->fresh());
        });
    }

    public function discard(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $c = RenewalCalendar::findOrFail($id);
        if ($c->approved_at) {
            $c->update(['pending_changes' => null, 'pending_by' => null]);
        } else {
            $c->delete();
        }
        $this->audit($request, 'discard_renewal_calendar_change', $c, ['office' => $c->office]);

        return response()->json(['message' => 'Discarded.']);
    }

    /** The fee dates a calendar would give a filing date: of the pending values when a change waits, else the approved ones. */
    public function simulate(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate(['filing_date' => ['required', 'date']]);
        $c = RenewalCalendar::findOrFail($id);
        $cal = array_merge($c->toEngine(), isset($c->pending_changes['first_year']) ? ['first' => (int) $c->pending_changes['first_year'], 'last' => (int) $c->pending_changes['last_year'],
            'early_months' => (int) $c->pending_changes['early_months'], 'grace_months' => $c->pending_changes['grace_months'] ?? null, 'due_rule' => $c->pending_changes['due_rule'] ?? null] : []);
        $base = Carbon::parse($v['filing_date']);   // the date the count starts from (the grant date for a grant-anchored office)
        $rows = [];
        for ($n = (int) $cal['first']; $n <= min((int) $cal['last'], (int) $cal['first'] + 5); $n++) {
            $due = $base->copy()->addYearsNoOverflow($n - (int) ($cal['due_offset'] ?? 0));
            if (($cal['due_rule'] ?? null) === 'month_end') {
                $due = $due->endOfMonth()->startOfDay();
            }
            $rows[] = ['year' => $n, 'due_date' => $due->toDateString(), 'window_opens_on' => $due->copy()->subMonthsNoOverflow((int) ($cal['early_months'] ?? 3))->toDateString(),
                'grace_ends_on' => isset($cal['grace_months']) ? $due->copy()->addMonthsNoOverflow((int) $cal['grace_months'])->toDateString() : null];
        }

        return response()->json($rows);
    }

    /** Re-dates the Unpaid future rows of this office's open cases to the approved calendar. Paid and Waived rows are never touched. */
    public function regenerate(Request $request, int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate(['dry_run' => ['required', 'boolean']]);
        $c = RenewalCalendar::findOrFail($id);
        abort_unless($c->approved_at, 422, 'Approve the calendar first.');
        $ids = DB::table('projects as p')->join('patent_applications as a', 'a.id', '=', 'p.patent_application_id')->where('p.patent_office_code', $c->office)
            ->whereNull('p.deleted_at')->where('p.project_type', 'like', '%Patent%')->whereNotNull('a.filing_date')->distinct()->pluck('a.id');
        if (! $v['dry_run']) {
            foreach (PatentApplication::whereIn('id', $ids)->get() as $app) {
                DocketRules::generateCalendarRenewals($app, $c->office);
            }
            $this->audit($request, 'regenerate_renewal_rows', $c, ['office' => $c->office, 'applications' => $ids->count()]);
        }

        return response()->json(['applications' => $ids->count(), 'applied' => ! $v['dry_run']]);
    }

    /**
     * What a regenerate would change, row by row, before anyone applies it: every unpaid, not hand-dated row of this office's cases with its
     * current and its recalculated due date. A row whose new date is already past is flagged: the engine never rewrites past dates, so
     * those need a decision.
     */
    public function preview(int $id): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $c = RenewalCalendar::findOrFail($id);
        abort_unless($c->approved_at, 422, 'Approve the calendar first.');
        $cal = $c->toEngine();
        $today = Carbon::today();
        $rows = [];
        $apps = PatentApplication::whereIn('id', DB::table('projects as p')->join('patent_applications as a', 'a.id', '=', 'p.patent_application_id')->where('p.patent_office_code', $c->office)
            ->whereNull('p.deleted_at')->where('p.project_type', 'like', '%Patent%')->whereNotNull('a.filing_date')->select('a.id'))->with('projects:id,patent_application_id,docket_number')->get();
        foreach ($apps as $app) {
            $base = DocketRules::calendarBase($cal, $app);
            if (! $base) {
                continue;
            }
            foreach (\App\Models\RenewalSchedule::where('patent_application_id', $app->id)->where('status', 'Unpaid')->whereNull('patent_invoice_in_id')->orderBy('renewal_year')->get() as $r) {
                if ($r->due_date_locked || $r->renewal_year < (int) $cal['first'] || $r->renewal_year > (int) $cal['last']) {
                    continue;
                }
                $new = DocketRules::calendarDue($cal, $base, (int) $r->renewal_year);
                if ($r->due_date && $r->due_date->isSameDay($new)) {
                    continue;
                }
                $rows[] = ['docket' => $app->projects->first()?->docket_number ?? $app->application_number, 'year' => (int) $r->renewal_year, 'current_due' => $r->due_date?->toDateString(),
                    'new_due' => $new->toDateString(), 'new_is_past' => $new->lt($today), 'will_apply' => $new->gte($today)];
            }
        }

        return response()->json(['office' => $c->office, 'count' => count($rows), 'past' => count(array_filter($rows, fn ($r) => $r['new_is_past'])), 'rows' => array_slice($rows, 0, 500)]);
    }

    private function audit(Request $request, string $action, $subject, array $meta): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'action' => $action, 'subject_type' => class_basename($subject), 'subject_id' => $subject->id,
            'metadata' => $meta, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }
}
