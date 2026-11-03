<?php

namespace App\Support;

use App\Models\Proposal;
use App\Models\User;

/**
 * Quem abre o detalhe de UMA proposta de seguro (/proposta/revisao/seguro/{id}).
 *
 * LF-1559 — a regra vivia só dentro de ProposalsController::reviewInsuranceProposal().
 * A Mida passou a receber o registo que a pessoa tem aberto (contexto da página)
 * e tem de o verificar com a MESMA regra antes de o pôr no prompt; uma cópia
 * divergia ao primeiro papel novo. O controlador e a Mida perguntam aqui.
 *
 * O que fica no controlador: as propostas de teste (mock_proposal_*) do
 * Formando e o redireccionamento de uma proposta de crédito para a sua página.
 */
final class InsuranceProposalViewAccess
{
    /**
     * CEO, Coordinator, AdministrativeCoordinator, FinancialDirector, Consultant
     * (as suas), DE/DDJ (as da equipa). LF-1374 — o Coordenador Nacional também,
     * só leitura e com a privacidade do Coordenador.
     */
    public const ROLES = [
        'CEO', 'Coordinator', 'NationalCoordinator', 'AdministrativeCoordinator', 'FinancialDirector',
        'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'CreditManager',
    ];

    public static function roleAllows(User $user): bool
    {
        return in_array($user->getRoleNames()->first(), self::ROLES, true);
    }

    /**
     * A recusa que o detalhe dá a esta pessoa para esta proposta de seguro, ou
     * null quando a pode abrir. [estado HTTP, mensagem], tal como o controlador
     * sempre respondeu.
     *
     * @return array{0: int, 1: string}|null
     */
    public static function refusal(User $user, Proposal $proposal): ?array
    {
        $role = $user->getRoleNames()->first();
        if (! self::roleAllows($user) || (int) $proposal->business_sector_id !== 1) {
            return [404, ''];
        }

        // LF-100341 — a mesma regra da lista «Rever Propostas»: uma proposta
        // criada pelo CEO é produção pessoal dele e um coordenador não a abre,
        // nem digitando o id. Sem isto o detalhe mostrava a proposta e, através
        // dela, a apólice que reviewPolicy() já recusa.
        if (! ProductionScope::viewerMaySee($user, $proposal->creator_id !== null ? (int) $proposal->creator_id : null)) {
            return [404, ''];
        }

        // CEO and Coordinator can view all proposals (no restrictions)
        // Consultant can only view proposals they created or are assigned to
        if ($role == 'Consultant' && $proposal->creator_id != $user->id && $proposal->assigned_id != $user->id) {
            return [403, 'Só pode ver as suas próprias propostas.'];
        }

        // DE and DDJ can view their own and team's proposals (created or assigned).
        // LF-100264: VIEW scope — a DE opens what his «Mais >>» lists show.
        if (in_array($role, ['TeamDirector', 'JuniorDistrictDirector'])) {
            $teamMemberIds = $user->getTeamViewScope()->pluck('id')->toArray();
            $teamMemberIds[] = $user->id; // Include themselves

            if (! in_array($proposal->creator_id, $teamMemberIds) && ! in_array($proposal->assigned_id, $teamMemberIds)) {
                return [403, 'Só pode ver propostas da sua equipa.'];
            }
        }

        return null;
    }

    public static function allows(User $user, int $proposalId): bool
    {
        $proposal = Proposal::find($proposalId);

        return $proposal !== null && self::refusal($user, $proposal) === null;
    }
}
