// LF-100454 — a caixa de email da gestora (página Email): a lógica pura da
// página, sem React, testada em tests/js/mailboxInbox.test.mjs.

// «atualizado há X» a partir da última leitura que correu bem (ISO 8601).
export function updatedAgo(iso, now = Date.now()) {
    if (!iso) return null;
    const at = Date.parse(iso);
    if (Number.isNaN(at)) return null;
    const minutes = Math.max(0, Math.floor((now - at) / 60000));
    if (minutes < 1) return "atualizado agora mesmo";
    if (minutes === 1) return "atualizado há 1 minuto";
    if (minutes < 60) return `atualizado há ${minutes} minutos`;
    const hours = Math.floor(minutes / 60);
    if (hours === 1) return "atualizado há 1 hora";
    if (hours < 24) return `atualizado há ${hours} horas`;
    const days = Math.floor(hours / 24);
    return days === 1 ? "atualizado há 1 dia" : `atualizado há ${days} dias`;
}

const lower = (e) => String(e || "").trim().toLowerCase();

function uniqueExcept(list, except) {
    const seen = new Set(except.map(lower));
    const out = [];
    for (const raw of list || []) {
        const e = lower(raw);
        if (!e || seen.has(e)) continue;
        seen.add(e);
        out.push(e);
    }
    return out;
}

// Os destinatários iniciais de cada modo do compositor. «me» é o endereço da
// caixa dela: nunca se escreve a si própria por omissão.
export function composeDefaults(mode, email, me) {
    if (mode === "new" || !email) return { to: [], cc: [] };
    if (mode === "forward") return { to: [], cc: [] };

    const received = email.direction === "in";
    const to = received
        ? uniqueExcept([email.from_email], [me])
        : uniqueExcept(email.to_emails, [me]);
    if (mode === "reply") return { to, cc: [] };

    // Responder a todos: quem escreveu + os outros destinatários e Cc.
    const others = received ? email.to_emails : [];
    return {
        to: uniqueExcept([...to, ...others], [me]),
        cc: uniqueExcept(email.cc_emails, [me, ...to, ...others]),
    };
}

// O assunto que o servidor vai pôr (só para mostrar; o servidor decide).
export function composeSubject(mode, email) {
    if (mode === "new" || !email) return "";
    const base = String(email.subject || "").replace(/^\s*((re|res|fw|fwd|enc|reenc)\s*:\s*)+/i, "").trim();
    return `${mode === "forward" ? "Enc: " : "Re: "}${base}`;
}

// O texto de partida: a mensagem original citada por baixo, como num
// programa de email.
export function composeBody(mode, email) {
    if (mode === "new" || !email) return "";
    const who = email.direction === "out" ? "Tu" : (email.from_name || email.from_email || "");
    const body = String(email.body || "");
    if (mode === "forward") {
        return [
            "",
            "",
            "---------- Mensagem encaminhada ----------",
            `De: ${who}${email.from_email && who !== email.from_email ? ` <${email.from_email}>` : ""}`,
            `Data: ${email.date_label || ""}`,
            `Assunto: ${email.subject || ""}`,
            `Para: ${(email.to_emails || []).join(", ")}`,
            "",
            body,
        ].join("\n");
    }
    const quoted = body.split("\n").map((l) => `> ${l}`).join("\n");
    return `\n\nEm ${email.date_label || ""}, ${who} escreveu:\n${quoted}`;
}

export const FOLDERS = [
    { key: "todos", label: "Todos" },
    { key: "recebidos", label: "Recebidos" },
    { key: "enviados", label: "Enviados" },
    { key: "por_ler", label: "Por ler" },
];
