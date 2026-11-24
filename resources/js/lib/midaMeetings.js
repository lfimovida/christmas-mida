// LF-100512 — utilitários das páginas «Reuniões da Mida» (sem React, para
// poderem ser testados em tests/js/midaMeetingsPages.test.mjs).

const STATUS_CLASSES = {
    scheduled: "bg-neutral-100 text-neutral-700",
    joining: "bg-amber-100 text-amber-800",
    live: "bg-green-100 text-green-800",
    ended: "bg-blue-100 text-blue-800",
    failed: "bg-red-100 text-red-700",
};

export function statusClass(status) {
    return STATUS_CLASSES[status] ?? STATUS_CLASSES.scheduled;
}

export function meetingDate(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return d.toLocaleString("pt-PT", {
        timeZone: "Europe/Lisbon",
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });
}

export function eventTime(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return d.toLocaleTimeString("pt-PT", { timeZone: "Europe/Lisbon", hour: "2-digit", minute: "2-digit", second: "2-digit" });
}

// Junta os eventos novos aos que já estão no ecrã, sem repetir (o polling pode
// devolver um evento que o primeiro render já trouxe) e por ordem de id.
export function mergeEvents(current, incoming) {
    const seen = new Set(current.map((e) => e.id));
    const fresh = (incoming || []).filter((e) => !seen.has(e.id));
    if (fresh.length === 0) return current;
    return [...current, ...fresh].sort((a, b) => a.id - b.id);
}

// Polling de 3 s enquanto a reunião não terminou; depois do `ended`, de 30 em
// 30 s até a ata chegar (chega minutos depois do fim); depois disso, nada.
export const POLL_MS = 3000;
export const SLOW_POLL_MS = 30000;

export function pollInterval(meeting) {
    if (!meeting) return null;
    if (!meeting.is_finished) return POLL_MS;
    if (meeting.status === "ended" && !meeting.has_minutes) return SLOW_POLL_MS;
    if (meeting.minutes_retry_pending && !meeting.has_minutes) return SLOW_POLL_MS;
    // LF-100740: depois do fim, continua a perguntar só enquanto a captação
    // estiver num estado que ainda muda (a correr, a iniciar, a parar), para o
    // botão sair quando o worker der a paragem. `blocked` nunca sai de
    // `blocked` (worker e MeetingCapture::apply), por isso não se pergunta.
    // Libertada (worker sem a reunião) ou apagada (callbacks recusados), o estado
    // guardado já não muda: deixa de perguntar.
    if (meeting.is_finished && CAPTURE_STILL_RUNNING.includes(meeting.capture?.state)
        && !meeting.worker_released && !meeting.transcript_purged_at) return SLOW_POLL_MS;
    return null;
}

// LF-100740 — numa reunião terminada (`ended`/`failed`, o `is_finished` do
// servidor) os comandos ao vivo (captação, Silenciar, Sugestões, Tirar da
// reunião, Dizer, Simular) deixam de aparecer: ficam detalhes, ata,
// transcrição, consumos e downloads. Única exceção: «Parar captação» continua
// enquanto a captação ainda se der como ativa, porque o servidor aceita parar
// a captação depois do fim de propósito (válvula de segurança). Inclui
// `blocked`: o worker bloqueia precisamente quando a gravação pode continuar
// (provider_stop_unconfirmed, capture_start_unconfirmed,
// unexpected_provider_capture…) e o stop() dele volta a pedir a paragem ao
// fornecedor. Só o bloqueio por omissão do servidor (nunca houve evento de
// captação: MeetingCapture::default, `capture_not_verified`) não mostra o
// botão; `stored_capture_unavailable` (o estado guardado não se lê) mostra-o.
// Depois de o worker libertar a reunião (`worker_released`) o servidor recusa a
// paragem: em vez do botão, um aviso, e só quando a captação ainda se der como
// possivelmente ativa. Dados apagados sem libertação não tiram o botão: o worker
// pode ainda ter a reunião.
const CAPTURE_STILL_RUNNING = ["capturing", "starting", "stopping"];
const CAPTURE_NEVER_REPORTED = ["capture_not_verified"];

export function meetingControls(meeting) {
    const finished = !!meeting?.is_finished;
    const capture = meeting?.capture ?? {};
    const mayStillRecord = CAPTURE_STILL_RUNNING.includes(capture.state)
        || (capture.state === "blocked" && !CAPTURE_NEVER_REPORTED.includes(capture.reason ?? "capture_not_verified"));
    const unreachable = !!meeting?.worker_released;
    return {
        live: !finished,
        stopCaptureAfterEnd: finished && mayStillRecord && !unreachable,
        stopCaptureUnreachable: finished && mayStillRecord && unreachable,
    };
}

export function shouldPoll(meeting) {
    return pollInterval(meeting) !== null;
}

export const KIND_LABELS = {
    transcript: "Transcrição",
    mida_said: "Mida disse",
    decision: "Decisão da Mida",
    chat: "Chat",
    state: "Estado",
    error: "Erro",
};

// Fala (transcrição, chat e o que a Mida disse) vs. execução do worker (estados, erros, decisões técnicas).
// Ordem de APRESENTAÇÃO: cronológica por `at`, desempate por id. O id continua a ser a identidade do evento
// (deduplicação em mergeEvents e paginação ?after=<id>): eventos recuperados mais tarde da transcrição final
// têm ids altos mas horas anteriores. Um evento sem hora válida herda a do anterior (por id), para ficar no sítio.
export function chronological(events = []) {
    let carry = -Infinity;
    return [...events].sort((a, b) => a.id - b.id)
        .map((event) => { const at = Date.parse(event.at); if (Number.isFinite(at)) carry = at; return { event, at: carry }; })
        .sort((a, b) => (a.at === b.at ? 0 : a.at - b.at) || a.event.id - b.event.id)
        .map(({ event }) => event);
}

export function meetingEvents(events = []) {
    const transcript = [], diagnostics = [];
    for (const event of chronological(events)) {
        if (["transcript", "chat", "mida_said"].includes(event.kind)) transcript.push(event);
        else diagnostics.push(event);
    }
    return { transcript, diagnostics };
}

// Teclado dos separadores (padrão ARIA «tabs», ativação automática): setas com volta, Home e End.
export function nextTab(tabs, current, key) {
    const i = tabs.indexOf(current);
    if (i < 0) return null;
    if (key === "ArrowRight") return tabs[(i + 1) % tabs.length];
    if (key === "ArrowLeft") return tabs[(i + tabs.length - 1) % tabs.length];
    if (key === "Home") return tabs[0];
    if (key === "End") return tabs[tabs.length - 1];
    return null;
}

const unknownSpeaker = (name) => !name || /^(?:Participante(?:\s+(?:\d+|\?))?|Orador(?:\s+(?:\d+|\?))?|Unknown|Speaker\s*\d*)$/i.test(name);

export function meetingSpeakers(participants = [], events = []) {
    const identified = [...new Set(participants.filter((name) => typeof name === "string").map((name) => name.trim()).filter((name) => !unknownSpeaker(name)))];
    const speakers = events.filter((event) => event.kind === "transcript").map((event) => (event.speaker || "").trim());
    return {
        identified,
        unassociated: [...new Set(speakers.filter((name) => !unknownSpeaker(name) && !identified.includes(name)))],
        unknown: speakers.some(unknownSpeaker),
    };
}

// O worker escreve o título genérico «Ata — Reunião — ata para revisão» (o aviso
// de revisão já vem na linha «Revisão necessária»). No ecrã e no PDF a ata leva
// o título da reunião; atas antigas guardadas com o genérico também.
export const GENERIC_MINUTES_TITLE = /^#\s+Ata\s+—\s+Reunião\s+—\s+ata para revisão[ \t]*$/m;
export function minutesWithMeetingTitle(text = "", title = "") {
    const clean = String(title || "").replace(/[\r\n]+/g, " ").trim();
    return clean && typeof text === "string" ? text.replace(GENERIC_MINUTES_TITLE, () => `# Ata — ${clean}`) : text;
}

export function minutesWarnings(text = "", participants = []) {
    const section = (title) => text.match(new RegExp(`(?:^|\\n)#{1,6}\\s+${title}[^\\n]*\\n([\\s\\S]*?)(?=\\n#{1,6}\\s|$)`, "i"))?.[1] || "";
    const warnings = [];
    if ((section("Resumo").match(/\[\d+:\d{2}\]/g) || []).length >= 2) warnings.push("O resumo cita falas da transcrição em vez de as resumir. Reveja-o antes de partilhar a ata.");
    if (/\[\d+:\d{2}\].*Mida:/.test(section("Decisões"))) warnings.push("As decisões recebidas incluem falas transcritas da Mida. Confirme possíveis repetições no conteúdo gerado.");
    if (participants.length && /\(nenhuma\)/i.test(section("Participantes"))) warnings.push("A ata recebida não incluiu os participantes identificados pela fonte da reunião.");
    return warnings;
}

// Consumo da reunião (usage do worker). `recall_seconds` é estimado (o worker
// só vê as horas dos estados da Recall); STT, TTS e tokens são exatos. O worker
// diz quais são estimativas em `usage.estimated`; sem essa lista, a Recall
// conta como estimada na mesma.
const USAGE_FIELDS = [
    ["recall_seconds", "Tempo do bot na Recall", (v) => formatDuration(v)],
    ["stt_seconds", "Áudio transcrito (Azure STT)", (v) => formatDuration(v)],
    ["tts_chars", "Texto falado (Azure TTS)", (v) => `${Math.round(v).toLocaleString("pt-PT")} caracteres`],
    ["llm_tokens", "Tokens do modelo (Azure OpenAI)", (v) => Math.round(v).toLocaleString("pt-PT")],
];

export function formatDuration(seconds) {
    const s = Math.max(0, Math.round(Number(seconds) || 0));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const r = s % 60;
    return h > 0 ? `${h} h ${String(m).padStart(2, "0")} min` : `${m} min ${String(r).padStart(2, "0")} s`;
}

export function usageRows(usage) {
    if (!usage || typeof usage !== "object") return [];
    const estimated = new Set(Array.isArray(usage.estimated) ? usage.estimated : ["recall_seconds"]);
    estimated.add("recall_seconds");
    const incomplete = usage.incomplete === true || usage.quality === "incomplete";
    const unknown = new Set(Array.isArray(usage.unknown) ? usage.unknown : []);
    return USAGE_FIELDS.filter(([key]) => typeof usage[key] === "number" || unknown.has(key)).map(([key, label, format]) => ({
        key,
        label,
        value: typeof usage[key] === "number" ? format(usage[key]) : "Desconhecido",
        estimated: estimated.has(key),
        incomplete,
    }));
}
