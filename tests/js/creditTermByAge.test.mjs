// LF-100235 — o prazo limitado pela idade, do lado do browser.
//
// Duas metades, como em vpFormRules.test.mjs (não há harness de DOM aqui):
//   1. as regras puras de resources/js/lib/creditTermByAge.js — incluindo o
//      caso que o cliente escreveu (50 anos → 25, não 40);
//   2. o HTML REAL de SimulationFields (react-dom/server via esbuild): o campo
//      não se limita a baixar o `max` em silêncio, DIZ porquê — e diz-lo nos
//      dois simuladores, com e sem os campos de rendimento.
//
//   node --test tests/js/creditTermByAge.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { build } from "esbuild";
import { renderToStaticMarkup } from "react-dom/server";
import React from "react";

import {
    ageFromBirthDate,
    oldestAgeOf,
    parseLocalDate,
    termLimitsByAge,
} from "../../resources/js/lib/creditTermByAge.js";

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, "..", "..");

// «Hoje» fixo: 21/09/2026, 12:00 local.
const NOW = new Date(2026, 8, 21, 12, 0, 0);
const CEILING = 57; // RealVidaHabitacaoSimulator::MAX_TERM_YEARS
const FLOOR = 5; // config('credit_simulator.min_term_years')

const limits = (o = {}) =>
    termLimitsByAge({ maxTermYears: CEILING, minTermYears: FLOOR, today: NOW, ...o });

// ---------------------------------------------------------------------------
// 1. Regras puras
// ---------------------------------------------------------------------------

test("idade: anos completos, em hora local", () => {
    assert.equal(ageFromBirthDate("1976-09-21", NOW), 50, "faz anos hoje");
    assert.equal(ageFromBirthDate("1976-09-22", NOW), 49, "faz anos amanhã");
    assert.equal(ageFromBirthDate("1976-09-20", NOW), 50, "fez anos ontem");
    // `new Date("1976-09-21")` é meia-noite UTC: a oeste de Greenwich isso é
    // ainda o dia 20, e a idade saía errada no dia do aniversário.
    const d = parseLocalDate("1976-09-21");
    assert.deepEqual([d.getFullYear(), d.getMonth(), d.getDate(), d.getHours()], [1976, 8, 21, 0]);
});

test("idade: data vazia, ilegível, impossível ou futura não é idade nenhuma", () => {
    for (const bad of ["", null, undefined, "abc", "1976-13-01", "2026-02-30", "21/09/1976", 19760921]) {
        assert.equal(ageFromBirthDate(bad, NOW), null, JSON.stringify(bad));
    }
    assert.equal(ageFromBirthDate("2031-01-01", NOW), null, "uma data futura não é uma idade negativa");
});

test("o caso do cliente: com 50 anos o prazo máximo é 25, não 40", () => {
    const r = limits({ birthDates: ["1976-09-21"], chosenTerm: 40 });

    assert.equal(r.oldestAge, 50);
    assert.equal(r.maxTermByAge, 25);
    assert.equal(r.effectiveMaxTerm, 25, "75 − 50");
    assert.equal(r.ageLimitsTerm, true);
    assert.equal(r.impossible, false);
    assert.equal(r.chosenExceeds, true, "os 40 anos que ele tinha escrito passam do limite");
    // E o ecrã tem de o DIZER, com os números dele.
    assert.match(r.warning, /40 anos terminaria aos 90 anos/);
    assert.match(r.warning, /máximo é de 25 anos/);
    assert.match(r.warning, /pago aos 75/);
    assert.match(r.hint, /Entre 5 e 25 anos/);
});

test("25 anos passa; o prazo escrito não é truncado à socapa", () => {
    const ok = limits({ birthDates: ["1976-09-21"], chosenTerm: 25 });
    assert.equal(ok.chosenExceeds, false);
    assert.equal(ok.warning, null);
    // O limite é inclusivo: 25 sim, 26 não.
    assert.equal(limits({ birthDates: ["1976-09-21"], chosenTerm: 26 }).chosenExceeds, true);
});

test("dois titulares: manda o mais velho", () => {
    const both = ["1991-09-21", "1971-09-21"]; // 35 e 55
    const r = limits({ birthDates: both, chosenTerm: 25 });

    assert.equal(r.oldestAge, 55);
    assert.equal(r.effectiveMaxTerm, 20);
    assert.equal(r.chosenExceeds, true);
    assert.match(r.warning, /proponente mais velho/);
    assert.equal(oldestAgeOf(both, NOW), 55);
});

test("dois titulares e só uma data: a que existe manda na mesma", () => {
    for (const dates of [["1966-09-21", null], [null, "1966-09-21"], ["1966-09-21", ""]]) {
        const r = limits({ birthDates: dates, chosenTerm: 20 });
        assert.equal(r.oldestAge, 60, JSON.stringify(dates));
        assert.equal(r.effectiveMaxTerm, 15, "a data em falta não é «sem limite»");
        assert.equal(r.chosenExceeds, true);
    }
    // Lixo num campo também não apaga o limite do outro.
    assert.equal(limits({ birthDates: ["xpto", "1966-09-21"] }).effectiveMaxTerm, 15);
});

test("sem nenhuma data legível o limite de idade não se aplica — manda o teto do segurador", () => {
    for (const dates of [[], [null, null], [""], ["abc"], undefined]) {
        const r = limits({ birthDates: dates, chosenTerm: 30 });
        assert.equal(r.oldestAge, null, JSON.stringify(dates));
        assert.equal(r.maxTermByAge, null);
        assert.equal(r.effectiveMaxTerm, CEILING);
        assert.equal(r.ageLimitsTerm, false);
        assert.equal(r.warning, null);
        assert.match(r.hint, /Entre 5 e 57 anos\.$/, "sem idade, a nota não fala de idade");
    }
});

test("o teto do segurador continua a mandar quando é ele o mais apertado", () => {
    const young = limits({ birthDates: ["2006-09-21"], chosenTerm: 60 }); // 20 anos → 55 pela idade
    assert.equal(young.maxTermByAge, 55);
    assert.equal(young.effectiveMaxTerm, 55);

    const younger = limits({ birthDates: ["2008-09-21"], chosenTerm: 60 }); // 18 → 57 pela idade
    assert.equal(younger.effectiveMaxTerm, CEILING);
    assert.equal(younger.ageLimitsTerm, false, "aos 18 quem manda é o segurador, não a idade");
    assert.match(younger.warning, /máximo aceite é de 57 anos/);
});

test("75 anos ou mais: não há prazo nenhum, e o ecrã di-lo em vez de pedir «entre 5 e 0»", () => {
    for (const [birth, age, left] of [
        ["1951-09-21", 75, 0],
        ["1946-09-21", 80, 0],
        ["1952-09-21", 74, 1],
        ["1954-09-21", 72, 3],
    ]) {
        const r = limits({ birthDates: [birth], chosenTerm: 10 });
        assert.equal(r.oldestAge, age, birth);
        assert.equal(r.maxTermByAge, left, birth);
        assert.equal(r.impossible, true, `${age} anos: nada entre ${left} e o piso ${FLOOR}`);
        assert.match(r.warning, /não é possível simular/);
        assert.match(r.warning, /pago aos 75/);
        assert.doesNotMatch(r.hint, /Entre 5 e 0/, "a nota não pode pedir um intervalo impossível");
    }
    // 70 anos é o último que ainda dá exatamente o prazo mínimo.
    const seventy = limits({ birthDates: ["1956-09-21"], chosenTerm: 5 });
    assert.equal(seventy.effectiveMaxTerm, 5);
    assert.equal(seventy.impossible, false);
    assert.equal(seventy.warning, null);
});

// REVISÃO #348 — a frase do servidor e a do browser são a MESMA frase, dita
// duas vezes em duas linguagens (é o custo que a pergunta 2 da L&F nomeia).
// Estes testes fixam a redação deste lado; o lado PHP tem
// `test_the_impossible_age_message_gets_the_plural_and_the_arithmetic_right`.
test("a frase do «não é possível» leva o plural certo", () => {
    // 74 anos: sobra exatamente 1 ano.
    const one = limits({ birthDates: ["1952-09-21"], chosenTerm: 10 });
    assert.equal(one.yearsLeftToLimit, 1);
    assert.match(one.warning, /sobraria apenas 1 ano,/);
    assert.doesNotMatch(one.warning, /1 anos/, "«sobrariam 1 anos» era o que estava lá");

    // 73 anos: sobram 2.
    const two = limits({ birthDates: ["1953-09-21"], chosenTerm: 10 });
    assert.equal(two.yearsLeftToLimit, 2);
    assert.match(two.warning, /sobrariam apenas 2 anos/);
});

test("com a idade limite já passada a frase não inventa um «0»", () => {
    // 80 anos: sobram −5, e o max(0,…) do cálculo não pode escorrer para a frase.
    const past = limits({ birthDates: ["1946-09-21"], chosenTerm: 10 });
    assert.equal(past.yearsLeftToLimit, -5, "o número verdadeiro é negativo");
    assert.equal(past.maxTermByAge, 0, "o prazo, esse, continua cortado em 0");
    assert.match(past.warning, /não é possível simular/);
    assert.match(past.warning, /já foi atingida/);
    assert.doesNotMatch(past.warning, /sobrariam 0/);
    assert.doesNotMatch(past.warning, /-5|−5/);

    // 75 em ponto: sobra 0 — também já foi atingida.
    const exact = limits({ birthDates: ["1951-09-21"], chosenTerm: 10 });
    assert.equal(exact.yearsLeftToLimit, 0);
    assert.match(exact.warning, /já foi atingida/);
});

test("nunca lança com um estado incompleto", () => {
    assert.doesNotThrow(() => termLimitsByAge());
    assert.doesNotThrow(() => termLimitsByAge({ birthDates: "x", chosenTerm: "abc" }));
    assert.equal(termLimitsByAge({ chosenTerm: "" }).chosenExceeds, false, "campo vazio não é «excede»");
    assert.equal(termLimitsByAge({ chosenTerm: "abc" }).chosenExceeds, false);
});

// ---------------------------------------------------------------------------
// 2. O HTML real do campo
// ---------------------------------------------------------------------------

async function loadComponent(relPath) {
    const cache = join(root, "node_modules", ".cache", "lf-js-tests");
    mkdirSync(cache, { recursive: true });
    const dir = mkdtempSync(join(cache, "term-"));
    const stub = join(dir, "inertia-stub.js");
    writeFileSync(
        stub,
        "export const router = {}; export const usePage = () => ({ props: {} }); export const Link = () => null; export const Head = () => null; export const useForm = () => ({});"
    );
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

// O MÓDULO inteiro, e não só o default: há lógica exportada à parte do
// componente por ser a única forma de a alcançar sem um clique (ver
// simulatorExpenseRowLabel).
async function loadModule(relPath) {
    const cache = join(root, "node_modules", ".cache", "lf-js-tests");
    mkdirSync(cache, { recursive: true });
    const dir = mkdtempSync(join(cache, "mod-"));
    const stub = join(dir, "inertia-stub.js");
    writeFileSync(
        stub,
        "export const router = {}; export const usePage = () => ({ props: {} }); export const Link = () => null; export const Head = () => null; export const useForm = () => ({});"
    );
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
    return await import(pathToFileURL(out).href);
}

const html = (Component, props) => renderToStaticMarkup(React.createElement(Component, props));
// As entidades voltam a ser caracteres: o React escapa `>` em «> 1.000%» e um
// teste que procurasse o texto como ele aparece no ecrã não o encontrava.
const text = (h) =>
    h
        .replace(/<[^>]+>/g, " ")
        .replace(/&#x27;/g, "'")
        .replace(/&#x2F;/g, "/")
        .replace(/&gt;/g, ">")
        .replace(/&lt;/g, "<")
        .replace(/&amp;/g, "&")
        .replace(/\s+/g, " ")
        .trim();

const SERVER_LIMITS = {
    minLoanAmount: 25000,
    minTermYears: FLOOR,
    maxTermYears: CEILING,
    minBirthDate: "1926-09-21",
    maxBirthDate: "2026-09-20",
    maxAgeAtPayoff: 75,
    maxEffortRatePct: 45,
    financingTypes: [
        { value: "aquisicao", label: "Aquisição" },
        { value: "transferencia", label: "Transferência (mudança de banco)" },
        { value: "medida_100", label: "Medida 100%" },
    ],
};

const form = (o = {}) => ({
    financing_type: "aquisicao",
    loan_amount: "180000",
    acquisition_value: "200000",
    term_years: "",
    birth_date_1: "",
    birth_date_2: "",
    ...o,
});

// A idade sai da data de nascimento contra o relógio do browser, por isso as
// datas dos casos abaixo são relativas a HOJE e não fixas.
const bornYearsAgo = (years) => {
    const d = new Date();
    d.setFullYear(d.getFullYear() - years);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
};

test("SimulationFields: o campo do prazo baixa o `max` E explica porquê", async () => {
    const Fields = await loadComponent("Components/CreditSimulator/SimulationFields.jsx");

    const h = html(Fields, {
        data: form({ birth_date_1: bornYearsAgo(50), term_years: "40" }),
        setData() {},
        limits: SERVER_LIMITS,
    });

    assert.match(h, /id="term_years"[^>]*max="25"/, "o campo passa a aceitar no máximo 25");
    const t = text(h);
    assert.match(t, /máximo é de 25 anos/, "e o ecrã diz o limite por extenso");
    assert.match(t, /terminaria aos 90 anos/, "com o número que o cliente usou");
    assert.match(t, /pago aos 75/);
    assert.match(h, /data-testid="term-age-warning"[^>]*text-red-700/, "o aviso é vermelho, não uma nota cinzenta");
});

test("SimulationFields: um prazo dentro do limite não levanta aviso nenhum", async () => {
    const Fields = await loadComponent("Components/CreditSimulator/SimulationFields.jsx");

    const h = html(Fields, {
        data: form({ birth_date_1: bornYearsAgo(50), term_years: "25" }),
        setData() {},
        limits: SERVER_LIMITS,
    });

    assert.doesNotMatch(h, /data-testid="term-age-warning"/);
    assert.match(text(h), /Entre 5 e 25 anos/);
});

test("SimulationFields: com 80 anos o ecrã diz que não é possível, em vez de «entre 5 e 0»", async () => {
    const Fields = await loadComponent("Components/CreditSimulator/SimulationFields.jsx");

    const h = html(Fields, {
        data: form({ birth_date_1: bornYearsAgo(80), term_years: "20" }),
        setData() {},
        limits: SERVER_LIMITS,
    });

    const t = text(h);
    assert.match(t, /não é possível simular/);
    assert.doesNotMatch(t, /Entre 5 e 0 anos/);
});

test("SimulationFields: o rendimento é só do simulador interno (RGPD)", async () => {
    const Fields = await loadComponent("Components/CreditSimulator/SimulationFields.jsx");
    const props = { data: form({ birth_date_1: bornYearsAgo(40) }), setData() {}, limits: SERVER_LIMITS };

    const publico = html(Fields, props);
    assert.doesNotMatch(publico, /id="income_1"/, "a página pública não pede rendimento");
    assert.doesNotMatch(publico, /id="income_2"/);
    assert.doesNotMatch(text(publico), /Taxa de esforço|taxa de esforço/);

    const interno = html(Fields, { ...props, showIncome: true });
    assert.match(interno, /id="income_1"/);
    assert.match(interno, /id="income_2"/);
    assert.match(text(interno), /limite 45%/);
});

test("SimulationFields: os três tipos de financiamento e o que cada um diz sobre os impostos", async () => {
    const Fields = await loadComponent("Components/CreditSimulator/SimulationFields.jsx");
    const base = { data: form({ birth_date_1: bornYearsAgo(40) }), setData() {}, limits: SERVER_LIMITS };

    const aq = html(Fields, base);
    assert.match(aq, /value="aquisicao"/);
    assert.match(aq, /value="transferencia"/);
    assert.match(aq, /value="medida_100"/);
    assert.match(text(aq), /inclui IMT e Imposto do Selo da compra/);

    for (const type of ["transferencia", "medida_100"]) {
        const h = html(Fields, { ...base, data: form({ financing_type: type, birth_date_1: bornYearsAgo(40) }) });
        assert.match(text(h), /Sem IMT nem Imposto do Selo da aquisição/, type);
    }
});

test("SimulationFields: sem `limits` do servidor não rebenta nem inventa um limite", async () => {
    const Fields = await loadComponent("Components/CreditSimulator/SimulationFields.jsx");

    assert.doesNotThrow(() => html(Fields, { data: form(), setData() {} }));
    const h = html(Fields, { data: form({ birth_date_1: bornYearsAgo(50), term_years: "40" }), setData() {} });
    // Sem teto do segurador, a idade continua a mandar: 75 − 50 = 25.
    assert.match(h, /id="term_years"[^>]*max="25"/);
});

// ---------------------------------------------------------------------------
// 3. A taxa de esforço no ecrã de resultados
// ---------------------------------------------------------------------------
//
// Os cenários são o FIXTURE do servidor (tests/fixtures/credit_simulator_scenarios.json,
// regenerado por este trabalho), não um objeto inventado: é a forma exata que
// a página recebe.

const FIXTURE = JSON.parse(readFileSync(join(root, "tests/fixtures/credit_simulator_scenarios.json"), "utf8"));
// O `taxa_esforco_label` vem JÁ ESCRITO do servidor desde a revisão do #348
// (é lá que vive o corte acima de 1 000%); a página só o desenha.
const withEffort = (rate, exceeds, label = `${rate.toFixed(1).replace(".", ",")}%`) =>
    FIXTURE.map((sc) => ({
        ...sc,
        taxa_esforco: rate,
        taxa_esforco_excede: exceeds,
        taxa_esforco_limite: 45,
        taxa_esforco_label: label,
    }));

const DISPLAY = { taegEnabled: true, taegIncludes: ["capital e juros"], showTotalCost: true };

test("SimulationResults: sem rendimento (público) não há linha de taxa de esforço", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const t = text(html(Results, { scenarios: FIXTURE, display: DISPLAY }));
    assert.doesNotMatch(t, /Taxa de esforço/, "nem um 0% enganador");
});

test("SimulationResults: um esforço confortável mostra-se sem alarme", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const h = html(Results, { scenarios: withEffort(30.5, false), display: DISPLAY });
    assert.match(text(h), /Taxa de esforço 30,5%/);
    assert.doesNotMatch(text(h), /acima de 45%/);
    assert.doesNotMatch(h, /bg-red-600/);
});

test("SimulationResults: um rendimento de 0,01 € não pinta «9156700,0%» no ecrã", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    // O que o servidor manda para um rendimento de 0,01 €: a percentagem
    // verdadeira no payload, e a frase cortada para o ecrã.
    const h = html(Results, { scenarios: withEffort(9156700.0, true, "> 1.000%"), display: DISPLAY });
    const t = text(h);

    assert.match(t, /Taxa de esforço > 1\.000%/);
    assert.doesNotMatch(t, /9156700/, "o número exato não vai para o ecrã: lê-se como uma avaria");
    assert.match(t, /acima de 45%/, "o aviso continua lá — é o que a Gestora precisa de ler");
});

test("SimulationResults: rendimento escrito a 0 diz porquê, em vez de a linha sumir", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const scenarios = FIXTURE.map((sc) => ({
        ...sc,
        taxa_esforco: null,
        taxa_esforco_label: null,
        taxa_esforco_nota: "Sem taxa de esforço: o rendimento indicado é 0 €.",
    }));

    const h = html(Results, { scenarios, display: DISPLAY });
    assert.match(h, /data-testid="effort-note"/);
    assert.match(text(h), /o rendimento indicado é 0 €/);
});

test("SimulationResults: acima de 45% assinala a vermelho — e mostra na mesma", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const h = html(Results, { scenarios: withEffort(62.3, true), display: DISPLAY });
    const t = text(h);

    // Decisão L&F: avisa, NÃO bloqueia — a simulação continua toda lá.
    assert.match(t, /Taxa de esforço 62,3%/);
    assert.match(t, /acima de 45%/);
    assert.match(t, /62,3% do rendimento indicado/);
    assert.match(h, /bg-red-600/, "a linha fica a vermelho");
    assert.match(t, /686,19/, "os números do cenário continuam no ecrã");
});

// ---------------------------------------------------------------------------
// 4. Os dois lados da regra, contra o MESMO ficheiro
// ---------------------------------------------------------------------------
//
// A revisão do #348: a aritmética vive em dois sítios (PHP e este módulo) e
// nada obrigava os dois a concordar. Agora obriga — Tests\Unit\
// CreditSimulatorServiceTest::test_the_age_rule_matches_the_cases_the_js_side_also_asserts
// lê este mesmo ficheiro. Mudar a regra de um lado só parte o teste do outro.

const SHARED = JSON.parse(readFileSync(join(root, "tests/fixtures/credit_term_by_age_cases.json"), "utf8"));

test("a regra da idade dá o mesmo que o servidor, caso a caso", () => {
    assert.ok(SHARED.cases.length > 0);

    for (const c of SHARED.cases) {
        const r = termLimitsByAge({
            birthDates: c.ages.map(bornYearsAgo),
            maxAgeAtPayoff: SHARED.maxAgeAtPayoff,
            maxTermYears: SHARED.ceiling,
            minTermYears: SHARED.floor,
        });

        assert.equal(r.maxTermByAge, c.maxTermByAge, `${c.nome} (limite pela idade)`);
        assert.equal(r.effectiveMaxTerm, c.effectiveMaxTerm, `${c.nome} (com o teto do segurador)`);
        assert.equal(r.impossible, c.impossible, `${c.nome} (não é possível simular?)`);
    }
});

// ---------------------------------------------------------------------------
// 5. LF-100280 — o aviso dos impostos descreve o imposto que EXISTE
// ---------------------------------------------------------------------------
//
// A validação em browser do #348 encontrou, num segundo sítio, o defeito que o
// M-A corrigiu na nota da TAEG: uma frase que nomeia encargos sem perguntar
// quais entraram no cenário. Numa transferência os impostos de escritura são só
// o Selo do CRÉDITO (1 080,00 € = 0,6% de 180 000), e a página mandava na mesma
// o cliente confirmar junto da Autoridade Tributária um IMT que nunca lhe foi
// cobrado — contradizendo o formulário do ecrã anterior, que diz «Sem IMT nem
// Imposto do Selo da aquisição».
//
// O aviso NÃO desaparece: passa a descrever o imposto que existe. As duas
// versões (confirmada pela L&F e por confirmar) são exercidas, porque as duas
// estavam erradas numa transferência.

// LF-100280 — o motivo acompanha o booleano: sem ele, «não entraram impostos da
// compra» é ambíguo entre a transferência e a aquisição sem valor de aquisição.
const withAcquisitionTaxes = (included, motivo = included ? null : "sem_compra") =>
    FIXTURE.map((sc) => ({
        ...sc,
        impostos_aquisicao_incluidos: included,
        impostos_aquisicao_motivo: motivo,
    }));

const DISPLAY_UNCONFIRMED = { ...DISPLAY, imtConfirmed: false };
const DISPLAY_CONFIRMED = { ...DISPLAY, imtConfirmed: true, imtConfirmedAt: "21/09/2026" };

test("SimulationResults: numa AQUISIÇÃO o aviso do IMT fica como estava", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const t = text(html(Results, { scenarios: withAcquisitionTaxes(true), display: DISPLAY_UNCONFIRMED }));
    assert.match(t, /IMT e Imposto do Selo são ESTIMATIVAS/);
    assert.match(t, /Autoridade Tributária/);
    assert.match(t, /IMT Jovem/, "as ressalvas de regime só fazem sentido onde há IMT");
});

test("SimulationResults: sem impostos da compra, o aviso deixa de falar de IMT", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const t = text(html(Results, { scenarios: withAcquisitionTaxes(false), display: DISPLAY_UNCONFIRMED }));

    // Continua a avisar — há um imposto (o Selo do crédito) e ele é estimado.
    assert.match(t, /ESTIMATIVA/, "o aviso não pode desaparecer: há um imposto para avisar");
    assert.match(t, /não há IMT nem Imposto do Selo da aquisição/);
    assert.match(t, /Selo do crédito/);

    // E deixa de mandar confirmar um IMT que ninguém cobrou.
    assert.doesNotMatch(t, /IMT e Imposto do Selo são ESTIMATIVAS/);
    assert.doesNotMatch(t, /Autoridade Tributária/);
    assert.doesNotMatch(t, /IMT Jovem|2\.ª habitação|Açores e Madeira/);
});

test("SimulationResults: a versão CONFIRMADA pela L&F também não anuncia IMT numa transferência", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const comprou = text(html(Results, { scenarios: withAcquisitionTaxes(true), display: DISPLAY_CONFIRMED }));
    assert.match(comprou, /Tabela de IMT e taxas de Imposto do Selo confirmadas pela L&F em 21\/09\/2026/);

    const transferiu = text(html(Results, { scenarios: withAcquisitionTaxes(false), display: DISPLAY_CONFIRMED }));
    assert.match(transferiu, /Taxas de Imposto do Selo confirmadas pela L&F em 21\/09\/2026/);
    assert.doesNotMatch(transferiu, /Tabela de IMT/, "não há tabela de IMT a confirmar quando não há IMT");
    assert.match(transferiu, /não há IMT nem Imposto do Selo da aquisição/);
});

test("SimulationResults: sem a chave no payload, o aviso do IMT mantém-se (comportamento antigo)", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    // Uma sessão aberta antes do deploy não traz `impostos_aquisicao_incluidos`.
    // Avisar a mais sobre um imposto que existe é inofensivo; avisar sobre um
    // que não existe é o defeito — por isso o default é o aviso completo.
    const semChave = FIXTURE.map(({ impostos_aquisicao_incluidos, ...rest }) => rest);
    const t = text(html(Results, { scenarios: semChave, display: DISPLAY_UNCONFIRMED }));

    assert.match(t, /IMT e Imposto do Selo são ESTIMATIVAS/);
});

test("SimulationResults: a LINHA dos impostos também não nomeia um IMT que não entrou", async () => {
    // O terceiro sítio do mesmo defeito, e o que explica porque escapou: a
    // linha dos custos únicos só existe nas vistas «1º Mês» e «Até fim do
    // empréstimo», e a vista por defeito é a mensal. Trocar de vista é um
    // clique, que o render estático não dá — por isso o rótulo é testado pela
    // função que o decide.
    const { simulatorExpenseRowLabel } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");

    const base = "Impostos de escritura (IMT + Selo)";
    const final = "Impostos de escritura (IMT + Selo) (uma vez, na escritura)";

    // Com compra, fica tudo como está.
    assert.equal(simulatorExpenseRowLabel(base, true), base);
    assert.equal(simulatorExpenseRowLabel(final, true), final);

    // Sem compra, a linha não nomeia o IMT — nas duas vistas.
    assert.equal(simulatorExpenseRowLabel(base, false), "Impostos de escritura (Selo do crédito)");
    assert.equal(
        simulatorExpenseRowLabel(final, false),
        "Impostos de escritura (Selo do crédito) (uma vez, na escritura)",
        "a vista «Até fim do empréstimo» acrescenta um sufixo ao rótulo"
    );

    // E não toca em mais nenhuma linha.
    for (const outra of ["Seguro de Vida", "DPA (Documento particular autenticado)", "Custos Contratuais"]) {
        assert.equal(simulatorExpenseRowLabel(outra, false), outra, outra);
    }
    assert.doesNotThrow(() => simulatorExpenseRowLabel(undefined, false));
});

test("SimulationResults: a vista por defeito (mensal) não mostra a linha dos impostos", async () => {
    // Fixa a razão por que o defeito escapou, para que deixar de ser verdade se
    // note: se um dia a linha passar a aparecer na vista por defeito, o teste
    // acima deixa de ser a única cobertura e este avisa.
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const t = text(html(Results, { scenarios: withAcquisitionTaxes(false), display: DISPLAY_UNCONFIRMED }));
    assert.doesNotMatch(t, /Impostos de escritura/);
});

// ---------------------------------------------------------------------------
// 6. LF-100280 (revisão do #349) — o gémeo INVERTIDO
// ---------------------------------------------------------------------------
//
// Uma AQUISIÇÃO sem valor de aquisição (o campo é opcional) também não tem
// impostos da compra no número — mas a compra existe e o imposto é devido.
// Dizer-lhe «não há compra de imóvel a tributar» é uma afirmação sobre a
// obrigação fiscal do cliente, e é falsa: perde a ressalva do IMT e ainda ouve
// uma negação, um ecrã depois de o formulário lhe dizer «Aquisição: inclui IMT
// e Imposto do Selo da compra».

test("SimulationResults: aquisição sem valor NÃO ouve que não há compra a tributar", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const t = text(html(Results, { scenarios: withAcquisitionTaxes(false, "sem_valor"), display: DISPLAY_UNCONFIRMED }));

    assert.doesNotMatch(t, /não há compra de imóvel a tributar/, "isto é falso para quem está a comprar");

    // Continua a avisar, e diz PORQUÊ não há estimativa.
    assert.match(t, /NÃO estão estimados/);
    assert.match(t, /Não indicou o valor de aquisição/);
    // E não deixa o cliente pensar que não deve nada.
    assert.match(t, /são devidos e acrescem a estes valores/);
    assert.match(t, /Autoridade Tributária/, "o caminho para confirmar mantém-se");
});

test("SimulationResults: aquisição sem valor, ramo confirmado pela L&F", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const t = text(html(Results, { scenarios: withAcquisitionTaxes(false, "sem_valor"), display: DISPLAY_CONFIRMED }));

    assert.doesNotMatch(t, /não há compra de imóvel a tributar/);
    assert.match(t, /NÃO estão estimados/);
    assert.match(t, /são devidos e acrescem a estes valores/);
});

test("SimulationResults: sem motivo declarado, fica a ressalva COMPLETA do IMT", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    // O lado seguro: avisar a mais sobre um imposto que existe é inofensivo;
    // negar um que existe não é. Cobre uma sessão aberta antes do deploy e o
    // caso teórico da compra com valor cujos impostos dão zero.
    const semMotivo = FIXTURE.map((sc) => ({
        ...sc,
        impostos_aquisicao_incluidos: false,
        impostos_aquisicao_motivo: null,
    }));

    const t = text(html(Results, { scenarios: semMotivo, display: DISPLAY_UNCONFIRMED }));
    assert.match(t, /IMT e Imposto do Selo são ESTIMATIVAS/);
    assert.doesNotMatch(t, /não há compra de imóvel a tributar/);
});

test("SimulationResults: os três motivos dão três frases diferentes", async () => {
    const Results = await loadComponent("Components/CreditSimulator/SimulationResults.jsx");

    const frases = ["sem_compra", "sem_valor", null].map((motivo) =>
        text(html(Results, { scenarios: withAcquisitionTaxes(false, motivo), display: DISPLAY_UNCONFIRMED }))
    );

    assert.equal(new Set(frases).size, 3, "cada motivo tem de dizer uma coisa diferente");
    assert.match(frases[0], /não há compra de imóvel a tributar/);
    assert.match(frases[1], /Não indicou o valor de aquisição/);
    assert.match(frases[2], /IMT e Imposto do Selo são ESTIMATIVAS/);
});
