<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stage_name_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('alias')->unique();      // an old or variant stage name, lowercased
            $table->string('canonical');            // the name benchmarks group it under
            $table->timestamps();
        });

        Schema::create('analytics_turnaround', function (Blueprint $table) {
            $table->id();
            $table->string('office', 8);
            $table->string('service_code', 16)->default('');
            $table->string('stage');
            $table->unsignedInteger('samples');
            $table->decimal('median_days', 8, 1);
            $table->decimal('p25_days', 8, 1);
            $table->decimal('p75_days', 8, 1);
            $table->decimal('p90_days', 8, 1);
            $table->decimal('planned_days', 8, 1)->nullable();   // average planned duration for the stage
            $table->timestamp('computed_at');
            $table->unique(['office', 'service_code', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_turnaround');
        Schema::dropIfExists('stage_name_aliases');
    }
};
