<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * Note: In Laravel 11+, CSRF exceptions are configured in bootstrap/app.php
     * using $middleware->validateCsrfTokens(except: [...])
     * This property is kept for backwards compatibility but is not actively used.
     *
     * @var array<int, string>
     */
    protected $except = [
        // CSRF exceptions are now configured in bootstrap/app.php
    ];
}
