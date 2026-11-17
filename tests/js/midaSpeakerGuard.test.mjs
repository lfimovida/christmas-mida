// LF-1660 — «InvalidStateError: The object is in an invalid state.» (Safari, GlitchTip 852).
//
// O handler `onsourceopen` do SpeakerAudioDestination do Azure Speech SDK faz
// `mediaSource.duration = …`; o Safari recusa esse setter com InvalidStateError
// quando o MediaSource já não está `open`, e como corre numa tarefa do browser a
// exceção chega ao window.onerror. Este teste usa a classe REAL do SDK (1.51) com
// um MediaSource falso que se porta como o do Safari, e verifica:
//   1. a reprodução — sem guarda, o handler do SDK rebenta exatamente assim;
//   2. com guarda, um leitor descartado ignora o `sourceopen` atrasado;
//   3. com guarda, um leitor em uso com o MediaSource fechado não rebenta e avisa;
//   4. o caminho normal (MediaSource aberto) continua a criar o SourceBuffer.
//
//   node --test tests/js/midaSpeakerGuard.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { createRequire } from "node:module";
import { dirname, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..", "..");
const require = createRequire(import.meta.url);
const sdk = require("microsoft-cognitiveservices-speech-sdk");
const { guardSpeaker, retireSpeaker } = await import(
    pathToFileURL(resolve(root, "resources/js/Components/Mida/speakerGuard.js")).href
);

// ── Browser mínimo, ao jeito do Safari ─────────────────────────────────────────
class InvalidStateError extends Error {
    constructor() {
        super("The object is in an invalid state.");
        this.name = "InvalidStateError";
        this.code = 11;
    }
}
class FakeSourceBuffer {
    updating = false;
    appendBuffer() {}
}
class FakeMediaSource {
    static instances = [];
    static isTypeSupported = () => true;
    readyState = "closed";
    onsourceopen = null;
    sourceBuffers = [];
    #duration = NaN;
    constructor() {
        FakeMediaSource.instances.push(this);
    }
    get duration() {
        return this.#duration;
    }
    set duration(v) {
        // MSE §duration: se readyState não for "open" → InvalidStateError.
        if (this.readyState !== "open") throw new InvalidStateError();
        this.#duration = v;
    }
    addSourceBuffer() {
        if (this.readyState !== "open") throw new InvalidStateError();
        const sb = new FakeSourceBuffer();
        this.sourceBuffers.push(sb);
        return sb;
    }
    endOfStream() {}
}
class FakeAudio {
    paused = true;
    src = "";
    load() {}
    pause() {
        this.paused = true;
    }
    play() {
        this.paused = false;
        return Promise.resolve();
    }
}
globalThis.AudioContext = class {};
globalThis.MediaSource = FakeMediaSource;
globalThis.Audio = FakeAudio;
globalThis.window = globalThis;
URL.createObjectURL = () => "blob:fake";

// O formato que o sintetizador entrega ao leitor é o AudioOutputFormatImpl interno
// (MP3 por omissão para o altifalante), não a classe pública AudioStreamFormat.
const { AudioOutputFormatImpl } = require(
    "microsoft-cognitiveservices-speech-sdk/distrib/lib/src/sdk/Audio/AudioOutputFormat.js"
);
const mp3 = AudioOutputFormatImpl.fromSpeechSynthesisOutputFormat(
    sdk.SpeechSynthesisOutputFormat.Audio16Khz32KBitRateMonoMp3
);

/** Cria um leitor real e deixa o SDK montar o MediaSource, como faz o sintetizador. */
const makePlayer = (guard, onProblem) => {
    const player = new sdk.SpeakerAudioDestination();
    if (guard) guardSpeaker(player, onProblem);
    player.format = mp3;
    const ms = FakeMediaSource.instances.at(-1);
    assert.ok(ms, "o SDK montou um MediaSource");
    assert.equal(player.privMediaSource, ms, "o SDK criou o MediaSource no setter do format");
    return { player, ms };
};

test("reprodução: sem guarda, o sourceopen de um MediaSource já fechado rebenta com InvalidStateError", () => {
    const { ms } = makePlayer(false);
    ms.readyState = "closed";   // o sourceopen já estava na fila quando o MediaSource fechou
    assert.throws(() => ms.onsourceopen(new Event("sourceopen")), { name: "InvalidStateError" });
});

test("com guarda: um leitor descartado ignora o sourceopen atrasado, sem avisar", () => {
    const problems = [];
    const { player, ms } = makePlayer(true, (...a) => problems.push(a));
    retireSpeaker(player);
    ms.readyState = "closed";
    assert.doesNotThrow(() => ms.onsourceopen(new Event("sourceopen")));
    // Mesmo que o MediaSource esteja aberto: o leitor já não é de ninguém.
    ms.readyState = "open";
    assert.doesNotThrow(() => ms.onsourceopen(new Event("sourceopen")));
    assert.equal(player.privSourceBuffer, undefined);
    assert.deepEqual(problems, []);
});

test("com guarda: um leitor em uso com o MediaSource fechado não rebenta e deixa rasto", () => {
    const problems = [];
    const { ms } = makePlayer(true, (...a) => problems.push(a));
    ms.readyState = "closed";
    assert.doesNotThrow(() => ms.onsourceopen(new Event("sourceopen")));
    assert.deepEqual(problems, [["mediasource-not-open", { readyState: "closed" }]]);
});

test("com guarda: uma exceção dentro do handler do SDK é apanhada e reportada", () => {
    const problems = [];
    const { ms } = makePlayer(true, (...a) => problems.push(a));
    ms.readyState = "open";
    ms.addSourceBuffer = () => {
        throw new InvalidStateError();
    };
    assert.doesNotThrow(() => ms.onsourceopen(new Event("sourceopen")));
    assert.equal(problems.length, 1);
    assert.equal(problems[0][0], "sourceopen-threw");
    assert.equal(problems[0][1].name, "InvalidStateError");
});

test("com guarda: o caminho normal continua a abrir o SourceBuffer do SDK", () => {
    const problems = [];
    const { player, ms } = makePlayer(true, (...a) => problems.push(a));
    ms.readyState = "open";
    ms.onsourceopen(new Event("sourceopen"));
    assert.equal(player.privMediaSourceOpened, true);
    assert.equal(ms.duration, 60 * 30);
    assert.ok(player.privSourceBuffer instanceof FakeSourceBuffer);
    assert.equal(typeof player.privSourceBuffer.onupdateend, "function");
    assert.deepEqual(problems, []);
});

test("forma do SDK desconhecida (sem setter de format): o guarda não mexe em nada", () => {
    const odd = { format: 1 };
    assert.equal(guardSpeaker(odd, () => {}), odd);
    assert.equal(odd.format, 1);
});
