<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Which service codes each box of the Patent Lifecycle diagram counts. Kept on the server so every user sees the same
 * assignment (it used to be saved in each person's browser). Anyone signed in can read; super admin and partner change it.
 */
class LifecycleNodeCodesController extends Controller
{
    private const KEY = 'lifecycle_node_codes';

    public function show(): JsonResponse
    {
        $json = DB::table('system_settings')->where('key', self::KEY)->value('value');
        $map = $json ? json_decode((string) $json, true) : [];

        return response()->json(['codes' => is_array($map) ? $map : (object) []]);
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('approve-deadline-rules');
        $v = $request->validate([
            'codes' => ['present', 'array', 'max:200'],
            'codes.*' => ['array', 'max:60'],
            'codes.*.*' => ['string', 'min:2', 'max:5'],
        ]);
        $codes = [];
        foreach ($v['codes'] as $node => $list) {
            abort_unless(preg_match('/^[A-Za-z0-9_-]{1,40}$/', (string) $node) === 1, 422, 'Invalid box name.');
            $codes[$node] = array_values(array_unique(array_map('strtoupper', $list)));
        }
        DB::transaction(function () use ($codes, $request) {
            DB::table('system_settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($codes === [] ? new \stdClass : $codes), 'updated_at' => now()]);
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'lifecycle_node_codes_changed', 'subject_type' => 'Settings', 'subject_id' => 0,
                'metadata' => ['boxes' => array_keys($codes)], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json(['codes' => $codes === [] ? (object) [] : $codes]);
    }
}
