<?php

namespace App\Support;

/**
 * The one list of case (project) statuses. "Finished" statuses end a case: no workflow stage applies, dates are not
 * re-opened by tracker edits, and cases in them are left alone by stage-list changes. Every screen and validator reads
 * these (the frontend gets them from GET /api/vocabulary) so adding a status is a one-place change.
 */
final class CaseStatuses
{
    /** Statuses a person can set, in the order shown. */
    public const SELECTABLE = ['Open', 'In Progress', 'On Hold', 'Completed', 'Closed', 'Granted', 'Refused', 'Abandoned'];

    /** Statuses that end a case. */
    public const FINISHED = ['Closed', 'Completed', 'Granted', 'Refused', 'Abandoned', 'Archived'];

    /** Finished statuses where the pipeline must not be resumed without first changing the status (legal outcomes). */
    public const OUTCOME = ['Granted', 'Refused', 'Abandoned'];

    /** Colours (badge) by status; unknown statuses fall back to grey. */
    public const COLOURS = [
        'Open' => 'blue', 'In Progress' => 'amber', 'On Hold' => 'orange', 'Completed' => 'green', 'Closed' => 'slate',
        'Granted' => 'green', 'Refused' => 'red', 'Abandoned' => 'red', 'Archived' => 'slate',
    ];

    public static function isFinished(?string $status): bool
    {
        return in_array($status, self::FINISHED, true);
    }

    /** @return array<int,array{name:string,finished:bool,outcome:bool,colour:string}> */
    public static function all(): array
    {
        return array_map(fn ($s) => ['name' => $s, 'finished' => in_array($s, self::FINISHED, true), 'outcome' => in_array($s, self::OUTCOME, true), 'colour' => self::COLOURS[$s] ?? 'slate'], self::SELECTABLE);
    }
}
