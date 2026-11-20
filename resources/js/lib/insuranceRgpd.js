// LF-1113 fase 1b — regras puras do cartão «Consentimento RGPD» de uma proposta de seguro.

// «Assinado em 19/11/2026, 11:54» only when the date came (the coordinator gets none).
const at = (label, date) => (date ? `${label} em ${date}` : label);

/** Estado do consentimento de uma pessoa → texto + tom do crachá (o mesmo vocabulário da demo). */
export function consentBadge(person) {
    switch (person?.state) {
        case 'signed':
            return { tone: 'ok', label: at('Assinado', person.signed_at) };
        case 'sent':
            return { tone: 'sent', label: at('Enviado', person.sent_at) };
        case 'rejected':
            return { tone: 'no', label: at('Recusado RGPD', person.rejected_at) };
        case 'withdrawn':
            return { tone: 'no', label: at('Retirado RGPD', person.rejected_at) };
        case 'email_invalid':
            return { tone: 'no', label: 'Email inválido — o pedido não saiu' };
        case 'pending':
            return { tone: 'pending', label: 'Por enviar' };
        default:
            return { tone: 'pending', label: 'Por enviar' };
    }
}

/**
 * Wizard: whether the request goes out for this person on submit. A person
 * without a valid email cannot be sent one, whatever the checkbox said.
 */
export function rgpdWillSend(person, entry) {
    return person?.email_valid !== false && (entry?.send ?? true);
}

/** Wizard: how many requests go out on submit (never in training mode). */
export function rgpdRequestCount(people, entryOf, mock = false) {
    if (mock) return 0;
    return (people ?? []).filter((person) => rgpdWillSend(person, entryOf(person.index))).length;
}

/** Wizard: the people whose request is off by choice and who still need a reason. */
export function rgpdMissingReasons(people, entryOf, mock = false) {
    if (mock) return [];
    return (people ?? []).filter((person) => {
        const entry = entryOf(person.index);
        return person.email_valid !== false && entry?.send === false && !(entry?.reason ?? '').trim();
    });
}

/** «proposta de seguro de Vida», never «proposta de seguro Seguro de Vida». */
export function insuranceProposalLabel(insuranceType) {
    const type = (insuranceType ?? '').trim();
    if (type === '') return 'proposta de seguro';
    return /^seguro\b/i.test(type) ? `proposta de ${type}` : `proposta de seguro ${type}`;
}

/** The card's red alert, singular or plural. */
export function rejectedAlert(count) {
    return count > 1
        ? `${count} pessoas recusaram ou retiraram o consentimento RGPD.`
        : 'Uma pessoa recusou ou retirou o consentimento RGPD.';
}

/** yyyy-mm-dd (what the date input and the server keep) → dd/mm/aaaa. */
export function displayDate(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value ?? ''));
    return match ? `${match[3]}/${match[2]}/${match[1]}` : value || '';
}

/**
 * An ISO timestamp → «19/11/2026, 11:54» in Lisbon time, the format of the
 * detail card (no seconds). Anything unreadable comes back as it was.
 */
export function displayDateTime(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return String(iso);
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'Europe/Lisbon' })
            .formatToParts(date)
            .map((part) => [part.type, part.value]),
    );
    return `${parts.day}/${parts.month}/${parts.year}, ${parts.hour}:${parts.minute}`;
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

/** Shown under the reason field when a correction is saved without a valid reason. */
export const REASON_ERROR = 'Indique o motivo da correção (pelo menos 3 caracteres).';

/** O motivo é obrigatório e tem de ter pelo menos 3 caracteres (a regra do servidor). */
export function reasonIsValid(reason) {
    return (reason ?? '').trim().length >= 3;
}
