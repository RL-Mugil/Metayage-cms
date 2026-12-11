<?php

namespace App\Services\Fx;

use App\Models\ExchangeRate;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;

/**
 * USD to INR rate for export (USD) quotes and invoices.
 *
 * A document takes the latest rate published at or before the moment it is raised, so a document raised before the
 * day's rate is in uses the previous business day's rate. "Today" is always the IST date. Weekends and holidays reuse
 * the last published rate. The rate is frozen on the document; this service is only asked at issue time.
 */
class FxRateService
{
    public const TZ = 'Asia/Kolkata';

    /** @return array{rate: float, raw_rate: float, rate_date: string, source: string, stale: bool, manual: bool}|null */
    public function at(?CarbonInterface $at = null): ?array
    {
        $at = ($at ?? now())->copy();
        $row = ExchangeRate::where('base', 'USD')->where('quote', 'INR')
            ->where('published_at', '<=', $at->copy()->utc())->orderByDesc('published_at')->orderByDesc('id')->first();
        $row ??= ExchangeRate::where('base', 'USD')->where('quote', 'INR')->orderByDesc('published_at')->first();
        if (! $row) {
            return null;
        }

        // New documents use the published rate rounded UP to the next whole rupee (92.33 becomes 93). A rate finance typed in by
        // hand is used exactly as typed. The stored row keeps the published value (raw_rate).
        $raw = (float) $row->rate;

        return [
            'rate' => $row->manual ? $raw : (float) ceil(round($raw, 4)), 'raw_rate' => $raw, 'rate_date' => $row->rate_date->toDateString(), 'source' => $row->source,
            'stale' => $this->isStale($row->rate_date, $at), 'manual' => (bool) $row->manual,
        ];
    }

    /** More than one business day behind the IST date of the document. */
    public function isStale(CarbonInterface $rateDate, CarbonInterface $at): bool
    {
        $today = $at->copy()->setTimezone(self::TZ)->startOfDay();
        $business = $today->copy();
        // The latest business day before today (rate not yet published for today is normal before the cut-off).
        do {
            $business->subDay();
        } while ($business->isWeekend());

        return Carbon::parse($rateDate->toDateString(), self::TZ)->lt($business);
    }

    /** Fetch from the configured provider and store. Returns the stored row, or null if nothing new. */
    public function fetch(): ?ExchangeRate
    {
        $provider = config('fx.provider', 'frankfurter');
        [$rate, $date, $source] = match ($provider) {
            'fbil' => $this->fbil(),
            'frankfurter' => $this->frankfurter(),
            default => throw new \RuntimeException("Unknown FX provider [{$provider}]"),
        };

        $exists = ExchangeRate::where('base', 'USD')->where('quote', 'INR')->where('rate_date', $date)->where('source', $source)->where('manual', false)->exists();
        if ($exists) {
            return null;
        }

        return ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $rate, 'rate_date' => $date, 'published_at' => now(), 'source' => $source]);
    }

    public const FBIL_SOURCE = 'FBIL reference rate (via Frankfurter)';

    /** Currencies the FBIL publishes besides INR; others are valued through the ECB cross rate. */
    private const FBIL_CURRENCIES = ['AED', 'EUR', 'GBP', 'IDR', 'JPY', 'RUB'];

    /** Label stored on back-filled history. */
    public function backfillSource(): string
    {
        return (config('fx.provider') === 'fbil' ? self::FBIL_SOURCE : 'ECB reference (Frankfurter)').', back-filled';
    }

    /** @return array{0: float, 1: string, 2: string} */
    private function fbil(): array
    {
        $rows = Http::timeout(15)->retry(2, 500)->get(rtrim(config('fx.frankfurter_v2_url'), '/').'/rates', ['base' => 'USD', 'quotes' => 'INR', 'providers' => 'fbil'])->throw()->json();
        $row = collect($rows)->firstWhere('quote', 'INR');
        $rate = (float) ($row['rate'] ?? 0);
        if ($rate <= 0) {
            throw new \RuntimeException('The rate provider returned no FBIL USD to INR rate.');
        }

        return [$rate, (string) $row['date'], self::FBIL_SOURCE];
    }

    /** @return array{0: float, 1: string, 2: string} */
    private function frankfurter(): array
    {
        $response = Http::timeout(15)->retry(2, 500)->get(rtrim(config('fx.frankfurter_url'), '/').'/latest', ['base' => 'USD', 'symbols' => 'INR'])->throw()->json();
        $rate = (float) ($response['rates']['INR'] ?? 0);
        if ($rate <= 0) {
            throw new \RuntimeException('The rate provider returned no USD to INR rate.');
        }

        return [$rate, (string) $response['date'], 'ECB reference (Frankfurter)'];
    }

    /**
     * Daily reference rates (ECB, per 1 USD) between two dates, for back-filling imported history. Days without a publication
     * (weekends, holidays) carry the last published rate forward. Starts a week early so the first day always has one.
     *
     * @param  string[]  $currencies  currencies besides INR to include
     * @return array<string, array<string, float>> date => [currency => units per 1 USD]
     */
    public function history(string $from, string $to, array $currencies = []): array
    {
        $wanted = array_values(array_unique(array_map('strtoupper', $currencies)));
        $fbil = config('fx.provider') === 'fbil';
        // INR and the currencies FBIL publishes come from FBIL; the rest (CAD, SGD ...) from the ECB feed.
        $viaFbil = $fbil ? array_merge(['INR'], array_values(array_intersect($wanted, self::FBIL_CURRENCIES))) : [];
        $viaEcb = $fbil ? array_values(array_diff($wanted, self::FBIL_CURRENCIES, ['INR', 'USD'])) : array_values(array_unique(array_merge(['INR'], $wanted)));
        $published = [];
        $start = Carbon::parse($from)->subDays(7)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        while ($start->lte($end)) {
            $chunkEnd = $start->copy()->addYear()->subDay();
            if ($chunkEnd->gt($end)) {
                $chunkEnd = $end->copy();
            }
            if ($viaFbil) {
                $rows = Http::timeout(30)->retry(2, 500)->get(rtrim(config('fx.frankfurter_v2_url'), '/').'/rates', ['base' => 'USD', 'quotes' => implode(',', $viaFbil), 'providers' => 'fbil',
                    'from' => $start->toDateString(), 'to' => $chunkEnd->toDateString()])->throw()->json();
                foreach ($rows as $row) {
                    $published[$row['date']][$row['quote']] = (float) $row['rate'];
                }
            }
            if ($viaEcb) {
                $response = Http::timeout(30)->retry(2, 500)->get(rtrim(config('fx.frankfurter_url'), '/').'/'.$start->toDateString().'..'.$chunkEnd->toDateString(), ['base' => 'USD', 'symbols' => implode(',', $viaEcb)])->throw()->json();
                foreach ($response['rates'] ?? [] as $date => $rates) {
                    $published[$date] = ($published[$date] ?? []) + array_map('floatval', $rates);
                }
            }
            $start = $chunkEnd->copy()->addDay();
        }
        ksort($published);
        $daily = [];
        $last = null;
        for ($d = Carbon::parse($from)->subDays(7)->startOfDay(); $d->lte($end); $d->addDay()) {
            $key = $d->toDateString();
            $last = $published[$key] ?? $last;
            if ($last !== null) {
                $daily[$key] = $last;
            }
        }

        return $daily;
    }

    /** Stores the published USD to INR days of a history as reference rows (existing dates are left alone). Returns rows added. */
    public function storeHistory(array $published, ?string $source = null): int
    {
        $source ??= $this->backfillSource();
        $have = ExchangeRate::where('base', 'USD')->where('quote', 'INR')->pluck('rate_date')->map(fn ($d) => $d->toDateString())->flip();
        $rows = [];
        $previous = null;
        foreach ($published as $date => $rates) {
            // Only days the ECB published (the value changed or is a new day with its own entry); carried-forward days add nothing.
            if (isset($rates['INR']) && ! isset($have[$date]) && $previous !== $rates['INR']) {
                $rows[] = ['base' => 'USD', 'quote' => 'INR', 'rate' => $rates['INR'], 'rate_date' => $date, 'published_at' => $date.' 00:00:00', 'source' => $source, 'manual' => false, 'created_at' => now(), 'updated_at' => now()];
            }
            $previous = $rates['INR'] ?? $previous;
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            ExchangeRate::insert($chunk);
        }

        return count($rows);
    }

    public function manual(float $rate, ?string $note, int $userId, ?string $rateDate = null): ExchangeRate
    {
        return ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $rate, 'rate_date' => $rateDate ?? now(self::TZ)->toDateString(),
            'published_at' => now(), 'source' => 'Entered by finance', 'manual' => true, 'entered_by_id' => $userId, 'note' => $note]);
    }
}
