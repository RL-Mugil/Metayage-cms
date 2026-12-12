<?php

namespace App\Http\Controllers;

use App\Models\ExternalSyncProposal;
use App\Models\Project;
use App\Services\ActionRecipients;
use App\Services\Epo\EpoApprovals;
use App\Services\Epo\EpoOpsClient;
use App\Services\Epo\EpoSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class EpoSyncController extends Controller
{
    private function managedProjectIds(Request $request)
    {
        $user = $request->user();

        return Project::query()->where('assigned_manager_id', $user->id)
            ->orWhereHas('client', fn ($c) => $c->where('account_manager_id', $user->id))->select('id');
    }

    /** System Admins and Partners (directors), plus anyone who is the client manager of at least one case. */
    private function gate(Request $request)
    {
        $allowed = in_array($request->user()->role, ActionRecipients::FIRM_WIDE_ROLES, true) || $this->managedProjectIds($request)->exists();

        return $allowed ? null : response()->json(['message' => 'Forbidden'], 403);
    }

    public function index(Request $request)
    {
        if ($deny = $this->gate($request)) {
            return $deny;
        }
        $query = in_array($request->user()->role, ActionRecipients::FIRM_WIDE_ROLES, true)
            ? ExternalSyncProposal::query()
            : ExternalSyncProposal::query()->whereIn('project_id', $this->managedProjectIds($request));

        return response()->json($query->with('project:id,docket_number')->where('source', 'epo_ops')->orderByRaw("status = 'pending' desc")
            ->orderByDesc('id')->limit(100)->get()->map(fn ($p) => [
                'id' => $p->id, 'docket' => $p->project?->docket_number, 'kind' => $p->kind, 'event' => $p->event_type, 'reference' => $p->reference,
                'current_date' => $p->current_date?->toDateString(), 'proposed_date' => $p->proposed_date?->toDateString(), 'status' => $p->status,
                'note' => $p->payload['reason'] ?? ($p->payload['status_text'] ?? (isset($p->payload['renewal_year']) ? 'Renewal year '.$p->payload['renewal_year'] : null)),
            ]));
    }

    /** "Sync now": all EP applications, or the one given. Runs after the response (about a minute for all) and reports through sync-status. */
    public function sync(Request $request)
    {
        if ($deny = $this->gate($request)) {
            return $deny;
        }
        $data = $request->validate(['application' => 'nullable|string|max:40']);
        $client = new EpoOpsClient();
        if ($reason = $client->notReadyReason()) {
            return response()->json(['message' => $reason], 422);
        }
        if (! Cache::add('epo_sync_running', now()->toIso8601String(), 600)) {
            return response()->json(['message' => 'A sync is already running.'], 409);
        }
        $only = trim((string) ($data['application'] ?? '')) ?: null;
        dispatch(function () use ($only) {
            try {
                $stats = (new EpoSyncService(new EpoOpsClient()))->run(false, $only);
                Cache::put('epo_sync_last', ['at' => now()->toIso8601String(), 'checked' => $stats['checked'], 'proposed' => $stats['proposed'], 'unmatched' => $stats['unmatched'], 'stopped' => $stats['stopped'], 'only' => $only], 86400 * 7);
            } catch (\Throwable $e) {
                Cache::put('epo_sync_last', ['at' => now()->toIso8601String(), 'error' => mb_substr($e->getMessage(), 0, 160)], 86400 * 7);
            } finally {
                Cache::forget('epo_sync_running');
            }
        })->afterResponse();

        return response()->json(['ok' => true, 'running' => true], 202);
    }

    public function syncStatus(Request $request)
    {
        if ($deny = $this->gate($request)) {
            return $deny;
        }

        return response()->json(['running' => Cache::has('epo_sync_running'), 'last' => Cache::get('epo_sync_last')]);
    }

    public function approve(Request $request, int $id)
    {
        if ($deny = $this->gate($request)) {
            return $deny;
        }
        $p = ExternalSyncProposal::findOrFail($id);
        if (! EpoApprovals::canAct($request->user(), $p)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        try {
            EpoSyncService::apply($p, $request->user()->id, $request->ip(), $request->userAgent());
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function reject(Request $request, int $id)
    {
        if ($deny = $this->gate($request)) {
            return $deny;
        }
        $data = $request->validate(['note' => 'nullable|string|max:500']);
        $p = ExternalSyncProposal::where('status', 'pending')->findOrFail($id);
        if (! EpoApprovals::canAct($request->user(), $p)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        EpoSyncService::decide($p, false, $request->user()->id, $data['note'] ?? null, $request->ip(), $request->userAgent());

        return response()->json(['ok' => true]);
    }
}
