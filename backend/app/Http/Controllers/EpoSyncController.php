<?php

namespace App\Http\Controllers;

use App\Models\ExternalSyncProposal;
use App\Services\Epo\EpoSyncService;
use Illuminate\Http\Request;

class EpoSyncController extends Controller
{
    private const ROLES = ['super_admin', 'manager', 'galvanizer'];

    private function gate(Request $request)
    {
        return in_array($request->user()->role, self::ROLES, true) ? null : response()->json(['message' => 'Forbidden'], 403);
    }

    public function index(Request $request)
    {
        if ($deny = $this->gate($request)) {
            return $deny;
        }

        return response()->json(ExternalSyncProposal::with('project:id,docket_number')->where('source', 'epo_ops')->orderByRaw("status = 'pending' desc")
            ->orderByDesc('id')->limit(100)->get()->map(fn ($p) => [
                'id' => $p->id, 'docket' => $p->project?->docket_number, 'kind' => $p->kind, 'event' => $p->event_type, 'reference' => $p->reference,
                'current_date' => $p->current_date?->toDateString(), 'proposed_date' => $p->proposed_date?->toDateString(), 'status' => $p->status,
                'note' => $p->payload['reason'] ?? ($p->payload['status_text'] ?? (isset($p->payload['renewal_year']) ? 'Renewal year '.$p->payload['renewal_year'] : null)),
            ]));
    }

    public function approve(Request $request, int $id)
    {
        if ($deny = $this->gate($request)) {
            return $deny;
        }
        $p = ExternalSyncProposal::findOrFail($id);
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
        $p->update(['status' => 'rejected', 'decided_by_id' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $data['note'] ?? null]);

        return response()->json(['ok' => true]);
    }
}
