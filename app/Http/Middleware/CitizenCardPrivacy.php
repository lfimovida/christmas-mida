<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Avoid request/SQL collectors retaining a corrected OCR suggestion. */
class CitizenCardPrivacy
{
    public function handle(Request $request, Closure $next)
    {
        if (app()->bound('debugbar')) {
            app('debugbar')->disable();
        }
        if (function_exists('Sentry\\configureScope')) {
            \Sentry\configureScope(function (\Sentry\State\Scope $scope): void {
                $scope->addEventProcessor(static fn () => null);
            });
        }

        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
