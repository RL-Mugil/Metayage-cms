<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DocketDeadline;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Analytics\CapacityForecast;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CapacityForecastTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $today;      // a Monday

    private User $eng;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = CarbonImmutable::parse('2027-03-01');
        $this->eng = $this->user('associate', 'eng@cap.test');
        $client = Client::create(['client_code' => '951M', 'client_type' => 'organization', 'legal_name' => 'Cap Co', 'company_name' => 'Cap Co', 'nationality' => 'India', 'status' => 'Active']);
        $this->project = Project::create(['project_code' => 'CAP1', 'docket_number' => 'CAP1', 'client_id' => $client->id, 'project_type' => 'Patent', 'project_name' => 'M',
            'status' => 'Open', 'service_code' => 'FER', 'patent_engineer_id' => $this->eng->id]);
    }

    private function user(string $role, string $email): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $email, 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function task(string $due, float $estimate, ?float $actual = 0): void
    {
        Task::create(['project_id' => $this->project->id, 'title' => 'T', 'assignee_id' => $this->eng->id, 'priority' => 'Normal', 'due_date' => $due, 'status' => 'In Progress',
            'estimated_hours' => $estimate, 'actual_hours' => $actual]);
    }

    private function week(int $i, ?int $userId = null)
    {
        return app(CapacityForecast::class)->compute($this->today)->where('user_id', $userId ?? $this->eng->id)->values()->get($i);
    }

    public function test_working_days_drop_holidays_and_approved_leave(): void
    {
        $week = CarbonImmutable::parse('2027-03-01');

        $this->assertSame([5, 0], CapacityForecast::workingDays($week, [], []));
        $this->assertSame([4, 0], CapacityForecast::workingDays($week, ['2027-03-03' => true], []));
        $this->assertSame([2, 3], CapacityForecast::workingDays($week, [], [['2027-03-02', '2027-03-04']]));
        $this->assertSame([3, 1], CapacityForecast::workingDays($week, ['2027-03-01' => true], [['2027-02-25', '2027-03-02']]));
    }

    public function test_tasks_fill_their_due_week_and_overdue_work_lands_in_week_one(): void
    {
        $this->task('2027-03-03', 20);          // week 1
        $this->task('2027-02-10', 10, 4);       // overdue, 6 h left -> week 1
        $this->task('2027-03-10', 8);           // week 2
        $this->task('2027-03-04', 0);           // no estimate -> default 2 h in week 1
        $this->task('2027-12-01', 50);          // beyond the horizon: ignored

        $w1 = $this->week(0);
        $w2 = $this->week(1);

        $this->assertEquals(28.0, $w1['task_hours']);       // 20 + 6 + 2
        $this->assertEquals(8.0, $w2['task_hours']);
        $this->assertEquals(34.0, $w1['capacity_hours']);   // 40 h x 0.85
        $this->assertSame(82, $w1['utilization']);          // 28 / 34
    }

    public function test_a_deadline_brings_effort_split_between_the_week_before_and_its_due_week(): void
    {
        DocketDeadline::create(['project_id' => $this->project->id, 'title' => 'FER reply', 'due_date' => '2027-03-17', 'status' => 'Open']);   // week 3 of the forecast (index 2)

        $this->assertEquals(3.0, $this->week(1)['deadline_hours']);   // default 6 h, half the week before
        $this->assertEquals(3.0, $this->week(2)['deadline_hours']);
        $this->assertEquals(0.0, $this->week(0)['deadline_hours']);
    }

    public function test_an_overdue_deadline_is_all_in_the_first_week_and_completed_ones_are_ignored(): void
    {
        DocketDeadline::create(['project_id' => $this->project->id, 'title' => 'Late', 'due_date' => '2027-02-20', 'status' => 'Open']);
        DocketDeadline::create(['project_id' => $this->project->id, 'title' => 'Done', 'due_date' => '2027-03-02', 'status' => 'Completed']);

        $this->assertEquals(6.0, $this->week(0)['deadline_hours']);
    }

    public function test_holidays_cut_capacity_and_clients_are_not_forecast(): void
    {
        DB::table('office_holidays')->insert(['office' => 'IN', 'holiday_date' => '2027-03-03', 'name' => 'Holiday', 'created_at' => now(), 'updated_at' => now()]);
        $this->user('client', 'c@cap.test');

        $rows = app(CapacityForecast::class)->compute($this->today);

        $this->assertEquals(27.2, $this->week(0)['capacity_hours']);   // 40 x 4/5 x 0.85
        $this->assertSame([$this->eng->id], $rows->pluck('user_id')->unique()->values()->all());
        $this->assertCount(8, $rows);
    }

    public function test_overload_needs_two_hot_weeks_in_the_next_four_and_the_team_signal_counts_people_short(): void
    {
        $row = fn ($uid, $i, $util, $cap, $dem) => (object) ['user_id' => $uid, 'week_start' => $this->today->addWeeks($i)->toDateString(), 'utilization' => $util,
            'capacity_hours' => $cap, 'demand_hours' => $dem];
        $rows = collect([
            $row(1, 0, 130, 34, 44), $row(1, 1, 120, 34, 41), $row(1, 2, 60, 34, 20), $row(1, 3, 60, 34, 20),     // two hot weeks
            $row(2, 0, 130, 34, 44), $row(2, 1, 60, 34, 20), $row(2, 2, 60, 34, 20), $row(2, 3, 60, 34, 20),     // only one
            $row(1, 5, 300, 34, 99),                                                                              // beyond 4 weeks: ignored
        ]);

        $summary = CapacityForecast::summarize($rows, $this->today);

        $this->assertSame([1], array_keys($summary['overloaded']));
        $this->assertSame(272.0, $summary['team']['capacity_hours']);
        $this->assertSame(229.0, $summary['team']['demand_hours']);     // 44+41+20+20 + 44+20+20+20
        $this->assertSame(0, $summary['team']['people_short']);
    }

    public function test_endpoint_is_for_management_and_weekly_hours_need_an_employee_record(): void
    {
        app(CapacityForecast::class)->refresh($this->today);
        $mk = fn (string $role) => $this->user($role, "{$role}@capx.test");

        $this->actingAs($mk('manager'))->getJson('/api/analytics/capacity')->assertOk()->assertJsonStructure(['people', 'weeks', 'team']);
        $this->actingAs($mk('associate'))->getJson('/api/analytics/capacity')->assertForbidden();
        $this->actingAs($mk('client'))->getJson('/api/analytics/capacity')->assertForbidden();
        $this->actingAs($mk('partner'))->putJson("/api/analytics/capacity/people/{$this->eng->id}", ['weekly_capacity_hours' => 20])->assertStatus(422);
    }
}
