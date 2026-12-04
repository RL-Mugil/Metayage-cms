<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The one list of case (project) statuses. "Finished" statuses end a case: no workflow stage applies, dates are not
 * re-opened by tracker edits, and cases in them are left alone by stage-list changes. Every screen and validator reads
 * these (the frontend gets them from GET /api/vocabulary). The built-in statuses are below; the firm adds its own in
 * Settings → Rules & Workflows → Statuses (stored as the system setting custom_statuses).
 */
final class CaseStatuses
{
    /** Built-in statuses a person can set, in the order shown. */
    public const SELECTABLE = ['Open', 'In Progress', 'On Hold', 'Completed', 'Closed', 'Granted', 'Refused', 'Abandoned'];

    /** Built-in statuses that end a case. */
    public const FINISHED = ['Closed', 'Completed', 'Granted', 'Refused', 'Abandoned', 'Archived'];

    /** Finished statuses where the pipeline must not be resumed without first changing the status (legal outcomes). */
    public const OUTCOME = ['Granted', 'Refused', 'Abandoned'];

    /** Colour names a status can have (the screens turn them into badge styles). */
    public const COLOUR_NAMES = ['blue', 'amber', 'orange', 'green', 'red', 'slate', 'purple'];

    /** Colours (badge) by built-in status; unknown statuses fall back to grey. */
    public const COLOURS = [
        'Open' => 'blue', 'In Progress' => 'amber', 'On Hold' => 'orange', 'Completed' => 'green', 'Closed' => 'slate',
        'Granted' => 'green', 'Refused' => 'red', 'Abandoned' => 'red', 'Archived' => 'slate',
    ];

    /** @return array<int,array{name:string,finished:bool,colour:string}> the firm's own statuses */
    public static function custom(): array
    {
        try {
            $json = DB::table('system_settings')->where('key', 'custom_statuses')->value('value');
        } catch (\Throwable $e) {
            return [];
        }
        $list = $json ? json_decode((string) $json, true) : [];

        return is_array($list) ? array_values(array_filter($list, fn ($s) => is_array($s) && ! empty($s['name']))) : [];
    }

    /** Every status a person can set: built-in, then the firm's own. @return string[] */
    public static function selectable(): array
    {
        return array_values(array_unique(array_merge(self::SELECTABLE, array_column(self::custom(), 'name'))));
    }

    /** Every status that ends a case. @return string[] */
    public static function finished(): array
    {
        $own = array_column(array_filter(self::custom(), fn ($s) => ! empty($s['finished'])), 'name');

        return array_values(array_unique(array_merge(self::FINISHED, $own)));
    }

    public static function isFinished(?string $status): bool
    {
        return in_array($status, self::finished(), true);
    }

    /** @return array<int,array{name:string,finished:bool,outcome:bool,colour:string,custom:bool}> */
    public static function all(): array
    {
        $out = array_map(fn ($s) => ['name' => $s, 'finished' => in_array($s, self::FINISHED, true), 'outcome' => in_array($s, self::OUTCOME, true),
            'colour' => self::COLOURS[$s] ?? 'slate', 'custom' => false], self::SELECTABLE);
        foreach (self::custom() as $c) {
            $out[] = ['name' => $c['name'], 'finished' => ! empty($c['finished']), 'outcome' => false, 'colour' => $c['colour'] ?? 'slate', 'custom' => true];
        }

        return $out;
    }
}
