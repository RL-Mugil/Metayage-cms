<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Renewal calendars learn where the count starts and whether pending applications pay:
 *  - anchor: count the years from the filing date or from the grant date;
 *  - starts: fees are payable while the application is pending ("pending") or only once granted ("grant");
 *  - due_offset: the fee for year N falls due N minus this many years after the anchor (India: year 3 is due at the end of year 2, so 1);
 *  - source_url: the office page the rule was taken from.
 * India joins the table (approved: it matches s.53 / Rule 80) so its fees are docketed from the filing date, not only at grant.
 * Offices whose rule is doubtful go back to Draft, and a Draft calendar generates nothing until a second person approves it:
 * a wrong annuity date is worse than none. Rows already created are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_calendars', function (Blueprint $table): void {
            $table->string('anchor', 8)->default('filing');
            $table->string('starts', 8)->default('pending');
            $table->unsignedTinyInteger('due_offset')->default(0);
            $table->string('source_url', 300)->nullable();
        });

        $now = now();
        $row = fn (array $v) => $v + ['early_months' => 3, 'grace_months' => 6, 'due_rule' => null, 'stop_at_grant' => false, 'anchor' => 'filing', 'starts' => 'pending',
            'due_offset' => 0, 'created_at' => $now, 'updated_at' => $now];

        // India: filing date, pending applications pay, year N due filing + (N-1) years; the granted-case schedule takes over at grant.
        DB::table('renewal_calendars')->updateOrInsert(['office' => 'IN'], $row(['office' => 'IN', 'first_year' => 3, 'last_year' => 20, 'due_offset' => 1, 'stop_at_grant' => true,
            'source' => 'Patents Act s.53 and Patents Rules r.80: from the 3rd year, due at the end of the preceding year counted from the filing date, yearly to 20 years; a 6-month extension by Form 4 (r.80(1A)). Pending applications pay too. At grant the granted-case schedule (fees due before grant payable within 3 months of grant) takes over.',
            'source_url' => 'https://ipindia.gov.in/', 'approved_at' => $now]));

        // Offices whose pending-stage rule is probably wrong: back to Draft (generate nothing) until confirmed.
        DB::table('renewal_calendars')->whereIn('office', ['NZ', 'SG'])->update(['approved_at' => null,
            'source' => DB::raw("COALESCE(source, '') || ' [Draft: annual fees may only start after grant at this office; confirm with the office before approving.]'")]);

        // New offices, as Draft for a second person to confirm and approve.
        $drafts = [
            ['office' => 'DE', 'first_year' => 3, 'last_year' => 20, 'due_offset' => 1, 'due_rule' => 'month_end',
                'source' => 'DPMA: annual fees from the 3rd year, due at the end of the month in which the 2nd anniversary of filing falls; payable early; 6-month late period with a surcharge. Pending applications pay.',
                'source_url' => 'https://www.dpma.de/'],
            ['office' => 'JP', 'first_year' => 4, 'last_year' => 20, 'anchor' => 'grant', 'starts' => 'grant', 'due_offset' => 1,
                'source' => 'JPO: years 1 to 3 are paid with the registration fee; from year 4 an annual fee, due by the end of the 3rd year after grant. Not payable while pending.',
                'source_url' => 'https://www.jpo.go.jp/'],
            ['office' => 'KR', 'first_year' => 4, 'last_year' => 20, 'anchor' => 'grant', 'starts' => 'grant', 'due_offset' => 1,
                'source' => 'KIPO: years 1 to 3 are paid together within 3 months of the grant decision; from year 4 an annual fee in advance. Not payable while pending.',
                'source_url' => 'https://www.kipo.go.kr/'],
            ['office' => 'CN', 'first_year' => 3, 'last_year' => 20, 'anchor' => 'filing', 'starts' => 'grant', 'due_offset' => 1,
                'source' => 'CNIPA: annual fees count from the filing date but are first paid with the grant registration, then on each filing anniversary. UNCONFIRMED: check the CNIPA wording before approving.',
                'source_url' => 'https://www.cnipa.gov.cn/'],
        ];
        foreach ($drafts as $d) {
            DB::table('renewal_calendars')->updateOrInsert(['office' => $d['office']], $row($d + ['approved_at' => null]));
        }
    }

    public function down(): void
    {
        DB::table('renewal_calendars')->whereIn('office', ['IN', 'DE', 'JP', 'KR', 'CN'])->delete();
        Schema::table('renewal_calendars', function (Blueprint $table): void {
            $table->dropColumn(['anchor', 'starts', 'due_offset', 'source_url']);
        });
    }
};
