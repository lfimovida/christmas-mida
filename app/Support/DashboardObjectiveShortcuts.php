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
 * Três papéis nunca vêem o «Navegar por objetivo»: o DashboardController
 * redirige-os para outro painel (config lf.role_reference) cujos componentes
 * não o desenham (Direção Financeira → pagamentos, Coordenação Administrativa →
 * análise, Gestão de Crédito → crédito). Para eles não há atalho nenhum, nem
 * por omissão nem ganho. Todos os outros papéis têm «Apólices em Risco» nos
 * atalhos por omissão (Pessoal, Equipa, Marketing). O
 * DashboardObjectiveShortcutsTest recalcula as duas coisas a partir da árvore
 * JSX (Pages/Dashboard/Index.jsx → componente do papel → NavigatePerObjective)
 * e falha se divergirem. «Comissões» não está nas listas fixas de nenhum
 * separador: só aparece ganho pelo uso.
 *
 * Aproximação assumida: o componente desenha no máximo 6 atalhos (fixos, depois
 * ganhos, depois por omissão), por isso quem já ganhou vários atalhos pode não
 * ver «Apólices em Risco» nesse dia, e um atalho ganho abaixo do corte também
 * conta aqui. A página abre a todos estes papéis; o desvio é a Mida oferecer
 * um pouco mais do que o painel mostra hoje, nunca uma página que recusa.
 *
 * Decidido pelo NOME do papel, como o resto da MidaNavigation. O histórico de
 * uso só existe para contas guardadas (`exists`).
 */
final class DashboardObjectiveShortcuts
{
    /** Papéis cujo /painel nunca desenha o «Navegar por objetivo». */
    public const ROLES_WITHOUT_OBJECTIVE_SHORTCUTS = ['AdministrativeCoordinator', 'CreditManager', 'FinancialDirector'];

    public static function showsShortcuts(User $user): bool
    {
        return ! in_array($user->getRoleNames()->first(), self::ROLES_WITHOUT_OBJECTIVE_SHORTCUTS, true);
    }

    public static function offersByDefault(User $user, string $key): bool
    {
        return $key === 'at-risk' && self::showsShortcuts($user);
    }

    public static function earned(User $user, string $key): bool
    {
        return $user->exists && self::showsShortcuts($user)
            && in_array($key, app(ShortcutService::class)->topKeys($user), true);
    }

    public static function offers(User $user, string $key): bool
    {
        return self::offersByDefault($user, $key) || self::earned($user, $key);
    }
}
