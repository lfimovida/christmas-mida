import { Fragment, useCallback, useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { router } from "@inertiajs/react";
import { navigationUrl } from "./navigation.js";
import { midaPageContext } from "./pageContext.js";
import { stashPrefill } from "./prefill.js";
import { MIDA_OPEN_EVENT } from "./openEvent.js";
import { runBrowserTask, browserTaskSummary, sendToExtension } from "./browserTask.js";
import BrowserOpenConfirm from "./BrowserOpenConfirm.jsx";
import { getLivePage } from "@/lib/livePageProps";
import { confirmableAt, confirmableReferences, lastShownAnswerId } from "./confirmation.js";
import { FaMicrophone, FaMicrophoneSlash, FaVolumeUp, FaVolumeMute, FaHeadset, FaExpand, FaCompress, FaHistory, FaPen, FaTrash } from "react-icons/fa";
import { IoSend } from "react-icons/io5";
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription } from "@/Components/ui/sheet";
import { apiUrl } from "@/Utils/apiUrl";
import MidaMessage, { MIDA_CLOSE_EVENT } from "./MidaMessage";
import { useMidaVoice } from "./useMidaVoice";
import { useMidaAzureVoice } from "./useMidaAzureVoice";
import { useMidaRealtimeVoice } from "./useMidaRealtimeVoice";
import { createTurnSaver } from "./realtimeVoice.js";
import MidaAvatar from "./Avatar/MidaAvatar";
import MidaProactive from "./MidaProactive";
import { Button } from "@/Components/ui/button";
import { useMidaAttachments, attachmentsRefused, MidaAttachButtons, MidaPendingAttachments, MidaMessageAttachments } from "./attachments/MidaAttachments";

/**
 * Mida — floating AI-agent widget. Mounted once at the app root so it appears
 * on every page regardless of layout. `enabled` comes from the Inertia page
 * props (midaEnabled = MIDA_ENABLED for a logged-in user).
 *
 * LF-100276 — esses props são os da página ACTUAL, não os do primeiro
 * carregamento: quem monta o widget é o MidaMount, que os vai buscar ao store
 * das navegações (`@/lib/livePageProps`). Isso quer dizer que **podem mudar sem
 * recarregar a página** — entrar na sessão, sair, entrar com outra conta no
 * mesmo separador. O componente NÃO é remontado quando isso acontece (é o que
 * deixa a voz continuar a falar através de uma navegação), por isso tudo o que
 * dependa destas capacidades tem de reagir à mudança em vez de a assumir fixa —
 * ver o efeito das capacidades, junto aos níveis de voz.
 *
 * The former ?mode=god URL gate was removed with the avatar release: when Mida
 * is enabled she is visible to everyone. Talks to /web-api/mida via the
 * pre-configured axios instance (session auth + CSRF).
 */
/**
 * `avatar` / `voice` (midaAvatar / midaVoice page props): this user's role is on
 * MIDA_AVATAR_ROLES / MIDA_VOICE_ROLES. Without `avatar` the panel shows the
 * static portrait and the full-screen stage (which IS the 3D body) is not
 * offered; without `voice` no microphone, hands-free or read-aloud control is
 * rendered and nothing is ever spoken — the plain chat is all there is.
 *
 * `speech` (midaSpeech page prop): the backend has an Azure Speech key, so voice
 * uses the neural pt-PT tier with real lip-sync instead of the browser APIs.
 *
 * `realtime` (midaRealtime page prop, LF-1919): MIDA_VOICE_ENGINE=realtime and the
 * Azure OpenAI realtime deployment is configured, so voice is gpt-realtime
 * (speech-to-speech over WebRTC, tools on the server) instead of either tier above.
 *
 * `userId` (authUserId page prop): QUEM está autenticado. Não abre nem fecha
 * nada — serve só para distinguir «mudou a PESSOA» de «mudou a página», e é a
 * pessoa que manda na conversa: ver o efeito da identidade. Nunca se infere a
 * identidade das capacidades, porque dois utilizadores podem partilhar cargo.
 */
// What the widget wires up when the role has no voice: every control hidden
// (both *Supported false) and every action a no-op. Module-level so the
// identity is stable — the effects below depend on these functions.
const noop = () => {};
const NO_VOICE = Object.freeze({
    sttSupported: false,
    ttsSupported: false,
    listening: false,
    speaking: false,
    error: null,
    startListening: noop,
    stopListening: noop,
    toggleListening: noop,
    speak: noop,
    cancelSpeech: noop,
});

export default function MidaWidget({ enabled = false, avatar = false, voice = false, speech = false, realtime = false, userId = null, visualAssets = null, visualAssetsEnabled = false, chatUploads = false }) {
    const [currentVisualAssets, setCurrentVisualAssets] = useState(visualAssets);
    const avatarRef = useRef(null);
    // The full-screen stage mounts its OWN MidaAvatar, and both are alive at once (the sheet stays
    // mounted behind the portal). Visemes are delivered through the imperative handle, so an avatar
    // without a ref simply never moves its mouth — which is what happened in full screen.
    const stageAvatarRef = useRef(null);
    // Phones get a shorter hero so the conversation still owns most of the screen, and the
    // panel is sized in dynamic viewport units so the mobile browser chrome cannot hide the input.
    const [compact, setCompact] = useState(
        () => typeof window !== "undefined" && window.matchMedia?.("(max-width: 639px)").matches
    );
    useEffect(() => {
        const mq = window.matchMedia?.("(max-width: 639px)");
        if (!mq) return undefined;
        const onChange = (e) => setCompact(e.matches);
        mq.addEventListener?.("change", onChange);
        return () => mq.removeEventListener?.("change", onChange);
    }, []);
    // Hands-free conversation: replies are spoken and the mic re-opens after
    // Mida finishes talking. Off by default; the headset button toggles it.
    const [conversation, setConversation] = useState(false);
    // What she is doing right now while a reply streams ("A consultar as tuas comissões…").
    const [toolStatus, setToolStatus] = useState(null);
    // Full-screen mode: the whole standing Mida, which is where the body model earns its keep.
    // She walks in the first time it opens, then stands and gestures while she talks.
    const [stage, setStage] = useState(false);
    const [entering, setEntering] = useState(false);
    // O bloqueio do scroll é feito por CLASSE (.mida-stage-open, em resources/css/app.css) e
    // nunca pelo style inline do <body>. O react-remove-scroll do Radix — que entra em ação
    // assim que a Sheet volta a ser modal (stage: true → false) — fotografa e repõe o style
    // INLINE do body; se escrevêssemos lá, bastava a ordem trocar para ele guardar o nosso
    // "hidden" e repô-lo depois, deixando a página sem scroll para sempre. Uma classe não entra
    // nessa fotografia, e removê-la é idempotente: não depende de nenhum valor anterior nem da
    // ordem em que os efeitos correm. Isto importa à PR #326 (navegação da Mida), que faz
    // setStage(false) seguido de router.visit() no mesmo tick.
    const stageRef = useRef(null);
    useEffect(() => {
        if (!stage) return undefined;
        document.body.classList.add("mida-stage-open");
        // A Sheet fica `inert` enquanto o palco está aberto, e o foco podia estar lá dentro
        // (no botão que abriu o ecrã inteiro): sem isto o browser larga-o no <body> e o Tab
        // seguinte recomeça no topo da página, por trás do palco.
        stageRef.current?.focus?.();
        setEntering(true);
        const id = setTimeout(() => setEntering(false), 2600);   // length of the walk-in clip
        return () => {
            clearTimeout(id);
            document.body.classList.remove("mida-stage-open");
        };
    }, [stage]);
    // The canvas height has to FOLLOW the viewport. Reading window.innerHeight once during render
    // left her the wrong size after a rotate or a resize, and stale on a device that reports a
    // different height once the browser chrome collapses.
    const [viewportH, setViewportH] = useState(() =>
        typeof window === "undefined" ? 800 : window.innerHeight
    );
    useEffect(() => {
        if (!stage || typeof window === "undefined") return undefined;
        const onResize = () => setViewportH(window.innerHeight);
        onResize();
        window.addEventListener("resize", onResize);
        window.addEventListener("orientationchange", onResize);
        return () => {
            window.removeEventListener("resize", onResize);
            window.removeEventListener("orientationchange", onResize);
        };
    }, [stage]);
    // Stacked (portrait) leaves room for the transcript underneath; side-by-side gives her the
    // whole column minus the header.
    const stageAvatarHeight = Math.max(320, viewportH - 260);
    const conversationRef = useRef(false);
    // Remember whether the last message was dictated so the reply is spoken
    // even when the read-aloud toggle is off (you talk → she talks).
    const lastInputVoiceRef = useRef(false);
    const [open, setOpen] = useState(false);
    useEffect(() => {
        setCurrentVisualAssets(visualAssets);
    }, [visualAssets]);
    useEffect(() => {
        if (!enabled || !avatar || !visualAssetsEnabled || !open) return undefined;
        let cancelled = false;
        window.axios?.get(route("mida.visual-assets.current"))
            .then(({ data }) => { if (!cancelled) setCurrentVisualAssets(data || null); })
            .catch(() => {});
        return () => { cancelled = true; };
    }, [enabled, avatar, visualAssetsEnabled, open]);
    const handleOpenChange = useCallback((nextOpen) => {
        if (!nextOpen) setStage(false);
        setOpen(nextOpen);
    }, []);
    // LF-1553 — o link «Ver visita guiada» de uma resposta fecha a Mida: a
    // visita espera que não haja nenhum diálogo à frente da página.
    useEffect(() => {
        const onClose = () => handleOpenChange(false);
        window.addEventListener(MIDA_CLOSE_EVENT, onClose);
        return () => window.removeEventListener(MIDA_CLOSE_EVENT, onClose);
    }, [handleOpenChange]);
    const [conversationId, setConversationId] = useState(null);
    const [conversations, setConversations] = useState([]);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [historyBusy, setHistoryBusy] = useState(false);
    const [historyError, setHistoryError] = useState("");
    const historyLoadRef = useRef(0);
    const [messages, setMessages] = useState([]);
    const messagesRef = useRef(messages);
    messagesRef.current = messages;
    const [input, setInput] = useState("");
    // LF-1687 — o cartão da Mida na página inicial 2.0 abre a conversa com a
    // pergunta já na caixa (openMida); a pessoa é quem envia.
    useEffect(() => {
        const onOpen = (e) => {
            const text = e?.detail?.text;
            if (typeof text === "string" && text !== "") setInput(text);
            handleOpenChange(true);
        };
        window.addEventListener(MIDA_OPEN_EVENT, onOpen);
        return () => window.removeEventListener(MIDA_OPEN_EVENT, onOpen);
    }, [handleOpenChange]);
    const [loading, setLoading] = useState(false);
    // When on, Mida reads each reply aloud (Tier-1 browser TTS).
    const [speakReplies, setSpeakReplies] = useState(false);
    const speakRepliesRef = useRef(false);
    const scrollRef = useRef(null);

    // LF-1676 fase 1 — a Mida a conduzir o separador da Real Vida (extensão).
    const [browserTask, setBrowserTask] = useState(null);
    const browserStopRef = useRef(false);
    // t42: um «A Mida quer abrir» por responder quando o widget desmonta → «Cancelar» (a corrida não fica à espera).
    const browserConfirmRef = useRef(null);
    useEffect(() => {
        return () => { browserConfirmRef.current?.(false); browserConfirmRef.current = null; };
    }, []);
    const startBrowserTask = useCallback(async (action) => {
        if (!action?.run_id) return;
        browserStopRef.current = false;
        setBrowserTask({ status: "A preparar…" });
        let final;
        try {
            final = await runBrowserTask(action, {
                post: async (runId, path, body) => (await window.axios.post(apiUrl(`/web-api/mida/browser-runs/${runId}/${path}`), body)).data,
                onStatus: (status) => setBrowserTask({ status }),
                stopped: () => browserStopRef.current,
                // LF-100716: web inteira → a pessoa vê o URL completo e carrega em «Abrir».
                confirmOpen: (url) => new Promise((resolve) => {
                    const answer = (yes) => { browserConfirmRef.current = null; setBrowserTask({ status: yes ? "A abrir…" : "" }); resolve(yes === true); };
                    browserConfirmRef.current = answer;
                    setBrowserTask({ status: "", confirm: { url, answer } });
                }),
            });
        } catch (e) {
            await sendToExtension("stop", {}, { timeoutMs: 2000 });
            final = { type: "stop", message: e?.response?.data?.message || "A tarefa no browser falhou. Tente outra vez." };
        }
        setBrowserTask(null);
        setMessages((m) => [...m, { id: `b-${Date.now()}`, role: "assistant", content: browserTaskSummary(final) }]);
    }, []);
    const startBrowserTaskRef = useRef(startBrowserTask);
    startBrowserTaskRef.current = startBrowserTask;

    const navigate = useCallback((action) => {
        if (action?.kind === "browser_task") {
            startBrowserTaskRef.current(action);
            return;
        }
        const url = navigationUrl(action, window.location.origin);
        if (!url) return;
        // LF-1559 — open_page: o formulário de destino lê estes valores ao
        // montar e abre-se preenchido para a pessoa rever. Nunca submete.
        stashPrefill(action.prefill);
        setStage(false);
        // Mida is mounted outside Inertia's page component, so its conversation survives.
        router.visit(url, { method: 'get', preserveScroll: false });
    }, []);

    useEffect(() => {
        const el = scrollRef.current;
        if (el) el.scrollTop = el.scrollHeight;
    }, [messages, loading]);

    // LF-100276 (adenda) — a GERAÇÃO da conversa. Sobe sempre que a pessoa
    // muda (ver o efeito da identidade). Um turno guarda a geração em que
    // começou e desiste se ela já não for a actual: limpar a transcrição não
    // chegaria se a resposta que estava a caminho da pessoa ANTERIOR aterrasse
    // — em texto ou em voz — no painel da pessoa seguinte.
    const turnGenRef = useRef(0);
    const streamAbortRef = useRef(null);

    const loadConversations = useCallback(async () => {
        const gen = turnGenRef.current;
        const request = ++historyLoadRef.current;
        try {
            const res = await window.axios.get(apiUrl("/web-api/mida/conversations"));
            if (gen === turnGenRef.current && request === historyLoadRef.current) {
                setConversations(res.data.conversations);
                setHistoryError((error) => error === "Não foi possível carregar o histórico." ? "" : error);
            }
        } catch {
            if (gen === turnGenRef.current && request === historyLoadRef.current) setHistoryError("Não foi possível carregar o histórico.");
        }
    }, []);

    useEffect(() => {
        if (open && enabled && userId != null) loadConversations();
    }, [open, historyOpen, enabled, userId, loadConversations]);

    const ensureConversation = useCallback(async () => {
        if (conversationId) return conversationId;
        const gen = turnGenRef.current;
        const res = await window.axios.post(apiUrl("/web-api/mida/conversations"));
        const id = res.data.conversation.id;
        // A troca de pessoa apanhou este pedido a meio: o id que voltou é do
        // dono ANTERIOR. Guardá-lo agora repunha-o DEPOIS de o efeito da
        // identidade o ter posto a `null`, e as mensagens da pessoa nova iam
        // para a conversa da anterior. Não é fuga nenhuma — o
        // `ownedConversation()` recusa os três endpoints com 403 — mas deixava
        // a Mida dela permanentemente partida neste separador, atrás de um erro
        // genérico que não explica nada.
        if (gen !== turnGenRef.current) return id;
        setConversationId(id);
        return id;
    }, [conversationId]);
    // LF-1661 fatia B — ficheiros no chat (flag MIDA_CHAT_UPLOADS_ENABLED → prop midaChatUploads).
    const attachments = useMidaAttachments({ enabled: enabled && chatUploads, conversationId, ensureConversation });

    // `dictated` lets voice input bypass the `input` state (which would be stale
    // in this closure); typed sends call send() with no argument.
    // Split a growing reply into speakable chunks: everything up to the last sentence end.
    // Speaking sentence by sentence as the answer streams in is what removes the long silence.
    const splitSpeakable = (buffer) => {
        const m = buffer.match(/^[\s\S]*[.!?…:\n]/);
        if (!m) return [null, buffer];
        return [m[0], buffer.slice(m[0].length)];
    };

    const send = useCallback(async (dictated, { tap = false } = {}) => {
        const text = (typeof dictated === "string" ? dictated : input).trim();
        if (!text || loading || historyBusy) {
            // Um ditado recusado aqui não pode marcar o próximo texto escrito
            // (ou o toque em «Confirmar») como voz.
            lastInputVoiceRef.current = false;
            return;
        }
        // LF-1661 — um ficheiro ainda a carregar iria na mensagem seguinte, não nesta.
        if (attachments.busy) {
            lastInputVoiceRef.current = false;
            return;
        }

        // Uma pergunta nova cala a resposta anterior, em TODOS os níveis de voz.
        // Antes quem cancelava era o speak(), e no caminho streaming+Azure o speak()
        // deixou de ser chamado: escrever a 2.ª pergunta enquanto a 1.ª ainda estava a
        // ser lida punha as frases da 2.ª na mesma fila, atrás da resposta velha.
        // A guarda `loading` não apanha isto — o texto acaba muito antes do áudio.
        // Em mãos livres o barge-in já fazia o mesmo; aqui cobrimos o teclado também.
        voiceRef.current?.cancelSpeech?.();

        // A geração em que este turno começou. A bolha do utilizador entra no
        // mesmo tique do clique, por isso não corre risco nenhum; tudo o que
        // vier DEPOIS de um `await` tem de a confirmar.
        const gen = turnGenRef.current;
        // O servidor só aceita um «sim» para a resposta que ESTE separador
        // mostrou, e nunca executa uma ação a partir de voz (MidaWriteGate).
        // A marca de voz é DESTE turno: lida e limpa aqui, para que um ditado
        // largado enquanto o turno carrega não mude a do turno em curso.
        // LF-1953 (t44 a1 LOW-3): a tap on «Confirmar» is never voice, even with a dictation
        // still unsent in the box — and leaves that dictation's mark for when it is sent.
        const turnVoice = tap ? false : lastInputVoiceRef.current;
        if (!tap) lastInputVoiceRef.current = false;
        const client = { shown_message_id: lastShownAnswerId(messagesRef.current), voice: turnVoice };
        // LF-1559 — a página em que a pessoa está (o servidor verifica o registo).
        // Com a flag desligada não sai nada da página (prop partilhado midaPlatformActions).
        const livePage = getLivePage();
        if (livePage.props?.midaPlatformActions) client.page = midaPageContext(livePage);
        const sentFiles = attachments.take();
        if (sentFiles.length) client.attachment_ids = sentFiles.map((a) => a.id);

        setInput("");
        setMessages((m) => [...m, { id: `u-${Date.now()}`, role: "user", content: text, ...(sentFiles.length ? { attachments: sentFiles } : {}) }]);
        setLoading(true);

        try {
            const id = await ensureConversation();
            // Criar a conversa é um ida-e-volta, e a troca de pessoa pode cair
            // lá dentro. Parar aqui poupa um pedido que só podia levar 403.
            if (gen !== turnGenRef.current) return;
            const streamed = await sendStreaming(id, text, gen, client);
            if (gen !== turnGenRef.current) return;
            if (!streamed) {
                // No streaming endpoint on this deployment: fall back to the original request.
                const res = await window.axios.post(
                    apiUrl(`/web-api/mida/conversations/${id}/messages`),
                    { message: text, ...client }
                );
                if (gen !== turnGenRef.current) return;   // mudou a pessoa: esta resposta não é para aqui
                const assistant = res.data.message;
                setMessages((m) => [...m, assistant]);
                const wantSpoken = speakRepliesRef.current || conversationRef.current || turnVoice;
                if (wantSpoken && !String(assistant?.content ?? "").startsWith("⚠️")) {
                    voiceRef.current?.speak?.(assistant.content);
                }
                navigate(assistant?.navigation);
            }
        } catch (e) {
            if (gen !== turnGenRef.current) return;
            if (!attachmentsRefused(e)) attachments.restore(sentFiles);
            const msg =
                e.response?.data?.message ||
                "Ocorreu um erro ao contactar a Mida. Tente novamente.";
            setMessages((m) => [
                ...m,
                { id: `e-${Date.now()}`, role: "assistant", content: `⚠️ ${msg}` },
            ]);
        } finally {
            if (gen === turnGenRef.current) {
                setLoading(false);
                loadConversations();
            }
        }
    }, [input, loading, historyBusy, ensureConversation, navigate, loadConversations, attachments]);

    /**
     * Consume the server-sent stream of a reply. Returns false when the endpoint is not available,
     * so the caller can fall back. Events: `tool` (progress), `delta` (text), `done`, `error` —
     * the contract the backend implements.
     *
     * LF-100651 — the fallback repeats the question by the normal route, and each route spends
     * one message of the daily limit (and one provider call). So it only happens when the stream
     * request cannot have reached the turn: no streaming support (checked BEFORE sending), a 4xx
     * (refused before the turn: access, validation, CSRF, throttling) or a non-SSE answer (a
     * redirect, e.g. a lost session). A network failure or a 5xx may come after the server
     * already counted the message: that is an error for the person, never a second request.
     */
    const sendStreaming = useCallback(async (conversationId, text, gen, client) => {
        if (typeof window.fetch !== "function" || typeof TextDecoder === "undefined" || typeof ReadableStream === "undefined") return false;
        let response;
        const controller = new AbortController();
        streamAbortRef.current = controller;
        try {
            response = await fetch(apiUrl(`/web-api/mida/conversations/${conversationId}/messages/stream`), {
                method: "POST",
                signal: controller.signal,
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "text/event-stream",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": decodeURIComponent(
                        (document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || ""
                    ),
                },
                body: JSON.stringify({ message: text, ...client }),
            });
        } catch (error) {
            if (gen !== turnGenRef.current) return true;
            throw error;
        }
        if (response.status >= 500) {
            const failure = new Error(`Mida stream ${response.status}`);
            failure.response = { status: response.status, data: await response.json().catch(() => ({})) };
            throw failure;
        }
        if (!response.ok || !response.body || !/text\/event-stream/.test(response.headers.get("content-type") || "")) {
            return false;
        }
        // Mudou a pessoa enquanto o pedido estava a caminho. `true` e não
        // `false`: quem chamou não pode cair no caminho alternativo e repetir a
        // pergunta da pessoa anterior.
        if (gen !== turnGenRef.current) return true;

        const liveId = `s-${Date.now()}`;
        setMessages((m) => [...m, { id: liveId, role: "assistant", content: "" }]);

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let raw = "";
        let full = "";
        let pending = "";          // not yet spoken
        let navigation = null;
        const wantSpoken = speakRepliesRef.current || conversationRef.current || Boolean(client?.voice);

        const handle = (evt, dataText) => {
            // Uma fatia que chega depois de a pessoa ter mudado não escreve
            // nem fala: o stream continua a ser drenado, mas em silêncio.
            //
            // A guarda é AQUI, dentro do `handle`, e não só à volta do laço, por
            // uma razão que não se vê à primeira: sem ela, a metade VISÍVEL
            // cura-se sozinha — a transcrição já foi limpa e o `setMessages`
            // procura um `liveId` que já não existe, por isso não aparece bolha
            // nenhuma — e só a metade AUDÍVEL escapa. A resposta da pessoa
            // anterior seria lida em voz alta à pessoa seguinte, sem deixar
            // nada no ecrã que o denunciasse. Tirá-la daqui não parece partir
            // nada, e é exactamente por isso que tem de ficar.
            if (gen !== turnGenRef.current) return;
            let data = {};
            try { data = JSON.parse(dataText); } catch { /* keep going */ }
            if (evt === "tool") {
                setToolStatus(data.label || null);
            } else if (evt === "delta") {
                full += data.text ?? "";
                setMessages((m) => m.map((x) => (x.id === liveId ? { ...x, content: full } : x)));
                if (wantSpoken && speech) {
                    pending += data.text ?? "";
                    const [speakable, rest] = splitSpeakable(pending);
                    if (speakable && speakable.trim().length > 1) {
                        pending = rest;
                        voiceRef.current?.speakNext?.(speakable);
                    }
                }
            } else if (evt === "done") {
                navigation = data.navigation ?? null;
                const streamed = full;
                if (data.content) full = data.content;
                setMessages((m) =>
                    m.map((x) => (x.id === liveId ? { id: data.message_id ?? liveId, role: "assistant", content: full } : x))
                );
                setToolStatus(null);
                if (wantSpoken && speech) {
                    // The server can replace what the model said (a refused
                    // navigation, above all). A rewritten bubble is recoverable;
                    // speech is not — so when the answer changed, drop what is
                    // still queued and say what the server decided instead. Only
                    // when nothing changed does the un-spoken tail finish.
                    if (full !== streamed) voiceRef.current?.speak?.(full);
                    else if (pending.trim()) voiceRef.current?.speakNext?.(pending);
                }
                // Browser tier cannot queue, so it speaks the finished answer in one go.
                if (wantSpoken && !speech) voiceRef.current?.speak?.(full);
            } else if (evt === "error") {
                setToolStatus(null);
                setMessages((m) =>
                    m.map((x) => (x.id === liveId ? { ...x, content: `⚠️ ${data.message || "Erro."}` } : x))
                );
            }
        };

        // eslint-disable-next-line no-constant-condition
        while (true) {
            const { done, value } = await reader.read();
            if (done) break;
            raw += decoder.decode(value, { stream: true });
            let idx;
            while ((idx = raw.indexOf("\n\n")) !== -1) {
                const block = raw.slice(0, idx);
                raw = raw.slice(idx + 2);
                const evt = (block.match(/^event:\s*(.+)$/m) || [])[1]?.trim() || "message";
                const dataText = block
                    .split("\n")
                    .filter((l) => l.startsWith("data:"))
                    .map((l) => l.slice(5).trim())
                    .join("\n");
                handle(evt, dataText);
            }
        }
        lastInputVoiceRef.current = false;
        // E uma navegação pedida pela Mida à pessoa ANTERIOR não leva a pessoa
        // nova para lado nenhum.
        if (gen !== turnGenRef.current) return true;
        navigate(navigation);
        return true;
    }, [speech, navigate]);

    // Voice (Tier 1, browser-native). Dictation feeds straight into send();
    // controls below are only rendered where the browser supports each API.
    // Both tiers are instantiated (hooks must be unconditional); only the
    // selected one is wired to the UI. The browser tier is inert when unused.
    const onTranscript = (text) => {
        lastInputVoiceRef.current = true;
        send(text);
    };
    const browserVoice = useMidaVoice({ onTranscript });
    const azureVoice = useMidaAzureVoice({
        onTranscript,
        onViseme: (id) => {
            avatarRef.current?.applyViseme?.(id);
            stageAvatarRef.current?.applyViseme?.(id);
        },
        // Hands-free keeps the microphone open the whole time, so she can be interrupted
        // mid-sentence instead of the mic only reopening once she has finished.
        continuous: conversation,
        onSpeechEnd: () => {
            // LF-1919 option 1: when this voice speaks for the hybrid engine, the realtime
            // session decides whether the turn is over.
            realtimeVoiceRef.current?.speakerIdle?.();
            if (conversationRef.current && open && !voiceRef.current?.listening) {
                startListeningRef.current?.();
            }
        },
    });
    // LF-1919 — gpt-realtime: what the person says goes to the model, never to
    // send(); both sides of the spoken conversation are shown in the chat like
    // a streamed reply, one bubble per utterance, updated as the transcript grows.
    // LF-101111 — and each finished utterance is saved in the conversation, like a
    // typed turn, in the order the chat shows it. The saver belongs to the person
    // who spoke: after a change of identity its pending saves are dropped.
    const ensureConversationRef = useRef(null);
    ensureConversationRef.current = ensureConversation;
    const newTurnSaver = (owner) => createTurnSaver(async (turn) => {
        if (userRef.current !== undefined && userRef.current !== owner) return;
        const id = await ensureConversationRef.current();
        if (userRef.current !== undefined && userRef.current !== owner) return;
        await window.axios.post(apiUrl(`/web-api/mida/conversations/${id}/realtime-turns`), turn);
    });
    const turnSaverRef = useRef(null);
    if (!turnSaverRef.current) turnSaverRef.current = newTurnSaver(userId);
    const realtimeVoice = useMidaRealtimeVoice({
        onViseme: (id) => {
            avatarRef.current?.applyViseme?.(id);
            stageAvatarRef.current?.applyViseme?.(id);
        },
        continuous: conversation,
        // LF-1919 option 1 (MIDA_VOICE_ENGINE=hybrid, MIDA_REALTIME_SPEECH=azure): the
        // chain's Azure pt-PT voice speaks the realtime model's text.
        speaker: speech ? azureVoice : null,
        // LF-1953 part 3: a spoken write preview is saved in this conversation by the
        // server; its block arrives here and is shown with «Confirmar M-XXXX».
        conversationId: () => ensureConversationRef.current(),
        onAction: ({ message_id: id, content }) => {
            if (!Number.isInteger(id) || typeof content !== "string") return;
            setMessages((m) => (m.some((x) => x.id === id) ? m : [...m, { id, role: "assistant", content }]));
        },
        onRealtimeMessage: (message) => {
            const { id, role, content } = message;
            setMessages((m) => (m.some((x) => x.id === id)
                ? m.map((x) => (x.id === id ? { ...x, content } : x))
                : [...m, { id, role, content }]));
            turnSaverRef.current?.track(message);
        },
        // MIDA_REALTIME_FALLBACK=speech: no session could be minted, or WebRTC never
        // came up. Only where today's speech chain exists (`speech`) does the widget
        // switch to it — and it carries on with what the person asked: listening.
        onFallback: () => {
            if (!speech) return;
            fallbackStartRef.current = true;
            setRealtimeFallen(true);
        },
    });
    const [realtimeFallen, setRealtimeFallen] = useState(false);
    const fallbackStartRef = useRef(false);
    // The session ended: what is done is saved, a bubble still waiting is not.
    const realtimeListening = realtimeVoice.listening;
    const realtimeWasListeningRef = useRef(false);
    useEffect(() => {
        if (realtimeWasListeningRef.current && !realtimeListening) turnSaverRef.current?.close();
        realtimeWasListeningRef.current = realtimeListening;
    }, [realtimeListening]);
    // Both hooks stay inert until one of their actions is called, so a role
    // without voice pays nothing for them beyond the state they hold.
    const voiceTier = !voice ? NO_VOICE : realtime && !realtimeFallen ? realtimeVoice : speech ? azureVoice : browserVoice;
    const voiceRef = useRef(null);
    voiceRef.current = voiceTier;
    useEffect(() => {
        if (!realtimeFallen || !fallbackStartRef.current) return;
        fallbackStartRef.current = false;
        voiceRef.current?.startListening?.();
    }, [realtimeFallen]);
    const { sttSupported, ttsSupported, listening, speaking, toggleListening, stopListening, cancelSpeech } = voiceTier;
    const startListeningRef = useRef(null);
    startListeningRef.current = voiceTier.startListening;
    // Os DOIS níveis, para que o que fica para trás também possa ser calado.
    const browserVoiceRef = useRef(null);
    browserVoiceRef.current = browserVoice;
    const azureVoiceRef = useRef(null);
    azureVoiceRef.current = azureVoice;
    const realtimeVoiceRef = useRef(null);
    realtimeVoiceRef.current = realtimeVoice;

    // Cala e larga o microfone nos DOIS níveis. Qual deles estava a falar é
    // exactamente a informação que já se perdeu quando se chega aqui, por isso
    // largam-se os dois. Partilhado pelos dois efeitos abaixo (capacidades e
    // mudança de pessoa), que largam a voz pela mesma razão e não podem
    // divergir.
    const releaseVoice = useCallback(() => {
        browserVoiceRef.current?.cancelSpeech?.();
        browserVoiceRef.current?.stopListening?.();
        azureVoiceRef.current?.cancelSpeech?.();
        azureVoiceRef.current?.stopListening?.();
        realtimeVoiceRef.current?.cancelSpeech?.();
        realtimeVoiceRef.current?.stopListening?.();
    }, []);

    // Explicit visual-preview navigation unmounts this otherwise persistent widget.
    useEffect(() => () => {
        turnGenRef.current += 1;
        streamAbortRef.current?.abort();
        releaseVoice();
    }, [releaseVoice]);

    // LF-100276 — SÉTIMO caminho de saída da fala, e ele só existe porque estas
    // capacidades deixaram de ser fixas: passaram a acompanhar a página actual
    // (ver MidaMount), por isso `enabled`, `voice` e `speech` podem cair a meio
    // da vida do componente — sair da sessão, entrar com outra conta no mesmo
    // separador, ou perder a voz por mudança de papel.
    //
    // O `if (!enabled) return null` lá em baixo ESCONDE a Mida mas não desmonta
    // estes hooks: eles vivem acima dele, no corpo do componente. Sem isto, sair
    // da sessão com ela a meio de uma frase deixava-a a falar na página de
    // entrada, sem painel, sem botão e sem ninguém que a pudesse calar.
    //
    // A guarda é a mudança das capacidades, nunca a navegação: uma navegação
    // normal não lhes mexe, e é por isso que a voz continua a falar através
    // dela (LF-100267) — a propriedade que se validou com áudio real no #346.
    const capabilitiesRef = useRef(null);
    useEffect(() => {
        const signature = `${enabled}|${voice}|${speech}|${realtime}`;
        if (capabilitiesRef.current === null) {
            capabilitiesRef.current = signature;   // primeira montagem: nada a largar
            return;
        }
        if (capabilitiesRef.current === signature) return;
        capabilitiesRef.current = signature;

        releaseVoice();
        // LF-1919 — new capabilities: realtime gets a fresh chance after a fallback.
        setRealtimeFallen(false);
        setConversation(false);
        setStage(false);
        setOpen(false);
    }, [enabled, voice, speech, realtime, releaseVoice]);

    // LF-100276 (adenda — Francisco, em testes, 22/09) — a CONVERSA é da
    // PESSOA, não da página.
    //
    // O efeito acima trata das capacidades e não chega: trocar de CEO para
    // MarketingDirector no mesmo separador não lhes mexe (com o
    // MIDA_AVATAR_ROLES/MIDA_VOICE_ROLES de origem, os dois cargos têm avatar e
    // voz), por isso a assinatura não mudava e o histórico VISÍVEL da pessoa
    // anterior ficava à vista até um recarregamento completo. As permissões
    // aguentavam — o MarketingDirector era recusado nos processos, como devia —
    // mas a transcrição é estado do lado do cliente e não passa por lá.
    //
    // Não é cosmético: a transcrição pode ter nomes de clientes e valores que a
    // pessoa anterior perguntou. Num computador partilhado, a pessoa seguinte lê
    // a conversa da anterior. É pouco provável (toda a gente usa a sua conta) e
    // não é coisa que deva DEPENDER disso ser verdade.
    //
    // O discriminador é a IDENTIDADE, nunca a navegação e nunca o cargo: dois
    // utilizadores podem partilhar cargo. É a mesma forma do efeito acima, e
    // pela mesma razão — a Mida não é remontada, logo o que a remontagem
    // limpava por acidente tem agora de ser limpo de propósito.
    const userRef = useRef(undefined);
    useEffect(() => {
        if (userRef.current === undefined) {
            userRef.current = userId;   // primeira montagem: não houve troca nenhuma
            return;
        }
        if (userRef.current === userId) return;   // navegação da MESMA pessoa: não se mexe
        userRef.current = userId;

        // Primeiro a geração: é o que faz um turno já a caminho desistir em vez
        // de voltar a encher a transcrição que estamos prestes a limpar.
        turnGenRef.current += 1;
        releaseVoice();
        // LF-101111 — the spoken turns still waiting belonged to the previous person.
        turnSaverRef.current = newTurnSaver(userId);
        // Tudo o que está preso à PESSOA. A conversa no servidor não é apagada
        // (é dela, e fica no histórico dela) — o que se corta é o acesso a ela
        // a partir deste separador.
        setConversationId(null);
        setConversations([]);
        setHistoryOpen(false);
        setHistoryBusy(false);
        setHistoryError("");
        setMessages([]);
        setInput("");
        setToolStatus(null);
        setLoading(false);
        setSpeakReplies(false);
        lastInputVoiceRef.current = false;
        setConversation(false);
        setStage(false);
        setOpen(false);
    }, [userId, releaseVoice]);

    // Drives the 3D avatar's pose/expression. Precedence: a reply being
    // generated beats dictation, which beats a reply being read aloud.
    // Greeting nod for ~1.6 s whenever the panel opens (the GLB ships a one-shot "greet" clip;
    // without clips the state simply falls back to idle motion).
    const [greeting, setGreeting] = useState(false);
    useEffect(() => {
        if (!open) return undefined;
        setGreeting(true);
        const id = setTimeout(() => setGreeting(false), 1700);
        return () => clearTimeout(id);
    }, [open]);
    const avatarState = entering ? "entrance" : loading ? "thinking" : listening ? "listening" : speaking ? "speaking" : greeting ? "greet" : "idle";

    // Speak each new assistant reply aloud while the toggle is on (skip our own
    // ⚠️ error bubbles). Read from a ref so toggling doesn't re-fire on old messages.
    useEffect(() => {
        speakRepliesRef.current = speakReplies;
        if (!speakReplies && !conversationRef.current) cancelSpeech();
    }, [speakReplies, cancelSpeech]);

    useEffect(() => {
        conversationRef.current = conversation;
        if (conversation) {
            // Entering hands-free mode: start by listening.
            voiceTier.startListening?.();
        } else {
            stopListening();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [conversation]);

    // Leaving the conversation shouldn't leave the mic hot or a reply talking.
    useEffect(() => {
        if (!open) {
            stopListening();
            cancelSpeech();
            setConversation(false);
        }
    }, [open, stopListening, cancelSpeech]);

    // LF-1424 — abaixo de 640 px o histórico é uma gaveta POR CIMA das mensagens
    // (absolute, w-64). Escolhida a conversa, a gaveta fecha; senão a pessoa
    // abria uma conversa e continuava a ver só a lista.
    const closeHistoryOnNarrow = () => {
        if (window.matchMedia?.("(max-width: 639px)").matches) setHistoryOpen(false);
    };

    const newConversation = async () => {
        if (loading || historyBusy) return;
        const gen = ++turnGenRef.current;
        setHistoryBusy(true);
        setHistoryError("");
        try {
            const res = await window.axios.post(apiUrl("/web-api/mida/conversations"));
            if (gen !== turnGenRef.current) return;
            setConversationId(res.data.conversation.id);
            setMessages([]);
            setInput("");
            setToolStatus(null);
            stopListening();
            cancelSpeech();
            loadConversations();
            closeHistoryOnNarrow();
        } catch {
            if (gen === turnGenRef.current) {
                setHistoryOpen(true);
                setHistoryError("Não foi possível criar a conversa.");
            }
        } finally {
            if (gen === turnGenRef.current) setHistoryBusy(false);
        }
    };

    const openConversation = async (id) => {
        if (loading || historyBusy || id === conversationId) return;
        const gen = ++turnGenRef.current;
        setHistoryBusy(true);
        setHistoryError("");
        try {
            const res = await window.axios.get(apiUrl(`/web-api/mida/conversations/${id}`));
            if (gen !== turnGenRef.current) return;
            stopListening();
            cancelSpeech();
            setConversationId(res.data.conversation.id);
            setMessages(res.data.messages);
            setInput("");
            setToolStatus(null);
            closeHistoryOnNarrow();
        } catch {
            if (gen === turnGenRef.current) setHistoryError("Não foi possível abrir a conversa.");
        } finally {
            if (gen === turnGenRef.current) setHistoryBusy(false);
        }
    };

    const renameConversation = async (item) => {
        const title = window.prompt("Novo título da conversa", item.title)?.trim();
        if (!title || title === item.title || loading || historyBusy) return;
        const gen = turnGenRef.current;
        setHistoryBusy(true);
        setHistoryError("");
        try {
            await window.axios.put(apiUrl(`/web-api/mida/conversations/${item.id}/title`), { title });
            if (gen === turnGenRef.current) loadConversations();
        } catch {
            if (gen === turnGenRef.current) setHistoryError("Não foi possível renomear a conversa.");
        } finally {
            if (gen === turnGenRef.current) setHistoryBusy(false);
        }
    };

    const deleteConversation = async (item) => {
        if (loading || historyBusy || !window.confirm(`Apagar «${item.title}»?`)) return;
        const gen = ++turnGenRef.current;
        setHistoryBusy(true);
        setHistoryError("");
        try {
            await window.axios.delete(apiUrl(`/web-api/mida/conversations/${item.id}`));
            if (gen !== turnGenRef.current) return;
            if (item.id === conversationId) {
                stopListening();
                cancelSpeech();
                setConversationId(null);
                setMessages([]);
                setInput("");
            }
            loadConversations();
        } catch {
            if (gen === turnGenRef.current) setHistoryError("Não foi possível apagar a conversa.");
        } finally {
            if (gen === turnGenRef.current) setHistoryBusy(false);
        }
    };

    // LF-100327 — o botão da Mida e os toasts (sonner) vivem os dois no canto
    // inferior direito, e até 600 px de largura os toasts ocupam a largura toda:
    // um toast tapava o botão. Enquanto o botão está à vista marca-se o <html>
    // e publica-se a altura REAL do botão; `resources/css/app.css` sobe a pilha
    // de toasts por cima dele (a mesma ideia do aviso de cookies, LF-100298).
    // Com a Sheet aberta o botão sai, a marca sai e os toasts voltam ao fundo.
    const fabRef = useRef(null);
    const fabVisible = enabled && !open;

    useEffect(() => {
        if (!fabVisible) return undefined;

        const root = document.documentElement;
        const altura = fabRef.current ? Math.ceil(fabRef.current.getBoundingClientRect().height) : 0;
        root.style.setProperty("--lf-mida-fab-height", `${altura}px`);
        root.classList.add("lf-mida-fab-open");

        return () => {
            root.classList.remove("lf-mida-fab-open");
            root.style.removeProperty("--lf-mida-fab-height");
        };
    }, [fabVisible]);

    const onKeyDown = (e) => {
        if (e.key === "Enter" && !e.shiftKey) {
            e.preventDefault();
            send();
        }
    };

    if (!enabled) return null;

    // The composer lives in BOTH the side sheet and the full-screen stage. It existed only inside
    // the sheet, which is why full screen had no way to type and no microphone button.
    const composer = (opaque = true) => (
            <>
            <MidaPendingAttachments attachments={attachments} />
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    send();
                }}
                className={`border-t p-3 flex items-end gap-2 ${opaque ? "bg-white" : "bg-white/85 backdrop-blur border-white/60"}`}
                style={{ paddingBottom: "calc(env(safe-area-inset-bottom, 0px) + 0.75rem)" }}
            >
                <MidaAttachButtons attachments={attachments} disabled={loading || historyBusy} />
                {sttSupported && (
                    <button
                        type="button"
                        onClick={toggleListening}
                        disabled={loading}
                        aria-pressed={listening}
                        aria-label={listening ? "Parar de ditar" : "Ditar mensagem"}
                        title={listening ? "A ouvir… clique para parar" : "Ditar mensagem"}
                        className={`flex items-center justify-center h-10 w-10 rounded-lg transition-colors disabled:opacity-40 ${
                            listening
                                ? "bg-red-600 text-white animate-pulse"
                                : "bg-neutral-100 text-neutral-700 hover:bg-neutral-200"
                        }`}
                    >
                        {listening ? (
                            <FaMicrophoneSlash className="h-4 w-4" />
                        ) : (
                            <FaMicrophone className="h-4 w-4" />
                        )}
                    </button>
                )}
                <textarea
                    data-lf-draft
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    onKeyDown={onKeyDown}
                    rows={1}
                    placeholder={compact ? "Mensagem…" : "Escreva a sua mensagem…"}
                    className="flex-1 resize-none max-h-32 rounded-lg border border-neutral-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                />
                <button
                    type="submit"
                    disabled={loading || historyBusy || attachments.busy || !input.trim()}
                    aria-label="Enviar"
                    className="flex items-center justify-center h-10 w-10 rounded-lg bg-neutral-900 text-white hover:bg-primary disabled:opacity-40 transition-colors"
                >
                    <IoSend className="h-4 w-4" />
                </button>
            </form>
            </>
    );

    return (
        <>
            {!open && (
                <div
                    // LF-100298 — o `bottom` vem da regra partilhada em app.css
                    // (sobe acima do aviso de cookies enquanto ele está à vista);
                    // aqui só se declara a distância base ao fundo. Um `bottom`
                    // inline ganharia à regra e a Mida voltava a ficar tapada.
                    ref={fabRef}
                    data-tour="mida"
                    // print:hidden — the assistant never belongs on paper (it
                    // was printing in the corner of every flyer, LF-100243).
                    className="fixed z-40 lf-lift-above-cookies print:hidden"
                    style={{
                        "--lf-lift-base": "calc(env(safe-area-inset-bottom, 0px) + 1.25rem)",
                        right: "calc(env(safe-area-inset-right, 0px) + 1.25rem)",
                    }}
                >
                    <MidaProactive enabled={enabled} userId={userId} onOpen={() => setOpen(true)} />
                    <button
                    type="button"
                    onClick={() => setOpen(true)}
                    aria-label="Abrir assistente Mida"
                    className="relative flex items-center justify-center h-14 w-14 rounded-full bg-white shadow-lg ring-2 ring-accent hover:ring-[3px] overflow-hidden transition-all focus:outline-none focus:ring-4 focus:ring-accent"
                >
                    <img
                        src="/mida/avatar/mida-fab.png"
                        alt=""
                        className="h-full w-full object-cover object-top rounded-full"
                        draggable={false}
                    />
                    </button>
                </div>
            )}

            {avatar && stage && open && typeof document !== "undefined" && createPortal(
                // Rendered on <body>: inside the layout it sat under the app sidebar, which has its
                // own stacking context, so "full screen" was not full screen.
                <div
                    ref={stageRef}
                    tabIndex={-1}
                    className="pointer-events-auto fixed inset-0 z-[9999] flex flex-col print:hidden bg-gradient-to-b from-accent-light via-accent to-accent focus:outline-none"
                >
                    <div className="flex items-center justify-between px-5 py-3 shrink-0">
                        <span className="text-neutral-900 font-semibold">Mida</span>
                        <span className="flex items-center gap-1">
                            <button
                                type="button"
                                onClick={() => { setStage(false); setHistoryOpen(true); }}
                                aria-label="Ver histórico de conversas"
                                className="flex items-center justify-center h-9 w-9 rounded-full text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                            >
                                <FaHistory className="h-4 w-4" />
                            </button>
                            {sttSupported && (
                                <button
                                    type="button"
                                    onClick={() => setConversation((v) => !v)}
                                    aria-pressed={conversation}
                                    aria-label={conversation ? "Sair do modo conversa" : "Modo conversa (mãos livres)"}
                                    title={conversation ? "Modo conversa ativo — a Mida ouve e responde por voz" : "Modo conversa: fala, ela responde"}
                                    className={`flex items-center justify-center h-9 w-9 rounded-full transition-colors ${
                                        conversation
                                            ? "bg-neutral-900 text-white"
                                            : "text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                                    }`}
                                >
                                    <FaHeadset className="h-4 w-4" />
                                </button>
                            )}
                            {ttsSupported && (
                                <button
                                    type="button"
                                    onClick={() => setSpeakReplies((v) => !v)}
                                    aria-pressed={speakReplies}
                                    aria-label={speakReplies ? "Desativar leitura em voz alta" : "Ler respostas em voz alta"}
                                    title={speakReplies ? "Leitura em voz alta ativada" : "Ler respostas em voz alta"}
                                    className={`flex items-center justify-center h-9 w-9 rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-neutral-900/50 ${
                                        speakReplies
                                            ? "bg-neutral-900 text-white"
                                            : "text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                                    }`}
                                >
                                    {speakReplies ? (
                                        <FaVolumeUp className="h-4 w-4" />
                                    ) : (
                                        <FaVolumeMute className="h-4 w-4" />
                                    )}
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setStage(false)}
                                aria-label="Sair do ecrã inteiro"
                                className="flex items-center justify-center h-9 w-9 rounded-full text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                            >
                                <FaCompress className="h-4 w-4" />
                            </button>
                        </span>
                    </div>

                    {/* Landscape puts the conversation BESIDE her: stacked, a 16:9 screen gives the
                        canvas a 2.3:1 letterbox in which a 1.72 m figure is a lone sliver with empty
                        gradient either side. Portrait and short screens keep the stacked layout. */}
                    <div className="flex-1 min-h-0 flex flex-col lg:flex-row">
                        <div className="flex-1 min-h-0 min-w-0 flex items-end justify-center lg:justify-end lg:pr-4">
                            <MidaAvatar
                                ref={stageAvatarRef}
                                state={avatarState}
                                variant="full"
                                height={stageAvatarHeight}
                                className="w-full h-full"
                                lipSync={speech}
                                assetUrls={currentVisualAssets}
                                sceneConfig={currentVisualAssets?.scene}
                            />
                        </div>

                        <div className="bg-white/85 backdrop-blur border-t lg:border-t-0 lg:border-l border-white/60 flex flex-col max-h-[45vh] lg:max-h-none lg:w-[26rem] xl:w-[30rem] lg:shrink-0">
                            {/* LF-100278: o aviso de voz existia SÓ no cabeçalho da Sheet — e com o
                                palco aberto a Sheet está `inert`, por trás. O sinal existia e não
                                tinha onde aparecer, que é metade do bug. Aqui aparece onde a pessoa
                                está mesmo a olhar. */}
                            {voiceTier.error && (
                                <p role="status" className="text-xs text-red-900/90 bg-red-50/90 border-b border-red-200 px-3 py-1.5">
                                    {voiceTier.error}
                                </p>
                            )}
                            <div className="flex-1 min-h-0 overflow-y-auto p-4 space-y-3">
                                {toolStatus && <p className="text-xs text-neutral-600 italic mb-2">{toolStatus}</p>}
                                {browserTask?.confirm && <BrowserOpenConfirm className="mb-2" url={browserTask.confirm.url} onAnswer={browserTask.confirm.answer} />}
                                {browserTask && !browserTask.confirm && (
                                    <div className="flex items-center gap-2 text-xs text-neutral-700 mb-2">
                                        <span className="italic">{browserTask.status}</span>
                                        <button type="button" className="underline" onClick={() => { browserStopRef.current = true; sendToExtension("stop", {}, { timeoutMs: 2000 }); }}>Parar</button>
                                    </div>
                                )}
                                {messages.slice(-6).map((m) => (
                                    <Fragment key={m.id}>
                                    <MidaMessage role={m.role} content={m.content} />
                                    {chatUploads && m.attachments?.length > 0 && <MidaMessageAttachments items={m.attachments} />}
                                    </Fragment>
                                ))}
                                {messages.length === 0 && (
                                    <p className="text-sm text-neutral-600">
                                        Fala comigo — carrega no micro ou escreve na conversa.
                                    </p>
                                )}
                            </div>
                            {composer(false)}
                        </div>
                    </div>
                </div>,
                document.body
            )}

            <Sheet open={open} onOpenChange={handleOpenChange} modal={!stage}>
                <SheetContent
                    side="right"
                    onInteractOutside={(event) => {
                        if (stage) event.preventDefault();
                    }}
                    onEscapeKeyDown={(event) => {
                        // Em ecrã inteiro o Esc devolve ao painel; não fecha a Mida toda.
                        // A Sheet fica não-modal com o palco aberto, mas o Radix continua a
                        // ouvir o Esc no documento e o onOpenChange limpa `stage` E `open`.
                        if (!stage) return;
                        event.preventDefault();
                        setStage(false);
                    }}
                    // Com o palco aberto a Sheet fica não-modal (senão o Radix bloquearia os
                    // cliques no portal em ecrã inteiro) e perde o aprisionamento do foco: o
                    // Tab a partir do compositor do palco chegava aos botões da Sheet escondida
                    // por trás. `inert` tira-a da ordem de tabulação sem a desmontar.
                    {...(stage ? { inert: "" } : {})}
                    className={`w-full ${historyOpen ? "sm:max-w-[44rem]" : "sm:max-w-md"} p-0 flex flex-col gap-0 h-[100dvh] max-h-[100dvh] [&>button]:z-20 lf-fit-above-cookies`}
                >
                    {/* LF-100298 — `lf-shrink-above-cookies`: com o aviso de cookies à vista o
                        cabeçalho cede altura para o compositor não sair da Sheet (app.css). */}
                    <SheetHeader className="p-0 gap-0 border-b text-left lf-shrink-above-cookies">
                        <div
                            className="relative px-4 pt-3 pb-2"
                            style={{ background: "linear-gradient(135deg, #e2a90c 0%, #f3c552 100%)" }}
                        >
                            <SheetTitle className="text-neutral-900 flex items-center justify-between gap-2 relative z-10">
                                <span className="text-base font-semibold drop-shadow-sm">Mida</span>
                                {/* Keep the Sheet's close (X) clear even when this user has no voice controls. */}
                                <span className="mr-7 flex items-center gap-1">
                                <button
                                    type="button"
                                    onClick={() => setHistoryOpen((v) => !v)}
                                    aria-label={historyOpen ? "Fechar histórico de conversas" : "Ver histórico de conversas"}
                                    aria-expanded={historyOpen}
                                    className={`flex items-center justify-center h-8 w-8 rounded-full hover:bg-white/40 ${historyOpen ? "bg-neutral-900 text-accent" : "text-neutral-900/70"}`}
                                >
                                    <FaHistory className="h-4 w-4" />
                                </button>
                                {avatar && (
                                    // The stage is the full 3D body — nothing to show a role without the avatar.
                                    <button
                                        type="button"
                                        onClick={() => setStage((v) => !v)}
                                        aria-pressed={stage}
                                        aria-label={stage ? "Sair do ecrã inteiro" : "Ver a Mida em ecrã inteiro"}
                                        title={stage ? "Sair do ecrã inteiro" : "Ver a Mida em ecrã inteiro"}
                                        className="hidden sm:flex items-center justify-center h-8 w-8 rounded-full text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40 transition-colors focus:outline-none focus:ring-2 focus:ring-neutral-900/50"
                                    >
                                        {stage ? <FaCompress className="h-4 w-4" /> : <FaExpand className="h-4 w-4" />}
                                    </button>
                                )}
                                {sttSupported && (
                                    <button
                                        type="button"
                                        onClick={() => setConversation((v) => !v)}
                                        aria-pressed={conversation}
                                        aria-label={conversation ? "Sair do modo conversa" : "Modo conversa (mãos livres)"}
                                        title={conversation ? "Modo conversa ativo — a Mida ouve e responde por voz" : "Modo conversa: fala, ela responde"}
                                        className={`flex items-center justify-center h-8 w-8 rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-neutral-900/50 ${
                                            conversation
                                                ? "bg-neutral-900 text-accent"
                                                : "text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                                        }`}
                                    >
                                        <FaHeadset className="h-4 w-4" />
                                    </button>
                                )}
                                {ttsSupported && (
                                    <button
                                        type="button"
                                        onClick={() => setSpeakReplies((v) => !v)}
                                        aria-pressed={speakReplies}
                                        aria-label={speakReplies ? "Desativar leitura em voz alta" : "Ler respostas em voz alta"}
                                        title={speakReplies ? "Leitura em voz alta ativada" : "Ler respostas em voz alta"}
                                        className={`flex items-center justify-center h-8 w-8 rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-neutral-900/50 ${
                                            speakReplies
                                                ? "bg-neutral-900 text-accent"
                                                : "text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                                        }`}
                                    >
                                        {speakReplies ? (
                                            <FaVolumeUp className="h-4 w-4" />
                                        ) : (
                                            <FaVolumeMute className="h-4 w-4" />
                                        )}
                                    </button>
                                )}
                                </span>
                            </SheetTitle>
                            <SheetDescription className="sr-only">
                                Assistente interna da LF Seguros. Escreva ou dite a sua
                                mensagem e a Mida responde.
                            </SheetDescription>

                            <MidaAvatar ref={avatarRef} state={avatarState} height={compact ? 150 : 220} className="w-full lf-avatar-shrink" lipSync={speech} static={!avatar} assetUrls={currentVisualAssets} />
                            {voiceTier.error && (
                                <p role="status" className="relative z-10 text-xs text-red-900/80 bg-white/60 rounded-lg px-2 py-0.5 w-fit">
                                    {voiceTier.error}
                                </p>
                            )}

                            {!historyOpen && (
                                <button
                                    type="button"
                                    onClick={newConversation}
                                    disabled={loading || historyBusy}
                                    className="relative z-10 text-xs font-medium text-neutral-900/80 hover:text-neutral-900 text-left w-fit"
                                >
                                    + Nova conversa
                                </button>
                            )}
                        </div>
                    </SheetHeader>

                    {/* LF-1424 — `lf-hold-above-cookies`: com o aviso à vista este invólucro
                        (histórico + mensagens + compositor) não desce abaixo do que tem
                        dentro: o piso das mensagens MAIS o compositor. Com `min-h-0` o
                        compositor saía pelo fundo da Sheet (app.css). */}
                    <div className="relative flex flex-1 min-h-0 lf-hold-above-cookies">
                        {historyOpen && (
                            <aside aria-label="Histórico de conversas" className="absolute inset-y-0 left-0 z-10 w-64 sm:static sm:w-56 shrink-0 flex flex-col border-r bg-white shadow-lg sm:shadow-none lf-drawer-above-cookies">
                                <div className="p-3 border-b">
                                    <Button variant="dark" className="w-full text-left" type="button" onClick={newConversation} disabled={loading || historyBusy}>
                                        + Nova conversa
                                    </Button>
                                </div>
                                {historyError && <p role="alert" className="px-3 py-2 text-xs text-red-700">{historyError}</p>}
                                <p className="px-4 pt-3 text-xs font-semibold text-neutral-500">Conversas recentes</p>
                                <div className="flex-1 overflow-y-auto p-2 space-y-1">
                                    {conversations.length === 0 && !historyError && <p className="p-2 text-xs text-neutral-500">Ainda não há conversas.</p>}
                                    {conversations.map((item) => (
                                        <div key={item.id} className={`group flex items-center gap-1 rounded-lg border-l-[3px] ${item.id === conversationId ? "border-amber-500 bg-amber-50" : "border-transparent hover:bg-neutral-100"}`}>
                                            <button
                                                type="button"
                                                onClick={() => openConversation(item.id)}
                                                disabled={loading || historyBusy}
                                                aria-current={item.id === conversationId ? "true" : undefined}
                                                className="min-w-0 flex-1 truncate px-2 py-2 text-left text-sm text-neutral-800 disabled:opacity-50"
                                                title={item.title}
                                            >
                                                {item.title}
                                            </button>
                                            <button type="button" onClick={() => renameConversation(item)} disabled={loading || historyBusy} aria-label={`Renomear ${item.title}`} className="p-1 text-neutral-500 hover:text-neutral-900 disabled:opacity-40"><FaPen className="h-3 w-3" /></button>
                                            <button type="button" onClick={() => deleteConversation(item)} disabled={loading || historyBusy} aria-label={`Apagar ${item.title}`} className="p-1 mr-1 text-neutral-500 hover:text-red-700 disabled:opacity-40"><FaTrash className="h-3 w-3" /></button>
                                        </div>
                                    ))}
                                </div>
                            </aside>
                        )}
                        <div className="flex flex-1 min-w-0 flex-col">
                    {/* LF-100327 — `lf-keep-above-cookies`: com o aviso à vista a área de
                        mensagens guarda pelo menos 40 % da altura da Sheet (app.css). */}
                    <div
                        ref={scrollRef}
                        className="flex-1 overflow-y-auto p-4 space-y-3 bg-secondary lf-keep-above-cookies"
                    >
                        {messages.length === 0 && (
                            <div className="text-center text-sm text-neutral-500 mt-10 px-6">
                                Olá! Sou a <strong>Mida</strong>, a assistente interna da LF
                                Seguros. Posso consultar os seus processos, apólices e
                                notificações — e ajudar a tratá-los. Em que posso ajudar?
                            </div>
                        )}

                        {messages.map((m, i) => (
                            <Fragment key={m.id}>
                                <MidaMessage role={m.role} content={m.content} />
                                {chatUploads && m.attachments?.length > 0 && <MidaMessageAttachments items={m.attachments} />}
                                {/* Um toque confirma pela referência: é o caminho por voz e entre separadores. */}
                                {confirmableAt(messages, i) && !loading && confirmableReferences(m).map((ref) => (
                                    <div key={ref} className="flex justify-start">
                                        <button
                                            type="button"
                                            onClick={() => send(`confirmo ${ref}`, { tap: true })}
                                            className="text-xs font-medium rounded-full border border-neutral-300 bg-white px-3 py-1 hover:bg-neutral-50"
                                        >
                                            Confirmar {ref}
                                        </button>
                                    </div>
                                ))}
                            </Fragment>
                        ))}

                        {browserTask?.confirm && <BrowserOpenConfirm url={browserTask.confirm.url} onAnswer={browserTask.confirm.answer} />}
                        {browserTask && !browserTask.confirm && (
                            <div className="flex items-center gap-2 text-xs text-neutral-600 px-1">
                                <span className="italic">{browserTask.status}</span>
                                <button type="button" className="underline" onClick={() => { browserStopRef.current = true; sendToExtension("stop", {}, { timeoutMs: 2000 }); }}>Parar</button>
                            </div>
                        )}
                        {toolStatus && (
                            <p className="text-xs text-neutral-500 italic px-1">{toolStatus}</p>
                        )}

                        {loading && !toolStatus && (
                            <div className="flex justify-start">
                                <div className="bg-white border border-neutral-200 rounded-2xl rounded-bl-lg px-3 py-2 shadow-sm">
                                    <span className="flex gap-1">
                                        <span className="h-2 w-2 bg-neutral-400 rounded-full animate-bounce [animation-delay:-0.3s]" />
                                        <span className="h-2 w-2 bg-neutral-400 rounded-full animate-bounce [animation-delay:-0.15s]" />
                                        <span className="h-2 w-2 bg-neutral-400 rounded-full animate-bounce" />
                                    </span>
                                </div>
                            </div>
                        )}
                    </div>

                    {composer()}
                        </div>
                    </div>
                </SheetContent>
            </Sheet>
        </>
    );
}
