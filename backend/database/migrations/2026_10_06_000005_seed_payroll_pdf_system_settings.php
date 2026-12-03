<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * PF/ESI toggles are seeded disabled because the firm currently does not
     * operate PF/ESI. Super Admin can enable either independently later.
     * Letterhead defaults are seeded from
     * the firm's real payslip so the PDF is correct out of the box; editable
     * later via Settings → Payroll.
     */
    public function up(): void
    {
        $now = now();
        $defaults = [
            'payroll_pf_enabled' => 'false',
            'payroll_esi_enabled' => 'false',
            'payroll_company_name' => 'Metayage Private Limited',
            'payroll_company_address' => '207, EGPI Arcadia 32, Banaswadi Main Road, Jai Bharath Nagar, Bangalore, Karnataka, 560033, India',
            'payroll_company_logo_url' => '',
        ];

        foreach ($defaults as $key => $value) {
            DB::table('system_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    public function down(): void
    {
        DB::table('system_settings')->whereIn('key', [
            'payroll_pf_enabled', 'payroll_esi_enabled',
            'payroll_company_name', 'payroll_company_address', 'payroll_company_logo_url',
        ])->delete();
    }
};
