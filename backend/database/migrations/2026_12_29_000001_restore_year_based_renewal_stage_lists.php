<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The renewal tracker advances through "Renewed till Nth year" stages (DocketRules::renewalStageNames). The 2026.7 RNF/REN
 * templates created for foreign offices and EP carried a short four-step list instead, which would have broken that.
 * Their stages are replaced with the year-by-year list (no project_status: renewal engagements keep their own status).
 */
return new class extends Migration
{
    private function names(): array
    {
        $stages = ['Not renewed'];
        for ($year = 3; $year <= 20; $year++) {
            $suffix = ($year % 100 >= 11 && $year % 100 <= 13) ? 'th' : match ($year % 10) {
                1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th',
            };
            $stages[] = "Renewed till {$year}{$suffix} year";
        }

        return $stages;
    }

    public function up(): void
    {
        $used = DB::table('projects')->whereNotNull('jurisdiction_lifecycle_template_id')->pluck('jurisdiction_lifecycle_template_id')->all();
        $ids = DB::table('jurisdiction_lifecycle_templates')->where('version', '2026.7')->whereIn('service_code', ['RNF', 'REN'])->whereNotIn('id', $used)->pluck('id');
        foreach ($ids as $id) {
            DB::table('jurisdiction_lifecycle_stages')->where('jurisdiction_lifecycle_template_id', $id)->delete();
            foreach ($this->names() as $i => $name) {
                DB::table('jurisdiction_lifecycle_stages')->insert([
                    'jurisdiction_lifecycle_template_id' => $id, 'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'stage_name' => $name,
                    'sequence_order' => $i, 'target_duration_days' => 0, 'gate_criteria' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
    }
};
