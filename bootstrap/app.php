<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\EnsureAdminAccount;
use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\EnsureUserAccount;
use App\Http\Middleware\EnsureTwoFactorAuthenticated;
use App\Http\Middleware\RecordAppUsage;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin.account' => EnsureAdminAccount::class,
            'admin.role' => EnsureAdminRole::class,
            'user.account' => EnsureUserAccount::class,
            'user.two-factor' => EnsureTwoFactorAuthenticated::class,
            // Counts a member request as app usage, by client, for the console's
            // App usage report. Telemetry only: it can never fail a request.
            'app.usage' => RecordAppUsage::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
