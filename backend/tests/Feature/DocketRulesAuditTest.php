<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Support\DocketRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Rules corrected after the 2026-12-04 legal audit (docs/legal-rules-audit-2026-12-04.md). */
class DocketRulesAuditTest extends TestCase
{
    use RefreshDatabase;

    private function titles(array $rows): array
    {
        return array_column($rows, 'title');
    }

    public function test_form_27_follows_the_2024_transition(): void
    {
        $old = DocketRules::deadlinesFor('granted', Carbon::parse('2022-06-01'), null, 'IN');
        $form27 = collect($old)->firstWhere('title', 'First Form 27 Statement of Working Due');
        $this->assertSame('2026-09-30', $form27['due_date']->toDateString());
        $this->assertSame('2026-12-31', $form27['extended_due_date']->toDateString());

        $new = collect(DocketRules::deadlinesFor('granted', Carbon::parse('2024-01-15'), null, 'IN'))->firstWhere('title', 'First Form 27 Statement of Working Due');
        $this->assertSame('2027-09-30', $new['due_date']->toDateString());
    }

    public function test_indian_grant_no_longer_generates_the_opposition_window_and_us_grant_generates_nothing(): void
    {
        $titles = $this->titles(DocketRules::deadlinesFor('granted', Carbon::parse('2025-05-27'), null, 'IN'));
        $this->assertNotContains('Post-Grant Opposition Window Closes', $titles);
        $this->assertSame([], DocketRules::deadlinesFor('granted', Carbon::parse('2025-05-27'), null, 'US'));
        $this->assertSame([], DocketRules::deadlinesFor('application_filed', Carbon::parse('2025-05-27'), null, 'US'));
    }

    public function test_request_for_examination_after_publication_keeps_the_48_month_period_for_old_filings(): void
    {
        $old = new PatentApplication(['filing_date' => '2023-01-10']);
        $new = new PatentApplication(['filing_date' => '2024-06-10']);
        $oldDue = DocketRules::deadlinesFor('published', Carbon::parse('2024-07-10'), $old, 'IN')[0]['due_date'];
        $newDue = DocketRules::deadlinesFor('published', Carbon::parse('2025-12-10'), $new, 'IN')[0]['due_date'];
        $this->assertSame('2027-01-10', $oldDue->toDateString());
        $this->assertSame('2027-01-10', $newDue->toDateString());
    }

    public function test_us_missing_parts_never_runs_past_six_months_and_review_petition_has_its_form_4_month(): void
    {
        $mp = DocketRules::deadlinesFor('us_missing_parts', Carbon::parse('2026-01-15'), null, 'US')[0];
        $this->assertSame('2026-07-15', $mp['extended_due_date']->toDateString());
        $rp = collect(DocketRules::deadlinesFor('refused', Carbon::parse('2026-01-15'), null, 'IN'))->firstWhere('title', 'Review Petition Due');
        $this->assertSame('2026-03-15', $rp['extended_due_date']->toDateString());
    }

    public function test_month_arithmetic_does_not_overflow(): void
    {
        $fer = DocketRules::deadlinesFor('fer_received', Carbon::parse('2026-08-31'), null, 'IN')[0];
        $this->assertSame('2027-02-28', $fer['due_date']->toDateString());
    }

    public function test_other_offices_get_their_own_renewal_calendar_and_unlisted_offices_get_none(): void
    {
        $client = Client::create(['client_code' => '999M', 'client_type' => 'organization', 'legal_name' => 'X', 'company_name' => 'X', 'nationality' => 'India', 'status' => 'Active']);
        $filing = now()->subYears(5)->subDays(10)->toDateString();
        $gb = PatentApplication::create(['client_id' => $client->id, 'application_number' => 'GB2100001', 'jurisdiction' => 'GB', 'legal_status' => 'Granted', 'title' => 'T', 'filing_date' => $filing]);
        $za = PatentApplication::create(['client_id' => $client->id, 'application_number' => 'ZA2100001', 'jurisdiction' => 'ZA', 'legal_status' => 'Granted', 'title' => 'T', 'filing_date' => $filing]);

        DocketRules::generateRenewalSchedule($gb, now(), 'GB');
        DocketRules::generateRenewalSchedule($za, now(), 'ZA');

        $rows = RenewalSchedule::where('patent_application_id', $gb->id)->orderBy('renewal_year')->get();
        $this->assertSame(6, $rows->first()->renewal_year); // 4th and 5th anniversaries are already behind us: history is not invented
        $this->assertSame(20, $rows->last()->renewal_year);
        $this->assertTrue($rows->every(fn ($r) => $r->due_date->gte(now()->startOfDay())));
        $this->assertNotNull($rows->first()->grace_ends_on);
        $this->assertSame(0, RenewalSchedule::where('patent_application_id', $za->id)->count());
    }

    public function test_a_pending_canadian_application_is_tracked_from_the_second_anniversary_and_the_daily_command_creates_missing_rows(): void
    {
        $client = Client::create(['client_code' => '941M', 'client_type' => 'organization', 'legal_name' => 'Ca Co', 'company_name' => 'Ca Co', 'nationality' => 'India', 'status' => 'Active']);
        $filing = now()->subMonths(10)->startOfDay();
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => 'CA3100001', 'jurisdiction' => 'CA', 'legal_status' => 'Pending', 'title' => 'T', 'filing_date' => $filing]);
        Project::create(['client_id' => $client->id, 'project_name' => 'T', 'project_code' => 'PRJ-2026-97001', 'docket_number' => '941M001CANPV', 'invention_number' => '001',
            'project_type' => 'Patent', 'service_code' => 'NPV', 'patent_office_code' => 'CA', 'status' => 'In Progress', 'patent_application_id' => $app->id]);

        $this->artisan('renewals:sync-calendars', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, RenewalSchedule::count());

        $this->artisan('renewals:sync-calendars')->assertSuccessful();
        $first = RenewalSchedule::where('patent_application_id', $app->id)->orderBy('renewal_year')->first();
        $this->assertSame(2, $first->renewal_year);
        $this->assertSame($filing->copy()->addYears(2)->toDateString(), $first->due_date->toDateString());
        $this->assertSame($filing->copy()->addYears(2)->addMonths(6)->toDateString(), $first->grace_ends_on->toDateString());

        $this->artisan('renewals:sync-calendars')->assertSuccessful();
        $this->assertSame(19, RenewalSchedule::where('patent_application_id', $app->id)->count(), 'running again adds nothing');
    }
}
