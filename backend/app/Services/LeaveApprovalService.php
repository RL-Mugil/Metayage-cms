<?php

namespace App\Services;

use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class LeaveApprovalService
{
    // Frontend leave types → leave_balances column
    private const TYPE_COLUMN = [
        'Annual'           => 'earned_leave',
        'Earned'           => 'earned_leave',
        'Earned Leave'     => 'earned_leave',
        'Sick'             => 'sick_leave',
        'Sick Leave'       => 'sick_leave',
        'Personal'         => 'casual_leave',
        'Casual'           => 'casual_leave',
        'Casual Leave'     => 'casual_leave',
        'Emergency'        => 'casual_leave',
        'Emergency Leave'  => 'casual_leave',
    ];

    /**
     * Transition a leave request out of Pending. On approval the employee's
     * balance is deducted; days beyond the available balance accrue as LOP.
     */
    public function resolve(LeaveRequest $leave, string $status, int $approverId, ?string $comments = null): LeaveRequest
    {
        return DB::transaction(function () use ($leave, $status, $approverId, $comments) {
            $locked = LeaveRequest::lockForUpdate()->findOrFail($leave->id);

            // Cancellation of an already-approved leave: restore balance then mark Cancelled.
            if ($locked->status === 'Approved' && $status === 'Cancelled') {
                $column    = self::TYPE_COLUMN[$locked->leave_type] ?? 'casual_leave';
                $leaveYear = date('Y', strtotime($locked->from_date));
                $balance   = LeaveBalance::where('employee_id', $locked->employee_id)
                    ->where('year', $leaveYear)
                    ->lockForUpdate()
                    ->first();

                if ($balance) {
                    $days           = (float) $locked->total_days;
                    $currentLop     = (float) $balance->lop_days;
                    $lopToRestore     = min($currentLop, $days);
                    $balanceToRestore = $days - $lopToRestore;
                    $balance->update([
                        $column    => (float) $balance->{$column} + $balanceToRestore,
                        'lop_days' => max(0.0, $currentLop - $lopToRestore),
                    ]);
                }

                $locked->update(['status' => 'Cancelled', 'approved_by_id' => $approverId, 'comments' => $comments]);
                return $locked->fresh();
            }

            if ($locked->status !== 'Pending') {
                throw ValidationException::withMessages([
                    'status' => ["Request already {$locked->status}."],
                ]);
            }

            $lopRequested = $locked->leave_type === 'LOP' || $locked->leave_type === 'Loss of Pay';
            if (! app(PayrollService::class)->currentLopEnabled()) {
                if ($lopRequested) {
                    throw ValidationException::withMessages(['leave_type' => ['Loss of Pay is currently disabled by Super Admin.']]);
                }

                $column = self::TYPE_COLUMN[$locked->leave_type] ?? 'casual_leave';
                $balance = LeaveBalance::where('employee_id', $locked->employee_id)
                    ->where('year', Carbon::parse($locked->from_date)->year)
                    ->first();
                if ($balance && (float) $balance->{$column} < (float) $locked->total_days) {
                    throw ValidationException::withMessages(['leave_type' => ['This request exceeds the available paid-leave balance, and Loss of Pay is disabled.']]);
                }
            }

            $locked->update([
                'status'         => $status,
                'approved_by_id' => $approverId,
                'comments'       => $comments,
            ]);

            if ($status === 'Approved') {
                $leaveType = $locked->leave_type;
                $leaveYear = date('Y', strtotime($locked->from_date));

                // firstOrCreate ensures a balance row always exists — otherwise a
                // missing row silently skips deductions and grants free leave.
                $balance = LeaveBalance::firstOrCreate(
                    ['employee_id' => $locked->employee_id, 'year' => $leaveYear],
                    ['earned_leave' => 15, 'casual_leave' => 8, 'sick_leave' => 7, 'lop_days' => 0]
                );
                $balance = LeaveBalance::where('employee_id', $locked->employee_id)
                    ->where('year', $leaveYear)
                    ->lockForUpdate()
                    ->first();

                if ($balance) {
                    $days = (float) $locked->total_days;

                    if ($leaveType === 'LOP' || $leaveType === 'Loss of Pay') {
                        // LOP: accrue directly — no paid-leave balance to deduct
                        $balance->update(['lop_days' => (float) $balance->lop_days + $days]);
                    } else {
                        $column    = self::TYPE_COLUMN[$leaveType] ?? 'casual_leave';
                        $available = (float) $balance->{$column};
                        $deduct    = min($available, $days);
                        $shortfall = $days - $deduct;

                        $balance->update([
                            $column    => $available - $deduct,
                            'lop_days' => (float) $balance->lop_days + $shortfall,
                        ]);
                    }
                }
            }

            return $locked->fresh();
        });
    }
}
