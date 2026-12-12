<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->decimal('weekly_capacity_hours', 5, 1)->nullable();   // null = firm default; part-timers set less
        });

        Schema::create('analytics_capacity_weekly', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('week_start');
            $table->decimal('capacity_hours', 6, 1);
            $table->decimal('task_hours', 6, 1)->default(0);
            $table->decimal('deadline_hours', 6, 1)->default(0);
            $table->decimal('demand_hours', 6, 1)->default(0);
            $table->unsignedSmallInteger('utilization');                    // demand / capacity, percent (capped at 999)
            $table->unsignedTinyInteger('leave_days')->default(0);
            $table->timestamp('computed_at');
            $table->unique(['user_id', 'week_start']);
            $table->index('week_start');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_capacity_weekly');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('weekly_capacity_hours');
        });
    }
};
