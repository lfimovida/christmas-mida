<?php

namespace App\Support;

use App\Models\User;

/**
 * LF-1656 — quem abre a «Contabilidade» (/contabilidade, rotas accounting.*).
 *
 * São faturas, recibos e extratos da empresa inteira (e os recibos de comissão
 * de todos os agentes): só o CEO e a Direção Financeira, os mesmos papéis das
 * outras páginas financeiras (comissões, pagamentos). E só com a flag
 * ACCOUNTING_PACK_ENABLED ligada.
 *
 * UMA regra para todas as pontas: o middleware das rotas
 * (App\Http\Middleware\AccountingAccess) responde 404 a quem aqui dá false —
 * 404 e não 403, para a área não se anunciar com a flag desligada — e o cartão
 * da página inicial só é desenhado quando `routeAccess.accounting` (calculada
 * aqui, em HandleInertiaRequests) é true.
 */
final class AccountingAccess
{
    public const ROLES = ['CEO', 'FinancialDirector'];

    public static function allows(?User $user): bool
    {
        return Features::accounting() && $user !== null && $user->hasAnyRole(self::ROLES);
    }
}
