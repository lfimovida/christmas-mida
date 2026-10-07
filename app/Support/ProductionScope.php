<?php

namespace App\Support;

use App\Models\User;

/**
 * LF-100341 — a carteira de produção que os Coordenadores veem.
 *
 * Decisão da reunião de 25/09/2026: os Coordenadores (Coordenador, Coordenador
 * Nacional, Coordenador Norte e Coordenador Sul) veem a carteira GLOBAL de
 * produção da rede — todas as estruturas, seja quem for o superior de cada um —
 * EXCEPTO a produção pessoal do CEO: as apólices, escrituras e linhas de
 * comissão cujo dono (`user_id`) é o CEO.
 *
 * UMA regra, lida por todos os ecrãs de produção dos coordenadores:
 *   - os separadores C's / DE's / DDJ's (DashboardController::readsWholeNetwork,
 *     e através dele as listas para onde esses separadores levam —
 *     ProposalsController e ProcessManagementController);
 *   - Carteiras (/painel/carteiras) e Produção (/painel/producao).
 * Nenhum ecrã filtra o CEO por conta própria: chama forCoordinator().
 *
 * Nos separadores C's / DE's / DDJ's o CEO já não aparece (cada separador lista
 * os detentores de UM papel da rede comercial); nas Carteiras e na Produção, que
 * somam a empresa inteira, é aqui que ele sai.
 *
 * O CEO continua a ver a própria produção (não é coordenador), e os restantes
 * papéis (DE, DDJ, Direção Financeira…) não passam por esta classe.
 */
final class ProductionScope
{
    /** Os papéis a quem se aplica: veem a rede toda, sem a produção pessoal do CEO. */
    public const COORDINATOR_ROLES = [
        'Coordinator',
        'NationalCoordinator',
        'NorthCoordinator',
        'SouthCoordinator',
    ];

    /** O papel cuja produção pessoal fica fora da carteira dos coordenadores. */
    public const EXCLUDED_OWNER_ROLE = 'CEO';

    public static function appliesTo(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::COORDINATOR_ROLES);
    }

    /**
     * Os ids cuja produção pessoal fica fora (hoje: quem tem o papel CEO).
     *
     * @return list<int>
     */
    public static function excludedOwnerIds(): array
    {
        // whereHas e não User::role(): este lança RoleDoesNotExist onde o papel
        // ainda não foi criado (bases de teste sem seed, ecrãs que só leem).
        return User::whereHas('roles', fn ($q) => $q->where('name', self::EXCLUDED_OWNER_ROLE))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * A regra, aplicada a uma query de produção (Eloquent ou Query Builder):
     * fica tudo menos as linhas cujo dono é o CEO. Uma linha sem dono continua
     * a contar — `NOT IN` com NULL deixá-la-ia cair em silêncio.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Relations\Relation
     *
     * @param  T  $query
     * @param  string  $ownerColumn  a coluna do dono (qualificada quando há joins)
     * @return T
     */
    public static function forCoordinator($query, string $ownerColumn = 'user_id')
    {
        $excluded = self::excludedOwnerIds();

        if ($excluded === []) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNull($ownerColumn)->orWhereNotIn($ownerColumn, $excluded));
    }

    /**
     * forCoordinator() quando o visitante é coordenador; a query intacta para
     * qualquer outro papel.
     *
     * @template T
     *
     * @param  T  $query
     * @return T
     */
    public static function forViewer(?User $viewer, $query, string $ownerColumn = 'user_id')
    {
        return self::appliesTo($viewer) ? self::forCoordinator($query, $ownerColumn) : $query;
    }

    /**
     * Se este visitante pode ver a produção deste dono: false só para um
     * coordenador a pedir a produção pessoal do CEO.
     */
    public static function viewerMaySee(?User $viewer, ?int $ownerId): bool
    {
        if ($ownerId === null || ! self::appliesTo($viewer)) {
            return true;
        }

        return ! in_array($ownerId, self::excludedOwnerIds(), true);
    }
}
