<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sends the live alert and email copy of notifications that were held back by someone's
 * quiet hours, once the window has ended. The in-app row itself was written when it happened.
 */
class ReleaseDeferredNotifications extends Command
{
    protected $signature = 'notifications:release-deferred';

    protected $description = 'Deliver notifications held back by quiet hours';

    public function handle(): int
    {
        $released = 0;

        DB::table('ip_notifications')
            ->whereNotNull('deliver_after')
            ->where('deliver_after', '<=', now())
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$released) {
                $users = User::whereIn('id', $rows->pluck('user_id')->unique())->get(['id', 'email', 'status'])->keyBy('id');

                foreach ($rows as $row) {
                    // Claim the row first so an overlapping run cannot send it twice.
                    $claimed = DB::table('ip_notifications')->where('id', $row->id)->whereNotNull('deliver_after')
                        ->update(['deliver_after' => null, 'pending_delivery' => null]);
                    if (! $claimed) {
                        continue;
                    }

                    $pending = (string) $row->pending_delivery;
                    $meta = json_decode((string) $row->meta, true) ?: [];
                    // Skip a live alert for something already read while it was waiting.
                    if (in_array($pending, ['alert', 'both'], true) && ! $row->read_at) {
                        Notifier::alert([(int) $row->user_id], $row->type, $row->title, $row->description, $row->action_url, $meta);
                    }
                    if (in_array($pending, ['email', 'both'], true) && ($user = $users->get($row->user_id))) {
                        Notifier::emailCopy($user, $row->title, $row->description, $row->action_url);
                    }
                    $released++;
                }
            });

        $this->info("Released {$released} held notification(s).");

        return self::SUCCESS;
    }
}
