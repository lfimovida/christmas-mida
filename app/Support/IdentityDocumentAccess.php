<?php

namespace App\Support;

use App\Enums\IdentityDocumentTypeEnum;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\User;

/**
 * Quem pode abrir o Cartão de Cidadão (ou outro documento de identidade) do
 * cliente de uma proposta.
 *
 * LF-100415, decisão do André de 29/09/2026: UMA regra para as duas portas.
 * O mesmo ficheiro abre-se por CCDocumentController (/documentos/cc/{id}/…,
 * e o carregar/apagar de /propostas/…/cc-documents) e por DocumentsController
 * (/documentos/{id}/ver|descarregar). Até aqui cada porta tinha a sua lista e
 * divergiam nos dois sentidos — a GC era mais larga na primeira, o Diretor de
 * Operações só entrava pela segunda. A regra é esta: a mais estrita das duas
 * cargo a cargo, EXCETO onde a decisão 3 tirou o is_interno (ver abaixo) — aí
 * a AdministrativeCoordinator no crédito e a rede comercial externa nos seus
 * seguros ficam com mais do que uma das portas lhes dava:
 *
 *  - SuperAdmin, CEO, CreditManager, FinancialDirector,
 *    AdministrativeCoordinator: todas, nos dois setores.
 *  - CreditTeamManager (GC): só os processos atribuídos a ela — o scope da
 *    LF-148 (credit_manager_id, criadora ou responsável), nos dois setores.
 *    Fora do crédito ainda depende do «Acesso a Seguros»
 *    (users.can_access_insurance): com a caixa desligada os CCs de seguros
 *    ficam-lhe invisíveis (404, como o middleware CanAccessInsurance).
 *  - Consultant: nos SEGUROS as suas (criadas ou atribuídas).
 *  - TeamDirector, JuniorDistrictDirector, Coordinator, NationalCoordinator:
 *    nos SEGUROS a equipa e as suas.
 *  - A rede comercial (as duas linhas de cima) não abre CCs de CRÉDITO.
 *  - Todos os outros cargos, e o utilizador sem cargo: 404.
 *
 * O is_interno NÃO entra aqui (decisão do André de 29/09/2026). A caixa é
 * «Interno (pagamento de salário)» — serve para pagar salários, não para
 * autorizar. Até aqui decidia o CC de crédito da rede comercial e da
 * AdministrativeCoordinator na porta A, e o de TODOS os setores na porta B
 * (LF-253); na staging (dump de prod) os 377 consultores têm-na a 0, e
 * alinhar pela porta B tirava-lhes os CCs das suas próprias propostas de
 * seguros. O acesso é por cargo.
 *
 * DocumentsController usa ESTA regra, e só esta, nos documentos de
 * identidade de propostas: os atalhos dela (is_public, $isAdmin, a atribuição
 * na biblioteca, o is_interno do userCanSeeProposal) não os abrem nem fecham.
 *
 * O cargo é o PRIMEIRO (getRoleNames()->first()), como no resto do
 * CCDocumentController: regra de produto (André, 24/09) — um cargo por
 * utilizador; o suporte a dois é o LF-313.
 */
final class IdentityDocumentAccess
{
    public const CREDIT_SECTOR_ID = 2;

    /** Veem todos os documentos de identidade, em qualquer setor. */
    public const TRANSVERSAL_ROLES = ['SuperAdmin', 'CEO', 'CreditManager', 'FinancialDirector', 'AdministrativeCoordinator'];

    /** Veem os da equipa (getTeamMembers) e os seus. */
    public const TEAM_ROLES = ['TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator'];

    /** O título do pedido «Cartão de Cidadão» (FundingRequiredDocumentsSeeder). */
    public const CC_SLOT_TITLE = 'Cartão de Cidadão';

    /**
     * Um documento de identidade: o que o CCDocumentController serve
     * (document_type 'cc' ou um identity_document_type) E o Cartão de Cidadão
     * que o cliente carrega no pedido «Cartão de Cidadão» de um processo de
     * crédito (document_type 'funding_required', funding_required_document_id
     * desse pedido — há um por tipo de financiamento). O segundo é o mesmo
     * ficheiro para quem o vê: o painel do processo mostra-o na secção do CC
     * («enviado pelo cliente») e Proposal::ccRequirementMet() conta-o como CC.
     */
    public static function isIdentityDocument(Document $document): bool
    {
        return $document->document_type === 'cc'
            || ($document->identity_document_type
                && in_array($document->identity_document_type, IdentityDocumentTypeEnum::values(), true))
            || ($document->funding_required_document_id
                && FundingRequiredDocument::whereKey($document->funding_required_document_id)
                    ->where('title', self::CC_SLOT_TITLE)
                    ->exists());
    }

    /** Os ids dos pedidos «Cartão de Cidadão», como subconsulta. */
    public static function ccSlotIdsQuery()
    {
        return FundingRequiredDocument::query()->where('title', self::CC_SLOT_TITLE)->select('id');
    }

    public static function allows(User $user, ?Proposal $proposal): bool
    {
        return self::refusal($user, $proposal) === null;
    }

    /**
     * null quando o acesso é concedido; senão o estado HTTP da recusa — 404 a
     * quem não tem nada que fazer aqui (não se confirma sequer que o recurso
     * existe), 403 a quem tem o cargo certo mas está fora do seu scope.
     */
    public static function refusal(User $user, ?Proposal $proposal): ?int
    {
        // Estas rotas servem documentos de identidade DE PROPOSTAS: sem
        // proposta não há nada a autorizar.
        if (!$proposal) {
            return 404;
        }

        $role = $user->getRoleNames()->first();
        $isCredit = (int) $proposal->business_sector_id === self::CREDIT_SECTOR_ID;

        if (in_array($role, self::TRANSVERSAL_ROLES, true)) {
            return null;
        }

        // LF-100415: a GC só nos processos dela, nos dois setores — o mesmo
        // proposalAssignedToGc() do ProcessManagementController e do
        // DocumentsController. Deixou de haver o fallback is_interno do
        // crédito (que lhe dava o CC de QUALQUER processo) e a entrada
        // transversal nos seguros que o #288 lhe tinha dado.
        if ($role === 'CreditTeamManager') {
            if (!$isCredit && !$user->can_access_insurance) {
                return 404;
            }

            return self::assignedToGc($proposal, $user) ? null : 403;
        }

        // A rede comercial vê os CCs dos SEGUROS que já vê (as suas, a sua
        // equipa) e nenhum de crédito: o processo de crédito é da equipa de
        // crédito. Antes o crédito abria-se-lhe com is_interno.
        if ($role === 'Consultant' || in_array($role, self::TEAM_ROLES, true)) {
            if ($isCredit) {
                return 403;
            }

            $ids = [$user->id];
            if ($role !== 'Consultant') {
                $ids = array_merge($ids, $user->getTeamMembers()->pluck('id')->toArray());
            }

            // Loose comparison (in_array não estrito): creator_id/assigned_id
            // may come back as strings or ints depending on the driver.
            return (in_array($proposal->creator_id, $ids) || in_array($proposal->assigned_id, $ids)) ? null : 403;
        }

        // Default-deny: nenhum outro cargo vê, carrega ou apaga documentos de
        // identidade de clientes.
        return 404;
    }

    /** O scope da LF-148 — igual a ProcessManagementController::proposalAssignedToGc. */
    private static function assignedToGc(Proposal $proposal, User $gc): bool
    {
        return (int) $proposal->credit_manager_id === (int) $gc->id
            || (int) $proposal->creator_id === (int) $gc->id
            || ($proposal->assigned_id && (int) $proposal->assigned_id === (int) $gc->id);
    }
}
