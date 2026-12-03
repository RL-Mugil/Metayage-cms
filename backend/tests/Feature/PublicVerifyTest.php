<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InternalDocumentSignature;
use App\Models\IssuedDocumentFile;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\IssuedFileRegistry;
use App\Support\SignaturePin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The public verify page: no login, nothing but status/company/kind/date, and a check of the actual file. */
class PublicVerifyTest extends TestCase
{
    use RefreshDatabase;

    private User $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partner = User::create(['name' => 'Zephyrine Quill', 'email' => 'zq@pv.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        SignaturePin::set($this->partner, '4321');
        Client::create(['client_code' => '977M', 'client_type' => 'organization', 'legal_name' => 'Hidden Holdings Ltd', 'company_name' => 'Hidden Holdings Ltd', 'nationality' => 'India', 'status' => 'Active']);
    }

    /** @return array{0: string, 1: ReportExport} a signed report's verification code and export */
    private function signedReport(string $file = 'csv'): array
    {
        Sanctum::actingAs($this->partner);
        $res = $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => $file, 'pin' => '4321'], ['Accept' => 'application/json'])->assertOk();
        $export = ReportExport::latest('id')->firstOrFail();
        $code = InternalDocumentSignature::where('document_type', 'report_export')->where('document_id', $export->id)->value('verification_code');
        $this->assertNotNull($code);
        $this->assertNotNull($res);
        auth()->forgetGuards();

        return [$code, $export];
    }

    public function test_the_page_needs_no_login_and_shows_only_status_company_kind_and_date(): void
    {
        [$code, $export] = $this->signedReport();
        $this->app['auth']->forgetGuards();

        $html = $this->get("/verify/{$code}")->assertOk()->assertSee('Genuine')->assertSee('Report')->assertSee('IST')->getContent();
        foreach (['Zephyrine', 'Quill', $export->report_name, 'Hidden Holdings', 'dashboard-summary', 'All data', 'Rows'] as $secret) {
            $this->assertStringNotContainsString($secret, $html, "the public page must not show: {$secret}");
        }
        $this->get("/verify/report/{$code}")->assertOk()->assertSee('Genuine');
        $this->assertStringContainsString('noindex', (string) $this->get("/verify/{$code}")->headers->get('X-Robots-Tag'));
    }

    public function test_changed_data_unknown_and_malformed_codes(): void
    {
        [$code, $export] = $this->signedReport();
        $export->update(['filters' => ['client_code' => '977M']]);       // someone edits the stored record after signing
        $this->app['auth']->forgetGuards();
        $this->get("/verify/{$code}")->assertOk()->assertSee('Not valid');

        $this->get('/verify/ZZZZZZZZZZZZZZZZ')->assertOk()->assertSee('No signed document has this code');
        $this->get('/verify/abc')->assertStatus(404);                    // too short to be a code
    }

    public function test_the_old_login_link_redirects_to_the_public_page(): void
    {
        $this->get('/reports?verify=bcis2fvmbmbnoqhqe')->assertRedirect('/verify/BCIS2FVMBMBNOQHQE');
        Sanctum::actingAs($this->partner);
        $this->actingAs($this->partner)->get('/reports?verify=BCIS2FVMBMBNOQHQE')->assertRedirect('/verify/BCIS2FVMBMBNOQHQE');
    }

    public function test_the_file_check_matches_an_issued_file_and_rejects_an_edited_one(): void
    {
        [$code] = $this->signedReport('csv');
        $csv = $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'csv', 'pin' => '4321'], ['Accept' => 'application/json']);
        // Fingerprint of the bytes of the second download (a signed re-download is recorded as well).
        $issued = IssuedDocumentFile::count();
        $this->assertGreaterThan(0, $issued);
        $hash = IssuedDocumentFile::latest('id')->value('sha256');
        $this->assertNotNull($csv);
        $this->app['auth']->forgetGuards();

        $post = fn (string $c, string $h) => $this->postJson("/verify/{$c}/file", ['sha256' => $h]);
        $post($code, $hash)->assertOk()->assertJson(['match' => true]);
        $edited = substr($hash, 0, 63).($hash[63] === 'a' ? 'b' : 'a');
        $post($code, $edited)->assertOk()->assertJson(['match' => false]);
        $post('ZZZZZZZZZZZZZZZZ', $hash)->assertOk()->assertJson(['match' => false]);      // unknown code: same answer
        $post($code, 'not-a-hash')->assertStatus(422);
    }

    public function test_an_unsigned_download_records_nothing_and_signed_ones_are_capped(): void
    {
        Sanctum::actingAs($this->partner);
        $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'csv'], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(0, IssuedDocumentFile::count());

        [$code] = $this->signedReport();
        $signature = InternalDocumentSignature::where('verification_code', $code)->firstOrFail();
        $registry = app(IssuedFileRegistry::class);
        for ($i = 0; $i < IssuedFileRegistry::KEEP + 10; $i++) {
            $registry->record($signature, 'pdf', "file-{$i}");
        }
        $this->assertLessThanOrEqual(IssuedFileRegistry::KEEP, IssuedDocumentFile::where('internal_document_signature_id', $signature->id)->count());
        $this->assertTrue($registry->matches($signature, hash('sha256', 'file-'.(IssuedFileRegistry::KEEP + 9))));
    }

    public function test_the_detailed_json_checks_are_for_staff_only(): void
    {
        [$code] = $this->signedReport();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/reports/verify/{$code}")->assertStatus(401);
        $this->getJson("/api/payslips/verify/{$code}")->assertStatus(401);
    }
}
