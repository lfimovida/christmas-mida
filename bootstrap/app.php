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
    ->withSanctum(
        stateful: array_filter(explode(',', env('SANCTUM_STATEFUL_DOMAINS', 'localhost,127.0.0.1'))),
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            // \App\Http\Middleware\EnsureProposalSessionExists::class,
        ]);

        $middleware->group('api', [
            \Illuminate\Routing\Middleware\ThrottleRequests::class . ':api', // Rate limiting
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class, // For session-based API auth (Sanctum)
            \Illuminate\Routing\Middleware\SubstituteBindings::class, // Model binding
        ]);

        $middleware->group('guest', [
            \App\Http\Middleware\RedirectIfAuthenticated::class,
        ]);

        $middleware->group('proposal', [
            \App\Http\Middleware\EnsureProposalSessionExists::class,
            \App\Http\Middleware\CleanProposalSteps::class,
        ]);

        $middleware->alias([
            'staff.access' => \App\Http\Middleware\StaffManagementAccess::class,
        ]);
    })

    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();

