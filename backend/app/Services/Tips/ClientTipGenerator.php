<?php

namespace App\Services\Tips;

use App\Models\Client;
use App\Models\ClientTip;
use App\Models\DocketDeadline;
use App\Models\RenewalSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Drafts proactive messages for clients from dates the docket already holds. Each draft is
 * one message per client, rule and look-ahead window; it waits for staff review before the
 * client sees anything. Never guesses a legal period: it only reports existing open deadlines
 * and unpaid renewals that fall inside a window.
 */
class ClientTipGenerator
{
    /** @return int number of new drafts created */
    public function run(?CarbonInterface $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $created = 0;

        $clients = Client::where('portal_enabled', true)->get(['id', 'company_name', 'legal_name']);
        foreach ($clients as $client) {
            foreach ($this->candidates($client, $today) as $tip) {
                $created += $this->draft($client, $tip, $today) ? 1 : 0;
            }
        }

        return $created;
    }

    /** @return Collection<int, array{rule: string, window: int, noun: string, items: array}> */
    public function candidates(Client $client, CarbonInterface $today): Collection
    {
        return $this->renewalCandidates($client, $today)->merge($this->deadlineCandidates($client, $today));
    }

    private function renewalCandidates(Client $client, CarbonInterface $today): Collection
    {
        $windows = (array) config('tips.renewal_windows');
        $max = max($windows);
        $rows = RenewalSchedule::query()
            ->whereHas('application', fn ($q) => $q->where('client_id', $client->id))
            ->where('status', 'Unpaid')
            ->whereBetween('due_date', [$today->toDateString(), $today->copy()->addDays($max)->toDateString()])
            ->with('application:id,title,application_number')
            ->get();

        return $this->bucket($rows, $windows, $today, fn (RenewalSchedule $r) => [
            'label' => ($r->application?->title ?: $r->application?->application_number ?: 'Patent').' - '.$r->display_label,
            'due_date' => $r->due_date->toDateString(),
            'project_id' => null,
        ], 'renewals', 'renewal');
    }

    private function deadlineCandidates(Client $client, CarbonInterface $today): Collection
    {
        $windows = (array) config('tips.windows');
        $max = max($windows);
        $deadlines = DocketDeadline::current()
            ->where('status', 'Open')
            ->whereBetween('due_date', [$today->toDateString(), $today->copy()->addDays($max)->toDateString()])
            ->whereHas('project', fn ($q) => $q->where('client_id', $client->id))
            ->with('project:id,docket_number,client_id')
            ->get();

        $out = collect();
        foreach ((array) config('tips.groups') as $key => $group) {
            $matched = $deadlines->filter(fn (DocketDeadline $d) => $this->matches($d, (array) $group['match']));
            $out = $out->merge($this->bucket($matched, $windows, $today, fn (DocketDeadline $d) => [
                'label' => ($d->project?->docket_number ?: 'Matter').' - '.$d->title,
                'due_date' => $d->due_date->toDateString(),
                'project_id' => $d->project_id,
            ], $key, (string) $group['label']));
        }

        return $out;
    }

    private function matches(DocketDeadline $d, array $needles): bool
    {
        $haystack = Str::lower($d->title.' '.$d->rule_code);
        foreach ($needles as $needle) {
            if (str_contains($haystack, Str::lower($needle))) {
                return true;
            }
        }

        return false;
    }

    /** Put each row in the narrowest window it falls inside, one candidate per window. */
    private function bucket(Collection $rows, array $windows, CarbonInterface $today, callable $item, string $rule, string $noun): Collection
    {
        sort($windows);
        $byWindow = [];
        foreach ($rows as $row) {
            $days = (int) $today->diffInDays($row->due_date, false);
            foreach ($windows as $w) {
                if ($days <= $w) {
                    $byWindow[$w][] = $item($row);
                    break;
                }
            }
        }

        return collect($byWindow)->map(fn (array $items, int $w) => [
            'rule' => $rule, 'window' => $w, 'noun' => $noun, 'items' => $items,
        ])->values();
    }

    private function draft(Client $client, array $tip, CarbonInterface $today): bool
    {
        $key = $client->id.'|'.$tip['rule'].'|'.$tip['window'];
        $recent = ClientTip::where('dedupe_key', $key)
            ->where('status', '!=', 'dismissed')
            ->where('created_at', '>=', $today->copy()->subDays((int) config('tips.repeat_after_days', 45)))
            ->exists();
        if ($recent) {
            return false;
        }

        $n = count($tip['items']);
        $thing = $tip['rule'] === 'renewals'
            ? ($n === 1 ? 'renewal' : 'renewals')
            : ($n === 1 ? $tip['noun'] : $tip['noun'].'s');
        $title = $n === 1
            ? "1 {$thing} due within {$tip['window']} days"
            : "{$n} {$thing} due within {$tip['window']} days";
        $lines = collect($tip['items'])->sortBy('due_date')->take(15)
            ->map(fn ($i) => '- '.$i['label'].' (due '.date('d M Y', strtotime($i['due_date'])).')')->implode("\n");
        $body = "{$title}.\n\n{$lines}\n\nPlease reach out to your account manager if you would like to discuss next steps.";

        ClientTip::create([
            'client_id' => $client->id, 'rule' => $tip['rule'], 'window_days' => $tip['window'],
            'dedupe_key' => $key, 'title' => $title, 'body' => $body, 'items' => $tip['items'], 'status' => 'draft',
        ]);

        return true;
    }
}
