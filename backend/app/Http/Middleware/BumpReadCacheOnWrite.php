<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * After any successful write through the API (POST/PUT/PATCH/DELETE answered with a non-error status), raise the
 * shared `dashboard_v` counter. Every cached read (see CacheReadResponse and the older per-controller caches) is keyed
 * on it, so they all start fresh at once and nobody sees their own change missing.
 *
 * Background chatter that changes no business figures must NOT bump it, or the caches would be wiped constantly.
 */
class BumpReadCacheOnWrite
{
    private const QUIET = ['api/client-errors', 'api/client-errors/*', 'api/session/ping', 'api/ai/*', 'api/notifications/*', 'api/logout', 'api/mobile/*', 'api/threads/*/chat/read', 'api/projects/*/chat/read'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $response->getStatusCode() < 400
            && ! $request->is(...self::QUIET)) {
            try {
                Cache::increment('dashboard_v');
            } catch (\Throwable) {
                // a cache hiccup must never fail the write that already succeeded
            }
        }

        return $response;
    }
}
