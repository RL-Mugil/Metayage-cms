<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * How far a compliance item can be trusted. Used by the sync and by the Compliance page.
 *   verified   - confirmed at the patent office (EPO Register)
 *   rule       - computed from a legal rule and still in the future
 *   manual     - entered or confirmed by staff
 *   unverified - a past-due row whose payment/status was never confirmed (shown apart, never counted as Critical)
 *   invalid    - the rule cannot apply to this case (hidden)
 */
class ComplianceVerifier
{
    public const TRUSTED = ['verified', 'rule', 'manual'];

    /** @return array{0:string,1:?string} [verification, basis] */
    public static function classify(string $sourceType, ?string $office, bool $usMaintenance, CarbonInterface $deadline, ?string $ruleCode = null): array
    {
        $office = strtoupper((string) $office);
        $overdue = $deadline->lt(now()->startOfDay());

        if ($sourceType === 'project_hard_deadline') {
            return ['manual', 'Hard deadline entered on the matter'];
        }
        if ($sourceType === 'docket_deadline') {
            return $ruleCode ? ['rule', "Docket rule {$ruleCode}"] : ['manual', 'Entered by staff'];
        }
        // Renewals / annuities
        if ($office === 'US' && ! $usMaintenance) {
            return ['invalid', 'US patents have maintenance fees at 3.5, 7.5 and 11.5 years, not annual renewals'];
        }
        if ($office === 'EP') {
            return ['verified', 'EPC Rule 51, payments read from the EPO Register'];
        }
        if ($overdue) {
            return ['unverified', 'Past due, but no payment record or office confirmation'];
        }

        return ['rule', $usMaintenance ? '37 CFR 1.362 maintenance schedule' : 'Renewal rule for '.($office ?: 'this office')];
    }
}
