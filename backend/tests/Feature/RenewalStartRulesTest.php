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

    public function test_the_ep_year_3_fee_is_due_at_the_second_anniversary_and_payable_six_months_early(): void
    {
        $filed = now()->subYear()->subMonths(2)->startOfDay();
        $app = $this->app('EP', $filed->toDateString());

        DocketRules::generateCalendarRenewals($app->fresh(), 'EP');

        $row = RenewalSchedule::where('patent_application_id', $app->id)->orderBy('renewal_year')->first();
        $this->assertSame(3, $row->renewal_year);
        $this->assertTrue($row->due_date->isSameDay($filed->copy()->addYears(2)->endOfMonth()->startOfDay()), 'Rule 51 EPC: last day of the month of the 2nd anniversary');
        $this->assertTrue($row->window_opens_on->isSameDay($row->due_date->copy()->subMonthsNoOverflow(6)), 'year 3 may be paid 6 months early');
        $next = RenewalSchedule::where('patent_application_id', $app->id)->where('renewal_year', 4)->first();
        $this->assertTrue($next->window_opens_on->isSameDay($next->due_date->copy()->subMonthsNoOverflow(3)), 'later years 3 months early');
    }

    public function test_the_calendar_change_preview_lists_rows_that_would_move_and_flags_past_dates(): void
    {
        \Laravel\Sanctum\Sanctum::actingAs(\App\Models\User::create(['name' => 'Admin', 'email' => 'a@test.local', 'password' => bcrypt('password'), 'role' => 'super_admin', 'status' => 'Active']));
        $filed = now()->subYear()->subMonths(2)->startOfDay();
        $app = $this->app('EP', $filed->toDateString());
        // An old row dated at the 3rd anniversary, as before the fix.
        RenewalSchedule::create(['patent_application_id' => $app->id, 'renewal_year' => 3, 'due_date' => $filed->copy()->addYears(3)->endOfMonth()->toDateString(), 'status' => 'Unpaid', 'label' => 'Renewal fee (3rd year)']);
        $cal = RenewalCalendar::where('office', 'EP')->firstOrFail();

        $r = $this->getJson("/api/rules-editor/calendars/{$cal->id}/preview")->assertOk();
        $this->assertSame(1, $r->json('count'));
        $this->assertSame($filed->copy()->addYears(2)->endOfMonth()->toDateString(), $r->json('rows.0.new_due'));
        $this->assertFalse($r->json('rows.0.new_is_past'));
    }

    public function test_the_s61_3_restoration_fee_is_filled_in_settings(): void
    {
        $fees = json_decode((string) \Illuminate\Support\Facades\DB::table('system_settings')->where('key', 'renewal_late_fees')->value('value'), true);
        $this->assertEquals(4800, $fees['tier_a']['efiling']['additional_restoration']);
        $this->assertEquals(24000, $fees['tier_b']['efiling']['additional_restoration']);
        $this->assertEquals(5300, $fees['tier_a']['physical']['additional_restoration']);
        $this->assertEquals(26400, $fees['tier_b']['physical']['additional_restoration']);
    }
}
