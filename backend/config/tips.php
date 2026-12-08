<?php

/*
 * Proactive client tips. Every tip is built from dates the docket already holds
 * (docket_deadlines and renewal_schedules) - this file never computes a legal period.
 * What counts as a "national phase" or "priority" deadline is matched on the deadline's
 * title or rule code, so a patent attorney can adjust the wording here without code changes.
 */
return [
    // Look-ahead windows in days. A deadline is reported once, in the narrowest window it falls in.
    'windows' => [30, 90],
    'renewal_windows' => [30, 90, 180],

    // Docket deadline groups: label shown to the client, and words matched in the deadline title / rule code.
    'groups' => [
        'national_phase' => [
            'label' => 'national phase entry',
            'match' => ['national phase', 'national stage'],
        ],
        'priority' => [
            'label' => 'priority-year filing',
            'match' => ['priority', 'convention'],
        ],
        'examination' => [
            'label' => 'examination report response',
            'match' => ['first examination', 'examination report', 'office action', 'fer response', 'fer reply'],
        ],
        'hearing' => [
            'label' => 'hearing',
            'match' => ['hearing'],
        ],
        'opposition' => [
            'label' => 'opposition',
            'match' => ['opposition', 'counter-statement', 'counter statement'],
        ],
        'trademark' => [
            'label' => 'trademark action',
            'match' => ['trademark', 'tm-'],
        ],
    ],

    // Do not draft the same tip again for this many days after one was drafted or sent.
    'repeat_after_days' => 45,
];
