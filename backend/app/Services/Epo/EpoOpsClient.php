<?php

namespace App\Services\Epo;

use App\Models\Integration;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Minimal EPO Open Patent Services (OPS 3.2) client. Credentials come from the Integrations page (`epo_ops` card), never from .env.
 *
 * Follows the EPO fair-use rules: calls are paced, the per-service `X-Throttling-Control` header slows or stops the run, a 403/429
 * with `Retry-After` blocks all calls until that time, and a self-imposed weekly cap keeps use well below the free 4 GB.
 */
class EpoOpsClient
{
    public const BASE = 'https://ops.epo.org/3.2';
    /** Minimum seconds between calls (EPO: about 1 request/second for family-type services). */
    public const MIN_GAP = 1.1;
    /** Stop a run once the week's usage passes this share of the free allowance. */
    public const WEEKLY_SELF_CAP = 0.5;

    /** @var null|callable(float):void test hook for the pause between calls */
    public static $sleeper = null;
    private float $gap = self::MIN_GAP;
    private ?float $lastCall = null;
    private bool $stop = false;
    public ?string $stopReason = null;

    public function __construct(private ?Integration $integration = null)
    {
        $this->integration ??= Integration::where('slug', 'epo_ops')->first();
    }

    /** Why a run cannot start, or null when it can. */
    public function notReadyReason(): ?string
    {
        $i = $this->integration;
        $c = $i?->config ?? [];
        if (! $i || ! $i->connected) {
            return 'The EPO Open Patent Services card is switched off on the Integrations page.';
        }
        if (empty($c['consumer_key']) || empty($c['consumer_secret'])) {
            return 'EPO consumer key and secret are not saved on the Integrations page.';
        }
        if (! empty($c['blocked_until']) && Carbon::parse($c['blocked_until'])->isFuture()) {
            return 'The EPO asked us to wait until '.Carbon::parse($c['blocked_until'])->toDateTimeString().' (fair-use limit).';
        }

        return null;
    }

    public function stopped(): bool
    {
        return $this->stop;
    }

    /** Real token request used by the Test button: returns [ok, message]. */
    public function testConnection(): array
    {
        try {
            $this->token(true);

            return [true, 'Connected: the EPO accepted the consumer key and secret.'];
        } catch (\Throwable $e) {
            return [false, 'EPO connection failed: '.mb_substr($e->getMessage(), 0, 160)];
        }
    }

    private function token(bool $fresh = false): string
    {
        if (! $fresh && ($t = Cache::get('epo_ops_token'))) {
            return $t;
        }
        $c = $this->integration->config ?? [];
        $res = Http::asForm()->withBasicAuth((string) $c['consumer_key'], decrypt($c['consumer_secret']))
            ->timeout(20)->post(self::BASE.'/auth/accesstoken', ['grant_type' => 'client_credentials']);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw new \RuntimeException('token request refused (HTTP '.$res->status().')');
        }
        Cache::put('epo_ops_token', $res->json('access_token'), max(60, ((int) $res->json('expires_in', 1200)) - 60));

        return $res->json('access_token');
    }

    /** GET a REST path; returns the body, or null when the run must stop or the item does not exist. */
    public function get(string $path): ?string
    {
        if ($this->stop || $this->notReadyReason() !== null) {
            return null;
        }
        $cacheKey = 'epo_ops_resp_'.md5($path);
        if (($hit = Cache::get($cacheKey)) !== null) {
            return $hit === '' ? null : $hit;
        }
        $this->pace();
        $res = Http::withToken($this->token())->accept('application/xml')->timeout(30)->get(self::BASE.'/rest-services/'.ltrim($path, '/'));
        $this->lastCall = microtime(true);
        $this->readHeaders($res);

        if (in_array($res->status(), [403, 429], true)) {
            $this->block($res);

            return null;
        }
        if ($res->status() === 404) {
            Cache::put($cacheKey, '', 3600 * 24);

            return null;
        }
        if (! $res->successful()) {
            $this->stop('EPO answered HTTP '.$res->status());

            return null;
        }
        Cache::put($cacheKey, $res->body(), 3600 * 24);

        return $res->body();
    }

    private function pace(): void
    {
        if ($this->lastCall !== null) {
            $wait = $this->gap - (microtime(true) - $this->lastCall);
            if ($wait > 0) {
                self::$sleeper ? (self::$sleeper)($wait) : usleep((int) ($wait * 1e6));
            }
        }
    }

    /** Throttling and usage headers: slow down on yellow, stop on red/black, stop past our own weekly cap. */
    private function readHeaders(Response $res): void
    {
        $ctl = (string) $res->header('X-Throttling-Control');
        if ($ctl !== '' && preg_match_all('/(\w+)=(green|yellow|red|black):(\d+)/i', $ctl, $m, PREG_SET_ORDER)) {
            foreach ($m as [, , $colour]) {
                $colour = strtolower($colour);
                if ($colour === 'yellow') {
                    $this->gap = max($this->gap, self::MIN_GAP * 2);
                } elseif (in_array($colour, ['red', 'black'], true)) {
                    $this->stop("EPO throttling state is {$colour}");
                }
            }
        }
        $used = $res->header('X-RegisteredQuotaPerWeek-Used') ?: $res->header('X-IndividualQuotaPerWeek-Used');
        $this->saveConfig(['usage_week_bytes' => is_numeric($used) ? (int) $used : null, 'usage_seen_at' => now()->toIso8601String()]);
        if (is_numeric($used) && (int) $used > self::WEEKLY_SELF_CAP * 4 * 1024 ** 3) {
            $this->stop('weekly usage passed the self-imposed limit');
        }
    }

    private function block(Response $res): void
    {
        $seconds = (int) ($res->header('Retry-After') ?: 3600);
        $this->saveConfig(['blocked_until' => now()->addSeconds(max(60, $seconds))->toIso8601String()]);
        $this->stop('EPO fair-use limit reached ('.($res->header('X-Rejection-Reason') ?: 'HTTP '.$res->status()).')');
    }

    private function stop(string $why): void
    {
        $this->stop = true;
        $this->stopReason = $why;
    }

    private function saveConfig(array $values): void
    {
        $config = array_merge($this->integration->config ?? [], array_filter($values, fn ($v) => $v !== null));
        $this->integration->config = $config;
        $this->integration->save();
    }

    /** Register status and dossier events of an EP application. @return array{status:string,code:string,changed:?string,events:array}|null */
    public function register(string $epApplicationNumber): ?array
    {
        $body = $this->get('register/application/epodoc/'.rawurlencode($epApplicationNumber).'/events');

        return $body ? EpoEventMapper::parseRegister($body) : null;
    }

    /** Publications (kind code, number, date) of an EP application, from the OPS biblio service. @return array<int, array{kind:string,number:string,date:string}> */
    public function publications(string $epApplicationNumber): array
    {
        $body = $this->get('published-data/application/epodoc/'.rawurlencode($epApplicationNumber).'/biblio');

        return $body ? EpoEventMapper::parsePublications($body) : [];
    }
}
