<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SalaryRevision extends Model
{
    public const STATUS_PENDING = 'Pending';
    public const STATUS_APPROVED = 'Approved';
    public const STATUS_REJECTED = 'Rejected';

    protected $fillable = [
        'employee_id',
        'previous_base_pay',
        'new_base_pay',
        'new_hra',
        'effective_period',
        'reason',
        'requested_by_id',
        'status',
        'approved_by_id',
    ];

    protected $casts = [
        'previous_base_pay' => 'decimal:2',
        'new_base_pay' => 'decimal:2',
        'new_hra' => 'decimal:2',
        'effective_period' => 'date',
    ];

    /**
     * The Base Pay and HRA an employee is paid for a month: the employee's stored values with every Approved
     * revision effective up to that month applied in order (a revision that leaves HRA blank keeps the HRA
     * before it). Payroll and the Salary Management sheet both read pay through this.
     *
     * @return array{base_pay: float, hra: float, revision: ?SalaryRevision}  revision = the latest one applied
     */
    public static function effectiveFor(Employee $employee, Carbon $asOf): array
    {
        $base = (float) $employee->base_pay_monthly;
        $hra = (float) $employee->hra_monthly;
        $applied = null;
        $revisions = static::where('employee_id', $employee->id)->where('status', self::STATUS_APPROVED)
            ->whereDate('effective_period', '<=', $asOf->copy()->startOfMonth()->toDateString())
            ->orderBy('effective_period')->orderBy('id')->get();
        foreach ($revisions as $revision) {
            $base = (float) $revision->new_base_pay;
            if ($revision->new_hra !== null) {
                $hra = (float) $revision->new_hra;
            }
            $applied = $revision;
        }

        return ['base_pay' => $base, 'hra' => $hra, 'revision' => $applied];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }
}
