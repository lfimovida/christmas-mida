<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1131 — quem pode ler, exportar e apagar as leads do simulador público.
 *
 * As leads contêm dados pessoais (nome, email, telefone, datas de nascimento) e
 * a situação financeira declarada. O acesso é deliberadamente estreito e vive
 * NUMA ÚNICA LISTA aqui em baixo, para que alargá-lo seja uma linha de código —
 * está por decidir (Francisco) se a Gestora de Crédito e o Diretor de Marketing
 * também devem ver as leads. Enquanto não houver decisão, ficam de fora.
 */
class CreditLeadsManagementAccess
{
    /**
     * Papéis com acesso às leads do simulador de crédito.
     *
     * Para alargar o acesso, acrescentar aqui o nome do papel (ex.:
     * 'CreditManager', 'CreditTeamManager', 'MarketingDirector').
     */
    public const ALLOWED_ROLES = [
        'CEO',
        'SuperAdmin',
    ];

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return redirect()->route('login');
        }

        if (!$user->hasAnyRole(self::ALLOWED_ROLES)) {
            return redirect()->route('homepage')->with('error', 'Não tem permissão para consultar as leads do simulador.');
        }

        return $next($request);
    }
}
