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
