<?php

use App\Exceptions\Handler;
use App\Http\Middleware\CheckEntitlement;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => CheckRole::class,
            'permission' => CheckPermission::class,
            'entitlement' => CheckEntitlement::class,
        ]);

        // Global so web pages, API JSON, health checks and error pages all carry them;
        // framing/permissions headers are skipped for api/* inside the middleware.
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->appendToGroup('web', \App\Http\Middleware\EnsureUserIsActive::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureUserIsActive::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\EnforceMaintenanceMode::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\SetLocale::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\SetLocale::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\EnforceMaintenanceMode::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Email an alert for unexpected production errors (ERROR_ALERT_EMAIL).
        $exceptions->report(function (\Throwable $e): void {
            \App\Support\ErrorAlerts::report($e);
        });

        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            // Only intercept API requests. Delegating web exceptions to the custom
            // Handler would call parent::render(), which re-invokes this callback
            // and recurses until memory exhaustion.
            if ($request->expectsJson() || $request->is('api/*')) {
                return app(Handler::class)->render($request, $e);
            }

            return null;
        });
    })->create();
