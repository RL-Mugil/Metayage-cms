<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Merge any rows created by an earlier concurrent firstOrCreate race
        // before adding the invariant required by future leave approvals.
        DB::table('leave_balances')->select('employee_id', 'year')->selectRaw('COUNT(*) AS row_count')
            ->groupBy('employee_id', 'year')->havingRaw('COUNT(*) > 1')->get()->each(function ($group) {
                $rows = DB::table('leave_balances')->where('employee_id', $group->employee_id)->where('year', $group->year)->orderBy('id')->get();
                $keep = $rows->first();
                if (! $keep) return;
                $sum = fn (string $field): float => (float) $rows->sum($field);
                DB::table('leave_balances')->where('id', $keep->id)->update([
                    'earned_leave' => $sum('earned_leave'), 'casual_leave' => $sum('casual_leave'),
                    'sick_leave' => $sum('sick_leave'), 'maternity_leave' => $sum('maternity_leave'), 'lop_days' => $sum('lop_days'),
                    'updated_at' => now(),
                ]);
                DB::table('leave_balances')->whereIn('id', $rows->skip(1)->pluck('id')->all())->delete();
            });
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unique(['employee_id', 'year'], 'leave_balances_employee_year_unique');
        });
    }

    public function down(): void
    {
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropUnique('leave_balances_employee_year_unique');
        });
    }
};
