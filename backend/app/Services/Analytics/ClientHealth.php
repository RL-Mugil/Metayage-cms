<?php

namespace App\Services\Analytics;

use App\Models\Client;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Scores every client 0-100 from payment behaviour, responsiveness, satisfaction, portal use and matter volume. */
class ClientHealth
{
    /**
     * Weighted average of the components that have data. Null parts are skipped.
     *
     * @param  array<string, ?float>  $components
     */
    public static function combine(array $components, array $weights): ?int
    {
        $total = 0.0;
        $sum = 0.0;
        foreach ($weights as $key => $w) {
            if (($components[$key] ?? null) !== null) {
                $sum += $components[$key] * $w;
                $total += $w;
            }
        }

        return $total > 0 ? (int) round($sum / $total) : null;
    }

    public function refresh(?CarbonImmutable $today = null): int
    {
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $cfg = config('client_health');
        $yearAgo = $today->subYear()->toDateString();
        $twoYearsAgo = $today->subYears(2)->toDateString();
        $count = 0;
        $previous = DB::table('client_health_scores')->pluck('score', 'client_id');

        $invoices = DB::table('patent_invoices_in')->where('type', 'invoice')->whereNotIn('status', ['Draft', 'Cancelled'])
            ->whereNotNull('client_id')->where('invoice_date', '>=', $yearAgo)
            ->get(['id', 'client_id', 'due_date', 'balance_due', 'exchange_rate', 'total_bcy', 'invoice_amount'])->groupBy('client_id');
        $lastPaid = DB::table('register_payments')->where('kind', 'cash')->whereNull('voided_at')->where('estimated', false)
            ->groupBy('patent_invoice_in_id')->selectRaw('patent_invoice_in_id, max(payment_date) as paid_on')->pluck('paid_on', 'patent_invoice_in_id');
        $staleApprovals = DB::table('approvals')->where('type', 'client')->where('status', 'Pending')
            ->where('created_at', '<', $today->subDays((int) $cfg['stale_approval_days']))->groupBy('client_id')->selectRaw('client_id, count(*) c')->pluck('c', 'client_id');
        $approvalsEver = DB::table('approvals')->where('type', 'client')->where('created_at', '>=', $yearAgo)->groupBy('client_id')
            ->selectRaw('client_id, count(*) c')->pluck('c', 'client_id');
        $ratings = DB::table('feedback_requests')->where('status', 'Completed')->whereNotNull('rating')->where('completed_at', '>=', $yearAgo)
            ->groupBy('client_id')->selectRaw('client_id, avg(rating) a')->pluck('a', 'client_id');
        $activeDays = DB::table('client_activity_daily')->where('activity_date', '>=', $today->subDays(90)->toDateString())->where('logins', '>', 0)
            ->groupBy('client_id')->selectRaw('client_id, count(*) d')->pluck('d', 'client_id');
        $activeMatters = DB::table('projects')->whereNull('deleted_at')->whereRaw("(service_code IS NULL OR UPPER(service_code) NOT IN ('REN','RNF'))")->whereIn('status', ['Open', 'In Progress', 'Active'])->groupBy('client_id')
            ->selectRaw('client_id, count(*) c')->pluck('c', 'client_id');
        $newMatters = DB::table('projects')->whereNull('deleted_at')->whereRaw("(service_code IS NULL OR UPPER(service_code) NOT IN ('REN','RNF'))")->where('created_at', '>=', $yearAgo)->groupBy('client_id')->selectRaw('client_id, count(*) c')->pluck('c', 'client_id');
        $priorMatters = DB::table('projects')->whereNull('deleted_at')->whereRaw("(service_code IS NULL OR UPPER(service_code) NOT IN ('REN','RNF'))")->where('created_at', '>=', $twoYearsAgo)->where('created_at', '<', $yearAgo)
            ->groupBy('client_id')->selectRaw('client_id, count(*) c')->pluck('c', 'client_id');

        Client::query()->where('status', 'Active')->select('id', 'portal_enabled')->orderBy('id')->chunk(200, function ($clients) use (&$count, $today, $cfg, $invoices, $lastPaid, $staleApprovals, $approvalsEver, $ratings, $activeDays, $activeMatters, $newMatters, $priorMatters, $previous) {
            foreach ($clients as $client) {
                $id = $client->id;
                $reasons = [];

                // Payment: share paid within terms, scaled down by how much of the year's billing is overdue now.
                $payment = null;
                $inv = $invoices->get($id, collect());
                if ($inv->isNotEmpty()) {
                    $paidOnTime = 0;
                    $paid = 0;
                    $billed = 0.0;
                    $overdue = 0.0;
                    foreach ($inv as $i) {
                        $rate = (float) ($i->exchange_rate ?? 1) ?: 1.0;
                        $billed += (float) ($i->total_bcy ?? $i->invoice_amount) * $rate;
                        if ((float) $i->balance_due <= 0.009) {
                            $paid++;
                            $when = $lastPaid[$i->id] ?? null;
                            if ($when && $i->due_date && $when <= $i->due_date) {
                                $paidOnTime++;
                            } elseif (! $when) {
                                $paidOnTime++;   // settled with no dated cash receipt (credit, waiver): not held against them
                            }
                        } elseif ($i->due_date && $i->due_date < $today->toDateString()) {
                            $overdue += (float) $i->balance_due * $rate;
                        }
                    }
                    $onTimeRate = $paid > 0 ? $paidOnTime / $paid : 0.7;
                    $overdueShare = $billed > 0 ? min(1, $overdue / $billed) : 0;
                    $payment = round(100 * $onTimeRate * (1 - $overdueShare), 1);
                    if ($overdueShare >= 0.25) {
                        $reasons[] = 'A quarter or more of the last year\'s billing is overdue';
                    }
                    if ($paid >= 3 && $onTimeRate < 0.5) {
                        $reasons[] = 'Most invoices are paid after the due date';
                    }
                }

                // Responsiveness: approvals left waiting on the client for too long.
                $responsiveness = null;
                if (($approvalsEver[$id] ?? 0) > 0) {
                    $stale = (int) ($staleApprovals[$id] ?? 0);
                    $responsiveness = max(0, 100 - 20 * $stale);
                    if ($stale > 0) {
                        $reasons[] = "{$stale} approval(s) waiting on the client for over {$cfg['stale_approval_days']} days";
                    }
                }

                $satisfaction = isset($ratings[$id]) ? round(((float) $ratings[$id]) * 20, 1) : null;
                if ($satisfaction !== null && $satisfaction < 60) {
                    $reasons[] = 'Low satisfaction ratings';
                }

                $engagement = $client->portal_enabled ? min(100, round(($activeDays[$id] ?? 0) / $cfg['engaged_days_full_score'] * 100, 1)) : null;
                if ($engagement !== null && $engagement < 10) {
                    $reasons[] = 'Rarely uses the portal';
                }

                $active = (int) ($activeMatters[$id] ?? 0);
                $volume = ($active > 0 || ($newMatters[$id] ?? 0) > 0) ? min(100, round($active / $cfg['active_matters_full_score'] * 100, 1)) : null;

                $components = compact('payment', 'responsiveness', 'satisfaction', 'engagement', 'volume');
                $score = self::combine($components, $cfg['weights']);
                if ($score === null) {
                    continue;   // nothing known about this client yet
                }

                $growing = ($newMatters[$id] ?? 0) > ($priorMatters[$id] ?? 0);
                if ($growing) {
                    $reasons[] = 'Opened more new matters than the year before';
                }
                $atRisk = $score < $cfg['at_risk_below'] || ($payment !== null && $payment < 40) || ($satisfaction !== null && $satisfaction < 50);
                $growth = ! $atRisk && $score >= $cfg['growth_at_least'] && $growing;

                DB::table('client_health_scores')->updateOrInsert(['client_id' => $id], [
                    'score' => $score, 'previous_score' => $previous[$id] ?? null, 'components' => json_encode($components),
                    'at_risk' => $atRisk, 'growth_opportunity' => $growth, 'reasons' => json_encode($reasons), 'computed_at' => now(),
                ]);
                $count++;
            }
        });

        return $count;
    }

    /** Daily portal logins per client, kept 13 months. Must run before the audit log is pruned. */
    public function rollupActivity(?CarbonImmutable $day = null): int
    {
        $from = ($day ?? CarbonImmutable::now())->subDays(2)->startOfDay();
        $logins = DB::table('audit_logs')->where('action', 'login')->where('created_at', '>=', $from)
            ->whereIn('user_id', User::whereIn('role', User::CLIENT_ROLES)->select('id'))
            ->get(['user_id', 'created_at']);
        $perUser = $logins->groupBy('user_id');
        $rows = 0;

        foreach (Client::where('portal_enabled', true)->get() as $client) {
            $counts = [];
            foreach ($client->portalUserIds() as $uid) {
                foreach ($perUser->get($uid, collect()) as $l) {
                    $d = substr((string) $l->created_at, 0, 10);
                    $counts[$d] = ($counts[$d] ?? 0) + 1;
                }
            }
            foreach ($counts as $date => $n) {
                DB::table('client_activity_daily')->updateOrInsert(['client_id' => $client->id, 'activity_date' => $date], ['logins' => $n]);
                $rows++;
            }
        }
        DB::table('client_activity_daily')->where('activity_date', '<', now()->subMonths(13)->toDateString())->delete();

        return $rows;
    }
}
