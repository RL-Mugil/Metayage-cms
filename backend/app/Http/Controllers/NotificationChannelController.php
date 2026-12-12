<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\NotificationDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Each person's delivery choice per kind of notification (in-app, email, both, digest, off)
 * and their quiet hours. Enforced for every notification by Notifier::push.
 */
class NotificationChannelController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $prefs = $user->notification_prefs ?? [];

        return response()->json([
            'categories' => NotificationDelivery::CATEGORIES,
            'channels' => collect(NotificationDelivery::CATEGORIES)->keys()
                ->mapWithKeys(fn ($c) => [$c => NotificationDelivery::channelFor($prefs, $c)]),
            'quiet_hours' => NotificationDelivery::quietHours($prefs),
            'timezone' => $user->timezone ?: NotificationDelivery::DEFAULT_TIMEZONE,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $rules = collect(NotificationDelivery::CATEGORIES)->keys()
            ->mapWithKeys(fn ($c) => ["channels.{$c}" => 'sometimes|in:'.implode(',', NotificationDelivery::CHANNELS)])->all();
        $data = $request->validate([
            'channels' => 'sometimes|array',
            'quiet_hours' => 'sometimes|array',
            'quiet_hours.enabled' => 'sometimes|boolean',
            'quiet_hours.start' => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'quiet_hours.end' => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ] + $rules);
        $user = $request->user();
        DB::transaction(function () use ($user, $data, $request) {
            $prefs = $user->notification_prefs ?? [];
            if (isset($data['channels'])) {
                $prefs['channels'] = array_merge($prefs['channels'] ?? [], array_intersect_key($data['channels'], NotificationDelivery::CATEGORIES));
            }
            if (isset($data['quiet_hours'])) {
                $prefs['quiet_hours'] = array_merge(NotificationDelivery::quietHours($prefs), $data['quiet_hours']);
            }
            $user->notification_prefs = $prefs;
            $user->save();
            AuditLog::create(['user_id' => $user->id, 'action' => 'update', 'subject_type' => 'NotificationChannels', 'subject_id' => $user->id,
                'metadata' => ['channels' => $prefs['channels'] ?? [], 'quiet_hours' => $prefs['quiet_hours'] ?? null],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return $this->index($request);
    }
}
