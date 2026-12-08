<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use App\Services\Analytics\TurnaroundBenchmarks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TurnaroundBenchmarksTest extends TestCase
{
    use RefreshDatabase;

    private function stage(string $office, string $name, int $days, ?string $startSource = 'manual', ?string $endSource = 'manual'): void
    {
        static $n = 0;
        $n++;
        $client = Client::first() ?? Client::create(['company_name' => 'TB Client', 'client_code' => 'TB1M', 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active']);
        $project = Project::create(['project_code' => "TB{$n}", 'docket_number' => "TB{$n}{$office}PAT", 'project_name' => 'M', 'project_type' => 'Patent',
            'client_id' => $client->id, 'status' => 'Active', 'patent_office_code' => $office, 'service_code' => 'PAT']);
        $end = now()->subDays(10);
        DB::table('project_stages')->insert(['project_id' => $project->id, 'stage_name' => $name, 'sequence_order' => 1, 'status' => 'Completed',
            'actual_start_at' => $end->copy()->subDays($days), 'actual_end_at' => $end, 'start_source' => $startSource, 'end_source' => $endSource,
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_percentile_interpolates(): void
    {
        $this->assertSame(30.0, TurnaroundBenchmarks::percentile([10, 20, 30, 40, 50], 50));
        $this->assertSame(20.0, TurnaroundBenchmarks::percentile([10, 20, 30, 40, 50], 25));
        $this->assertSame(46.0, TurnaroundBenchmarks::percentile([10, 20, 30, 40, 50], 90));
        $this->assertSame(7.0, TurnaroundBenchmarks::percentile([7], 90));
    }

    public function test_benchmarks_skip_auto_dated_rows_and_small_samples(): void
    {
        foreach ([10, 20, 30, 40, 50] as $d) {
            $this->stage('IN', 'Examination', $d);
        }
        $this->stage('IN', 'Examination', 500, 'auto', 'auto');     // auto-dated: ignored
        foreach ([5, 6, 7] as $d) {
            $this->stage('US', 'Filing', $d);                       // only 3 samples: not stored
        }

        $stored = app(TurnaroundBenchmarks::class)->refresh();

        $this->assertSame(1, $stored);
        $row = DB::table('analytics_turnaround')->first();
        $this->assertSame('IN', $row->office);
        $this->assertSame(5, $row->samples);
        $this->assertEquals(30.0, (float) $row->median_days);
        $this->assertEquals(46.0, (float) $row->p90_days);
    }

    public function test_aliases_group_renamed_stages_together(): void
    {
        DB::table('stage_name_aliases')->insert(['alias' => 'first exam', 'canonical' => 'Examination', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([10, 20, 30] as $d) {
            $this->stage('IN', 'Examination', $d);
        }
        foreach ([40, 50] as $d) {
            $this->stage('IN', 'First  Exam', $d);
        }

        $rows = app(TurnaroundBenchmarks::class)->compute();

        $this->assertCount(1, $rows);
        $this->assertSame(5, $rows->first()['samples']);
    }

    public function test_endpoint_is_for_management_roles_only(): void
    {
        $mk = fn (string $role) => User::create(['name' => $role, 'email' => "{$role}@tb.test", 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);

        $this->actingAs($mk('manager'))->getJson('/api/analytics/turnaround')->assertOk()->assertJsonStructure(['data', 'quality', 'min_samples']);
        $this->actingAs($mk('client'))->getJson('/api/analytics/turnaround')->assertForbidden();
        $this->actingAs($mk('associate'))->getJson('/api/analytics/turnaround')->assertForbidden();
    }
}
