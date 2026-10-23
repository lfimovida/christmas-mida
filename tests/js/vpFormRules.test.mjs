// LF-100259 (item 1) — «Simular» no Vida Pleno sem Fracionamento não mostrava
// nada. Três metades, porque não há harness de DOM neste repositório:
//   1. as regras puras de resources/js/lib/vpFormRules.js: cada `return` de
//      validação do antigo handleSubmit é agora um erro POR CAMPO, todos de
//      uma vez, com o toast do primeiro;
//   2. o HTML REAL dos componentes que desenham o erro (react-dom/server via
//      esbuild): PaymentSplittingSelector, DateInput, InsuredPeople,
//      PublicNifInput mostram a mensagem debaixo/junto do campo;
//   3. a ligação em SimulatorVP.jsx, lida do código-fonte como faz
//      simulatorResultsSlotWiring.test.mjs: um único `return` de validação,
//      precedido de setFieldErrors, e cada campo recebe o seu erro.
//
//   node --test tests/js/vpFormRules.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync, writeFileSync } from "node:fs";
import { bundleDir } from "./bundleDir.mjs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { build } from "esbuild";
import { renderToStaticMarkup } from "react-dom/server";
import React from "react";

import {
    validateVpForm,
    erroredFieldLabels,
    parseLocalDate,
    tomorrowOf,
    REQUIRED,
    VP_MESSAGES,
    VP_FIELD_LABELS,
} from "../../resources/js/lib/vpFormRules.js";

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, "..", "..");

// «Hoje» fixo: 20/09/2026, 15:00 local.
const NOW = new Date(2026, 8, 20, 15, 0, 0);

/** Um formulário completo e válido, tal como o estado de SimulatorVP. */
const valid = (overrides = {}) => ({
    policyHolderNIF: "",
    policyHolderNIFIsForeign: false,
    numberOfInsurances: 1,
    name1: "",
    birthDay1Insurance: "1985-04-12",
    birthDay2Insurance: "",
    name2: "",
    capital: "100000",
    deadLine: 1,
    parcel: 12,
    date: "2026-10-01",
    paymentType: 68,
    risks: [],
    risk18value: 10,
    risk52Value: null,
    ...overrides,
});

// ---------------------------------------------------------------------------
// 1. Regras puras
// ---------------------------------------------------------------------------

test("formulário completo: válido, sem erros nem toast", () => {
    const r = validateVpForm(valid(), { now: NOW });
    assert.equal(r.isValid, true);
    assert.deepEqual(r.errors, {});
    assert.equal(r.toast, null);
    assert.equal(r.firstField, null);
});

test("Fracionamento vazio (o caso do card): «Campo obrigatório» no campo parcel + toast", () => {
    for (const parcel of ["", null, undefined]) {
        const r = validateVpForm(valid({ parcel }), { now: NOW });
        assert.equal(r.isValid, false, `parcel ${JSON.stringify(parcel)}`);
        assert.equal(r.errors.parcel, REQUIRED);
        assert.deepEqual(Object.keys(r.errors), ["parcel"], "só o Fracionamento está errado");
        assert.equal(r.firstField, "parcel");
        assert.equal(r.toast.message, "Campo obrigatório");
        assert.match(r.toast.description, /Fraccionamento/);
    }
    assert.equal(validateVpForm(valid({ parcel: 0 }), { now: NOW }).errors.parcel, undefined, "0 é um código, não «vazio»");
});

test("cada campo obrigatório em falta é assinalado no próprio campo", () => {
    const cases = {
        birthDay1Insurance: valid({ birthDay1Insurance: "" }),
        capital: valid({ capital: "" }),
        date: valid({ date: "" }),
    };
    for (const [field, formData] of Object.entries(cases)) {
        const r = validateVpForm(formData, { now: NOW });
        assert.equal(r.isValid, false, field);
        assert.equal(r.errors[field], REQUIRED, field);
        assert.deepEqual(Object.keys(r.errors), [field]);
        assert.equal(r.firstField, field);
        assert.equal(r.toast.message, "Campo obrigatório");
    }
});

test("2.ª pessoa segura: a data só é obrigatória com 2 pessoas — número ou string", () => {
    assert.equal(validateVpForm(valid({ numberOfInsurances: 1 }), { now: NOW }).errors.birthDay2Insurance, undefined);
    for (const n of [2, "2"]) {
        const r = validateVpForm(valid({ numberOfInsurances: n }), { now: NOW });
        assert.equal(r.errors.birthDay2Insurance, REQUIRED, `numberOfInsurances=${JSON.stringify(n)}`);
        assert.match(r.toast.description, /2.ª pessoa segura/);
    }
    assert.equal(validateVpForm(valid({ numberOfInsurances: 2, birthDay2Insurance: "1990-01-01" }), { now: NOW }).isValid, true);
});

test("todos os erros de uma vez, pela ordem do ecrã, e o toast é o do primeiro", () => {
    const r = validateVpForm(valid({ birthDay1Insurance: "", capital: "", parcel: "", date: "" }), { now: NOW });
    assert.deepEqual(Object.keys(r.errors), ["birthDay1Insurance", "capital", "parcel", "date"]);
    assert.equal(r.firstField, "birthDay1Insurance");
    assert.match(r.toast.description, /1.ª pessoa segura/);
    assert.deepEqual(erroredFieldLabels(r.errors), [
        VP_FIELD_LABELS.birthDay1Insurance,
        VP_FIELD_LABELS.capital,
        VP_FIELD_LABELS.parcel,
        VP_FIELD_LABELS.date,
    ]);
    assert.deepEqual(erroredFieldLabels({}), []);
    assert.deepEqual(erroredFieldLabels(undefined), []);
});

test("data de início: amanhã ou depois, em hora local", () => {
    assert.equal(validateVpForm(valid({ date: "2026-09-21" }), { now: NOW }).isValid, true, "amanhã passa");
    for (const date of ["2026-09-20", "2026-09-19", "2020-01-01"]) {
        const r = validateVpForm(valid({ date }), { now: NOW });
        assert.equal(r.errors.date, VP_MESSAGES.dateNotFuture, date);
        assert.equal(r.toast.message, "Data inválida");
    }
    const garbage = validateVpForm(valid({ date: "not-a-date" }), { now: NOW });
    assert.equal(garbage.errors.date, VP_MESSAGES.dateNotFuture, "uma data ilegível não passa em silêncio");

    // parseLocalDate: "YYYY-MM-DD" é meia-noite LOCAL (new Date("…") era UTC).
    const d = parseLocalDate("2026-09-21");
    assert.deepEqual([d.getFullYear(), d.getMonth(), d.getDate(), d.getHours()], [2026, 8, 21, 0]);
    assert.equal(parseLocalDate(""), null);
    assert.equal(parseLocalDate(undefined), null);
    const t = tomorrowOf(NOW);
    assert.deepEqual([t.getFullYear(), t.getMonth(), t.getDate(), t.getHours()], [2026, 8, 21, 0]);
});

test("NIF: opcional, mas quando preenchido tem de ter o formato certo", () => {
    assert.equal(validateVpForm(valid({ policyHolderNIF: "" }), { now: NOW }).isValid, true);
    assert.equal(validateVpForm(valid({ policyHolderNIF: "123456789" }), { now: NOW }).isValid, true);
    const r = validateVpForm(valid({ policyHolderNIF: "12345" }), { now: NOW });
    assert.equal(r.isValid, false);
    assert.match(r.errors.policyHolderNIF, /9 dígitos/);
    assert.equal(r.toast.message, "NIF inválido");
    assert.equal(r.toast.description, r.errors.policyHolderNIF);
    assert.equal(validateVpForm(valid({ policyHolderNIF: "AB123", policyHolderNIFIsForeign: true }), { now: NOW }).isValid, true);
});

test("risco 18 (Subsídio Diário por Hospitalização): 10 a 50 € só quando seleccionado", () => {
    assert.equal(validateVpForm(valid({ risks: [], risk18value: "" }), { now: NOW }).isValid, true, "sem o risco o valor não conta");
    for (const risks of [["18"], [18]]) {
        for (const bad of ["", "9", "51", "abc"]) {
            const r = validateVpForm(valid({ risks, risk18value: bad }), { now: NOW });
            assert.equal(r.errors.risk18value, VP_MESSAGES.risk18Range, `risks=${JSON.stringify(risks)} valor=${JSON.stringify(bad)}`);
            assert.equal(r.toast.message, "Valor inválido");
        }
        for (const ok of ["10", "50", 25, "37.5"]) {
            assert.equal(validateVpForm(valid({ risks, risk18value: ok }), { now: NOW }).isValid, true, `valor=${JSON.stringify(ok)}`);
        }
    }
});

test("risco 52 (Doenças Graves): percentagem obrigatória e válida para o capital", () => {
    const codes = [3, 2, 1];
    assert.equal(validateVpForm(valid({ risks: [] }), { now: NOW, validRisk52Codes: codes }).isValid, true);
    for (const risks of [["52"], [52]]) {
        const missing = validateVpForm(valid({ risks, risk52Value: null }), { now: NOW, validRisk52Codes: codes });
        assert.equal(missing.errors.risk52Value, VP_MESSAGES.risk52Missing);
        assert.equal(missing.toast.message, "Percentagem obrigatória");
        const invalid = validateVpForm(valid({ risks, risk52Value: "6" }), { now: NOW, validRisk52Codes: codes });
        assert.equal(invalid.errors.risk52Value, VP_MESSAGES.risk52Invalid);
        assert.equal(invalid.toast.message, "Percentagem inválida");
        assert.equal(validateVpForm(valid({ risks, risk52Value: "2" }), { now: NOW, validRisk52Codes: codes }).isValid, true);
    }
});

test("nunca lança com um estado incompleto", () => {
    assert.doesNotThrow(() => validateVpForm(undefined));
    assert.doesNotThrow(() => validateVpForm({}));
    assert.doesNotThrow(() => validateVpForm({ risks: "x", numberOfInsurances: "2" }));
    assert.equal(validateVpForm({}).isValid, false);
});

// ---------------------------------------------------------------------------
// 2. O HTML real dos componentes que desenham o erro
// ---------------------------------------------------------------------------

async function loadComponent(relPath) {
    const dir = bundleDir("vp-");
    const stub = join(dir, "inertia-stub.js");
    writeFileSync(stub, "export const router = {}; export const usePage = () => ({ props: {} }); export const Link = () => null; export const Head = () => null;");
    const out = join(dir, "component.mjs");
    await build({
        entryPoints: [join(root, "resources/js", relPath)],
        outfile: out,
        bundle: true,
        format: "esm",
        platform: "node",
        jsx: "automatic",
        logLevel: "silent",
        define: { "import.meta.env": "{}" },
        external: ["react", "react-dom", "react/jsx-runtime"],
        banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
        alias: { "@": join(root, "resources/js"), "@inertiajs/react": stub },
        loader: { ".jsx": "jsx", ".js": "jsx", ".png": "dataurl", ".svg": "dataurl", ".jpg": "dataurl" },
    });
    return (await import(pathToFileURL(out).href)).default;
}

const html = (Component, props) => renderToStaticMarkup(React.createElement(Component, props));
const text = (h) => h.replace(/<[^>]+>/g, " ").replace(/&#x27;/g, "'").replace(/\s+/g, " ").trim();
const count = (h, needle) => h.split(needle).length - 1;

const SPLITTINGS = [{ name: "Mensal", rv_code: 12 }, { name: "Anual", rv_code: 1 }];

test("PaymentSplittingSelector: a mensagem sai debaixo do campo Fracionamento, e só quando existe", async () => {
    const Sel = await loadComponent("Components/Simulator/PaymentSplittingSelector.jsx");
    const withError = html(Sel, { paymentSplittings: SPLITTINGS, onChange() {}, errorMessage: REQUIRED });
    assert.equal(count(text(withError), REQUIRED), 1, "a mensagem aparece exactamente uma vez");
    assert.ok(text(withError).indexOf("Fracionamento") < text(withError).indexOf(REQUIRED), "a mensagem vem depois do rótulo");
    assert.match(withError, /<select[^>]*border-red-500/, "o campo fica com contorno vermelho");
    const clean = html(Sel, { paymentSplittings: SPLITTINGS, onChange() {} });
    assert.equal(count(text(clean), REQUIRED), 0);
    assert.doesNotMatch(clean, /border-red-500/);
});

test("DateInput com errorPositionBottom: a mensagem sai debaixo do input, uma vez", async () => {
    const DateInput = await loadComponent("Components/DateInput.jsx");
    const h = html(DateInput, { name: "date", value: "", onChange() {}, errorMessage: REQUIRED, errorPositionBottom: true });
    assert.equal(count(text(h), REQUIRED), 1);
    assert.ok(h.indexOf("<input") < h.indexOf(REQUIRED), "a mensagem vem depois do input");
    assert.match(h, /<input[^>]*aria-invalid="true"[^>]*border-danger/, "o campo fica com contorno vermelho (estilo único dos campos)");
    const above = html(DateInput, { name: "date", value: "", onChange() {}, errorMessage: REQUIRED });
    assert.equal(count(text(above), REQUIRED), 1, "sem a flag continua a sair uma vez (por cima, como sempre)");
    assert.ok(above.indexOf(REQUIRED) < above.indexOf("<input"));
});

test("InsuredPeople: a data de cada pessoa segura mostra o seu erro", async () => {
    const InsuredPeople = await loadComponent("Components/Simulator/InsuredPeople.jsx");
    const formData = valid({ numberOfInsurances: 2, birthDay1Insurance: "", birthDay2Insurance: "" });
    const h = text(html(InsuredPeople, { formData, onChange() {}, errors: { birthDay1Insurance: REQUIRED, birthDay2Insurance: REQUIRED } }));
    assert.equal(count(h, REQUIRED), 2);
    const only1 = text(html(InsuredPeople, { formData, onChange() {}, errors: { birthDay1Insurance: REQUIRED } }));
    assert.equal(count(only1, REQUIRED), 1);
    assert.ok(only1.indexOf("1.ª Pessoa Segura") < only1.indexOf(REQUIRED) && only1.indexOf(REQUIRED) < only1.indexOf("2.ª Pessoa Segura"), "o erro fica no bloco da 1.ª pessoa");
    assert.equal(count(text(html(InsuredPeople, { formData, onChange() {} })), REQUIRED), 0, "sem `errors` fica como estava");
});

test("PublicNifInput: passa o erro de formato ao campo", async () => {
    const PublicNifInput = await loadComponent("Components/Simulator/PublicNifInput.jsx");
    const msg = "O NIF deve ter exatamente 9 dígitos.";
    const h = html(PublicNifInput, { value: "123", onChange() {}, isForeign: false, onForeignChange() {}, errorMessage: msg });
    assert.equal(count(text(h), msg), 1);
    assert.equal(count(text(html(PublicNifInput, { value: "123", onChange() {}, isForeign: false, onForeignChange() {} })), msg), 0);
});

// ---------------------------------------------------------------------------
// 3. Ligação em SimulatorVP.jsx (código-fonte)
// ---------------------------------------------------------------------------

const src = readFileSync(join(root, "resources/js/Components/Simulator/SimulatorVP.jsx"), "utf8");
const submit = src.slice(src.indexOf("const handleSubmit = async (e) => {"), src.indexOf("setLoading(true);"));

test("SimulatorVP: um único return de validação no handleSubmit, e guarda os erros por campo antes de sair", () => {
    assert.ok(submit.length > 0, "handleSubmit encontrado");
    assert.equal((submit.match(/\breturn;/g) || []).length, 1, "exactamente um `return;` antes de setLoading(true)");
    assert.match(submit, /const validation = validateVpForm\(formData, \{ validRisk52Codes: getValidRisk52Codes\(\) \}\);\s*setFieldErrors\(validation\.errors\);\s*if \(!validation\.isValid\) \{\s*handleToast\(\{ type: 'warning', \.\.\.validation\.toast \}\);[\s\S]*?querySelector\?\.\('\[aria-invalid="true"\]'\)[\s\S]*?return;\s*\}/);
    assert.equal(count(submit, "Campo obrigatório"), 0, "os toasts inline de campo obrigatório saíram do componente");
    assert.equal(count(src, "'Campo obrigatório'"), 0);
    // `serverFieldErrors` juntou-se ao import com o LOW-1 da revisão do #337
    // (os erros por campo do 422 passam a sair debaixo dos campos).
    assert.match(src, /import \{ validateVpForm, erroredFieldLabels, serverFieldErrors \} from "@\/lib\/vpFormRules"/);
});

test("SimulatorVP: cada campo validado recebe o seu erro no JSX", () => {
    assert.match(src, /<InsuredPeople[\s\S]*?errors=\{fieldErrors\}/);
    assert.match(src, /name="capital"[\s\S]*?errorMessage=\{fieldErrors\.capital\}\s*errorPositionBottom/);
    assert.match(src, /<PaymentSplittingSelector[\s\S]*?errorMessage=\{fieldErrors\.parcel\}/);
    assert.match(src, /name="date"[\s\S]*?errorMessage=\{fieldErrors\.date\}\s*errorPositionBottom/);
    assert.match(src, /name=\{"risk18value"\}[\s\S]*?errorMessage=\{fieldErrors\.risk18value\}\s*errorPositionBottom/);
    assert.match(src, /name="risk52Value"[\s\S]*?<InputError message=\{fieldErrors\.risk52Value\} \/>/);
    assert.equal((src.match(/errorMessage=\{fieldErrors\.policyHolderNIF\}/g) || []).length, 2, "NIF público e interno");
    // Resumo junto ao botão «Simular».
    assert.match(src, /fieldErrorLabels\.length > 0 &&[\s\S]*?Verifique os campos assinalados[\s\S]*?<Button\s+type="submit"/);
});

test("SimulatorVP: mexer num campo limpa o erro desse campo", () => {
    assert.match(src, /const handleChange = \(name, value\) => \{\s*clearFieldErrors\(name\);/);
    assert.match(src, /const handleInputChange = \(e\) => \{\s*const \{ name, value \} = e\.target;\s*clearFieldErrors\(name\);/);
    assert.match(src, /const handleInsuredPeopleChange = \(updatedData\) => \{\s*clearFieldErrors\(/);
    // Campos que saem do ecrã levam o erro com eles: a 2.ª data ao passar a
    // 1 pessoa; o valor do risco 18 e a percentagem do 52 ao (des)marcar o risco.
    const insured = src.slice(src.indexOf("const handleInsuredPeopleChange"), src.indexOf("setFormData(updatedData);"));
    assert.match(insured, /Number\(updatedData\.numberOfInsurances\) === 2 \? \[\] : \["birthDay2Insurance"\]/);
    const coverages = src.slice(src.indexOf("const handleCoveragesChange"), src.indexOf("const isCoverageChecked"));
    assert.match(coverages, /if \(String\(value\) === "18"\) clearFieldErrors\("risk18value"\);/);
    assert.match(coverages, /if \(String\(value\) === "52"\) clearFieldErrors\("risk52Value"\);/);
});
