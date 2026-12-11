<?php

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
        $middleware->alias(['emision' => \App\Http\Middleware\ResolveEmisionContext::class, 'bitacora' => \App\Http\Middleware\RegistrarBitacora::class]);
        // Only the Next.js BFF may set X-Forwarded-For (real client IP for rate limiting).
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1'))));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
