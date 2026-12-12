<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ExchangeRate;
use App\Models\Inventor;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\User;
use App\Support\UsdFormBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The InvoiceTrakUSD form fields on every USD document, the pre-fill endpoint, and imported rows behaving like native ones. */
class UsdFormFieldsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, ?string $name = null): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => $name ?? ucfirst($role).$n, 'email' => "{$role}{$n}@form.test", 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function project(string $code = '616Y', array $client = [], array $case = []): Project
    {
        $c = Client::firstOrCreate(['client_code' => $code], $client + ['company_name' => "Client {$code}", 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active']);

        return Project::firstOrCreate(['docket_number' => "{$code}001EP70E"], $case + ['project_code' => "PRJ-{$code}", 'project_name' => 'Case title', 'client_id' => $c->id,
            'project_type' => 'Patent', 'patent_office_code' => 'EP', 'service_code' => '70E', 'invention_number' => '001', 'status' => 'Open']);
    }

    private function rate(float $r = 90.0, ?string $date = null): void
    {
        ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $r, 'rate_date' => $date ?? now('Asia/Kolkata')->toDateString(), 'published_at' => now()->subHour(), 'source' => 'Test feed']);
    }

    private function body(Project $p, array $extra = []): array
    {
        return array_merge(['type' => 'invoice', 'project_id' => $p->id, 'docket_number' => $p->docket_number, 'invoice_date' => '2027-01-10',
            'patent_office_fees' => 0, 'service_fees' => 1000, 'other_expenses' => 0], $extra);
    }

    // ── The form's own fields ─────────────────────────────────────────────────────

    public function test_the_form_fields_are_saved_on_create_and_on_edit(): void
    {
        $this->rate();
        $fin = $this->user('finance');
        $mgr = $this->user('manager', 'Ravi Kumar');
        Sanctum::actingAs($fin);
        $p = $this->project();

        $id = $this->postJson('/api/patent-invoices/in', $this->body($p, ['entered_by_id' => $mgr->id, 'circle' => 'B', 'client_manager_id' => $mgr->id,
            'payment_terms' => '50% advance', 'service_code_2' => '71E', 'service_code_3' => '72E']))->assertCreated()->json('id');
        $doc = PatentInvoiceIn::findOrFail($id);
        $this->assertSame($mgr->id, $doc->entered_by_id);
        $this->assertSame('B', $doc->circle);
        $this->assertSame($mgr->id, $doc->client_manager_id);
        $this->assertSame('50% advance', $doc->payment_terms);
        $this->assertSame(['71E', '72E'], [$doc->service_code_2, $doc->service_code_3]);

        $this->putJson("/api/patent-invoices/in/{$id}", ['circle' => 'O', 'service_code_3' => null])->assertOk();
        $doc = $doc->fresh();
        $this->assertSame('O', $doc->circle);
        $this->assertNull($doc->service_code_3);
        $this->assertSame('71E', $doc->service_code_2);
    }

    public function test_entered_by_defaults_to_the_person_raising_the_document(): void
    {
        $this->rate();
        $fin = $this->user('finance');
        Sanctum::actingAs($fin);
        $id = $this->postJson('/api/patent-invoices/in', $this->body($this->project()))->assertCreated()->json('id');
        $this->assertSame($fin->id, PatentInvoiceIn::findOrFail($id)->entered_by_id);
    }

    public function test_circle_must_be_a_b_or_other(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $this->postJson('/api/patent-invoices/in', $this->body($this->project(), ['circle' => 'Z']))->assertStatus(422);
    }

    public function test_discount_is_taken_as_a_dollar_value_exactly(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $p = $this->project();
        $id = $this->postJson('/api/patent-invoices/in', $this->body($p, ['service_fees' => 999, 'discount_amount' => 100]))->assertCreated()->json('id');
        $doc = PatentInvoiceIn::findOrFail($id);
        $this->assertEquals(100.0, (float) $doc->discount_amount, 'the value typed is the value kept, with no rounding drift');
        $this->assertEquals(10.01, (float) $doc->discount_percentage);
        $this->assertEqualsWithDelta(899 + (float) $doc->forex_charge_amount, (float) $doc->invoice_amount, 0.01);

        $this->putJson("/api/patent-invoices/in/{$id}", ['remarks' => 'x'])->assertOk();
        $this->assertEquals(100.0, (float) $doc->fresh()->discount_amount, 'an edit that leaves fees alone keeps the exact discount');

        $this->putJson("/api/patent-invoices/in/{$id}", ['discount_amount' => 5000])->assertOk();
        $this->assertEquals(999.0, (float) $doc->fresh()->discount_amount, 'a discount cannot exceed the professional fee');
    }

    public function test_payment_terms_set_the_due_date(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $p = $this->project();
        $a = $this->postJson('/api/patent-invoices/in', $this->body($p, ['payment_terms' => 'Due on sight']))->json('id');
        $b = $this->postJson('/api/patent-invoices/in', $this->body($p, ['payment_terms' => '50% advance']))->json('id');
        $c = $this->postJson('/api/patent-invoices/in', $this->body($p, ['payment_terms' => 'Net 15', 'payment_days' => 15]))->json('id');
        $this->assertSame('2027-01-10', PatentInvoiceIn::find($a)->due_date->toDateString());
        $this->assertSame('2027-01-10', PatentInvoiceIn::find($b)->due_date->toDateString());
        $this->assertSame('2027-01-25', PatentInvoiceIn::find($c)->due_date->toDateString());

        $this->putJson("/api/patent-invoices/in/{$c}", ['invoice_date' => '2027-02-01'])->assertOk();
        $this->assertSame('2027-02-16', PatentInvoiceIn::find($c)->due_date->toDateString(), 'moving the date moves the due date');
    }

    public function test_a_stale_rate_does_not_block_but_is_flagged_and_no_rate_at_all_gives_a_clear_message(): void
    {
        Sanctum::actingAs($this->user('finance'));
        $p = $this->project();
        $none = $this->postJson('/api/patent-invoices/in', $this->body($p))->assertStatus(422);
        $this->assertStringContainsString('exchange rate', $none->json('message'));

        $this->rate(90.0, now('Asia/Kolkata')->subDays(12)->toDateString());
        $r = $this->postJson('/api/patent-invoices/in', $this->body($p))->assertCreated();
        $this->assertTrue($r->json('rate_stale'));
        $this->assertEquals(90.0, (float) $r->json('exchange_rate'));
    }

    // ── Pre-fill ──────────────────────────────────────────────────────────────────

    public function test_choosing_a_client_fills_everything_that_is_known(): void
    {
        $this->rate(90.4);
        $fin = $this->user('finance', 'Fiona Fin');
        $am = $this->user('manager', 'Account Manager');
        $pcm = $this->user('manager', 'Case Manager');
        Sanctum::actingAs($fin);
        $p = $this->project('616Y', ['legal_name' => 'Owner GmbH', 'circle' => 'A', 'payment_terms' => 'Due on sight', 'account_manager_id' => $am->id, 'country' => 'Germany'],
            ['assigned_manager_id' => $pcm->id, 'application_number' => 'EP25123456', 'invention_title' => 'Jane Doe']);
        $jane = Inventor::create(['full_name' => 'Jane Doe', 'client_id' => $p->client_id]);
        $john = Inventor::create(['full_name' => 'John Roe', 'client_id' => $p->client_id]);
        $p->inventors()->attach($jane->id, ['sequence' => 1]);
        PatentInvoiceIn::create(['type' => 'quote', 'status' => 'Sent', 'project_id' => $p->id, 'client_id' => $p->client_id, 'docket_number' => $p->docket_number, 'invoice_uin' => 'Q-1',
            'invoice_date' => '2027-01-02', 'patent_office_fees' => 40, 'service_fees' => 800, 'other_expenses' => 10, 'discount_percentage' => 5, 'invoice_amount' => 1, 'currency' => 'USD',
            'supply_type' => 'export_lut', 'client_reference' => 'REF-77']);

        $r = $this->getJson("/api/finance/document-prefill?client_id={$p->client_id}")->assertOk();
        $this->assertSame('616Y', $r->json('client.code'));
        $this->assertSame('Owner GmbH', $r->json('client.name'));
        $this->assertSame('A', $r->json('client.circle'));
        $this->assertSame('Due on sight', $r->json('client.payment_terms'));
        $this->assertSame($am->id, $r->json('client.account_manager_id'));
        $this->assertTrue($r->json('client.is_usd'));
        $this->assertSame([$p->id], array_column($r->json('projects'), 'id'));
        $this->assertSame($fin->id, $r->json('entered_by.id'));
        $this->assertEquals(91.0, (float) $r->json('rate.rate'));
        $this->assertEquals(90.4, (float) $r->json('rate.raw_rate'));
        $this->assertNull($r->json('case'));
        $this->assertSame(['Jane Doe', 'John Roe'], array_column($r->json('inventors'), 'full_name'), 'the client\'s inventors are available for the combobox');

        $c = $this->getJson("/api/finance/document-prefill?client_id={$p->client_id}&project_id={$p->id}&type=invoice")->assertOk();
        $this->assertSame($p->docket_number, $c->json('case.docket_number'));
        $this->assertSame('001', $c->json('case.invention_number'));
        $this->assertSame('EP', $c->json('case.patent_office_code'));
        $this->assertSame('70E', $c->json('case.service_code'));
        $this->assertSame('Case title', $c->json('case.title'));
        $this->assertSame('Jane Doe', $c->json('case.first_inventor'));
        $this->assertSame('EP25123456', $c->json('case.application_number'));
        $this->assertSame('A', $c->json('case.circle'), 'the case has no circle, so the client\'s is used');
        $this->assertSame($pcm->id, $c->json('case.client_manager_id'), 'the case manager comes before the account manager');
        $this->assertSame('REF-77', $c->json('case.client_reference'));
        $this->assertEquals(800.0, (float) $c->json('case.fees.service_fees'));
        $this->assertEquals(5.0, (float) $c->json('case.fees.discount_percentage'));
        $this->assertSame('Jane Doe', $c->json('inventors.0.full_name'), 'the case\'s own inventor comes first');
    }

    public function test_prefill_falls_back_to_the_account_manager_and_is_for_finance_only(): void
    {
        $this->rate();
        $am = $this->user('manager', 'Account Manager');
        $p = $this->project('717Y', ['account_manager_id' => $am->id]);
        Sanctum::actingAs($this->user('finance'));
        $this->assertSame($am->id, $this->getJson("/api/finance/document-prefill?client_id={$p->client_id}&project_id={$p->id}")->json('case.client_manager_id'));

        Sanctum::actingAs($this->user('associate'));
        $this->getJson("/api/finance/document-prefill?client_id={$p->client_id}")->assertStatus(403);
    }

    // ── Imported rows behave like native ones ────────────────────────────────────

    private const FORM_HEAD = 'S No,Sent/Pending,Column 26,Invoice No,Date,ClientCode,Entered By,Invention No,Invoice Date,Client\'s reference,Patent office (WIPO Code),First Inventor,Title,Application,Main services code,Service code 2,Service code 3,Additional Info to Client,POS (Place of Supply),client,POFee,Servicefee (Value in $),Expenses,Remarks,Circle,Client manger,Payment terms,Discount,currency';

    private function importOne(string $enteredBy = 'Priya', string $circle = 'A', string $mgr = 'Ravi', string $terms = 'Due on sight', string $svc = '999', string $disc = '100'): PatentInvoiceIn
    {
        $days = ['2025-01-02' => ['INR' => 86.0]];
        Http::fake(['api.frankfurter.dev/v2/*' => Http::response([['date' => '2025-01-02', 'base' => 'USD', 'quote' => 'INR', 'rate' => 86.0]], 200),
            'api.frankfurter.dev/*' => Http::response(['base' => 'USD', 'rates' => $days], 200)]);
        $row = implode(',', ['1', 'Sent', '', '616Y001EP70E', '1/2/2025', '616Y', $enteredBy, '001', '2-Jan-2025', 'REF', 'EP', 'Jane', '"A title"', 'EP25123456', '70E', '71E', '72E', 'Pay in USD', 'Germany', 'Owner GmbH', '0', $svc, '0', 'Original remark', $circle, $mgr, $terms, $disc, '']);
        $file = UploadedFile::fake()->createWithContent('usd.csv', "\xEF\xBB\xBF".self::FORM_HEAD."\n".$row."\n");
        $token = $this->postJson('/api/usd-billing/import/preview', ['file' => $file])->assertOk()->json('token');
        $this->postJson('/api/usd-billing/import', ['token' => $token])->assertOk();

        return PatentInvoiceIn::where('invoice_uin', '616Y001EP70E')->firstOrFail();
    }

    public function test_an_imported_row_keeps_the_form_fields_in_real_columns_not_in_remarks(): void
    {
        $this->user('manager', 'Priya Nair');
        $ravi = $this->user('manager', 'Ravi Kumar');
        DB::table('system_settings')->updateOrInsert(['key' => 'usd_billing'], ['value' => json_encode(['lut_number' => 'LUT-9', 'lut_date' => '2026-04-01', 'sac_code' => '998313']), 'updated_at' => now(), 'created_at' => now()]);
        Sanctum::actingAs($this->user('finance'));
        $p = $this->project();

        $doc = $this->importOne();
        $this->assertSame('Priya Nair', $doc->enteredBy?->name, 'matched to the staff member by first name');
        $this->assertSame($ravi->id, $doc->client_manager_id);
        $this->assertSame('A', $doc->circle);
        $this->assertSame('Due on sight', $doc->payment_terms);
        $this->assertSame(['71E', '72E'], [$doc->service_code_2, $doc->service_code_3]);
        $this->assertSame('Original remark', $doc->remarks, 'nothing is folded into remarks any more');
        $this->assertStringNotContainsString('Service codes', (string) $doc->additional_information);
        $this->assertEquals(100.0, (float) $doc->discount_amount);
        $this->assertSame('LUT-9', $doc->lut_number);
        $this->assertSame('998313', $doc->sac_code);
        $this->assertSame('2025-01-02', $doc->due_date->toDateString());
    }

    public function test_an_unmatched_name_stays_readable_in_remarks(): void
    {
        Sanctum::actingAs($this->user('finance'));
        $this->project();
        $doc = $this->importOne('Somebody Else', 'B', 'Nobody');
        $this->assertNull($doc->entered_by_id);
        $this->assertNull($doc->client_manager_id);
        $this->assertStringContainsString('Entered by: Somebody Else', (string) $doc->remarks);
        $this->assertStringContainsString('Client manager: Nobody', (string) $doc->remarks);
    }

    public function test_an_imported_row_edits_pays_and_prints_like_a_native_one(): void
    {
        $this->rate(90.0);
        Sanctum::actingAs($this->user('finance'));
        $this->project();
        $doc = $this->importOne();
        $this->assertEquals(899.0, (float) $doc->invoice_amount);

        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['remarks' => 'Edited', 'circle' => 'B'])->assertOk();
        $doc = $doc->fresh();
        $this->assertEquals(100.0, (float) $doc->discount_amount, 'no one-cent drift from the percentage');
        $this->assertEquals(899.0, (float) $doc->invoice_amount);

        $this->postJson("/api/pending-payments/{$doc->id}/mark-paid", ['amount' => 400, 'date' => now()->toDateString(), 'mode' => 'Wire (SWIFT)'])->assertOk();
        $doc = $doc->fresh();
        $this->assertEquals(499.0, (float) $doc->balance_due);
        $this->assertSame('Partially Paid', $doc->payment_status);
        $this->getJson("/api/usd-billing/documents/{$doc->id}/pdf")->assertOk();
    }

    public function test_a_row_with_no_rate_is_paid_at_the_latest_published_rate_not_at_one(): void
    {
        $this->rate(90.0);
        Sanctum::actingAs($this->user('finance'));
        $p = $this->project();
        $doc = PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'source' => 'usd_import', 'project_id' => $p->id, 'client_id' => $p->client_id, 'docket_number' => $p->docket_number,
            'invoice_uin' => $p->docket_number, 'invoice_date' => '2025-01-02', 'patent_office_fees' => 0, 'service_fees' => 500, 'other_expenses' => 0, 'invoice_amount' => 500, 'balance_due' => 500,
            'currency' => 'USD', 'supply_type' => 'export_lut', 'payment_status' => 'Pending']);
        $this->postJson("/api/pending-payments/{$doc->id}/mark-paid", ['amount' => 500, 'date' => now()->toDateString(), 'mode' => 'Wire (SWIFT)'])->assertOk();
        $this->assertEquals(90.0, (float) \App\Models\RegisterPayment::where('patent_invoice_in_id', $doc->id)->value('exchange_rate'));
    }

    // ── Back-fill of rows imported before the new columns existed ────────────────

    public function test_the_backfill_reads_the_old_remarks_text_into_the_new_columns_once(): void
    {
        $priya = $this->user('manager', 'Priya Nair');
        $p = $this->project();
        $doc = PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'source' => 'usd_import', 'project_id' => $p->id, 'client_id' => $p->client_id, 'docket_number' => $p->docket_number,
            'invoice_uin' => $p->docket_number, 'invoice_date' => '2025-01-02', 'patent_office_fees' => 0, 'service_fees' => 500, 'other_expenses' => 0, 'invoice_amount' => 500, 'currency' => 'USD',
            'supply_type' => 'export_lut', 'remarks' => 'Keep me | Entered by: Priya | Circle: A | Client manager: Unknown Person | Payment terms: Due on sight',
            'additional_information' => 'Service codes: 70E, 71E, 72E | Pay in USD']);
        $native = PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Draft', 'project_id' => $p->id, 'client_id' => $p->client_id, 'docket_number' => $p->docket_number.'X',
            'invoice_uin' => 'N1', 'invoice_date' => '2025-01-02', 'patent_office_fees' => 0, 'service_fees' => 1, 'other_expenses' => 0, 'invoice_amount' => 1, 'currency' => 'USD', 'remarks' => 'Circle: A']);

        $this->assertSame(1, UsdFormBackfill::run());
        $doc = $doc->fresh();
        $this->assertSame($priya->id, $doc->entered_by_id);
        $this->assertSame('A', $doc->circle);
        $this->assertSame('Due on sight', $doc->payment_terms);
        $this->assertNull($doc->client_manager_id, 'an unknown name is not guessed');
        $this->assertSame(['71E', '72E'], [$doc->service_code_2, $doc->service_code_3]);
        $this->assertSame('Keep me | Client manager: Unknown Person', $doc->remarks);
        $this->assertSame('Pay in USD', $doc->additional_information);
        $this->assertSame('Circle: A', $native->fresh()->remarks, 'only imported rows are touched');

        $this->assertSame(0, UsdFormBackfill::run(), 'a second run changes nothing');
    }
}
