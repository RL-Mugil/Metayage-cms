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

    /** @return array{rate: float, rate_date: string, source: string, stale: bool, manual: bool}|null */
    public function at(?CarbonInterface $at = null): ?array
    {
        $at = ($at ?? now())->copy();
        $row = ExchangeRate::where('base', 'USD')->where('quote', 'INR')
            ->where('published_at', '<=', $at->copy()->utc())->orderByDesc('published_at')->orderByDesc('id')->first();
        $row ??= ExchangeRate::where('base', 'USD')->where('quote', 'INR')->orderByDesc('published_at')->first();
        if (! $row) {
            return null;
        }

        return [
            'rate' => (float) $row->rate, 'rate_date' => $row->rate_date->toDateString(), 'source' => $row->source,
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
            'frankfurter' => $this->frankfurter(),
            default => throw new \RuntimeException("Unknown FX provider [{$provider}]"),
        };

        $exists = ExchangeRate::where('base', 'USD')->where('quote', 'INR')->where('rate_date', $date)->where('source', $source)->where('manual', false)->exists();
        if ($exists) {
            return null;
        }

        return ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $rate, 'rate_date' => $date, 'published_at' => now(), 'source' => $source]);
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

    public function manual(float $rate, ?string $note, int $userId, ?string $rateDate = null): ExchangeRate
    {
        return ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $rate, 'rate_date' => $rateDate ?? now(self::TZ)->toDateString(),
            'published_at' => now(), 'source' => 'Entered by finance', 'manual' => true, 'entered_by_id' => $userId, 'note' => $note]);
    }
}
