<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The demo's JSON tracking endpoint is called with curl, without a CSRF token.
        $middleware->validateCsrfTokens(except: ['track/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->create();
