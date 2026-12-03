<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Reports signed before the public verify page printed a link to /reports?verify=CODE (a login page).
 * Send anyone who opens such a link, signed in or not, to the public page instead.
 */
class RedirectReportVerify
{
    public function handle(Request $request, Closure $next)
    {
        $code = (string) $request->query('verify', '');
        if ($request->is('reports') && preg_match('/^[A-Za-z0-9]{8,32}$/', $code) === 1) {
            return redirect('/verify/'.strtoupper($code), 302);
        }

        return $next($request);
    }
}
