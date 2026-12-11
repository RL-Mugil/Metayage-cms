<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalCalendar;
use App\Models\RenewalSchedule;
use App\Support\DocketRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Renewal calendars: where the count starts, whether pending applications pay, and that a Draft office generates nothing. */
class RenewalStartRulesTest extends TestCase
{
    use RefreshDatabase;

    private function app(string $office, ?string $filed, ?string $granted = null): PatentApplication
    {
        $client = Client::create(['client_code' => '940M', 'client_type' => 'organization', 'legal_name' => 'Agni', 'company_name' => 'Agni', 'nationality' => 'India', 'status' => 'Active']);
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => "{$office}123", 'jurisdiction' => $office, 'legal_status' => $granted ? 'Granted' : 'Pending',
            'title' => 'Engine', 'filing_date' => $filed, 'grant_date' => $granted]);
        Project::create(['client_id' => $client->id, 'project_name' => 'Engine', 'project_code' => 'PRJ-2026-97001', 'docket_number' => "940M003{$office}CPT", 'invention_number' => '003',
            'project_type' => 'Patent', 'service_code' => 'CPT', 'patent_office_code' => $office, 'status' => 'Filed', 'patent_application_id' => $app->id]);

        return $app;
    }

    private function years(PatentApplication $app): array
    {
        return RenewalSchedule::where('patent_application_id', $app->id)->orderBy('renewal_year')->pluck('renewal_year')->all();
    }

    public function test_a_pending_indian_application_gets_its_fees_from_the_filing_date(): void
    {
        $filed = now()->subYears(4)->subMonths(2)->startOfDay();
        $app = $this->app('IN', $filed->toDateString());

        DocketRules::generateCalendarRenewals($app->fresh(), 'IN');

        $rows = RenewalSchedule::where('patent_application_id', $app->id)->orderBy('renewal_year')->get();
        $this->assertSame(6, $rows->first()->renewal_year, 'years 3 to 5 fell due in the past and are not invented');
        $this->assertTrue($rows->first()->due_date->isSameDay($filed->copy()->addYears(5)), 'year N is due filing + (N-1) years');
        $this->assertSame(20, $rows->last()->renewal_year);
        $this->assertNotNull($rows->first()->grace_ends_on);
    }

    public function test_a_granted_indian_application_is_left_to_the_granted_schedule(): void
    {
        $app = $this->app('IN', now()->subYears(1)->toDateString(), now()->subMonth()->toDateString());

        DocketRules::generateCalendarRenewals($app->fresh(), 'IN');

        $this->assertSame([], $this->years($app));
    }

    public function test_a_draft_office_generates_nothing_until_it_is_approved(): void
    {
        $this->assertNull(RenewalCalendar::configFor('DE'), 'seeded as Draft');
        $app = $this->app('DE', now()->subMonths(6)->toDateString());
        DocketRules::generateCalendarRenewals($app->fresh(), 'DE');
        $this->assertSame([], $this->years($app));

        RenewalCalendar::where('office', 'DE')->update(['approved_at' => now()]);
        DocketRules::generateCalendarRenewals($app->fresh(), 'DE');
        $rows = RenewalSchedule::where('patent_application_id', $app->id)->orderBy('renewal_year')->get();
        $this->assertSame(3, $rows->first()->renewal_year);
        $this->assertTrue($rows->first()->due_date->isSameDay($rows->first()->due_date->copy()->endOfMonth()));
    }

    public function test_a_grant_anchored_office_waits_for_the_grant_and_counts_from_it(): void
    {
        RenewalCalendar::where('office', 'JP')->update(['approved_at' => now()]);
        $pending = $this->app('JP', now()->subYears(3)->toDateString());
        DocketRules::generateCalendarRenewals($pending->fresh(), 'JP');
        $this->assertSame([], $this->years($pending), 'JP annual fees are not payable while pending');

        $grant = now()->subMonths(2)->startOfDay();
        $pending->update(['grant_date' => $grant->toDateString(), 'legal_status' => 'Granted']);
        DocketRules::generateCalendarRenewals($pending->fresh(), 'JP');
        $first = RenewalSchedule::where('patent_application_id', $pending->id)->orderBy('renewal_year')->first();
        $this->assertSame(4, $first->renewal_year, 'years 1 to 3 are paid with the registration fee');
        $this->assertTrue($first->due_date->isSameDay($grant->copy()->addYears(3)));
    }

    public function test_the_year_range_of_an_office(): void
    {
        $this->assertSame(range(3, 20), DocketRules::renewalYearRange('IN')['years']);
        $this->assertSame([4, 8, 12], DocketRules::renewalYearRange('US')['years']);
        $this->assertNull(DocketRules::renewalYearRange('NZ'), 'NZ is back to Draft: docketed by hand');
        $this->assertNull(DocketRules::renewalYearRange('BR'));
    }

    public function test_brazil_south_africa_and_taiwan_are_seeded_as_draft_and_generate_nothing(): void
    {
        foreach (['BR', 'ZA', 'TW'] as $office) {
            $this->assertNotNull(RenewalCalendar::where('office', $office)->first(), "{$office} row exists");
            $this->assertNull(RenewalCalendar::configFor($office), "{$office} is Draft");
            $app = $this->app($office, now()->subYears(1)->toDateString(), $office === 'TW' ? now()->subMonth()->toDateString() : null);
            DocketRules::generateCalendarRenewals($app->fresh(), $office);
            $this->assertSame([], $this->years($app));
            foreach (['renewal_schedules', 'projects', 'patent_applications', 'clients'] as $table) {
                \Illuminate\Support\Facades\DB::table($table)->delete();   // hard delete: the next office reuses the same client and project codes
            }
        }
    }
}
