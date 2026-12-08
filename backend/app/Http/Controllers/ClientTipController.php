<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClientTip;
use App\Services\ClientNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Staff review queue for drafted client messages. Approving sends it through the client's own notification settings. */
class ClientTipController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['draft', 'sent', 'dismissed'], true) ? $request->query('status') : 'draft';
        $rows = ClientTip::with('client:id,company_name,legal_name,client_code')
            ->where('status', $status)->latest('id')->limit(200)->get();

        return response()->json(['data' => $rows, 'counts' => ClientTip::selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tip = ClientTip::where('status', 'draft')->findOrFail($id);
        $data = $request->validate(['title' => 'required|string|max:200', 'body' => 'required|string|max:4000']);
        $tip->update($data);

        return response()->json($tip->fresh('client:id,company_name,legal_name,client_code'));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $tip = DB::transaction(function () use ($request, $id) {
            $tip = ClientTip::where('status', 'draft')->lockForUpdate()->findOrFail($id);
            $tip->update(['status' => 'sent', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'sent_at' => now()]);
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'approve', 'subject_type' => 'ClientTip', 'subject_id' => $tip->id,
                'metadata' => ['client_id' => $tip->client_id, 'rule' => $tip->rule], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

            return $tip;
        });

        ClientNotifier::push($tip->client_id, 'deadline', $tip->title, $tip->body, '/', ['tip_id' => $tip->id, 'rule' => $tip->rule]);

        return response()->json($tip);
    }

    public function dismiss(Request $request, int $id): JsonResponse
    {
        $tip = ClientTip::where('status', 'draft')->findOrFail($id);
        $tip->update(['status' => 'dismissed', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'dismiss', 'subject_type' => 'ClientTip', 'subject_id' => $tip->id,
            'metadata' => ['client_id' => $tip->client_id], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json($tip);
    }
}
