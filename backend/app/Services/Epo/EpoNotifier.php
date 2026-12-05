<?php

namespace App\Services\Epo;

use App\Models\ComplianceItem;
use App\Models\ExternalSyncProposal;
use App\Models\Notification;
use App\Models\Project;
use App\Models\User;
use App\Services\ActionRecipients;
use Illuminate\Support\Facades\Cache;

/** In-app messages for EPO sync results: approvals to the people who decide, grants to the whole team, verified dues to the people who pay. */
class EpoNotifier
{
    /** One summary per recipient for proposals not announced yet. Returns the number of notifications created. */
    public static function proposalsWaiting(): int
    {
        $pending = ExternalSyncProposal::withoutGlobalScopes()->with('project.client')->where('source', 'epo_ops')->where('status', 'pending')
            ->where('kind', '!=', 'needs_match')->whereNull('notified_at')->get();
        if ($pending->isEmpty()) {
            return 0;
        }
        $perUser = [];
        foreach ($pending as $p) {
            foreach (ActionRecipients::forProject($p->project) as $user) {
                $perUser[$user->id][] = $p;
            }
        }
        $sent = 0;
        foreach ($perUser as $userId => $items) {
            $n = count($items);
            $first = $items[0]->project?->docket_number;
            Notification::create(['user_id' => $userId, 'title' => 'EPO update needs your approval',
                'message' => $n === 1 ? "{$first}: the EPO register shows a change. Review and approve it in Approvals." : "{$n} changes from the EPO register are waiting in Approvals ({$first} and others).",
                'channel' => 'in_app', 'is_read' => false, 'action_url' => '/approvals']);
            $sent++;
        }
        ExternalSyncProposal::withoutGlobalScopes()->whereIn('id', $pending->pluck('id'))->update(['notified_at' => now()]);

        return $sent;
    }

    /** An approved grant is announced to every active staff member. */
    public static function grantConfirmed(ExternalSyncProposal $p): int
    {
        if ($p->kind !== 'event' || $p->event_type !== 'granted') {
            return 0;
        }
        $project = Project::withoutGlobalScopes()->find($p->project_id);
        $docket = $project?->docket_number ?? 'A case';
        $date = $p->proposed_date?->format('d M Y');
        $staff = User::withoutGlobalScopes()->whereIn('role', User::FIRM_STAFF_ROLES)->where('status', 'Active')->pluck('id');
        foreach ($staff as $id) {
            Notification::create(['user_id' => $id, 'title' => "Grant! {$docket} is granted",
                'message' => "Congratulations to the team: {$docket} was granted on {$date} (EPO register). Well done everyone.",
                'channel' => 'in_app', 'is_read' => false, 'action_url' => $project ? "/projects/{$project->id}" : '/projects']);
        }

        return $staff->count();
    }

    /** Verified dues within 14 days (or overdue) go to the people who act, once per item per day. */
    public static function duesSummary(): int
    {
        $items = ComplianceItem::withoutGlobalScopes()->with('project.client')->where('status', '!=', 'Resolved')->whereIn('verification', ['verified', 'rule', 'manual'])
            ->where('deadline', '<=', now()->addDays(14)->toDateString())->orderBy('deadline')->get();
        $perUser = [];
        foreach ($items as $item) {
            if (! Cache::add('due_alert:'.now()->toDateString().':'.$item->id, 1, 86400)) {
                continue;
            }
            foreach (ActionRecipients::forProject($item->project) as $user) {
                $perUser[$user->id][] = $item;
            }
        }
        foreach ($perUser as $userId => $list) {
            $lines = collect($list)->take(5)->map(fn ($i) => "{$i->matter}: {$i->action_required} due {$i->deadline->format('d M')}")->implode('; ');
            Notification::create(['user_id' => $userId, 'title' => count($list).' deadline(s) need action',
                'message' => $lines.(count($list) > 5 ? ' and more' : ''), 'channel' => 'in_app', 'is_read' => false, 'action_url' => '/compliance']);
        }

        return count($perUser);
    }
}
