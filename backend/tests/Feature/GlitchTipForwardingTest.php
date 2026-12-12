<?php

namespace Tests\Feature;

use App\Services\OpsIncidentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GlitchTipForwardingTest extends TestCase
{
    use RefreshDatabase;

    private function record(string $fp = 'fp|1'): void
    {
        app(OpsIncidentService::class)->record($fp, 'Server crash', 'It broke', 'Some screens fail', 'Tell the developer', 'RuntimeException at X', 360, null, 'app');
    }

    public function test_a_new_problem_is_sent_once_and_repeats_are_not(): void
    {
        config(['services.glitchtip.dsn' => 'http://abc123@127.0.0.1:8100/7']);
        Http::fake(['*' => Http::response(['id' => 'x'], 200)]);

        $this->record();
        $this->record();
        $this->record();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://127.0.0.1:8100/api/7/store/'
                && str_contains($r->header('X-Sentry-Auth')[0], 'sentry_key=abc123')
                && $r['message'] === 'Server crash'
                && $r['fingerprint'] === ['fp|1']
                && $r['platform'] === 'php';
        });
    }

    public function test_a_problem_that_comes_back_after_resolving_is_sent_again(): void
    {
        config(['services.glitchtip.dsn' => 'http://abc123@127.0.0.1:8100/7']);
        Http::fake(['*' => Http::response([], 200)]);

        $this->record();
        app(OpsIncidentService::class)->resolve('fp|1');
        $this->record();

        Http::assertSentCount(2);
    }

    public function test_nothing_is_sent_when_no_dsn_is_set(): void
    {
        config(['services.glitchtip.dsn' => '']);
        Http::fake();

        $this->record();

        Http::assertNothingSent();
        $this->assertDatabaseCount('ops_incidents', 1);
    }

    public function test_glitchtip_being_down_never_breaks_recording(): void
    {
        config(['services.glitchtip.dsn' => 'http://abc123@127.0.0.1:8100/7']);
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->record();

        $this->assertDatabaseCount('ops_incidents', 1);
    }

    public function test_a_malformed_dsn_is_ignored(): void
    {
        config(['services.glitchtip.dsn' => 'not-a-dsn']);
        Http::fake();

        $this->record();

        Http::assertNothingSent();
        $this->assertDatabaseCount('ops_incidents', 1);
    }
}
