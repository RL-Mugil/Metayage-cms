<?php

namespace App\Http\Controllers;

use App\Http\PaginationHelper;
use App\Models\AuditLog;
use App\Models\OpsIncident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Error Log screen: every problem the system collected (server errors, browser errors, server monitor), with
 * counts, so nobody has to query ops_incidents by hand. Super admin only (route middleware `can:manage-site`).
 */
class OpsIncidentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => 'nullable|in:open,resolved,all',
            'source' => 'nullable|in:app,frontend,monitor,all',
            'search' => 'nullable|string|max:100',
        ]);

        $query = OpsIncident::query()->orderByDesc('last_seen_at')->orderByDesc('id');

        $status = $request->query('status', 'open');
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        $source = $request->query('source', 'all');
        if ($source !== 'all') {
            $query->where('source', $source);
        }
        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%';
            $query->where(fn ($q) => $q->where('title', 'ilike', $term)->orWhere('technical', 'ilike', $term));
        }

        $page = PaginationHelper::paginate($query, $request, 25);
        $page['summary'] = [
            'open' => OpsIncident::where('status', 'open')->count(),
            'open_frontend' => OpsIncident::where('status', 'open')->where('source', 'frontend')->count(),
            'seen_last_24h' => OpsIncident::where('last_seen_at', '>=', now()->subDay())->count(),
            'occurrences_last_24h' => (int) OpsIncident::where('last_seen_at', '>=', now()->subDay())->sum('occurrences'),
            'resolved_last_7d' => OpsIncident::where('status', 'resolved')->where('resolved_at', '>=', now()->subDays(7))->count(),
        ];

        return response()->json($page);
    }

    /** Mark a problem as dealt with. If it happens again it opens as a new episode and is counted afresh. */
    public function resolve(Request $request, int $id): JsonResponse
    {
        $incident = DB::transaction(function () use ($request, $id) {
            $incident = OpsIncident::lockForUpdate()->findOrFail($id);
            if ($incident->status !== 'resolved') {
                $incident->update(['status' => 'resolved', 'resolved_at' => now()]);
                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'resolve',
                    'subject_type' => 'OpsIncident',
                    'subject_id' => $incident->id,
                    'metadata' => ['title' => mb_substr($incident->title, 0, 200), 'occurrences' => $incident->occurrences],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            return $incident;
        });

        return response()->json($incident->fresh());
    }
}
