<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Settings → USD billing: forex charge, LUT, SAC, place of supply, USD bank details. */
class UsdBilling
{
    public const DEFAULTS = ['forex_charge_pct' => 2.5, 'lut_number' => null, 'lut_date' => null, 'sac_code' => null,
        'place_of_supply' => 'Outside India', 'realisation_alert_days' => null, 'bank' => null];

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        $raw = DB::table('system_settings')->where('key', 'usd_billing')->value('value');

        return array_merge(self::DEFAULTS, $raw ? (json_decode($raw, true) ?: []) : []);
    }
}
