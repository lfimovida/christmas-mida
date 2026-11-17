// LF-1113 fase 1b — regras puras do cartão «Consentimento RGPD» de uma proposta de seguro.

/** Estado do consentimento de uma pessoa → texto + tom do crachá (o mesmo vocabulário da demo). */
export function consentBadge(person) {
    switch (person?.state) {
        case 'signed':
            return { tone: 'ok', label: `Assinado em ${person.signed_at}` };
        case 'sent':
            return { tone: 'sent', label: `Enviado em ${person.sent_at}` };
        case 'rejected':
            return { tone: 'no', label: `Recusado RGPD em ${person.rejected_at}` };
        case 'withdrawn':
            return { tone: 'no', label: `Retirado RGPD em ${person.rejected_at}` };
        case 'pending':
            return { tone: 'pending', label: 'Por enviar' };
        default:
            return { tone: 'pending', label: 'Por enviar' };
    }
}

/** O que o pedido de correção pode enviar: só o que mudou, nome e data de nascimento. */
export function changedPersonFields(person, draft) {
    const out = {};
    const name = (draft?.name ?? '').trim().replace(/\s+/g, ' ');
    if (name !== '' && name !== (person?.name ?? '')) out.name = name;
    const birth = (draft?.birth_date ?? '').slice(0, 10);
    if (birth !== '' && birth !== String(person?.birth_date ?? '').slice(0, 10)) out.birth_date = birth;
    return out;
}

/** O motivo é obrigatório e tem de ter pelo menos 3 caracteres (a regra do servidor). */
export function reasonIsValid(reason) {
    return (reason ?? '').trim().length >= 3;
}
