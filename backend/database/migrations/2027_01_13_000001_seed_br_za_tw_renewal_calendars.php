<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Draft renewal calendars for Brazil, South Africa and Taiwan. Every value is UNCONFIRMED research: a Draft calendar generates
 * nothing until a second admin or partner checks the office's own rule and approves it (Settings → Rules & Workflows).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $base = ['early_months' => 3, 'grace_months' => 6, 'due_rule' => null, 'stop_at_grant' => false, 'anchor' => 'filing', 'starts' => 'pending',
            'due_offset' => 0, 'approved_at' => null, 'created_at' => $now, 'updated_at' => $now];
        $rows = [
            ['office' => 'BR', 'first_year' => 3, 'last_year' => 20, 'due_offset' => 1,
                'source' => 'INPI: annuities from the 3rd year counted from filing, paid in the 3 months before each year starts (so the year 3 fee falls at the end of year 2); a 6-month late period with a surcharge. Pending applications pay. UNCONFIRMED: check the INPI schedule and the 20-year term before approving.',
                'source_url' => 'https://www.gov.br/inpi/'],
            ['office' => 'ZA', 'first_year' => 3, 'last_year' => 20,
                'source' => 'CIPC: renewal fees from the 3rd anniversary of filing, then each anniversary; a 6-month late period. Pending applications pay. UNCONFIRMED: check the Patents Regulations (renewals) before approving.',
                'source_url' => 'https://www.cipc.co.za/'],
            ['office' => 'TW', 'first_year' => 4, 'last_year' => 20, 'anchor' => 'grant', 'starts' => 'grant', 'due_offset' => 1,
                'source' => 'TIPO: the annuity for years 1 to 3 is paid with the grant fee, then yearly in advance, each due by the end of the preceding year counted from the grant. Not payable while pending. UNCONFIRMED: check the Patent Act before approving.',
                'source_url' => 'https://www.tipo.gov.tw/'],
        ];
        foreach ($rows as $r) {
            DB::table('renewal_calendars')->updateOrInsert(['office' => $r['office']], $r + $base);
        }
    }

    public function down(): void
    {
        DB::table('renewal_calendars')->whereIn('office', ['BR', 'ZA', 'TW'])->whereNull('approved_at')->delete();
    }
};
