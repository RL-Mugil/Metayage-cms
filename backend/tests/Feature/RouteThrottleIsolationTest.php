<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A plain throttle:N,M is counted per user across EVERY route that uses one, including the whole API's
 * throttle:120,1, so ordinary page traffic used up the small per-route limits ("Too Many Attempts").
 * Each route-level limit now has its own prefix and so its own counter.
 */
class RouteThrottleIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_ordinary_traffic_does_not_use_up_a_small_route_limit(): void
    {
        Sanctum::actingAs(User::create(['name' => 'Admin', 'email' => 'admin@thr.test', 'password' => bcrypt('password'), 'role' => 'super_admin', 'status' => 'Active']));
        foreach (range(1, 40) as $i) {
            $this->getJson('/api/settings/switches')->assertOk();
        }

        // throttle:10,1 and throttle:20,1 routes: whatever they answer, it must not be 429.
        $this->assertNotSame(429, $this->postJson('/api/ai/icon')->getStatusCode());
        $this->assertNotSame(429, $this->getJson('/api/finance/tally-export')->getStatusCode());
        $this->assertNotSame(429, $this->postJson('/api/salary-management/import')->getStatusCode());
    }

    public function test_a_small_route_limit_still_limits_that_route(): void
    {
        Sanctum::actingAs(User::create(['name' => 'Admin', 'email' => 'admin2@thr.test', 'password' => bcrypt('password'), 'role' => 'super_admin', 'status' => 'Active']));
        $statuses = [];
        foreach (range(1, 12) as $i) {
            $statuses[] = $this->postJson('/api/ai/icon')->getStatusCode();
        }

        $this->assertContains(429, $statuses);   // the 11th and 12th attempt are refused
        $this->assertNotSame(429, $statuses[0]);
    }
}
