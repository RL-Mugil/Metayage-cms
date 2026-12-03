<?php

namespace App\Services;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;

/** Who must act on a case: System Admins, Partners (directors) and the case's client manager. */
class ActionRecipients
{
    public const FIRM_WIDE_ROLES = ['super_admin', 'partner'];

    /** @return Collection<int, User> */
    public static function forProject(?Project $project): Collection
    {
        $ids = User::withoutGlobalScopes()->whereIn('role', self::FIRM_WIDE_ROLES)->where('status', 'Active')->pluck('id');
        if ($project) {
            $manager = array_filter([$project->assigned_manager_id, $project->client?->account_manager_id]);
            $ids = $ids->merge(User::withoutGlobalScopes()->whereIn('id', $manager)->where('status', 'Active')->pluck('id'));
        }

        return User::withoutGlobalScopes()->whereIn('id', $ids->unique()->all())->get();
    }

    /** True when the user is a System Admin / Partner, or is the case's client manager. */
    public static function canActOn(User $user, ?Project $project): bool
    {
        if (in_array($user->role, self::FIRM_WIDE_ROLES, true)) {
            return true;
        }

        return $project && ($project->assigned_manager_id === $user->id || $project->client?->account_manager_id === $user->id);
    }
}
