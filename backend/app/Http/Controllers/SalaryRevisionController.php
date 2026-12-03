<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\SalaryRevision;
use App\Models\User;
use App\Services\PayrollService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Formal "pay raise" workflow — own status/approved_by_id columns (same
 * pattern as InvestmentDeclaration). HRMSController::updateEmployee()'s
 * direct-edit path is unchanged and stays for minor corrections; this is
 * the one place a salary change gets a history record and goes through
 * approval, via ApprovalController::resolve() with type=SalaryRevision.
 * Salary figures — director/accountant/system admin only, see
 * User::PAYROLL_ACCESS_ROLES.
 */
class SalaryRevisionController extends Controller
{
    private const PROPOSE_ROLES = User::PAYROLL_ACCESS_ROLES;
    private const REVIEW_ROLES = User::PAYROLL_ACCESS_ROLES;

    public function store(Request $request)
    {
        $user = $request->user();
        if (! in_array($user->role, self::PROPOSE_ROLES, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'new_base_pay' => 'required|numeric|min:0.01',
            // Omit to leave HRA unchanged — see SalaryRevision::new_hra.
            'new_hra' => 'nullable|numeric|min:0',
            'effective_period' => 'required|date_format:Y-m',
            'reason' => 'nullable|string|max:1000',
        ]);

        $employee = Employee::findOrFail($validated['employee_id']);

        // Code on Wages guard, audit log and the one-open-proposal-per-month rule live in the service.
        try {
            $revision = app(\App\Services\SalaryRevisionService::class)->propose($user, $employee, (float) $validated['new_base_pay'],
                isset($validated['new_hra']) ? (float) $validated['new_hra'] : null, Carbon::createFromFormat('Y-m', $validated['effective_period']),
                $validated['reason'] ?? null, $request->ip(), $request->userAgent());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if (! $revision) {
            return response()->json(['message' => 'That is already the pay for the chosen month, so there is nothing to change.'], 422);
        }

        return response()->json($revision->load('employee:id,full_name,employee_code'), 201);
    }

    /** Approve or reject many pending revisions at once (the Salary Management sheet's "Approve all pending"). */
    public function bulkResolve(Request $request)
    {
        $user = $request->user();
        if (! in_array($user->role, self::REVIEW_ROLES, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $v = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'action' => 'required|in:Approved,Rejected']);

        $done = 0;
        \Illuminate\Support\Facades\DB::transaction(function () use ($v, $user, $request, &$done) {
            foreach (SalaryRevision::whereIn('id', $v['ids'])->where('status', SalaryRevision::STATUS_PENDING)->lockForUpdate()->get() as $revision) {
                $revision->update(['status' => $v['action'], 'approved_by_id' => $user->id]);
                AuditLog::create(['user_id' => $user->id, 'action' => 'resolve_approval', 'subject_type' => 'SalaryRevision', 'subject_id' => $revision->id,
                    'metadata' => ['action' => $v['action'], 'bulk' => true], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
                $done++;
            }
        });

        return response()->json(['resolved' => $done]);
    }

    public function index(Request $request)
    {
        if (! in_array($request->user()->role, self::REVIEW_ROLES, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json(
            SalaryRevision::with(['employee:id,full_name,employee_code', 'requestedBy:id,name', 'approvedBy:id,name'])
                ->orderByDesc('created_at')
                ->get()
        );
    }

    public function pending(Request $request)
    {
        if (! in_array($request->user()->role, self::REVIEW_ROLES, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $revisions = SalaryRevision::where('status', SalaryRevision::STATUS_PENDING)
            ->with(['employee:id,full_name,employee_code', 'requestedBy:id,name'])
            ->orderBy('created_at')
            ->get();

        return response()->json($revisions);
    }
}
