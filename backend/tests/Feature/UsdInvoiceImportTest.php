<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\RegisterPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** USD invoices loaded from the InvoiceTrak register and Form sheets; bulk mark-paid, export, PDF, and the USD gate. */
class UsdInvoiceImportTest extends TestCase
{
    use RefreshDatabase;

    private const FORM_HEAD = 'S No,Sent/Pending,Column 26,Invoice No,Date,ClientCode,Entered By,Invention No,Invoice Date,Client\'s reference,Patent office (WIPO Code),First Inventor,Title,Application,Main services code,Service code 2,Service code 3,Additional Info to Client,POS (Place of Supply),client,POFee,Servicefee (Value in $),Expenses,Remarks,Circle,Client manger,Payment terms,Discount,currency';

    private const REGISTER_HEAD = 'Entered By,UIN Old,UIN,Date,Client\'sReference,NUIN [DocketRef],ClientCode,Invention #,Patent Office,First Inventor,Title,Entity Status,Application,Grant No,Service Code 1,Service Code 2,Service Code 3,Additional information on service,Supply At,Client [Owner of IP],Currency,POFee,Service Fee,Expenses,InvAmount,Received,Due,AttorneyFee,Consultant Fee,ReferralFee,Net Revenue,Tally,Remarks';

    private function finance(): User
    {
        return User::create(['name' => 'Fin', 'email' => 'fin@test.local', 'password' => bcrypt('password'), 'role' => 'finance', 'status' => 'Active']);
    }

    private function client(string $code): Client
    {
        return Client::create(['company_name' => "Client {$code}", 'client_code' => $code, 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active', 'state' => 'Karnataka']);
    }

    private function project(Client $c, string $docket): Project
    {
        return Project::create(['project_code' => 'PRJ-'.$docket, 'docket_number' => $docket, 'project_name' => 'Case', 'client_id' => $c->id,
            'project_type' => 'Patent', 'patent_office_code' => 'EP', 'service_code' => '70E', 'status' => 'Open']);
    }

    private function csv(string $head, array $rows, string $name = 'usd.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "\xEF\xBB\xBF".$head."\n".implode("\n", $rows)."\n");
    }

    private function fakeRates(): void
    {
        $days = [];
        foreach (['2025-01-01', '2025-01-02', '2025-01-03', '2025-01-06', '2025-02-03', '2025-02-04'] as $d) {
            $days[$d] = ['INR' => 86.0, 'EUR' => 0.96];
        }
        // FBIL (v2 provider API) answers a list of rows; the ECB feed (v1) answers a dated map.
        $rows = [];
        foreach ($days as $d => $r) {
            $rows[] = ['date' => $d, 'base' => 'USD', 'quote' => 'INR', 'rate' => $r['INR']];
            $rows[] = ['date' => $d, 'base' => 'USD', 'quote' => 'EUR', 'rate' => $r['EUR']];
        }
        Http::fake(['api.frankfurter.dev/v2/*' => Http::response($rows, 200), 'api.frankfurter.dev/*' => Http::response(['base' => 'USD', 'rates' => $days], 200)]);
    }

    private function formRow(string $status, string $invoiceNo, string $client, string $date, string $po, string $svc, string $disc = '', string $cur = '', string $suffix = ''): string
    {
        // S No, status, Column 26, Invoice No, Date, ClientCode, Entered By, Invention No, Invoice Date, ref, office, inventor, title, application, svc1, svc2, svc3, info, POS, client, PO, svc, exp, remarks, circle, mgr, terms, discount, currency
        return implode(',', ['1', $status, $suffix, $invoiceNo, '1/21/2025 14:42:21', $client, 'Mugil', '001', $date, '', 'EP', 'Jane', '"A title"', 'EP25123456', '70E', '', '', '', 'Germany', 'Owner GmbH', $po, $svc, '0', '', 'C1', 'Mgr', 'Due on sight', $disc, $cur]);
    }

    public function test_the_form_sheet_is_previewed_without_writing_then_imported_unpaid_and_linked_to_the_case(): void
    {
        $this->fakeRates();
        Sanctum::actingAs($this->finance());
        $c = $this->client('616Y');
        $project = $this->project($c, '616Y001EP70E');
        $file = $this->csv(self::FORM_HEAD, [
            $this->formRow('Sent', '616Y001EP70E', '616Y', '2-Jan-2025', '100', '900', '250'),
            $this->formRow('Sent', '616Y001EP70E', '616Y', '3-Feb-2025', '0', '500', '', '', '/1'),
            $this->formRow('Sent', '616Y009US700', '616Y', '2-Jan-2025', '0', '300'),     // no such case
            $this->formRow('Sent', '999Y001EP70E', '999Y', '2-Jan-2025', '0', '300'),     // unknown client
            $this->formRow('cancel', '', '616Y', '2-Jan-2025', '0', '0'),                  // cancelled, no number
        ]);

        $preview = $this->postJson('/api/usd-billing/import/preview', ['file' => $file])->assertOk();
        $this->assertSame('form', $preview->json('report.format'));
        $this->assertSame(3, $preview->json('report.new'));
        $this->assertSame(2, $preview->json('report.skipped_count'));
        $this->assertSame(1, $preview->json('report.case_unmatched'));
        $this->assertSame(0, PatentInvoiceIn::count(), 'a preview writes nothing');

        $done = $this->postJson('/api/usd-billing/import', ['token' => $preview->json('token')])->assertOk();
        $this->assertSame(3, $done->json('report.new'));

        $first = PatentInvoiceIn::where('invoice_uin', '616Y001EP70E')->firstOrFail();
        $this->assertSame($project->id, $first->project_id);
        $this->assertSame('Sent', $first->status);
        $this->assertSame('Pending', $first->payment_status);
        $this->assertEquals(750.0, (float) $first->invoice_amount);   // 100 + 900 - 250 discount
        $this->assertEquals(250.0, (float) $first->discount_amount);
        $this->assertEquals(0.0, (float) $first->forex_charge_amount, 'no forex line is added to imported invoices');
        $this->assertEquals(750.0, (float) $first->balance_due);
        $this->assertSame('USD', $first->currency);
        $this->assertSame('export_lut', $first->supply_type);
        $this->assertEquals(86.0, (float) $first->exchange_rate);
        $this->assertEquals(64500.0, (float) $first->total_bcy);
        $this->assertStringContainsString('FBIL', (string) $first->rate_source);
        $this->assertStringContainsString('back-filled', (string) $first->rate_source);

        $second = PatentInvoiceIn::where('invoice_uin', '616Y001EP70E/1')->firstOrFail();
        $this->assertSame($project->id, $second->project_id, 'the /1 suffix still finds the docket');
        $this->assertNull(PatentInvoiceIn::where('invoice_uin', '616Y009US700')->firstOrFail()->project_id);
        $this->assertSame(0, RegisterPayment::count());
    }

    public function test_the_old_register_keeps_other_currencies_and_numbers_repeat_invoices_by_date(): void
    {
        $this->fakeRates();
        Sanctum::actingAs($this->finance());
        $c = $this->client('196Y');
        $this->project($c, '196Y004US700');
        $row = fn (string $uin, string $date, string $docket, string $cur, string $amount, string $received = '') => implode(',', ['Mugil', '', $uin, $date, '', $docket, '196Y', '004', 'US', 'Jane', '"T"', '', '', '', '700', '', '', '', 'USA', 'Owner', $cur, '0', $amount, '0', $amount, $received, '', '', '', '', '', '', '']);
        $file = $this->csv(self::REGISTER_HEAD, [
            $row('196Y001', '3-Feb-25', '196Y004US700', 'EUR', '1000'),
            $row('196Y002', '2-Jan-25', '196Y004US700', '', '500', '200'),
            $row('196Y003', '2-Jan-25', '196Y004US700', 'Service fee 675 USD', '675'),
            $row('196Y004', '2-Jan-25', '196Y004US700', 'INR', '100'),
        ]);
        $r = $this->postJson('/api/usd-billing/import/preview', ['file' => $file])->assertOk();
        $this->assertSame('register', $r->json('report.format'));
        $this->assertSame(2, $r->json('report.new'));
        $this->assertSame(2, $r->json('report.skipped_count'));
        $this->postJson('/api/usd-billing/import', ['token' => $r->json('token')])->assertOk();

        $this->assertSame('USD', PatentInvoiceIn::where('invoice_uin', '196Y004US700')->value('currency'));   // earlier date takes the bare docket
        $eur = PatentInvoiceIn::where('invoice_uin', '196Y004US700/1')->firstOrFail();
        $this->assertSame('EUR', $eur->currency);
        $this->assertEquals(round(86.0 / 0.96, 6), (float) $eur->exchange_rate, 'a euro invoice is valued through the dollar cross rate');
        $this->assertEquals(500.0, (float) PatentInvoiceIn::where('invoice_uin', '196Y004US700')->value('balance_due'), 'logged unpaid even when the sheet shows a receipt');
    }

    public function test_importing_again_skips_identical_updates_untouched_and_leaves_paid_or_edited_rows(): void
    {
        $this->fakeRates();
        Sanctum::actingAs($this->finance());
        $this->project($this->client('616Y'), '616Y001EP70E');
        $this->project($this->client('617Y'), '617Y001EP70E');
        $import = function (array $rows) {
            $p = $this->postJson('/api/usd-billing/import/preview', ['file' => $this->csv(self::FORM_HEAD, $rows)])->assertOk();
            return [$p->json('report'), $this->postJson('/api/usd-billing/import', ['token' => $p->json('token')])->json('report')];
        };
        $a = $this->formRow('Sent', '616Y001EP70E', '616Y', '2-Jan-2025', '0', '900');
        $b = $this->formRow('Sent', '617Y001EP70E', '617Y', '2-Jan-2025', '0', '700');
        $import([$a, $b]);

        [$preview, $report] = $import([$a, $b]);
        $this->assertSame(2, $preview['identical']);
        $this->assertSame(0, $report['new']);
        $this->assertSame(2, PatentInvoiceIn::count());

        // The sheet corrects 616Y; 617Y was edited in the portal; both appear again with new amounts.
        PatentInvoiceIn::where('invoice_uin', '617Y001EP70E')->update(['service_fees' => 123]);
        [$preview, $report] = $import([$this->formRow('Sent', '616Y001EP70E', '616Y', '2-Jan-2025', '0', '950'), $this->formRow('Sent', '617Y001EP70E', '617Y', '2-Jan-2025', '0', '800')]);
        $this->assertSame(1, $preview['changed']);
        $this->assertSame(1, $preview['blocked_count']);
        $this->assertEquals(950.0, (float) PatentInvoiceIn::where('invoice_uin', '616Y001EP70E')->value('invoice_amount'));
        $this->assertEquals(700.0, (float) PatentInvoiceIn::where('invoice_uin', '617Y001EP70E')->value('invoice_amount'));
    }

    public function test_a_number_already_in_the_register_from_another_source_is_not_duplicated(): void
    {
        $this->fakeRates();
        Sanctum::actingAs($this->finance());
        $c = $this->client('616Y');
        PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'client_id' => $c->id, 'docket_number' => '616Y001EP70E', 'invoice_uin' => '616Y001EP70E', 'currency' => 'USD', 'invoice_amount' => 10, 'source' => 'portal']);
        $p = $this->postJson('/api/usd-billing/import/preview', ['file' => $this->csv(self::FORM_HEAD, [$this->formRow('Sent', '616Y001EP70E', '616Y', '2-Jan-2025', '0', '900')])])->assertOk();
        $this->assertSame(0, $p->json('report.new'));
        $this->assertSame(1, $p->json('report.skipped_count'));
    }

    public function test_only_finance_roles_can_import_or_export(): void
    {
        Sanctum::actingAs(User::create(['name' => 'Assoc', 'email' => 'a@test.local', 'password' => bcrypt('password'), 'role' => 'associate', 'status' => 'Active']));
        $this->postJson('/api/usd-billing/import/preview', ['file' => $this->csv(self::FORM_HEAD, [])])->assertForbidden();
        $this->getJson('/api/usd-billing/export')->assertForbidden();
    }

    public function test_ticked_invoices_are_marked_paid_in_full_in_one_go_and_paid_ones_are_listed(): void
    {
        Sanctum::actingAs($this->finance());
        $c = $this->client('616Y');
        $make = fn (string $uin, float $balance) => PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'client_id' => $c->id, 'docket_number' => '616Y001EP70E', 'invoice_uin' => $uin, 'currency' => 'USD',
            'invoice_amount' => 500, 'balance_due' => $balance, 'payment_status' => 'Pending', 'exchange_rate' => 86, 'total_bcy' => 43000, 'invoice_date' => now()->toDateString(), 'source' => 'usd_import']);
        $a = $make('A', 500);
        $b = $make('B', 500);
        $paid = $make('C', 0);

        $r = $this->postJson('/api/pending-payments/mark-paid-bulk', ['ids' => [$a->id, $b->id, $paid->id], 'date' => now()->toDateString(), 'mode' => 'Wire (SWIFT)'])->assertOk();
        $this->assertCount(2, $r->json('paid'));
        $this->assertCount(1, $r->json('skipped'));
        $this->assertEquals(0.0, (float) $a->fresh()->balance_due);
        $this->assertSame('Confirmed', $b->fresh()->payment_status);
        $this->assertSame(2, RegisterPayment::count());
    }

    public function test_export_uses_the_form_columns_and_can_be_imported_back(): void
    {
        $this->fakeRates();
        Sanctum::actingAs($this->finance());
        $c = $this->client('616Y');
        $this->project($c, '616Y001EP70E');
        PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'client_id' => $c->id, 'docket_number' => '616Y001EP70E', 'invoice_uin' => '616Y001EP70E', 'currency' => 'USD',
            'invoice_date' => '2025-01-02', 'invoice_amount' => 900, 'service_fees' => 900, 'balance_due' => 900, 'source' => 'portal', 'patent_office_code' => 'EP', 'invention_number' => '001']);
        PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'client_id' => $c->id, 'docket_number' => 'X', 'invoice_uin' => 'INR1', 'currency' => 'INR', 'invoice_amount' => 5, 'source' => 'zoho']);

        $csv = $this->get('/api/usd-billing/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Sent/Pending,"Column 26","Invoice No"', $csv);
        $this->assertStringContainsString('616Y001EP70E', $csv);
        $this->assertStringNotContainsString('INR1', $csv, 'rupee invoices are not in the USD export');

        // Re-importing the export recognises the row as already in the portal.
        $p = $this->postJson('/api/usd-billing/import/preview', ['file' => UploadedFile::fake()->createWithContent('export.csv', $csv)])->assertOk();
        $this->assertSame('form', $p->json('report.format'));
        $this->assertSame(0, $p->json('report.new'));
    }

    public function test_the_usd_pdf_carries_the_lut_wording_and_other_currencies_stay_out_of_the_rupee_cards(): void
    {
        Sanctum::actingAs($this->finance());
        $c = $this->client('616Y');
        $usd = PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'client_id' => $c->id, 'docket_number' => '616Y001EP70E', 'invoice_uin' => '616Y001EP70E', 'currency' => 'USD', 'invoice_date' => '2025-01-02',
            'invoice_amount' => 900, 'service_fees' => 900, 'balance_due' => 900, 'payment_status' => 'Pending', 'exchange_rate' => 86, 'total_bcy' => 77400, 'supply_type' => 'export_lut', 'source' => 'usd_import']);
        PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'client_id' => $c->id, 'docket_number' => '616Y001EP70E', 'invoice_uin' => '616Y001EP70E/1', 'currency' => 'EUR', 'invoice_date' => '2025-01-02',
            'invoice_amount' => 400, 'balance_due' => 400, 'payment_status' => 'Pending', 'exchange_rate' => 90, 'total_bcy' => 36000, 'source' => 'usd_import']);

        $pdf = $this->get("/api/usd-billing/documents/{$usd->id}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $inr = $this->getJson('/api/financial/stats?currency_group=inr')->assertOk();
        $this->assertEquals(0, $inr->json('total_billed'), 'neither the dollar nor the euro invoice is a rupee figure');
        $us = $this->getJson('/api/financial/stats?currency_group=usd')->assertOk();
        $this->assertEquals(900, $us->json('total_billed'), 'the dollar cards add dollars only');
        $this->assertEquals(400, $us->json('other_currencies.EUR.billed'));
        $list = $this->getJson('/api/patent-invoices/in?currency_group=usd&per_page=50')->assertOk();
        $this->assertSame(2, $list->json('total'), 'the USD Accounts list holds every foreign-currency document');
    }

    public function test_usd_documents_are_not_sent_to_zoho(): void
    {
        $c = $this->client('616Y');
        $quote = PatentInvoiceIn::create(['type' => 'quote', 'status' => 'Sent', 'client_id' => $c->id, 'docket_number' => 'D', 'currency' => 'USD', 'supply_type' => 'export_lut', 'invoice_amount' => 10, 'source' => 'portal']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->expectExceptionMessage('issued from the portal');
        app(\App\Services\ZohoQuoteDraft::class)->build($quote, 'scope', 'cust');
    }
}
