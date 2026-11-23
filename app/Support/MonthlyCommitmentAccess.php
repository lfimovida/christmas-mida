<?php

namespace App\Support;

use App\Models\User;

/**
 * LF-1710 — a quem a plataforma OFERECE o compromisso mensal
 * («Análise de desempenho pessoal», /analise-performance/pessoal).
 *
 * A rota não tem guarda de papel: quem a vê é decidido só pelos cartões das
 * páginas iniciais (tests/fixtures/homepage_role_cards.json). O fornecedor
 * «compromisso por preencher» do motor «Precisa de ti» precisa da mesma
 * resposta no servidor, por isso a lista vive aqui e um teste
 * (MonthlyCommitmentAccessTest) prende-a ao fixture. Na cadeia das
 * capacidades passa a ser a capacidade `compromisso.preencher` (t41, 17/11);
 * até lá é esta lista.
 *
 * O Formando fica de fora: a sua página inicial liga o ecrã, mas em modo de
 * demonstração (nada é gravado), por isso nunca tem nada «por preencher».
 */
final class MonthlyCommitmentAccess
{
    public const ROLES = [
        'Consultant',
        'Coordinator',
        'CreditTeamManager',
        'JuniorDistrictDirector',
        'NationalCoordinator',
        'NorthCoordinator',
        'OperationsDirector',
        'SouthCoordinator',
        'TeamDirector',
    ];

    /** O papel da página inicial (o primeiro; SuperAdmin conta como CEO). */
    public static function allows(?User $user): bool
    {
        return $user !== null
            && in_array((string) $user->getRoleNames()->first(), self::ROLES, true);
    }
}
