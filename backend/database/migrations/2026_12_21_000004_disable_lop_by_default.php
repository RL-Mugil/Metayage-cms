<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'payroll_lop_enabled'],
            ['value' => 'false', 'updated_at' => now()]
        );
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', 'payroll_lop_enabled')->delete();
    }
};
