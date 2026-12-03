<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DocketDeadline;
use App\Models\Project;
use App\Models\ProjectStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Statutory deadline risk": totals, the split between us and the client, and "unreviewed" read as "being verified" by a client. */
class DeadlineRiskTest extends TestCase
{
    use RefreshDatabase;

    private User $partner;

    private User $client;

    private Project $withClient;

    private Project $withUs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partner = User::create(['name' => 'Partner', 'email' => 'p@risk.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        $this->client = User::create(['name' => 'Asha', 'email' => 'asha@risk.test', 'password' => bcrypt('password'), 'role' => 'client', 'status' => 'Active']);
        $mine = Client::create(['client_code' => '970M', 'client_type' => 'organization', 'legal_name' => 'Pi Labs', 'company_name' => 'Pi Labs',
            'nationality' => 'India', 'status' => 'Active', 'portal_enabled' => true, 'portal_user_id' => $this->client->id]);
        $make = fn (string $docket, string $stage) => tap(Project::create(['client_id' => $mine->id, 'project_name' => 'Case '.$docket, 'project_code' => 'PRJ-'.$docket,
            'docket_number' => $docket, 'project_type' => 'Patent', 'service_code' => 'CPT', 'patent_office_code' => 'IN', 'status' => 'In Progress']),
            fn (Project $p) => ProjectStage::create(['project_id' => $p->id, 'stage_name' => $stage, 'status' => 'In Progress', 'sequence_order' => 1, 'duration_days' => 10]));
        $this->withClient = $make('970M001INCPT', 'Claims Shared');      // the client must review the claims
        $this->withUs = $make('970M002INFER', 'Drafting');                 // our drafting work

        DocketDeadline::create(['project_id' => $this->withClient->id, 'title' => 'Approve claims', 'due_date' => now()->subDays(3)->toDateString(), 'status' => 'Open', 'risk_level' => 'High', 'review_status' => 'Approved']);
        DocketDeadline::create(['project_id' => $this->withUs->id, 'title' => 'File complete specification', 'due_date' => now()->subDays(1)->toDateString(), 'status' => 'Open', 'risk_level' => 'Critical', 'review_status' => 'Unreviewed']);
        DocketDeadline::create(['project_id' => $this->withUs->id, 'title' => 'Reply to FER', 'due_date' => now()->addDays(3)->toDateString(), 'status' => 'Open', 'risk_level' => 'Critical', 'review_status' => 'Unreviewed']);
        DocketDeadline::create(['project_id' => $this->withUs->id, 'title' => 'Already superseded', 'due_date' => now()->subDays(9)->toDateString(), 'status' => 'Open', 'supersession_status' => 'Superseded']);
        DocketDeadline::create(['project_id' => $this->withUs->id, 'title' => 'Done', 'due_date' => now()->subDays(9)->toDateString(), 'status' => 'Completed']);
    }

    public function test_deadline_risk_is_split_between_us_and_the_client(): void
    {
        Sanctum::actingAs($this->partner);
        $risk = $this->getJson('/api/dashboard/metrics')->assertOk()->json('metrics.deadline_risk');

        $this->assertSame(2, $risk['overdue']);                                   // superseded and completed ones do not count
        $this->assertSame(1, $risk['by_owner']['overdue']['client']);
        $this->assertSame(1, $risk['by_owner']['overdue']['us']);
        $this->assertSame(1, $risk['next_7_days']);
        $this->assertSame(2, $risk['unreviewed']);
        $this->assertSame(2, $risk['critical']);
        $this->assertSame(2, $risk['unreviewed_detail']['count']);
        $this->assertSame(1, $risk['unreviewed_detail']['due_30_days']);
        $this->assertSame(now()->addDays(3)->toDateString(), $risk['next_due']);
    }

    public function test_the_drill_filters_by_owner_and_a_client_sees_unreviewed_as_being_verified(): void
    {
        Sanctum::actingAs($this->partner);
        $mine = $this->getJson('/api/dashboard/deadlines?bucket=overdue&owner=client')->assertOk()->json();
        $this->assertSame(['Approve claims'], array_column($mine, 'title'));
        $ours = $this->getJson('/api/dashboard/deadlines?bucket=overdue&owner=us')->assertOk()->json();
        $this->assertSame(['File complete specification'], array_column($ours, 'title'));
        $this->assertSame('Unreviewed', $ours[0]['review_status']);

        Sanctum::actingAs($this->client);
        $rows = $this->getJson('/api/dashboard/deadlines?bucket=unreviewed')->assertOk()->json();
        $this->assertCount(2, $rows);
        $this->assertSame(['Being verified'], array_values(array_unique(array_column($rows, 'review_status'))));
        $this->assertSame('Complete patent application', $this->getJson('/api/dashboard/deadlines?bucket=overdue')->json('0.service.label'));
    }
}
