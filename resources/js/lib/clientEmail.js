// LF-1459 — «Enviar email ao cliente»: as regras do compositor que se testam
// sem browser. O servidor volta a verificar tudo; isto é só para a gestora
// saber ANTES de carregar em «Enviar» o que vai ser recusado.

const ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

/** "2,4 MB" / "830 KB" — tamanhos legíveis em pt-PT. */
export function sizeLabel(bytes) {
    const n = Number(bytes) || 0;
    if (n >= 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1).replace('.', ',')} MB`;
    return `${Math.max(1, Math.round(n / 1024))} KB`;
}

export function extensionOf(name) {
    const m = /\.([A-Za-z0-9]+)$/.exec(String(name || ''));
    return m ? m[1].toLowerCase() : '';
}

/**
 * Os problemas dos anexos escolhidos, em frases pt-PT (lista vazia = pode
 * seguir). $files: [{name, size}] carregados; $documents: [{size}] do processo.
 */
export function attachmentProblems(files, documents, limits) {
    const problems = [];
    const maxFile = Number(limits?.max_file_bytes) || 10 * 1024 * 1024;
    const maxTotal = Number(limits?.max_total_bytes) || 20 * 1024 * 1024;
    const maxFiles = Number(limits?.max_files) || 10;

    for (const f of files || []) {
        if (!ALLOWED_EXTENSIONS.includes(extensionOf(f.name))) {
            problems.push(`«${f.name}» não é PDF, JPG ou PNG.`);
        } else if ((Number(f.size) || 0) > maxFile) {
            problems.push(`«${f.name}» tem ${sizeLabel(f.size)}: o máximo por ficheiro é ${sizeLabel(maxFile)}.`);
        }
    }
    const count = (files || []).length + (documents || []).length;
    if (count > maxFiles) {
        problems.push(`No máximo ${maxFiles} anexos por email.`);
    }
    const total = [...(files || []), ...(documents || [])].reduce((s, f) => s + (Number(f.size) || 0), 0);
    if (total > maxTotal) {
        problems.push(`Os anexos somam ${sizeLabel(total)}: o máximo por email é ${sizeLabel(maxTotal)}.`);
    }
    return problems;
}

/**
 * The holder recipient keys the server offers, in order: holder1, holder2, …
 * (LF-1494: a company process has one per managing partner, with no limit).
 */
export function holderKeys(recipients) {
    return Object.keys(recipients || {})
        .filter((k) => /^holder\d+$/.test(k) && recipients[k])
        .sort((a, b) => Number(a.slice(6)) - Number(b.slice(6)));
}

/** Destinatários por omissão: o 1.º titular (se tiver email); o resto opcional. */
export function defaultRecipients(recipients) {
    const chosen = { holder1: !!recipients?.holder1?.email, holder2: false, consultant: false };
    for (const key of holderKeys(recipients)) {
        if (key !== 'holder1') chosen[key] = false;
    }
    return chosen;
}

/** O corpo do pedido (sem os ficheiros), como o servidor o espera. */
export function sendPayload({ chosen, subject, body, documentIds }) {
    const to = holderKeys(chosen).filter((key) => chosen[key] === true);
    return {
        to,
        // LF-1469 (ronda 4): os bancos do processo escolhidos (ids de bank_contacts).
        banks: [...(chosen?.banks || [])],
        cc_consultant: !!chosen?.consultant,
        subject: String(subject || '').trim(),
        body: String(body || ''),
        document_ids: [...(documentIds || [])],
    };
}

/**
 * Rótulo do link de resposta de UM titular (cada titular tem o seu).
 * link: {recipient, state: open|expired|closed, expires_at, last_reply_at, files_count}
 */
export function replyStateLabel(link) {
    const who = link?.recipient ? `${link.recipient}: ` : '';
    const n = Number(link?.files_count) || 0;
    const got = n > 0 ? `${n} ${n === 1 ? 'ficheiro recebido' : 'ficheiros recebidos'}${link.last_reply_at ? ` (último em ${link.last_reply_at})` : ''}` : null;
    switch (link?.state) {
        case 'expired':
            return `${who}${got ? `${got} · ` : ''}link expirado`;
        case 'closed':
            return `${who}${got ? `${got} · ` : ''}link fechado`;
        default: {
            const open = link?.expires_at ? `link aberto até ${link.expires_at}` : 'link aberto';
            return `${who}${got ? `${got} · ` : 'a aguardar resposta · '}${open}`;
        }
    }
}

/**
 * Aviso no compositor: o consultor em cópia com documentos do processo
 * escolhidos — o servidor recusa se ele não os puder ver.
 */
export function consultantCopyWarning(chosen, documentIds, consultantDocumentIds = []) {
    if (!chosen?.consultant) return null;
    const visible = new Set(consultantDocumentIds || []);
    if (!(documentIds || []).some((id) => !visible.has(id))) return null;
    return 'O consultor em cópia recebe os anexos: se ele não puder ver estes documentos do processo, o envio é recusado. Tira-o da cópia ou não anexes documentos do processo.';
}
