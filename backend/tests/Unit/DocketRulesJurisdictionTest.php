<?php

namespace Tests\Unit;

use App\Support\DocketRules;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/** India's grant deadlines (accumulated renewal fees, Form 27, S.25 opposition) apply to Indian grants only. */
class DocketRulesJurisdictionTest extends TestCase
{
    public function test_a_grant_at_another_office_does_not_inherit_indian_deadlines(): void
    {
        foreach (['EP', 'KR', 'GB', 'DE', 'EA'] as $office) {
            $this->assertSame([], DocketRules::deadlinesFor('granted', Carbon::parse('2025-05-27'), null, $office), $office);
        }
    }

    public function test_an_indian_grant_still_gets_them(): void
    {
        $titles = array_column(DocketRules::deadlinesFor('granted', Carbon::parse('2025-05-27'), null, 'IN'), 'title');
        $this->assertContains('Accumulated Renewal Fees Due', $titles);
        $this->assertContains('First Form 27 Statement of Working Due', $titles);
    }

    /** docket_deadlines.title and legal_basis are varchar(255): a longer rule text made the insert fail on a real grant. */
    public function test_every_generated_rule_text_fits_its_column(): void
    {
        $events = array_unique(array_merge(array_keys(DocketRules::EVENT_TYPES), ['us_patent_issued', 'us_notice_of_allowance']));
        foreach (['IN', 'US'] as $office) {
            foreach ($events as $event) {
                foreach (DocketRules::deadlinesFor($event, Carbon::parse('2025-05-27'), null, $office) as $d) {
                    $this->assertLessThanOrEqual(255, mb_strlen((string) ($d['legal_basis'] ?? '')), "$office $event: ".$d['title']);
                    $this->assertLessThanOrEqual(255, mb_strlen((string) $d['title']), "$office $event title");
                }
            }
        }
    }
}
