// LF-100200 — o que a caixa de upload desativada diz, e porquê.
//
// Num processo apagado por retirada de consentimento não houve aprovação
// nenhuma: «os documentos deste processo já foram aprovados» era a única
// explicação que a equipa tinha no ecrã, e estava errada — o que aconteceu foi
// um apagamento a pedido do titular. O texto vive aqui, fora do componente,
// para poder ser preso por um teste (como o do expurgo do contrato da Academia).

//
// `rgpdWithdrawn` é «o processo está em Recusado RGPD». Só uma retirada DEPOIS
// de aceitar (`rgpdRejectionKind === 'withdrawn_post_acceptance'`) apaga dados;
// uma recusa antes de assinar ou o prazo de 7 dias fecham o processo sem
// expurgo, e dizer «foram apagados» aí seria falso.
export function uploadDisabledNotice({ rgpdWithdrawn = false, rgpdRejectionKind = null } = {}) {
    if (rgpdWithdrawn && rgpdRejectionKind === 'withdrawn_post_acceptance') {
        return {
            title: 'Não é possível carregar documentos',
            detail: 'O titular retirou o consentimento RGPD: os dados deste processo foram apagados a pedido dele.',
        };
    }

    if (rgpdWithdrawn) {
        return {
            title: 'Não é possível carregar documentos',
            detail: 'O processo está em «Recusado RGPD»: o consentimento não foi dado, por isso já não aceita documentos.',
        };
    }

    return {
        title: 'Não é possível carregar documentos',
        detail: 'Os documentos deste processo já foram aprovados.',
    };
}
