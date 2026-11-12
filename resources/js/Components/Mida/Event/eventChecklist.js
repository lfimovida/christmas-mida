// LF-1737 — a lógica da página do evento (jantar de Natal da L&F), fora do
// React para se poder testar sem browser (tests/js/midaEventSetup.test.mjs).

/** Os passos 1-4 da lista; o 5.º («Começar») só abre com estes feitos. */
export const SETUP_STEPS = [
    {
        key: "tv",
        title: "Ligar o portátil à televisão",
        detail: "Cabo HDMI; no portátil escolha «Duplicar ecrã». Depois carregue em «Feito».",
        action: "Feito",
    },
    {
        key: "net",
        title: "Ligar à internet",
        detail: "Wi-Fi do restaurante ou o router 4G/5G. A página confirma a ligação sozinha.",
        action: "Verificar",
    },
    {
        key: "sound",
        title: "Som",
        detail: "Ligue a coluna e carregue em «Testar som»: a Mida diz «Olá, L&F!».",
        action: "Testar som",
    },
    {
        key: "mic",
        title: "Microfone",
        detail: "Ligue o microfone sem fios e permita o acesso quando o Chrome perguntar. Diga «teste».",
        action: "Testar microfone",
    },
];

/** «Começar» só com os quatro passos feitos (só `true` conta). */
export function canStart(done) {
    if (!done || typeof done !== "object") return false;
    return SETUP_STEPS.every((step) => done[step.key] === true);
}

/** O vídeo do ensaio, só http(s); qualquer outra coisa = sem botão. */
export function safeVideoUrl(url) {
    if (typeof url !== "string") return "";
    const value = url.trim();
    return /^https?:\/\/[^\s/]+/i.test(value) ? value : "";
}

/**
 * Os «chips» com os nomes de quem se apresentou. Um por nome (sem distinguir
 * maiúsculas); uma segunda apresentação do mesmo nome atualiza a área no
 * mesmo lugar. Os nomes vivem só nesta página: nada é guardado.
 */
export function nextGuests(chips, guest) {
    const name = typeof guest?.name === "string" ? guest.name.trim() : "";
    if (!name) return chips;
    const area = typeof guest?.area === "string" ? guest.area.trim() : "";
    const key = name.toLocaleLowerCase("pt-PT");
    const index = chips.findIndex((chip) => chip.name.toLocaleLowerCase("pt-PT") === key);
    if (index === -1) return [...chips, { name, area }];
    return chips.map((chip, i) => (i === index ? { name, area } : chip));
}

/** O que os botões dos jogos dizem à Mida (uma mensagem pré-definida). */
export const GAMES = [
    { key: "quiz", label: "Quiz de Natal", message: "Vamos jogar o Quiz de Natal da L&F! Faz-nos a primeira pergunta." },
    { key: "who", label: "Adivinha quem", message: "Vamos jogar ao «Adivinha quem» com as pessoas que já se apresentaram." },
    { key: "story", label: "História de Natal", message: "Conta-nos uma história de Natal curta com os nomes de quem já se apresentou." },
];

/** A primeira frase do palco, dita ao começar. */
export const OPENING_LINE =
    "Olá a todos! Eu sou a Mida. Hoje quero conhecer quem me criou. Passem o microfone e digam: «Eu sou… e trabalho em…».";

/** Lê um corpo SSE já completo em blocos {event, data} (o mesmo contrato do widget). */
export function parseSseBlocks(raw) {
    const events = [];
    let rest = raw;
    let idx;
    while ((idx = rest.indexOf("\n\n")) !== -1) {
        const block = rest.slice(0, idx);
        rest = rest.slice(idx + 2);
        const event = (block.match(/^event:\s*(.+)$/m) || [])[1]?.trim() || "message";
        const dataText = block
            .split("\n")
            .filter((line) => line.startsWith("data:"))
            .map((line) => line.slice(5).trim())
            .join("\n");
        let data = {};
        try {
            data = JSON.parse(dataText);
        } catch {
            /* ignorar um bloco estragado */
        }
        events.push({ event, data });
    }
    return { events, rest };
}
