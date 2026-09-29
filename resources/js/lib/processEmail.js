// LF-100372 — email dos processos: a lógica pura do separador (sem React),
// testada em tests/js/processEmail.test.mjs.

// Onde começa, no texto de um email, a mensagem anterior que os programas de
// email põem por baixo de uma resposta. Tudo a partir daí fica recolhido
// («Mostrar texto citado»): o fio já mostra essa mensagem noutro cartão.
const QUOTE_MARKERS = [
    /^\s*>/,
    /^\s*-{2,}\s*(original message|mensagem original)\s*-{2,}\s*$/i,
    /^\s*_{5,}\s*$/,
    /^\s*(em|on)\s.+(escreveu|wrote)\s*:\s*$/i,
];

export function splitQuoted(text) {
    const value = String(text ?? "");
    const lines = value.split("\n");
    for (let i = 0; i < lines.length; i++) {
        if (QUOTE_MARKERS.some((re) => re.test(lines[i]))) {
            const own = lines.slice(0, i).join("\n").replace(/\s+$/, "");
            // Uma mensagem que É só citação (reencaminhamento sem texto) não
            // fica vazia: mostra-se inteira.
            if (own.trim() === "") return { own: value, quoted: "" };
            return { own, quoted: lines.slice(i).join("\n") };
        }
    }
    return { own: value, quoted: "" };
}

// «a@b.pt, c@d.pt; e@f.pt» → ["a@b.pt", "c@d.pt", "e@f.pt"], sem repetidos.
export function parseRecipients(input) {
    const seen = new Set();
    const out = [];
    for (const raw of String(input ?? "").split(/[,;\s]+/)) {
        const email = raw.trim().toLowerCase();
        if (!email || seen.has(email)) continue;
        seen.add(email);
        out.push(email);
    }
    return out;
}

// O mínimo que o browser consegue verificar antes do servidor, que volta a
// verificar tudo.
export function invalidRecipients(list) {
    return (list || []).filter((e) => !/^[^\s@<>,;"]+@[^\s@<>,;"]+\.[^\s@<>,;"]{2,}$/.test(e));
}

// Destinatários por omissão de uma resposta: quem escreveu (se não foi ela).
export function replyRecipients(email, myAddress) {
    const me = String(myAddress || "").toLowerCase();
    if (!email) return [];
    if (email.direction === "in" && email.from_email) return [email.from_email.toLowerCase()];
    return (email.to || []).map((e) => String(e).toLowerCase()).filter((e) => e && e !== me);
}

// O assunto de uma resposta, como o servidor o vai escrever: «Re: » + o
// assunto original sem prefixos repetidos, com o token deste processo.
export function replySubjectPreview(subject, token) {
    let base = String(subject ?? "").replace(/\[\s*LF-\s*[A-Za-z0-9._\-/]+?\s*\]/gi, "");
    base = base.replace(/^\s*((re|res|fw|fwd|enc|reenc)\s*:\s*)+/i, "").replace(/\s{2,}/g, " ").trim();
    return `Re: ${token}${base ? " " + base : ""}`;
}

// Agrupa os itens do fio (já ordenados) por dia, mantendo a ordem.
export function groupByDay(items) {
    const groups = [];
    let current = null;
    for (const item of items || []) {
        const day = item.day || "";
        if (!current || current.day !== day) {
            current = { day, items: [] };
            groups.push(current);
        }
        current.items.push(item);
    }
    return groups;
}

// «2026-09-29» → «29-09-2026».
export function dayLabel(day) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(day || ""));
    return m ? `${m[3]}-${m[2]}-${m[1]}` : String(day || "");
}
