<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caches the JSON of a heavy read-only (GET) endpoint for a short time, so repeat opens of a dashboard or report
 * cost one Redis read instead of a pile of database queries.
 *
 * Safe by construction:
 *  - It runs AFTER authentication, the firm context and the role/scope checks, so a hit can never reach someone
 *    who would have been refused.
 *  - The key holds the user id, role, firm and the full query string, so nobody is ever served another person's
 *    figures or another filter's result.
 *  - The key also holds the `dashboard_v` counter, which BumpReadCacheOnWrite raises after every successful write
 *    through the API. Your own changes therefore show immediately; only background jobs (syncs) wait up to the TTL.
 *  - Only 200 JSON responses under 1 MB are stored. Errors, downloads and streams are never cached.
 *
 * Use: ->middleware('read.cache:60'). Send header `X-Refresh-Data: 1` to bypass the stored copy (and refresh it).
 */
class CacheReadResponse
{
    private const MAX_BYTES = 1_000_000;

    public function handle(Request $request, Closure $next, string $seconds = '60'): Response
    {
        $user = $request->user();
        if (! $request->isMethod('GET') || ! $user) {
            return $next($request);
        }

        $key = $this->key($request, $user->id, (string) $user->role);
        $bypass = $request->headers->get('X-Refresh-Data') === '1';

        if (! $bypass && is_string($hit = Cache::get($key))) {
            return JsonResponse::fromJsonString($hit, 200, ['X-Read-Cache' => 'hit']);
        }

        $response = $next($request);

        if ($response instanceof JsonResponse && $response->getStatusCode() === 200) {
            $body = (string) $response->getContent();
            if ($body !== '' && strlen($body) <= self::MAX_BYTES) {
                Cache::put($key, $body, max(1, (int) $seconds));
            }
            $response->headers->set('X-Read-Cache', 'miss');
        }

        return $response;
    }

    private function key(Request $request, int|string $userId, string $role): string
    {
        $query = $request->query();
        $this->ksortRecursive($query);

        return sprintf(
            'rc:v%s:u%s:%s:f%s:%s',
            Cache::get('dashboard_v', 0),
            $userId,
            $role,
            $request->attributes->get('firm_id', '0'),
            md5($request->path().'?'.http_build_query($query))
        );
    }

    private function ksortRecursive(array &$a): void
    {
        ksort($a);
        foreach ($a as &$v) {
            if (is_array($v)) {
                $this->ksortRecursive($v);
            }
        }
    }
}
