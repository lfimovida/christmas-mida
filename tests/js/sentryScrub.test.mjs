// LF-100645 — o código dos links públicos não chega ao GlitchTip:
//
//   node tests/js/sentryScrub.test.mjs
import assert from "node:assert/strict";
import { scrubBreadcrumb, scrubEvent, scrubTokens } from "../../resources/js/lib/sentryScrub.js";

const T = "aB3dEf9GhIjKlMnOpQrStUvWxYz0123456789ABCdefGHIjklMNOpqrSTUvwxyz01";

const cases = [
    [`/publico/docs/${T}`, "/publico/docs/:token"],
    [`/publico/docs/${T}/ver/12`, "/publico/docs/:token/ver/12"],
    [`/publico/rgpd/${T}/aceitar`, "/publico/rgpd/:token/aceitar"],
    [`/publico/rgpd-imobiliario/${T}`, "/publico/rgpd-imobiliario/:token"],
    [`/publico/escolha/${T}/fine/3`, "/publico/escolha/:token/fine/3"],
    [`/publico/simulacoes/${T}/atualizar-contacto`, "/publico/simulacoes/:token/atualizar-contacto"],
    [`/publico/cpcv-imobiliario/${T}`, "/publico/cpcv-imobiliario/:token"],
    [`/publico/propostas-imovel/${T}/registo`, "/publico/propostas-imovel/:token/registo"],
    [`/publico/resposta/${T}`, "/publico/resposta/:token"],
    [`/marketing/anular-subscricao/${T}`, "/marketing/anular-subscricao/:token"],
    [`/public/rgpd/${T}`, "/public/rgpd/:token"],
    [`https://lf.example/publico/docs/${T}?x=1#a`, "https://lf.example/publico/docs/:token?x=1#a"],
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
scrubEvent({ breadcrumbs: crumbs });
assert.equal(crumbs.values[0].data.url, "/publico/docs/:token");
assert.equal(scrubBreadcrumb({ message: `GET /publico/docs/${T}` }).message, "GET /publico/docs/:token");
console.log("ok breadcrumbs");
