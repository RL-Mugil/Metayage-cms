<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Models\User;
use App\Support\DocketRules;
use App\Support\RenewalPaymentState;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RenewalRowTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $role.'@test.local', 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    /** @return array{0: Project, 1: PatentApplication, 2: RenewalSchedule} */
    private function renewalCase(): array
    {
        $client = Client::create(['company_name' => 'Test Client', 'client_code' => 'C01M', 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active']);
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => '2021000001', 'jurisdiction' => 'IN', 'filing_date' => '2021-03-24', 'legal_status' => 'Granted']);
        $project = Project::create(['project_code' => 'C01M001INREN', 'docket_number' => 'C01M001INREN', 'project_name' => 'Renewal', 'client_id' => $client->id,
            'project_type' => 'Patent', 'patent_office_code' => 'IN', 'service_code' => 'REN', 'status' => 'Open', 'patent_application_id' => $app->id]);
        $row = RenewalSchedule::create(['patent_application_id' => $app->id, 'renewal_year' => 6, 'due_date' => '2026-03-24', 'computed_due_date' => '2026-03-24',
            'grace_ends_on' => '2026-09-24', 'status' => 'Unpaid']);

        return [$project, $app, $row];
    }

    public function test_manual_due_date_is_locked_and_survives_recalculation_then_unlock_restores_it(): void
    {
        Sanctum::actingAs($this->user('partner'));
        [, $app, $row] = $this->renewalCase();

        $this->patchJson("/api/docket/renewals/{$row->id}/due-date", ['due_date' => '2026-06-30', 'reason' => 'Client asked for later'])->assertOk();
        $row->refresh();
        $this->assertTrue($row->due_date_locked);
        $this->assertSame('manual', $row->due_date_source);
        $this->assertSame('2026-06-30', $row->due_date->toDateString());

        // The rules re-run (grant event, daily sync): the manual date stays, the calculated one is remembered.
        DocketRules::generateRenewalSchedule($app->fresh(), Carbon::parse('2023-12-05'), 'IN');
        $row->refresh();
        $this->assertSame('2026-06-30', $row->due_date->toDateString());
        $this->assertSame('2026-03-24', $row->computed_due_date->toDateString());

        $this->postJson("/api/docket/renewals/{$row->id}/unlock")->assertOk();
        $row->refresh();
        $this->assertFalse($row->due_date_locked);
        $this->assertSame('2026-03-24', $row->due_date->toDateString());
        $this->assertSame(2, AuditLog::whereIn('action', ['renewal_due_date_set', 'renewal_due_date_unlocked'])->count());
    }

    public function test_mark_paid_records_details_settles_audit_and_bumps_dashboard_cache_and_undo_reverses(): void
    {
        Sanctum::actingAs($this->user('partner'));
        [, , $row] = $this->renewalCase();
        $before = (int) Cache::get('dashboard_v', 0);

        $this->postJson("/api/docket/renewals/{$row->id}/paid", ['paid_date' => '2026-03-01', 'amount' => 4400, 'currency' => 'INR', 'reference' => 'CBR-123'])
            ->assertOk()->assertJsonPath('status', 'Paid');
        $row->refresh();
        $this->assertSame('Paid', $row->status);
        $this->assertSame('CBR-123', $row->payment_reference);
        $this->assertSame('paid', RenewalPaymentState::for($row));
        $this->assertGreaterThan($before, (int) Cache::get('dashboard_v', 0));
        $this->assertDatabaseHas('audit_logs', ['action' => 'renewal_year_paid']);
        $this->assertDatabaseHas('docket_events', ['event_type' => 'renewal_fee_paid']);

        $this->postJson("/api/docket/renewals/{$row->id}/paid", ['paid_date' => '2026-03-02'])->assertUnprocessable();

        $this->postJson("/api/docket/renewals/{$row->id}/unpaid", ['reason' => 'Entered on the wrong year'])->assertOk();
        $row->refresh();
        $this->assertSame('Unpaid', $row->status);
        $this->assertNull($row->payment_reference);
        $this->assertDatabaseHas('audit_logs', ['action' => 'renewal_year_unpaid']);
    }

    public function test_client_cannot_change_a_renewal(): void
    {
        [, , $row] = $this->renewalCase();
        Sanctum::actingAs($this->user('client'));

        $this->postJson("/api/docket/renewals/{$row->id}/paid", ['paid_date' => '2026-03-01'])->assertForbidden();
        $this->patchJson("/api/docket/renewals/{$row->id}/due-date", ['due_date' => '2026-06-30', 'reason' => 'nope'])->assertForbidden();
        $this->assertSame('Unpaid', $row->fresh()->status);
    }

    public function test_bulk_mark_paid_is_all_or_nothing(): void
    {
        Sanctum::actingAs($this->user('partner'));
        [, $app, $row] = $this->renewalCase();
        $second = RenewalSchedule::create(['patent_application_id' => $app->id, 'renewal_year' => 7, 'due_date' => '2027-03-24', 'status' => 'Unpaid']);

        $this->postJson('/api/renewals/bulk-paid', ['items' => [
            ['id' => $row->id, 'paid_date' => '2026-03-01'],
            ['id' => $second->id, 'paid_date' => '2999-01-01'],   // in the future: rejected
        ]])->assertUnprocessable();
        $this->assertSame('Unpaid', $row->fresh()->status);

        $this->postJson('/api/renewals/bulk-paid', ['items' => [['id' => $row->id, 'paid_date' => '2026-03-01'], ['id' => $second->id, 'paid_date' => '2026-03-01']]])
            ->assertOk()->assertJsonPath('paid', 2);
    }

    public function test_payment_state_follows_quote_and_invoice(): void
    {
        [, , $row] = $this->renewalCase();
        $this->assertSame('not_raised', RenewalPaymentState::for($row->fresh(['invoice', 'decision'])));

        $quote = \App\Models\PatentInvoiceIn::create(['type' => 'quote', 'status' => 'Sent', 'payment_status' => 'Pending', 'client_id' => $row->application->client_id, 'invoice_amount' => 4400]);
        $row->update(['patent_invoice_in_id' => $quote->id]);
        $this->assertSame('quote_sent', RenewalPaymentState::for($row->fresh(['invoice', 'decision'])));

        $quote->update(['type' => 'invoice', 'balance_due' => 4400]);
        $this->assertSame('invoiced', RenewalPaymentState::for($row->fresh(['invoice', 'decision'])));
    }

    public function test_renewal_matter_gets_only_forms_4_and_15(): void
    {
        Sanctum::actingAs($this->user('partner'));
        [$renewal] = $this->renewalCase();
        $other = Project::create(['project_code' => 'C01M002INFIL', 'docket_number' => 'C01M002INFIL', 'project_name' => 'Filing', 'client_id' => $renewal->client_id,
            'project_type' => 'Patent', 'patent_office_code' => 'IN', 'service_code' => 'FIL', 'status' => 'Open']);

        $this->postJson("/api/projects/{$renewal->id}/ipo-forms/form18/generate", [])->assertNotFound();
        $this->postJson("/api/projects/{$other->id}/ipo-forms/form4/generate", [])->assertNotFound();
        $this->post("/api/projects/{$renewal->id}/ipo-forms/form4/generate", ['months' => 2, 'reasons' => 'Client instruction delayed'])->assertOk();
        $this->post("/api/projects/{$renewal->id}/ipo-forms/form15/generate", ['reasons' => 'Oversight'])->assertOk();
    }

    public function test_workspace_exposes_payment_state_and_late_info(): void
    {
        Sanctum::actingAs($this->user('partner'));
        [$project, , $row] = $this->renewalCase();
        $row->update(['due_date' => now()->subDays(40)->toDateString(), 'grace_ends_on' => now()->addDays(140)->toDateString()]);

        $data = app(\App\Services\MatterWorkspaceService::class)->build($project->fresh(), $this->user('super_admin'));
        $next = $data['renewal']['next'];
        $this->assertSame('not_raised', $next['payment_state']);
        $this->assertSame(2, $next['late']['months_late']);
        $this->assertTrue($next['late']['in_extension']);
        $this->assertSame(1, $data['renewal']['overdue']);
    }
}
