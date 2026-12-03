<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\PaginationHelper;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $base = fn () => DB::table('ip_notifications')->where('user_id', $request->user()->id);
        $portalClientIds = $request->user()->isClientRole()
            ? \App\Models\Client::query()->visibleToUser($request->user())->pluck('id')->all()
            : [];
        $scopePortalPayments = function ($query) use ($request, $portalClientIds) {
            if (! $request->user()->isClientRole()) {
                return $query;
            }

            // Payment/invoice notifications carry the originating client_id in meta. Keep a
            // defensive scope here as well as in ClientNotifier so old or malformed rows can
            // never expose another client's payment activity.
            return $query->where(function ($q) use ($portalClientIds) {
                    $q->whereNotIn('type', ['payment', 'payment_received', 'invoice', 'approval', 'quote_approval', 'payment_reminder', 'renewal_quote'])
                    ->orWhere(function ($payment) use ($portalClientIds) {
                        $payment->whereIn('type', ['payment', 'payment_received', 'invoice', 'approval', 'quote_approval', 'payment_reminder', 'renewal_quote'])
                            ->whereIn(DB::raw("meta->>'client_id'"), array_map('strval', $portalClientIds ?: [-1]));
                    });
            });
        };
        $category = (string) $request->query('category', '');
        $query = $base()->orderByDesc('created_at')->orderByDesc('id');
        $scopePortalPayments($query);
        if ($category !== '' && $category !== 'all') {
            \App\Support\Notifier::applyCategory($query, $category);
        }
        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }

        $perPage = (int) $request->query('per_page', 25);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min($perPage, 500));

        // The tab badges: how many in each group, and how many are unread overall.
        $scopedBase = fn () => $scopePortalPayments($base());
        $counts = ['all' => $scopedBase()->count(), 'unread' => $scopedBase()->whereNull('read_at')->count()];
        foreach (['payments', 'deadlines', 'tasks', 'messages', 'approvals', 'system'] as $cat) {
            $counts[$cat] = \App\Support\Notifier::applyCategory($scopedBase(), $cat)->count();
        }

        $total = (clone $query)->count();
        $items = $query->forPage($page, $perPage)->get()
            ->map(fn($n) => [
                'id'          => $n->id,
                'type'        => $n->type,
                'category'    => \App\Support\Notifier::categoryFor($n->type, $n->title, $n->action_url ?? null),
                'title'       => $n->title,
                'description' => $n->description,
                'meta'        => json_decode($n->meta ?? '{}', true),
                'action_url'  => $n->action_url ?? null,
                'read'        => (bool) $n->read_at,
                'created_at'  => $n->created_at,
            ]);

        $hasMore = ($page * $perPage) < $total;
        return response()->json([
            'data' => $items,
            'total' => $total,
            'counts' => $counts,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'has_more' => $hasMore,
        ]);
    }

    public function unreadCount(Request $request)
    {
        $query = DB::table('ip_notifications')->where('user_id', $request->user()->id);
        if ($request->user()->isClientRole()) {
            $ids = \App\Models\Client::query()->visibleToUser($request->user())->pluck('id')->all();
            $query->where(function ($q) use ($ids) {
                $q->whereNotIn('type', ['payment', 'payment_received', 'invoice', 'approval', 'quote_approval', 'payment_reminder', 'renewal_quote'])
                    ->orWhere(function ($payment) use ($ids) {
                        $payment->whereIn('type', ['payment', 'payment_received', 'invoice', 'approval', 'quote_approval', 'payment_reminder', 'renewal_quote'])
                            ->whereIn(DB::raw("meta->>'client_id'"), array_map('strval', $ids ?: [-1]));
                    });
            });
        }
        $count = $query
            ->whereNull('read_at')
            ->count();

        return response()->json(['count' => $count]);
    }

    public function markAllRead(Request $request)
    {
        DB::table('ip_notifications')
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function markRead(Request $request, $id)
    {
        DB::table('ip_notifications')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function dismiss(Request $request, $id)
    {
        DB::table('ip_notifications')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['ok' => true]);
    }
}
