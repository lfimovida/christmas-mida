<?php

namespace App\Http\Middleware;

use App\Models\CreditSimulationLead;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1131 — quem pode ler, exportar e apagar as leads do simulador público.
 *
 * As leads contêm dados pessoais (nome, email, telefone, datas de nascimento) e
 * a situação financeira declarada. Há DOIS caminhos de acesso, e a diferença
 * entre eles é o ponto todo:
 *
 *  1. ACESSO TOTAL (ALLOWED_ROLES) — vê a listagem inteira, exporta, apaga e
 *     ATRIBUI. Decisão do Francisco (29/08): CEO + SuperAdmin + a Super
 *     Gestor(a) de Crédito (CreditManager), que é quem distribui o trabalho.
 *  2. ACESSO RESTRITO — quem tem leads atribuídas a si vê SÓ essas. Não é um
 *     papel: é uma consequência de lhe terem entregue trabalho. Sem isto,
 *     atribuir uma lead a alguém não lhe dava nada; e a alternativa (pôr o
 *     papel dessa pessoa em ALLOWED_ROLES) entregava-lhe a base de contactos
 *     inteira. Ver CreditSimulationLead::scopeVisibleTo.
 *
 * O acesso restrito NÃO inclui exportar, apagar nem atribuir — essas continuam
 * a exigir acesso total (ver requireFullAccess no controlador).
 */
class CreditLeadsManagementAccess
{
    /**
     * Papéis com acesso TOTAL às leads do simulador de crédito.
     *
     * CreditManager é a "Super Gestor(a) de Crédito" (ver RolesSeeder), não a
     * Gestor(a) de Crédito — essa é CreditTeamManager e continua de fora: uma
     * GC vê as leads que a Super GC lhe entregar, pelo caminho restrito.
     */
    public const ALLOWED_ROLES = [
        'CEO',
        'SuperAdmin',
        'CreditManager',
    ];

    /**
     * Tem acesso total (listagem completa, exportação, apagamento, atribuição)?
     */
    public static function hasFullAccess(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ALLOWED_ROLES);
    }

    /**
     * Tem pelo menos uma lead atribuída? É isto que abre o caminho restrito.
     */
    public static function hasAssignedLeads(?User $user): bool
    {
        return $user !== null
            && CreditSimulationLead::where('assigned_user_id', $user->id)->exists();
    }

    /**
     * Pode abrir a área das leads, por um dos dois caminhos.
     */
    public static function canAccess(?User $user): bool
    {
        return self::hasFullAccess($user) || self::hasAssignedLeads($user);
    }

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

        if (!self::canAccess($user)) {
            return redirect()->route('homepage')->with('error', 'Não tem permissão para consultar as leads do simulador.');
        }

        return $next($request);
    }
}
