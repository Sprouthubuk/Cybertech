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
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['admin' => \App\Http\Middleware\EnsureAdmin::class]);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        // This is an API with no login page: a signed-out request gets a 401, never a redirect to a
        // 'login' route that doesn't exist (which used to surface as a 500 for non-JSON clients).
        $middleware->redirectGuestsTo(fn () => null);
        // Every request comes through the Astro server. Trust its X-Forwarded-For so rate limits
        // apply per player, not to the whole site. Only list the Astro server's address(es).
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1'))));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Plain messages for missing records/routes so internal model and route names never leak.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) return response()->json(['message' => 'Not found.'], 404);
        });
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) return response()->json(['message' => 'Method not allowed.'], 405);
        });
    })->create();
