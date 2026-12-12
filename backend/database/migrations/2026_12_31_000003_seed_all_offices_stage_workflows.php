<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moves the stage lists that were hardcoded in code into Rules & Workflows, so the code copies can be deleted.
 *
 * Each one becomes an active workflow for office "*" (shown as "All other offices"): it is what a case gets when
 * its own office has no workflow for that service, exactly as the code list used to do. A workflow made for a real
 * office always wins over these (JurisdictionLifecycleService::resolve ranks the exact office first), so no office
 * that already has its own list changes. Purely additive: no case and no existing workflow is touched.
 */
return new class extends Migration
{
    private const VERSION = 'AO-1';

    public function up(): void
    {
        $data = require database_path('data/legacy_stage_lists.php');

        foreach ($data['patent'] as $code => $stages) {
            $this->seed($code, "Default workflow for {$code} (used by offices without their own)", $stages);
        }
        foreach ($data['trademark'] as $code => [$name, $stages]) {
            $this->seed($code, "Default trademark workflow for {$code} (used by offices without their own)", $stages);
        }
        $this->seed('*', 'Default workflow (any service the office has no workflow for)', $data['default']);
    }

    private function seed(string $service, string $name, array $stages): void
    {
        $exists = DB::table('jurisdiction_lifecycle_templates')
            ->where(['jurisdiction' => '*', 'service_code' => $service, 'version' => self::VERSION])->exists();
        if ($exists) {
            return;
        }
        $id = DB::table('jurisdiction_lifecycle_templates')->insertGetId([
            'jurisdiction' => '*', 'service_code' => $service, 'name' => $name, 'version' => self::VERSION,
            'effective_from' => '2026-01-01', 'is_active' => true,
            'notes' => 'Moved from the built-in stage lists. Add a workflow for the office itself to replace it for that office.',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (array_values($stages) as $i => $stage) {
            DB::table('jurisdiction_lifecycle_stages')->insert([
                'jurisdiction_lifecycle_template_id' => $id,
                'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                'stage_name' => $stage, 'sequence_order' => $i, 'target_duration_days' => 15,
                'gate_criteria' => json_encode([]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('jurisdiction_lifecycle_templates')->where(['jurisdiction' => '*', 'version' => self::VERSION])->pluck('id');
        DB::table('jurisdiction_lifecycle_stages')->whereIn('jurisdiction_lifecycle_template_id', $ids)->delete();
        DB::table('jurisdiction_lifecycle_templates')->whereIn('id', $ids)->delete();
    }
};
