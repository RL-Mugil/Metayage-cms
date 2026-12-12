<?php

namespace App\Support;

use App\Jobs\SendMobilePushNotificationJob;
use App\Services\NotificationDelivery;
use Illuminate\Support\Facades\DB;

/**
 * Central writer for in-app notifications (ip_notifications).
 *
 * Every call site used to hand-build the insert array, which drifted from the
 * real table schema (stray `message`/`is_read`/`action_url` columns from the
 * legacy `notifications` table) and silently threw. Route all writes through
 * here so the shape is correct in exactly one place, and a notification failure
 * can never break the business operation that triggered it.
 */
class Notifier
{
    /** The page's filter groups: which notification `type` values belong to each (everything else is "system"). */
    public const CATEGORY_TYPES = [
        'payments' => ['payment', 'payment_received', 'payment_reminder', 'invoice', 'quote_approval', 'waiver', 'tds_chase', 'tds_chase_sent',
            'collections', 'collections_escalation', 'ledger_check', 'renewal_quote'],
        'deadlines' => ['deadline', 'renewal', 'docket_deadline', 'docket_deadline_overdue'],
        'tasks' => ['task', 'task_assigned', 'task_completed', 'task_client_done', 'document_required'],
        'messages' => ['message', 'direct_message', 'chat_mention', 'discussion', 'discussion_post', 'bulk_message'],
        'approvals' => ['approval', 'payroll_approval', 'loan_request', 'leave', 'reimbursement', 'poi_considered', 'poi_document', 'investment_declaration', 'consultation_assigned', 'feedback_request'],
    ];

    /** An "approval" about a quote, proforma, invoice or payment is a payments matter (SQL fragment for the filters). */
    public const PAYMENT_LIKE_APPROVAL = "(type = 'approval' AND (title ILIKE '%quote%' OR title ILIKE '%proforma%' OR title ILIKE '%invoice%' OR title ILIKE '%payment%'
        OR COALESCE(action_url, '') ILIKE '%pending-payments%' OR COALESCE(action_url, '') ILIKE '%financial%'))";

    /** payments | deadlines | tasks | messages | approvals | system, for one notification. */
    public static function categoryFor(?string $type, ?string $title = null, ?string $url = null): string
    {
        $type = (string) $type;
        if ($type === 'approval' && preg_match('/quote|proforma|invoice|payment/i', (string) $title) || ($type === 'approval' && preg_match('#pending-payments|financial#i', (string) $url))) {
            return 'payments';
        }
        foreach (self::CATEGORY_TYPES as $category => $types) {
            if (in_array($type, $types, true)) {
                return $category;
            }
        }

        return 'system';
    }

    /** Narrow a notifications query to one category (see CATEGORY_TYPES). */
    public static function applyCategory(\Illuminate\Database\Query\Builder $query, string $category): \Illuminate\Database\Query\Builder
    {
        if ($category === 'payments') {
            return $query->where(fn ($q) => $q->whereIn('type', self::CATEGORY_TYPES['payments'])->orWhereRaw(self::PAYMENT_LIKE_APPROVAL));
        }
        if ($category === 'approvals') {
            return $query->whereIn('type', self::CATEGORY_TYPES['approvals'])->whereRaw('NOT '.self::PAYMENT_LIKE_APPROVAL);
        }
        if ($category === 'system') {
            return $query->whereNotIn('type', array_merge(...array_values(self::CATEGORY_TYPES)));
        }

        return isset(self::CATEGORY_TYPES[$category]) ? $query->whereIn('type', self::CATEGORY_TYPES[$category]) : $query;
    }

    /**
     * @param int|array<int>|\Illuminate\Support\Collection $userIds one or many recipient user IDs
     */
    public static function push(
        $userIds,
        string $type,
        string $title,
        string $description,
        ?string $actionUrl = null,
        array $meta = []
    ): void {
        $ids = collect(is_array($userIds) || $userIds instanceof \Illuminate\Support\Collection ? $userIds : [$userIds])
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $now = now();
        $category = self::categoryFor($type, $title, $actionUrl);
        $urgent = ! empty($meta['urgent']);

        // One query for everyone's saved choices. If it fails, fall back to plain in-app delivery.
        try {
            $people = \App\Models\User::whereIn('id', $ids->map(fn ($i) => (int) $i)->all())
                ->get(['id', 'email', 'status', 'timezone', 'notification_prefs'])->keyBy('id');
        } catch (\Throwable $e) {
            report($e);
            $people = collect();
        }

        $rows = [];
        $alertNow = [];
        $emailNow = [];
        foreach ($ids as $uid) {
            $uid = (int) $uid;
            $person = $people->get($uid);
            $plan = $person
                ? NotificationDelivery::plan($person->only(['email', 'status', 'timezone', 'notification_prefs']), $category, $urgent)
                : ['read' => false, 'alert' => true, 'email' => false, 'defer_until' => null];

            $deferUntil = $plan['defer_until'];
            $pending = $deferUntil ? ($plan['alert'] && $plan['email'] ? 'both' : ($plan['email'] ? 'email' : 'alert')) : null;

            $rows[] = [
                'user_id'          => $uid,
                'type'             => $type,
                'title'            => $title,
                'description'      => $description,
                'meta'             => json_encode($meta ?: (object) []),
                'action_url'       => $actionUrl,
                'read_at'          => $plan['read'] ? $now : null,
                'created_at'       => $now,
                'updated_at'       => $now,
                'deliver_after'    => $deferUntil,
                'pending_delivery' => $pending,
            ];

            if (! $deferUntil) {
                if ($plan['alert']) {
                    $alertNow[] = $uid;
                }
                if ($plan['email'] && $person) {
                    $emailNow[] = $person;
                }
            }
        }

        try {
            DB::table('ip_notifications')->insert($rows);
        } catch (\Throwable $e) {
            // A failed notification must never bubble up and 500 the caller.
            report($e);
        }

        self::alert($alertNow, $type, $title, $description, $actionUrl, $meta);
        foreach ($emailNow as $person) {
            self::emailCopy($person, $title, $description, $actionUrl);
        }
    }

    /** Live (Reverb) and phone push for the given people. Failures never reach the caller. */
    public static function alert(array $userIds, string $type, string $title, string $description, ?string $actionUrl, array $meta = []): void
    {
        if (! $userIds) {
            return;
        }
        foreach ($userIds as $uid) {
            try {
                event(new \App\Events\NotificationBroadcast(type: $type, title: $title, body: $description, userId: (int) $uid));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        SendMobilePushNotificationJob::dispatch(array_map('intval', $userIds), $title, $description, $actionUrl, $type, $meta);
    }

    /** An email copy, sent once the surrounding transaction (if any) commits. */
    public static function emailCopy(\App\Models\User $user, string $title, string $description, ?string $actionUrl): void
    {
        if (! $user->email || $user->status !== 'Active') {
            return;
        }
        DB::afterCommit(function () use ($user, $title, $description, $actionUrl) {
            try {
                \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\NotificationCopyMail(
                    $title,
                    $description,
                    $actionUrl ? rtrim((string) config('app.url'), '/').$actionUrl : null,
                ));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Notification email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
