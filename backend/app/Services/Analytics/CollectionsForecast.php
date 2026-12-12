<?php

namespace App\Services\Analytics;

use App\Models\PatentInvoiceIn;
use App\Models\RegisterPayment;
use App\Services\CollectionsPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Predicts when each open invoice will actually be paid, from how long that client (then that
 * service, then the whole firm) has really taken to pay in the past. Plain medians and 80th
 * percentiles, no model: a person can check every number. Days are counted from the invoice date
 * to the last real (not estimated, not voided) cash receipt.
 */
class CollectionsForecast
{
    public const LOOKBACK_MONTHS = 24;
    public const MIN_CLIENT_SAMPLES = 3;

    /** @return array{client: array<int, array<int>>, service: array<string, array<int>>, firm: array<int>} days-to-pay samples */
    public function history(?CarbonImmutable $today = null): array
    {
        $since = ($today ?? CarbonImmutable::now())->subMonths(self::LOOKBACK_MONTHS)->toDateString();
        $last = RegisterPayment::cash()->where('estimated', false)->selectRaw('patent_invoice_in_id, max(payment_date) as paid_on')
            ->groupBy('patent_invoice_in_id');

        $rows = PatentInvoiceIn::query()
            ->joinSub($last, 'lp', 'lp.patent_invoice_in_id', '=', 'patent_invoices_in.id')
            ->leftJoin('projects as pr', 'pr.id', '=', 'patent_invoices_in.project_id')
            ->where('patent_invoices_in.type', 'invoice')->whereNotIn('patent_invoices_in.status', ['Draft', 'Cancelled'])
            ->where('patent_invoices_in.balance_due', '<=', 0.009)
            ->where('patent_invoices_in.invoice_date', '>=', $since)
            ->get(['patent_invoices_in.client_id', 'patent_invoices_in.invoice_date', 'lp.paid_on', 'pr.service_code']);

        $out = ['client' => [], 'service' => [], 'firm' => []];
        foreach ($rows as $r) {
            $days = (int) \Carbon\Carbon::parse($r->invoice_date)->diffInDays(\Carbon\Carbon::parse($r->paid_on), false);
            if ($days < 0 || $days > 730) {
                continue;
            }
            $out['client'][$r->client_id][] = $days;
            if ($r->service_code) {
                $out['service'][$r->service_code][] = $days;
            }
            $out['firm'][] = $days;
        }

        return $out;
    }

    /** @return array{median: float, p80: float, n: int, basis: string}|null */
    public static function pick(array $history, ?int $clientId, ?string $service): ?array
    {
        $candidates = [
            ['client', $history['client'][$clientId] ?? []],
            ['service', $service ? ($history['service'][$service] ?? []) : []],
            ['firm', $history['firm']],
        ];
        foreach ($candidates as [$basis, $days]) {
            if (count($days) >= ($basis === 'firm' ? 1 : self::MIN_CLIENT_SAMPLES)) {
                sort($days);

                return ['median' => TurnaroundBenchmarks::percentile($days, 50), 'p80' => TurnaroundBenchmarks::percentile($days, 80), 'n' => count($days), 'basis' => $basis,
                    'days' => $days];
            }
        }

        return null;
    }

    /** @return Collection<int, array<string, mixed>> */
    public function compute(?CarbonImmutable $today = null): Collection
    {
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $history = $this->history($today);
        $serviceOf = DB::table('projects')->pluck('service_code', 'id');
        $rows = collect();

        foreach ((new CollectionsPlanner)->openItems() as $open) {
            $inv = $open['item'];
            if ($inv->type !== 'invoice' || ! $inv->invoice_date || ! $inv->client_id) {
                continue;   // quotes are not forecast
            }
            $invoiceDate = CarbonImmutable::parse($inv->invoice_date);
            $due = CarbonImmutable::parse($open['due_on']);
            $terms = max(0, (int) $invoiceDate->diffInDays($due, false));
            $age = max(0, (int) $invoiceDate->diffInDays($today, false));
            $pick = self::pick($history, $inv->client_id, $serviceOf[$inv->project_id] ?? null);

            $promised = $inv->promised_on ? CarbonImmutable::parse($inv->promised_on) : null;
            $brokenPromise = $promised && $promised->lt($today);
            if ($pick) {
                $predicted = $invoiceDate->addDays((int) round($pick['median']));
                $slow = $invoiceDate->addDays((int) round($pick['p80']));
                // Already past the usual time: it is late, so expect it soon after the slow end, not in the past.
                if ($predicted->lt($today)) {
                    $predicted = $slow->gte($today) ? $slow : $today->addDays(14);
                }
                if ($slow->lt($predicted)) {
                    $slow = $predicted;
                }
                $late = count(array_filter($pick['days'], fn ($d) => $d > $terms)) / max(1, $pick['n']);
                $basis = $pick['basis'];
                $n = $pick['n'];
            } else {
                $predicted = $due->gte($today) ? $due : $today->addDays(14);
                $slow = $predicted->addDays(30);
                $late = 0.5;
                $basis = 'firm';
                $n = 0;
            }
            if ($due->lt($today)) {
                $late = 1.0;
            }
            if ($promised && ! $brokenPromise) {
                $predicted = $promised;
                $slow = $slow->lt($promised) ? $promised : $slow;
                $basis = 'promise';
            }
            // Only the client's own history earns more than low confidence.
            $confidence = ($pick && $pick['basis'] === 'client') ? ($n >= 8 ? 'high' : 'medium') : 'low';

            $rows->push([
                'patent_invoice_in_id' => $inv->id, 'client_id' => $inv->client_id, 'amount_inr' => $open['amount'],
                'due_on' => $due->toDateString(), 'predicted_date' => $predicted->toDateString(), 'slow_date' => $slow->toDateString(),
                'probability_late' => round($late, 2), 'confidence' => $confidence, 'basis' => $basis, 'sample_size' => $n,
                'promise_broken' => $brokenPromise, 'priority' => round($open['amount'] * ($late + ($brokenPromise ? 0.25 : 0)), 2),
            ]);
        }

        return $rows;
    }

    public function refresh(?CarbonImmutable $today = null): int
    {
        $rows = $this->compute($today);
        $now = now();
        DB::transaction(function () use ($rows, $now) {
            DB::table('analytics_invoice_forecast')->delete();
            foreach ($rows->chunk(500) as $chunk) {
                DB::table('analytics_invoice_forecast')->insert($chunk->map(fn ($r) => $r + ['computed_at' => $now])->all());
            }
        });

        return $rows->count();
    }
}
