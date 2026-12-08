<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReadCacheTest extends TestCase
{
    use RefreshDatabase;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->calls = 0;

        // Stand-ins for a heavy dashboard endpoint, a failing one, a write and a quiet (non-business) write.
        Route::middleware(['api', 'auth:sanctum', 'read.cache:60'])->get('/api/_rc/heavy', function (\Illuminate\Http\Request $r) {
            $this->calls++;

            return response()->json(['n' => $this->calls, 'who' => $r->user()->id, 'q' => $r->query('range')]);
        });
        Route::middleware(['api', 'auth:sanctum', 'read.cache:60'])->get('/api/_rc/fails', function () {
            $this->calls++;

            return response()->json(['message' => 'boom'], 500);
        });
        Route::middleware(['api', 'auth:sanctum'])->post('/api/_rc/write', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', 'auth:sanctum'])->post('/api/_rc/write-fails', fn () => response()->json(['message' => 'no'], 422));
        Route::middleware(['api', 'auth:sanctum'])->post('/api/session/ping', fn () => response()->noContent());
    }

    private function as(string $role = 'manager'): User
    {
        $u = User::factory()->create(['role' => $role, 'status' => 'Active']);
        Sanctum::actingAs($u);

        return $u;
    }

    public function test_second_identical_read_is_served_from_cache(): void
    {
        $this->as();

        $a = $this->getJson('/api/_rc/heavy?range=30d')->assertOk()->assertHeader('X-Read-Cache', 'miss');
        $b = $this->getJson('/api/_rc/heavy?range=30d')->assertOk()->assertHeader('X-Read-Cache', 'hit');

        $this->assertSame(1, $this->calls, 'the controller ran once');
        $this->assertSame($a->json(), $b->json());
    }

    public function test_query_string_order_does_not_matter_but_values_do(): void
    {
        $this->as();

        $this->getJson('/api/_rc/heavy?range=30d&x=1')->assertHeader('X-Read-Cache', 'miss');
        $this->getJson('/api/_rc/heavy?x=1&range=30d')->assertHeader('X-Read-Cache', 'hit');
        $this->getJson('/api/_rc/heavy?range=90d&x=1')->assertHeader('X-Read-Cache', 'miss');
    }

    public function test_one_users_figures_are_never_served_to_another_user(): void
    {
        $alice = $this->as();
        $this->getJson('/api/_rc/heavy')->assertJsonPath('who', $alice->id);

        $bob = $this->as('associate');
        $this->getJson('/api/_rc/heavy')->assertHeader('X-Read-Cache', 'miss')->assertJsonPath('who', $bob->id);
    }

    public function test_a_successful_write_makes_the_next_read_fresh(): void
    {
        $this->as();
        $this->getJson('/api/_rc/heavy');
        $this->getJson('/api/_rc/heavy')->assertHeader('X-Read-Cache', 'hit');

        $this->postJson('/api/_rc/write')->assertOk();

        $this->getJson('/api/_rc/heavy')->assertHeader('X-Read-Cache', 'miss');
        $this->assertSame(2, $this->calls);
    }

    public function test_failed_writes_and_background_pings_do_not_wipe_the_cache(): void
    {
        $this->as();
        $this->getJson('/api/_rc/heavy');

        $this->postJson('/api/_rc/write-fails')->assertStatus(422);
        $this->postJson('/api/session/ping')->assertNoContent();

        $this->getJson('/api/_rc/heavy')->assertHeader('X-Read-Cache', 'hit');
        $this->assertSame(1, $this->calls);
    }

    public function test_errors_are_never_cached(): void
    {
        $this->as();

        $this->getJson('/api/_rc/fails')->assertStatus(500);
        $this->getJson('/api/_rc/fails')->assertStatus(500);

        $this->assertSame(2, $this->calls);
    }

    public function test_refresh_header_bypasses_the_stored_copy(): void
    {
        $this->as();
        $this->getJson('/api/_rc/heavy');

        $this->getJson('/api/_rc/heavy', ['X-Refresh-Data' => '1'])->assertHeader('X-Read-Cache', 'miss');
        $this->assertSame(2, $this->calls);
    }

    public function test_anonymous_requests_get_401_not_a_cached_copy(): void
    {
        $this->getJson('/api/_rc/heavy')->assertUnauthorized();
        $this->assertSame(0, $this->calls);
    }
}
