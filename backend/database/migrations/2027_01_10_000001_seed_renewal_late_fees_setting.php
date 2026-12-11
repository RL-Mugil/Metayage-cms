<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seeds Settings → Renewal late fees with the Patents Rules, 2003 First Schedule figures (INR):
 * item 4(i) extension of time per month (Form 4, rule 80(1A)) and item 21 restoration (Form 15, section 60).
 * "Tier A" = natural person, startup, small entity, educational institution; "Tier B" = everyone else.
 * The additional restoration fee (section 61(3), item 22) is left blank until confirmed. Never overwrites a saved value.
 */
return new class extends Migration
{
    public function up(): void
    {
        $value = [
            'mode' => 'efiling',
            'tier_a' => [
                'efiling'  => ['extension_monthly' => 480,  'restoration' => 2400,  'additional_restoration' => null],
                'physical' => ['extension_monthly' => 530,  'restoration' => 2650,  'additional_restoration' => null],
            ],
            'tier_b' => [
                'efiling'  => ['extension_monthly' => 2400, 'restoration' => 12000, 'additional_restoration' => null],
                'physical' => ['extension_monthly' => 2600, 'restoration' => 13200, 'additional_restoration' => null],
            ],
        ];

        if (! DB::table('system_settings')->where('key', 'renewal_late_fees')->exists()) {
            DB::table('system_settings')->insert(['key' => 'renewal_late_fees', 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Settings values are kept.
    }
};
