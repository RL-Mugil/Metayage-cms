<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ExchangeRate;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\RegisterPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** USD Accounts have the same create / edit / status / paid / cancel controls as INR Accounts, plus reversing a payment. */
class UsdAccountsCrudTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => ucfirst($role).$n, 'email' => "{$role}{$n}@usd.test", 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function project(string $code = '616Y'): Project
    {
        $client = Client::firstOrCreate(['client_code' => $code], ['company_name' => "Client {$code}", 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active']);

        return Project::firstOrCreate(['docket_number' => "{$code}001EP70E"], ['project_code' => "PRJ-{$code}", 'project_name' => 'Case', 'client_id' => $client->id,
            'project_type' => 'Patent', 'patent_office_code' => 'EP', 'service_code' => '70E', 'status' => 'Open']);
    }

    private function rate(float $r = 90.0): void
    {
        ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $r, 'rate_date' => now('Asia/Kolkata')->toDateString(), 'published_at' => now()->subHour(), 'source' => 'Test feed']);
    }

    /** A USD document created through the real endpoint, as the portal does. */
    private function make(string $type = 'invoice', array $extra = [], ?Project $project = null): PatentInvoiceIn
    {
        $project ??= $this->project();
        $r = $this->postJson('/api/patent-invoices/in', array_merge(['type' => $type, 'project_id' => $project->id, 'docket_number' => $project->docket_number,
            'invoice_date' => now()->toDateString(), 'patent_office_fees' => 100, 'service_fees' => 1000, 'other_expenses' => 0], $extra))->assertCreated();

        return PatentInvoiceIn::findOrFail($r->json('id'));
    }

    private function issue(PatentInvoiceIn $doc): PatentInvoiceIn
    {
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['status' => 'Sent'])->assertOk();

        return $doc->fresh();
    }

    private function pay(PatentInvoiceIn $doc, float $amount, array $extra = [])
    {
        return $this->postJson("/api/pending-payments/{$doc->id}/mark-paid", array_merge(['amount' => $amount, 'date' => now()->toDateString(), 'mode' => 'Wire (SWIFT)'], $extra));
    }

    // ── EDIT ──────────────────────────────────────────────────────────────────────

    public function test_finance_edits_a_draft_and_a_sent_usd_invoice_and_totals_recompute_without_gst(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->make();
        $rate = (float) $doc->exchange_rate;

        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['service_fees' => 1500, 'remarks' => 'Agreed with client'])->assertOk();
        $doc = $doc->fresh();
        $this->assertSame('USD', $doc->currency);
        $this->assertSame('Draft', $doc->status);
        $this->assertEquals(0.0, (float) $doc->igst_amount + (float) $doc->cgst_amount + (float) $doc->sgst_amount);
        $this->assertEqualsWithDelta(100 + 1500 + (float) $doc->forex_charge_amount, (float) $doc->invoice_amount, 0.01);
        $this->assertEqualsWithDelta((float) $doc->invoice_amount * $rate, (float) $doc->total_bcy, 0.01);
        $this->assertEquals($rate, (float) $doc->exchange_rate, 'the frozen rate does not move on an ordinary edit');
        $this->assertSame('Agreed with client', $doc->remarks);

        $doc = $this->issue($doc);
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['patent_office_fees' => 120])->assertOk();   // a Sent invoice is editable, as in INR
        $this->assertEquals(120.0, (float) $doc->fresh()->patent_office_fees);
    }

    public function test_changing_the_rate_needs_a_reason_and_is_flagged(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->make();

        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['exchange_rate' => 95])->assertStatus(422);
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['exchange_rate' => 95, 'rate_override_reason' => 'ab'])->assertStatus(422);
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['exchange_rate' => 95, 'rate_override_reason' => 'Agreed rate with client'])->assertOk();
        $this->assertEquals(95.0, (float) $doc->fresh()->exchange_rate);
        $this->assertTrue((bool) $doc->fresh()->rate_overridden);
    }

    public function test_a_new_total_cannot_fall_below_what_was_already_paid(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->issue($this->make());
        $this->pay($doc, 800)->assertSuccessful();

        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['service_fees' => 100, 'patent_office_fees' => 0])->assertStatus(422);
        $this->assertEquals(1100.0 + (float) $doc->fresh()->forex_charge_amount, (float) $doc->fresh()->invoice_amount);

        // Raising it keeps the paid part and grows the balance.
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['service_fees' => 1400])->assertOk();
        $fresh = $doc->fresh();
        $this->assertEqualsWithDelta((float) $fresh->invoice_amount - 800, (float) $fresh->balance_due, 0.01);
        $this->assertSame('Partially Paid', $fresh->payment_status);
    }

    public function test_a_closed_month_refuses_edit_cancel_and_batch_status_changes(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $month = now()->subMonths(2);
        $doc = $this->make('invoice', ['invoice_date' => $month->copy()->startOfMonth()->addDays(2)->toDateString()]);
        $this->postJson('/api/finance/controls/lock/'.$month->format('Y-m'))->assertOk();

        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['remarks' => 'x'])->assertStatus(423);
        $this->deleteJson("/api/patent-invoices/in/{$doc->id}")->assertStatus(423);
        $r = $this->postJson('/api/patent-invoices/in/batch', ['ids' => [$doc->id], 'action' => 'mark_sent'])->assertOk();
        $this->assertSame(0, $r->json('updated'));
        $this->assertSame($doc->id, $r->json('skipped.0.id'));
        $this->assertSame('Draft', $doc->fresh()->status);
    }

    public function test_only_finance_people_may_edit_and_directors_may(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->make();

        Sanctum::actingAs($this->user('director'));
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['remarks' => 'by director'])->assertOk();
        Sanctum::actingAs($this->user('associate'));
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['remarks' => 'no'])->assertForbidden();
        $this->deleteJson("/api/patent-invoices/in/{$doc->id}")->assertForbidden();
        Sanctum::actingAs($this->user('client'));
        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['remarks' => 'no'])->assertForbidden();
    }

    // ── STATUS, CANCEL, CONVERT ───────────────────────────────────────────────────

    public function test_issuing_an_invoice_sets_its_balance_and_send_then_accept_work(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->make();
        $this->assertNull($doc->balance_due);

        $doc = $this->issue($doc);
        $this->assertSame('Sent', $doc->status);
        $this->assertEquals((float) $doc->invoice_amount, (float) $doc->balance_due, 'the balance starts at the whole total once issued');

        $this->putJson("/api/patent-invoices/in/{$doc->id}", ['status' => 'Accepted'])->assertOk();
        $this->assertSame('Accepted', $doc->fresh()->status);
    }

    public function test_bulk_status_changes_cover_usd_rows_and_never_cancel_paid_ones(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $a = $this->make();
        $b = $this->make();
        $r = $this->postJson('/api/patent-invoices/in/batch', ['ids' => [$a->id, $b->id], 'action' => 'mark_sent'])->assertOk();
        $this->assertSame(2, $r->json('updated'));
        $this->assertEquals((float) $a->fresh()->invoice_amount, (float) $a->fresh()->balance_due);

        $this->pay($b->fresh(), 200)->assertSuccessful();
        $r = $this->postJson('/api/patent-invoices/in/batch', ['ids' => [$a->id, $b->id], 'action' => 'cancel'])->assertOk();
        $this->assertSame(1, $r->json('updated'));
        $this->assertSame($b->id, $r->json('skipped.0.id'));
        $this->assertStringContainsString('payment', strtolower($r->json('skipped.0.reason')));
        $this->assertSame('Cancelled', $a->fresh()->status);
        $this->assertSame('Sent', $b->fresh()->status);

        $c = $this->make();
        $this->postJson('/api/patent-invoices/in/batch', ['ids' => [$c->id], 'action' => 'mark_rejected'])->assertOk()->assertJsonPath('updated', 1);
        $this->assertSame('Rejected', $c->fresh()->status);
    }

    public function test_cancel_is_refused_when_a_payment_exists_and_a_cancelled_invoice_cannot_be_paid(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $paid = $this->issue($this->make());
        $this->pay($paid, 100)->assertSuccessful();
        $this->deleteJson("/api/patent-invoices/in/{$paid->id}")->assertStatus(422);
        $this->assertSame('Sent', $paid->fresh()->status);

        $unpaid = $this->issue($this->make());
        $this->deleteJson("/api/patent-invoices/in/{$unpaid->id}")->assertOk();
        $this->assertSame('Cancelled', $unpaid->fresh()->status);
        $this->pay($unpaid->fresh(), 50)->assertStatus(422);
    }

    public function test_a_usd_quote_converts_to_a_draft_invoice_at_todays_rate(): void
    {
        $this->rate(90.0);
        Sanctum::actingAs($this->user('finance'));
        $quote = $this->make('quote');
        $this->rate(92.0);   // a later published rate

        $r = $this->postJson("/api/patent-invoices/in/{$quote->id}/convert")->assertSuccessful();
        $invoice = PatentInvoiceIn::findOrFail($r->json('id') ?? $r->json('invoice.id'));
        $this->assertSame('invoice', $invoice->type);
        $this->assertSame('Draft', $invoice->status);
        $this->assertSame('USD', $invoice->currency);
        $this->assertEquals(92.0, (float) $invoice->exchange_rate);
        $this->assertSame('Accepted', $quote->fresh()->status);
    }

    // ── MARK PAID ─────────────────────────────────────────────────────────────────

    public function test_part_then_full_payment_with_bank_credit_rate_charges_and_firc(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->issue($this->make());
        $total = (float) $doc->invoice_amount;

        $this->pay($doc, 400, ['receipt_rate' => 91.5, 'bank_charges' => 12.5, 'firc_number' => 'FIRC-1', 'firc_date' => now()->toDateString()])->assertSuccessful();
        $fresh = $doc->fresh();
        $this->assertSame('Partially Paid', $fresh->payment_status);
        $this->assertEqualsWithDelta($total - 400, (float) $fresh->balance_due, 0.01);
        $p = RegisterPayment::where('patent_invoice_in_id', $doc->id)->firstOrFail();
        $this->assertEquals(36600.0, (float) $p->amount_bcy);
        $this->assertSame('FIRC-1', $p->firc_number);
        $this->assertEquals(12.5, (float) $p->bank_charges);

        $this->pay($doc, $total, [])->assertStatus(422);   // more than the balance
        $this->pay($doc, $total - 400)->assertSuccessful();
        $this->assertSame('Confirmed', $doc->fresh()->payment_status);
        $this->assertEquals(0.0, (float) $doc->fresh()->balance_due);
    }

    public function test_a_draft_cannot_be_paid_and_the_amount_cannot_exceed_the_balance(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $draft = $this->make();
        $this->pay($draft, 10)->assertStatus(422);
        $this->assertSame(0, RegisterPayment::count());
    }

    // ── REVERSE A PAYMENT ─────────────────────────────────────────────────────────

    public function test_a_payment_can_be_reversed_with_a_reason_and_the_balance_comes_back(): void
    {
        $this->rate();
        $finance = $this->user('finance');
        Sanctum::actingAs($finance);
        $doc = $this->issue($this->make());
        $total = (float) $doc->invoice_amount;
        $this->pay($doc, $total)->assertSuccessful();
        $payment = RegisterPayment::where('patent_invoice_in_id', $doc->id)->firstOrFail();
        $this->assertSame('Confirmed', $doc->fresh()->payment_status);

        $this->postJson("/api/pending-payments/payments/{$payment->id}/reverse", [])->assertStatus(422);                       // reason is required
        $this->postJson("/api/pending-payments/payments/{$payment->id}/reverse", ['reason' => 'abc'])->assertStatus(422);      // too short
        $this->postJson("/api/pending-payments/payments/{$payment->id}/reverse", ['reason' => 'Entered against the wrong invoice'])->assertOk();

        $fresh = $doc->fresh();
        $this->assertEqualsWithDelta($total, (float) $fresh->balance_due, 0.01);
        $this->assertNotSame('Confirmed', $fresh->payment_status);
        $this->assertNotNull($payment->fresh()->voided_at);
        $this->assertSame($finance->id, (int) $payment->fresh()->voided_by_id);
        $this->assertSame('Entered against the wrong invoice', $payment->fresh()->void_reason);
        $this->assertSame(1, AuditLog::where('action', 'payment_reversed')->where('subject_id', $payment->id)->count());

        $this->postJson("/api/pending-payments/payments/{$payment->id}/reverse", ['reason' => 'Second attempt here'])->assertStatus(422);   // already reversed
        $this->pay($doc->fresh(), $total)->assertSuccessful();                                                                       // it can be paid again, correctly
    }

    public function test_reversing_one_of_two_payments_leaves_the_other_in_place(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('partner'));
        $doc = $this->issue($this->make());
        $total = (float) $doc->invoice_amount;
        $this->pay($doc, 300)->assertSuccessful();
        $second = $this->pay($doc->fresh(), 200)->assertSuccessful()->json('payment_id');

        $this->postJson("/api/pending-payments/payments/{$second}/reverse", ['reason' => 'Bank rejected the wire'])->assertOk();
        $fresh = $doc->fresh();
        $this->assertEqualsWithDelta($total - 300, (float) $fresh->balance_due, 0.01);
        $this->assertSame('Partially Paid', $fresh->payment_status);
    }

    public function test_payments_of_a_document_are_listed_with_reversed_ones_marked(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->issue($this->make());
        $a = $this->pay($doc, 100)->json('payment_id');
        $this->pay($doc->fresh(), 50)->assertSuccessful();
        $this->postJson("/api/pending-payments/payments/{$a}/reverse", ['reason' => 'Wrong invoice'])->assertOk();

        $r = $this->getJson("/api/usd-billing/documents/{$doc->id}/payments")->assertOk();
        $this->assertCount(2, $r->json());
        $this->assertSame([true, false], collect($r->json())->map(fn ($p) => $p['voided_at'] !== null)->sortDesc()->values()->all());
    }

    public function test_only_people_who_may_mark_paid_can_reverse_and_a_closed_month_blocks_it(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $doc = $this->issue($this->make());
        $this->pay($doc, 100)->assertSuccessful();
        $payment = RegisterPayment::where('patent_invoice_in_id', $doc->id)->firstOrFail();

        foreach (['associate', 'manager', 'client'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->postJson("/api/pending-payments/payments/{$payment->id}/reverse", ['reason' => 'Not allowed here'])->assertForbidden();
        }

        $month = now()->subMonths(2);
        $payment->update(['payment_date' => $month->copy()->startOfMonth()->addDays(3)->toDateString()]);
        Sanctum::actingAs($this->user('finance'));
        $this->postJson('/api/finance/controls/lock/'.$month->format('Y-m'))->assertOk();
        $this->postJson("/api/pending-payments/payments/{$payment->id}/reverse", ['reason' => 'Late correction'])->assertStatus(423);
        $this->assertNull($payment->fresh()->voided_at);
    }

    // ── LIST ──────────────────────────────────────────────────────────────────────

    public function test_the_usd_register_filters_by_type_and_status(): void
    {
        $this->rate();
        Sanctum::actingAs($this->user('finance'));
        $inv = $this->issue($this->make());
        $quote = $this->make('quote');
        $this->make('invoice', [], $this->project('617Y'));   // a Draft invoice on another client

        $r = $this->getJson('/api/patent-invoices/in?currency_group=usd&type=quote')->assertOk();
        $this->assertSame([$quote->id], collect($r->json('data'))->pluck('id')->all());
        $r = $this->getJson('/api/patent-invoices/in?currency_group=usd&type=invoice&status=Sent')->assertOk();
        $this->assertSame([$inv->id], collect($r->json('data'))->pluck('id')->all());
        $this->assertSame('Sent', $r->json('data.0.status'));
    }
}
