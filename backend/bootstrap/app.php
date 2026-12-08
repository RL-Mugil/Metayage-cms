<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // Claude connector (MCP + OAuth): api middleware, no /api prefix.
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('api')->group(base_path('routes/mcp.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Runs before route middleware, so an old /reports?verify=CODE link reaches the public page instead of the login.
        $middleware->web(prepend: [\App\Http\Middleware\RedirectReportVerify::class]);
        $middleware->web(append: [
            \App\Http\Middleware\EnforceIdleTimeout::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\RestrictClientPages::class,
            \App\Http\Middleware\EnforceMaintenanceMode::class,
        ]);
        $middleware->api(prepend: [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\RestrictConnectorTokens::class,
            \App\Http\Middleware\EnforceIdleTimeout::class,
            \App\Http\Middleware\EnsureUserIsActive::class,
            \App\Http\Middleware\BumpReadCacheOnWrite::class,
            \App\Http\Middleware\EnsureClientPortalEnabled::class,
            \App\Http\Middleware\ClientApiAccess::class,
            \App\Http\Middleware\EnforceMaintenanceMode::class,
        ]);
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'firm.context' => \App\Http\Middleware\ResolveFirmContext::class,
            'read.cache' => \App\Http\Middleware\CacheReadResponse::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API routes always return JSON on error. (Avoid calling the Inertia
        // request macro here — it isn't registered on the api middleware group.)
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Forward unhandled exceptions to a monitoring webhook (e.g. a
        // self-hosted n8n workflow → GlitchTip/email). No-op when unset.
        // Best-effort and fully swallowed so monitoring can never break a request.
        // Tell the system admins and directors (in-app + email) about unhandled errors. Production only, and
        // de-duplicated per error location so a storm sends one alert per 15 minutes.
        $exceptions->report(function (\Throwable $e): void {
            if (! app()->environment('production')) {
                return;
            }
            try {
                app(\App\Services\OpsAlertService::class)->alertException($e, app()->runningInConsole() ? '' : request()->method().' '.request()->fullUrl());
            } catch (\Throwable) {
                // never let alerting failures surface
            }
        });

        $exceptions->report(function (\Throwable $e): void {
            $url = config('services.monitoring.webhook');
            if (! $url) {
                return;
            }
            try {
                \Illuminate\Support\Facades\Http::timeout(3)->post($url, [
                    'app'       => 'mypl-cms',
                    'env'       => app()->environment(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                    'file'      => $e->getFile().':'.$e->getLine(),
                    'url'       => request()->fullUrl(),
                    'method'    => request()->method(),
                    'user_id'   => optional(request()->user())->id,
                    'at'        => now()->toIso8601String(),
                ]);
            } catch (\Throwable) {
                // never let monitoring failures surface
            }
        });
    })->create();
