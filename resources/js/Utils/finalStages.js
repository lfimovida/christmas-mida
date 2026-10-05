// LF-100483: etapas finais do crédito de que só se sai com confirmação.
// Espelha Proposal::finalStagesRequiringExitConfirmation() (COMPLETED_STAGES
// menos as de recusa); o servidor recusa (422) sem `confirm_leave_final`.
export const FINAL_STAGES_NEEDING_EXIT_CONFIRMATION = ['Escriturado', 'Cancelado', 'Descontinuado'];

export const isLeavingFinalStage = (fromStage, toStage) =>
    fromStage !== toStage && FINAL_STAGES_NEEDING_EXIT_CONFIRMATION.includes(fromStage);

export const leaveFinalStageMessage = (fromStage) => `O processo está em «${fromStage}». Sair desta etapa?`;
