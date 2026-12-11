<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. EP renewal fees (Rule 51 EPC): the fee for year N falls due on the last day of the month containing the (N-1)th anniversary of
 *    filing, so the year-3 fee is due at the 2nd anniversary (not the 3rd). The year-3 fee may be paid up to 6 months early, later
 *    years 3 months; `first_early_months` carries the longer window. Existing rows are moved only when the calendar is regenerated
 *    after the preview list is approved.
 * 2. India, First Schedule item 22 (section 61(3) and rule 86(1)): additional restoration fee 4,800 / 24,000 (e-filing: natural person,
 *    startup, small entity or educational institution / others) and 5,300 / 26,400 (physical filing). Filled only where blank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('renewal_calendars', function (Blueprint $table): void {
            $table->unsignedTinyInteger('first_early_months')->nullable();
        });
        DB::table('renewal_calendars')->where('office', 'EP')->update([
            'due_offset' => 1, 'first_early_months' => 6, 'updated_at' => now(),
            'source' => 'EPC Rule 51 and Art. 86: from the 3rd year, due the last day of the month containing the anniversary of filing that starts the year (year 3 at the 2nd anniversary); year 3 payable up to 6 months early, later years 3 months; 6 months late with a 50% surcharge; ends with the year of the mention of grant (Art. 86(2))',
        ]);

        $raw = DB::table('system_settings')->where('key', 'renewal_late_fees')->value('value');
        $fees = $raw ? (json_decode($raw, true) ?: []) : null;
        if ($fees) {
            $fill = ['tier_a' => ['efiling' => 4800, 'physical' => 5300], 'tier_b' => ['efiling' => 24000, 'physical' => 26400]];
            foreach ($fill as $tier => $modes) {
                foreach ($modes as $mode => $amount) {
                    if (($fees[$tier][$mode]['additional_restoration'] ?? null) === null) {
                        $fees[$tier][$mode]['additional_restoration'] = $amount;
                    }
                }
            }
            DB::table('system_settings')->where('key', 'renewal_late_fees')->update(['value' => json_encode($fees), 'updated_at' => now()]);
            \Illuminate\Support\Facades\Cache::forget('system_settings_shared');
        }
    }

    public function down(): void
    {
        DB::table('renewal_calendars')->where('office', 'EP')->update(['due_offset' => 0, 'first_early_months' => null]);
        Schema::table('renewal_calendars', function (Blueprint $table): void {
            $table->dropColumn('first_early_months');
        });
    }
};
