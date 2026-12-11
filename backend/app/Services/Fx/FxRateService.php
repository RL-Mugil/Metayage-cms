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

    /**
     * Daily reference rates (ECB, per 1 USD) between two dates, for back-filling imported history. Days without a publication
     * (weekends, holidays) carry the last published rate forward. Starts a week early so the first day always has one.
     *
     * @param  string[]  $currencies  currencies besides INR to include
     * @return array<string, array<string, float>> date => [currency => units per 1 USD]
     */
    public function history(string $from, string $to, array $currencies = []): array
    {
        $symbols = implode(',', array_values(array_unique(array_merge(['INR'], array_map('strtoupper', $currencies)))));
        $published = [];
        $start = Carbon::parse($from)->subDays(7)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        while ($start->lte($end)) {
            $chunkEnd = $start->copy()->addYear()->subDay();
            if ($chunkEnd->gt($end)) {
                $chunkEnd = $end->copy();
            }
            $response = Http::timeout(30)->retry(2, 500)->get(rtrim(config('fx.frankfurter_url'), '/').'/'.$start->toDateString().'..'.$chunkEnd->toDateString(), ['base' => 'USD', 'symbols' => $symbols])->throw()->json();
            foreach ($response['rates'] ?? [] as $date => $rates) {
                $published[$date] = array_map('floatval', $rates);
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
    public function storeHistory(array $published, string $source = 'ECB reference (Frankfurter), back-filled'): int
    {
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
