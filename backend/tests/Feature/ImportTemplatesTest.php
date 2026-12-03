<?php

namespace Tests\Feature;

use App\Http\Controllers\ProjectImportController;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientLedger;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The bulk importers: templates carry every form field, rows are checked and saved one by one, problems are reported by row. */
class ImportTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private User $partner;

    private User $manager;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partner = User::create(['name' => 'Partner', 'email' => 'p@imp.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        $this->manager = User::create(['name' => 'Maya Manager', 'email' => 'mgr@imp.test', 'password' => bcrypt('password'), 'role' => 'manager', 'status' => 'Active']);
        $this->client = Client::create(['client_code' => '996M', 'client_type' => 'organization', 'legal_name' => 'Psi Labs', 'company_name' => 'Psi Labs', 'nationality' => 'India', 'status' => 'Active']);
        Sanctum::actingAs($this->partner);
    }

    private function csv(array $headers, array $rows): UploadedFile
    {
        $lines = [implode(',', array_map(fn ($c) => '"'.$c.'"', $headers))];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(fn ($c) => '"'.$c.'"', $row));
        }

        return UploadedFile::fake()->createWithContent('import.csv', "\xEF\xBB\xBF".implode("\n", $lines));
    }

    public function test_the_projects_template_has_a_column_for_every_new_case_field(): void
    {
        $response = $this->get('/api/projects/import-template')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->streamedContent() ?: $response->getContent());
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $this->assertSame('Cases', $book->getSheetNames()[0]);                                       // the sheet to fill in comes first
        $this->assertEqualsCanonicalizing(['Cases', 'Example', 'Reference', 'Lists'], $book->getSheetNames());
        $headers = array_values(array_filter($book->getSheetByName('Cases')->rangeToArray('A1:Z1', null, true, true, false)[0]));
        $this->assertSame(array_values(ProjectImportController::COLUMNS), $headers);
        foreach (['Circle', 'Client Manager', 'Partner', 'Secondary Manager', 'Person Responsible', 'Inventors', 'Mark Text', 'Mark Type', 'Nice Classes', 'Hard Deadline', 'Notes'] as $needle) {
            $this->assertTrue(collect($headers)->contains(fn ($h) => str_contains($h, $needle)), "template is missing {$needle}");
        }
    }

    public function test_projects_import_saves_good_rows_and_reports_each_bad_one_by_row_number(): void
    {
        $h = array_values(ProjectImportController::COLUMNS);
        $blank = array_fill_keys($h, '');
        $row = fn (array $over) => array_values(array_merge($blank, $over));
        $file = $this->csv($h, [
            $row(['Invention Title' => 'Wireless pad', 'Case Type' => 'Patent – Utility', 'Patent Office Code' => 'IN', 'Service Code' => 'PRV', 'Urgency' => 'High', 'Circle (A or B)' => 'A',
                'Client Manager (name or email)' => 'mgr@imp.test', 'Filing Date (YYYY-MM-DD)' => '2026-03-15']),                       // row 2: good
            $row(['Invention Title' => 'Bad urgency', 'Patent Office Code' => 'IN', 'Service Code' => 'PRV', 'Urgency' => 'Urgent']),   // row 3
            $row(['Invention Title' => 'Bad date', 'Patent Office Code' => 'IN', 'Service Code' => 'PRV', 'Hard Deadline (YYYY-MM-DD)' => 'next friday-ish']),   // row 4
            $row(['Invention Title' => 'Unknown manager', 'Patent Office Code' => 'IN', 'Service Code' => 'PRV', 'Client Manager (name or email)' => 'nobody@nowhere.test']),   // row 5
            $row(['Invention Title' => 'No codes']),                                                                                     // row 6: blank UIN needs office + service
        ]);

        $result = $this->post('/api/projects/import', ['client_id' => $this->client->id, 'file' => $file], ['Accept' => 'application/json'])->assertOk()->json();

        $this->assertSame(1, $result['imported']);
        $this->assertSame(4, $result['skipped']);
        $this->assertCount(4, $result['errors']);
        foreach (['Row 3:' => 'Urgency', 'Row 4:' => 'Hard Deadline', 'Row 5:' => 'nobody@nowhere.test', 'Row 6:' => 'required'] as $prefix => $word) {
            $this->assertTrue(collect($result['errors'])->contains(fn ($e) => str_starts_with($e, $prefix) && str_contains($e, $word)), "{$prefix} should mention {$word}: ".json_encode($result['errors']));
        }
        $project = Project::where('client_id', $this->client->id)->sole();
        $this->assertSame('996M001INPRV', $project->docket_number);                // blank UIN: generated
        $this->assertSame('A', $project->circle);
        $this->assertSame('High', $project->urgency);
        $this->assertSame($this->manager->id, $project->assigned_manager_id);
        $this->assertSame($this->partner->id, $project->assigned_partner_id);       // blank Partner = the importer
        $this->assertDatabaseHas('audit_logs', ['action' => 'create', 'subject_type' => 'Project', 'subject_id' => $project->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bulk_import_projects', 'subject_id' => $this->client->id]);
    }

    public function test_the_old_header_still_works_and_a_repeated_title_is_flagged(): void
    {
        $file = $this->csv(['Project Name *', 'Invention Title', 'Patent Office Code', 'Service Code'], [['996M002INCPT', 'Old header case', 'IN', 'CPT'], ['', 'Same title again', 'IN', 'PRV']]);
        $this->post('/api/projects/import', ['client_id' => $this->client->id, 'file' => $file, 'skip_duplicates' => 'false'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('imported', 2);
        $this->assertTrue(Project::where('docket_number', '996M002INCPT')->exists());

        $again = $this->csv(['Invention Title', 'Patent Office Code', 'Service Code'], [['Same title again', 'IN', 'PRV']]);
        $this->post('/api/projects/import', ['client_id' => $this->client->id, 'file' => $again], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('requires_confirmation', true);        // a blank-UIN row is checked for duplicates too
    }

    public function test_a_short_csv_row_is_padded_not_dropped(): void
    {
        $file = UploadedFile::fake()->createWithContent('short.csv', "UIN / Docket (blank = auto),Invention Title,Patent Office Code,Service Code,Notes\n,Short row case,IN,PRV\n");
        $this->post('/api/projects/import', ['client_id' => $this->client->id, 'file' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('imported', 1);
    }

    public function test_the_clients_import_reads_every_form_field_seeds_the_ledger_and_reports_bad_rows(): void
    {
        $headers = ['legal_name', 'client_type', 'nationality', 'has_gstin', 'contact_email', 'bank_name', 'bank_account', 'bank_ifsc', 'accounts_person', 'circle', 'account_manager', 'communication_preference'];
        $file = $this->csv($headers, [
            ['Omega Works', 'organization', 'India', 'false', 'hello@omega.test', 'HDFC Bank', '50100123456789', 'HDFC0001234', 'Priya Nair', 'B', 'mgr@imp.test', 'email;whatsapp'],
            ['Bad Email Co', 'organization', 'India', 'false', 'not-an-email', '', '', '', '', '', '', ''],
            ['Bad Manager Co', 'organization', 'India', 'false', '', '', '', '', '', '', 'ghost@nowhere.test', ''],
        ]);

        $result = $this->post('/api/clients/import', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json();

        $this->assertSame(1, $result['imported'], 'import result: '.json_encode($result));
        $this->assertSame(2, $result['skipped']);
        $this->assertTrue(collect($result['errors'])->contains(fn ($e) => str_starts_with($e, 'Row 3:')));
        $this->assertTrue(collect($result['errors'])->contains(fn ($e) => str_starts_with($e, 'Row 4:') && str_contains($e, 'ghost@nowhere.test')));
        $client = Client::where('legal_name', 'Omega Works')->sole();
        $this->assertSame('HDFC Bank', $client->bank_name);                     // was dropped silently before
        $this->assertSame('50100123456789', $client->bank_account);
        $this->assertSame('B', $client->circle);
        $this->assertSame($this->manager->id, $client->account_manager_id);
        $this->assertSame(1, ClientLedger::where('client_id', $client->id)->where('document_type', 'Opening Balance')->count());
        $this->assertSame(1, AuditLog::where('subject_type', 'Client')->where('subject_id', $client->id)->where('action', 'create')->count());
    }

    public function test_the_dockettrak_sample_downloads_for_partners_only(): void
    {
        $this->get('/api/projects/docket-import/sample')->assertOk();
        $this->get('/api/projects/docket-import/sample?type=mapping')->assertOk();
        Sanctum::actingAs($this->manager);
        $this->getJson('/api/projects/docket-import/sample')->assertForbidden();
    }
}
