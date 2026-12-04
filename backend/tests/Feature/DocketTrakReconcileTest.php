<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\AuditLog;
use App\Services\StageDates;
use App\Support\DocketRules;
use App\Models\DocketDeadline;
use App\Models\DocketEvent;
use App\Models\RenewalSchedule;
use App\Services\JurisdictionLifecycleService;
use App\Services\ServiceTransitionService;
use Illuminate\Support\Facades\Cache;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\ProjectStage;
use Carbon\Carbon;
use App\Services\DocketTrak\DocketReference;
use App\Services\DocketTrak\DocketTrakMatcher;
use App\Services\DocketTrak\DocketTrakMerger;
use App\Services\DocketTrak\DocketTrakReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** DocketTrak multi-file reconcile: reading, merging, matching, diffing and applying. */
class DocketTrakReconcileTest extends TestCase
{
    use RefreshDatabase;

    public function test_references_are_parsed_to_matter_number_office_and_divisional(): void
    {
        $this->assertSame(['client_code' => '940M', 'seq' => '001', 'office' => 'AU', 'divisional' => false], DocketReference::parse('940M001 AU'));
        $this->assertSame('US', DocketReference::parse('940M003US')['office']);
        $this->assertSame('UP', DocketReference::parse('940M003 UPC')['office']);
        $this->assertSame('GB', DocketReference::parse('940M003 UK')['office']);
        $this->assertSame('US', DocketReference::parse('940M001 US NAP')['office']);
        $this->assertSame('IN', DocketReference::parse('940M005 INP')['office']);
        $this->assertSame('EA', DocketReference::parse('940M004EA')['office']);
        $div = DocketReference::parse('940M002 AU DIV');
        $this->assertTrue($div['divisional']);
        $this->assertSame('AU', $div['office']);
        $legacy = DocketReference::parse('MY940002 CN');
        $this->assertSame([null, '002', 'CN'], [$legacy['client_code'], $legacy['seq'], $legacy['office']]);
        $none = DocketReference::parse('MY940003');
        $this->assertSame([null, '003', null], [$none['client_code'], $none['seq'], $none['office']]);
        $this->assertSame('KR', DocketReference::officeFromCountry('Korea - South'));
        $this->assertSame('AE', DocketReference::officeFromCountry('UAE'));
        $this->assertSame('EA', DocketReference::officeFromCountry('EAPO'));
    }

    public function test_application_numbers_and_dates_are_normalised(): void
    {
        $n = fn ($v) => DocketReference::normalizeApplicationNumber($v);
        $this->assertSame($n('3,245,556'), $n('3245556'));
        $this->assertSame($n('202280073976.4'), $n('202280073976'));
        $this->assertSame($n('EP21847781.8'), $n('21847781'));
        $this->assertSame('18707147', $n('18/707,147'));
        $this->assertSame('P202401127', $n('P2024-01127'));
        $this->assertNotSame($n('2022367964'), $n('2026205523'));
        $this->assertSame('2026-12-05', DocketReference::date('12/05/2026'));
        $this->assertSame('2027-09-23', DocketReference::date('09/23/2027'));
        $this->assertSame('2023-08-16', DocketReference::date('45154'));
        $this->assertSame('2025-01-23', DocketReference::date(45680.0));
        $this->assertNull(DocketReference::date('not a date'));
    }

    public function test_both_layouts_are_read_and_the_four_files_merge_into_one_record_each(): void
    {
        $reader = new DocketTrakReader();
        $perEvent = $reader->records(['Docketing Event Date', 'Docketing Event', 'Reference Number', 'Record Type', 'Description/Title', 'Country', 'Client', 'Status'], [
            [45154, '2nd annuity and 3rd annuity fee', '940M001 AU', 'Patent', "MODULAR\n", 'Australia', 'AGNIKUL', 'Circle B'],
            [46363, '5th Annuity due', '940M001 AU', 'Patent', 'MODULAR', 'Australia', 'AGNIKUL', 'Circle B'],
        ], 'f0');
        $this->assertCount(2, $perEvent);
        $this->assertSame(['name' => '2nd annuity and 3rd annuity fee', 'date' => '2023-08-16'], $perEvent[0]['events'][0]);
        $this->assertSame('MODULAR', $perEvent[0]['title']);

        $list = $reader->records(['Reference Number', 'Client', 'Title', 'Country', 'Application Number', 'PTO Status', 'PTO Status Date', 'Patent Number', 'Event', 'Event Date', 'Status'], [
            ['940M001 AU', 'AGNIKUL', 'MODULAR', 'Australia', '2022338306', '4th annuity fee paid, First examination report received', 46261, '',
                "First examination report desired\n5th Annuity due\nFirst examination report actual", "12/17/2026\n03/01/2027\n03/10/2027", 'Circle B'],
        ], 'f2');
        $this->assertCount(3, $list[0]['events']);
        $this->assertSame(['name' => '5th Annuity due', 'date' => '2027-03-01'], $list[0]['events'][1]);

        $next = $reader->records(['Reference Number', 'Country', 'Patent Application Number', 'Client', 'Next Event', 'Next Event Date'], [
            ['940M001 AU', 'Australia', '2022338306', 'AGNIKUL', 'First examination report desired', 46373],
        ], 'f3');

        $merged = (new DocketTrakMerger())->merge(array_merge($perEvent, $list, $next));
        $this->assertCount(1, $merged['records']);
        $rec = $merged['records'][0];
        $this->assertSame('2022338306', $rec['application_number']);
        $this->assertSame('4th annuity fee paid, First examination report received', $rec['pto_status']);
        $this->assertSame(['f0', 'f2', 'f3'], $rec['files']);
        // same (name, date) from two files counts once: "First examination report desired" 2026-12-17 appears in f2 and f3
        $names = array_map(fn ($e) => $e['name'].'@'.$e['date'], $rec['events']);
        $this->assertSame(count($names), count(array_unique($names)));
        $this->assertSame(1, count(array_filter($names, fn ($n) => str_starts_with($n, 'First examination report desired'))));
        $this->assertSame([], $merged['conflicts']);

        $clash = (new DocketTrakMerger())->merge([
            ['reference' => '940M001 AU', 'country' => 'Australia', 'application_number' => '111', 'events' => [], 'file' => 'a'],
            ['reference' => '940M001  au', 'country' => 'australia', 'application_number' => '222', 'events' => [], 'file' => 'b'],
        ]);
        $this->assertCount(1, $clash['records']);
        $this->assertCount(1, $clash['conflicts']);
    }

    public function test_an_xlsx_file_is_read_by_header_names(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ['Reference Number', 'Country', 'Client', 'Application Number', 'Event', 'Event Date'],
            ['940M001 CA', 'Canada', 'AGNIKUL', '3,245,556', '4th Maintenance fee', '03/01/2027'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dt').'.xlsx';
        (new Xlsx($book))->save($path);
        $records = (new DocketTrakReader())->readFile($path, 'x');
        @unlink($path);
        $this->assertCount(1, $records);
        $this->assertSame('3,245,556', $records[0]['application_number']);
        $this->assertSame([['name' => '4th Maintenance fee', 'date' => '2027-03-01']], $records[0]['events']);
    }

    private function agnikul(): Client
    {
        return Client::create(['client_code' => '940M', 'client_type' => 'organization', 'legal_name' => 'AGNIKUL COSMOS PRIVATE LIMITED', 'company_name' => 'AGNIKUL COSMOS PRIVATE LIMITED', 'nationality' => 'India', 'status' => 'Active']);
    }

    private function portalCase(Client $client, string $docket, string $office, string $appNo, string $service = 'CPT', array $app = []): Project
    {
        $application = PatentApplication::create(array_merge(['client_id' => $client->id, 'application_number' => $appNo, 'jurisdiction' => $office, 'legal_status' => 'Pending', 'title' => 'T', 'filing_date' => '2024-05-02'], $app));
        static $n = 0;
        $n++;

        return Project::create(['client_id' => $client->id, 'project_name' => 'T', 'project_code' => 'PRJ-2026-95'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'docket_number' => $docket, 'invention_number' => substr($docket, 4, 3),
            'project_type' => 'Patent', 'service_code' => $service, 'patent_office_code' => $office, 'status' => 'In Progress', 'application_number' => $appNo, 'patent_application_id' => $application->id]);
    }

    private function rec(string $ref, string $country, string $appNo = '', string $client = 'AGNIKUL COSMOS PRIVATE LIMITED'): array
    {
        return ['reference' => $ref, 'country' => $country, 'client' => $client, 'application_number' => $appNo, 'events' => []];
    }

    public function test_matching_by_docket_by_application_number_and_between_siblings(): void
    {
        $c = $this->agnikul();
        $au = $this->portalCase($c, '940M002AUCPT', 'AU', '2026205523');          // the parent carries the divisional's number in the portal
        $auDiv = $this->portalCase($c, '940M002AUDIV', 'AU', '2026205523', 'DIV');
        $es = $this->portalCase($c, '940M003ESCPT', 'ES', 'EP21847781.8');
        $gb = $this->portalCase($c, '940M003GBCPT', 'GB', 'EP21847781.8');
        $up = $this->portalCase($c, '940M003UPCPT', 'UP', 'EP21847781.8');
        $cn = $this->portalCase($c, '940M001CNCPT', 'CN', '202280073976');
        $in = $this->portalCase($c, '940M003INCPT', 'IN', '202041054598');
        $m = new DocketTrakMatcher();

        $parent = $m->match($this->rec('940M002 AU', 'Australia', '2022367964'));
        $this->assertSame($au->id, $parent['project']->id);
        $this->assertSame('docket', $parent['method'], 'the application number differs, so only the docket matched');
        $div = $m->match($this->rec('940M002 AU DIV', 'Australia', '2026205523'));
        $this->assertSame($auDiv->id, $div['project']->id);
        $this->assertSame('docket+application', $div['method']);

        $this->assertSame($es->id, $m->match($this->rec('940M003 ES', 'Spain', 'EP21847781.8'))['project']->id);
        $this->assertSame($gb->id, $m->match($this->rec('940M003 UK', 'United Kingdom', 'EP21847781.8'))['project']->id);
        $this->assertSame($up->id, $m->match($this->rec('940M003 UPC', 'EPO', 'EP21847781.8'))['project']->id);
        $this->assertSame($cn->id, $m->match($this->rec('940M001 CN', 'China', '202280073976.4'))['project']->id);
        $this->assertSame($in->id, $m->match($this->rec('MY940003', 'India', '202041054598'))['project']->id, 'legacy MY reference, client from the name');

        $byApp = $m->match($this->rec('ZZZ9999 IN', 'India', '202041054598'));
        $this->assertSame([$in->id, 'application'], [$byApp['project']->id, $byApp['method']]);

        $none = $m->match($this->rec('940M002 NZ DIV', 'New Zealand', '838981'));
        $this->assertSame('unmatched', $none['status']);
        $this->assertNull($none['project']);

        $this->assertSame('unmatched', $m->match($this->rec('940M001 AU', 'Australia', '', 'Nobody Ltd'))['status']);
    }

    public function test_event_names_and_pto_status_are_classified(): void
    {
        $k = fn ($n) => \App\Services\DocketTrak\DocketTrakEvents::classify($n)['kind'];
        $this->assertSame('internal_target', $k('First examination report desired'));
        $this->assertSame('deadline', $k('First examination report Actual'));
        $this->assertSame('annuity', $k('5th Annuity due'));
        $this->assertSame('annuity', $k('4th Maintenance fee'));
        $this->assertSame('rule_window', $k('3 1/2 year maintenance fee window open'));
        $this->assertSame('occurrence', $k('Notice of Allowance'));
        $this->assertSame('unmapped', $k('Something unusual'));
        $paid = fn ($t) => \App\Services\DocketTrak\DocketTrakEvents::paidThrough($t);
        $this->assertSame(20, $paid('RNF paid upto 20th Year'));
        $this->assertSame(6, $paid('1st-6th annuities paid'));
        $this->assertSame(5, $paid('5th Annuity paid'));
        $this->assertSame(3, $paid('3rd MF paid'));
        $this->assertNull($paid('Under examination'));
        $flags = fn ($t, $p = '') => \App\Services\DocketTrak\DocketTrakEvents::statusFlags($t, $p);
        $this->assertTrue($flags('Patent granted')['granted']);
        $this->assertTrue($flags('we are not handling this case')['close']);
        $this->assertFalse($flags('we are not handling this case')['granted']);
    }

    private function serial(string $date): int
    {
        return (int) \Carbon\Carbon::create(1899, 12, 30, 0, 0, 0)->diffInDays(\Carbon\Carbon::parse($date));
    }

    private function upload(array $rows): \Illuminate\Http\UploadedFile
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray(array_merge([['Reference Number', 'Country', 'Client', 'Application Number', 'PTO Status', 'PTO Status Date', 'Patent Number', 'Event', 'Event Date']], $rows));
        $path = tempnam(sys_get_temp_dir(), 'dt').'.xlsx';
        (new Xlsx($book))->save($path);

        return new \Illuminate\Http\UploadedFile($path, 'dt.xlsx', null, null, true);
    }

    public function test_preview_writes_nothing_and_apply_updates_through_portal_events_once(): void
    {
        $c = $this->agnikul();
        $in = $this->portalCase($c, '940M001INCPT', 'IN', '202041054598');
        $gb = $this->portalCase($c, '940M003GBCPT', 'GB', 'EP21847781.8', 'CPT', ['grant_date' => '2025-01-01', 'legal_status' => 'Granted']);
        foreach ([4 => '2025-12-15', 5 => '2026-12-15', 6 => '2027-12-15'] as $y => $dueOn) {
            \App\Models\RenewalSchedule::create(['patent_application_id' => $gb->patent_application_id, 'renewal_year' => $y, 'due_date' => $dueOn, 'status' => 'Unpaid']);
        }
        $due = \Carbon\Carbon::today()->addDays(60)->toDateString();
        $rows = [
            ['940M001 IN', 'India', 'AGNIKUL COSMOS PRIVATE LIMITED', '202041054598', 'Patent granted', $this->serial('2025-01-23'), '524757', 'Response to examination report Actual', $this->serial($due)],
            ['940M003 UK', 'United Kingdom', 'AGNIKUL COSMOS PRIVATE LIMITED', 'EP21847781.8', '5th Annuity paid', $this->serial('2026-11-20'), '', '', ''],
        ];
        Sanctum::actingAs(User::create(['name' => 'p', 'email' => 'p@t.test', 'password' => bcrypt('x'), 'role' => 'partner', 'status' => 'Active']));

        $before = [\App\Models\DocketEvent::count(), \App\Models\DocketDeadline::count(), \App\Models\AuditLog::count()];
        $res = $this->post('/api/projects/docket-import/reconcile/preview', ['files' => [$this->upload($rows)]], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame($before, [\App\Models\DocketEvent::count(), \App\Models\DocketDeadline::count(), \App\Models\AuditLog::count()], 'preview writes nothing');
        $kinds = collect($res->json('items'))->groupBy('docket_number')->map(fn ($g) => $g->pluck('kind')->sort()->values()->all());
        $this->assertEqualsCanonicalizing(['deadline_add', 'grant', 'patent_number'], $kinds['940M001INCPT']);
        $this->assertSame(['renewal_paid'], $kinds['940M003GBCPT']);

        $ids = collect($res->json('items'))->pluck('id')->all();
        $this->postJson('/api/projects/docket-import/reconcile/apply', ['token' => $res->json('token'), 'accepted' => $ids])->assertOk()->assertJsonCount(4, 'applied');

        $app = $in->patentApplication->fresh();
        $this->assertSame('2025-01-23', $app->grant_date->toDateString());
        $this->assertSame('524757', $app->grant_number);
        $this->assertSame('Granted', $app->legal_status);
        $this->assertTrue(\App\Models\DocketDeadline::where('project_id', $in->id)->whereDate('due_date', $due)->exists());
        $gbRows = \App\Models\RenewalSchedule::where('patent_application_id', $gb->patent_application_id)->orderBy('renewal_year')->pluck('status', 'renewal_year')->all();
        $this->assertSame(['Paid', 'Paid', 'Unpaid'], array_values($gbRows));
        $this->assertSame('2027-12-15', \App\Models\RenewalSchedule::where('patent_application_id', $gb->patent_application_id)->where('renewal_year', 6)->first()->due_date->toDateString(), 'calendar dates are not re-dated');
        $this->assertGreaterThanOrEqual(4, \App\Models\AuditLog::where('action', 'dockettrak_reconcile')->count());

        $again = $this->post('/api/projects/docket-import/reconcile/preview', ['files' => [$this->upload($rows)]], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame([], collect($again->json('items'))->pluck('kind')->all(), 'nothing left to change on a second run');
    }

    public function test_only_admin_or_partner_may_reconcile_and_the_token_belongs_to_the_previewer(): void
    {
        Sanctum::actingAs(User::create(['name' => 'a', 'email' => 'a@t.test', 'password' => bcrypt('x'), 'role' => 'associate', 'status' => 'Active']));
        $this->post('/api/projects/docket-import/reconcile/preview', ['files' => [$this->upload([])]], ['Accept' => 'application/json'])->assertStatus(403);
        $this->postJson('/api/projects/docket-import/reconcile/apply', ['token' => 'x', 'accepted' => [1]])->assertStatus(403);
    }

    public function test_us_grant_on_a_wednesday_is_left_unticked_and_examination_moves_the_generic_stage(): void
    {
        $c = $this->agnikul();
        $us = $this->portalCase($c, '940M004USCPT', 'US', '18707147', 'CPT', ['grant_date' => '2025-05-27', 'legal_status' => 'Granted']);
        $au = $this->portalCase($c, '940M001AUCPT', 'AU', '2022338306');
        foreach (['Matter Created', 'Draft Completed', 'Filed with IPO', 'Completed — Awaiting Publication'] as $i => $name) {
            ProjectStage::create(['project_id' => $au->id, 'stage_name' => $name, 'sequence_order' => $i, 'status' => $i === 0 ? 'In Progress' : 'Pending']);
        }
        $rows = [
            ['940M004 US', 'United States', 'AGNIKUL COSMOS PRIVATE LIMITED', '18707147', 'Patent granted', $this->serial('2025-05-14'), '12345678', '', ''],
            ['940M001 AU', 'Australia', 'AGNIKUL COSMOS PRIVATE LIMITED', '2022338306', 'First examination report received', '', '', 'First examination report Actual', $this->serial(Carbon::today()->addDays(40)->toDateString())],
        ];
        Sanctum::actingAs(User::create(['name' => 'p', 'email' => 'p@t.test', 'password' => bcrypt('x'), 'role' => 'super_admin', 'status' => 'Active']));
        $res = $this->post('/api/projects/docket-import/reconcile/preview', ['files' => [$this->upload($rows)]], ['Accept' => 'application/json'])->assertOk();
        $items = collect($res->json('items'));
        $this->assertNull($items->firstWhere('kind', 'grant'), '2025-05-14 is a Wednesday: not an issue date, so no grant change is offered');
        $stage = $items->firstWhere('kind', 'stage');
        $this->assertSame('Completed — Awaiting Publication', $stage['after']);
        $this->postJson('/api/projects/docket-import/reconcile/apply', ['token' => $res->json('token'), 'accepted' => [$stage['id']]])->assertOk()->assertJsonCount(1, 'applied');
        $this->assertSame('In Progress', $au->stages()->where('stage_name', 'Completed — Awaiting Publication')->first()->status);
        $this->assertSame('Completed', $au->stages()->where('stage_name', 'Filed with IPO')->first()->status);
        $this->assertSame('2025-05-27', $us->patentApplication->fresh()->grant_date->toDateString(), 'unticked change not applied');
    }

    public function test_a_divisional_record_never_matches_the_parent_and_the_parent_never_matches_a_divisional(): void
    {
        $c = $this->agnikul();
        $nz = $this->portalCase($c, '940M002NZCPT', 'NZ', '810963');
        $au = $this->portalCase($c, '940M005AUDIV', 'AU', '999', 'DIV');
        $m = new DocketTrakMatcher();
        $res = $m->match($this->rec('940M002 NZ DIV', 'New Zealand', '838981'));
        $this->assertSame('unmatched', $res['status']);
        $this->assertStringContainsString('divisional', $res['reason']);
        $this->assertSame($nz->id, $m->match($this->rec('940M002 NZ', 'New Zealand', '810963'))['project']->id);
        $this->assertSame('unmatched', $m->match($this->rec('940M005 AU', 'Australia', '999'))['status'], 'a parent record does not fold into the divisional');
    }

    public function test_a_failing_item_is_skipped_alone_and_never_undoes_the_others(): void
    {
        $c = $this->agnikul();
        $p = $this->portalCase($c, '940M001INCPT', 'IN', '202041054598', 'CPT', ['legal_status' => 'Granted']);
        $user = User::create(['name' => 'a', 'email' => 'a@t.test', 'password' => bcrypt('x'), 'role' => 'super_admin', 'status' => 'Active']);
        $items = [
            ['id' => 1, 'project_id' => $p->id, 'docket_number' => $p->docket_number, 'kind' => 'deadline_add', 'label' => 'bad', 'before' => null, 'after' => 'x', 'evidence' => '', 'default' => true, 'payload' => ['title' => 'T', 'date' => 'not a date']],
            ['id' => 2, 'project_id' => $p->id, 'docket_number' => $p->docket_number, 'kind' => 'patent_number', 'label' => 'ok', 'before' => null, 'after' => '524757', 'evidence' => '', 'default' => true, 'payload' => ['before_raw' => '']],
        ];
        Cache::put('dtreconcile:tok', ['user_id' => $user->id, 'items' => $items], 600);
        $res = app(\App\Services\DocketTrak\DocketTrakReconciler::class)->apply('tok', [1, 2], $user);
        $this->assertCount(1, $res['applied']);
        $this->assertCount(1, $res['skipped']);
        $this->assertSame('524757', $p->patentApplication->fresh()->grant_number);
    }

    private function preview(array $rows, string $role = 'super_admin')
    {
        Sanctum::actingAs(User::create(['name' => $role, 'email' => $role.'@t.test', 'password' => bcrypt('x'), 'role' => $role, 'status' => 'Active']));

        return $this->post('/api/projects/docket-import/reconcile/preview', ['files' => [$this->upload($rows)]], ['Accept' => 'application/json'])->assertOk();
    }

    public function test_a_grant_date_replaces_a_placeholder_but_never_a_verified_or_person_entered_date(): void
    {
        $c = $this->agnikul();
        $a = $this->portalCase($c, '940M001INCPT', 'IN', '202141039671', 'CPT', ['grant_date' => '2026-11-05', 'legal_status' => 'Granted']);
        $b = $this->portalCase($c, '940M002INCPT', 'IN', '202141039672', 'CPT', ['grant_date' => '2025-11-28', 'legal_status' => 'Granted']);
        $m = $this->portalCase($c, '940M003INCPT', 'IN', '202141039673', 'CPT', ['grant_date' => '2025-06-01', 'legal_status' => 'Granted']);
        DocketEvent::create(['patent_application_id' => $a->patent_application_id, 'project_id' => $a->id, 'event_type' => 'granted', 'event_date' => '2026-11-05', 'notes' => 'Auto: project status set to Granted']);
        DocketEvent::create(['patent_application_id' => $b->patent_application_id, 'project_id' => $b->id, 'event_type' => 'granted', 'event_date' => '2025-11-28', 'notes' => 'Corrected from the public patent record (EA051698)']);
        DocketEvent::create(['patent_application_id' => $m->patent_application_id, 'project_id' => $m->id, 'event_type' => 'granted', 'event_date' => '2025-06-01', 'notes' => 'Entered by the case manager']);
        $client = 'AGNIKUL COSMOS PRIVATE LIMITED';
        $res = $this->preview([
            ['940M001 IN', 'India', $client, '202141039671', 'Patent Granted', $this->serial('2025-01-23'), '', '', ''],
            ['940M002 IN', 'India', $client, '202141039672', 'Patent Granted', $this->serial('2026-10-26'), '', '', ''],
            ['940M003 IN', 'India', $client, '202141039673', 'Patent Granted', $this->serial('2025-03-01'), '', '', ''],
        ]);
        $grants = collect($res->json('items'))->where('kind', 'grant')->keyBy('docket_number');
        $this->assertTrue($grants['940M001INCPT']['default'], 'placeholder replaced');
        $this->assertFalse($grants->has('940M002INCPT'), 'verified date is never offered a change');
        $this->assertFalse($grants['940M003INCPT']['default'], 'a person-entered date is a conflict, unticked');
    }

    public function test_renewals_are_not_marked_when_the_portal_row_does_not_fit_and_the_calendar_is_rebased_when_it_does(): void
    {
        $c = $this->agnikul();
        $client = 'AGNIKUL COSMOS PRIVATE LIMITED';
        $today = Carbon::today();
        // basis conflict: the year-5 fee is not due for 300 days, so it cannot have been paid 30 days ago
        $gb = $this->portalCase($c, '940M003GBCPT', 'GB', 'EP21847781.8', 'CPT', ['filing_date' => $today->copy()->subYears(4)->addDays(300)->toDateString()]);
        RenewalSchedule::create(['patent_application_id' => $gb->patent_application_id, 'renewal_year' => 5, 'due_date' => $today->copy()->addDays(300)->toDateString(), 'status' => 'Unpaid']);
        // rebase: DocketTrak's 5th-annuity date implies a base two and a half years before the portal's filing date
        $au = $this->portalCase($c, '940M001AUCPT', 'AU', '2022338306', 'CPT', ['filing_date' => $today->copy()->subYears(2)->toDateString()]);
        $due5 = $today->copy()->addDays(150);
        RenewalSchedule::create(['patent_application_id' => $au->patent_application_id, 'renewal_year' => 4, 'due_date' => $today->copy()->addYears(2)->toDateString(), 'status' => 'Unpaid']);
        $res = $this->preview([
            ['940M003 UK', 'United Kingdom', $client, 'EP21847781.8', '5th Annuity paid', $this->serial($today->copy()->subDays(30)->toDateString()), '', '', ''],
            ['940M001 AU', 'Australia', $client, '2022338306', '4th annuity fee paid', $this->serial($today->copy()->subDays(30)->toDateString()), '', '5th Annuity due', $this->serial($due5->toDateString())],
        ]);
        $items = collect($res->json('items'));
        $this->assertSame(['annuity_basis'], $items->where('docket_number', '940M003GBCPT')->pluck('kind')->all(), 'nothing marked paid, a conflict is shown');
        $kinds = $items->where('docket_number', '940M001AUCPT')->pluck('kind')->sort()->values()->all();
        $this->assertContains('rebase', $kinds);
        $this->assertContains('renewal_paid', $kinds);
        $this->assertNotContains('deadline_add', $kinds, 'the rebased calendar carries the due date');

        $ids = $items->where('docket_number', '940M001AUCPT')->pluck('id')->all();
        $this->postJson('/api/projects/docket-import/reconcile/apply', ['token' => $res->json('token'), 'accepted' => $ids])->assertOk()->assertJsonCount(count($ids), 'applied');
        $app = $au->patentApplication->fresh();
        $this->assertSame($due5->copy()->subYears(5)->toDateString(), $app->renewal_base_date->toDateString());
        $row5 = RenewalSchedule::where('patent_application_id', $app->id)->where('renewal_year', 5)->first();
        $this->assertSame($due5->toDateString(), $row5->due_date->toDateString());
        $this->assertSame('Unpaid', $row5->status);
    }

    public function test_annuities_of_an_office_without_a_calendar_become_manual_deadlines_once(): void
    {
        $c = $this->agnikul();
        $kw = $this->portalCase($c, '940M001KWCPT', 'KW', '2024/002787');
        $due = Carbon::today()->addDays(11)->toDateString();
        $rows = [['940M001 KW', 'Kuwait', 'AGNIKUL COSMOS PRIVATE LIMITED', '2024/002787', '', '', '', '6th annuity due', $this->serial($due)]];
        $res = $this->preview($rows);
        $item = collect($res->json('items'))->firstWhere('kind', 'deadline_add');
        $this->assertTrue($item['default']);
        $this->assertSame('6th annuity due', $item['payload']['title'] ?? '6th annuity due');
        $this->postJson('/api/projects/docket-import/reconcile/apply', ['token' => $res->json('token'), 'accepted' => [$item['id']]])->assertOk()->assertJsonCount(1, 'applied');
        $this->assertTrue(DocketDeadline::where('project_id', $kw->id)->whereDate('due_date', $due)->where('title', '6th annuity due')->exists());
        $again = $this->post('/api/projects/docket-import/reconcile/preview', ['files' => [$this->upload($rows)]], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame([], collect($again->json('items'))->where('kind', 'deadline_add')->all());
    }

    public function test_every_office_has_a_lifecycle_template_and_a_granted_indian_filing_can_start_renewals(): void
    {
        foreach (['AE', 'ZA', 'DZ', 'EA', 'AU', 'ID'] as $office) {
            $this->assertNotNull(app(JurisdictionLifecycleService::class)->resolve($office, 'RNF'), $office);
            $this->assertNotNull(app(JurisdictionLifecycleService::class)->resolve($office, 'REN'), $office);
            $this->assertSame('Filed with IPO', app(JurisdictionLifecycleService::class)->resolve($office, 'CPT')->stages->sortBy('sequence_order')->values()[15]->stage_name);
        }
        $c = $this->agnikul();
        $in = $this->portalCase($c, '940M001INCPT', 'IN', '202141039671', 'CPT', ['legal_status' => 'Granted']);
        $this->assertNull(app(ServiceTransitionService::class)->assertAllowed($in->fresh('patentApplication'), 'IN', 'RNF'));
    }

    public function test_renewals_paid_for_a_foreign_office_apply_without_a_template_failure(): void
    {
        $c = $this->agnikul();
        $za = $this->portalCase($c, '940M001ZACPT', 'ZA', '2024/04032');
        $res = $this->preview([['940M001 ZA', 'South Africa', 'AGNIKUL COSMOS PRIVATE LIMITED', '2024/04032', 'Renewal fee paid upto 20th year', $this->serial('2025-03-12'), '', '', '']]);
        $item = collect($res->json('items'))->firstWhere('kind', 'renewal_paid');
        $this->assertNotNull($item);
        $out = $this->postJson('/api/projects/docket-import/reconcile/apply', ['token' => $res->json('token'), 'accepted' => [$item['id']]])->assertOk();
        $this->assertCount(1, $out->json('applied'), json_encode($out->json('skipped')));
        $this->assertTrue(DocketEvent::where('patent_application_id', $za->patent_application_id)->where('event_type', 'renewal_fee_paid')->exists());
    }

    public function test_ep_has_a_lifecycle_per_service_code_with_events_and_statuses(): void
    {
        $svc = app(JurisdictionLifecycleService::class);
        foreach (['CPT', 'NPE', 'EXR', 'FER', 'HRG', 'GRT', 'LAP', 'APL', 'POG', 'POR', 'LIM', 'TPO', 'REN', 'WTH'] as $code) {
            $t = $svc->resolve('EP', $code);
            $this->assertNotSame('*', $t->service_code, $code);
            foreach ($t->stages as $stage) {
                $this->assertContains($stage->gate_criteria['project_status'], ['Open', 'In Progress', 'On Hold', 'Completed', 'Granted', 'Abandoned'], $code.' '.$stage->stage_name);
            }
        }
        $grt = $svc->resolve('EP', 'GRT')->stages->sortBy('sequence_order')->values();
        $this->assertSame(['acceptance_received'], $grt[0]->gate_criteria['advances_on_event_types']);
        $this->assertSame(['granted'], $grt[5]->gate_criteria['advances_on_event_types']);
        foreach (['national_phase_entered', 'search_report_received', 'response_filed', 'acceptance_received', 'grant_fee_paid', 'deemed_withdrawn', 'appeal_filed', 'opposition_filed', 'opposition_decision'] as $e) {
            $this->assertArrayHasKey($e, DocketRules::EVENT_TYPES);
        }
    }

    public function test_project_status_follows_the_active_stage_and_never_reopens_a_terminal_status(): void
    {
        $c = $this->agnikul();
        $p = $this->portalCase($c, '940M001EPEXR', 'EP', 'EP21000001.1', 'EXR', ['legal_status' => 'Filed']);
        $svc = app(JurisdictionLifecycleService::class);
        $p->stages()->delete();
        $svc->apply($p, $svc->resolve('EP', 'EXR'));
        $p->update(['status' => 'Open']);
        $stages = $p->stages()->orderBy('sequence_order')->get();
        app(StageDates::class)->moveTo($p->fresh(), $stages[1], 'manual');
        $this->assertSame('In Progress', $p->fresh()->status);
        app(StageDates::class)->moveTo($p->fresh(), $stages[2], 'manual');
        $this->assertSame('On Hold', $p->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'status_auto')->where('subject_id', $p->id)->exists());
        app(StageDates::class)->completeAll($p->fresh(), 'status');
        $this->assertSame('Completed', $p->fresh()->status);
        $p->update(['status' => 'Refused']);
        app(StageDates::class)->moveTo($p->fresh(), $stages[1], 'manual');
        $this->assertSame('Refused', $p->fresh()->status, 'a terminal status is not reopened');
    }

    public function test_a_docket_event_moves_the_ep_stage_and_the_status(): void
    {
        $c = $this->agnikul();
        $p = $this->portalCase($c, '940M001EPFER', 'EP', 'EP21000002.1', 'FER', ['legal_status' => 'Filed']);
        $svc = app(JurisdictionLifecycleService::class);
        $p->stages()->delete();
        $svc->apply($p, $svc->resolve('EP', 'FER'));
        $p->update(['status' => 'Open']);
        DocketRules::recordEvent('response_filed', Carbon::today(), $p->id, $p->patent_application_id, 'test');
        $this->assertSame('Awaiting EPO', $p->stages()->where('status', 'In Progress')->value('stage_name'));
        $this->assertSame('On Hold', $p->fresh()->status);
    }
}
