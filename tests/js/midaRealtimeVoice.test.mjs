// LF-1919 — a voz da Mida pelo gpt-realtime (MIDA_VOICE_ENGINE=realtime).
//
// Não há harness de DOM/WebRTC neste repositório: a metade pura (que evento quer
// dizer o quê, quando um turno com ferramentas pode continuar, o que o barge-in
// envia, como o volume vira boca) vive em realtimeVoice.js e é exercitada a sério;
// a ligação do hook e do widget é lida no código-fonte.
//
//   node --test tests/js/midaRealtimeVoice.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import {
    userTurnMessage,
    USER_PENDING_TEXT,
    USER_UNTRANSCRIBED_TEXT,
    USER_FAILED_TEXT,
    amplitudeToViseme,
    bargeInEvents,
    createRealtimeDispatcher,
    createToolTurn,
    DATA_CHANNEL,
    functionCallOutputEvent,
    rmsFromTimeDomain,
    SESSION_URL,
    DEFAULT_LIPSYNC,
    lipsyncThresholds,
    MANUAL_TURN_EVENTS,
    timeoutMs,
    wantsSpeechFallback,
    REPORT_URL,
    USAGE_URL,
    usagePayload,
    transcriptionUsagePayload,
    TOOL_URL,
    REALTIME_ERROR_MESSAGE,
} from "../../resources/js/Components/Mida/realtimeVoice.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => readFileSync(join(root, p), "utf8");

test("o volume vira um viseme que a avatar já conhece, e o silêncio fecha a boca", () => {
    assert.equal(amplitudeToViseme(0), 0);
    assert.equal(amplitudeToViseme(DEFAULT_LIPSYNC.silence / 2), 0);
    assert.equal(amplitudeToViseme(NaN), 0);
    assert.equal(amplitudeToViseme(undefined), 0);
    const ladder = [0.02, 0.05, 0.1, 0.3].map((l) => amplitudeToViseme(l));
    assert.deepEqual(ladder, [21, 4, 1, 2], "de quase fechada a bem aberta");
    // Todos são ids de viseme do Azure (0..21), o que o MidaModel.applyViseme espera.
    for (const id of ladder) assert.ok(Number.isInteger(id) && id >= 0 && id <= 21);
});

test("RMS de uma trama do AnalyserNode: silêncio é 0, onda cheia é ~1", () => {
    assert.equal(rmsFromTimeDomain(new Uint8Array(512).fill(128)), 0);
    assert.equal(rmsFromTimeDomain(new Uint8Array(0)), 0);
    assert.equal(rmsFromTimeDomain(null), 0);
    const square = Uint8Array.from({ length: 512 }, (_, i) => (i % 2 ? 0 : 255));
    assert.ok(rmsFromTimeDomain(square) > 0.98);
});

test("o resultado de uma ferramenta volta ao modelo como function_call_output", () => {
    assert.deepEqual(functionCallOutputEvent("call_1", '{"ok":true}'), {
        type: "conversation.item.create",
        item: { type: "function_call_output", call_id: "call_1", output: '{"ok":true}' },
    });
    assert.equal(functionCallOutputEvent("c", undefined).item.output, "");
});

test("várias chamadas numa resposta: um só response.create, depois de todas e da resposta acabar", () => {
    const sent = [];
    const turn = createToolTurn((e) => sent.push(e.type));
    turn.responseStarted();
    turn.callStarted();
    turn.callStarted();
    turn.callFinished("a", "1");
    assert.deepEqual(sent, ["conversation.item.create"], "a resposta ainda corre e falta uma chamada");
    turn.responseDone();
    assert.deepEqual(sent, ["conversation.item.create"], "ainda falta a segunda chamada");
    turn.callFinished("b", "2");
    assert.deepEqual(sent, ["conversation.item.create", "conversation.item.create", "response.create"]);
    // Uma resposta sem ferramentas não pede outra resposta.
    turn.responseStarted();
    turn.responseDone();
    assert.equal(sent.filter((t) => t === "response.create").length, 1);
});

test("uma ferramenta que volta depois do response.done também continua o turno", () => {
    const sent = [];
    const turn = createToolTurn((e) => sent.push(e.type));
    turn.responseStarted();
    turn.callStarted();
    turn.responseDone();
    assert.deepEqual(sent, []);
    turn.callFinished("a", "{}");
    assert.deepEqual(sent, ["conversation.item.create", "response.create"]);
    turn.reset();
    assert.equal(turn.pending, 0);
    assert.equal(turn.responseActive, false);
});

test("barge-in: cancela a resposta e limpa o áudio em fila, só o que faz sentido", () => {
    assert.deepEqual(bargeInEvents({ responseActive: true, speaking: true }).map((e) => e.type), ["response.cancel", "output_audio_buffer.clear"]);
    assert.deepEqual(bargeInEvents({ responseActive: false, speaking: true }).map((e) => e.type), ["output_audio_buffer.clear"]);
    assert.deepEqual(bargeInEvents({ responseActive: false, speaking: false }), [], "nada a cancelar, nada enviado");
});

test("o despacho dos eventos do realtime chama o handler certo", () => {
    const got = [];
    const h = new Proxy({}, { get: (_t, name) => (...args) => got.push([name, ...args]) });
    const dispatch = createRealtimeDispatcher(h);
    dispatch({ type: "response.created", response: { id: "r1" } });
    dispatch({ type: "response.output_audio_transcript.delta", response_id: "r1", delta: "Olá" });
    dispatch({ type: "response.output_audio_transcript.done", response_id: "r1", transcript: "Olá, Francisco." });
    dispatch({ type: "conversation.item.input_audio_transcription.completed", item_id: "i1", transcript: " Quantos processos tenho? " });
    dispatch({ type: "input_audio_buffer.speech_started" });
    dispatch({ type: "output_audio_buffer.started" });
    dispatch({ type: "output_audio_buffer.stopped" });
    dispatch({ type: "response.function_call_arguments.done", call_id: "c1", name: "list_processes", arguments: '{"a":1}' });
    dispatch({ type: "response.done", response: { id: "r1" } });
    dispatch({ type: "error", error: { code: "response_cancel_not_active", message: "Cancellation failed: no active response found" } });
    dispatch({ type: "error", error: { code: "invalid_value", message: "Audio content of 5550ms is already shorter than 5820ms" } });
    dispatch({ type: "error", error: { message: "Falhou" } });
    dispatch({ type: "rate_limits.updated" });
    dispatch(null);
    assert.deepEqual(got, [
        ["onResponseCreated", "r1"],
        ["onAssistantDelta", "r1", "Olá"],
        ["onAssistantDone", "r1", "Olá, Francisco."],
        ["onUserTranscript", "i1", "Quantos processos tenho?", null],
        ["onSpeechStarted"],
        ["onAudioStarted"],
        ["onAudioStopped"],
        ["onFunctionCall", { callId: "c1", name: "list_processes", arguments: '{"a":1}' }],
        ["onResponseDone", "r1", null],
        ["onError", REALTIME_ERROR_MESSAGE, "Falhou"],
    ]);
});

test("o hook liga-se ao Azure como a documentação GA manda, e nunca vê a chave do recurso", () => {
    const src = read("resources/js/Components/Mida/useMidaRealtimeVoice.js");
    assert.equal(DATA_CHANNEL, "oai-events");
    assert.equal(SESSION_URL, "/web-api/mida/realtime/session");
    assert.equal(TOOL_URL, "/web-api/mida/realtime/tool");
    assert.match(src, /pc\.createDataChannel\(DATA_CHANNEL\)/);
    assert.match(src, /getUserMedia\(/);
    assert.match(src, /new RTCPeerConnection\(/);
    assert.match(src, /fetch\(data\.calls_url,[\s\S]*?Authorization: `Bearer \$\{data\.client_secret\}`[\s\S]*?"Content-Type": "application\/sdp"/);
    assert.match(src, /setRemoteDescription\(\{ type: "answer"/);
    assert.doesNotMatch(src, /api-key|api_key/i, "o browser nunca manda nem lê a chave do recurso");
    // As ferramentas correm no servidor, com o call_id de volta ao modelo.
    // LF-1953 part 3: the same fields, plus the person's conversation when there is one.
    assert.match(src, /const body = \{ name, arguments: args, call_id: callId, session_id: session\.id \};/);
    assert.match(src, /window\.axios\.post\(apiUrl\(TOOL_URL\), body, \{ timeout: session\.toolTimeoutMs \}\)/);
    assert.match(src, /session\.turn\.callFinished\(callId, output\)/);
    // Barge-in.
    assert.match(src, /onSpeechStarted: \(\) => \{[\s\S]*?cancelSpeech\(\)/);
    assert.match(src, /bargeInEvents\(/);
    // A boca segue o volume da voz dela.
    assert.match(src, /createAnalyser\(\)/);
    assert.match(src, /amplitudeToViseme\(rmsFromTimeDomain\(frame\), session\.lipsync\)/);
    // A limpeza fecha micro, peer, canal e o grafo de áudio, e corre ao desmontar.
    assert.match(src, /session\.mic\?\.getTracks\(\)\.forEach\(\(track\) => track\.stop\(\)\)/);
    assert.match(src, /session\.pc\?\.close\(\)/);
    assert.match(src, /session\.channel\?\.close\(\)/);
    assert.match(src, /session\.ctx\?\.close/);
    assert.match(src, /useEffect\(\(\) => \(\) => closeSession\(\), \[closeSession\]\)/);
    // Nunca reencaminha a fala para o chat (responderia duas vezes).
    const code = src.replace(/^\s*\/\/.*$/gm, "").replace(/\/\*[\s\S]*?\*\//g, "");
    assert.doesNotMatch(code, /onTranscript\b/);
});

test("o hook expõe a mesma superfície que o useMidaAzureVoice", () => {
    const keys = (src) => {
        const block = src.slice(src.lastIndexOf("return {"));
        return [...block.matchAll(/^\s+(\w+)[,:]/gm)].map((m) => m[1]).sort();
    };
    const azure = keys(read("resources/js/Components/Mida/useMidaAzureVoice.js"));
    const realtime = keys(read("resources/js/Components/Mida/useMidaRealtimeVoice.js"));
    // LF-1919 option 1: speakerIdle is the realtime hook's only extra (the Azure voice's idle, in hybrid).
    // LF-1919 FAIL 1: transcribe is the Azure voice's only extra (it writes the person's turns for the realtime hook).
    assert.deepEqual(realtime.filter((k) => k !== "speakerIdle"), azure.filter((k) => k !== "transcribe"));
    assert.ok(azure.includes("transcribe"));
    assert.ok(realtime.includes("speakerIdle"));
});

test("o widget escolhe o realtime só com a prop midaRealtime, e larga-o como os outros", () => {
    const mount = read("resources/js/Components/Mida/MidaMount.jsx");
    assert.match(mount, /const realtime = useLivePageFlag\("midaRealtime"\);/);
    assert.match(mount, /realtime=\{realtime\}/);

    const widget = read("resources/js/Components/Mida/MidaWidget.jsx");
    assert.match(widget, /realtime = false,/, "desligado por omissão");
    assert.match(widget, /const voiceTier = !voice \? NO_VOICE : realtime && !realtimeFallen \? realtimeVoice : speech \? azureVoice : browserVoice;/);
    assert.match(widget, /realtimeVoiceRef\.current\?\.stopListening\?\.\(\);/);
    assert.match(widget, /`\$\{enabled\}\|\$\{voice\}\|\$\{speech\}\|\$\{realtime\}`/);

    const props = read("app/Http/Middleware/HandleInertiaRequests.php");
    assert.match(props, /'midaRealtime' => \$midaVoice && \\App\\Services\\Mida\\MidaRealtimeSession::enabled\(\)/);
});

// ── MIDA_REALTIME_* chega ao browser só pela resposta da sessão ─────────────

test("limiares de lip-sync vindos do servidor: só quatro números crescentes", () => {
    const t = lipsyncThresholds({ silence: 0.01, low: 0.02, mid: 0.05, high: 0.3 });
    assert.deepEqual({ ...t }, { silence: 0.01, low: 0.02, mid: 0.05, high: 0.3 });
    assert.deepEqual([0.005, 0.015, 0.03, 0.2, 0.5].map((l) => amplitudeToViseme(l, t)), [0, 21, 4, 1, 2]);
    assert.equal(lipsyncThresholds({ silence: 0.1, low: 0.05, mid: 0.2, high: 0.3 }), DEFAULT_LIPSYNC, "fora de ordem → omissão");
    assert.equal(lipsyncThresholds({ silence: "x" }), DEFAULT_LIPSYNC);
    assert.equal(lipsyncThresholds(null), DEFAULT_LIPSYNC);
});

test("timeouts vindos do servidor, com a omissão quando não servem", () => {
    assert.equal(timeoutMs(30000, 60000), 30000);
    assert.equal(timeoutMs("8000", 15000), 8000);
    assert.equal(timeoutMs(0, 15000), 15000);
    assert.equal(timeoutMs(undefined, 15000), 15000);
    assert.equal(timeoutMs("abc", 15000), 15000);
});

test("turnos manuais (turn_detection none): o botão envia commit + response.create", () => {
    assert.deepEqual(MANUAL_TURN_EVENTS.map((e) => e.type), ["input_audio_buffer.commit", "response.create"]);
});

test("fallback: só quando o servidor diz speech", () => {
    assert.equal(wantsSpeechFallback({ fallback: "speech" }), true);
    assert.equal(wantsSpeechFallback({ fallback: "SPEECH" }), true);
    assert.equal(wantsSpeechFallback({ fallback: "none" }), false);
    assert.equal(wantsSpeechFallback({}), false);
    assert.equal(wantsSpeechFallback(null), false, "sem resposta nenhuma não há fallback configurado");
});

test("o hook usa o que a sessão manda e cai para a voz de hoje quando a sessão ou o WebRTC falham", () => {
    const src = read("resources/js/Components/Mida/useMidaRealtimeVoice.js");
    assert.match(src, /session\.lipsync = lipsyncThresholds\(data\.lipsync\)/);
    assert.match(src, /session\.toolTimeoutMs = timeoutMs\(data\.tool_timeout_ms, 60000\)/);
    assert.match(src, /\{ timeout: session\.toolTimeoutMs \}/);
    assert.match(src, /session\.manual = data\.turn_detection === "none"/);
    assert.match(src, /setTimeout\(\(\) => abort\.abort\(\), timeoutMs\(data\.connect_timeout_ms, 15000\)\)/);
    assert.match(src, /amplitudeToViseme\(rmsFromTimeDomain\(frame\), session\.lipsync\)/);
    // Mint falhado: o 503 diz qual o fallback.
    assert.match(src, /if \(fallBack\(e\?\.response\?\.data \?\? null, "mint"\)\) return;/);
    // WebRTC falhado: SDP recusado/expirado, ou ligação que nunca chegou a «connected».
    assert.match(src, /if \(negotiating && fallBack\(data, "webrtc"\)\) return;/);
    assert.match(src, /if \(!session\.connected && fallBack\(data, "webrtc"\)\) return;/);
    assert.match(src, /const fallBack = \(body, reason\) => \{\s*if \(stale\(\) \|\| !wantsSpeechFallback\(body\)\) return false;/);
    assert.match(src, /onFallbackRef\.current\?\.\(reason\)/);
    // Turnos manuais.
    assert.match(src, /MANUAL_TURN_EVENTS\.forEach\(\(event\) => send\(session, event\)\)/);

    const widget = read("resources/js/Components/Mida/MidaWidget.jsx");
    assert.match(widget, /onFallback: \(\) => \{\s*if \(!speech\) return;\s*fallbackStartRef\.current = true;\s*setRealtimeFallen\(true\);/,
        "só cai para a voz de hoje onde ela existe");
    assert.match(widget, /voiceRef\.current\?\.startListening\?\.\(\);\s*\}, \[realtimeFallen\]\);/, "e continua a ouvir");
    assert.match(widget, /setRealtimeFallen\(false\);/, "novas capacidades dão nova oportunidade ao realtime");
});

test("o servidor manda o fallback no 503 e os valores não secretos na sessão", () => {
    const controller = read("app/Http/Controllers/MidaController.php");
    assert.match(controller, /'fallback' => MidaRealtimeSession::fallback\(\),\s*\], 503\);/);
    assert.match(controller, /\] \+ MidaRealtimeSession::clientConfig\(\)\);/);
});

// ── Uso comunicado pelo browser e o disjuntor ───────────────────────────────

test("o uso de cada response.done vai para o servidor, só os detalhes de tokens", () => {
    assert.equal(USAGE_URL, "/web-api/mida/realtime/usage");
    assert.equal(REPORT_URL, "/web-api/mida/realtime/report");
    const usage = {
        total_tokens: 900, input_tokens: 400, output_tokens: 500,
        input_token_details: { text_tokens: 100, audio_tokens: 300, cached_tokens_details: { text_tokens: 50, audio_tokens: 0 } },
        output_token_details: { text_tokens: 20, audio_tokens: 480 },
    };
    assert.deepEqual(usagePayload(usage), {
        usage: { input_token_details: usage.input_token_details, output_token_details: usage.output_token_details },
    }, "os totais não viajam: o servidor recalcula-os das partes");
    assert.deepEqual(usagePayload({ output_token_details: { audio_tokens: 5 } }), {
        usage: { input_token_details: {}, output_token_details: { audio_tokens: 5 } },
    });
    assert.equal(usagePayload(null), null);
    assert.equal(usagePayload({ total_tokens: 3 }), null, "sem detalhes não há nada a gravar");
    assert.equal(usagePayload("x"), null);

    // O despacho entrega o usage do response.done ao handler.
    const got = [];
    createRealtimeDispatcher({ onResponseDone: (...a) => got.push(a) })({ type: "response.done", response: { id: "r9", usage } });
    assert.deepEqual(got, [["r9", usage]]);

    const src = read("resources/js/Components/Mida/useMidaRealtimeVoice.js");
    assert.match(src, /onResponseDone: \(_id, usage\) => \{\s*session\.turn\.responseDone\(\);[\s\S]*?const body = usagePayload\(usage\);\s*if \(body\) window\.axios\.post\(apiUrl\(USAGE_URL\), body,[^)]*\)\.catch\(\(\) => \{\}\);/);
});

test("WebRTC que nunca liga é comunicado ao disjuntor uma vez, e depois cai para a voz de hoje", () => {
    const src = read("resources/js/Components/Mida/useMidaRealtimeVoice.js");
    assert.match(src, /window\.axios\.post\(apiUrl\(REPORT_URL\), \{ kind: "webrtc_failed" \}/);
    assert.match(src, /if \(failureSent\) return;\s*failureSent = true;/, "uma só vez por tentativa");
    // Comunicado ANTES do fallback, nos dois caminhos de falha do WebRTC.
    assert.match(src, /if \(negotiating && !stale\(\)\) reportWebrtcFailure\(\);\s*if \(negotiating && fallBack\(data, "webrtc"\)\) return;/);
    assert.match(src, /if \(!session\.connected\) reportWebrtcFailure\(\);\s*if \(!session\.connected && fallBack\(data, "webrtc"\)\) return;/);
    // Disjuntor aberto: o servidor responde 503 + fallback, que o hook já trata como mint falhado.
    assert.equal(wantsSpeechFallback({ message: "A voz em tempo real não está disponível de momento.", fallback: "speech" }), true);
    assert.match(src, /if \(fallBack\(e\?\.response\?\.data \?\? null, "mint"\)\) return;/);

    const controller = read("app/Http/Controllers/MidaController.php");
    assert.match(controller, /if \(! \$breaker->allowsAttempt\(\)\) \{\s*return \$unavailable\(\);/);
});

test("LF-1919: um erro do serviço chega à pessoa em português; o texto do serviço só vai para a consola", () => {
    assert.match(REALTIME_ERROR_MESSAGE, /^A voz em tempo real/);
    const hook = readFileSync(join(root, "resources/js/Components/Mida/useMidaRealtimeVoice.js"), "utf8");
    const onError = hook.slice(hook.indexOf("onError: (message, detail)"), hook.indexOf("onError: (message, detail)") + 200);
    assert.ok(onError.includes("setError(message)"), "o ecrã mostra a frase");
    assert.ok(onError.includes("console.warn") && !onError.includes("setError(detail)"), "o texto bruto fica na consola");
    const got = [];
    createRealtimeDispatcher({ onError: (...a) => got.push(a) })({ type: "error", error: { message: "Audio content of 1ms is ALREADY SHORTER THAN 2ms" } });
    assert.deepEqual(got, [], "o corte depois do fim do áudio não é erro para a pessoa");
});

// LF-1919 (André on DEV 20/11): his spoken turns never appeared in the chat.
// The widget's own update rule (MidaWidget onRealtimeMessage), applied to the
// events in the order Azure sends them: commit → her answer starts → transcript.
const applyToChat = (messages, { id, role, content }) => (messages.some((x) => x.id === id)
    ? messages.map((x) => (x.id === id ? { ...x, content } : x))
    : [...messages, { id, role, content }]);

test("a fala da pessoa aparece no chat, do lado dela e ANTES da resposta da Mida", () => {
    let chat = [];
    const h = {
        onUserCommitted: (id) => { chat = applyToChat(chat, userTurnMessage(id, "committed", { transcription: true })); },
        onAssistantDelta: (id, d) => { chat = applyToChat(chat, { id: `rt-${id}`, role: "assistant", content: d }); },
        onUserTranscript: (id, t) => { chat = applyToChat(chat, userTurnMessage(id, "completed", { text: t })); },
        onUserTranscriptFailed: (id) => { chat = applyToChat(chat, userTurnMessage(id, "failed")); },
    };
    const dispatch = createRealtimeDispatcher(h);
    dispatch({ type: "input_audio_buffer.committed", item_id: "i1" });
    dispatch({ type: "response.output_audio_transcript.delta", response_id: "r1", delta: "Olá" });
    dispatch({ type: "conversation.item.input_audio_transcription.completed", item_id: "i1", transcript: " Olá Mida " });
    dispatch({ type: "input_audio_buffer.committed", item_id: "i2" });
    dispatch({ type: "conversation.item.input_audio_transcription.failed", item_id: "i2", error: { message: "x" } });
    assert.deepEqual(chat, [
        { id: "rt-u-i1", role: "user", content: "Olá Mida" },
        { id: "rt-r1", role: "assistant", content: "Olá" },
        { id: "rt-u-i2", role: "user", content: USER_FAILED_TEXT },
    ]);
});

test("as três fases da bolha da pessoa, e sem transcrição não fica à espera para sempre", () => {
    assert.deepEqual(userTurnMessage("a", "committed"), { id: "rt-u-a", role: "user", content: USER_PENDING_TEXT, done: false });
    assert.deepEqual(userTurnMessage("a", "committed", { transcription: false }), { id: "rt-u-a", role: "user", content: USER_UNTRANSCRIBED_TEXT, done: true });
    assert.equal(userTurnMessage("a", "completed", { text: "  Quantos processos?  " }).content, "Quantos processos?");
    assert.equal(userTurnMessage("a", "completed", { text: "   " }).content, USER_FAILED_TEXT);
    assert.equal(userTurnMessage("a", "failed").content, USER_FAILED_TEXT);
});

test("o hook lê a flag de transcrição da sessão e abre a bolha no commit", () => {
    const hook = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../resources/js/Components/Mida/useMidaRealtimeVoice.js"), "utf8");
    assert.match(hook, /session\.transcription = data\.transcription !== false;/);
    assert.match(hook, /onUserCommitted: \(id\) => \{\s*onMessageRef\.current\?\.\(\{ \.\.\.userTurnMessage\(id, "committed", \{ transcription: session\.transcription \}\), sessionId: session\.id \}\);/);
    assert.match(hook, /onUserTranscriptFailed:/);
});

// Francisco 23/11 (#1580): o custo da transcrição nunca era contado.
test("a transcrição do que a pessoa disse reporta o seu próprio uso", () => {
    const tokens = { type: "tokens", input_tokens: 120, output_tokens: 14, input_token_details: { text_tokens: 0, audio_tokens: 120 } };
    assert.deepEqual(transcriptionUsagePayload(tokens), {
        kind: "transcription",
        usage: { input_token_details: { text_tokens: 0, audio_tokens: 120 }, output_token_details: { text_tokens: 14 } },
    });
    assert.deepEqual(transcriptionUsagePayload({ type: "tokens", input_tokens: 80, output_tokens: 9 }), {
        kind: "transcription",
        usage: { input_token_details: { audio_tokens: 80 }, output_token_details: { text_tokens: 9 } },
    }, "sem detalhe, a entrada é áudio");
    assert.equal(transcriptionUsagePayload({ type: "duration", seconds: 3.2 }), null);
    assert.equal(transcriptionUsagePayload(null), null);
    assert.equal(transcriptionUsagePayload({ type: "tokens" }), null);

    const got = [];
    createRealtimeDispatcher({ onUserTranscript: (...a) => got.push(a) })({
        type: "conversation.item.input_audio_transcription.completed", item_id: "i7", transcript: " Olá ", usage: tokens,
    });
    assert.deepEqual(got, [["i7", "Olá", tokens]]);

    const src = read("resources/js/Components/Mida/useMidaRealtimeVoice.js");
    assert.match(src, /onUserTranscript: \(id, text, usage\) => \{[\s\S]*?const body = transcriptionUsagePayload\(usage\);\s*if \(body\) window\.axios\.post\(apiUrl\(USAGE_URL\), body,/);
});


// t34 23/11 (DEV FAIL 1): a transcrição falhava e o widget deitava fora o porquê
// (era um deployment em falta no recurso). O código e a mensagem do Azure seguem
// agora para quem trata a falha — nunca o áudio nem palavras da pessoa.
test("a falha de transcrição traz o código e a mensagem do Azure", () => {
    const seen = [];
    const dispatch = createRealtimeDispatcher({ onUserTranscriptFailed: (id, failure) => seen.push([id, failure]) });
    dispatch({ type: "conversation.item.input_audio_transcription.failed", item_id: "i9", error: { type: "invalid_request_error", code: "DeploymentNotFound", message: "The API deployment for this resource does not exist." } });
    dispatch({ type: "conversation.item.input_audio_transcription.failed", item_id: "i10" });
    assert.deepEqual(seen, [
        ["i9", { code: "DeploymentNotFound", message: "The API deployment for this resource does not exist." }],
        ["i10", { code: null, message: null }],
    ]);
    const hook = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../resources/js/Components/Mida/useMidaRealtimeVoice.js"), "utf8");
    assert.match(hook, /onUserTranscriptFailed: \(id, failure\) => \{[\s\S]*?reportTranscriptionFailure\(failure\);/);
    assert.match(hook, /console\.warn\("\[Mida voz\] transcrição falhou"/);
    assert.match(hook, /kind: "transcription_failed", code, message/);
    assert.match(hook, /if \(session\.transcriptionReported\) return;/, "uma vez por sessão, não uma por frase");
});

// t34 23/11: na voz híbrida a primeira frase esperava pelo token e pelo SDK do Azure.
test("a voz híbrida aquece o Azure ao abrir a sessão, e o token em curso é partilhado", () => {
    const here = dirname(fileURLToPath(import.meta.url));
    const hook = readFileSync(join(here, "../../resources/js/Components/Mida/useMidaRealtimeVoice.js"), "utf8");
    const azure = readFileSync(join(here, "../../resources/js/Components/Mida/useMidaAzureVoice.js"), "utf8");
    assert.match(hook, /if \(session\.speech === "azure"\) speakerRef\.current\?\.prewarm\?\.\(\);/);
    assert.match(azure, /const prewarm = useCallback\(\(\) => \{\s*makeConfig\(false\)\.catch\(\(\) => \{\}\);/);
    assert.match(azure, /\n\s+prewarm,\n(\s+transcribe,\n)?\s+\};\n\}/, "o hook expõe prewarm");
    assert.match(azure, /if \(!force && tokenInflightRef\.current\) return tokenInflightRef\.current;/, "o aquecimento e a 1.ª frase partilham o pedido");
    assert.match(azure, /if \(gen === tokenGenRef\.current\) tokenRef\.current = fresh;/, "um pedido anterior a uma mudança de voz não volta a pôr a voz antiga");
    assert.match(azure, /tokenInflightRef\.current = null;[^\n]*\n\s+tokenGenRef\.current \+= 1;/);
});
