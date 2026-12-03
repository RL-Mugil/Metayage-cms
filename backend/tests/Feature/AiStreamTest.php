<?php

namespace Tests\Feature;

use App\Ai\KeyPool;
use App\Models\Integration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The floating chatbot: streamed answers, the four-key pool with failover, and the per-user limits. */
class AiStreamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        KeyPool::reset();
    }

    private function user(string $role = 'partner', string $email = 'p@stream.test'): User
    {
        return User::create(['name' => 'User '.$email, 'email' => $email, 'password' => bcrypt('x'), 'role' => $role, 'status' => 'Active']);
    }

    /** @param  array<int, string>  $keys */
    private function saveKeys(string $slug, array $keys): void
    {
        $row = Integration::where('slug', $slug)->firstOrFail();
        $row->config = ['api_keys' => array_map(fn ($k) => encrypt($k), $keys)];
        $row->connected = true;
        $row->save();
    }

    private function groqBody(array $pieces): string
    {
        $out = '';
        foreach ($pieces as $p) {
            $out .= 'data: '.json_encode(['choices' => [['delta' => ['content' => $p]]]])."\n\n";
        }

        return $out.'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\ndata: [DONE]\n\n";
    }

    private function events(string $raw): array
    {
        $out = [];
        foreach (preg_split("/\n\n/", trim($raw)) as $block) {
            if (preg_match('/^event: (\w+)\ndata: (.*)$/s', $block, $m)) {
                $out[] = [$m[1], json_decode($m[2], true)];
            }
        }

        return $out;
    }

    public function test_groq_answer_streams_tokens_then_done(): void
    {
        $this->saveKeys('groq', ['gsk_a']);
        Http::fake(['api.groq.com/*' => Http::response($this->groqBody(['Hello ', 'there.']), 200, ['Content-Type' => 'text/event-stream'])]);

        Sanctum::actingAs($this->user());
        $res = $this->post('/api/ai/stream', ['query' => 'hi', 'provider' => 'groq'], ['Accept' => 'text/event-stream']);
        $res->assertOk();
        $this->assertStringContainsString('text/event-stream', $res->headers->get('Content-Type'));
        $this->assertSame('no', $res->headers->get('X-Accel-Buffering'));

        $events = $this->events($res->streamedContent());
        $tokens = array_column(array_filter($events, fn ($e) => $e[0] === 'token'), 1);
        $this->assertSame('Hello there.', implode('', array_column($tokens, 't')));
        $this->assertSame('done', end($events)[0]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai_query']);
    }

    public function test_a_staff_429_rests_the_key_and_one_bounded_retry_answers_on_the_same_key(): void
    {
        // Staff use only the first key (keys 2-4 are reserved for client logins), so there is no other key to fail over to.
        $this->saveKeys('groq', ['gsk_one', 'gsk_two']);
        config(['ai.pool.wait_seconds' => 8]);   // a resting key is free again after 5 seconds
        Http::fake(['api.groq.com/*' => Http::sequence()
            ->push(['error' => 'rate limit'], 429, ['Retry-After' => '1'])
            ->push($this->groqBody(['Answered on the retry.']), 200)]);

        Sanctum::actingAs($this->user());
        $events = $this->events($this->post('/api/ai/stream', ['query' => 'hi', 'provider' => 'groq'])->streamedContent());

        $this->assertSame('Answered on the retry.', implode('', array_column(array_column(array_filter($events, fn ($e) => $e[0] === 'token'), 1), 't')));
        $this->assertSame('done', end($events)[0]);
        $this->assertCount(2, Http::recorded());
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer gsk_one'), 'a staff question never touches the client keys');
        }
        $this->assertSame(0, KeyPool::status('groq', 1, 'groq-staff')[0]['in_flight'], 'the slot is released after the answer');
    }

    public function test_a_failing_staff_key_is_not_hammered_while_it_rests(): void
    {
        $this->saveKeys('groq', ['gsk_one', 'gsk_two']);
        config(['ai.pool.wait_seconds' => 1]);
        Http::fake(['api.groq.com/*' => Http::response('boom', 503)]);

        Sanctum::actingAs($this->user());
        $events = $this->events($this->post('/api/ai/stream', ['query' => 'hi', 'provider' => 'groq'])->streamedContent());

        $this->assertSame('error', end($events)[0]);
        $this->assertCount(1, Http::recorded(), 'the resting key is left alone and the question ends with a clear error');
    }

    public function test_pool_picks_the_least_busy_key_and_never_overfills_one(): void
    {
        $keys = ['k0', 'k1', 'k2', 'k3'];
        $taken = [];
        for ($i = 0; $i < 4; $i++) {
            $taken[] = KeyPool::acquire('claude', $keys)['slot'];
        }
        $this->assertSame([0, 1, 2, 3], $taken, 'four requests spread over four keys');
        for ($i = 0; $i < 8; $i++) {
            $this->assertNotNull(KeyPool::acquire('claude', $keys));      // 12 in all = 4 keys x 3
        }
        $this->assertNull(KeyPool::acquire('claude', $keys), 'all keys at their cap');

        KeyPool::release('claude', 2);
        $this->assertSame(2, KeyPool::acquire('claude', $keys)['slot'], 'the freed key is picked');

        KeyPool::rest('claude', 2, 30);
        KeyPool::release('claude', 2);
        $this->assertNull(KeyPool::acquire('claude', $keys), 'a resting key is skipped even with room');
    }

    public function test_a_user_may_run_two_streams_at_once(): void
    {
        $this->assertTrue(KeyPool::enterStream(7));
        $this->assertTrue(KeyPool::enterStream(7));
        $this->assertFalse(KeyPool::enterStream(7));
        KeyPool::leaveStream(7);
        $this->assertTrue(KeyPool::enterStream(7));
    }

    public function test_the_per_minute_limit_answers_429_with_retry_after(): void
    {
        $this->saveKeys('groq', ['gsk_a']);
        Http::fake(['api.groq.com/*' => Http::response($this->groqBody(['ok']), 200)]);
        Sanctum::actingAs($this->user());

        for ($i = 0; $i < 20; $i++) {
            $this->post('/api/ai/stream', ['query' => 'q'.$i, 'provider' => 'groq'])->streamedContent();
        }
        $limited = $this->postJson('/api/ai/stream', ['query' => 'one too many', 'provider' => 'groq']);
        $limited->assertStatus(429)->assertJsonStructure(['message', 'retry_after']);
        $this->assertGreaterThan(0, $limited->json('retry_after'));
    }

    public function test_a_client_login_without_the_ai_box_is_refused(): void
    {
        $client = $this->user('client', 'c@stream.test');
        Sanctum::actingAs($client);
        $this->postJson('/api/ai/stream', ['query' => 'hi', 'provider' => 'groq'])->assertStatus(403);
    }

    public function test_the_claude_stream_rebuilds_a_tool_call_and_answers(): void
    {
        $this->saveKeys('anthropic', ['sk-ant-a']);
        $toolTurn = "event: content_block_start\ndata: ".json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'dashboard_kpis', 'input' => new \stdClass]])."\n\n"
            ."event: content_block_delta\ndata: ".json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']])."\n\n"
            ."event: message_delta\ndata: ".json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use']])."\n\n";
        $textTurn = "event: content_block_start\ndata: ".json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']])."\n\n"
            ."event: content_block_delta\ndata: ".json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'All good.']])."\n\n"
            ."event: message_delta\ndata: ".json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']])."\n\n";
        Http::fakeSequence('api.anthropic.com/*')->push($toolTurn)->push($textTurn);

        Sanctum::actingAs($this->user());
        $events = $this->events($this->post('/api/ai/stream', ['query' => 'kpis?', 'provider' => 'claude'])->streamedContent());
        $names = array_column($events, 0);
        $this->assertContains('tool', $names);
        $done = end($events);
        $this->assertSame('done', $done[0]);
        $this->assertSame(['dashboard_kpis'], $done[1]['tools']);
        $this->assertSame('All good.', implode('', array_column(array_column(array_filter($events, fn ($e) => $e[0] === 'token'), 1), 't')));

        // The second request carries the assistant tool_use block and its tool_result back to the model.
        $second = Http::recorded()->map(fn ($p) => $p[0])->values()[1]->data();
        $this->assertSame('tool_use', $second['messages'][1]['content'][0]['type']);
        $this->assertSame('tool_result', $second['messages'][2]['content'][0]['type']);
    }
}
