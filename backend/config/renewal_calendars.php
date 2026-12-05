<?php

/**
 * Annual renewal calendars of patent offices other than India and the US. Listed only where the office's own published rule was
 * confirmed (docs/legal-rules-audit-2026-12-04.md); every other office is docketed by hand. due = filing date + N anniversaries.
 * early_months = how early the fee may be paid; grace_months = late-payment period with surcharge (omitted where not confirmed).
 */
return [
    'EP' => ['first' => 3, 'last' => 20, 'early_months' => 3, 'grace_months' => 6, 'due_rule' => 'month_end', 'stop_at_grant' => true, 'source' => 'EPC Rule 51: from the 3rd year after filing, due the last day of the month of the filing anniversary; payable 3 months early and 6 months late with a 50% surcharge; ends with the year of the mention of grant (Art. 86(2))'],
    'CA' => ['first' => 2, 'last' => 20, 'early_months' => 0, 'grace_months' => 6, 'source' => 'CIPO: maintenance fee on each anniversary of the filing date from the 2nd, before or after grant; late fee within the later of 6 months after the due date or 2 months after a CIPO notice (Patent Rules s.154; ISED fee page). The 2-month-after-notice extension is not modelled'],
    'GB' => ['first' => 4, 'last' => 20, 'early_months' => 3, 'grace_months' => 6, 'source' => 'UK IPO: first renewal on the 4th anniversary of filing, yearly to 20 years; 6-month late period with a monthly surcharge'],
    'AU' => ['first' => 4, 'last' => 20, 'early_months' => 3, 'grace_months' => 6, 'source' => 'IP Australia: first renewal on the 4th anniversary of filing, before or after grant; 6 months to pay late'],
    'NZ' => ['first' => 4, 'last' => 20, 'early_months' => 3, 'grace_months' => 6, 'source' => 'IPONZ: on or before the 4th anniversary of filing, then yearly; 6-month grace with fines'],
    'SG' => ['first' => 4, 'last' => 20, 'early_months' => 3, 'source' => 'IPOS: annual from the 4th anniversary of filing (late-payment period not confirmed)'],
];
