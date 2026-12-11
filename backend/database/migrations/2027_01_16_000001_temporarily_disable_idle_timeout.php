<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * TEMPORARY: switches the idle sign-out off (0 = never) while the user manuals are being captured. Only inserts when no
 * super admin has chosen a value yet. Turn it back on in Settings → Security → "Idle sign-out" (recommended: 5 minutes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('system_settings')->where('key', 'idle_timeout_minutes')->exists()) {
            DB::table('system_settings')->insert(['key' => 'idle_timeout_minutes', 'value' => '0', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', 'idle_timeout_minutes')->delete();
    }
};
