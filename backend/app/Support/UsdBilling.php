<?php

namespace App\Support;

use App\Models\PatentInvoiceIn;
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

    /**
     * Export-of-services fields for a foreign client's document: currency, LUT, SAC, place of supply and the frozen rate.
     * The rate is the latest published at issue time (IST); finance may override it with a reason. Once a document has
     * a rate it keeps it, so a later rate move never changes an issued amount. `$refresh` takes today's rate instead.
     *
     * @param array<string, mixed> $input request values
     * @return array<string, mixed>
     */
    public static function exportFields(array $input, ?PatentInvoiceIn $existing = null, bool $refresh = false): array
    {
        $s = self::settings();
        $fields = [
            'currency' => 'USD', 'supply_type' => 'export_lut', 'state_of_supply' => 'Outside India',
            'place_of_supply' => $s['place_of_supply'] ?: 'Outside India', 'sac_code' => $s['sac_code'],
            'lut_number' => $existing?->lut_number ?: $s['lut_number'], 'lut_date' => $existing?->lut_date ?: $s['lut_date'],
            'forex_charge_pct' => $existing?->forex_charge_pct ?? $s['forex_charge_pct'],
        ];

        if (! empty($input['exchange_rate'])) {
            abort_if(strlen(trim((string) ($input['rate_override_reason'] ?? ''))) < 3, 422, 'Give a reason for entering the exchange rate by hand.');

            return $fields + ['exchange_rate' => (float) $input['exchange_rate'], 'rate_date' => now('Asia/Kolkata')->toDateString(), 'rate_source' => 'Entered by finance',
                'rate_overridden' => true, 'rate_override_reason' => trim($input['rate_override_reason'])];
        }
        if (! $refresh && $existing && (float) $existing->exchange_rate > 0) {
            return $fields + $existing->only(['exchange_rate', 'rate_date', 'rate_source', 'rate_overridden', 'rate_override_reason']);
        }
        $rate = app(\App\Services\Fx\FxRateService::class)->at(now());
        abort_if(! $rate, 422, 'There is no USD exchange rate on file yet. Enter one with a reason, or wait for the daily rate.');

        return $fields + ['exchange_rate' => $rate['rate'], 'rate_date' => $rate['rate_date'], 'rate_source' => $rate['source'], 'rate_overridden' => false, 'rate_override_reason' => null];
    }

    /**
     * Amounts and export fields for a renewal document raised for a foreign (USD) client. Fee-rate cards are held in the
     * government's currency, so INR cards are converted at the frozen rate; USD cards are used as they are. Any other
     * currency returns null: staff price those by hand.
     *
     * @return array<string, mixed>|null
     */
    public static function renewalDocument(float $govt, float $prof, string $cardCurrency): ?array
    {
        $cardCurrency = strtoupper($cardCurrency ?: 'INR');
        if (! in_array($cardCurrency, ['USD', 'INR'], true)) {
            return null;
        }
        $fields = self::exportFields([]);
        $rate = (float) $fields['exchange_rate'];
        $toUsd = fn (float $amount) => $cardCurrency === 'USD' ? round($amount, 2) : round($amount / $rate, 2);
        $govtUsd = $toUsd($govt);
        $profUsd = $toUsd($prof);
        $forex = round(($govtUsd + $profUsd) * ((float) $fields['forex_charge_pct'] / 100), 2);
        $total = round($govtUsd + $profUsd + $forex, 2);

        return $fields + [
            'patent_office_fees' => $govtUsd, 'service_fees' => $profUsd, 'forex_charge_amount' => $forex,
            'igst_amount' => 0, 'cgst_amount' => 0, 'sgst_amount' => 0, 'invoice_amount' => $total,
            'net_revenue' => $profUsd + $forex, 'total_bcy' => round($total * $rate, 2),
        ];
    }
}
