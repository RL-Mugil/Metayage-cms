<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InternalDocumentSignature;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\ReportExport;
use App\Models\User;
use App\Support\SignaturePin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The dashboard as a signed or draft report (PDF, Excel, CSV), for staff and for a client about their own client only. */
class DashboardReportTest extends TestCase
{
    use RefreshDatabase;

    private User $partner;

    private User $clientAdmin;

    private User $clientUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partner = User::create(['name' => 'Partner', 'email' => 'p@dr.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        $this->clientAdmin = User::create(['name' => 'Asha', 'email' => 'asha@dr.test', 'password' => bcrypt('password'), 'role' => 'client_admin', 'status' => 'Active']);
        $this->clientUser = User::create(['name' => 'Ravi', 'email' => 'ravi@dr.test', 'password' => bcrypt('password'), 'role' => 'client', 'status' => 'Active']);
        $mine = Client::create(['client_code' => '980M', 'client_type' => 'organization', 'legal_name' => 'Rho Labs', 'company_name' => 'Rho Labs', 'nationality' => 'India',
            'status' => 'Active', 'portal_enabled' => true, 'portal_user_id' => $this->clientAdmin->id]);
        $mine->contacts()->create(['name' => 'Ravi', 'email' => 'ravi@dr.test']);
        $other = Client::create(['client_code' => '981M', 'client_type' => 'organization', 'legal_name' => 'Sigma Inc', 'company_name' => 'Sigma Inc', 'nationality' => 'India', 'status' => 'Active']);
        Project::create(['client_id' => $mine->id, 'project_name' => 'Rho case', 'project_code' => 'PRJ-980M001INPRV', 'docket_number' => '980M001INPRV', 'project_type' => 'Patent',
            'service_code' => 'PRV', 'patent_office_code' => 'IN', 'status' => 'In Progress']);
        foreach ([[$mine, '980M001INPRV001', 5000], [$other, '981M001INPRV001', 9000]] as [$c, $uin, $amount]) {
            PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'source' => 'zoho', 'client_id' => $c->id, 'invoice_uin' => $uin, 'invoice_amount' => $amount,
                'total_bcy' => $amount, 'balance_due' => $amount, 'exchange_rate' => 1, 'invoice_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(10)->toDateString(),
                'payment_status' => 'Pending', 'currency' => 'INR']);
        }
    }

    public function test_staff_can_download_the_dashboard_report_in_every_format(): void
    {
        Sanctum::actingAs($this->partner);
        $pdf = $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'pdf'], ['Accept' => 'application/json'])->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        $xlsx = $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'xlsx'], ['Accept' => 'application/json'])->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'dash').'.xlsx';
        file_put_contents($path, $xlsx->getContent());
        $sheets = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getSheetNames();
        $this->assertSame('Summary', $sheets[0]);
        $this->assertContains('Open invoices', $sheets);
        $this->assertContains('Billed vs collected', $sheets);

        $csv = $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'csv'], ['Accept' => 'application/json'])->assertOk()->streamedContent();
        $this->assertStringContainsString('Key figures', $csv);
        $this->assertStringContainsString('Open invoices', $csv);
        $this->assertStringContainsString('980M001INPRV001', $csv);
        $this->assertStringContainsString('981M001INPRV001', $csv);        // the firm sees every client
        $this->assertStringContainsString('UNSIGNED DRAFT', $csv);
    }

    public function test_a_client_gets_only_their_own_data_and_can_sign_with_their_own_pin(): void
    {
        SignaturePin::set($this->clientAdmin, '1234');
        Sanctum::actingAs($this->clientAdmin);

        $csv = $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'csv'], ['Accept' => 'application/json'])->assertOk()->streamedContent();
        $this->assertStringContainsString('980M001INPRV001', $csv);
        $this->assertStringNotContainsString('981M001INPRV001', $csv);      // never another client's invoice
        $this->assertStringContainsString('Provisional patent application', $csv);   // says what it is for, not only the code
        $this->assertStringContainsString('Waiting on you', $csv);
        $this->assertStringContainsString('UNSIGNED DRAFT', $csv);

        $signed = $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'csv', 'pin' => '1234'], ['Accept' => 'application/json'])->assertOk()->streamedContent();
        $this->assertStringContainsString('Digitally signed by Asha', $signed);
        $export = ReportExport::latest('id')->first();
        $code = InternalDocumentSignature::where('document_type', 'report_export')->where('document_id', $export->id)->value('verification_code');
        $this->assertNotNull($code);
        $this->getJson("/api/reports/verify/{$code}")->assertOk()->assertJsonPath('valid', true);

        $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'csv', 'pin' => '9999'], ['Accept' => 'application/json'])->assertStatus(422);   // wrong PIN
    }

    public function test_a_client_login_without_the_reports_box_cannot_export(): void
    {
        Sanctum::actingAs($this->clientUser);      // the "Other" designation has no Reports box
        $this->post('/api/reports/download', ['type' => 'dashboard-summary', 'file' => 'csv'], ['Accept' => 'application/json'])->assertForbidden();
    }
}
