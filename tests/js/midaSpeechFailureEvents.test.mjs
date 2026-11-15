// LF-100283 — o GlitchTip juntava falhas de voz iguais num só evento.
//
// O Dedupe do Sentry (integração por omissão) descarta um evento igual ao
// anterior: mesma mensagem, mesma impressão digital, sem stack. As nossas
// mensagens são iguais POR CONSTRUÇÃO (a forma da falha, nunca o texto falado),
// por isso uma avaria que engolisse dez locuções seguidas chegava como uma só.
//
// Este teste corre o `reportSpeechFailure` REAL contra um cliente Sentry REAL
// (com as integrações por omissão, Dedupe incluído) e um transporte que apenas
// guarda o que sairia pelo fio — o envelope, não o código-fonte. Lê-se o que
// de facto seria enviado: quantos eventos, o que dizem, e que nenhum leva texto
// da conversa (a propriedade verificada no #350).
//
//   node --test tests/js/midaSpeechFailureEvents.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { build } from "esbuild";
import { join, dirname, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { bundleDir } from "./bundleDir.mjs";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..", "..");
const out = join(bundleDir("speechevents-"), "hook.mjs");

// O @sentry/react entra NO bundle (em vez de externo): carregado do disco pelo
// Node seria a build CJS, cujo namespace ESM não expõe `withScope` — a captura
// falharia em silêncio dentro do try/catch do reporter, e o teste mediria isso.
// Assim o hook e o teste partilham o mesmo cliente, o do browser.
await build({
    stdin: {
        contents:
            'export * as Sentry from "@sentry/react";' +
            'export { reportSpeechFailure } from "@/Components/Mida/useMidaAzureVoice.js";',
        resolveDir: root,
    },
    outfile: out,
    bundle: true,
    format: "esm",
    platform: "node",
    logLevel: "silent",
    define: { "import.meta.env": "{}" },
    external: ["react", "microsoft-cognitiveservices-speech-sdk"],
    mainFields: ["module", "main"],
    alias: { "@": join(root, "resources/js") },
});
const { reportSpeechFailure, Sentry } = await import(pathToFileURL(out).href);

// O que sairia pelo fio: cada envelope do transporte, descodificado.
const sent = [];
Sentry.init({
    dsn: "https://public@glitchtip.invalid/1",
    transport: () => ({
        send: async (envelope) => {
            for (const item of envelope[1]) {
                if (item[0].type === "event") sent.push(item[1]);
            }
            return {};
        },
        flush: async () => true,
    }),
});
const flush = () => Sentry.getCurrentHub().getClient().flush(2000);
const warn = console.warn;
console.warn = () => {};
test.after(() => {
    console.warn = warn;
});

test("N locuções perdidas pelo mesmo motivo geram N eventos, cada um com o seu número", async () => {
    const before = sent.length;
    reportSpeechFailure("síntese", { reason: "1006" });
    reportSpeechFailure("síntese", { reason: "1006" });
    reportSpeechFailure("síntese", { reason: "1006" });
    await flush();

    const events = sent.slice(before);
    assert.equal(events.length, 3, "o Dedupe já não engole as repetições");
    const numbers = events.map((e) => e.extra.speech_failures_in_session);
    assert.deepEqual(numbers, [numbers[0], numbers[0] + 1, numbers[0] + 2], "o sinal diz N");
    for (const [i, e] of events.entries()) {
        assert.match(e.message, new RegExp(`^Mida speech failed: síntese \\(#${numbers[i]} nesta sessão\\)$`));
    }
});

test("as falhas da mesma fase ficam num só problema (impressão digital fixa)", async () => {
    const before = sent.length;
    reportSpeechFailure("ligação", { reason: "401" });
    reportSpeechFailure("ligação", { reason: "401" });
    await flush();

    const [a, b] = sent.slice(before);
    assert.deepEqual(a.fingerprint, ["mida-speech-failed", "ligação"]);
    assert.deepEqual(b.fingerprint, a.fingerprint, "agrupa no GlitchTip; a contagem vem do número de eventos");
});

test("o envelope continua sem migalhas e sem texto da conversa (a propriedade do #350)", async () => {
    // Uma migalha que o Sentry apanharia sozinho: um console.log com um NIF.
    Sentry.addBreadcrumb({ category: "console", message: "NIF 123456789 IBAN PT50000201231234567890154" });
    const before = sent.length;
    reportSpeechFailure("síntese", { reason: "1006" });
    await flush();

    const [event] = sent.slice(before);
    assert.ok(!event.breadcrumbs || event.breadcrumbs.length === 0, "sem migalhas da sessão");
    const wire = JSON.stringify(event);
    assert.doesNotMatch(wire, /123456789|PT50/, "nem NIF nem IBAN");
    // Só inteiros e a forma da falha entram nos extras que acrescentámos.
    assert.equal(typeof event.extra.speech_failures_in_session, "number");
});

test("a falha repetível continua a ser só migalha: não gera evento", async () => {
    const before = sent.length;
    reportSpeechFailure("síntese", { reason: "1006" }, "breadcrumb");
    await flush();
    assert.equal(sent.length, before);
});
