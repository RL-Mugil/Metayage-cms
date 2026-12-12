<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema for the Rules & Workflows editor (Settings): service-scoped deadline rules with more date options, per-office
 * holidays for business-day shifts, renewal calendars held in the database (seeded from config/renewal_calendars.php),
 * and creator / parent tracking on lifecycle templates so a new version needs a second person's approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deadline_rule_definitions', function (Blueprint $table): void {
            $table->string('service_code', 3)->nullable()->after('event_type');
            $table->string('adjust_rule', 24)->default('none')->after('offset_value');
            $table->string('outer_offset_unit', 8)->nullable()->after('outer_offset_value');
            $table->string('risk_level', 16)->default('Critical')->after('legal_basis');
            $table->text('notes')->nullable();
            $table->boolean('suppress_builtin')->default(false);
        });

        Schema::create('office_holidays', function (Blueprint $table): void {
            $table->id();
            $table->string('office', 8);
            $table->date('holiday_date');
            $table->string('name');
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
            $table->unique(['office', 'holiday_date']);
        });

        Schema::create('renewal_calendars', function (Blueprint $table): void {
            $table->id();
            $table->string('office', 8)->unique();
            $table->unsignedTinyInteger('first_year');
            $table->unsignedTinyInteger('last_year');
            $table->unsignedTinyInteger('early_months')->default(3);
            $table->unsignedTinyInteger('grace_months')->nullable();
            $table->string('due_rule', 16)->nullable();
            $table->boolean('stop_at_grant')->default(false);
            $table->text('source')->nullable();
            $table->json('pending_changes')->nullable();
            $table->foreignId('pending_by')->nullable();
            $table->foreignId('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        foreach ((array) config('renewal_calendars') as $office => $c) {
            DB::table('renewal_calendars')->insert([
                'office' => $office, 'first_year' => $c['first'], 'last_year' => $c['last'], 'early_months' => $c['early_months'] ?? 3,
                'grace_months' => $c['grace_months'] ?? null, 'due_rule' => $c['due_rule'] ?? null, 'stop_at_grant' => ! empty($c['stop_at_grant']),
                'source' => $c['source'] ?? null, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Schema::table('jurisdiction_lifecycle_templates', function (Blueprint $table): void {
            $table->foreignId('created_by')->nullable();
            $table->foreignId('parent_template_id')->nullable();
            $table->text('notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('jurisdiction_lifecycle_templates', function (Blueprint $table): void {
            $table->dropColumn(['created_by', 'parent_template_id', 'notes']);
        });
        Schema::dropIfExists('renewal_calendars');
        Schema::dropIfExists('office_holidays');
        Schema::table('deadline_rule_definitions', function (Blueprint $table): void {
            $table->dropColumn(['service_code', 'adjust_rule', 'outer_offset_unit', 'risk_level', 'notes', 'suppress_builtin']);
        });
    }
};
