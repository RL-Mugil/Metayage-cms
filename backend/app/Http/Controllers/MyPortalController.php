<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Inventor;
use App\Models\Project;
use App\Models\User;
use App\Services\ClientPortalUsers;
use App\Support\ClientAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Self-service portal users for a client's own logins with "Manage users & designations":
 * add a colleague with a designation (ready-made or the client's own), remove one. Same rules
 * and audit trail as the firm's Client Portal page (App\Services\ClientPortalUsers).
 */
class MyPortalController extends Controller
{
    private function resolveClientOrFail(Request $request): Client|\Illuminate\Http\JsonResponse
    {
        $user = $request->user();
        if (! $user->isClientRole() || ! ClientAccess::can($user, 'manage_users')) {
            return response()->json(['message' => 'Your portal access does not include managing users.'], 403);
        }
        $client = $request->attributes->get('portal_client') ?? Client::forUser($user);
        if (! $client) {
            return response()->json(['message' => 'No client record linked to your account.'], 404);
        }

        return $client;
    }

    public function users(Request $request, ClientPortalUsers $portalUsers)
    {
        $client = $this->resolveClientOrFail($request);
        if ($client instanceof \Illuminate\Http\JsonResponse) return $client;

        return response()->json($portalUsers->list($client));
    }

    public function store(Request $request, ClientPortalUsers $portalUsers)
    {
        $client = $this->resolveClientOrFail($request);
        if ($client instanceof \Illuminate\Http\JsonResponse) return $client;

        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|max:255|unique:users,email',
            'phone'    => 'nullable|string|max:30',
            'password' => ['required', 'max:100', PasswordRule::min(8)->mixedCase()->symbols()],
            'designation_id' => 'nullable|integer',
            // Old form: a plain access level, mapped to the matching ready-made designation.
            'role'     => 'nullable|string|in:client,client_finance',
            'inventor' => 'nullable|array',
        ]);
        if (empty($validated['designation_id'])) {
            $validated['designation'] = ($validated['role'] ?? 'client') === 'client_finance' ? 'Accounts Person' : 'Other';
        }
        $designation = ClientPortalUsers::designationFor($client, $validated);
        $row = $portalUsers->add($client, $validated, $request->user(), $request->ip(), $request->userAgent());

        return response()->json(['ok' => true, 'user' => $row], 201);
    }

    /** Cases of this client's Inventor login, with the current assignment state. */
    public function inventorCases(Request $request, int $userId)
    {
        $client = $this->resolveClientOrFail($request);
        if ($client instanceof \Illuminate\Http\JsonResponse) return $client;

        $inventor = Inventor::where('client_id', $client->id)->where('user_id', $userId)->firstOrFail();
        $projects = Project::query()
            ->where('client_id', $client->id)
            ->whereNotIn('status', ['Archived', 'Completed', 'Cancelled'])
            ->orderByDesc('created_at')
            ->get(['id', 'project_code', 'docket_number', 'project_name', 'status'])
            ->map(fn (Project $project) => [
                'id' => $project->id,
                'project_code' => $project->project_code,
                'docket_number' => $project->docket_number,
                'project_name' => $project->project_name,
                'status' => $project->status,
                'assigned' => $project->inventors()->whereKey($inventor->id)->exists(),
            ])->values();

        return response()->json(['inventor' => $inventor->toSummary(), 'cases' => $projects]);
    }

    /** Add or remove this client's Inventor login from any number of its active cases. */
    public function assignInventorCases(Request $request, int $userId)
    {
        $client = $this->resolveClientOrFail($request);
        if ($client instanceof \Illuminate\Http\JsonResponse) return $client;

        $inventor = Inventor::where('client_id', $client->id)->where('user_id', $userId)->firstOrFail();
        $validated = $request->validate([
            'project_ids' => 'present|array|max:200',
            'project_ids.*' => 'integer|distinct',
        ]);
        $requestedIds = array_values(array_unique(array_map('intval', $validated['project_ids'])));

        DB::transaction(function () use ($request, $client, $inventor, $requestedIds) {
            $projects = Project::where('client_id', $client->id)
                ->whereNotIn('status', ['Archived', 'Completed', 'Cancelled'])
                ->whereIn('id', $requestedIds)
                ->get(['id']);
            $allowedIds = $projects->pluck('id')->map(fn ($id) => (int) $id)->all();

            foreach ($projects as $project) {
                $already = $project->inventors()->whereKey($inventor->id)->exists();
                if (! in_array((int) $project->id, $requestedIds, true)) continue;
                if (! $already) {
                    $nextSequence = (int) ($project->inventors()->max('sequence') ?? -1) + 1;
                    $project->inventors()->attach($inventor->id, ['sequence' => $nextSequence]);
                }
            }

            $currentlyAssigned = Project::where('client_id', $client->id)
                ->whereNotIn('status', ['Archived', 'Completed', 'Cancelled'])
                ->whereHas('inventors', fn ($query) => $query->whereKey($inventor->id))
                ->get();
            foreach ($currentlyAssigned as $project) {
                if (! in_array((int) $project->id, $allowedIds, true)) {
                    $project->inventors()->detach($inventor->id);
                }
            }

            \App\Models\AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'portal_inventor_cases_assigned',
                'subject_type' => 'Inventor',
                'subject_id' => $inventor->id,
                'metadata' => ['client_id' => $client->id, 'project_ids' => $allowedIds],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, $userId, ClientPortalUsers $portalUsers)
    {
        $client = $this->resolveClientOrFail($request);
        if ($client instanceof \Illuminate\Http\JsonResponse) return $client;

        $target = User::findOrFail($userId);
        if ($target->id === $request->user()->id || ! $target->isClientRole()) {
            return response()->json(['message' => 'You can only remove other users of your own company.'], 403);
        }
        $portalUsers->remove($client, $target, $request->user(), $request->ip());

        return response()->json(['ok' => true]);
    }
}
