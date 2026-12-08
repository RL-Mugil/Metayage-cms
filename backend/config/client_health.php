<?php

/*
 * Client health score: a staff-only guide to which clients may be drifting away or ready for more work.
 * Weights are shares of the final score; a part with no data for a client is left out and the rest rescaled.
 * This score is never shown to clients or returned by any portal endpoint.
 */
return [
    'weights' => [
        'payment' => 30,         // paid on time, nothing long overdue
        'responsiveness' => 20,  // approvals waiting on the client
        'satisfaction' => 20,    // ratings the client gave
        'engagement' => 15,      // how often the portal is used
        'volume' => 15,          // active matters
    ],
    'at_risk_below' => 50,
    'growth_at_least' => 75,
    'stale_approval_days' => 14,
    'engaged_days_full_score' => 12,   // distinct login days in 90 that count as fully engaged
    'active_matters_full_score' => 10,
];
