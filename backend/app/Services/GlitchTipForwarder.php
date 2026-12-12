<?php

namespace App\Services;

use App\Models\OpsIncident;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends each NEW problem (not every repeat) to the self-hosted GlitchTip, using its Sentry-compatible ingest URL, so
 * the team gets stack-trace style grouping, search and history there. Does nothing when GLITCHTIP_DSN is blank, and
 * never lets GlitchTip being down cause a second problem. Uses plain HTTP: no Sentry SDK is installed.
 */
class GlitchTipForwarder
{
    public function forward(OpsIncident $incident): void
    {
        $dsn = trim((string) config('services.glitchtip.dsn'));
        if ($dsn === '') {
            return;
        }

        try {
            $parts = parse_url($dsn);
            $key = $parts['user'] ?? '';
            $project = trim((string) ($parts['path'] ?? ''), '/');
            if (! isset($parts['scheme'], $parts['host']) || $key === '' || $project === '') {
                Log::warning('GLITCHTIP_DSN is not a valid DSN (expected scheme://key@host[:port]/project-id)');

                return;
            }
            $url = sprintf('%s://%s%s/api/%s/store/', $parts['scheme'], $parts['host'], isset($parts['port']) ? ':'.$parts['port'] : '', $project);

            Http::timeout(2)->connectTimeout(1)
                ->withHeaders(['X-Sentry-Auth' => "Sentry sentry_version=7, sentry_client=ipflow-forwarder/1.0, sentry_key={$key}"])
                ->asJson()
                ->post($url, $this->event($incident))
                ->throw();
        } catch (\Throwable $e) {
            // Deliberately not report(): that would record another incident and could loop.
            Log::warning('GlitchTip forward failed: '.$e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    public function event(OpsIncident $incident): array
    {
        return [
            'event_id' => bin2hex(random_bytes(16)),
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'platform' => $incident->source === 'frontend' ? 'javascript' : 'php',
            'level' => 'error',
            'logger' => 'ipflow.'.$incident->source,
            'message' => mb_substr($incident->title, 0, 500),
            // One GlitchTip issue per IPFlow incident, however many times it repeats.
            'fingerprint' => [$incident->fingerprint],
            'environment' => (string) config('app.env'),
            'tags' => array_filter(['source' => $incident->source, 'scope' => $incident->scope]),
            'extra' => ['technical' => $incident->technical, 'meaning' => $incident->meaning, 'impact' => $incident->impact],
        ];
    }
}
