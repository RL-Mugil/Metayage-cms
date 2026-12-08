<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\MatterCost;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\DataAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Matter (case) profitability, INR: fees billed without GST, less official fees paid, foreign
 * associate and other costs, and staff time at each designation's internal cost rate. An invoice
 * with no recorded costs on its case falls back to its own attorney / consultant / referral fees.
 * Also: recoverable costs not yet billed (leakage). Within the user's finance scope.
 */
class MatterProfitability
{
    public const RATES_KEY = 'time_cost_rates';

    private const CACHE_VERSION = 'profitability_v';

    /** Refresh cached profitability (a cost, invoice or rate changed). */
    public static function bump(): void
    {
        \Illuminate\Support\Facades\Cache::increment(self::CACHE_VERSION);
    }

    /** @return array{default: float, designations: array<string, float>} */
    public static function rates(): array
    {
        $saved = json_decode((string) DB::table('system_settings')->where('key', self::RATES_KEY)->value('value'), true) ?: [];

        return ['default' => (float) ($saved['default'] ?? 0), 'designations' => array_map('floatval', $saved['designations'] ?? [])];
    }

    /** Projects the user may see finance for. */
    public function projects(User $user)
    {
        $query = Project::query();
        if (! DataAccess::seesAllFinance($user)) {
            if ($user->isGalvanizer()) {
                $query->where(fn ($q) => $user->applyProjectScope($q));
            } elseif (DataAccess::canOpenFinance($user)) {
                DataAccess::scopeManagedCases($query, $user);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        return $query;
    }

    /**
     * One row per matter.
     *
     * @param  array{from?: ?string, to?: ?string, client_id?: ?int, project_id?: ?int}  $f
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(User $user, array $f = []): Collection
    {
        // Cached for 5 minutes per user and filters; costs, rates and invoices bump the version.
        $key = 'profitability:'.(int) \Illuminate\Support\Facades\Cache::get(self::CACHE_VERSION, 0).':'.$user->id.':'.md5(json_encode(array_intersect_key($f, array_flip(['from', 'to', 'client_id', 'project_id']))));

        return \Illuminate\Support\Facades\Cache::remember($key, 300, fn () => $this->compute($user, $f));
    }

    private function compute(User $user, array $f): Collection
    {
        $from = $f['from'] ?? null;
        $to = $f['to'] ?? null;
        $projects = $this->projects($user)
            ->when($f['client_id'] ?? null, fn ($q, $v) => $q->where('client_id', $v))
            ->when($f['project_id'] ?? null, fn ($q, $v) => $q->whereKey($v))
            ->with(['client:id,client_code,legal_name,company_name,account_manager_id', 'client.accountManager:id,name'])
            ->get(['id', 'client_id', 'docket_number', 'project_name', 'service_code', 'patent_office_code', 'project_type', 'case_type', 'status', 'assigned_manager_id']);
        $ids = $projects->pluck('id');
        if ($ids->isEmpty()) {
            return collect();
        }

        $invoices = PatentInvoiceIn::where('type', 'invoice')->whereNotIn('status', ['Draft', 'Cancelled'])->whereIn('project_id', $ids)
            ->when($from, fn ($q) => $q->where('invoice_date', '>=', $from))->when($to, fn ($q) => $q->where('invoice_date', '<=', $to))
            ->get()->groupBy('project_id');
        $costs = MatterCost::whereIn('project_id', $ids)
            ->when($from, fn ($q) => $q->where('bill_date', '>=', $from))->when($to, fn ($q) => $q->where('bill_date', '<=', $to))
            ->get()->groupBy('project_id');
        $time = TimeEntry::whereIn('project_id', $ids)
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->get(['project_id', 'user_id', 'duration_hours'])->groupBy('project_id');

        $names = User::whereIn('id', $time->flatten(1)->pluck('user_id')->merge($projects->pluck('assigned_manager_id'))->filter()->unique())->pluck('name', 'id');
        $rates = self::rates();
        $designationOf = Employee::whereNotNull('user_id')->pluck('designation_id', 'user_id');
        $rateFor = fn ($userId) => $rates['designations'][(string) ($designationOf[$userId] ?? '')] ?? $rates['default'];

        return $projects->map(function (Project $p) use ($invoices, $costs, $time, $rateFor, $names) {
            $inv = $invoices->get($p->id, collect());
            $cost = $costs->get($p->id, collect());
            $hours = $time->get($p->id, collect());
            $inr = fn (PatentInvoiceIn $i) => (float) ($i->exchange_rate ?? 1) ?: 1.0;

            $billed = round($inv->sum(fn ($i) => (float) ($i->total_bcy ?? $i->invoice_amount)
                - ((float) $i->igst_amount + (float) $i->cgst_amount + (float) $i->sgst_amount) * $inr($i)), 2);
            $outstanding = round($inv->sum(fn ($i) => (float) ($i->balance_due ?? 0) * $inr($i)), 2);
            $officialBilled = round($inv->sum(fn ($i) => (float) $i->patent_office_fees * $inr($i)), 2);
            $official = round((float) $cost->where('kind', 'official_fee')->sum('amount_bcy'), 2);
            $associate = round((float) $cost->where('kind', 'associate')->sum('amount_bcy'), 2);
            $other = round((float) $cost->where('kind', 'other')->sum('amount_bcy'), 2);
            // No costs recorded on the case: the invoices' own internal fees stand in for associate cost.
            $legacy = $cost->isEmpty() ? round($inv->sum(fn ($i) => (float) $i->attorney_fees + (float) $i->consultant_fees + (float) $i->referral_fees), 2) : 0.0;
            $timeHours = round((float) $hours->sum('duration_hours'), 2);
            $timeCost = round($hours->sum(fn ($t) => (float) $t->duration_hours * $rateFor($t->user_id)), 2);
            $margin = round($billed - $official - $associate - $other - $legacy - $timeCost, 2);
            // Fees the firm agreed to waive (written off), in rupees; realization is what was actually collected.
            $waived = round($inv->sum(fn ($i) => (float) ($i->waived_amount ?? 0) * $inr($i)), 2);
            $realized = round($billed - $outstanding - $waived, 2);
            // Per person: hours and internal cost on this matter (drives the attorney view).
            $byUser = $hours->groupBy('user_id')->map(fn ($g, $uid) => [
                'name' => $names[$uid] ?? 'User '.$uid, 'hours' => round((float) $g->sum('duration_hours'), 2),
                'cost' => round($g->sum(fn ($t) => (float) $t->duration_hours * $rateFor($t->user_id)), 2),
            ])->all();
            // Leakage: recoverable official fees paid beyond what was billed, and recoverable costs left unbilled 30+ days.
            // Only costs Accounts has confirmed as recoverable (imports wait for review).
            $officialRecoverable = round((float) $cost->where('kind', 'official_fee')->where('recoverable', true)->where('needs_review', false)->sum('amount_bcy'), 2);
            $unbilledOld = round((float) $cost->where('recoverable', true)->where('needs_review', false)->whereNull('billed_invoice_id')
                ->filter(fn ($c) => $c->bill_date && $c->bill_date->lt(now()->subDays(30)))->sum('amount_bcy'), 2);

            return [
                'project_id' => $p->id, 'docket' => $p->docket_number, 'name' => $p->project_name, 'status' => $p->status,
                'service' => $p->service_code, 'office' => $p->patent_office_code,
                'type' => trim(($p->project_type ?: '').' '.($p->case_type ? '· '.$p->case_type : '')), 'pcm' => $names[$p->assigned_manager_id] ?? null,
                'client' => $p->client ? ['id' => $p->client->id, 'code' => $p->client->client_code, 'name' => $p->client->legal_name ?: $p->client->company_name] : null,
                'manager' => $p->client?->accountManager?->name,
                'invoices' => $inv->count(), 'billed' => $billed, 'collected' => round($billed - $outstanding, 2), 'outstanding' => $outstanding,
                'official_billed' => $officialBilled, 'official_paid' => $official, 'associate' => round($associate + $legacy, 2), 'other' => $other,
                'hours' => $timeHours, 'time_cost' => $timeCost, 'margin' => $margin, 'margin_before_time' => round($margin + $timeCost, 2),
                'waived' => $waived, 'realization_pct' => $billed > 0 ? round($realized / $billed * 100, 1) : null,
                'write_off_pct' => $billed > 0 ? round($waived / $billed * 100, 1) : null, 'by_user' => $byUser,
                'margin_pct' => $billed > 0 ? round($margin / $billed * 100, 1) : null,
                'leakage' => round(max(0, $officialRecoverable - $officialBilled), 2), 'unbilled_costs_30d' => $unbilledOld,
            ];
        })->filter(fn ($r) => $r['invoices'] > 0 || $r['official_paid'] > 0 || $r['associate'] > 0 || $r['other'] > 0 || $r['hours'] > 0)->values();
    }

    /**
     * Matters rolled up by client, service, office, Client Manager or not at all.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function grouped(Collection $rows, string $by): Collection
    {
        if ($by === 'matter') {
            return $rows;
        }
        if ($by === 'attorney') {
            return $this->byAttorney($rows);
        }
        $sum = ['invoices', 'billed', 'collected', 'outstanding', 'official_billed', 'official_paid', 'associate', 'other', 'hours', 'time_cost', 'margin', 'waived', 'leakage', 'unbilled_costs_30d'];

        return $rows->groupBy(fn ($r) => self::groupKey($r, $by))->map(function (Collection $g, $label) use ($sum) {
            $row = ['group' => (string) $label, 'matters' => $g->count()];
            foreach ($sum as $k) {
                $row[$k] = round((float) $g->sum($k), 2);
            }

            return self::withRatios($row);
        })->sortByDesc('billed')->values();
    }

    /** The label a matter row falls under for a grouping. */
    public static function groupKey(array $r, string $by): string
    {
        return match ($by) {
            'client' => $r['client'] ? $r['client']['code'].' · '.$r['client']['name'] : '—',
            'service' => $r['service'] ?: '—',
            'office' => $r['office'] ?: '—',
            'manager' => $r['manager'] ?: '—',
            'type' => ($r['type'] ?? '') !== '' ? $r['type'] : '—',
            default => '—',
        };
    }

    private static function withRatios(array $row): array
    {
        $row['margin_pct'] = $row['billed'] > 0 ? round($row['margin'] / $row['billed'] * 100, 1) : null;
        $row['realization_pct'] = $row['billed'] > 0 ? round(($row['billed'] - $row['outstanding'] - $row['waived']) / $row['billed'] * 100, 1) : null;
        $row['write_off_pct'] = $row['billed'] > 0 ? round($row['waived'] / $row['billed'] * 100, 1) : null;

        return $row;
    }

    /**
     * Per attorney: each matter's fees and non-time costs are shared by hours worked (the matter's PCM
     * takes it all when no time was logged); each person then carries their own time cost.
     */
    private function byAttorney(Collection $rows): Collection
    {
        $people = [];
        $blank = fn (string $name) => ['group' => $name, 'matters' => 0, 'invoices' => 0, 'billed' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0,
            'official_billed' => 0.0, 'official_paid' => 0.0, 'associate' => 0.0, 'other' => 0.0, 'hours' => 0.0, 'time_cost' => 0.0, 'margin' => 0.0,
            'waived' => 0.0, 'leakage' => 0.0, 'unbilled_costs_30d' => 0.0];
        foreach ($rows as $r) {
            $users = $r['by_user'] ?? [];
            $totalHours = array_sum(array_column($users, 'hours'));
            $shares = $totalHours > 0
                ? array_map(fn ($u) => ['name' => $u['name'], 'share' => $u['hours'] / $totalHours, 'hours' => $u['hours'], 'cost' => $u['cost']], $users)
                : [['name' => $r['pcm'] ?: 'Unassigned', 'share' => 1.0, 'hours' => 0.0, 'cost' => 0.0]];
            foreach ($shares as $u) {
                $p = $people[$u['name']] ??= $blank($u['name']);
                $p['matters']++;
                foreach (['invoices', 'billed', 'collected', 'outstanding', 'official_billed', 'official_paid', 'associate', 'other', 'waived', 'leakage', 'unbilled_costs_30d'] as $k) {
                    $p[$k] += (float) $r[$k] * $u['share'];
                }
                $p['hours'] += $u['hours'];
                $p['time_cost'] += $u['cost'];
                $p['margin'] += (float) $r['margin_before_time'] * $u['share'] - $u['cost'];
                $people[$u['name']] = $p;
            }
        }

        return collect($people)->map(function (array $p) {
            foreach (array_diff(array_keys($p), ['group', 'matters']) as $k) {
                $p[$k] = round($p[$k], 2);
            }

            return self::withRatios($p);
        })->sortByDesc('billed')->values();
    }

    /**
     * Month-by-month billed and margin for a grouping, with the last-3-months change against the 3 before.
     * Margin here is billed fees less costs dated in the month (time cost by entry date).
     *
     * @return array{months: array<int, string>, series: array<int, array<string, mixed>>}
     */
    public function trends(User $user, string $by, int $months = 12): array
    {
        $by = in_array($by, ['client', 'service', 'office', 'manager', 'type'], true) ? $by : 'service';
        $start = now()->startOfMonth()->subMonths($months - 1);
        $labels = collect(range(0, $months - 1))->map(fn ($i) => $start->copy()->addMonths($i)->format('Y-m'))->all();
        $meta = $this->rows($user, [])->keyBy('project_id');   // group labels per matter
        if ($meta->isEmpty()) {
            return ['months' => $labels, 'series' => []];
        }
        $ids = $meta->keys();
        $rates = self::rates();
        $designationOf = Employee::whereNotNull('user_id')->pluck('designation_id', 'user_id');
        $rateFor = fn ($u) => $rates['designations'][(string) ($designationOf[$u] ?? '')] ?? $rates['default'];
        $acc = [];
        $add = function (int $pid, string $month, string $field, float $v) use (&$acc, $meta, $by) {
            if (! isset($meta[$pid])) {
                return;
            }
            $label = self::groupKey($meta[$pid], $by);
            $acc[$label][$month][$field] = ($acc[$label][$month][$field] ?? 0) + $v;
        };

        PatentInvoiceIn::where('type', 'invoice')->whereNotIn('status', ['Draft', 'Cancelled'])->whereIn('project_id', $ids)
            ->where('invoice_date', '>=', $start->toDateString())->get()->each(function ($i) use ($add) {
                $rate = (float) ($i->exchange_rate ?? 1) ?: 1.0;
                $net = (float) ($i->total_bcy ?? $i->invoice_amount) - ((float) $i->igst_amount + (float) $i->cgst_amount + (float) $i->sgst_amount) * $rate;
                $add($i->project_id, $i->invoice_date->format('Y-m'), 'billed', $net);
                $add($i->project_id, $i->invoice_date->format('Y-m'), 'waived', (float) ($i->waived_amount ?? 0) * $rate);
            });
        MatterCost::whereIn('project_id', $ids)->where('bill_date', '>=', $start->toDateString())->get()
            ->each(fn ($c) => $add($c->project_id, $c->bill_date->format('Y-m'), 'cost', (float) $c->amount_bcy));
        TimeEntry::whereIn('project_id', $ids)->where('entry_date', '>=', $start->toDateString())->get(['project_id', 'user_id', 'duration_hours', 'entry_date'])
            ->each(fn ($t) => $add($t->project_id, \Carbon\Carbon::parse($t->entry_date)->format('Y-m'), 'cost', (float) $t->duration_hours * $rateFor($t->user_id)));

        $series = collect($acc)->map(function (array $byMonth, string $label) use ($labels) {
            $points = array_map(function ($m) use ($byMonth) {
                $b = round($byMonth[$m]['billed'] ?? 0, 2);
                $c = round($byMonth[$m]['cost'] ?? 0, 2);

                return ['month' => $m, 'billed' => $b, 'cost' => $c, 'margin' => round($b - $c, 2), 'waived' => round($byMonth[$m]['waived'] ?? 0, 2)];
            }, $labels);
            $recent = array_slice($points, -3);
            $prior = array_slice($points, -6, 3);
            $sum = fn (array $pts, string $k) => round(array_sum(array_column($pts, $k)), 2);

            return ['group' => $label, 'points' => $points,
                'margin_recent_3m' => $sum($recent, 'margin'), 'margin_prior_3m' => $sum($prior, 'margin'),
                'billed_recent_3m' => $sum($recent, 'billed'), 'billed_prior_3m' => $sum($prior, 'billed'), 'waived_12m' => $sum($points, 'waived')];
        })->sortByDesc('billed_recent_3m')->values()->all();

        return ['months' => $labels, 'series' => $series];
    }

    /**
     * Services and offices that lose money: negative total margin over at least $minMatters matters.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function losingMoney(Collection $rows, int $minMatters = 3): array
    {
        $out = [];
        foreach (['service', 'office', 'type'] as $dim) {
            $out[$dim] = $this->grouped($rows, $dim)
                ->filter(fn ($g) => $g['group'] !== '—' && $g['matters'] >= $minMatters && $g['margin'] < 0)
                ->sortBy('margin')->values()->all();
        }

        return $out;
    }
}
