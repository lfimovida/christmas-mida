<?php

namespace App\Support;

use App\Models\User;
use App\Services\FeatureUsage\ShortcutService;

/**
 * LF-100271 — o que o «Navegar por objetivo» do /painel oferece a quem o vê.
 *
 * A Mida segue o que a plataforma OFERECE ao papel (regra do André, 21/09), e
 * os atalhos do /painel também são oferta: por omissão (as listas `fixed` /
 * `defaults` de cada separador) ou ganhos pelo uso (ShortcutService, os mais
 * visitados da pessoa).
 *
 * Por omissão: «Apólices em Risco» está nos atalhos de Pessoal, Equipa e
 * Marketing, e esses separadores chegam a todos os papéis cujo /painel não
 * redirige para outro painel. Os três de fora estão aqui; o
 * DashboardObjectiveShortcutsTest recalcula-os a partir da árvore JSX
 * (Pages/Dashboard/Index.jsx → componente do papel → NavigatePerObjective) e
 * falha se divergirem. «Comissões» não está nas listas fixas de nenhum
 * separador: só aparece ganho pelo uso.
 *
 * Decidido pelo NOME do papel, como o resto da MidaNavigation. O histórico de
 * uso só existe para contas guardadas (`exists`).
 */
final class DashboardObjectiveShortcuts
{
    /** Papéis cujo /painel não mostra «Apólices em Risco» nos atalhos por omissão. */
    public const ROLES_WITHOUT_AT_RISK_DEFAULT = ['AdministrativeCoordinator', 'CreditManager', 'FinancialDirector'];

    public static function offersByDefault(User $user, string $key): bool
    {
        return $key === 'at-risk'
            && ! in_array($user->getRoleNames()->first(), self::ROLES_WITHOUT_AT_RISK_DEFAULT, true);
    }

    public static function earned(User $user, string $key): bool
    {
        return $user->exists && in_array($key, app(ShortcutService::class)->topKeys($user), true);
    }

    public static function offers(User $user, string $key): bool
    {
        return self::offersByDefault($user, $key) || self::earned($user, $key);
    }
}
