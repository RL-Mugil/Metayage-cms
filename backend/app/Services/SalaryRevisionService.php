<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\SalaryRevision;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Proposes a pay change: one place used by the Salary Management sheet (bulk edit, import) and by the
 * employee's Salary Details tab. A change is a Pending SalaryRevision for an effective month; it takes
 * effect in payroll only once approved (see SalaryRevision::effectiveFor and PayslipBuilder).
 */
class SalaryRevisionService
{
    public function __construct(private readonly PayrollService $payroll) {}

    /**
     * @return SalaryRevision|null  null when the proposal changes nothing for that month
     *
     * @throws \DomainException  when the change breaks the Code on Wages 50% basic rule
     */
    public function propose(User $user, Employee $employee, float $newBasePay, ?float $newHra, Carbon $period, ?string $reason = null, ?string $ip = null, ?string $agent = null): ?SalaryRevision
    {
        $period = $period->copy()->startOfMonth();
        $effective = SalaryRevision::effectiveFor($employee, $period);

        $resultingHra = $newHra ?? $effective['hra'];
        if (round($newBasePay, 2) === round($effective['base_pay'], 2) && round($resultingHra, 2) === round($effective['hra'], 2)) {
            return null;
        }

        // Code on Wages, 2019 §2(y): Basic (+DA) must be at least 50% of total remuneration.
        $percent = $this->payroll->basicWagePercent($newBasePay, $resultingHra);
        if ($percent < 50.0) {
            throw new \DomainException("Basic Pay must be at least 50% of total remuneration under the Code on Wages, 2019 (it would be {$percent}%). Reduce HRA or increase Base Pay.");
        }

        return DB::transaction(function () use ($user, $employee, $newBasePay, $newHra, $period, $reason, $effective, $ip, $agent) {
            // One open proposal per employee and month: a new one replaces the earlier Pending one.
            SalaryRevision::where('employee_id', $employee->id)->where('status', SalaryRevision::STATUS_PENDING)
                ->whereDate('effective_period', $period->toDateString())->delete();

            $revision = SalaryRevision::create([
                'employee_id' => $employee->id,
                'previous_base_pay' => $effective['base_pay'],
                'new_base_pay' => round($newBasePay, 2),
                'new_hra' => $newHra !== null ? round($newHra, 2) : null,
                'effective_period' => $period,
                'reason' => $reason,
                'requested_by_id' => $user->id,
                'status' => SalaryRevision::STATUS_PENDING,
            ]);

            AuditLog::create([
                'user_id' => $user->id, 'action' => 'propose_salary_revision',
                'subject_type' => 'SalaryRevision', 'subject_id' => $revision->id,
                'metadata' => ['employee_id' => $employee->id, 'previous_base_pay' => $effective['base_pay'], 'new_base_pay' => (float) $revision->new_base_pay,
                    'new_hra' => $revision->new_hra !== null ? (float) $revision->new_hra : null, 'effective_period' => $period->format('Y-m')],
                'ip_address' => $ip, 'user_agent' => $agent,
            ]);

            return $revision;
        });
    }
}
