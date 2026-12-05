<?php

namespace App\Services\Epo;

use App\Models\ExternalSyncProposal;
use App\Models\Project;
use App\Models\User;
use App\Services\ActionRecipients;
use Illuminate\Database\Eloquent\Builder;

/** EPO register changes shown in Approvals: System Admins and Partners see all, a client manager sees their own cases. */
class EpoApprovals
{
    public static function query(User $user): Builder
    {
        $q = ExternalSyncProposal::query()->where('source', 'epo_ops')->where('kind', '!=', 'needs_match');
        if (in_array($user->role, ActionRecipients::FIRM_WIDE_ROLES, true)) {
            return $q;
        }

        return $q->whereIn('project_id', Project::query()->where('assigned_manager_id', $user->id)
            ->orWhereHas('client', fn ($c) => $c->where('account_manager_id', $user->id))->select('id'));
    }

    public static function canAct(User $user, ExternalSyncProposal $p): bool
    {
        return ActionRecipients::canActOn($user, $p->project()->with('client')->first());
    }

    public static function describe(ExternalSyncProposal $p): string
    {
        $date = $p->proposed_date?->format('d M Y');
        $old = $p->current_date?->format('d M Y');

        return match ($p->kind) {
            'event' => ucfirst((string) $p->event_type).' on '.$date.($old ? " (portal shows {$old})" : ' (portal has no date)'),
            'legal_status' => 'EPO register: application '.($p->event_type === 'refused' ? 'refused' : 'withdrawn').' on '.$date,
            'renewal_paid' => 'Renewal fee year '.($p->payload['renewal_year'] ?? '?').' paid on '.$date,
            default => (string) $p->kind,
        };
    }

    /** @return array<string,mixed> */
    public static function row(ExternalSyncProposal $p, User $user): array
    {
        $docket = $p->project?->docket_number ?? 'Case';

        return [
            'id' => $p->id, 'type' => 'EpoSync', 'kind' => $p->kind, 'requester' => 'EPO register', 'title' => "{$docket}: ".self::describe($p),
            'description' => "{$docket}: ".self::describe($p).' ('.$p->reference.')', 'amount' => null, 'from_date' => null, 'to_date' => null,
            'submitted' => $p->created_at?->toDateString(), 'status' => $p->status === 'approved' ? 'approved' : ($p->status === 'rejected' ? 'rejected' : 'pending'),
            'urgency' => $p->event_type === 'granted' ? 'High' : 'Normal', 'can_resolve' => $p->status === 'pending' && self::canAct($user, $p),
            'can_manage' => false, 'created_at' => $p->created_at, 'project' => $p->project ? ['id' => $p->project->id, 'docket_number' => $p->project->docket_number] : null,
        ];
    }
}
