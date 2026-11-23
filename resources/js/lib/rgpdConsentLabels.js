// LF-1647: a retirada, a recusa e a expiração do consentimento RGPD partilham
// dois tipos de aviso (rgpd_consent_rejected / rgpd_consent_expired); o rótulo
// e o texto seguem o MOTIVO (data.reason), não o tipo.
const WITHDREW = ['client_withdrew_post_acceptance', 'client_withdrew_partial'];
const REFUSED = ['client_explicit', 'late_addition_explicit'];

/** Rótulo (chip) para os dois tipos; null = usar o do tipo. */
export function rgpdConsentTitle(type, reason) {
    if (type !== 'rgpd_consent_expired' && type !== 'rgpd_consent_rejected') return null;
    if (WITHDREW.includes(reason)) return 'Consentimento RGPD Retirado';
    if (type === 'rgpd_consent_expired' && REFUSED.includes(reason)) return 'Consentimento RGPD Recusado';
    return null;
}

/** Texto do aviso para os dois tipos. */
export function rgpdConsentMessage(type, data) {
    const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
    if (type === 'rgpd_consent_rejected') {
        const who = data.client_name ? ` — ${data.client_name}` : '';
        if (WITHDREW.includes(data.reason)) return `Cliente retirou o consentimento RGPD na proposta ${ref}${who}`;
        return `Cliente recusou o consentimento RGPD na proposta ${ref}${who}`;
    }
    const who = data.client_name ? ` — cliente ${data.client_name}` : '';
    if (data.reason === 'client_explicit') {
        return `Cliente recusou o consentimento RGPD na proposta ${ref}${who}. Proposta marcada como recusada.`;
    }
    if (data.reason === 'client_withdrew_post_acceptance') {
        return `Cliente retirou o consentimento RGPD na proposta ${ref}${who}. Dados removidos e proposta marcada como recusada.`;
    }
    if (data.reason === 'client_withdrew_partial') {
        return `Cliente retirou o consentimento RGPD na proposta ${ref}${who}. O crédito está escriturado: marketing, WhatsApp e Mida parados.`;
    }
    if (data.reason === 'late_addition_explicit') {
        return `Titular acrescentado a meio recusou o consentimento RGPD na proposta ${ref}${who}. O processo mantém-se.`;
    }
    return `Consentimento RGPD não recebido a tempo na proposta ${ref}${who}. Proposta marcada como recusada.`;
}

/**
 * LF-1731 — título do aviso no detalhe de um processo «Recusado RGPD». Numa
 * retirada depois de aceitar não é uma recusa (validação do cliente de 10/11);
 * a recusa, a expiração e os dados antigos sem motivo mantêm o título.
 */
export function rgpdRejectionHeadline(kind) {
    if (kind === 'withdrawn_post_acceptance') return 'Consentimento RGPD retirado — proposta encerrada';
    return 'Proposta recusada — RGPD não aceite';
}
