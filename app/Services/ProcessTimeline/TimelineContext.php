<?php

namespace App\Services\ProcessTimeline;

use App\Models\Proposal;
use App\Models\User;

/**
 * Quem pergunta e o que já foi decidido sobre ele no controlador do detalhe
 * (LF-100452). Os valores vêm das MESMAS regras que o ecrã de hoje usa —
 * canViewProposalDocuments, ProcessManagementAccess::hidesDocumentPanels,
 * canEditProposal('upload_document') — para a timeline nunca mostrar mais.
 */
final class TimelineContext
{
    public function __construct(
        public readonly User $user,
        public readonly Proposal $proposal,
        public readonly bool $canViewDocuments,
        public readonly bool $isCoordinator,
        public readonly bool $canSaveMedia,
        // LF-1469 (revisão B): ProcessManagementController::canWriteToClient —
        // só quem escreve ao cliente lê o texto inteiro dos emails ao cliente.
        public readonly bool $canWriteToClient = false,
    ) {
    }

    public function withdrawn(): bool
    {
        return $this->proposal->stage === 'Recusado RGPD';
    }
}
