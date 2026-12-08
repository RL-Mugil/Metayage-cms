<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ComplianceItem;
use App\Models\ExternalSyncProposal;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Models\User;
use App\Services\ComplianceSyncService;
use App\Services\ComplianceVerifier;
use App\Services\Epo\EpoNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** EPO changes reach Approvals and notifications; Compliance shows only what can be trusted. */
class EpoApprovalsAndComplianceTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, ?string $name = null): User
    {
        $name ??= $role;

        return User::create(['name' => $name, 'email' => $name.'@t.test', 'password' => bcrypt('x'), 'role' => $role, 'status' => 'Active']);
    }

    private int $seq = 0;

    private function epCase(?User $manager = null, string $office = 'EP'): array
    {
        $n = ++$this->seq;
        $client = Client::create(['client_code' => '94'.$n.'M', 'client_type' => 'organization', 'legal_name' => 'Agni', 'company_name' => 'Agni', 'nationality' => 'India', 'status' => 'Active']);
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => 'EP2184778'.$n.'.8', 'jurisdiction' => $office, 'legal_status' => 'Pending', 'title' => 'Engine', 'filing_date' => '2021-07-01']);
        $project = Project::create(['client_id' => $client->id, 'project_name' => 'Engine', 'project_code' => 'PRJ-2026-9600'.$n, 'docket_number' => '94'.$n.'M003EPCPT', 'invention_number' => '003',
            'project_type' => 'Patent', 'service_code' => 'CPT', 'patent_office_code' => $office, 'status' => 'Filed', 'patent_application_id' => $app->id, 'assigned_manager_id' => $manager?->id]);

        return [$app, $project];
    }

    private function grantProposal(PatentApplication $app, Project $project): ExternalSyncProposal
    {
        return ExternalSyncProposal::create(['project_id' => $project->id, 'patent_application_id' => $app->id, 'source' => 'epo_ops', 'kind' => 'event', 'event_type' => 'granted',
            'proposed_date' => '2025-07-23', 'reference' => 'EP4263358B1', 'payload' => ['project_ids' => [$project->id], 'epo_number' => '4263358'], 'status' => 'pending', 'fetched_at' => now()]);
    }

    public function test_epo_changes_appear_in_approvals_for_admin_partner_and_case_manager_only(): void
    {
        $manager = $this->user('manager', 'cm');
        $other = $this->user('manager', 'other');
        [$app, $project] = $this->epCase($manager);
        $this->grantProposal($app, $project);

        foreach (['super_admin', 'partner'] as $role) {
            Sanctum::actingAs($this->user($role));
            $rows = collect($this->getJson('/api/approvals?per_page=50')->assertOk()->json('data'))->where('type', 'EpoSync');
            $this->assertCount(1, $rows, $role);
            $this->assertTrue($rows->first()['can_resolve']);
        }
        Sanctum::actingAs($manager);
        $this->assertCount(1, collect($this->getJson('/api/approvals?per_page=50')->json('data'))->where('type', 'EpoSync'));
        Sanctum::actingAs($other);
        $this->assertCount(0, collect($this->getJson('/api/approvals?per_page=50')->json('data'))->where('type', 'EpoSync'));
        $this->postJson('/api/approvals/resolve', ['type' => 'EpoSync', 'id' => ExternalSyncProposal::first()->id, 'action' => 'Approved'])->assertStatus(403);
    }

    public function test_approving_a_grant_in_approvals_updates_the_case_and_tells_every_staff_member_once(): void
    {
        $manager = $this->user('manager', 'cm');
        $associate = $this->user('associate', 'assoc');
        $client = $this->user('client', 'cl');
        [$app, $project] = $this->epCase($manager);
        $p = $this->grantProposal($app, $project);

        Sanctum::actingAs($manager);
        $this->postJson('/api/approvals/resolve', ['type' => 'EpoSync', 'id' => $p->id, 'action' => 'Approved'])->assertOk();
        $this->assertSame('2025-07-23', $app->fresh()->grant_date->toDateString());
        $this->assertSame('approved', $p->fresh()->status);
        $this->assertSame(1, DB::table('ip_notifications')->where('user_id', $associate->id)->where('title', 'like', 'Grant!%')->count());
        $this->assertSame(0, DB::table('ip_notifications')->where('user_id', $client->id)->count());
        $this->postJson('/api/approvals/resolve', ['type' => 'EpoSync', 'id' => $p->id, 'action' => 'Approved'])->assertStatus(422);
        $this->assertSame(1, DB::table('ip_notifications')->where('user_id', $associate->id)->where('title', 'like', 'Grant!%')->count());
    }

    public function test_rejecting_through_approvals_is_audited_and_changes_nothing(): void
    {
        [$app, $project] = $this->epCase();
        $p = $this->grantProposal($app, $project);
        Sanctum::actingAs($this->user('partner'));
        $this->postJson('/api/approvals/resolve', ['type' => 'EpoSync', 'id' => $p->id, 'action' => 'Rejected', 'comment' => 'wrong'])->assertOk();
        $this->assertSame('rejected', $p->fresh()->status);
        $this->assertNull($app->fresh()->grant_date);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'PatentApplication', 'subject_id' => $app->id]);
    }

    public function test_waiting_proposals_notify_approvers_and_case_manager_once_per_proposal(): void
    {
        $manager = $this->user('manager', 'cm');
        $admin = $this->user('super_admin');
        $partner = $this->user('partner');
        $associate = $this->user('associate');
        [$app, $project] = $this->epCase($manager);
        $this->grantProposal($app, $project);

        $this->assertSame(3, EpoNotifier::proposalsWaiting());
        $this->assertSame(0, EpoNotifier::proposalsWaiting(), 'a second run announces nothing new');
        foreach ([$manager, $admin, $partner] as $u) {
            $this->assertSame(1, DB::table('ip_notifications')->where('user_id', $u->id)->where('title', 'EPO update needs your approval')->count());
        }
        $this->assertSame(0, DB::table('ip_notifications')->where('user_id', $associate->id)->count());
    }

    public function test_classification_rules(): void
    {
        $future = Carbon::today()->addDays(40);
        $past = Carbon::today()->subDays(40);
        $this->assertSame('invalid', ComplianceVerifier::classify('renewal_schedule', 'US', false, $past)[0]);
        $this->assertSame('rule', ComplianceVerifier::classify('renewal_schedule', 'US', true, $future)[0]);
        $this->assertSame('verified', ComplianceVerifier::classify('renewal_schedule', 'EP', false, $past)[0]);
        $this->assertSame('unverified', ComplianceVerifier::classify('renewal_schedule', 'IN', false, $past)[0]);
        $this->assertSame('rule', ComplianceVerifier::classify('renewal_schedule', 'GB', false, $future)[0]);
        $this->assertSame('manual', ComplianceVerifier::classify('project_hard_deadline', 'IN', false, $past)[0]);
    }

    private function renewal(PatentApplication $app, int $year, Carbon $due, ?string $label = null): RenewalSchedule
    {
        return RenewalSchedule::create(['patent_application_id' => $app->id, 'renewal_year' => $year, 'due_date' => $due->toDateString(), 'status' => 'Unpaid', 'label' => $label]);
    }

    public function test_compliance_list_hides_unverified_invalid_and_far_items_and_verify_marks_paid(): void
    {
        [$app, $project] = $this->epCase(null, 'GB');
        $this->renewal($app, 5, Carbon::today()->addDays(10));      // near, by rule -> shown
        $this->renewal($app, 6, Carbon::today()->subDays(30));      // past due, no proof -> needs verification
        $this->renewal($app, 7, Carbon::today()->addDays(400));     // far -> hidden by default
        [$usApp] = $this->epCase(null, 'US');
        $this->renewal($usApp, 4, Carbon::today()->subDays(100));   // US annual row -> invalid

        (new ComplianceSyncService())->sync();
        $admin = $this->user('super_admin');
        Sanctum::actingAs($admin);

        $default = collect($this->getJson('/api/compliance?per_page=50')->assertOk()->json('data'));
        $this->assertCount(1, $default);
        $this->assertSame('rule', $default->first()['verification']);

        $needs = collect($this->getJson('/api/compliance?tab=needs_verification')->json('data'));
        $this->assertCount(1, $needs);
        $this->assertSame(1, $this->getJson('/api/compliance/stats')->json('unverified'));
        $this->assertCount(2, $this->getJson('/api/compliance?show_all=1')->json('data'));

        $this->postJson('/api/compliance/'.$needs->first()['id'].'/verify', ['action' => 'paid', 'paid_on' => '2026-11-30'])->assertOk();
        $this->assertSame('Paid', RenewalSchedule::where('renewal_year', 6)->first()->status);
        $this->assertCount(0, $this->getJson('/api/compliance?tab=needs_verification')->json('data'));
        $this->assertSame(0, ComplianceItem::where('verification', 'invalid')->where('status', 'Resolved')->count());
    }

    public function test_verify_is_restricted_to_decision_makers(): void
    {
        [$app] = $this->epCase(null, 'IN');
        $this->renewal($app, 3, Carbon::today()->subDays(10));
        (new ComplianceSyncService())->sync();
        $item = ComplianceItem::firstOrFail();
        Sanctum::actingAs($this->user('associate'));
        $this->postJson("/api/compliance/{$item->id}/verify", ['action' => 'paid'])->assertStatus(403);
    }

    public function test_epo_sync_is_scheduled_at_8am_and_4pm_india_time(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'epo:sync'));
        $this->assertEqualsCanonicalizing(['0 8 * * *', '0 16 * * *'], $events->map(fn ($e) => $e->expression)->values()->all());
        $this->assertSame(['Asia/Kolkata'], $events->map(fn ($e) => (string) $e->timezone)->unique()->values()->all());
    }
}
