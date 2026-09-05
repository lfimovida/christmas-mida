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
export function needsNewDelivery(status, reason) {
    return status === 'submitted' && !!reason && !wasCheckedBeforePurge(reason);
}

/** Frase para o formando, na sua área. */
export function traineePurgeNotice(reason) {
    if (wasCheckedBeforePurge(reason)) {
        return 'só era guardada para conferir a assinatura do contrato. Fica registado que foi conferida, não o documento.';
    }

    if (reason === 'expired') {
        return 'só era guardada para conferir a assinatura do contrato e o prazo de retenção terminou antes de a Academia decidir. Volte a enviar o contrato assinado e uma cópia do BI/CC para a entrega poder ser validada.';
    }

    return 'só era guardada para conferir a assinatura do contrato.';
}
