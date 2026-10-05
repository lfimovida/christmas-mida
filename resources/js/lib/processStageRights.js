/**
 * Quem pode pôr um processo de crédito numa etapa À MÃO (LF-100462).
 *
 * Decisão do André (03/10, opção A): as etapas do banco são da gestão de
 * crédito — CEO, Super Gestor(a) e Gestor(a) de Crédito. «Crédito Aprovado»
 * escreve ao cliente («Boas notícias: o teu crédito foi aprovado») e a rede
 * comercial (TeamDirector, JDD, Coordenadores) conseguia pô-la. O servidor
 * recusa com 403 (ProcessManagementController::rejectBankStageForNonCreditRole,
 * que tem a mesma lista em BANK_STAGES); aqui a página deixa de as oferecer.
 *
 * Só lógica pura (sem React) para poder ser testada com `node --test`.
 */

export const FINAL_STAGES = ['Escriturado', 'Cancelado', 'Descontinuado'];

export const BANK_STAGES = [
    'Simulação banco',
    'Simulação de Bancos Enviada',
    'Crédito Aprovado',
    'Escrituras Agendada',
];

export const BANK_STAGE_LOCKED_TITLE =
    'Só a gestão de crédito (CEO, Super Gestor(a) e Gestor(a) de Crédito) pode pôr o processo nesta etapa.';

/** A etapa está fechada a este utilizador por ser do banco e ele não ser da gestão de crédito. */
export function isBankStageLocked(stage, { canSetBankStages = false } = {}) {
    return BANK_STAGES.includes(stage) && !canSetBankStages;
}

/**
 * Pode escolher esta etapa no cartão «Em que etapa se encontra o processo?».
 * `isAutoManaged` já vem resolvido pelo cartão (depende de ser processo legado).
 */
export function canSelectStage(stage, { canEdit = false, canSetFinalStage = false, canSetBankStages = false, isAutoManaged = false } = {}) {
    return !!canEdit
        && (!FINAL_STAGES.includes(stage) || !!canSetFinalStage)
        && !isBankStageLocked(stage, { canSetBankStages })
        && !isAutoManaged;
}
