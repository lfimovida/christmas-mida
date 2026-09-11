// LF-100185 — texto da eliminação da cópia do BI/CC do contrato de consultor.
//
// Vive fora dos componentes por duas razões: o formando e a Academia têm de ler
// a MESMA razão (não duas versões que divergem), e o texto tem de depender do
// motivo. Dizer "fica registado que foi conferida" a quem viu a cópia expirar
// sem decisão nenhuma é falso — e ninguém conferiu documento nenhum quando a
// eliminação foi a janela de retenção a fechar ou a conta a ser apagada.

/** Porque é que já não há cópia do BI/CC para abrir (lado da Academia). */
export const ID_DOCUMENT_PURGE_REASONS = {
    validated: 'depois de a assinatura ter sido conferida',
    rejected: 'depois de a entrega ter sido rejeitada',
    converted: 'depois de o formando ter sido convertido pela via manual',
    expired: 'por ter passado a janela de retenção sem decisão',
    user_deleted: 'por a conta do utilizador ter sido eliminada',
};

export function purgeReasonLabel(reason) {
    return ID_DOCUMENT_PURGE_REASONS[reason] || '';
}

/** A cópia saiu do disco depois de alguém a ter conferido? */
export function wasCheckedBeforePurge(reason) {
    return ['validated', 'rejected', 'converted'].includes(reason);
}

/**
 * A entrega ficou sem BI/CC ANTES de a Academia decidir: ninguém a pode validar
 * nem rejeitar (awaitsDecision exige o documento) e ninguém está à espera de
 * nada — é preciso pedir uma entrega nova. Este é o beco sem saída que a purga
 * agendada cria e que, sem isto, ficava calado dos dois lados.
 */
export function needsNewDelivery(status, reason, contractPurged = false) {
    // Só uma janela expirada se resolve entregando de novo: depois de
    // 'user_deleted' não há conta de onde entregar, e depois de 'converted' a
    // pessoa já não é formanda.
    //
    // E nunca quando o CONTRATO também já foi expurgado (LF-1159): aí não há
    // minuta para assinar, o backend recusa a entrega, e pedi-la era mandar o
    // formando fazer uma coisa impossível — era o que as duas páginas faziam
    // quando as duas marcas coexistiam (revisão de 11/09).
    return ! contractPurged && status === 'submitted' && reason === 'expired';
}

const PURGED_DELIVERY_COLOR = 'bg-amber-100 text-amber-800';

const ACADEMY_PURGED_DELIVERY_LABELS = {
    expired: 'Entrega sem BI/CC — aguarda nova entrega',
    user_deleted: 'Entrega sem BI/CC — conta eliminada',
    converted: 'Sem decisão — formando já convertido',
};

/**
 * Academy badge for a delivery that lost its ID copy before any decision — it
 * must not keep saying "aguarda validação". Null keeps the normal badge.
 */
export function academyPurgedDeliveryBadge(status, reason, contractPurged = false) {
    // Com o contrato expurgado, o selo da entrega não tem nada a dizer: quem
    // manda na leitura do ecrã é a eliminação do contrato.
    if (contractPurged || status !== 'submitted' || !ACADEMY_PURGED_DELIVERY_LABELS[reason]) {
        return null;
    }

    return { label: ACADEMY_PURGED_DELIVERY_LABELS[reason], color: PURGED_DELIVERY_COLOR };
}

/** Trainee badge when the delivery has to be sent again. Null keeps the normal badge. */
export function traineePurgedDeliveryBadge(status, reason, contractPurged = false) {
    return needsNewDelivery(status, reason, contractPurged)
        ? { label: 'Entrega sem BI/CC — volte a entregar', color: PURGED_DELIVERY_COLOR }
        : null;
}

/** Frase para o formando, na sua área. */
export function traineePurgeNotice(reason, contractPurged = false) {
    // O contrato foi-se com ela: não se pede uma entrega nova, porque não há
    // minuta para assinar (o texto do contrato explica o caminho real).
    if (contractPurged) {
        return 'só era guardada para conferir a assinatura do contrato, e foi eliminada com ele.';
    }

    if (wasCheckedBeforePurge(reason)) {
        return 'só era guardada para conferir a assinatura do contrato. Fica registado que foi conferida, não o documento.';
    }

    if (reason === 'expired') {
        return 'só era guardada para conferir a assinatura do contrato e o prazo de retenção terminou antes de a Academia decidir. Volte a enviar o contrato assinado e uma cópia do BI/CC para a entrega poder ser validada.';
    }

    return 'só era guardada para conferir a assinatura do contrato.';
}

// ---------------------------------------------------------------------------
// LF-1159 — eliminação do CONTRATO (minuta + assinado) de quem nunca foi
// convertido. Mesma razão de viver aqui: os dois lados têm de ler o mesmo.

/** Porque é que já não há contrato para abrir. */
export const CONTRACT_PURGE_REASONS = {
    unconverted: 'por ter passado a janela de retenção sem o formando ter sido convertido',
};

export function contractPurgeReasonLabel(reason) {
    return CONTRACT_PURGE_REASONS[reason] || '';
}

/**
 * O contrato saiu do disco: não há minuta para assinar nem entrega para
 * conferir, e o backend (acceptsSubmission) recusa uma entrega nova. Retomar o
 * processo é voltar a ser aprovado num teste — é isso que gera a minuta nova —,
 * não voltar a carregar ficheiros.
 */
export function contractPurgeNotice() {
    // Hoje só há um motivo (`unconverted`): apagar a conta do utilizador leva só
    // a cópia do BI/CC e mantém o contrato, e apagar o formando apaga a linha.
    // A minuta nova não se gera a pedido: é a aprovação num teste da Academia
    // que a gera (handleEvaluatedAttempt), tal como da primeira vez.
    return 'o contrato só era guardado enquanto o processo de recrutamento estava a decorrer. Para retomar, volte a fazer um teste da Academia: a aprovação gera uma minuta nova.';
}

/**
 * A frase sobre o contrato assinado que acompanha a eliminação da cópia do
 * BI/CC. Dizer «o contrato assinado mantém-se» a quem acabou de o ver expurgado
 * é falso — e, do lado da Academia, diz a um diretor que a L&F ainda guarda um
 * documento que já não tem (revisão de 11/09).
 */
export function signedContractFootnote(contractPurged = false) {
    return contractPurged
        ? 'O contrato assinado foi eliminado pelo prazo de retenção.'
        : 'O contrato assinado mantém-se.';
}
