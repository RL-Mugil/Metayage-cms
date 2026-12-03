<?php

/*
 * How far along a pending patent is, and how long it typically takes, shown to clients under My IP Assets.
 *
 * "ladder": the milestones of an office in order, with the percent complete once each is reached. The
 * first column is the milestone key the PatentProgressService detects; "*" is the fallback ladder.
 *
 * "typical_days": average days from filing to grant, from public sources (checked Dec 2026). Clients see them
 * labelled "typical, estimate" because real timelines vary by technology, examiner load and fast-track use.
 *   IN  ~48 months: IP India reports ~38.9 months to a final decision after the examination request on the
 *       normal track (parliamentary reply, 2025), plus the wait to request examination; older studies say ~50 months.
 *   US  ~28 months: USPTO average total pendency 27.9 months (Feb 2026, Director testimony).
 *   GB  ~48 months: UK IPO / law-firm guidance of 3-5 years filing to grant.
 *   *   ~48 months for other offices (EPO guidance is 3-8 years): no reliable single average, so a general figure.
 * Replace with the firm's own medians once enough completed cases are recorded.
 */
return [
    'ladder' => [
        'IN' => [
            'instructed'     => ['label' => 'Instructions received', 'percent' => 5],
            'filed'          => ['label' => 'Application filed', 'percent' => 30],
            'published'      => ['label' => 'Published', 'percent' => 40],
            'exam_requested' => ['label' => 'Examination requested', 'percent' => 50],
            'fer_received'   => ['label' => 'Examination report received', 'percent' => 60],
            'fer_replied'    => ['label' => 'Reply to examination report filed', 'percent' => 80],
            'hearing'        => ['label' => 'Hearing', 'percent' => 90],
            'granted'        => ['label' => 'Granted', 'percent' => 100],
        ],
        'US' => [
            'instructed'     => ['label' => 'Instructions received', 'percent' => 5],
            'filed'          => ['label' => 'Application filed', 'percent' => 30],
            'published'      => ['label' => 'Published', 'percent' => 45],
            'fer_received'   => ['label' => 'Office action received', 'percent' => 60],
            'fer_replied'    => ['label' => 'Response to office action filed', 'percent' => 80],
            'granted'        => ['label' => 'Granted', 'percent' => 100],
        ],
        '*' => [
            'instructed'     => ['label' => 'Instructions received', 'percent' => 5],
            'filed'          => ['label' => 'Application filed', 'percent' => 30],
            'published'      => ['label' => 'Published', 'percent' => 45],
            'fer_received'   => ['label' => 'Examination report received', 'percent' => 60],
            'fer_replied'    => ['label' => 'Reply filed', 'percent' => 80],
            'granted'        => ['label' => 'Granted', 'percent' => 100],
        ],
    ],

    // Service codes (projects.service_code) that mean an examination report is open / a hearing is called.
    'fer_service_codes' => ['FER', 'SER', 'TER'],
    'hearing_service_codes' => ['HRG'],

    'typical_days' => [
        'IN' => 1460,
        'US' => 850,
        'GB' => 1460,
        'UK' => 1460,
        '*'  => 1460,
    ],
];
