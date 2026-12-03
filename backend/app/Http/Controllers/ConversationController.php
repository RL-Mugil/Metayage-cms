<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\DiscussionMessage;
use App\Models\DiscussionThread;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Discussions list as one conversation list (like a chat app): the user's direct messages and the group
 * discussions they may see, each with its last message, an unread count and who it is with, newest activity first.
 * Unread counts and last messages come from two grouped queries, not one query per conversation.
 */
class ConversationController extends Controller
{
    private const MAX_THREADS = 500;

    public function index(Request $request): JsonResponse
    {
        $me = $request->user();
        $needle = mb_strtolower(trim((string) $request->query('q', '')));
        $filter = in_array($request->query('filter'), ['all', 'unread', 'groups', 'direct'], true) ? (string) $request->query('filter') : 'all';
        $perPage = max(1, min(100, (int) $request->query('per_page', 40)));
        $page = max(1, (int) $request->query('page', 1));

        $clientId = null;
        if ($me->isClientRole()) {
            $client = $request->attributes->get('portal_client') ?? Client::forUser($me);
            abort_unless($client, 403, 'No client record linked to your account.');
            $clientId = $client->id;
        }

        $dms = DiscussionThread::where('kind', 'dm')->whereHas('participants', fn ($q) => $q->where('users.id', $me->id))
            ->with('participants:id,name,role,avatar_url')->get();

        $groups = DiscussionThread::where('kind', 'thread')->orderByDesc('updated_at')->limit(self::MAX_THREADS);
        if ($clientId) {
            $groups->where('client_id', $clientId);
        } elseif ($me->seesOnlyOwnCases()) {
            // General threads are visible to all staff; case threads only on cases they created or are assigned to.
            $groups->where(fn ($q) => $q->whereNull('project_id')->orWhereHas('project', fn ($p) => $p->assignedTo($me->id)));
        }
        $groups = $groups->get();

        $threads = $dms->concat($groups);
        $ids = $threads->pluck('id');
        if ($ids->isEmpty()) {
            return response()->json(['data' => [], 'total' => 0, 'unread_total' => 0, 'per_page' => $perPage, 'current_page' => 1, 'last_page' => 1]);
        }

        $unread = DB::table('discussion_messages as m')
            ->leftJoin('discussion_message_reads as r', fn ($j) => $j->on('r.thread_id', '=', 'm.thread_id')->where('r.user_id', $me->id))
            ->whereIn('m.thread_id', $ids)->whereNull('m.deleted_at')->where('m.author_id', '!=', $me->id)
            ->whereRaw('m.id > COALESCE(r.last_read_message_id, 0)')
            ->groupBy('m.thread_id')->selectRaw('m.thread_id, COUNT(*) as n')->pluck('n', 'thread_id');

        $lastIds = DB::table('discussion_messages')->whereIn('thread_id', $ids)->whereNull('deleted_at')->groupBy('thread_id')->selectRaw('MAX(id)');
        $last = DiscussionMessage::whereIn('id', $lastIds)->with('author:id,name')->get()->keyBy('thread_id');
        // Who started each discussion (its first message): they may edit or delete it.
        $firstAuthors = DiscussionMessage::whereIn('id', DB::table('discussion_messages')->whereIn('thread_id', $ids)->whereNull('deleted_at')->groupBy('thread_id')->selectRaw('MIN(id)'))
            ->pluck('author_id', 'thread_id');

        // Client names are for firm staff only: a client sees their own space, not other labels.
        $clientNames = $clientId ? collect() : Client::whereIn('id', $groups->pluck('client_id')->filter()->unique())->pluck('company_name', 'id');

        $rows = $threads->map(function (DiscussionThread $t) use ($me, $unread, $last, $firstAuthors, $clientNames, $clientId) {
            $dm = $t->kind === 'dm';
            $other = $dm ? ($t->participants->firstWhere('id', '!=', $me->id) ?? $t->participants->first()) : null;
            $m = $last->get($t->id);

            return [
                'id' => $t->id,
                'kind' => $dm ? 'dm' : 'group',
                'title' => $dm ? ($other?->name ?? 'Direct message') : $t->title,
                'tag' => $dm ? null : ($t->tag ?? 'General'),
                'client_id' => $t->client_id,
                'client_name' => $clientId ? null : ($t->client_id ? ($clientNames[$t->client_id] ?? null) : null),
                'status' => $t->status,
                'author_id' => $firstAuthors[$t->id] ?? null,
                'user' => $other ? ['id' => $other->id, 'name' => $other->name, 'role' => $other->role, 'avatar_url' => $other->avatar_url] : null,
                'last' => $m ? [
                    'text' => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $m->content))) ?: 'Attachment', 90),
                    'author' => $m->author?->name ?? '—', 'mine' => (int) $m->author_id === (int) $me->id, 'at' => $m->created_at?->toISOString(),
                ] : null,
                'unread' => (int) ($unread[$t->id] ?? 0),
                'updated_at' => ($m?->created_at ?? $t->updated_at)?->toISOString(),
            ];
        });

        $rows = $rows->filter(function (array $r) use ($filter, $needle) {
            if ($filter === 'unread' && $r['unread'] === 0) return false;
            if ($filter === 'groups' && $r['kind'] !== 'group') return false;
            if ($filter === 'direct' && $r['kind'] !== 'dm') return false;
            if ($needle !== '') {
                $hay = mb_strtolower(implode(' ', array_filter([$r['title'], $r['tag'], $r['client_name'], $r['last']['text'] ?? null, $r['last']['author'] ?? null])));
                if (! str_contains($hay, $needle)) return false;
            }
            return true;
        })->sortByDesc('updated_at')->values();

        return response()->json([
            'data' => $rows->forPage($page, $perPage)->values(),
            'total' => $rows->count(),
            'unread_total' => (int) $unread->sum(),
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($rows->count() / $perPage)),
        ]);
    }
}
