<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ExternalSyncProposal;
use App\Models\Integration;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\User;
use App\Services\Epo\EpoEventMapper;
use App\Services\Epo\EpoOpsClient;
use App\Services\Epo\EpoSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** EPO OPS: credentials via Integrations, fair-use behaviour of the client, and the review queue (nothing changes without approval). */
class EpoIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const XML = '<ops:world-patent-data xmlns:ops="http://ops.epo.org" xmlns:ex="http://www.epo.org/exchange"><ex:exchange-documents>'
        .'<ex:exchange-document country="EP" doc-number="4263358" kind="A1"><ex:bibliographic-data><ex:publication-reference><ex:document-id document-id-type="epodoc"><ex:doc-number>EP4263358</ex:doc-number><ex:date>20231025</ex:date></ex:document-id></ex:publication-reference></ex:bibliographic-data></ex:exchange-document>'
        .'<ex:exchange-document country="EP" doc-number="4263358" kind="B1"><ex:bibliographic-data><ex:publication-reference><ex:document-id document-id-type="epodoc"><ex:doc-number>EP4263358</ex:doc-number><ex:date>20250723</ex:date></ex:document-id></ex:publication-reference></ex:bibliographic-data></ex:exchange-document>'
        .'</ex:exchange-documents></ops:world-patent-data>';

    private array $waits = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->waits = [];
        EpoOpsClient::$sleeper = function (float $s) { $this->waits[] = $s; };
    }

    protected function tearDown(): void
    {
        EpoOpsClient::$sleeper = null;
        parent::tearDown();
    }

    private function user(string $role): User
    {
        return User::create(['name' => $role, 'email' => $role.'@epo.test', 'password' => bcrypt('x'), 'role' => $role, 'status' => 'Active']);
    }

    private function card(bool $on = true, array $extra = []): Integration
    {
        $i = Integration::where('slug', 'epo_ops')->firstOrFail();
        $i->config = array_merge(['consumer_key' => 'ck', 'consumer_secret' => encrypt('cs'), 'api_key' => 'x'], $extra);
        $i->connected = $on;
        $i->save();

        return $i;
    }

    private function epCase(string $number = 'EP21847781.8'): PatentApplication
    {
        $client = Client::create(['client_code' => '940M', 'client_type' => 'organization', 'legal_name' => 'Agni', 'company_name' => 'Agni', 'nationality' => 'India', 'status' => 'Active']);
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => $number, 'jurisdiction' => 'EP', 'legal_status' => 'Pending', 'title' => 'Engine', 'grant_date' => '2026-11-05']);
        Project::create(['client_id' => $client->id, 'project_name' => 'Engine', 'project_code' => 'PRJ-2026-96001', 'docket_number' => '940M003EPCPT', 'invention_number' => '003',
            'project_type' => 'Patent', 'service_code' => 'CPT', 'patent_office_code' => 'EP', 'status' => 'Filed', 'patent_application_id' => $app->id]);

        return $app;
    }

    private array $ops = [200, []];
    private string $biblioXml = self::XML;
    private string $registerXml = '';

    private function register(string $status, string $code, array $paidDates = [], string $changed = '20260101'): void
    {
        $events = '';
        foreach ($paidDates as $i => $d) {
            $events .= '<reg:dossier-event id="E'.$i.'" event-type="new"><reg:event-date><reg:date>'.$d.'</reg:date></reg:event-date><reg:event-code>EPIDOSNRFE2</reg:event-code><reg:event-text event-text-type="DESCRIPTION">New entry: Renewal fee paid</reg:event-text></reg:dossier-event>';
        }
        $this->registerXml = '<ops:world-patent-data xmlns:ops="http://ops.epo.org" xmlns:reg="http://www.epo.org/register"><ops:register-search><reg:register-documents><reg:register-document status="'.$status.'">'
            .'<reg:ep-patent-statuses><reg:ep-patent-status change-date="'.$changed.'" status-code="'.$code.'">'.$status.'</reg:ep-patent-status></reg:ep-patent-statuses><reg:events-data>'.$events.'</reg:events-data></reg:register-document></reg:register-documents></ops:register-search></ops:world-patent-data>';
    }

    /** Sets what the fake EPO answers from now on (a later call replaces an earlier one). */
    private function fakeOps(int $status = 200, array $headers = []): void
    {
        $this->ops = [$status, $headers];
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/auth/accesstoken')) {
                return Http::response(['access_token' => 'tok', 'expires_in' => 1200]);
            }

            if ($this->ops[0] !== 200) {
                return Http::response('', $this->ops[0], $this->ops[1]);
            }
            $body = str_contains($request->url(), '/register/') ? $this->registerXml : $this->biblioXml;

            return Http::response($body, 200, $this->ops[1]);
        });
    }

    public function test_the_secret_is_stored_encrypted_and_never_returned_and_only_staff_can_save(): void
    {
        Sanctum::actingAs($this->user('super_admin'));
        $this->postJson('/api/integrations/epo_ops/config', ['consumer_key' => 'KEY123', 'consumer_secret' => 'SECRET456'])->assertOk();
        $cfg = Integration::where('slug', 'epo_ops')->first()->makeVisible('config')->config;
        $this->assertSame('KEY123', $cfg['consumer_key']);
        $this->assertNotSame('SECRET456', $cfg['consumer_secret']);
        $this->assertSame('SECRET456', decrypt($cfg['consumer_secret']));
        $this->assertStringNotContainsString('SECRET456', $this->getJson('/api/integrations')->assertOk()->getContent());

        Sanctum::actingAs($this->user('associate'));
        $this->postJson('/api/integrations/epo_ops/config', ['consumer_key' => 'a', 'consumer_secret' => 'b'])->assertForbidden();
    }

    public function test_the_test_button_asks_the_epo_for_a_token(): void
    {
        $this->card();
        $this->fakeOps();
        Sanctum::actingAs($this->user('super_admin'));
        $this->postJson('/api/integrations/epo_ops/test')->assertOk()->assertJson(['ok' => true]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/auth/accesstoken') && $r->hasHeader('Authorization'));
    }

    public function test_sync_does_nothing_while_the_card_is_off_or_unconfigured(): void
    {
        $this->epCase();
        $this->card(false);
        Http::fake();
        $this->artisan('epo:sync')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(0, ExternalSyncProposal::count());
    }

    public function test_it_proposes_the_real_grant_date_and_does_not_repeat_it(): void
    {
        $app = $this->epCase();
        $this->card();
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();

        $this->assertSame(1, ExternalSyncProposal::count(), \Illuminate\Support\Facades\Artisan::output());
        $grant = ExternalSyncProposal::where('event_type', 'granted')->first();
        $this->assertSame('2025-07-23', $grant->proposed_date->toDateString());
        $this->assertSame('2026-11-05', $grant->current_date->toDateString());
        $this->assertSame('2026-11-05', $app->fresh()->grant_date->toDateString(), 'nothing changes before approval');

        Cache::flush();
        $this->artisan('epo:sync')->assertSuccessful();
        $this->assertSame(1, ExternalSyncProposal::count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->epCase();
        $this->card();
        $this->fakeOps();
        $this->artisan('epo:sync', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ExternalSyncProposal::count());
    }

    public function test_approving_applies_the_date_with_an_audit_entry_and_rejecting_does_not(): void
    {
        $app = $this->epCase();
        $this->card();
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $grant = ExternalSyncProposal::where('event_type', 'granted')->first();

        Sanctum::actingAs($this->user('super_admin'));
        $this->getJson('/api/integrations/epo/proposals')->assertOk()->assertJsonPath('0.docket', '940M003EPCPT')->assertJsonPath('0.status', 'pending');
        $this->postJson("/api/integrations/epo/proposals/{$grant->id}/approve")->assertOk();
        $this->assertSame('2025-07-23', $app->fresh()->grant_date->toDateString());
        $this->assertSame('EP4263358', $app->fresh()->grant_number);
        $this->assertSame('approved', $grant->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'PatentApplication', 'subject_id' => $app->id]);
        $this->postJson("/api/integrations/epo/proposals/{$grant->id}/approve")->assertStatus(422);
    }

    public function test_a_rejected_proposal_changes_nothing_and_is_not_proposed_again(): void
    {
        $app = $this->epCase();
        $this->card();
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $p = ExternalSyncProposal::first();
        Sanctum::actingAs($this->user('super_admin'));
        $this->postJson("/api/integrations/epo/proposals/{$p->id}/reject", ['note' => 'wrong'])->assertOk();
        $this->assertSame('rejected', $p->fresh()->status);
        $this->assertSame('2026-11-05', $app->fresh()->grant_date->toDateString());
        Cache::flush();
        $this->artisan('epo:sync')->assertSuccessful();
        $this->assertSame(1, ExternalSyncProposal::count());
    }

    private function pendingEpCase(string $filed): PatentApplication
    {
        $app = $this->epCase();
        $app->update(['grant_date' => null, 'legal_status' => 'Pending', 'filing_date' => $filed]);
        $this->biblioXml = str_replace('B1', 'A9', self::XML); // published only, no grant mention
        $this->card();

        return $app;
    }

    public function test_a_refused_application_is_proposed_as_refused_and_approval_records_it(): void
    {
        $app = $this->pendingEpCase('2022-03-10');
        $this->register('The application has been refused', '12');
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $p = ExternalSyncProposal::where('kind', 'legal_status')->first();
        $this->assertSame('refused', $p->event_type);
        $this->assertSame('Pending', $app->fresh()->legal_status, 'nothing changes before approval');

        Sanctum::actingAs($this->user('super_admin'));
        $this->postJson("/api/integrations/epo/proposals/{$p->id}/approve")->assertOk();
        $this->assertSame('Refused', $app->fresh()->legal_status);
    }

    public function test_a_live_application_proposes_nothing_and_a_withdrawn_one_is_marked_abandoned(): void
    {
        $app = $this->pendingEpCase('2022-03-10');
        $this->register('Examination is in progress', '14');
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $this->assertSame(0, ExternalSyncProposal::where('kind', 'legal_status')->count());

        Cache::flush();
        $this->register('The application is deemed to be withdrawn', '16');
        $this->artisan('epo:sync')->assertSuccessful();
        $p = ExternalSyncProposal::where('kind', 'legal_status')->firstOrFail();
        Sanctum::actingAs($this->user('super_admin'));
        $this->postJson("/api/integrations/epo/proposals/{$p->id}/approve")->assertOk();
        $this->assertSame('Abandoned', $app->fresh()->legal_status);
    }

    public function test_pending_ep_applications_get_the_ep_renewal_calendar_due_at_month_end_and_granted_ones_do_not(): void
    {
        $filed = now()->subYear()->subMonths(2)->startOfDay()->toDateString();
        $app = $this->pendingEpCase($filed);
        $this->register('Examination is in progress', '14');
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $rows = \App\Models\RenewalSchedule::where('patent_application_id', $app->id)->orderBy('renewal_year')->get();
        $this->assertSame(3, $rows->first()->renewal_year);
        $this->assertTrue($rows->first()->due_date->isSameDay($rows->first()->due_date->copy()->endOfMonth()));
        $this->assertSame(\Illuminate\Support\Carbon::parse($filed)->addYears(2)->month, $rows->first()->due_date->month, 'year 3 is due at the 2nd anniversary (Rule 51 EPC)');
        $this->assertSame(\Illuminate\Support\Carbon::parse($filed)->addYears(2)->year, $rows->first()->due_date->year);
        $this->assertNotNull($rows->first()->grace_ends_on);

        \App\Models\RenewalSchedule::query()->delete();
        $app->update(['grant_date' => '2026-01-01', 'legal_status' => 'Granted']);
        \App\Support\DocketRules::generateCalendarRenewals($app->fresh(), 'EP');
        $this->assertSame(0, \App\Models\RenewalSchedule::count(), 'EPO renewal fees end at grant');
    }

    public function test_a_renewal_fee_the_epo_shows_as_paid_is_proposed_and_approval_marks_the_row_paid(): void
    {
        $filed = now()->subYear()->subMonths(2)->startOfDay()->toDateString();
        $app = $this->pendingEpCase($filed);
        $due = \Illuminate\Support\Carbon::parse($filed)->addYears(2)->endOfMonth();
        $this->register('Examination is in progress', '14', [$due->copy()->subMonth()->format('Ymd')]);
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $p = ExternalSyncProposal::where('kind', 'renewal_paid')->firstOrFail();
        $row = \App\Models\RenewalSchedule::find($p->payload['renewal_schedule_id']);
        $this->assertSame('Unpaid', $row->status);

        Sanctum::actingAs($this->user('super_admin'));
        $this->postJson("/api/integrations/epo/proposals/{$p->id}/approve")->assertOk();
        $this->assertSame('Paid', $row->fresh()->status);
        $this->assertSame($due->copy()->subMonth()->toDateString(), $row->fresh()->paid_at->toDateString());
    }

    public function test_sync_now_is_staff_only_needs_the_card_on_and_reports_status(): void
    {
        $this->epCase();
        $this->card(false);
        Sanctum::actingAs($this->user('associate'));
        $this->postJson('/api/integrations/epo/sync')->assertForbidden();
        $this->getJson('/api/integrations/epo/sync-status')->assertForbidden();

        Sanctum::actingAs($this->user('super_admin'));
        $this->postJson('/api/integrations/epo/sync')->assertStatus(422);
        $this->card(true);
        $this->fakeOps();
        $this->postJson('/api/integrations/epo/sync', ['application' => 'EP21847781'])->assertStatus(202)->assertJson(['running' => true]);
        $this->getJson('/api/integrations/epo/sync-status')->assertOk()->assertJsonStructure(['running', 'last']);
    }

    public function test_a_needs_match_note_closes_itself_once_the_number_is_corrected(): void
    {
        $app = $this->epCase('not-a-number');
        $this->card();
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $note = ExternalSyncProposal::where('kind', 'needs_match')->firstOrFail();
        $this->assertSame('pending', $note->status);

        $app->update(['application_number' => 'EP21847781.8']);
        Cache::flush();
        $this->artisan('epo:sync')->assertSuccessful();
        $this->assertSame('resolved', $note->fresh()->status);
    }

    public function test_register_parsing_and_status_classification(): void
    {
        $this->register('The application has been refused', '12', ['20260602']);
        $r = EpoEventMapper::parseRegister($this->registerXml);
        $this->assertSame('12', $r['code']);
        $this->assertSame('2026-01-01', $r['changed']);
        $this->assertSame(['2026-06-02'], EpoEventMapper::renewalPaidDates($r['events']));
        $this->assertSame('refused', EpoEventMapper::endedStatus('The application has been refused'));
        $this->assertSame('withdrawn', EpoEventMapper::endedStatus('Application deemed to be withdrawn'));
        $this->assertNull(EpoEventMapper::endedStatus('Examination is in progress'));
        $this->assertTrue(EpoEventMapper::isGrantedStatus('No opposition filed within time limit'));
        $this->assertNull(EpoEventMapper::parseRegister('<x/>'));
    }

    public function test_only_staff_can_see_or_decide_proposals(): void
    {
        $this->epCase();
        $this->card();
        $this->fakeOps();
        $this->artisan('epo:sync')->assertSuccessful();
        $id = ExternalSyncProposal::first()->id;
        foreach (['client', 'associate'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/integrations/epo/proposals')->assertForbidden();
            $this->postJson("/api/integrations/epo/proposals/{$id}/approve")->assertForbidden();
        }
    }

    public function test_a_bare_eight_digit_number_on_a_us_case_is_not_looked_up_at_the_epo(): void
    {
        $app = $this->epCase('17526712');
        Project::query()->update(['patent_office_code' => 'US']);
        $this->card();
        Http::fake();
        $this->artisan('epo:sync')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_a_number_that_is_not_in_ep_form_is_queued_for_a_manual_match_never_linked(): void
    {
        $this->epCase('not-a-number');
        $this->card();
        Http::fake();
        $this->artisan('epo:sync')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(1, ExternalSyncProposal::where('kind', 'needs_match')->count());
    }

    public function test_calls_are_paced_and_a_403_with_retry_after_blocks_later_calls(): void
    {
        $this->card();
        $this->fakeOps();
        $client = new EpoOpsClient();
        $client->get('published-data/application/epodoc/EP1/biblio');
        $client->get('published-data/application/epodoc/EP2/biblio');
        $this->assertNotEmpty($this->waits);
        $this->assertGreaterThanOrEqual(EpoOpsClient::MIN_GAP - 0.2, max($this->waits));

        Cache::flush();
        $this->fakeOps(403, ['Retry-After' => '7200', 'X-Rejection-Reason' => 'ThrottlingControlQuota']);
        $client = new EpoOpsClient();
        $this->assertNull($client->get('published-data/application/epodoc/EP3/biblio'));
        $this->assertTrue($client->stopped());
        $this->assertNotNull(Integration::where('slug', 'epo_ops')->first()->makeVisible('config')->config['blocked_until']);

        Http::fake();
        $this->assertStringContainsString('wait', (string) (new EpoOpsClient())->notReadyReason());
        $this->artisan('epo:sync')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_a_red_throttling_state_stops_the_run_and_yellow_slows_it(): void
    {
        $this->card();
        $this->fakeOps(200, ['X-Throttling-Control' => 'busy (images=green:100, inpadoc=red:0, other=green:1000)']);
        $client = new EpoOpsClient();
        $client->get('published-data/application/epodoc/EP4/biblio');
        $this->assertTrue($client->stopped());
        $this->assertNull($client->get('published-data/application/epodoc/EP5/biblio'));

        Cache::flush();
        $this->waits = [];
        $this->fakeOps(200, ['X-Throttling-Control' => 'busy (inpadoc=yellow:20)']);
        $client = new EpoOpsClient();
        $client->get('published-data/application/epodoc/EP6/biblio');
        $client->get('published-data/application/epodoc/EP7/biblio');
        $this->assertFalse($client->stopped());
        $this->assertGreaterThan(EpoOpsClient::MIN_GAP * 1.5, max($this->waits));
    }

    public function test_weekly_usage_past_the_self_imposed_cap_stops_the_run(): void
    {
        $this->card();
        $this->fakeOps(200, ['X-RegisteredQuotaPerWeek-Used' => (string) (3 * 1024 ** 3)]);
        $client = new EpoOpsClient();
        $client->get('published-data/application/epodoc/EP8/biblio');
        $this->assertTrue($client->stopped());
    }

    public function test_number_and_kind_code_mapping(): void
    {
        $this->assertSame('EP21847781', EpoSyncService::epNumber('EP21847781.8'));
        $this->assertSame('EP21847781', EpoSyncService::epNumber('21847781.8'));
        $this->assertNull(EpoSyncService::epNumber('18/033,428'));
        $pubs = EpoEventMapper::parsePublications(self::XML);
        $this->assertSame(['A1', 'B1'], array_column($pubs, 'kind'));
        $this->assertSame('granted', EpoEventMapper::toEvent($pubs[1])['event']);
        $this->assertNull(EpoEventMapper::toEvent(['kind' => 'B9', 'number' => '1', 'date' => '2025-01-01']));
    }
}
