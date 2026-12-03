<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The firm currently has no PF/ESI scheme; keep both switches available but off. */
    public function up(): void
    {
        $now = now();
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'payroll_pf_enabled'],
            ['value' => 'false', 'created_at' => $now, 'updated_at' => $now]
        );
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'payroll_esi_enabled'],
            ['value' => 'false', 'created_at' => $now, 'updated_at' => $now]
        );
    }

    public function down(): void
    {
        // Preserve the setting rows; rolling back must not silently enable deductions.
    }
};
