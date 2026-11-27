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
    // Um segundo cumprimento sem área (ex.: no meio de um jogo) não apaga a que já havia.
    return chips.map((chip, i) => (i === index ? { name, area: area || chip.area } : chip));
}

/**
 * O quadro de pontuação que o árbitro dos jogos (MidaEventGames::referee) mandou mostrar. Cada linha é o TOTAL
 * dessa pessoa: no mesmo jogo, as linhas novas substituem as dessa pessoa e as
 * outras ficam (o servidor manda o quadro inteiro); um jogo novo começa
 * um quadro novo. Um quadro inválido deixa o anterior.
 */
export function nextScoreboard(board, score) {
    const rows = Array.isArray(score?.scores) ? score.scores : null;
    if (!rows) return board;
    const clean = rows
        .map((row) => ({ name: typeof row?.name === "string" ? row.name.trim() : "", points: Number(row?.points) }))
        .filter((row) => row.name && Number.isFinite(row.points));
    if (clean.length === 0) return board;
    const game = typeof score?.game === "string" ? score.game.trim() : "";
    const key = (name) => name.toLocaleLowerCase("pt-PT");
    const same = board && key(board.game || "") === key(game);
    const merged = same ? [...board.scores] : [];
    for (const row of clean) {
        const index = merged.findIndex((r) => key(r.name) === key(row.name));
        if (index === -1) merged.push(row);
        else merged[index] = row;
    }
    return { game, scores: merged.sort((a, b) => b.points - a.points) };
}

/** Quantas linhas do quadro o palco mostra (t34, ensaio 26/11: 13+ linhas empurravam os botões para fora do ecrã). */
export const SCOREBOARD_ROWS = 8;

/** As linhas que o palco mostra (as primeiras, já ordenadas) e quantas ficam de fora. */
export function visibleScores(scores, max = SCOREBOARD_ROWS) {
    const rows = Array.isArray(scores) ? scores : [];
    return { shown: rows.slice(0, max), more: Math.max(0, rows.length - max) };
}

/** Os botões vindos do servidor (MidaEventGames), ou os de sempre se não vierem. */
export function gameButtons(games) {
    const list = Array.isArray(games)
        ? games.filter((g) => g && typeof g.label === "string" && g.label.trim() && typeof g.message === "string" && g.message.trim())
        : [];
    return list.length > 0
        ? list.map((g, i) => ({
              key: String(g.key || i),
              label: g.label,
              message: g.message,
              // André 27/11: a stage countdown (s), whether the ranking shows, and the closing line that ends the game.
              timer: Number.isFinite(Number(g.timer)) ? Math.max(0, Math.min(900, Math.round(Number(g.timer)))) : 0,
              scored: g.scored !== false,
              closing: typeof g.closing === "string" ? g.closing : "",
              bareAnswers: g.bare_answers !== false,
          }))
        : GAMES;
}

/**
 * Os comandos de quem conduz o jogo no portátil (aparecem depois de começar um
 * jogo). As teclas imitam o modo apresentador: → próxima, «b» parar.
 */
export const GAME_CONTROLS = [
    { key: "next", label: "Próxima pergunta", message: "Próxima pergunta, por favor.", hotkey: "ArrowRight" },
    { key: "score", label: "Pontuação", message: "Qual é a pontuação?", hotkey: "p" },
    { key: "stop", label: "Parar o jogo", message: "Vamos parar o jogo por agora.", hotkey: "b" },
];

/** O comando de uma tecla, ou null (nunca enquanto se escreve num campo). */
export function controlForKey(event) {
    const tag = String(event?.target?.tagName || "").toUpperCase();
    if (tag === "INPUT" || tag === "TEXTAREA" || event?.target?.isContentEditable) return null;
    if (event?.ctrlKey || event?.metaKey || event?.altKey) return null;
    const key = String(event?.key || "");
    return GAME_CONTROLS.find((c) => c.hotkey === key || c.hotkey === key.toLowerCase()) || null;
}

/** O que os botões dos jogos dizem à Mida (uma mensagem pré-definida). */
export const GAMES = [
    { key: "quiz", label: "Quizz de Natal", message: "Vamos jogar o Quizz de Natal da L&F! Faz-nos a primeira pergunta." },
    { key: "who", label: "Adivinha quem", message: "Vamos jogar ao «Adivinha quem» com as pessoas que já se apresentaram." },
    { key: "story", label: "História de Natal", message: "Conta-nos uma história de Natal curta com os nomes de quem já se apresentou." },
];

/** A primeira frase do palco, dita ao começar. */
export const OPENING_LINE =
    "Olá a todos! Eu sou a Mida. Hoje quero conhecer quem me criou. Passem o microfone e digam: «Mida, eu sou… e trabalho em…».";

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

// ---------------------------------------------------------- recuperação --
// LF-1737 (André 24/11: «I won't be there, needs to be autonomous»): ninguém
// nosso está no jantar, por isso o palco recupera sozinho de uma falha de rede
// ou da voz, e diz em palavras simples o que está a acontecer.

/** Espera antes da próxima verificação da ligação: 2 s, 5 s, 10 s e depois 15 s. */
export function reconnectDelay(attempt) {
    const steps = [2000, 5000, 10000];
    return steps[Math.max(0, attempt)] ?? 15000;
}

/**
 * Reabrir o microfone? Só no palco, com voz, sem ela a falar ou a pensar, sem
 * um teste em curso e com a ligação de pé (sem rede o reconhecimento falharia
 * outra vez). Cobre o reconhecimento que parou por erro de rede e não voltou.
 */
export function shouldReopenMic({ stage, eventVoice, listening, speaking, loading, testing = false, connection = "ok", paused = false }) {
    return !!(stage && eventVoice && !paused && !listening && !speaking && !loading && !testing && connection === "ok");
}

/**
 * LF-1737 (Natal, André): on stage Mida kept answering the room's own talk. «Pausar escuta» closes
 * the microphone and nothing reopens it (hands-free, the 4 s watchdog, the end of her speech)
 * until «Retomar escuta». She still finishes what she is saying; the game buttons still work.
 */
export const PAUSE_HOTKEY = "m";

/** The «m» key toggles the pause; never while typing, never with Ctrl/Cmd/Alt (same rules as the game keys), never on a held key. */
export function isPauseKey(event) {
    const tag = String(event?.target?.tagName || "").toUpperCase();
    if (tag === "INPUT" || tag === "TEXTAREA" || event?.target?.isContentEditable) return false;
    if (event?.ctrlKey || event?.metaKey || event?.altKey) return false;
    // t75 LOW-1: holding «m» repeats the keydown; only the first press toggles.
    if (event?.repeat) return false;
    return String(event?.key || "").toLowerCase() === PAUSE_HOTKEY;
}

/** Hands-free (continuous recognition + its own restart after a session ends) only on stage and not paused. */
export function handsFree({ stage, paused = false }) {
    return !!(stage && !paused);
}

/** The line under her answer: what the room sees. */
export function micStatusLabel({ paused = false, loading = false, speaking = false, listening = false }) {
    if (loading) return "A pensar…";
    if (speaking) return paused ? "A falar · escuta em pausa" : "A falar";
    if (paused) return "Em pausa · não estou a ouvir";
    return listening ? "A ouvir" : "Microfone desligado";
}

/** O que dizer na faixa do palco para cada estado da ligação ("ok" = nada). */
export function connectionBanner(connection) {
    if (connection === "offline") {
        return "Sem internet. A Mida volta sozinha assim que a ligação voltar. Se demorar, mude para o router 4G/5G ou carregue em «Vídeo da Mida».";
    }
    if (connection === "session") {
        return "A sessão do jantar terminou. Abra outra vez a ligação do jantar (a mesma de hoje) neste portátil.";
    }
    return "";
}

/** Uma resposta do servidor que diz que a sessão acabou (e não a rede). */
export function isSessionLost(status) {
    return status === 401 || status === 419;
}

/** A frase dita quando a ligação volta. */
export const BACK_LINE = "Já voltei! Onde é que íamos? Podem repetir, por favor.";

/**
 * LF-1737 H1: an open stream that sends no bytes for this long is cut (the event Wi-Fi can
 * stall without closing, and then no «offline» event fires). 60 s, not less: one model call
 * may wait out two 429 Retry-After pauses (~30 s each) without sending a byte (t6y on #1096).
 * A server heartbeat would let this go lower: follow-up card after the event.
 */
export const STREAM_IDLE_MS = 60000;

/**
 * LF-1737 H1 — POST the turn and read the SSE body as text chunks, cut by `controller`:
 * after `idleMs` with no bytes (the timer restarts on every chunk), or when the caller
 * aborts it (window «offline», a new turn). A cut rejects, so the page's catch shows the
 * offline banner and the reconnect probe takes over. `check(response)` may throw (session
 * lost, not a stream). Races every await with the abort, so a stalled fetch or a stalled
 * read never hangs the turn even where the body ignores the signal.
 */
export async function readEventStream(fetchImpl, url, init, { controller = new AbortController(), idleMs = STREAM_IDLE_MS, check, onText }) {
    const { signal } = controller;
    const cut = new Promise((_, reject) => {
        const fail = () => reject(signal.reason instanceof Error ? signal.reason : new Error(String(signal.reason ?? "aborted")));
        if (signal.aborted) fail();
        else signal.addEventListener("abort", fail, { once: true });
    });
    cut.catch(() => {});
    let timer;
    const arm = () => {
        clearTimeout(timer);
        timer = setTimeout(() => controller.abort(new Error("idle")), idleMs);
    };
    let reader = null;
    try {
        arm();
        const response = await Promise.race([fetchImpl(url, { ...init, signal }), cut]);
        check?.(response);
        reader = response.body.getReader();
        const decoder = new TextDecoder();
        // eslint-disable-next-line no-constant-condition
        while (true) {
            const { done, value } = await Promise.race([reader.read(), cut]);
            if (done) break;
            arm();
            onText(decoder.decode(value, { stream: true }));
        }
    } catch (e) {
        reader?.cancel?.().catch?.(() => {});
        throw e;
    } finally {
        clearTimeout(timer);
    }
}

/**
 * LF-1737 (Natal, André): on stage she answers ONLY when someone talks to her. A final transcript
 * goes to Mida when «Mida» is among its first WAKE_WORD_WINDOW words, under any of the spellings
 * the speech recogniser writes it. The phrase goes as heard; only a name that OPENS it is taken out
 * («Mida, qual é a pontuação?» → «qual é a pontuação?»). Everything else is ignored, and never shown.
 * («mira» is not a spelling: «a mira está torta» woke her.) Games and the setup mic test do not need the name.
 */
export const WAKE_WORDS = ["mida", "mída", "nida", "midas", "mi da"];

export const WAKE_WORD_WINDOW = 4;

const fold = (w) => String(w).normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().replace(/[^a-z0-9]/g, "");

/** @returns {{ addressed: boolean, text: string }} text = what to send (a leading name taken out) */
export function wakeWord(raw) {
    const text = String(raw ?? "").trim();
    const words = text.split(/\s+/).filter(Boolean);
    const folded = words.map(fold);
    const forms = WAKE_WORDS.map((w) => w.split(/\s+/).map(fold));
    for (let i = 0; i < Math.min(words.length, WAKE_WORD_WINDOW); i++) {
        for (const form of forms) {
            if (form.every((part, k) => folded[i + k] === part)) {
                // t70/t34: cutting the name out mid-sentence mangles it («olha a está gira»): only a leading name goes.
                if (i > 0) return { addressed: true, text };
                const rest = words.slice(form.length).join(" ").replace(/^[\s,;:.!?¿¡-]+/, "").trim();
                return { addressed: true, text: rest !== "" && /[\p{L}\p{N}]/u.test(rest) ? rest : text };
            }
        }
    }
    return { addressed: false, text };
}

/**
 * André 27/11 14:4xZ (prod: «she is very unresponsive»): the stage toggle «Responder sem dizer Mida».
 * ON (the default) = every spoken turn reaches her and any guest may interrupt her; OFF = the
 * «Mida, …» rule. While a game countdown runs (team prep) the «Mida, …» rule holds either way.
 * Her own voice is never a guest (isOwnEcho, at the call site).
 */
export const OPEN_MIC_STORAGE_KEY = "mida-evento-open-mic";
export function openMicFromStorage(storage) {
    try {
        return storage?.getItem?.(OPEN_MIC_STORAGE_KEY) !== "0";
    } catch {
        return true;
    }
}
export function saveOpenMic(storage, on) {
    try {
        storage?.setItem?.(OPEN_MIC_STORAGE_KEY, on ? "1" : "0");
    } catch {
        // private window / blocked storage: the toggle still works for this page
    }
}
/** t73 a1 (7b11b5c): a game that takes only «Mida, …» (bare_answers false, «Vendam-me isto!») keeps the rule, toggle or not. */
export function openMicActive({ openMic = false, playing = false, bareAnswers = true } = {}) {
    return Boolean(openMic) && !(playing && bareAnswers === false);
}
const openFor = ({ openMic = false, timerRunning = false }) => Boolean(openMic) && !timerRunning;

/** What happens to a heard phrase on stage: "send" (with text) or "ignore". */
export function routeTranscript(raw, { playing = false, openMic = false, timerRunning = false } = {}) {
    const text = String(raw ?? "").trim();
    if (text === "") return { action: "ignore", text };
    if (playing) return { action: "send", text };
    const w = wakeWord(text);
    if (w.addressed) return { action: "send", text: w.text };
    return openFor({ openMic, timerRunning }) ? { action: "send", text } : { action: "ignore", text };
}

/** Words of 3+ letters: a cough, «hã» or a clink does not interrupt her. */
export const BARGE_IN_MIN_WORDS = 2;

/** LF-1737: whether a partial phrase may cut her off (the caller also drops her own echo). */
export function mayBargeIn(partial, { playing = false, openMic = false, timerRunning = false } = {}) {
    if (playing || wakeWord(partial).addressed) return true;
    return openFor({ openMic, timerRunning }) && echoWords(partial).length >= BARGE_IN_MIN_WORDS;
}

/** LF-1737: the mic step's failure note, with the voice's own error when there is one. */
export function micFailNote(error) {
    const base = "Não ouvi nada. Aproxime o microfone, confirme que está ligado e tente outra vez.";
    const detail = String(error ?? "").replace(/\s+/g, " ").trim().slice(0, 200);
    if (!detail) return base;
    // Chrome's NotReadableError («Could not start audio source»): another app (Teams, Zoom, the
    // Windows recorder) holds the microphone, or the device is busy.
    if (/NotReadable|could not start (audio|source)|device in use|in use by another/i.test(detail)) {
        return `O microfone está ocupado (${detail}). Feche outras apps que usem o microfone (Teams, Zoom, gravador) e tente outra vez.`;
    }
    return `O reconhecimento de voz falhou: ${detail}. Tente outra vez; se repetir, use o «Vídeo da Mida».`;
}

/** André #43 (27/11): the rule, shown under the mic status while she listens. */
export const SAY_MIDA_HINT = "Diga “Mida, …” para falar comigo";
export function showSayMida({ listening = false, paused = false, playing = false, openMic = false } = {}) {
    return Boolean(listening) && !paused && !playing && !openMic;
}
/** Azure phrase list for the stage recogniser (t34): her name, so STT does not write «Mídia». */
export const STAGE_PHRASES = ["Mida", "Mida,", "Quizz de Natal", "quiz", "Vendam-me isto", "Adivinha quem", "Momento dos presentes", "História de Natal"];

/**
 * LF-1737 (27/11 13Z): she now says «Mida, eu sou…» out loud through the room speaker, and the
 * stage listens while she talks. Her own words, picked up again by the microphone, must neither
 * wake her nor cut her off. A phrase is her echo when, while she speaks or up to ECHO_WINDOW_MS
 * after, at least 80% of its words (3+ letters) are words of what she is saying. A guest's
 * introduction carries their own name and area, so it stays below that.
 */
export const ECHO_WINDOW_MS = 2500;

const echoWords = (t) => String(t ?? "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().split(/[^a-z0-9]+/).filter((w) => w.length >= 3);

export function isOwnEcho(heard, spoken, { speaking = false, sinceEndMs = Infinity, minWords = 1 } = {}) {
    if (!speaking && !(sinceEndMs <= ECHO_WINDOW_MS)) return false;
    const words = echoWords(heard);
    if (words.length === 0) return false;
    // t75 LOW: a short final answer («Alemanha», an option she just read out) is a guest, not her echo:
    // the caller asks minWords 3 only for final phrases while a game waits for an answer. Barge-in
    // sees partials (1-2 words first), so it keeps the default 1 (t73/t75 FAIL on 753d729).
    if (words.length < minWords) return false;
    const mine = new Set(echoWords(spoken));
    return words.filter((w) => mine.has(w)).length / words.length >= 0.8;
}

/**
 * LF-1737 (André 27/11): during a game the ranking is ALWAYS on screen, from the first question
 * (empty: «Ainda sem pontos»), top first, updated by every score event. Outside a game it shows
 * only once someone has points (as before).
 */
export function rankingView({ scoreboard = null, playing = false, gameLabel = "" } = {}) {
    if (!scoreboard && !playing) return null;
    const { shown, more } = visibleScores(scoreboard?.scores);
    const game = scoreboard?.game || gameLabel || "";
    return { title: game ? `Ranking · ${game}` : "Ranking", rows: shown, more, empty: shown.length === 0 };
}

/**
 * LF-1737 (André 27/11, prod: «she starts answering without being called after a while»).
 * A game button used to switch her to «answer everything» until someone pressed «Parar»: a game that
 * ended by itself left the whole room talking to her. Now, during a game, a phrase WITHOUT «Mida»
 * reaches her only while she is waiting for an answer: she is not speaking, her last line asked
 * something («?» near its end) and it ended less than GAME_ANSWER_WINDOW_MS ago.
 */
export const GAME_ANSWER_WINDOW_MS = 45000;
export function gameAwaitsAnswer({ playing = false, speaking = false, answer = "", sinceEndMs = Infinity, timerRunning = false, bareAnswers = true } = {}) {
    // t73/t75: never while a countdown runs (team prep), never in a game that takes only «Mida, …».
    if (!playing || speaking || timerRunning || !bareAnswers) return false;
    if (!(sinceEndMs >= 0 && sinceEndMs <= GAME_ANSWER_WINDOW_MS)) return false;
    return String(answer ?? "").slice(-250).includes("?");
}

/** The game is over when she says its closing line (letters only, case and accents kept loose). */
export function gameEnded(answer, closing) {
    const norm = (t) => String(t ?? "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLocaleLowerCase("pt-PT").replace(/[^a-z0-9]+/g, " ").trim();
    const c = norm(closing);
    return c.length >= 8 && norm(answer).includes(c.slice(0, 40));
}

/** «02:59» for the stage countdown. */
export function formatCountdown(ms) {
    const total = Math.max(0, Math.ceil(Number(ms) / 1000) || 0);
    return `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
}

/**
 * André 27/11 («if we refresh we lose the team»): the stage after a reload. The server's copy
 * (MidaEventStage) wins; the browser's copy is the fallback when the server has none (or is
 * unreachable). Returns the initial state the page starts from.
 */
export const STAGE_STORAGE_KEY = "lf-mida-event-stage";
/** This build's id: the URL of this hashed chunk changes on every build (a new deploy starts clean). */
export const STAGE_BUILD = (() => {
    try {
        return String(import.meta.url || "");
    } catch {
        return "";
    }
})();

/** André 27/11: what a NEW conversation is told when the saved one no longer opens. */
export function resumeContext({ teams = "", scoreboard = null, game = "" } = {}) {
    const parts = [];
    if (game) parts.push(`Estamos a meio do jogo «${game}».`);
    if (teams) parts.push(`As equipas, como as anunciou: ${teams}`);
    const rows = Array.isArray(scoreboard?.scores) ? scoreboard.scores : [];
    if (rows.length) parts.push(`Pontuação até agora: ${rows.map((r) => `${r.name} ${r.points}`).join(", ")}.`);
    return parts.length ? `[A página recarregou; continue de onde ficou. ${parts.join(" ")}]` : "";
}
export function restoredStage({ saved = null, local = null, buttons = [], now = Date.now(), build = "" } = {}) {
    // t34: the browser's copy from another build (a test before the update) never carries over.
    const localOk = local && local.conversation_id && (!build || local.build === build);
    const s = saved && saved.conversation_id ? saved : localOk ? local : null;
    if (!s) return { conversationId: null, guests: [], scoreboard: null, playingGame: null, timerEnd: null, teams: "", savedAt: null };
    const game = s.game ? buttons.find((b) => b.key === s.game) || null : null;
    const end = Number(s.timer_end);
    return {
        conversationId: Number(s.conversation_id) || null,
        guests: Array.isArray(s.guests) ? s.guests.filter((g) => g && typeof g.name === "string" && g.name.trim()) : [],
        scoreboard: s.board && Array.isArray(s.board.scores) ? s.board : null,
        playingGame: game,
        timerEnd: game && Number.isFinite(end) && end > now ? end : null,
        teams: typeof s.teams === "string" ? s.teams : "",
        savedAt: Number.isFinite(Number(s.saved_at)) && Number(s.saved_at) > 0 ? Number(s.saved_at) : null,
    };
}

/** Her line that says the teams («Equipa 1 … Equipa 2 …»), kept on screen during the game. */
export function teamsLine(text) {
    const t = String(text ?? "");
    return /equipa\s*(1|um)\b/i.test(t) && /equipa\s*(2|dois)\b/i.test(t) ? t : "";
}

/** What she says when the stage reopens after a reload (no «Mida» in it: no echo). */
export const RESUME_LINE = "Já voltei! Continuamos de onde ficámos.";

/**
 * LF-1737 (André 27/11): a guest switches the mode by voice: «Mida, ativa o Quizz de Natal»,
 * «Mida, vamos jogar adivinha quem», «Mida, começa o vendam-me isto». Only when addressed by name.
 * Loose: quiz/quizz, with or without «de Natal», ativa/começa/vamos jogar/joga/inicia/abre, or just
 * the name. Returns the button to press, or null.
 */
const MODE_VERBS = /\b(ativa|ative|ativar|ativem|liga|comeca|comecem|comecar|comece|inicia|iniciar|inicie|abre|abrir|abra|vamos|joga|jogar|jogamos|bora|poe|quero|queremos|passa|muda|mudar|agora)\b/;
const MODE_FILLER = new Set(["de", "do", "da", "dos", "das", "o", "a", "os", "as", "me", "natal", "jogo", "modo", "ao", "para", "o", "um", "uma"]);
const modeNorm = (t) =>
    String(t ?? "")
        .normalize("NFD")
        .replace(/[\u0300-\u036f]/g, "")
        .toLocaleLowerCase("pt-PT")
        // t70 Chrome 1920: Azure writes «Quizz» as «Kiss» (8/8). Never «quis» (everyday pt-PT, t75).
        .replace(/\b(quizz?e?s?|kiss?|kis|kuizz?|cuizz?|qwiz)\b/g, "quiz")
        .replace(/[^a-z0-9]+/g, " ")
        .trim();
export function modeFromSpeech(raw, buttons = []) {
    const w = wakeWord(raw);
    if (!w.addressed) return null;
    const text = modeNorm(w.text);
    if (!text) return null;
    const words = new Set(text.split(" "));
    let best = null;
    for (const b of Array.isArray(buttons) ? buttons : []) {
        const tokens = modeNorm(b.label).split(" ").filter((t) => t && !MODE_FILLER.has(t));
        if (tokens.length === 0 || !tokens.every((t) => words.has(t))) continue;
        // the name with a verb, or (almost) only the name
        const rest = [...words].filter((x) => !tokens.includes(x) && !MODE_FILLER.has(x));
        if (!MODE_VERBS.test(text) && rest.length > 1) continue;
        if (!best || tokens.length > best.n) best = { b, n: tokens.length };
    }
    return best ? best.b : null;
}

/** The stage hint: how to switch mode by voice, with the modes listed. */
export function modeHint(buttons = []) {
    const labels = (Array.isArray(buttons) ? buttons : []).map((b) => b.label).filter(Boolean);
    if (labels.length === 0) return null;
    return { say: `Diga: «Mida, ativa o ${labels[0]}» — ou toque num botão`, modes: labels };
}

/** André 27/11: during a game the teams box shows only the «Equipa N: …» lines of her teams line. */
export function teamLines(text) {
    const t = String(text ?? "").replace(/\s+/g, " ").trim();
    const parts = t.split(/(?=\bequipa\s*(?:\d+|um|dois|tr[eê]s|quatro)\b)/i).map((p) => p.trim().replace(/[.;,]\s*$/, ""));
    const seen = new Set();
    const lines = [];
    for (const p of parts) {
        const m = p.match(/^equipa\s*(\d+|um|dois|tr[eê]s|quatro)\b/i);
        if (!m) continue;
        // t75 LOW: one row per team (a later «Equipa 1 vende…» is not a 4th row)
        const n = m[1].toLocaleLowerCase("pt-PT");
        if (seen.has(n)) continue;
        seen.add(n);
        // t75 LOW: drop the joining word left before the next team («…Rui, a» / «…Rui e»)
        let line = p.split(/(?<=[.!?])\s/)[0];
        for (let prev = ""; prev !== line; ) {
            prev = line;
            line = line.replace(/[\s,;]+(a|e|na|para a)$/i, "").replace(/[.;,\s]+$/, "");
        }
        lines.push(line);
    }
    return lines.length ? lines.slice(0, 6) : [t];
}

/** t70: typed in the stage box, the same switch as by voice («ativa o Quizz» works without «Mida,»). */
export function modeFromTyped(raw, buttons = []) {
    const text = String(raw ?? "").trim();
    if (!text) return null;
    return modeFromSpeech(wakeWord(text).addressed ? text : `Mida, ${text}`, buttons);
}

/**
 * t70 1440 (27/11): a game started from the stage (button, typed or «Mida, ativa…») must win over her
 * «play the games in list order» rule, or the screen shows a game she refuses to play. The message says
 * the switch is done and the previous game is over.
 */
export function switchMessage(game) {
    const label = String(game?.label ?? "").trim();
    const base = String(game?.message ?? "").trim();
    return `[Quem conduz a festa mudou o jogo no ecrã para «${label}»: o jogo anterior acabou agora. Comece já este, sem pedir para acabar o anterior nem confirmar.] ${base}`.trim();
}
