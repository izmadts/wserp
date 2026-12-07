<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\LogActivity;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\EnsureAgentActive;
use App\Http\Middleware\EnsureCustomerActive;
use App\Http\Middleware\VerifyIntegrationKey;
use App\Http\Middleware\EnsureNotInstalled;
use App\Http\Middleware\PreventSearchIndexing;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

        // Internal business app, not a public site - X-Robots-Tag on every
        // response (web pages and API alike), on top of robots.txt, so
        // compliant crawlers stay out even where robots.txt itself isn't
        // consulted (some crawlers cache it, or skip it for API responses).
        $middleware->append(PreventSearchIndexing::class);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'log.activity' => LogActivity::class,
            'guest' => RedirectIfAuthenticated::class,
            'permission' => PermissionMiddleware::class,
            'agent.active' => EnsureAgentActive::class,
            'customer.active' => EnsureCustomerActive::class,
            'integration.key' => VerifyIntegrationKey::class,
            'not.installed' => EnsureNotInstalled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Every /api/* request gets a JSON error body regardless of its
        // Accept header - a mobile client that forgets to send
        // "Accept: application/json" would otherwise get Laravel's HTML
        // error page instead of parseable JSON.
        $exceptions->shouldRenderJsonWhen(function ($request, $throwable) {
            return $request->is('api/*') || $request->expectsJson();
        });

        // The public disk's "serve" route (config/filesystems.php) answers
        // /storage/{path}. When a bot requests a FOLDER (e.g.
        // /storage/uploads/settings) Flysystem can't read a file size and
        // Laravel returns a 500 + logs an ERROR (seen live Nov-Dec 2026).
        // Scoped strictly to /storage/* so a genuine metadata failure
        // anywhere else (backups, exports) still surfaces normally.
        // map() runs before both reporting and rendering, so a mapped 404 is
        // neither logged as an ERROR nor shown as a 500.
        $exceptions->map(function (\League\Flysystem\UnableToRetrieveMetadata $e) {
            return app()->bound('request') && request()->is('storage/*')
                ? new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('File not found.', $e)
                : $e;
        });
    })
    ->create();