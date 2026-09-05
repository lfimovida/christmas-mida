<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-264 (A1/A2/A3) — quem pode mexer nos valores regulatórios do simulador.
 *
 * Estes números saem para clientes numa página pública (IMT, Imposto do Selo,
 * TAEG, exemplo representativo), por isso o acesso é o mais restrito da casa:
 * CEO e SuperAdmin, como as Configurações Gerais.
 */
class CreditSimulatorSettingsAccess
{
    /** @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        if (! $user->hasAnyRole(['CEO', 'SuperAdmin'])) {
            return redirect()->route('homepage')
                ->with('error', 'Não tem permissão para gerir os valores do simulador de crédito.');
        }

        return $next($request);
    }
}
