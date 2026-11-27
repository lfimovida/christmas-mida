import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Head, usePage } from "@inertiajs/react";
import { FaCompress, FaMicrophone, FaMicrophoneSlash, FaPause, FaPlay, FaStopwatch, FaUser, FaUsers } from "react-icons/fa";
import { apiUrl } from "@/Utils/apiUrl";
import { Button } from "@/Components/ui/button";
import MidaAvatar from "@/Components/Mida/Avatar/MidaAvatar";
import { useMidaAzureVoice } from "@/Components/Mida/useMidaAzureVoice";
import { stripMarkdownForSpeech } from "@/Components/Mida/speechText";
import { logOut } from "@/lib/logout";
import EventSetup from "@/Components/Mida/Event/EventSetup";
import {
    BACK_LINE, GAME_CONTROLS, OPENING_LINE, isOwnEcho, switchMessage, teamLines, modeFromSpeech, modeFromTyped, modeHint, RESUME_LINE, STAGE_BUILD, STAGE_STORAGE_KEY, resumeContext, restoredStage, teamsLine, formatCountdown, gameAwaitsAnswer, gameEnded, rankingView, visibleScores, connectionBanner, controlForKey, gameButtons, handsFree, isPauseKey, micFailNote, showSayMida, SAY_MIDA_HINT, openMicFromStorage, saveOpenMic, openMicActive, STAGE_PHRASES, isSessionLost, mayBargeIn, micStatusLabel, routeTranscript, nextGuests, nextScoreboard, parseSseBlocks, readEventStream, reconnectDelay, safeVideoUrl, shouldReopenMic,
} from "@/Components/Mida/Event/eventChecklist.js";

/**
 * LF-1737 — a Mida no jantar de Natal da L&F (27/11, Pinhão).
 *
 * Duas vistas, como na demo aprovada (/root/Shared/lf-team/LF-1737/):
 *  - a lista de preparação (EventSetup): televisão, internet, som, microfone;
 *    «Começar» só abre com os quatro feitos, e põe a página em ecrã inteiro;
 *  - o palco: o avatar da Mida (o mesmo MidaAvatar/GLB de sempre; a versão de
 *    Natal chega como troca de GLB, sem código), a última resposta em letra
 *    grande, os nomes de quem se apresentou e os botões dos jogos.
 *
 * A conversa é a de sempre (/web-api/mida/conversations, streaming SSE) e a voz
 * é o modo mãos-livres do Azure que já existe (useMidaAzureVoice, contínuo, com
 * barge-in): esta página não reescreve nenhum dos dois. O servidor sabe que é a
 * conta do evento (MidaEventMode) e por isso a Mida só tem greet_guest, cujo
 * evento SSE `guest` acrescenta um nome ao palco. Nada é guardado aqui.
 */

const xsrf = () => decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || "");

/** Fala por frases enquanto a resposta chega (como o widget). */
const splitSpeakable = (buffer) => {
    const m = buffer.match(/^[\s\S]*[.!?…:\n]/);
    if (!m) return [null, buffer];
    return [m[0], buffer.slice(m[0].length)];
};

const ERROR_TEXT = "Ups, perdi a ligação por um instante. Podem repetir?";


export default function Evento({ fallbackVideoUrl = "", healthUrl, eventVoice = false, eventAvatar = false, games = null }) {
    const { midaVisualAssets = null } = usePage().props;
    const buttons = useMemo(() => gameButtons(games), [games]);
    const buttonsRef = useRef(buttons);
    buttonsRef.current = buttons;
    const startGameRef = useRef(null);
    const switchModeRef = useRef(null);
    // André 27/11: a reload picks up the same conversation, game, scores, names, teams and countdown.
    const [restored] = useState(() => {
        let local = null;
        try {
            local = JSON.parse(window.localStorage.getItem(STAGE_STORAGE_KEY) || "null");
        } catch {
            /* sem armazenamento local: fica só a cópia do servidor */
        }
        return restoredStage({ local, buttons, build: STAGE_BUILD });
    });

    const [done, setDone] = useState({ tv: false, net: false, sound: false, mic: false });
    const [status, setStatus] = useState({});
    const [stage, setStage] = useState(false);
    const [guests, setGuests] = useState(restored.guests);
    // LF-1737 jogos: o último quadro que o árbitro dos jogos mandou mostrar.
    const [scoreboard, setScoreboard] = useState(restored.scoreboard);
    const scoreboardRef = useRef(restored.scoreboard);
    scoreboardRef.current = scoreboard;
    // Os comandos do jogo só aparecem (e as teclas só valem) depois de começar um jogo.
    const [playing, setPlaying] = useState(Boolean(restored.playingGame));
    // LF-1737: the game started by button, for the ranking's title before the first point.
    const [playingGame, setPlayingGame] = useState(restored.playingGame);
    const [teams, setTeams] = useState(restored.teams);
    const teamsRef = useRef(restored.teams);
    teamsRef.current = teams;
    // t73/t75/t34: the setup screen says a saved dinner will continue, and offers to start fresh.
    const [resumeAt, setResumeAt] = useState(restored.conversationId ? restored.savedAt || Date.now() : null);
    const playingGameRef = useRef(restored.playingGame);
    playingGameRef.current = playingGame;
    // André 27/11: the stage countdown of a game with a «timer» (end time in ms; null = off).
    const [timerEnd, setTimerEnd] = useState(restored.timerEnd);
    const timerEndRef = useRef(restored.timerEnd);
    timerEndRef.current = timerEnd;
    const [now, setNow] = useState(() => Date.now());
    const playingRef = useRef(false);
    playingRef.current = playing;
    // LF-1737 (Natal): a phrase not addressed to her lights a small dot for 2 s. Its words are
    // never shown: the screen is the dinner's TV, and the room's talk is not for projecting (t70/t34).
    const [ignored, setIgnored] = useState(false);
    const ignoredTimerRef = useRef(null);
    const [answer, setAnswer] = useState(OPENING_LINE);
    const [loading, setLoading] = useState(false);
    const [typed, setTyped] = useState("");
    const [micLevel, setMicLevel] = useState(0);
    // LF-1737 autonomia: "ok" | "offline" (a rede ou o servidor falharam; volta sozinha) | "session" (a sessão acabou).
    const [connection, setConnection] = useState("ok");
    const connectionRef = useRef("ok");
    connectionRef.current = connection;
    const loadingRef = useRef(false);
    loadingRef.current = loading;

    const avatarRef = useRef(null);
    const conversationRef = useRef(restored.conversationId);
    // André 27/11: if the saved conversation is gone, the new one starts with the teams + scores as context.
    const contextRef = useRef("");
    const stageRef = useRef(false);
    stageRef.current = stage;
    // LF-1737 (Natal): «Pausar escuta» — the microphone stays closed until «Retomar escuta».
    const [paused, setPaused] = useState(false);
    const pausedRef = useRef(false);
    pausedRef.current = paused;
    // O que fazer com o próximo texto ouvido / o fim da próxima fala.
    const micTestRef = useRef(null);
    // LF-1737 (27/11, «teste» not picked up): the mic test's own failure, so a voice error ends it at once with its text.
    const micTestFailRef = useRef(null);
    const soundTestRef = useRef(null);
    const sendRef = useRef(null);
    const turnRef = useRef(0);
    // LF-1737 H1: the open stream of the current turn, cut on «offline», on a new turn or after STREAM_IDLE_MS (60 s) without bytes.
    const streamRef = useRef(null);

    const markStep = useCallback((key, state, note = "") => {
        setStatus((s) => ({ ...s, [key]: { state, note } }));
        if (state === "ok") setDone((d) => ({ ...d, [key]: true }));
        if (state === "fail") setDone((d) => ({ ...d, [key]: false }));
    }, []);

    // LF-1737: what she is saying and when she last stopped, for the echo guard (isOwnEcho).
    const answerRef = useRef(OPENING_LINE);
    answerRef.current = answer;
    const speechEndAtRef = useRef(0);
    // Prod 27/11: during a game, a phrase without «Mida» counts only while she waits for an answer.
    const gameOpen = () => gameAwaitsAnswer({ playing: playingRef.current, timerRunning: timerEndRef.current !== null, bareAnswers: playingGameRef.current?.bareAnswers !== false, speaking: Boolean(voiceRef.current?.speaking), answer: answerRef.current, sinceEndMs: Date.now() - speechEndAtRef.current });
    // André 27/11: «Responder sem dizer Mida» (default ON, kept in this browser).
    const [openMic, setOpenMic] = useState(() => (typeof window === "undefined" ? true : openMicFromStorage(window.localStorage)));
    const openMicRef = useRef(openMic);
    openMicRef.current = openMic;
    const toggleOpenMic = () => {
        const next = !openMicRef.current;
        setOpenMic(next);
        if (typeof window !== "undefined") saveOpenMic(window.localStorage, next);
    };
    const micRule = () => ({ openMic: openMicActive({ openMic: openMicRef.current, playing: playingRef.current, bareAnswers: playingGameRef.current?.bareAnswers }), timerRunning: timerEndRef.current !== null });
    const echo = (text, minWords = 1) => isOwnEcho(text, answerRef.current, { speaking: Boolean(voiceRef.current?.speaking), sinceEndMs: Date.now() - speechEndAtRef.current, minWords });
    const voice = useMidaAzureVoice({
        // Paused = not hands-free: the hook does not reopen the recognizer after its session ends.
        continuous: handsFree({ stage, paused }),
        // t75 MEDIUM: table chatter must not cut her off mid-answer (the phrase would then be ignored
        // and she would just go quiet): only her name, or a game answer, interrupts her.
        shouldBargeIn: (partial) => mayBargeIn(partial, { playing: gameOpen(), ...micRule() }) && !echo(partial),
        // LF-1737 (t34): bias Azure towards her name, so «Mida» is not heard as «Mídia» / «média».
        phrases: STAGE_PHRASES,
        // André 27/11 (prod): «sometimes a non-Portuguese voice»: a multilingual voice (Ava HD) slips out of
        // pt-PT on short lines («Quizz», names); the dinner stage always speaks with a native pt-PT voice.
        nativeOnly: true,
        onTranscript: (text) => {
            if (micTestRef.current) {
                micTestRef.current(text);
                return;
            }
            // A phrase already in flight when the pause was pressed is dropped, never answered.
            if (!stageRef.current || pausedRef.current) return;
            // Her own voice through the room speaker is not a guest.
            if (echo(text, gameOpen() ? 3 : 1)) return;
            // She answers only when someone says «Mida» (games: the players answer without it).
            // André 27/11: «Mida, ativa o Quizz de Natal» switches the mode, like its button.
            const mode = modeFromSpeech(text, buttonsRef.current);
            if (switchModeRef.current?.(mode)) return;
            const routed = routeTranscript(text, { playing: gameOpen(), ...micRule() });
            if (routed.action === "send") {
                sendRef.current?.(routed.text);
                return;
            }
            if (routed.text === "") return;
            setIgnored(true);
            if (ignoredTimerRef.current) clearTimeout(ignoredTimerRef.current);
            ignoredTimerRef.current = setTimeout(() => setIgnored(false), 2000);
        },
        onViseme: (id) => avatarRef.current?.applyViseme?.(id),
        onSpeechEnd: () => {
            speechEndAtRef.current = Date.now();
            if (soundTestRef.current) {
                soundTestRef.current();
                return;
            }
            if (stageRef.current && !pausedRef.current && !voiceRef.current?.listening) voiceRef.current?.startListening?.();
        },
    });
    const voiceRef = useRef(voice);
    voiceRef.current = voice;

    // ------------------------------------------------------------ passos --

    const checkInternet = useCallback(async () => {
        markStep("net", "checking");
        if (typeof navigator !== "undefined" && navigator.onLine === false) {
            markStep("net", "fail", "O portátil diz que está sem rede. Ligue ao Wi-Fi ou ao router 4G/5G e tente outra vez.");
            return;
        }
        try {
            const res = await window.axios.get(healthUrl, { timeout: 8000 });
            if (res.data?.ok === true) markStep("net", "ok");
            else markStep("net", "fail", "O servidor da Mida não respondeu como devia. Tente outra vez.");
        } catch {
            markStep("net", "fail", "Sem ligação ao servidor da Mida. Mude de rede e tente outra vez.");
        }
    }, [healthUrl, markStep]);

    const testSound = useCallback(() => {
        if (!eventVoice) {
            markStep("sound", "fail", "A voz da Mida não está ligada neste servidor. Use o «Vídeo da Mida» (ou o vídeo guardado no portátil).");
            return;
        }
        markStep("sound", "checking");
        const timer = setTimeout(() => {
            soundTestRef.current = null;
            markStep("sound", "fail", "Não consegui falar. Verifique a coluna e o volume e tente outra vez.");
        }, 20000);
        soundTestRef.current = () => {
            clearTimeout(timer);
            soundTestRef.current = null;
            if (voiceRef.current?.error) markStep("sound", "fail", voiceRef.current.error);
            else markStep("sound", "ok", "Se ouviu «Olá, L&F!», está pronto. Se não, suba o volume e teste outra vez.");
        };
        voiceRef.current?.speak?.("Olá, L&F!");
    }, [eventVoice, markStep]);

    const testMicrophone = useCallback(async () => {
        if (!eventVoice) {
            markStep("mic", "fail", "A voz da Mida não está ligada neste servidor. Use o «Vídeo da Mida» (ou o vídeo guardado no portátil).");
            return;
        }
        markStep("mic", "checking", "Diga «teste» para o microfone.");
        let stream = null;
        let ctx = null;
        let raf = null;
        const stopMeter = () => {
            if (raf) cancelAnimationFrame(raf);
            stream?.getTracks?.().forEach((t) => t.stop());
            ctx?.close?.().catch(() => {});
            setMicLevel(0);
        };
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (AudioCtx) {
                ctx = new AudioCtx();
                const analyser = ctx.createAnalyser();
                analyser.fftSize = 512;
                ctx.createMediaStreamSource(stream).connect(analyser);
                const data = new Uint8Array(analyser.fftSize);
                const tick = () => {
                    analyser.getByteTimeDomainData(data);
                    let peak = 0;
                    for (const v of data) peak = Math.max(peak, Math.abs(v - 128));
                    setMicLevel(Math.min(1, peak / 64));
                    raf = requestAnimationFrame(tick);
                };
                tick();
            }
        } catch {
            stopMeter();
            markStep("mic", "fail", "O Chrome não deixou usar o microfone. Carregue no cadeado ao lado do endereço, permita o microfone e tente outra vez.");
            return;
        }
        const fail = (note) => {
            clearTimeout(timer);
            micTestRef.current = null;
            micTestFailRef.current = null;
            voiceRef.current?.stopListening?.();
            stopMeter();
            markStep("mic", "fail", note);
        };
        const timer = setTimeout(() => {
            fail(micFailNote(voiceRef.current?.error));
        }, 15000);
        micTestFailRef.current = fail;
        micTestRef.current = (text) => {
            clearTimeout(timer);
            micTestRef.current = null;
            micTestFailRef.current = null;
            voiceRef.current?.stopListening?.();
            stopMeter();
            markStep("mic", "ok", `Ouvi: «${String(text).trim().slice(0, 80)}».`);
        };
        voiceRef.current?.startListening?.();
    }, [eventVoice, markStep]);

    // The setup page never showed voice.error: an STT failure (token, socket, a second capture refused)
    // looked like silence for 15 s. Now it ends the mic test at once and says what happened.
    useEffect(() => {
        if (voice.error && micTestFailRef.current) micTestFailRef.current(micFailNote(voice.error));
    }, [voice.error]);

    const onStep = useCallback((key) => {
        if (key === "tv") markStep("tv", "ok");
        if (key === "net") checkInternet();
        if (key === "sound") testSound();
        if (key === "mic") testMicrophone();
    }, [markStep, checkInternet, testSound, testMicrophone]);

    // A internet confirma-se sozinha ao abrir a página (e quando a rede volta).
    useEffect(() => {
        checkInternet();
        const again = () => checkInternet();
        window.addEventListener("online", again);
        window.addEventListener("offline", again);
        return () => {
            window.removeEventListener("online", again);
            window.removeEventListener("offline", again);
        };
    }, [checkInternet]);

    // LF-1737 H1: when the laptop says the network is gone, the open turn is cut at once
    // (its catch shows the banner and the reconnect probe takes over).
    useEffect(() => {
        const cut = () => streamRef.current?.abort(new Error("offline"));
        window.addEventListener("offline", cut);
        return () => window.removeEventListener("offline", cut);
    }, []);

    // ------------------------------------------------------------- palco --

    const ensureConversation = useCallback(async () => {
        if (conversationRef.current) return conversationRef.current;
        const res = await window.axios.post(apiUrl("/web-api/mida/conversations"));
        conversationRef.current = res.data.conversation.id;
        return conversationRef.current;
    }, []);

    const send = useCallback(async (raw, retried = false) => {
        const text = String(raw ?? "").trim();
        if (!text) return;
        const turn = ++turnRef.current;
        streamRef.current?.abort(new Error("superseded"));
        const controller = new AbortController();
        streamRef.current = controller;
        voiceRef.current?.cancelSpeech?.();
        setLoading(true);
        let full = "";
        let pending = "";
        const say = (chunk) => {
            if (!eventVoice) return;
            const [speakable, rest] = splitSpeakable(chunk);
            if (speakable && speakable.trim().length > 1) {
                pending = rest;
                voiceRef.current?.speakNext?.(speakable);
            }
        };
        const handle = ({ event, data }) => {
            if (turn !== turnRef.current) return;
            if (event === "guest") setGuests((g) => nextGuests(g, data));
            else if (event === "score") setScoreboard((b) => nextScoreboard(b, data));
            else if (event === "delta") {
                full += data.text ?? "";
                setAnswer(stripMarkdownForSpeech(full) || full);
                pending += data.text ?? "";
                say(pending);
            } else if (event === "done") {
                const streamed = full;
                if (data.content) full = data.content;
                (data.guests ?? []).forEach((guest) => setGuests((g) => nextGuests(g, guest)));
                if (data.scoreboard) setScoreboard((b) => nextScoreboard(b, data.scoreboard));
                setAnswer(stripMarkdownForSpeech(full) || full);
                if (eventVoice) {
                    if (full !== streamed) voiceRef.current?.speak?.(full);
                    else if (pending.trim()) voiceRef.current?.speakNext?.(pending);
                }
            } else if (event === "error") {
                setAnswer(data.message || ERROR_TEXT);
            }
        };
        try {
            const id = await ensureConversation();
            let raw = "";
            await readEventStream(fetch, apiUrl(`/web-api/mida/conversations/${id}/messages/stream`), {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "text/event-stream",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": xsrf(),
                },
                body: JSON.stringify({ message: contextRef.current ? `${contextRef.current}\n\n${text}` : text, voice: true }),
            }, {
                controller,
                check: (response) => {
                    if (isSessionLost(response.status)) {
                        setConnection("session");
                        throw new Error("session");
                    }
                    // A saved conversation that no longer opens (deleted, another account): start a new one.
                    if (response.status === 403 || response.status === 404) throw new Error("gone");
                    if (!response.ok || !response.body || !/text\/event-stream/.test(response.headers.get("content-type") || "")) {
                        throw new Error(`Mida stream ${response.status}`);
                    }
                },
                onText: (text) => {
                    raw += text;
                    const parsed = parseSseBlocks(raw);
                    raw = parsed.rest;
                    parsed.events.forEach(handle);
                },
            });
            contextRef.current = "";
            setConnection("ok");
        } catch (e) {
            if (e?.message === "gone" && conversationRef.current && !retried) {
                conversationRef.current = null;
                contextRef.current = resumeContext({ teams: teamsRef.current, scoreboard: scoreboardRef.current, game: playingGameRef.current?.label || "" });
                return sendRef.current?.(text, true);
            }
            // A turn replaced by a newer one (or by «Sair») is not a lost connection.
            if (e?.message === "superseded") return;
            if (turn === turnRef.current) setAnswer(ERROR_TEXT);
            // A verificação abaixo descobre sozinha quando a ligação volta.
            if (e?.message !== "session") setConnection("offline");
        } finally {
            if (streamRef.current === controller) streamRef.current = null;
            if (turn === turnRef.current) setLoading(false);
        }
    }, [ensureConversation, eventVoice]);

    // LF-1737 jogos: as teclas do modo apresentador (→ próxima, «p» pontuação, «b» parar), só durante um jogo.
    useEffect(() => {
        if (!playing) return undefined;
        const onKey = (event) => {
            const control = controlForKey(event);
            if (!control || loadingRef.current) return;
            event.preventDefault();
            // «Parar o jogo» ends the game: from here on she needs her name again.
            if (control.key === "stop") setPlaying(false);
            send(control.message);
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [playing, send]);
    sendRef.current = send;

    // A mode starts the same way from its button or by voice («Mida, ativa o …»).
    const startGame = useCallback((game) => {
        setPlaying(true);
        setPlayingGame(game);
        setTeams("");
        send(switchMessage(game));
    }, [send]);
    startGameRef.current = startGame;
    // Voice or typed: a mode switch starts that game, unless it is already playing (t75 LOW: its teams/intro stay).
    const switchMode = useCallback((mode) => {
        if (!mode || (playingRef.current && playingGameRef.current?.key === mode.key)) return false;
        startGame(mode);
        return true;
    }, [startGame]);
    switchModeRef.current = switchMode;

    // André 27/11: her line with the teams stays on screen during the game (and survives a reload).
    useEffect(() => {
        const line = playing ? teamsLine(answer) : "";
        if (line) setTeams(line);
    }, [answer, playing]);
    // André 27/11: save the stage on the server (and in the browser) as it changes.
    useEffect(() => {
        const id = conversationRef.current;
        if (!id) return undefined;
        const state = { conversation_id: id, game: playing ? playingGame?.key || null : null, timer_end: timerEnd, guests, teams };
        try {
            window.localStorage.setItem(STAGE_STORAGE_KEY, JSON.stringify({ ...state, board: scoreboard, build: STAGE_BUILD, saved_at: Date.now() }));
        } catch {
            /* sem armazenamento local */
        }
        return undefined;
    }, [answer, playing, playingGame, timerEnd, guests, teams, scoreboard]);

    // «Recomeçar do zero» (t73/t75/t34): forget the saved stage everywhere; the next turn opens a new conversation.
    const resetStage = useCallback(() => {
        if (!window.confirm("Recomeçar do zero? A Mida esquece os nomes, as equipas e os pontos guardados.")) return;
        try {
            window.localStorage.removeItem(STAGE_STORAGE_KEY);
        } catch {
            /* sem armazenamento local */
        }
        contextRef.current = "";
        conversationRef.current = null;
        setGuests([]);
        setScoreboard(null);
        setPlaying(false);
        setPlayingGame(null);
        setTimerEnd(null);
        setTeams("");
        setResumeAt(null);
    }, []);

    // Prod 27/11: the game ends when she says its closing line (not only on «Parar»).
    useEffect(() => {
        if (playing && playingGame?.closing && gameEnded(answer, playingGame.closing)) setPlaying(false);
    }, [answer, playing, playingGame]);
    useEffect(() => {
        if (!playing) {
            setPlayingGame(null);
            setTimerEnd(null);
        }
    }, [playing]);
    // André 27/11 («Vendam-me isto!»): the countdown; at zero she is told the time is up.
    useEffect(() => {
        if (timerEnd === null) return undefined;
        const id = setInterval(() => {
            const t = Date.now();
            setNow(t);
            if (t >= timerEnd) {
                clearInterval(id);
                setTimerEnd(null);
                // t75 LOW: paused = the host has the room; the countdown just stops at zero.
                if (!pausedRef.current) sendRef.current?.(`Acabou o tempo de preparação de «${playingGame?.label || "jogo"}»! Continua o jogo.`);
            }
        }, 250);
        return () => clearInterval(id);
    }, [timerEnd, playingGame]);

    const start = useCallback(async () => {
        try {
            await document.documentElement.requestFullscreen?.();
        } catch {
            /* sem ecrã inteiro (permissão do browser): o palco abre na mesma */
        }
        // André (Natal, 27/11 13Z): the stage opens LISTENING, no click needed (she only answers
        // «Mida, …», so the room does not trigger her); «m» / «Pausar escuta» still pauses.
        setPaused(false);
        // André 27/11: after a reload the game (and its teams) carry on; a fresh stage starts clean.
        const resuming = Boolean(conversationRef.current);
        if (!resuming) setPlaying(false);
        setStage(true);
        // LF-1737: on a narrow screen «Começar» is reached by scrolling; the stage opens at the top,
        // or Mida's head starts above the screen.
        window.scrollTo?.(0, 0);
        const line = resuming ? RESUME_LINE : OPENING_LINE;
        setAnswer(line);
        if (eventVoice) voiceRef.current?.speak?.(line);
    }, [eventVoice]);

    const stop = useCallback(() => {
        turnRef.current += 1;
        streamRef.current?.abort(new Error("superseded"));
        voiceRef.current?.cancelSpeech?.();
        voiceRef.current?.stopListening?.();
        setPaused(false);
        setPlaying(false);
        setStage(false);
        if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
    }, []);

    // Mãos-livres: o microfone abre ao entrar no palco e fica aberto (barge-in).
    // Resuming reopens it the same way; pausing closes it (after the render, so the hook is
    // already out of hands-free and its session-end restart does not fire).
    useEffect(() => {
        if (!stage || !eventVoice) return;
        if (paused) voiceRef.current?.stopListening?.();
        else if (!voice.listening && !voice.speaking) voiceRef.current?.startListening?.();
    }, [stage, eventVoice, paused]); // eslint-disable-line react-hooks/exhaustive-deps

    const togglePause = useCallback(() => setPaused((p) => !p), []);

    // «m» pausa / retoma a escuta, em todo o palco (as teclas dos jogos são →, «p» e «b»).
    useEffect(() => {
        if (!stage || !eventVoice) return undefined;
        const onKey = (event) => {
            if (!isPauseKey(event)) return;
            event.preventDefault();
            togglePause();
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [stage, eventVoice, togglePause]);

    // LF-1737: sem ninguém nosso no jantar, o palco recupera sozinho. Com a ligação em baixo,
    // verifica o servidor (2 s, 5 s, 10 s, depois de 15 em 15 s, e já quando o portátil diz que
    // voltou a rede); quando responde, a Mida diz que voltou e o microfone reabre.
    useEffect(() => {
        if (!stage || connection !== "offline") return undefined;
        let attempt = 0;
        let timer = null;
        let alive = true;
        const probe = async () => {
            timer = null;
            try {
                const res = await window.axios.get(healthUrl, { timeout: 8000 });
                if (!alive) return;
                if (res.data?.ok === true) {
                    setConnection("ok");
                    setAnswer(BACK_LINE);
                    if (eventVoice) voiceRef.current?.speak?.(BACK_LINE);
                    return;
                }
            } catch (e) {
                if (!alive) return;
                if (isSessionLost(e?.response?.status)) {
                    setConnection("session");
                    return;
                }
            }
            timer = setTimeout(probe, reconnectDelay(attempt++));
        };
        const now = () => {
            if (timer) clearTimeout(timer);
            probe();
        };
        timer = setTimeout(probe, reconnectDelay(attempt++));
        window.addEventListener("online", now);
        return () => {
            alive = false;
            if (timer) clearTimeout(timer);
            window.removeEventListener("online", now);
        };
    }, [stage, connection, healthUrl, eventVoice]);

    // LF-1737: o reconhecimento pode parar por um erro de rede e não voltar; de 4 em 4 s, se a
    // Mida não está a falar nem a pensar, o microfone reabre sozinho (ninguém precisa de tocar).
    useEffect(() => {
        if (!stage || !eventVoice) return undefined;
        const id = setInterval(() => {
            const v = voiceRef.current;
            if (shouldReopenMic({ stage: stageRef.current, eventVoice, paused: pausedRef.current, listening: v?.listening, speaking: v?.speaking, loading: loadingRef.current,
                testing: !!(micTestRef.current || soundTestRef.current), connection: connectionRef.current })) {
                v?.startListening?.();
            }
        }, 4000);
        return () => clearInterval(id);
    }, [stage, eventVoice]);

    const banner = connectionBanner(connection);
    const video = safeVideoUrl(fallbackVideoUrl);

    const avatarState = loading ? "thinking" : voice.speaking ? "speaking" : voice.listening ? "listening" : "idle";

    if (!stage) {
        return (
            <div className="min-h-screen bg-surface-page font-sans text-fg-primary">
                <Head title="Mida · Jantar de Natal" />
                <header className="flex items-center gap-3 border-b border-line bg-surface-raised px-4 py-3 sm:px-6">
                    <span className="grid h-9 w-9 place-items-center rounded-lg bg-surface-accent text-sm font-bold text-fg-on-accent">L&amp;F</span>
                    <strong>Mida · Jantar de Natal 2026</strong>
                    <span className="ml-auto text-xs text-fg-secondary">Conta do evento</span>
                    <button type="button" onClick={logOut} className="rounded-lg border border-line px-3 py-1.5 text-xs font-semibold text-fg-primary hover:bg-surface-page">
                        Terminar sessão
                    </button>
                </header>
                <EventSetup
                    done={done}
                    status={status}
                    onStep={onStep}
                    onStart={start}
                    fallbackVideoUrl={fallbackVideoUrl}
                    notice={!eventVoice ? "A voz da Mida não está configurada neste ambiente (falta a chave de voz do Azure): sem ela não há teste de som nem de microfone." : ""}
                />
                {resumeAt !== null && (
                    <div data-testid="event-resume" className="mx-auto mt-6 flex max-w-3xl flex-wrap items-center justify-between gap-3 rounded-2xl border border-line-subtle bg-surface-raised px-5 py-4">
                        <p className="text-base">
                            «Começar» continua o jantar guardado às {new Date(resumeAt).toLocaleTimeString("pt-PT", { hour: "2-digit", minute: "2-digit" })} (nomes, equipas e pontos).
                        </p>
                        <Button type="button" variant="secondary" data-testid="event-reset" onClick={resetStage}>
                            Recomeçar do zero
                        </Button>
                    </div>
                )}
                {status.mic?.state === "checking" && (
                    <div className="fixed lf-lift-above-cookies left-1/2 w-64 -translate-x-1/2 rounded-full bg-surface-raised p-2 shadow-lg" style={{ "--lf-lift-base": "1rem" }} aria-label="Nível do microfone">
                        <div className="h-2 rounded-full bg-status-positive transition-[width] duration-75 motion-reduce:transition-none" style={{ width: `${Math.round(micLevel * 100)}%` }} />
                    </div>
                )}
            </div>
        );
    }

    return (
        <div className="min-h-screen bg-surface-band p-4 font-sans text-fg-on-band sm:p-7">
            <Head title="Mida · Jantar de Natal" />
            <div className="flex items-center justify-between gap-3 text-sm text-fg-on-band-secondary">
                <span>Jantar de Natal L&amp;F · Pinhão · 27/11</span>
                {video && (
                    <Button asChild variant="ghost" size="sm" className="ml-auto border-line-on-band text-fg-on-band [&:not(:disabled)]:hover:bg-surface-on-band-hover">
                        <a href={video} target="_blank" rel="noopener noreferrer">
                            <FaPlay className="h-3 w-3" /> Vídeo da Mida
                        </a>
                    </Button>
                )}
                <Button type="button" variant="ghost" size="sm" onClick={stop} className="border-line-on-band text-fg-on-band [&:not(:disabled)]:hover:bg-surface-on-band-hover">
                    <FaCompress className="h-3 w-3" /> Sair do ecrã inteiro
                </Button>
            </div>
            {banner && (
                <p role="alert" data-testid="event-connection" className="mx-auto mt-4 max-w-7xl rounded-2xl border border-line-on-band bg-surface-on-band px-4 py-3 text-lg font-semibold text-fg-on-band">
                    {banner}
                </p>
            )}
            <div className="mx-auto mt-6 grid max-w-7xl items-center gap-7 lg:grid-cols-2">
                <div className="flex justify-center">
                    <MidaAvatar
                        ref={avatarRef}
                        state={avatarState}
                        variant="full"
                        height={560}
                        className="w-full"
                        lipSync={eventVoice}
                        static={!eventAvatar}
                        assetUrls={midaVisualAssets}
                        sceneConfig={midaVisualAssets?.scene}
                    />
                </div>
                <div>
                    <p className="min-h-[3em] text-xl leading-snug lg:text-3xl" aria-live="polite">{answer}</p>
                    {ignored && (
                        <span data-testid="event-ignored" aria-hidden="true" className="mt-2 inline-block h-2.5 w-2.5 rounded-full bg-status-neutral opacity-70" />
                    )}
                    <p className="mt-5 inline-flex items-center gap-2 text-sm text-fg-on-band-secondary">
                        {voice.listening && !paused ? <FaMicrophone className="h-4 w-4 text-status-positive" /> : <FaMicrophoneSlash className="h-4 w-4" />}
                        <span data-testid="event-mic-status">{micStatusLabel({ paused, loading, speaking: voice.speaking, listening: voice.listening })}</span>
                        {eventVoice && !paused && !voice.listening && !voice.speaking && (
                            <button type="button" className="underline" onClick={() => voiceRef.current?.startListening?.()}>Ligar</button>
                        )}
                    </p>
                    {/* André #43: the room sees the rule while she listens (not paused, not in a game started by button). */}
                    {showSayMida({ listening: voice.listening, paused, playing, openMic }) && (
                        <p data-testid="event-say-mida" className="mt-1 text-sm text-fg-on-band-secondary">{SAY_MIDA_HINT}</p>
                    )}
                    {eventVoice && (
                        <button
                            type="button"
                            role="switch"
                            data-testid="event-open-mic"
                            aria-checked={openMic}
                            onClick={toggleOpenMic}
                            className="mt-3 flex w-fit items-center gap-3 text-base font-semibold"
                        >
                            <span className={`relative inline-flex h-6 w-11 items-center rounded-full transition-colors ${openMic ? "bg-status-positive" : "bg-surface-on-band"}`}>
                                <span className={`inline-block h-5 w-5 rounded-full bg-surface-raised shadow-sm transition-transform ${openMic ? "translate-x-5" : "translate-x-0.5"}`} />
                            </span>
                            Responder sem dizer «Mida»: {openMic ? "ligado" : "desligado"}
                        </button>
                    )}
                    {eventVoice && (
                        <button
                            type="button"
                            data-testid="event-pause"
                            aria-pressed={paused}
                            onClick={togglePause}
                            className={`mt-4 flex w-fit items-center gap-2 rounded-full px-5 py-2.5 text-base font-semibold ${paused ? "bg-status-caution text-fg-primary" : "bg-surface-on-band"}`}
                        >
                            {paused ? <FaPlay className="h-4 w-4" /> : <FaPause className="h-4 w-4" />}
                            {paused ? "Retomar escuta" : "Pausar escuta"}
                            <kbd className="ml-1 rounded-lg border border-current px-1.5 text-xs opacity-70">M</kbd>
                        </button>
                    )}
                    {voice.error && <p role="status" className="mt-2 text-sm text-fg-on-band-secondary">{voice.error}</p>}
                    {/* t70 1440x900: the countdown first, so it never falls below the fold during a game. */}
                    {timerEnd !== null && (
                        <p data-testid="event-timer" aria-live="off" className="mt-4 text-6xl font-semibold tabular-nums lg:text-7xl">
                            {formatCountdown(timerEnd - now)}
                        </p>
                    )}
                    {/* André 27/11: people are plain tags (square, outlined, small, no hover), never like the action buttons;
                        during a game they collapse to one line. */}
                    {guests.length > 0 && playing && (
                        <p data-testid="event-guests-collapsed" className="mt-4 inline-flex items-center gap-2 text-sm text-fg-on-band-secondary">
                            <FaUsers className="h-4 w-4" aria-hidden="true" />
                            {guests.length === 1 ? "1 pessoa apresentada" : `${guests.length} pessoas apresentadas`}
                        </p>
                    )}
                    {guests.length > 0 && !playing && (
                        <ul className="mt-5 flex flex-wrap gap-1.5" aria-label="Quem já se apresentou" data-testid="event-guests">
                            {guests.map((g) => (
                                <li key={g.name} className="inline-flex cursor-default select-none items-center gap-1.5 rounded-lg border border-line-on-band px-2.5 py-1 text-sm text-fg-on-band-secondary">
                                    <FaUser className="h-3 w-3" aria-hidden="true" />
                                    {g.name}{g.area ? ` · ${g.area}` : ""}
                                </li>
                            ))}
                        </ul>
                    )}
                    {playing && teams && (
                        <div className="mt-4 rounded-lg border border-line-on-band px-4 py-3" data-testid="event-teams">
                            <p className="text-sm font-semibold uppercase tracking-wide text-fg-on-band-secondary">Equipas</p>
                            <ul className="mt-1 space-y-0.5 text-lg leading-snug lg:text-xl">
                                {teamLines(teams).map((line, i) => (
                                    <li key={i} className="break-words">{line}</li>
                                ))}
                            </ul>
                        </div>
                    )}
                    {(() => {
                        // LF-1737 (André 27/11): the live ranking, always on screen during a game.
                        const ranking = rankingView({ scoreboard, playing: playing && playingGame?.scored !== false, gameLabel: playingGame?.label || "" });
                        if (!ranking) return null;
                        return (
                            <div className="mt-5 rounded-2xl bg-surface-on-band px-5 py-4" data-testid="event-scoreboard">
                                <p className="text-base font-semibold uppercase tracking-wide text-fg-on-band-secondary lg:text-lg">{ranking.title}</p>
                                {ranking.empty ? (
                                    <p data-testid="event-ranking-empty" className="mt-2 text-lg lg:text-2xl">Ainda sem pontos</p>
                                ) : (
                                    /* Nunca empurra os comandos: no máximo SCOREBOARD_ROWS linhas, altura limitada. */
                                    <ol className="mt-2 max-h-[20rem] space-y-1 overflow-hidden" aria-label="Pontuação">
                                        {ranking.rows.map((row, i) => (
                                            <li key={row.name} className={`flex min-w-0 items-baseline justify-between gap-4 text-xl lg:text-2xl ${i === 0 ? "font-semibold" : ""}`}>
                                                <span className="min-w-0 truncate">{i + 1}. {row.name}</span>
                                                <span className="shrink-0 font-semibold tabular-nums">{row.points}</span>
                                            </li>
                                        ))}
                                    </ol>
                                )}
                                {ranking.more > 0 && (
                                    <p className="mt-1 text-sm text-fg-on-band-secondary">e mais {ranking.more}</p>
                                )}
                            </div>
                        );
                    })()}
                    {modeHint(buttons) && (
                        <div data-testid="event-mode-hint" className="mt-6 rounded-2xl bg-surface-on-band px-5 py-3">
                            <p className="text-base font-semibold lg:text-xl">{modeHint(buttons).say}</p>
                            {!playing && <p className="mt-1 text-sm text-fg-on-band-secondary lg:text-base">Modos: {modeHint(buttons).modes.join(" · ")}</p>}
                        </div>
                    )}
                    <div className="mt-3 flex flex-wrap gap-2">
                        {buttons.map((game) => (
                            <Button
                                key={game.key}
                                type="button"
                                variant="primary"
                                size="lg"
                                disabled={loading}
                                onClick={() => startGame(game)}
                                className="shadow-sm"
                            >
                                <FaPlay className="h-3.5 w-3.5" aria-hidden="true" />
                                {game.label}
                            </Button>
                        ))}
                    </div>
                    {playing && (
                        <div className="mt-3 flex flex-wrap gap-2" aria-label="Comandos do jogo">
                            {GAME_CONTROLS.map((control) => (
                                <Button
                                    key={control.key}
                                    type="button"
                                    variant="primary"
                                    disabled={loading}
                                    onClick={() => {
                                        if (control.key === "stop") setPlaying(false);
                                        send(control.message);
                                    }}
                                    className="shadow-sm"
                                >
                                    {control.label}
                                </Button>
                            ))}
                            {playingGame?.timer > 0 && timerEnd === null && (
                                <Button
                                    type="button"
                                    variant="primary"
                                    data-testid="event-timer-start"
                                    onClick={() => {
                                        setNow(Date.now());
                                        setTimerEnd(Date.now() + playingGame.timer * 1000);
                                    }}
                                    className="shadow-sm"
                                >
                                    <FaStopwatch className="h-3.5 w-3.5" aria-hidden="true" />
                                    Cronómetro {formatCountdown(playingGame.timer * 1000)}
                                </Button>
                            )}
                        </div>
                    )}
                    <form
                        className="mt-6 flex gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            // t70: typed «ativa o Quizz» switches the stage the same way as by voice.
                            if (!switchMode(modeFromTyped(typed, buttons))) send(typed);
                            setTyped("");
                        }}
                    >
                        <label htmlFor="evento-escrever" className="sr-only">Escrever à Mida</label>
                        <input
                            id="evento-escrever"
                            value={typed}
                            onChange={(e) => setTyped(e.target.value)}
                            maxLength={4000}
                            placeholder="Ou escreva aqui…"
                            className="min-w-0 flex-1 rounded-full border-line-on-band bg-surface-on-band px-4 text-fg-on-band placeholder:text-fg-on-band-secondary"
                        />
                        <Button type="submit" disabled={loading || !typed.trim()}>Enviar</Button>
                    </form>
                </div>
            </div>
        </div>
    );
}
