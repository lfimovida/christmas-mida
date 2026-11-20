// LF-100645 — o código dos links públicos não chega ao GlitchTip:
//
//   node tests/js/sentryScrub.test.mjs
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { buildSentryOptions } from "../../resources/js/lib/sentryOptions.js";
import { scrubBreadcrumb, scrubEvent, scrubTokens } from "../../resources/js/lib/sentryScrub.js";

const T = "aB3dEf9GhIjKlMnOpQrStUvWxYz0123456789ABCdefGHIjklMNOpqrSTUvwxyz01";

const cases = [
    [`/publico/docs/${T}`, "/publico/docs/:token"],
    [`/publico/docs/${T}/ver/12`, "/publico/docs/:token/ver/12"],
    [`/publico/rgpd/${T}/aceitar`, "/publico/rgpd/:token/aceitar"],
    [`/publico/rgpd-imobiliario/${T}`, "/publico/rgpd-imobiliario/:token"],
    [`/publico/rgpd-seguro/${T}/retirar`, "/publico/rgpd-seguro/:token/retirar"],
    [`/publico/escolha/${T}/fine/3`, "/publico/escolha/:token/fine/3"],
    [`/publico/simulacoes/${T}/atualizar-contacto`, "/publico/simulacoes/:token/atualizar-contacto"],
    [`/publico/cpcv-imobiliario/${T}`, "/publico/cpcv-imobiliario/:token"],
    [`/publico/propostas-imovel/${T}/registo`, "/publico/propostas-imovel/:token/registo"],
    [`/publico/resposta/${T}`, "/publico/resposta/:token"],
    [`/publico/contacto/${T}`, "/publico/contacto/:token"],
    [`/publico/rgpd-seguro/${T}/contacto`, "/publico/rgpd-seguro/:token/contacto"],
    [`/marketing/anular-subscricao/${T}`, "/marketing/anular-subscricao/:token"],
    [`/public/rgpd/${T}`, "/public/rgpd/:token"],
    [`https://lf.example/publico/docs/${T}?x=1#a`, "https://lf.example/publico/docs/:token?x=1#a"],
    [`/redefinir-password/${T}?email=a%40b.pt`, "/redefinir-password/:token?email=[Filtered]"],
    ["/verificar-email/12/abcdef0123?expires=1&signature=zzz", "/verificar-email/:id/:hash?expires=1&signature=[Filtered]"],
    ["/publico/simulacoes/consulta/15", "/publico/simulacoes/consulta/15"],
    [`/publico/simulacoes/acesso/${T}`, "/publico/simulacoes/acesso/:token"],
    [`/publico/simulacoes/${T}`, "/publico/simulacoes/:token"],
    ["/publico/simular/saude", "/publico/simular/saude"],
    ["/painel/processos/12", "/painel/processos/12"],
];
for (const [input, expected] of cases) assert.equal(scrubTokens(input), expected, input);
assert.equal(scrubTokens(undefined), undefined);
console.log(`ok scrubTokens (${cases.length} casos)`);

const event = scrubEvent({
    transaction: `/publico/docs/${T}`,
    request: { url: `https://lf.example/publico/docs/${T}`, headers: { Referer: `https://lf.example/publico/rgpd/${T}` } },
    tags: { request_path: `/publico/docs/${T}/upload` },
    exception: { values: [{ value: `Falhou /publico/escolha/${T}` }] },
    breadcrumbs: [
        { category: "navigation", data: { from: `/publico/docs/${T}`, to: `/publico/rgpd/${T}` } },
        { category: "xhr", data: { url: `/publico/docs/${T}/submit` } },
        { category: "fetch", data: { url: `/publico/escolha/${T}/confirmar` } },
    ],
    spans: [{ description: `GET /publico/docs/${T}` }],
});
assert.ok(!JSON.stringify(event).includes(T), "o código ficou no evento");
assert.equal(event.request.url, "https://lf.example/publico/docs/:token");
assert.equal(event.breadcrumbs[0].data.to, "/publico/rgpd/:token");
console.log("ok scrubEvent");

const crumbs = { values: [{ category: "xhr", data: { url: `/publico/docs/${T}` } }] };
assert.equal(scrubEvent({ breadcrumbs: crumbs }).breadcrumbs.values[0].data.url, "/publico/docs/:token");
assert.equal(scrubBreadcrumb({ message: `GET /publico/docs/${T}` }).message, "GET /publico/docs/:token");
console.log("ok breadcrumbs");

// Frames da stack com o URL do bundle/página.
const framed = scrubEvent({ exception: { values: [{ stacktrace: { frames: [{ filename: `https://lf.example/publico/docs/${T}`, abs_path: `/publico/rgpd/${T}` }] } }] } });
assert.ok(!JSON.stringify(framed).includes(T));
console.log("ok stacktrace");

// A ligação: as opções que o app.jsx passa ao Sentry.init limpam mesmo os eventos.
const opts = buildSentryOptions({ dsn: "x", environment: "test", handledChunkErrors: new WeakSet() });
for (const hook of ["beforeSend", "beforeSendTransaction", "beforeBreadcrumb"]) assert.equal(typeof opts[hook], "function", hook);
assert.ok(!JSON.stringify(opts.beforeSend({ request: { url: `/publico/docs/${T}` } }, {})).includes(T));
assert.ok(!JSON.stringify(opts.beforeSendTransaction({ transaction: `/publico/docs/${T}` })).includes(T));
assert.ok(!JSON.stringify(opts.beforeBreadcrumb({ data: { url: `/publico/docs/${T}` } })).includes(T));
const chunk = new Error("chunk");
assert.equal(buildSentryOptions({ handledChunkErrors: new WeakSet([chunk]) }).beforeSend({}, { originalException: chunk }), null);
// E o app.jsx usa mesmo essas opções (tirar a ligação deixa isto vermelho).
const app = readFileSync(new URL("../../resources/js/app.jsx", import.meta.url), "utf8");
assert.match(app, /Sentry\.init\(buildSentryOptions\(/);
console.log("ok opcoes do Sentry ligadas");

// Cópia, não mutação: objeto congelado e dados cíclicos não rebentam.
const frozen = Object.freeze({ request: Object.freeze({ url: `/publico/docs/${T}` }) });
const cleanFrozen = scrubEvent(frozen);
assert.equal(cleanFrozen.request.url, "/publico/docs/:token");
assert.ok(frozen.request.url.includes(T), "o original não é mutado");
const cyc = { request: { url: `/publico/docs/${T}` }, extra: {} };
cyc.extra.self = cyc;
const cleanCyc = scrubEvent(cyc);
assert.equal(cleanCyc.request.url, "/publico/docs/:token");
assert.equal(cleanCyc.extra.self, "[Circular]");
// Nome de transação que é padrão de rota fica como está (o agrupamento não muda).
assert.equal(scrubTokens("/publico/docs/{token}"), "/publico/docs/{token}");
console.log("ok copia, ciclos e padroes de rota");
