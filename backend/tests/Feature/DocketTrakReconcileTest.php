<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Services\DocketTrak\DocketReference;
use App\Services\DocketTrak\DocketTrakMatcher;
use App\Services\DocketTrak\DocketTrakMerger;
use App\Services\DocketTrak\DocketTrakReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->assertSame('2023-08-15', DocketReference::date('45154'));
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
        $this->assertSame(['name' => '2nd annuity and 3rd annuity fee', 'date' => '2023-08-15'], $perEvent[0]['events'][0]);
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
}
