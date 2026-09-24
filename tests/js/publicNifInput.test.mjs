// LF-1136 — o que o visitante VÊ nos cinco simuladores públicos de seguros:
// o campo NIF diz «(opcional)», tem o placeholder «Opcional», a legenda da
// Real Vida ligada ao input (aria-describedby), um <label> a sério e nenhum
// asterisco nem «obrigatório». E os simuladores internos (autenticados) ficam
// exatamente como estavam: «NIF do Tomador», sem legenda.
//
// Renderiza-se a página Inertia real (Simulate/Index.jsx) com react-dom/server,
// porque um teste só sobre os textos em publicNif.js não prova que os cinco
// formulários os usam.
import test from "node:test";
import assert from "node:assert/strict";
import { loadPage, renderPage, plain } from "./renderPage.mjs";
import { PUBLIC_NIF_CAPTION, PUBLIC_NIF_PLACEHOLDER, PUBLIC_NIF_TITLE } from "../../resources/js/Utils/publicNif.js";

const PUBLIC_TYPES = ["health", "health-rvs", "vp", "vh", "personal-accidents"];
const INTERNAL_TYPES_WITH_NIF = ["health", "health-rvs", "vp", "vh"];

const baseProps = {
    familyRelationships: [],
    paymentSplittings: [],
    coverages: [],
    paymentOptions: [],
};

const Page = await loadPage("Simulate/Index.jsx");

const count = (html, needle) => html.split(needle).length - 1;

/** O <input name="policyHolderNIF" …> e os seus atributos. */
function nifInput(html) {
    const m = html.match(/<input\b[^>]*\bname="policyHolderNIF"[^>]*>/);
    assert.ok(m, "não há <input name=\"policyHolderNIF\"> na página");
    const attr = (name) => (m[0].match(new RegExp(`\\b${name}="([^"]*)"`)) || [])[1];
    return { tag: m[0], id: attr("id"), placeholder: attr("placeholder"), describedBy: attr("aria-describedby") };
}

for (const type of PUBLIC_TYPES) {
    test(`público ${type}: NIF opcional, com legenda ligada ao campo`, () => {
        const html = renderPage(Page, { ...baseProps, type, isPublic: true });
        const text = plain(html);

        // Rótulo, placeholder e legenda — uma vez cada, os textos de publicNif.js.
        assert.equal(count(text, PUBLIC_NIF_TITLE), 1, `rótulo «${PUBLIC_NIF_TITLE}» devia aparecer uma vez`);
        assert.equal(count(text, PUBLIC_NIF_CAPTION), 1, "a legenda devia aparecer uma vez");
        assert.equal(count(text, "NIF do Tomador"), 1, "há mais do que um campo «NIF do Tomador» na página (o antigo ficou?)");

        const input = nifInput(html);
        assert.equal(input.placeholder, PUBLIC_NIF_PLACEHOLDER);

        // <label for> aponta para o input (nome acessível + clique no título foca o campo).
        assert.ok(input.id, "o input do NIF não tem id");
        const label = html.match(new RegExp(`<label\\b[^>]*\\bfor="${input.id}"[^>]*>([\\s\\S]*?)</label>`));
        assert.ok(label, "o título do NIF não é um <label for> ligado ao input");
        assert.ok(label[1].includes(PUBLIC_NIF_TITLE));
        assert.ok(!label[1].includes("*"), "o rótulo do NIF ainda tem asterisco de obrigatório");

        // A legenda é o elemento que o aria-describedby do input aponta.
        assert.ok(input.describedBy, "o input do NIF não tem aria-describedby");
        const hint = html.match(new RegExp(`<p\\b[^>]*\\bid="${input.describedBy}"[^>]*>([^<]*)</p>`));
        assert.ok(hint, "aria-describedby não aponta para a legenda");
        assert.equal(hint[1].replace(/&#x27;/g, "'"), PUBLIC_NIF_CAPTION);

        // Nada diz que o NIF é obrigatório.
        assert.doesNotMatch(text, /NIF[^.]{0,60}obrigat/i, "o campo NIF ainda se diz obrigatório");
    });
}

for (const type of INTERNAL_TYPES_WITH_NIF) {
    test(`interno ${type}: campo NIF como estava, sem legenda`, () => {
        const html = renderPage(Page, { ...baseProps, type, isPublic: false });
        const text = plain(html);

        assert.equal(count(text, "NIF do Tomador"), 1);
        assert.equal(count(text, PUBLIC_NIF_TITLE), 0, "o «(opcional)» do público entrou no simulador interno");
        assert.equal(count(text, PUBLIC_NIF_CAPTION), 0, "a legenda da Real Vida entrou no simulador interno");
        assert.notEqual(nifInput(html).placeholder, PUBLIC_NIF_PLACEHOLDER);
    });
}

test("interno acidentes-pessoais: continua sem campo NIF", () => {
    const html = renderPage(Page, { ...baseProps, type: "personal-accidents", isPublic: false });
    assert.equal(count(html, 'name="policyHolderNIF"'), 0);
    assert.equal(count(plain(html), PUBLIC_NIF_CAPTION), 0);
});
