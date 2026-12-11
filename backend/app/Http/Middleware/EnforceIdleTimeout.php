<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side idle logout. The browser logs itself out after the idle period, but a closed tab or a stolen cookie
 * cannot be trusted to do that, so the session itself expires: if the last real request was longer ago than
 * the idle setting (Settings → Security, falling back to session.idle_minutes), the session is ended and the request is refused with reason "idle".
 *
 * Applies only to cookie sessions (staff in the browser). Bearer-token clients (mobile, connectors) have no session.
 * Passive requests (error reports, websocket auth) neither count as activity nor extend the session.
 */
class EnforceIdleTimeout
{
    private const PASSIVE = ['api/client-errors', 'api/client-errors/public', 'broadcasting/auth'];

    public function handle(Request $request, Closure $next): Response
    {
        $minutes = \App\Http\Controllers\FeatureSwitchController::idleMinutes();
        if ($minutes <= 0 || ! $request->hasSession() || ! Auth::guard('web')->check()) {
            return $next($request);
        }

        $session = $request->session();
        $last = $session->get('last_activity_at');
        $passive = $request->is(...self::PASSIVE);

        if ($last !== null && now()->timestamp - (int) $last > $minutes * 60) {
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return $request->is('api/*') || $request->expectsJson()
                ? response()->json(['message' => 'Your session ended after a period of inactivity. Please sign in again.', 'reason' => 'idle'], 401)
                : redirect('/login?reason=idle');
        }

        if (! $passive) {
            $session->put('last_activity_at', now()->timestamp);
        }

        return $next($request);
    }
}
