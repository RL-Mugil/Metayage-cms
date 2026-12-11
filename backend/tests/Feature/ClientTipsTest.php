<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientTip;
use App\Models\DocketDeadline;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ClientTipsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => "U{$n}", 'email' => "u{$n}@tips.test", 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function clientWithMatter(bool $portal = true): array
    {
        static $c = 0;
        $c++;
        $client = Client::create(['company_name' => "Tip Client {$c}", 'client_code' => "T0{$c}M", 'entity_type' => 'Corporation', 'industry' => 'Tech',
            'status' => 'Active', 'portal_enabled' => $portal]);
        $project = Project::create(['project_code' => "TIP{$c}", 'docket_number' => "TIP{$c}INNAP", 'project_name' => 'National phase', 'project_type' => 'Patent',
            'client_id' => $client->id, 'status' => 'Active']);

        return [$client, $project];
    }

    public function test_drafts_one_tip_per_group_and_window_from_open_deadlines(): void
    {
        [$client, $project] = $this->clientWithMatter();
        DocketDeadline::create(['project_id' => $project->id, 'title' => 'National phase entry in India', 'due_date' => now()->addDays(20), 'status' => 'Open']);
        DocketDeadline::create(['project_id' => $project->id, 'title' => 'National phase entry in US', 'due_date' => now()->addDays(25), 'status' => 'Open']);
        DocketDeadline::create(['project_id' => $project->id, 'title' => 'Hearing before Controller', 'due_date' => now()->addDays(60), 'status' => 'Open']);
        DocketDeadline::create(['project_id' => $project->id, 'title' => 'National phase entry far away', 'due_date' => now()->addDays(300), 'status' => 'Open']);
        DocketDeadline::create(['project_id' => $project->id, 'title' => 'National phase entry done', 'due_date' => now()->addDays(10), 'status' => 'Completed']);

        $this->artisan('tips:generate')->assertSuccessful();

        $tips = ClientTip::where('client_id', $client->id)->orderBy('rule')->get();
        $this->assertCount(2, $tips);
        $np = $tips->firstWhere('rule', 'national_phase');
        $this->assertSame(30, $np->window_days);
        $this->assertCount(2, $np->items);
        $this->assertSame('draft', $np->status);
        $this->assertSame(90, $tips->firstWhere('rule', 'hearing')->window_days);
    }

    public function test_does_not_draft_again_within_the_repeat_period_and_skips_clients_without_a_portal(): void
    {
        [$client, $project] = $this->clientWithMatter();
        [, $other] = $this->clientWithMatter(false);
        foreach ([$project, $other] as $p) {
            DocketDeadline::create(['project_id' => $p->id, 'title' => 'National phase entry', 'due_date' => now()->addDays(20), 'status' => 'Open']);
        }

        $this->artisan('tips:generate')->assertSuccessful();
        $this->artisan('tips:generate')->assertSuccessful();

        $this->assertSame(1, ClientTip::count());
        $this->assertSame($client->id, ClientTip::first()->client_id);
    }

    public function test_nothing_reaches_the_client_until_staff_approve(): void
    {
        // Fake only the live broadcast: faking every event would skip the model hooks that stamp firm_id.
        Event::fake([\App\Events\NotificationBroadcast::class]);
        Queue::fake();
        [$client, $project] = $this->clientWithMatter();
        $portalUser = $this->user('client');
        $client->update(['portal_user_id' => $portalUser->id]);
        DocketDeadline::create(['project_id' => $project->id, 'title' => 'National phase entry', 'due_date' => now()->addDays(20), 'status' => 'Open']);
        $this->artisan('tips:generate')->assertSuccessful();
        $this->assertSame(0, DB::table('ip_notifications')->where('user_id', $portalUser->id)->count());

        $tip = ClientTip::first();
        $manager = $this->user('manager');
        $this->actingAs($manager)->putJson("/api/client-tips/{$tip->id}", ['title' => 'Edited title', 'body' => 'Edited body'])->assertOk();
        $this->actingAs($manager)->postJson("/api/client-tips/{$tip->id}/approve")->assertOk()->assertJsonPath('status', 'sent');

        $this->assertSame(1, DB::table('ip_notifications')->where('user_id', $portalUser->id)->where('title', 'Edited title')->count());
        // already sent: cannot be approved or edited again
        $this->actingAs($manager)->postJson("/api/client-tips/{$tip->id}/approve")->assertNotFound();
    }

    public function test_clients_and_non_management_staff_cannot_see_or_use_the_queue(): void
    {
        [$client] = $this->clientWithMatter();
        $tip = ClientTip::create(['client_id' => $client->id, 'rule' => 'renewals', 'window_days' => 30, 'dedupe_key' => 'x', 'title' => 'T', 'body' => 'B', 'status' => 'draft']);

        foreach (['client', 'associate', 'finance'] as $role) {
            $u = $this->user($role);
            $this->actingAs($u)->getJson('/api/client-tips')->assertForbidden();
            $this->actingAs($u)->postJson("/api/client-tips/{$tip->id}/approve")->assertForbidden();
        }
        $this->assertSame('draft', $tip->fresh()->status);
    }

    public function test_paralegals_and_client_managers_see_only_their_own_clients_tips(): void
    {
        [$mine] = $this->clientWithMatter();
        $other = Client::create(['company_name' => 'Other Co', 'client_code' => '777M', 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active']);
        $make = fn ($client, $key) => ClientTip::create(['client_id' => $client->id, 'rule' => 'renewals', 'window_days' => 30, 'dedupe_key' => $key, 'title' => 'T'.$key, 'body' => 'B', 'status' => 'draft']);
        $a = $make($mine, 'a');
        $b = $make($other, 'b');

        $associate = $this->user('associate');
        $this->actingAs($associate)->getJson('/api/client-tips')->assertForbidden();
        $mine->update(['account_manager_id' => $associate->id]);   // now a client manager
        $r = $this->actingAs($associate)->getJson('/api/client-tips')->assertOk();
        $this->assertSame([$a->id], collect($r->json('data'))->pluck('id')->all());
        $this->actingAs($associate)->postJson("/api/client-tips/{$b->id}/dismiss")->assertNotFound();

        $paralegal = $this->user('paralegal');
        $this->actingAs($paralegal)->getJson('/api/client-tips')->assertOk();
        $this->actingAs($this->user('partner'))->getJson('/api/client-tips')->assertOk()->assertJsonCount(2, 'data');
    }
}
