<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array<int, string>
     */
    protected $except = [
        'publico/simular/vida-pleno',
        'publico/simular/vida-habitacao',
        'publico/simular/saude',
        'publico/simular/saude-rvs',
        'publico/simular/acidentes-pessoais',
        'publico/simulacoes',
        'publico/simulacoes/*',
        // Authenticated simulate routes (for API/curl testing)
        'simular/vida-pleno',
        'simular/vida-habitacao',
        'simular/saude',
        'simular/saude-rvs',
        'simular/acidentes-pessoais',
    ];
}
