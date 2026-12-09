<?php

/*
 * Capacity planning. Everything here is a plain, adjustable assumption; the forecast shows its inputs.
 */
return [
    'weeks' => 8,                        // how far ahead to look
    'default_weekly_hours' => 40,        // when a person has no weekly_capacity_hours set
    'usable_share' => 0.85,              // share of paid hours available for matter work (meetings, admin)
    'holiday_office' => 'IN',            // office_holidays rows that reduce everyone's week
    'overload_over' => 100,              // utilization % that counts as overloaded
    'overload_weeks' => 2,               // overloaded for this many of the next 4 weeks = flagged
    'team_signal_over' => 110,           // team demand above this % of capacity over 4 weeks suggests hiring or outside help
    'roles' => ['partner', 'director', 'manager', 'associate', 'paralegal', 'galvanizer'],

    // Hours of work a deadline brings, when the firm has too little history for its service code.
    'default_deadline_hours' => 6.0,
    'renewal_hours' => 0.5,
    'default_task_hours' => 2.0,         // an open task with no estimate
    'min_history_samples' => 5,          // matters needed before a service's own median effort is trusted
    // Share of a deadline's effort placed in the week before its due week (the rest falls in the due week).
    'lead_share' => 0.5,
];
