// LF-1101 — os títulos que a gestora escreveu no cartão «Outros documentos»
// e que seguem para o servidor: sem espaços a mais, sem vazios, sem repetidos
// (ignorando maiúsculas), cortados ao limite do servidor.
export function extraTitlesToSend(drafts, max = 120) {
    const seen = new Set();
    const out = [];
    for (const raw of drafts || []) {
        const title = String(raw ?? '').replace(/\s+/g, ' ').trim().slice(0, max);
        const key = title.toLocaleLowerCase('pt-PT');
        if (!title || seen.has(key)) continue;
        seen.add(key);
        out.push(title);
    }
    return out;
}

// LF-1792 — o mesmo, com o formulário (opcional) de cada linha. Os índices de
// `templates` seguem os de `titles` DEPOIS da limpeza (o servidor junta-os pela
// posição): um formulário numa linha vazia ou repetida não segue.
export function extraRequestsToSend(drafts, files = [], max = 120) {
    const seen = new Set();
    const titles = [];
    const templates = {};
    (drafts || []).forEach((raw, i) => {
        const title = String(raw ?? '').replace(/\s+/g, ' ').trim().slice(0, max);
        const key = title.toLocaleLowerCase('pt-PT');
        if (!title || seen.has(key)) return;
        seen.add(key);
        if (files && files[i]) templates[titles.length] = files[i];
        titles.push(title);
    });
    return { titles, templates };
}

// LF-1792 — um formulário que o servidor vai recusar, dito antes de enviar.
// null = aceite. (O servidor confirma pelo conteúdo.)
export const TEMPLATE_EXTENSIONS = ['pdf', 'docx', 'jpg', 'jpeg', 'png'];

export function templateFileProblem(file, maxMb = 16, extensions = TEMPLATE_EXTENSIONS) {
    if (!file) return null;
    const name = String(file.name || '');
    const ext = name.includes('.') ? name.split('.').pop().toLowerCase() : '';
    if (!extensions.includes(ext)) return 'O formulário tem de ser um PDF, um documento Word (.docx) ou uma imagem (JPG/PNG).';
    if (typeof file.size === 'number' && file.size > maxMb * 1024 * 1024) return `O formulário tem no máximo ${maxMb} MB.`;
    return null;
}
