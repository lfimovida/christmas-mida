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
        // LF-101093: tried and did not go out — never «Por enviar».
        case 'send_failed':
            return { tone: 'no', label: 'Não enviado — o envio falhou' };
        case 'type_off':
            return { tone: 'pending', label: 'Não enviado — tipo de email desligado' };
        case 'pending':
            return { tone: 'pending', label: 'Por enviar' };
        default:
            return { tone: 'pending', label: 'Por enviar' };
    }
}

/**
 * Wizard: whether the request goes out for this person on submit. It always
 * does (LF-1773, 19/11: the consultant can no longer turn one off), unless the
 * person has no valid email to send it to.
 */
export function rgpdWillSend(person) {
    return person?.email_valid !== false;
}

/** Wizard: how many requests go out on submit (never in training mode). */
export function rgpdRequestCount(people, mock = false) {
    if (mock) return 0;
    return (people ?? []).filter((person) => rgpdWillSend(person)).length;
}

/** Wizard: the policyholder's line (also «Tomador e 1.ª pessoa segura»). */
export function isHolderLine(person) {
    return (person?.role ?? '').startsWith('Tomador');
}

/** «proposta de seguro de Vida», never «proposta de seguro Seguro de Vida». */
export function insuranceProposalLabel(insuranceType) {
    const type = (insuranceType ?? '').trim();
    if (type === '') return 'proposta de seguro';
    return /^seguro\b/i.test(type) ? `proposta de ${type}` : `proposta de seguro ${type}`;
}

/** LF-101106 — the same rule once the policy is issued: «apólice de Seguro de Vida», never «apólice de seguro Seguro de Vida». */
export function insurancePolicyLabel(insuranceType) {
    return insuranceProposalLabel(insuranceType).replace(/^proposta/, 'apólice');
}

/**
 * LF-1773 — the staff card's line for a person whose CC the emission wizard
 * read: «CC lido na emissão a {data} · declarado por {consultor}». Without the
 * date and name (the coordinator's anonymised view): only that it happened.
 */
export function emissionCcReadLine(read) {
    if (!read) return null;
    let line = read.date ? `CC lido na emissão a ${read.date}` : 'CC lido na emissão';
    if (read.consultant) line += ` · declarado por ${read.consultant}`;
    return line;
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

/** LF-1923 — the policyholder's contact choices as the RGPD page says them: «Email Sim · WhatsApp Não». */
export function contactChoicesText(answers) {
    const yesNo = (value) => (value === true ? 'Sim' : value === false ? 'Não' : '—');
    return `Email ${yesNo(answers?.email)} · WhatsApp ${yesNo(answers?.whatsapp)}`;
}

/**
 * LF-100389 (U9, R2) — what the RGPD block needs from THIS viewer, as the
 * server counts it (InsuranceRgpdController::pendingActions, from the same
 * rule as the buttons): requests this viewer can send, and an erasure this
 * viewer confirms (`total`). A pending erasure is reported to whoever sees the
 * block (`erasure`), counted only for who confirms it.
 */
export function rgpdPendingActions(data) {
    const p = data?.pending_actions;
    if (!p) return { unsent: 0, erasure: false, total: 0 };
    return { unsent: Number(p.unsent) || 0, erasure: !!p.erasure, total: Number(p.count) || 0 };
}

/** U25: «Enviar pedido» while the request never went out; «Reenviar» once it did, or tried and failed. */
export function rgpdSendLabel(person, busy = false) {
    const first = ['none', 'pending'].includes(person?.state);
    if (busy) return first ? 'A enviar…' : 'A reenviar…';
    return first ? 'Enviar pedido' : 'Reenviar pedido';
}
