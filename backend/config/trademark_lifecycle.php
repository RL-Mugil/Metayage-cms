<?php

/*
 * Trademark service lifecycles (Trade Marks Act 1999 / Trade Marks Rules 2017).
 *
 * Settings for trademark cases. The stage lists themselves are workflows in
 * Settings → Rules & Workflows, not here.
 */

return [
    // Service codes whose New Case form must capture mark text (new filings).
    'filing_codes' => ['TMF', 'TMC', 'TMMD'],

    // Mark types; those flagged true need a mark representation image.
    'mark_types' => [
        'Word' => false,
        'Device' => true,
        'Composite' => true,
        'Shape' => true,
        'Colour' => true,
        'Sound' => false,
    ],

    // Stage after which a non-word mark must have its image on file.
    'image_gate_stage' => 'TM-A filed – application no. recorded',

    // [from, to, description]. No event/status gate: ServiceTransitionService checks
    // those against the patent application, which trademark cases don't have.
    'transitions' => [
        ['TMS', 'TMF', 'File the mark after a clear search.'],
        ['TMF', 'TME', 'Reply to the examination report.'],
        ['TMC', 'TME', 'Reply to the examination report.'],
        ['TME', 'TMH', 'Attend the show-cause hearing.'],
        ['TMF', 'TMOR', 'File the counter-statement to an opposition.'],
        ['TMC', 'TMOR', 'File the counter-statement to an opposition.'],
        ['TMF', 'TMG', 'Collect the registration certificate.'],
        ['TMC', 'TMG', 'Collect the registration certificate.'],
        ['TME', 'TMG', 'Collect the registration certificate.'],
        ['TMH', 'TMG', 'Collect the registration certificate.'],
        ['TMOR', 'TMG', 'Collect the registration certificate.'],
        ['TMG', 'TMRN', 'Start the 10-year renewal service.'],
        ['TMRN', 'TMRN', 'Create the next renewal service engagement.'],
    ],
];
