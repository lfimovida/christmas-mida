// LF-100200 — o que a caixa de upload desativada diz, e porquê.
//
// Num processo apagado por retirada de consentimento não houve aprovação
// nenhuma: «os documentos deste processo já foram aprovados» era a única
// explicação que a equipa tinha no ecrã, e estava errada — o que aconteceu foi
// um apagamento a pedido do titular. O texto vive aqui, fora do componente,
// para poder ser preso por um teste (como o do expurgo do contrato da Academia).

export function uploadDisabledNotice({ rgpdWithdrawn = false } = {}) {
    if (rgpdWithdrawn) {
        return {
            title: 'Não é possível carregar documentos',
            detail: 'O titular retirou o consentimento RGPD: os dados deste processo foram apagados a pedido dele.',
        };
    }

    return {
        title: 'Não é possível carregar documentos',
        detail: 'Os documentos deste processo já foram aprovados.',
    };
}
