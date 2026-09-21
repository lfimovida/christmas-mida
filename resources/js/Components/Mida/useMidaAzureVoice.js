import { useCallback, useEffect, useRef, useState } from "react";
import { apiUrl } from "@/Utils/apiUrl";
import { stripMarkdownForSpeech } from "./speechText";
import { createSpeechQueue } from "./speechQueue";

// Tier-2 voice for Mida: Azure Speech (neural pt-PT voice + cloud recognition),
// used when the backend reports `midaSpeech: true`. The browser talks to Azure
// directly with a short-lived token minted by /web-api/mida/speech/token, so the
// subscription key never leaves the server. The SDK (~1 MB) is imported lazily
// the first time voice is actually used, so text-only users never download it.
//
// Same surface as useMidaVoice (browser tier) so MidaWidget can swap tiers:
//   { sttSupported, ttsSupported, listening, speaking, toggleListening,
//     startListening, stopListening, speak, cancelSpeech }
// plus `onViseme(id, audioOffsetMs)` — Azure emits viseme events while it
// synthesises; the widget forwards them to the avatar for lip-sync.

export const AZURE_LANG = "pt-PT";

const escapeXml = (s) =>
    s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");

/**
 * SSML for one utterance.
 * - `<lang>` is added only for a voice whose own locale is not pt-PT: the high-definition
 *   multilingual voices speak European Portuguese as a secondary locale and need to be told,
 *   while the native pt-PT voices reject the tag.
 * - `<mstts:express-as>` carries an emotion style when the chosen voice supports one (the
 *   MAI-Voice-2 family does; the plain pt-PT voices do not), which is what stops her sounding flat.
 */
export function buildSsml(text, voice, style = null, rate = "0%", pitch = "0%") {
    // Rate and pitch are the only expressive controls the pt-PT voices accept; the catalogue in
    // config/services.php pairs a voice with the values that make it sound less mechanical.
    const body = `<prosody rate="${rate}" pitch="${pitch}">${escapeXml(text)}</prosody>`;
    const isNative = String(voice).startsWith("pt-PT");
    const localised = isNative ? body : `<lang xml:lang="${AZURE_LANG}">${body}</lang>`;
    const expressive = style ? `<mstts:express-as style="${style}">${localised}</mstts:express-as>` : localised;
    return (
        `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" ` +
        `xmlns:mstts="https://www.w3.org/2001/mstts" xml:lang="${AZURE_LANG}">` +
        `<voice name="${voice}">${expressive}</voice></speak>`
    );
}

let sdkPromise = null;
const loadSdk = () => {
    if (!sdkPromise) sdkPromise = import("microsoft-cognitiveservices-speech-sdk");
    return sdkPromise;
};

/**
 * @param {{ onTranscript?: (text: string) => void, onViseme?: (visemeId: number, audioOffsetMs: number) => void, onSpeechEnd?: () => void }} opts
 */
export function useMidaAzureVoice({ onTranscript, onViseme, onSpeechEnd, continuous = false } = {}) {
    const [listening, setListening] = useState(false);
    const [speaking, setSpeaking] = useState(false);
    const [error, setError] = useState(null);

    const onTranscriptRef = useRef(onTranscript);
    onTranscriptRef.current = onTranscript;
    const onVisemeRef = useRef(onViseme);
    onVisemeRef.current = onViseme;
    const onSpeechEndRef = useRef(onSpeechEnd);
    onSpeechEndRef.current = onSpeechEnd;

    // { token, region, voice, expiresAt } — Azure tokens live 10 min; refresh at 9.
    const tokenRef = useRef(null);
    const recognizerRef = useRef(null);
    const microphoneStreamRef = useRef(null);
    const listeningGenerationRef = useRef(0);
    const synthRef = useRef(null);
    const playerRef = useRef(null);
    // Azure delivers every viseme up-front with an audio offset, long before the
    // corresponding audio plays. Firing them on setTimeout drifts against the real
    // playback clock and, worse, keeps firing while playback stalls — the mouth kept
    // moving during pauses. Instead we keep the list and sample it each frame against
    // the <audio> element's own currentTime, which stops when the audio stops.
    const visemeListRef = useRef([]);
    const visemeRafRef = useRef(null);
    // Streaming replies arrive sentence by sentence, so utterances must QUEUE instead of each one
    // cancelling the last. speak() plays immediately (a whole answer); speakNext() enqueues.
    // A fila vive em ./speechQueue.js, fora do React, porque a regra que interessa — "quem arranca
    // uma locução liberta o bloqueio em TODOS os caminhos de saída" — é a que se partia em silêncio
    // e é a única que se consegue testar sem browser.
    const queueRef = useRef(null);
    // O micro mãos-livres só reabre quando a fila esvazia; lido de um ref para a fila,
    // criada uma vez, nunca ficar com um callback velho.
    if (queueRef.current === null) {
        queueRef.current = createSpeechQueue({
            start: (text, id) => speakOneRef.current?.(text, id),
            onIdle: () => onSpeechEndRef.current?.(),
        });
    }
    // One synthesis in flight at a time. Speaking a streamed reply sentence by sentence opens a
    // synthesiser per sentence; closing one whose websocket is still connecting made the SDK log
    // "Websocket not ready" and drop the message. A generation counter lets a cancelled utterance
    // recognise that it is stale instead of tearing down a socket mid-handshake.
    const speakGenRef = useRef(0);
    // O temporizador que reabre a sessão de reconhecimento após um `sessionStopped` (modo
    // mãos livres). Guardado para poder ser cancelado: sem isto, desmontar a Mida dentro
    // da janela de 250 ms reabria o microfone DEPOIS de desmontada, sem interface nenhuma.
    const restartTimerRef = useRef(null);
    const speakOneRef = useRef(null);

    const getToken = useCallback(async () => {
        const t = tokenRef.current;
        if (t && t.expiresAt > Date.now()) return t;
        const res = await window.axios.post(apiUrl("/web-api/mida/speech/token"));
        const fresh = { ...res.data, expiresAt: Date.now() + 9 * 60 * 1000 };
        tokenRef.current = fresh;
        return fresh;
    }, []);

    const makeConfig = useCallback(async () => {
        const [sdk, t] = await Promise.all([loadSdk(), getToken()]);
        const cfg = sdk.SpeechConfig.fromAuthorizationToken(t.token, t.region);
        cfg.speechRecognitionLanguage = AZURE_LANG;
        cfg.speechSynthesisLanguage = AZURE_LANG;
        cfg.speechSynthesisVoiceName = t.voice;
        return { sdk, cfg, voice: t.voice, style: t.style || null, rate: t.rate || '0%', pitch: t.pitch || '0%' };
    }, [getToken]);

    const stopVisemeClock = () => {
        if (visemeRafRef.current !== null) cancelAnimationFrame(visemeRafRef.current);
        visemeRafRef.current = null;
        visemeListRef.current = [];
    };

    const cancelSpeech = useCallback(() => {
        queueRef.current.reset();
        speakGenRef.current += 1;      // anything in flight is now stale
        stopVisemeClock();
        try {
            playerRef.current?.pause();
            playerRef.current?.close?.();
        } catch {
            /* already closed */
        }
        playerRef.current = null;
        const stale = synthRef.current;
        synthRef.current = null;
        if (stale) {
            // Deferred: closing inside the SDK's own callback stack is what produces
            // "Websocket not ready". A tick later the handshake has settled either way.
            setTimeout(() => {
                try {
                    stale.close();
                } catch {
                    /* already closed, or never finished connecting */
                }
            }, 0);
        }
        setSpeaking(false);
        onVisemeRef.current?.(0, 0);
    }, []);

    const releaseMicrophone = useCallback((stream = microphoneStreamRef.current) => {
        if (microphoneStreamRef.current === stream) microphoneStreamRef.current = null;
        stream?.getTracks().forEach((track) => track.stop());
    }, []);

    const clearRestartTimer = useCallback(() => {
        if (restartTimerRef.current !== null) clearTimeout(restartTimerRef.current);
        restartTimerRef.current = null;
    }, []);

    const stopListening = useCallback(() => {
        listeningGenerationRef.current += 1;
        // Parar é uma ordem, não um intervalo: qualquer reabertura agendada morre aqui.
        // O `sessionStopped` volta a agendar a seguir, se ainda estivermos em mãos livres.
        clearRestartTimer();
        const r = recognizerRef.current;
        const stream = microphoneStreamRef.current;
        if (r) {
            const closeRecognizer = () => {
                try {
                    r.close();
                } finally {
                    releaseMicrophone(stream);
                }
            };
            try {
                r.stopContinuousRecognitionAsync(
                    closeRecognizer,
                    closeRecognizer
                );
            } catch {
                closeRecognizer();
            }
            recognizerRef.current = null;
        } else {
            releaseMicrophone(stream);
        }
        setListening(false);
    }, [releaseMicrophone, clearRestartTimer]);

    // `continuous` keeps the microphone open across turns (hands-free mode) and enables BARGE-IN:
    // while Mida is speaking, the first words the user says cut her off, the way a person would be
    // interrupted. Without it you have to wait for her to finish, which is what makes an assistant
    // feel like a phone menu.
    const continuousRef = useRef(continuous);
    continuousRef.current = continuous;
    const speakingRef = useRef(false);
    speakingRef.current = speaking;

    const startListening = useCallback(async () => {
        if (recognizerRef.current) return;
        const generation = ++listeningGenerationRef.current;
        if (!continuousRef.current) cancelSpeech(); // push-to-talk: never talk over her
        setError(null);
        let stream = null;
        try {
            const { sdk, cfg } = await makeConfig();
            let audio;
            if (navigator.mediaDevices?.getUserMedia) {
                stream = await navigator.mediaDevices.getUserMedia({
                    audio: {
                        echoCancellation: true,
                        noiseSuppression: true,
                        autoGainControl: true,
                    },
                    video: false,
                });
                if (generation !== listeningGenerationRef.current) {
                    releaseMicrophone(stream);
                    return;
                }
                microphoneStreamRef.current = stream;
                audio = sdk.AudioConfig.fromStreamInput(stream);
            } else {
                audio = sdk.AudioConfig.fromDefaultMicrophoneInput();
            }
            const recognizer = new sdk.SpeechRecognizer(cfg, audio);
            recognizerRef.current = recognizer;
            setListening(true);

            // Interim results are what make barge-in feel instant: we cut her audio on the first
            // few recognised characters instead of waiting for the sentence to be finalised.
            // The threshold and the "is she still speaking" check keep her own voice, picked up by
            // the microphone despite the browser's echo cancellation, from interrupting her.
            recognizer.recognizing = (_s, e) => {
                if (!continuousRef.current || !speakingRef.current) return;
                const partial = (e.result?.text || "").trim();
                if (partial.length >= 4) {
                    cancelSpeech();
                    onVisemeRef.current?.(0, 0);
                }
            };

            recognizer.recognized = (_s, e) => {
                if (e.result?.reason === sdk.ResultReason.RecognizedSpeech) {
                    const text = (e.result.text || "").trim();
                    // Hands-free keeps the microphone open for the next turn; push-to-talk stops here.
                    if (!continuousRef.current) stopListening();
                    if (text) onTranscriptRef.current?.(text);
                }
            };
            recognizer.canceled = (_s, e) => {
                if (e.reason === sdk.CancellationReason.Error) {
                    setError(e.errorDetails || "Erro no reconhecimento de voz.");
                }
                stopListening();
            };
            // In hands-free mode a session can end on its own (long silence); reopen it so the
            // conversation does not die quietly.
            recognizer.sessionStopped = () => {
                stopListening();          // limpa também qualquer reabertura pendente
                if (!continuousRef.current) return;
                restartTimerRef.current = setTimeout(() => {
                    restartTimerRef.current = null;
                    if (continuousRef.current) startListeningRef.current?.();
                }, 250);
            };
            recognizer.startContinuousRecognitionAsync(undefined, (err) => {
                setError(String(err));
                stopListening();
            });
        } catch (e) {
            releaseMicrophone(stream);
            setError(e?.response?.data?.message || e?.message || "Voz indisponível.");
            setListening(false);
            recognizerRef.current = null;
        }
    }, [makeConfig, cancelSpeech, stopListening, releaseMicrophone]);

    // startListening refers to itself through this ref (session restart above).
    const startListeningRef = useRef(null);
    startListeningRef.current = startListening;

    const toggleListening = useCallback(() => {
        if (recognizerRef.current) stopListening();
        else startListening();
    }, [startListening, stopListening]);

    // Fechar um sintetizador dentro do próprio callback do SDK é o que produz
    // "Websocket not ready"; um tick depois o handshake já assentou de um lado ou do outro.
    const closeSynthLater = useCallback((synth) => {
        if (!synth) return;
        if (synthRef.current === synth) synthRef.current = null;
        setTimeout(() => {
            try {
                synth.close();
            } catch {
                /* já fechado, ou nunca chegou a ligar */
            }
        }, 0);
    }, []);

    const speakOne = useCallback(
        async (text, utteranceId) => {
            // REGRA: esta função tem de libertar o bloqueio da fila em TODOS os caminhos de
            // saída. Foi tirar o cancelSpeech() do topo — que é a correção certa para a
            // tempestade de cancelamentos — que expôs o problema: era ele que, de caminho,
            // repunha o "ocupado" a cada locução e tornava estes caminhos auto-curáveis.
            // Agora a libertação é explícita e incondicional.
            let released = false;
            const release = () => {
                if (released) return;
                released = true;
                queueRef.current.release(utteranceId);
            };

            const clean = stripMarkdownForSpeech(text);
            // Não devia acontecer (speakNext/speak já filtram o que fica vazio depois de
            // limpar a markdown — o separador `|---|---|` de uma tabela, por exemplo, que o
            // streaming entrega sozinho num fragmento), mas se acontecer a fila avança na mesma.
            if (!clean) {
                release();
                return;
            }
            setError(null);
            const gen = ++speakGenRef.current;
            try {
                const { sdk, cfg, voice, style, rate, pitch } = await makeConfig();
                if (gen !== speakGenRef.current) {   // cancelled while the token was fetched
                    release();
                    return;
                }
                const player = new sdk.SpeakerAudioDestination();
                playerRef.current = player;
                // Agora que as locuções se encadeiam, o sintetizador anterior pode ainda estar
                // pendurado num callback que nunca chegou (websocket meio aberto): fecha-se antes
                // de o substituir, senão fica um socket a mais por cada resposta lida.
                closeSynthLater(synthRef.current);
                const synth = new sdk.SpeechSynthesizer(cfg, sdk.AudioConfig.fromSpeakerOutput(player));
                synthRef.current = synth;

                const startedAt = { t: null };
                let lastId = -1;

                // Sample the viseme list against real playback time, every frame.
                const tick = () => {
                    // Self-terminating: without this a tick belonging to a finished utterance keeps
                    // rescheduling forever, holding visemeRafRef non-null, and the NEXT utterance
                    // then refuses to start its own clock.
                    if (gen !== speakGenRef.current) {
                        visemeRafRef.current = null;
                        return;
                    }
                    const el = player.internalAudio;           // HTMLAudioElement owned by the SDK
                    // Before playback begins the SDK has not created its <audio> yet. Treat that as
                    // "not playing" (mouth closed) rather than "playing", now that the clock can
                    // start ahead of the audio.
                    const playing = el ? !el.paused && !el.ended : startedAt.t !== null;
                    const ms = el
                        ? el.currentTime * 1000
                        : startedAt.t === null
                            ? 0
                            : performance.now() - startedAt.t;

                    // Paused or stalled → close the mouth instead of carrying on.
                    let id = 0;
                    if (playing) {
                        const list = visemeListRef.current;
                        for (let i = list.length - 1; i >= 0; i -= 1) {
                            if (list[i].offsetMs <= ms) {
                                id = list[i].id;
                                break;
                            }
                        }
                    }
                    if (id !== lastId) {
                        lastId = id;
                        onVisemeRef.current?.(id, ms);
                    }
                    visemeRafRef.current = requestAnimationFrame(tick);
                };

                // The clock is started HERE, not only from onAudioStart. The SDK does not reliably
                // fire onAudioStart for every utterance once its audio context has been reused — the
                // second reply onwards played fine but with a dead mouth, because the clock that
                // drives the visemes was never started again. tick() already handles "audio has not
                // begun yet" (it reads el.paused), so starting early is safe.
                const startVisemeClock = () => {
                    if (visemeRafRef.current === null) visemeRafRef.current = requestAnimationFrame(tick);
                };
                player.onAudioStart = () => {
                    startedAt.t = performance.now();
                    setSpeaking(true);
                    startVisemeClock();
                };
                // O relógio de visemas, o `speaking` e a boca do avatar são GLOBAIS: só quem
                // ainda é a locução atual lhes pode mexer. Um callback atrasado de uma locução
                // já ultrapassada (cancelamento, barge-in) que os limpasse apagava a boca da
                // locução seguinte — que é o mesmo tipo de estrago que esta PR corrige.
                const endUtterance = () => {
                    if (playerRef.current === player) playerRef.current = null;
                    if (gen === speakGenRef.current) {
                        stopVisemeClock();
                        setSpeaking(false);
                        onVisemeRef.current?.(0, 0);
                    }
                    // A libertação, essa, é sempre incondicional.
                    release();
                };

                player.onAudioEnd = () => {
                    // Caminho normal: a fila avança para a frase seguinte, ou dá-se por
                    // terminada a resposta (é o onIdle que reabre o micro em mãos livres).
                    endUtterance();
                };

                // audioOffset is in 100-nanosecond ticks. Keep the list sorted by offset.
                // O Azure entrega-os por ordem, por isso na prática basta acrescentar ao fim;
                // só se ordena quando algum chega fora de ordem (era uma ordenação completa por
                // cada viseme, centenas por frase, dentro de um callback do SDK).
                synth.visemeReceived = (_s, e) => {
                    const list = visemeListRef.current;
                    const item = { id: e.visemeId, offsetMs: e.audioOffset / 10000 };
                    const last = list[list.length - 1];
                    list.push(item);
                    if (last && last.offsetMs > item.offsetMs) list.sort((a, b) => a.offsetMs - b.offsetMs);
                };

                const ssml = buildSsml(clean, voice, style, rate, pitch);
                startVisemeClock();
                // Falha sem áudio: o onAudioEnd nunca vai chegar, por isso a fila
                // tem de ser libertada aqui — era este o caminho que a deixava presa.
                const failed = () => {
                    try {
                        player.pause();
                    } catch {
                        /* nunca chegou a tocar */
                    }
                    endUtterance();
                };

                synth.speakSsmlAsync(
                    ssml,
                    (result) => {
                        // O fecho vem ANTES da guarda de geração: uma locução ultrapassada
                        // continua a ser um websocket aberto e tem de ser fechada na mesma.
                        closeSynthLater(synth);
                        if (gen !== speakGenRef.current) {
                            release();   // no-op se já foi cancelada; nunca deixa a fila presa
                            return;
                        }
                        if (result.reason !== sdk.ResultReason.SynthesizingAudioCompleted) {
                            setError(result.errorDetails || "Falha na síntese de voz.");
                            failed();
                        }
                        // Caso normal: o áudio está a tocar, quem liberta é o onAudioEnd.
                    },
                    (err) => {
                        // Benign when we cancelled mid-handshake (barge-in, new turn): the socket
                        // was never ready, and surfacing it would put a red line under her face.
                        const benign = /websocket not ready|is closed|aborted/i.test(String(err));
                        if (gen === speakGenRef.current && !benign) setError(String(err));
                        closeSynthLater(synth);
                        failed();
                    }
                );
            } catch (e) {
                setError(e?.response?.data?.message || e?.message || "Voz indisponível.");
                if (gen === speakGenRef.current) setSpeaking(false);
                release();
            }
        },
        [makeConfig, closeSynthLater]
    );

    speakOneRef.current = speakOne;

    /** Speak a complete answer now, replacing anything queued or playing. */
    const speak = useCallback(
        (text) => {
            cancelSpeech();
            // Limpar a markdown AQUI (e não só lá dentro) é o que impede que um fragmento
            // que fica vazio ocupe um lugar na fila só para ser descartado a seguir.
            if (!stripMarkdownForSpeech(text)) return;
            queueRef.current.push(text);
        },
        [cancelSpeech]
    );

    /**
     * Enqueue one chunk of a streamed reply. The first chunk starts immediately, the rest follow
     * seamlessly — this is what removes the long silence while the whole answer is generated.
     */
    const speakNext = useCallback((text) => {
        // O `splitSpeakable` do widget corta em `\n`, por isso o separador de uma tabela
        // markdown (`|---|---|`) chega como fragmento próprio, passa a guarda de comprimento
        // e depois de limpo não sobra nada para falar. Filtra-se antes de entrar na fila.
        if (!stripMarkdownForSpeech(text)) return;
        queueRef.current.push(text);
    }, []);

    // Unmount: release mic and speaker.
    useEffect(
        () => () => {
            clearRestartTimer();
            stopListening();
            cancelSpeech();
        },
        [stopListening, cancelSpeech, clearRestartTimer]
    );

    return {
        sttSupported: true,
        ttsSupported: true,
        listening,
        speaking,
        error,
        startListening,
        stopListening,
        toggleListening,
        speak,
        speakNext,
        cancelSpeech,
    };
}
