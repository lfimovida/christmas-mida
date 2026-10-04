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

/** Destinatários por omissão: o 1.º titular (se tiver email); o resto opcional. */
export function defaultRecipients(recipients) {
    return {
        holder1: !!recipients?.holder1?.email,
        holder2: false,
        consultant: false,
    };
}

/** O corpo do pedido (sem os ficheiros), como o servidor o espera. */
export function sendPayload({ chosen, subject, body, documentIds }) {
    const to = [];
    if (chosen?.holder1) to.push('holder1');
    if (chosen?.holder2) to.push('holder2');
    return {
        to,
        cc_consultant: !!chosen?.consultant,
        subject: String(subject || '').trim(),
        body: String(body || ''),
        document_ids: [...(documentIds || [])],
    };
}

/** Rótulo do estado do link de resposta de um email enviado. */
export function replyStateLabel(reply) {
    switch (reply?.state) {
        case 'received':
            return `Cliente respondeu em ${reply.replied_at}`;
        case 'expired':
            return 'Link de resposta expirado';
        case 'closed':
            return 'Link de resposta fechado';
        default:
            return reply?.expires_at ? `A aguardar resposta (link até ${reply.expires_at})` : 'A aguardar resposta';
    }
}
