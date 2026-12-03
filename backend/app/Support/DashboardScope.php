<?php

namespace App\Support;

use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Which active cases a user's dashboard covers (one rule for the drill-downs, the deadline risk and the dashboard export). */
class DashboardScope
{
    /** Active cases the user may see (same rules as the dashboard's scope). */
    public static function activeProjects(User $user): Builder
    {
        $query = Project::query()->whereIn('status', ['Open', 'In Progress']);
        if ($user->isClientRole()) {
            $query->whereHas('client', fn ($q) => $q->where('portal_enabled', true)->visibleToUser($user));
        } elseif ($user->isGalvanizer()) {
            $user->applyProjectScope($query);
        } elseif ($user->seesOnlyOwnCases()) {
            $query->assignedTo($user->id);
        } elseif ($user->isInventor()) {
            $query->whereIn('id', $user->projectsAsInventor()->pluck('projects.id'));
        }

        return $query;
    }
}
