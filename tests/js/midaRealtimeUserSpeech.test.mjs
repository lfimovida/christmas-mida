// LF-1919 FAIL 1 (t34 23/11): o que a pessoa diz, transcrito pelo Azure Speech pt-PT
// (MIDA_USER_TRANSCRIPTION=speech) em vez de um deployment de transcrição do Azure
// OpenAI que no DEV nunca existiu. O emparelhamento frase → turno é puro e é
// exercitado a sério; a ligação dos hooks é lida no código-fonte.
//
//   node --test tests/js/midaRealtimeUserSpeech.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import { createSpeechTranscriptMatcher, USER_SPEECH_GRACE_MS } from "../../resources/js/Components/Mida/realtimeVoice.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => readFileSync(join(root, p), "utf8");

function harness() {
    const out = [];
    const timers = new Map();
    let next = 1;
    const m = createSpeechTranscriptMatcher((id, stage, text) => out.push([id, stage, text ?? null]), {
        setTimer: (fn) => { const id = next++; timers.set(id, fn); return id; },
        clearTimer: (id) => timers.delete(id),
    });
    const fire = () => { const fns = [...timers.values()]; timers.clear(); fns.forEach((f) => f()); };
    return { m, out, timers, fire };
}

test("uma frase depois do commit preenche esse turno", () => {
    const { m, out, timers } = harness();
    m.speechStarted();
    m.committed("i1");
    m.phrase("Qual é o estado do processo LFS.11.204?");
    assert.deepEqual(out, [["i1", "completed", "Qual é o estado do processo LFS.11.204?"]]);
    assert.equal(timers.size, 0, "preenchido: o prazo de espera é cancelado");
});

test("uma frase que chega ANTES do commit espera por ele", () => {
    const { m, out } = harness();
    m.speechStarted();
    m.phrase("Bom dia");
    assert.deepEqual(out, []);
    m.committed("i1");
    assert.deepEqual(out, [["i1", "completed", "Bom dia"]]);
});

test("um turno que o Azure partiu em duas frases fica inteiro", () => {
    const { m, out } = harness();
    m.speechStarted();
    m.committed("i1");
    m.phrase("Quero ver o processo.");
    m.phrase("O do Sr. Silva.");
    assert.deepEqual(out.at(-1), ["i1", "completed", "Quero ver o processo. O do Sr. Silva."]);
});

test("a frase do turno seguinte não se cola ao anterior", () => {
    const { m, out } = harness();
    m.speechStarted();
    m.committed("i1");
    m.phrase("Primeira pergunta");
    m.speechStarted();
    m.phrase("Segunda pergunta");
    m.committed("i2");
    assert.deepEqual(out, [["i1", "completed", "Primeira pergunta"], ["i2", "completed", "Segunda pergunta"]]);
});

test("dois turnos à espera: as frases vão por ordem", () => {
    const { m, out } = harness();
    m.speechStarted();
    m.committed("i1");
    m.speechStarted();
    m.committed("i2");
    m.phrase("um");
    m.phrase("dois");
    assert.deepEqual(out, [["i1", "completed", "um"], ["i2", "completed", "dois"]]);
});

test("sem palavras no prazo, o turno diz que não foi transcrito (e uma frase tardia não vai para o anterior)", () => {
    const { m, out, fire } = harness();
    assert.ok(USER_SPEECH_GRACE_MS >= 3000, "o Azure fecha uma frase ~0,5-1,5 s depois do silêncio");
    m.speechStarted();
    m.committed("i1");
    m.phrase("olá");
    m.speechStarted();
    m.committed("i2");
    fire();
    assert.deepEqual(out.at(-1), ["i2", "failed", null]);
    m.phrase("tarde demais");
    assert.equal(out.length, 2, "nem preenche i1 nem ressuscita i2");
    m.speechStarted();
    m.committed("i3");
    m.phrase("terceira");
    assert.deepEqual(out.at(-1), ["i3", "completed", "terceira"], "a sobra tardia foi deitada fora");
});

test("o reconhecedor caiu: os turnos à espera dizem-no logo", () => {
    const { m, out, timers } = harness();
    m.speechStarted();
    m.committed("i1");
    m.fail();
    assert.deepEqual(out, [["i1", "failed", null]]);
    assert.equal(timers.size, 0);
});

test("frases vazias não contam; reset limpa os prazos", () => {
    const { m, out, timers } = harness();
    m.committed("i1");
    m.phrase("   ");
    assert.deepEqual(out, []);
    m.reset();
    assert.equal(timers.size, 0);
});

test("o servidor diz quem transcreve; speech não pede transcrição ao Azure OpenAI", () => {
    const php = read("app/Services/Mida/MidaRealtimeSession.php");
    assert.match(php, /'user_transcription' => self::userTranscription\(\)/);
    assert.match(php, /\$transcription = self::realtimeTranscriptionModel\(\);/);
    assert.match(read("config/services.php"), /'user_transcription' => EnvDefault::get\('MIDA_USER_TRANSCRIPTION', ''\)/);
});

test("o hook liga o reconhecedor do Azure ao microfone da sessão e o desliga ao fechar", () => {
    const hook = read("resources/js/Components/Mida/useMidaRealtimeVoice.js");
    assert.match(hook, /data\.user_transcription === "speech"/);
    assert.match(hook, /speakerRef\.current\.transcribe\(mic, \{ onPhrase: \(text\) => session\.matcher\?\.phrase\(text\)/, "o mesmo stream: nenhum segundo getUserMedia");
    assert.match(hook, /session\.matcher\?\.committed\(id\)/);
    assert.match(hook, /onSpeechStarted: \(\) => \{\s*session\.matcher\?\.speechStarted\(\);/);
    assert.match(hook, /session\.stopTranscriber\?\.\(\);/, "fechar a sessão pára o reconhecedor");
    assert.match(hook, /reportTranscriptionFailure\(failure\)/, "a falha do Azure Speech segue o mesmo caminho (consola + log, uma vez)");
    const azure = read("resources/js/Components/Mida/useMidaAzureVoice.js");
    assert.match(azure, /const transcribe = useCallback\(async \(stream/);
    assert.match(azure, /sdk\.AudioConfig\.fromStreamInput\(stream\)/);
    assert.match(azure, /recognizer\.authorizationToken = t\.token/, "uma conversa longa renova o token");
    assert.match(azure, /\n\s+transcribe,\n\s+\};\n\}/);
    // O widget já passa a voz do Azure sempre que há chave de Speech (speaker).
    assert.match(read("resources/js/Components/Mida/MidaWidget.jsx"), /speaker: speech \? azureVoice : null/);
});
