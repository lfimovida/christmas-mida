import { useCallback, useEffect, useRef, useState } from "react";
import * as Sentry from "@sentry/react";
import { apiUrl } from "@/Utils/apiUrl";
import { stripMarkdownForSpeech } from "./speechText";
import { createSpeechQueue } from "./speechQueue";
import { guardSpeaker, retireSpeaker } from "./speakerGuard";
import { onSpeechSettingsChanged, resolveTokenExpiry } from "./speechToken";
import {
    decideSpeechFailure,
    MAX_SPEECH_ATTEMPTS,
    RETRY_DELAY_MS,
    RETRY_JITTER_MS,
    SYNTHESIS_TIMEOUT_MS,
    TOKEN_REQUEST_TIMEOUT_MS,
} from "./speechFailure";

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
 *   some newer voice families do; the plain pt-PT voices do not), which is what stops her sounding flat.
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
 * Uma falha de voz tem de deixar rasto — LF-100278.
 *
 * Até aqui não deixava nenhum onde pudesse ser visto. O erro era escrito, sim,
 * mas ia parar a uma linha de 11px dentro do cabeçalho da Sheet — e com o palco
 * aberto a Sheet está `inert`, por trás. Nada na consola, nada no GlitchTip.
 * O sinal existia e não tinha onde aparecer.
 *
 * ── O que sai do browser, e é isto que é preciso ler com atenção ─────────────
 * `Sentry.captureMessage` nu **não envia só o que lhe damos**. O @sentry/react
 * anexa automaticamente a cada evento os *breadcrumbs* da sessão: os argumentos
 * de TODOS os `console.*` da aplicação, o texto do elemento que foi clicado, e
 * os URLs de fetch/XHR. Esta é a ÚNICA captura explícita do lado do cliente em
 * toda a aplicação, e passa a disparar rotineiramente DURANTE conversas com
 * dados de clientes — NIF, IBAN, questionários de saúde.
 *
 * Dizer «nunca vai aqui o texto da locução» seria verdade do envelope de dentro
 * e mentira do que sai pelo fio. O `clearBreadcrumbs()` é o que faz as duas
 * coisas coincidirem: vai a FORMA da avaria (fase, razão, estado do elemento) e
 * mais nada. É a mesma regra do MidaErrorReporter no servidor.
 *
 * ── Uma avaria prolongada tem de parecer uma avaria — LF-100283 ──────────────
 * A mensagem é a FORMA da falha, por isso duas locuções perdidas pelo mesmo
 * motivo são o mesmo evento para o `Dedupe` do Sentry (mesma mensagem, mesma
 * impressão digital, sem stack) e o segundo era DESCARTADO: dez locuções
 * engolidas por um token morto chegavam ao GlitchTip como um soluço. Cada
 * locução perdida leva agora o seu número na sessão — na mensagem (o que o
 * Dedupe compara) e nos extras — e uma impressão digital fixa por fase, para o
 * GlitchTip as juntar num só problema cuja contagem diz quantas foram. O número
 * é um inteiro: nada da conversa entra.
 *
 * @param {"breadcrumb"|"event"} kind  uma locução perdida dá UM evento; a falha
 *   que ainda vai ser repetida fica em migalha, para não encher o GlitchTip com
 *   duas entradas por cada frase de uma resposta em streaming.
 */
let speechFailureEvents = 0;

export const reportSpeechFailure = (stage, detail = null, kind = "event") => {
    const extras = detail && typeof detail === "object" ? detail : { detail: String(detail ?? "") };
    // eslint-disable-next-line no-console
    console.warn("[Mida] falha de síntese de voz:", stage, extras);
    try {
        if (kind === "breadcrumb") {
            Sentry.addBreadcrumb({
                category: "mida.speech",
                level: "warning",
                message: `Mida speech failed: ${stage}`,
                data: extras,
            });
            return;
        }
        speechFailureEvents += 1;
        const nth = speechFailureEvents;
        Sentry.withScope((scope) => {
            scope.clearBreadcrumbs();
            scope.setLevel("warning");
            scope.setTags({ "mida.kind": "speech", "mida.speech_stage": stage });
            scope.setFingerprint(["mida-speech-failed", stage]);
            scope.setExtras({ ...extras, speech_failures_in_session: nth });
            Sentry.captureMessage(`Mida speech failed: ${stage} (#${nth} nesta sessão)`);
        });
    } catch {
        /* um GlitchTip em baixo nunca pode ser mais uma razão para a Mida falhar */
    }
};

/**
 * @param {{ onTranscript?: (text: string) => void, onViseme?: (visemeId: number, audioOffsetMs: number) => void, onSpeechEnd?: () => void, shouldBargeIn?: (partial: string) => boolean }} opts
 *   shouldBargeIn (LF-1737, optional): whether an interim phrase may cut her off. Default: any phrase does.
 */
/** LF-1737 (André 27/11, «sometimes a non-Portuguese voice»): the native voice a stage falls back to. */
export const NATIVE_PT_VOICE = "pt-PT-FernandaNeural";

/** A multilingual voice (e.g. en-US-Ava HD) can slip out of pt-PT on short lines; nativeOnly keeps a pt-PT one. */
export function stageVoice(voice, nativeOnly = false) {
    return nativeOnly && !String(voice ?? "").startsWith("pt-PT") ? NATIVE_PT_VOICE : voice;
}

export function useMidaAzureVoice({ onTranscript, onViseme, onSpeechEnd, continuous = false, shouldBargeIn, phrases, nativeOnly = false } = {}) {
    const [listening, setListening] = useState(false);
    const [speaking, setSpeaking] = useState(false);
    const [error, setError] = useState(null);

    const onTranscriptRef = useRef(onTranscript);
    onTranscriptRef.current = onTranscript;
    const onVisemeRef = useRef(onViseme);
    onVisemeRef.current = onViseme;
    const onSpeechEndRef = useRef(onSpeechEnd);
    onSpeechEndRef.current = onSpeechEnd;
    const shouldBargeInRef = useRef(shouldBargeIn);
    shouldBargeInRef.current = shouldBargeIn;
    // LF-1737 (optional): words Azure should expect (a phrase list), e.g. her name on the event stage.
    const phrasesRef = useRef(phrases);
    phrasesRef.current = phrases;
    // LF-1737 (optional): the event stage always speaks with a native pt-PT voice.
    const nativeOnlyRef = useRef(nativeOnly);
    nativeOnlyRef.current = nativeOnly;

    // { token, region, voice, expiresAt }. O prazo vem do `expires_at` que o
    // servidor devolve (o `exp` do próprio JWT do Azure), nunca de uma conta
    // nossa a partir de quando o recebemos — ver speechToken.js e LF-100278.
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

    const tokenGenRef = useRef(0);
    const fetchToken = async () => {
        const gen = tokenGenRef.current;
        // `window.axios` não define timeout nenhum (resources/js/bootstrap.js só põe
        // cabeçalhos), por isso um POST que nunca resolvesse pendurava a locução para
        // sempre. O vigia já cobre isto, mas falhar depressa é melhor do que falhar ao
        // fim de oito segundos.
        const res = await window.axios.post(apiUrl("/web-api/mida/speech/token"), null, {
            timeout: TOKEN_REQUEST_TIMEOUT_MS,
        });
        const fresh = { ...res.data, expiresAt: resolveTokenExpiry(res.data) };
        if (gen === tokenGenRef.current) tokenRef.current = fresh;   // a voz mudou entretanto: não se guarda
        return fresh;
    };

    // LF-1919: one token request in flight at a time, so the warm-up at the start of a
    // hybrid voice session and the first sentence that follows share it.
    const tokenInflightRef = useRef(null);
    /** @param {boolean} force ignora o que está em cache (repetição depois de uma falha) */
    const getToken = useCallback(async (force = false) => {
        const t = tokenRef.current;
        if (!force && t && t.expiresAt > Date.now()) return t;
        if (!force && tokenInflightRef.current) return tokenInflightRef.current;
        const request = fetchToken();
        if (!force) tokenInflightRef.current = request;
        try {
            return await request;
        } finally {
            if (tokenInflightRef.current === request) tokenInflightRef.current = null;
        }
    }, []);

    // LF-100579: a voz vem com o token; mudá-la em Definições Gerais deita fora o
    // token em cache, para a locução seguinte já sair com a voz nova.
    useEffect(() => onSpeechSettingsChanged(() => {
        tokenRef.current = null;
        tokenInflightRef.current = null;   // um pedido já em curso traz a voz antiga
        tokenGenRef.current += 1;
    }), []);

    const makeConfig = useCallback(async (freshToken = false) => {
        const [sdk, t] = await Promise.all([loadSdk(), getToken(freshToken)]);
        const cfg = sdk.SpeechConfig.fromAuthorizationToken(t.token, t.region);
        cfg.speechRecognitionLanguage = AZURE_LANG;
        cfg.speechSynthesisLanguage = AZURE_LANG;
        const voice = stageVoice(t.voice, nativeOnlyRef.current);
        const swapped = voice !== t.voice;
        cfg.speechSynthesisVoiceName = voice;
        // A swapped voice drops the catalogue style/pitch made for the other one.
        return { sdk, cfg, voice, style: swapped ? null : t.style || null, rate: t.rate || '0%', pitch: swapped ? '0%' : t.pitch || '0%' };
    }, [getToken]);

    /**
     * LF-1919 (t34 23/11): warm the voice up before the first sentence — load the SDK and
     * fetch the token while the person is still speaking, so the hybrid engine's first
     * sentence does not wait for them. Best effort and silent: a failure here is the first
     * sentence's to report, exactly as before.
     */
    const prewarm = useCallback(() => {
        makeConfig(false).catch(() => {});
    }, [makeConfig]);

    const stopVisemeClock = () => {
        if (visemeRafRef.current !== null) cancelAnimationFrame(visemeRafRef.current);
        visemeRafRef.current = null;
        visemeListRef.current = [];
    };

    const cancelSpeech = useCallback(() => {
        queueRef.current.reset();
        speakGenRef.current += 1;      // anything in flight is now stale
        stopVisemeClock();
        // LF-1660: um `sourceopen` ainda na fila deste leitor passa a não fazer nada.
        retireSpeaker(playerRef.current);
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
            if (phrasesRef.current?.length && sdk.PhraseListGrammar) {
                try {
                    const list = sdk.PhraseListGrammar.fromRecognizer(recognizer);
                    for (const p of phrasesRef.current) list.addPhrase(p);
                } catch {
                    // a phrase list is a hint only: recognition works without it
                }
            }
            setListening(true);

            // Interim results are what make barge-in feel instant: we cut her audio on the first
            // few recognised characters instead of waiting for the sentence to be finalised.
            // The threshold and the "is she still speaking" check keep her own voice, picked up by
            // the microphone despite the browser's echo cancellation, from interrupting her.
            recognizer.recognizing = (_s, e) => {
                if (!continuousRef.current || !speakingRef.current) return;
                const partial = (e.result?.text || "").trim();
                // LF-1737: the event stage only lets a phrase addressed to her cut her off.
                if (partial.length >= 4 && (shouldBargeInRef.current?.(partial) ?? true)) {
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

            // LF-100278: uma tentativa pode morrer com o Azure a recusar o handshake do
            // websocket — fecho 1006 sem razão, zero SSML no socket, zero áudio. Perder o
            // turno por causa disso é desnecessário: na esmagadora maioria dos casos era um
            // token que o Azure já não aceitava, e uma tentativa nova com token novo passa.
            // `attemptNo` diz qual é a tentativa que vale, para que um callback atrasado da
            // anterior não liberte a fila por baixo da que a substituiu.
            let attemptNo = 0;

            const attempt = async ({ number, freshToken }) => {
                attemptNo = number;
                const gen = ++speakGenRef.current;
                const superseded = () => number !== attemptNo;
                const cancelled = () => gen !== speakGenRef.current;
                const releaseAttempt = () => {
                    if (!superseded()) release();
                };

                // O leitor e o sintetizador desta tentativa. Declarados AQUI, e não lá
                // dentro, porque o vigia tem de poder correr antes de eles existirem.
                let player = null;
                let synth = null;

                const dropPlayer = () => {
                    if (player !== null && playerRef.current === player) playerRef.current = null;
                };

                // O relógio de visemas, o `speaking` e a boca do avatar são GLOBAIS: só quem
                // ainda é a locução atual lhes pode mexer. Um callback atrasado de uma locução
                // já ultrapassada (cancelamento, barge-in) que os limpasse apagava a boca da
                // locução seguinte.
                const clearVisuals = () => {
                    if (cancelled()) return;
                    stopVisemeClock();
                    setSpeaking(false);
                    onVisemeRef.current?.(0, 0);
                };

                /**
                 * Uma avaria a sério. A política — o que se regista, o que se repete e o que
                 * se diz a quem está à espera — vive em speechFailure.js, fora do React, para
                 * poder ser testada sem browser: o GATILHO é remoto e não se provoca num teste,
                 * mas o COMPORTAMENTO perante ele é nosso.
                 */
                const giveUp = (stage, detail) => {
                    const plan = decideSpeechFailure({
                        stage,
                        attempt: number,
                        maxAttempts: MAX_SPEECH_ATTEMPTS,
                        superseded: superseded(),
                        cancelled: cancelled(),
                    });
                    if (plan.ignore) return;
                    stopWatchdog();
                    if (plan.report) reportSpeechFailure(stage, detail, plan.report);
                    // Um handshake recusado é, as mais das vezes, um token que o Azure já
                    // não aceita. Deitar fora o que está em cache é o que um reload da
                    // página fazia — e o reload, esse, curava isto de imediato.
                    if (plan.invalidateToken) tokenRef.current = null;
                    if (plan.clearPlayer && player !== null) {
                        // Largar os handlers ANTES de fechar. O `close()` do SDK reentra:
                        // `handleSourceBufferUpdateEnd()` → o MediaSource ainda está `open`
                        // (o `endOfStream()` do próprio SDK só vem ~100 ms depois) →
                        // `notifyPlayback()` → `onAudioStart`. Sem isto púnhamos
                        // `setSpeaking(true)` numa locução morta e a avatar ficava com ar de
                        // quem fala durante o intervalo da repetição.
                        player.onAudioStart = null;
                        player.onAudioEnd = null;
                        retireSpeaker(player);   // LF-1660
                        try {
                            player.pause();
                            player.close?.();
                        } catch {
                            /* já fechado, ou nunca chegou a tocar */
                        }
                        dropPlayer();
                    }
                    if (synth !== null) closeSynthLater(synth);
                    if (plan.retry) {
                        // Repetir no mesmo instante não ajuda (o Azure acabou de recusar) e
                        // encostaria 2N sockets numa resposta de N frases. A dispersão separa
                        // as frases umas das outras.
                        const espera = RETRY_DELAY_MS + Math.random() * RETRY_JITTER_MS;
                        setTimeout(() => {
                            if (number !== attemptNo || cancelled()) {
                                releaseAttempt();
                                return;
                            }
                            void attempt({ number: number + 1, freshToken: true });
                        }, espera);
                        return;
                    }
                    if (plan.surfaceError) setError("Não consegui ler esta resposta em voz alta.");
                    clearVisuals();
                    if (plan.release) releaseAttempt();
                };

                // Só a reprodução a COMEÇAR desarma isto, e é armado ANTES do pedido do
                // token — porque o caminho que pendura para sempre está justamente aí: o
                // `window.axios` não tem timeout, e um POST a /speech/token que nunca
                // resolvesse deixava o speakOne sem regressar, a fila presa e o `onIdle`
                // (que reabre o micro em mãos livres) a nunca disparar, sem vigia nenhum
                // armado. É também a rede para o caminho em que o SDK não chama callback
                // nenhum, porque o `receiveMessage` do SynthesisAdapterBase acaba num
                // `catch (e) { // TODO: What goes here? }`.
                let watchdog = null;
                const stopWatchdog = () => {
                    if (watchdog !== null) clearTimeout(watchdog);
                    watchdog = null;
                };
                watchdog = setTimeout(() => {
                    const el = player?.internalAudio;
                    giveUp(player === null ? "token nunca chegou" : "reprodução nunca começou", {
                        timeoutMs: SYNTHESIS_TIMEOUT_MS,
                        attempt: number,
                        // A forma da avaria, nunca o texto da locução.
                        readyState: el?.readyState ?? null,
                        networkState: el?.networkState ?? null,
                        mediaErrorCode: el?.error?.code ?? null,
                    });
                }, SYNTHESIS_TIMEOUT_MS);

                try {
                    const { sdk, cfg, voice, style, rate, pitch } = await makeConfig(freshToken);
                    if (cancelled()) {   // cancelled while the token was fetched
                        stopWatchdog();
                        releaseAttempt();
                        return;
                    }
                    if (watchdog === null) return;   // o vigia já desistiu desta tentativa
                    player = new sdk.SpeakerAudioDestination();
                    // LF-1660: o `onsourceopen` do SDK faz `mediaSource.duration = …`, que o
                    // Safari recusa (InvalidStateError por tratar) se o MediaSource já não
                    // estiver aberto. Num leitor ainda em uso só se deixa rasto: o áudio
                    // não vai começar e é o vigia que repete ou desiste. Ver speakerGuard.js.
                    guardSpeaker(player, (kind, detail) =>
                        reportSpeechFailure("leitor de áudio", { kind, attempt: number, ...detail }, "breadcrumb")
                    );
                    playerRef.current = player;
                    // Agora que as locuções se encadeiam, o sintetizador anterior pode ainda estar
                    // pendurado num callback que nunca chegou (websocket meio aberto): fecha-se antes
                    // de o substituir, senão fica um socket a mais por cada resposta lida.
                    closeSynthLater(synthRef.current);
                    synth = new sdk.SpeechSynthesizer(cfg, sdk.AudioConfig.fromSpeakerOutput(player));
                    synthRef.current = synth;

                    const startedAt = { t: null };
                    let lastId = -1;

                    // Sample the viseme list against real playback time, every frame.
                    const tick = () => {
                        // Self-terminating: without this a tick belonging to a finished utterance keeps
                        // rescheduling forever, holding visemeRafRef non-null, and the NEXT utterance
                        // then refuses to start its own clock.
                        if (cancelled()) {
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

                    const endUtterance = () => {
                        stopWatchdog();
                        dropPlayer();
                        clearVisuals();
                        // A libertação, essa, é sempre incondicional — salvo para uma tentativa já
                        // substituída por outra, que soltaria a fila por baixo da que a substituiu.
                        releaseAttempt();
                    };

                    player.onAudioStart = () => {
                        // Há reprodução: o websocket abriu e o áudio chegou. A partir daqui a
                        // locução tem os seus próprios caminhos de saída e o vigia sai da frente.
                        stopWatchdog();
                        startedAt.t = performance.now();
                        setSpeaking(true);
                        startVisemeClock();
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
                        retireSpeaker(player);   // LF-1660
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
                            if (cancelled() || superseded()) {
                                stopWatchdog();
                                releaseAttempt();   // no-op se já foi libertada; nunca deixa a fila presa
                                return;
                            }
                            if (result.reason !== sdk.ResultReason.SynthesizingAudioCompleted) {
                                giveUp("síntese recusada", {
                                    reason: result.reason ?? null,
                                    details: result.errorDetails || null,
                                });
                            }
                            // Caso normal: o áudio está a tocar, quem liberta é o onAudioEnd.
                        },
                        (err) => {
                            // Benign when we cancelled mid-handshake (barge-in, new turn): the socket
                            // was never ready, and surfacing it would put a red line under her face.
                            const benign = /websocket not ready|is closed|aborted/i.test(String(err));
                            closeSynthLater(synth);
                            if (benign || cancelled() || superseded()) {
                                failed();
                                return;
                            }
                            giveUp("erro de síntese", { error: String(err) });
                        }
                    );
                } catch (e) {
                    stopWatchdog();
                    reportSpeechFailure("configuração da voz", { error: e?.message || String(e) });
                    setError(e?.response?.data?.message || e?.message || "Voz indisponível.");
                    if (!cancelled()) setSpeaking(false);
                    releaseAttempt();
                }
            };

            await attempt({ number: 1, freshToken: false });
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
        // Devolve se ficou na fila: a voz híbrida (LF-1919) só espera pelo fim do que vai ser dito.
        if (!stripMarkdownForSpeech(text)) return false;
        queueRef.current.push(text);
        return true;
    }, []);

    /**
     * LF-1919 FAIL 1 (t34 23/11): write down what the person says during a realtime
     * session (MIDA_USER_TRANSCRIPTION=speech). The same pt-PT recogniser as the chain,
     * on the microphone stream the realtime session already holds (no second
     * getUserMedia, no second permission prompt). It only transcribes: nothing here
     * sends the text anywhere or interrupts her (the realtime session does both).
     * The token is renewed while the session lasts (it lives ~10 minutes; a long
     * conversation reconnects with a fresh one). Resolves to a stop function.
     *
     * @param {MediaStream} stream
     * @param {{ onPhrase: (text: string) => void, onError?: (failure: { code: string, message: string }) => void }} handlers
     * @returns {Promise<() => void>}
     */
    const transcribe = useCallback(async (stream, { onPhrase, onError, onStop } = {}) => {
        const { sdk, cfg } = await makeConfig();
        const recognizer = new sdk.SpeechRecognizer(cfg, sdk.AudioConfig.fromStreamInput(stream));
        let stopped = false;
        let failed = false;
        const fail = (code, message) => {
            if (stopped || failed) return;
            failed = true;
            onError?.({ code: String(code ?? ""), message: String(message ?? "") });
        };
        recognizer.recognized = (_s, e) => {
            if (stopped || e.result?.reason !== sdk.ResultReason.RecognizedSpeech) return;
            const text = (e.result.text || "").trim();
            if (text) onPhrase?.(text);
        };
        recognizer.canceled = (_s, e) => {
            if (e.reason === sdk.CancellationReason.Error) fail(e.errorCode ?? "speech_canceled", e.errorDetails);
        };
        const renew = setInterval(() => {
            getToken().then((t) => {
                if (!stopped) recognizer.authorizationToken = t.token;
            }).catch(() => {});
        }, 60 * 1000);
        const stop = () => {
            if (stopped) return;
            stopped = true;
            clearInterval(renew);
            try {
                recognizer.stopContinuousRecognitionAsync(() => recognizer.close(), () => recognizer.close());
            } catch {
                /* já fechado */
            }
        };
        // t43 LOW-2 on #1684: the stop is handed over BEFORE waiting for the start, so a
        // start callback that never fires (stalled websocket) still leaves a way to stop it.
        onStop?.(stop);
        // LF-101160: resolves once the recogniser is really listening (or failed), so the
        // realtime session can wait for it before the person is heard.
        await new Promise((resolve) => {
            recognizer.startContinuousRecognitionAsync(resolve, (err) => {
                fail("speech_start_failed", err);
                resolve();
            });
        });
        return stop;
    }, [makeConfig, getToken]);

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
        prewarm,
        transcribe,
    };
}
