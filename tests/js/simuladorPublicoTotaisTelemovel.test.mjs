// LF-100420 — simulador de crédito público: totais, grafia do dinheiro, rótulo
// da prestação nas vistas escaladas e tabela legível no telemóvel.
//
// A validação de 29/09 em dev (SIMULADOR-CREDITO-DEV.md) encontrou:
//   1. a 390 px a coluna dos valores ficava fora do ecrã (tabela com
//      `min-w-[420px]` dentro de um `overflow-x-auto`);
//   2. «Despesas Totais», «Despesas recorrentes» e «Custo total da operação»
//      SEMPRE vazios: o Multirriscos nunca é cotado na página pública e a regra
//      «branco ≠ 0» suprimia todos os totais que o incluem;
//   3. «Mensalidade (período inicial)» ao lado da soma das 360 prestações;
//   4. «200000,00€» na tabela contra «200 000 €» no resumo.
//
// Os cenários são o FIXTURE do servidor (tests/fixtures/credit_simulator_scenarios.json,
// com `multirriscos: ""`, exatamente o que a página pública recebe).
//
//   node --test tests/js/simuladorPublicoTotaisTelemovel.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { build } from "esbuild";
import { renderToStaticMarkup } from "react-dom/server";
import React from "react";

import { simBuildView, simScenarioFromBackend } from "../../resources/js/lib/simulationMap.js";
import { formatEuros } from "../../resources/js/lib/realEstateProcess.js";

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, "..", "..");
const FIXTURE = JSON.parse(readFileSync(join(root, "tests/fixtures/credit_simulator_scenarios.json"), "utf8"));
const NBSP = "\u00a0";

async function loadModule(relPath) {
    const cache = join(root, "node_modules", ".cache", "lf-js-tests");
    mkdirSync(cache, { recursive: true });
    const dir = mkdtempSync(join(cache, "simpub-"));
    const stub = join(dir, "inertia-stub.js");
    writeFileSync(
        stub,
        // O bloco de informação ao consumidor (CreditIntermediationDisclosure) lê
        // os dados do intermediário das props partilhadas; aqui basta que existam.
        "const ci = new Proxy({}, { get: (_, k) => (k === Symbol.toPrimitive ? undefined : 'x') });" +
            "export const router = {}; export const usePage = () => ({ props: { creditIntermediary: ci } }); export const Link = () => null; export const Head = () => null; export const useForm = () => ({});"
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
    return import(pathToFileURL(out).href);
}

const html = (Component, props) => renderToStaticMarkup(React.createElement(Component, props));
const text = (h) =>
    h
        .replace(/<[^>]+>/g, " ")
        .replace(/&#x27;/g, "'")
        .replace(/&amp;/g, "&")
        // Só espaços normais: o `\s` do JS apanha o espaço inquebrável, que é
        // precisamente o separador que este teste afirma.
        .replace(/[ \t\r\n]+/g, " ")
        .trim();

// A página pública com o custo total LIGADO e a TAEG desligada (o estado que
// a validação encontrou).
const DISPLAY = { taegEnabled: false, showTotalCost: true };
const fixa = () => FIXTURE.find((s) => s.type === "fixa");
const mappedFixa = () => simScenarioFromBackend(fixa(), fixa().banks[0].loan_amount);

// ---------------------------------------------------------------------------
// Grafia do dinheiro: 4 E 6 dígitos (o pt-PT do Intl não agrupa 4 dígitos)
// ---------------------------------------------------------------------------

test("formatEuros agrupa 4 e 6 dígitos da mesma maneira", () => {
    assert.equal(formatEuros(8189.16, ""), `8${NBSP}189,16${NBSP}€`);
    assert.equal(formatEuros(200000, ""), `200${NBSP}000,00${NBSP}€`);
});

// ---------------------------------------------------------------------------
// A biblioteca: totais sem as linhas excluídas, e a dizer quais foram
// ---------------------------------------------------------------------------

test("sem exclusões o total continua suprimido (o Mapa da GC não muda)", () => {
    const t = simBuildView(mappedFixa(), "final");
    const custo = t.totalRows.find((r) => r.label === "Custo total da operação");
    assert.equal(custo.values[0], "", "o branco do Multirriscos continua a suprimir o total do Mapa");
    assert.deepEqual(custo.excluded, []);
    // A grafia por defeito é a do Mapa (é o que o editor grava nas células).
    assert.equal(t.expenseRows.find((r) => r.label === "Valor do empréstimo").values[0], "150000,00€");
});

test("vista Até fim: com o Multirriscos excluído os três totais são números, e dizem o que falta", async () => {
    const { simulatorTotalsExclusions, simulatorTotalRowLabel } = await loadModule(
        "Components/CreditSimulator/SimulationResults.jsx"
    );
    const t = simBuildView(mappedFixa(), "final", {
        excludeFromTotals: simulatorTotalsExclusions(false),
        formatMoney: (n) => formatEuros(n, ""),
    });
    const byLabel = Object.fromEntries(
        t.totalRows.map((r) => [simulatorTotalRowLabel(r.label, r.excluded), r.values[0]])
    );

    // Âncora positiva: os literais da paridade PHP/JS (682,43 × 12 × 30 e
    // + 1 000 + 700 + 6 042,04), agora com a grafia pt-PT.
    assert.deepEqual(byLabel, {
        "Despesas recorrentes (período completo, sem multirriscos)": `245${NBSP}674,80${NBSP}€`,
        "Custos de escritura, impostos incluídos (uma vez)": `7${NBSP}742,04${NBSP}€`,
        "Custo total da operação (sem multirriscos)": `253${NBSP}416,84${NBSP}€`,
    });
    // Nenhuma linha vazia.
    assert.ok(t.totalRows.every((r) => r.values[0] !== ""));
    assert.equal(t.incomplete.length, 0);
});

test("seguro de vida em falta: sai também do total, e o rótulo di-lo", async () => {
    const { simulatorTotalsExclusions, simulatorTotalRowLabel } = await loadModule(
        "Components/CreditSimulator/SimulationResults.jsx"
    );
    const sc = fixa();
    const noLife = simScenarioFromBackend(
        { ...sc, banks: sc.banks.map((b) => ({ ...b, seguro_vida: "" })) },
        sc.banks[0].loan_amount
    );
    const t = simBuildView(noLife, "mensal", {
        excludeFromTotals: simulatorTotalsExclusions(true),
        formatMoney: (n) => formatEuros(n, ""),
    });
    const [row] = t.totalRows;
    assert.equal(simulatorTotalRowLabel(row.label, row.excluded), "Despesas Totais (sem seguro de vida nem multirriscos)");
    assert.equal(row.values[0], `656,93${NBSP}€`, "só a prestação");
});

test("a prestação nas vistas escaladas chama-se pelo que o número é (só no simulador)", async () => {
    const { simulatorPrestacaoRowLabel } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    const rowOf = (view) => simBuildView(mappedFixa(), view).expenseRows.find((r) => r.label.startsWith("Mensalidade"));

    // O número da vista Até fim é mesmo a soma (656,93 × 12 × 30)…
    assert.equal(rowOf("final").values[0], "236494,80€");
    // …e o simulador nomeia-o assim.
    assert.equal(simulatorPrestacaoRowLabel(rowOf("mensal").label, "mensal"), "Mensalidade (período inicial)");
    assert.equal(
        simulatorPrestacaoRowLabel(rowOf("anual").label, "anual"),
        "Soma das mensalidades de um ano (ao valor do período inicial)"
    );
    assert.equal(
        simulatorPrestacaoRowLabel(rowOf("final").label, "final"),
        "Soma das mensalidades até ao fim do prazo (ao valor do período inicial)"
    );
    // O Mapa da GC, o PDF e a Escolha do Banco (simBuildView sem opções)
    // continuam com o rótulo deles.
    assert.equal(rowOf("final").label, "Mensalidade (período inicial)");
});

// ---------------------------------------------------------------------------
// O componente, como a página pública o desenha
// ---------------------------------------------------------------------------

test("página pública (vista Mensal): o total aparece, com o que lhe falta, e em pt-PT", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    const h = html(Results, { scenarios: FIXTURE, display: DISPLAY });
    const t = text(h);

    // Cenário 0 = variável 6M: 686,19 + 25,50 = 711,69.
    assert.match(t, /Despesas Totais \(sem multirriscos\) 711,69 €/);
    assert.match(t, /Valor de Aquisição 200 000,00 €/);
    assert.doesNotMatch(t, /\d{4},\d{2}€/, "nenhum valor na grafia do Mapa («200000,00€»)");

    // Nenhuma caixa de total vazia.
    const totals = [...h.matchAll(/data-testid="sim-total"[^>]*>([^<]*)</g)].map((m) => m[1]);
    assert.ok(totals.length >= 1, "há pelo menos uma linha de total");
    assert.ok(totals.every((v) => v.trim() !== ""), `total vazio: ${JSON.stringify(totals)}`);
});

test("telemóvel: as linhas empilham abaixo de sm e nada tem largura mínima fixa", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    const h = html(Results, { scenarios: FIXTURE, display: DISPLAY });

    const rows = [...h.matchAll(/<div data-testid="sim-row" class="([^"]*)"/g)].map((m) => m[1]);
    assert.ok(rows.length >= 6, `linhas encontradas: ${rows.length}`);
    for (const cls of rows) {
        const tokens = cls.split(/\s+/);
        assert.ok(tokens.includes("grid-cols-1"), `uma coluna no telemóvel: ${cls}`);
        assert.ok(tokens.includes("sm:grid-cols-3"), `lado a lado a partir de sm: ${cls}`);
    }
    assert.doesNotMatch(h, /min-w-\[/, "uma largura mínima fixa volta a empurrar os valores para fora do ecrã");
    assert.doesNotMatch(h, /overflow-x-auto/, "nada a deslizar para o lado");
});

// ---------------------------------------------------------------------------
// Os casos em que o total perde uma parcela
// ---------------------------------------------------------------------------

const withBank = (patch, extra = {}) =>
    FIXTURE.map((sc) => ({ ...sc, ...extra, banks: sc.banks.map((b) => ({ ...b, ...patch })) }));
const totalBoxes = (h) => [...h.matchAll(/data-testid="sim-total"[^>]*>([^<]*)</g)].map((m) => m[1]);

test("componente: sem cotação do seguro de vida o total aparece sem ele, e di-lo", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    const t = text(html(Results, { scenarios: withBank({ seguro_vida: "" }), display: DISPLAY }));

    // Cenário 0 sem o seguro: só os 686,19 da prestação.
    assert.match(t, /Despesas Totais \(sem seguro de vida nem multirriscos\) 686,19\u00a0€/);
    assert.match(t, /Seguro de Vida indicativo indisponível/);
    assert.match(t, /Os totais apresentados não incluem o seguro de vida/);
});

test("componente: com o segurador em baixo (flag global) o total é o mesmo que sem prémio", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    const t = text(html(Results, { scenarios: FIXTURE, insuranceUnavailable: true, display: DISPLAY }));

    assert.match(t, /Despesas Totais \(sem seguro de vida nem multirriscos\) 686,19\u00a0€/);
});

test("componente: um total incalculável não se desenha (nunca uma caixa vazia)", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    // Âncora: com o cenário normal há uma caixa de total, e tem valor.
    assert.deepEqual(totalBoxes(html(Results, { scenarios: FIXTURE, display: DISPLAY })), [`711,69${NBSP}€`]);

    // Sem prestação não há total mensal possível.
    const h = html(Results, { scenarios: withBank({ prestacao: "" }), display: DISPLAY });
    assert.match(text(h), /Seguro de Vida 25,50\u00a0€/, "o resto da tabela continua lá");
    assert.deepEqual(totalBoxes(h), [], "a linha do total sai, em vez de ficar vazia");
});

test("aquisição sem valor: o total que inclui os impostos diz que lhe faltam os da compra", async () => {
    const { simulatorTotalsExclusions, simulatorTotalRowLabel, SEM_IMPOSTOS_DA_COMPRA } = await loadModule(
        "Components/CreditSimulator/SimulationResults.jsx"
    );
    const t = simBuildView(mappedFixa(), "final", { excludeFromTotals: simulatorTotalsExclusions(false) });
    const label = (name) => {
        const row = t.totalRows.find((r) => r.label === name);
        return simulatorTotalRowLabel(
            row.label,
            row.excluded,
            row.keys.includes("impostosEscritura") ? [SEM_IMPOSTOS_DA_COMPRA] : []
        );
    };
    assert.equal(label("Custo total da operação"), "Custo total da operação (sem multirriscos nem IMT e Imposto do Selo da compra)");
    assert.equal(
        label("Custos de escritura, impostos incluídos (uma vez)"),
        "Custos de escritura, impostos incluídos (uma vez, sem IMT e Imposto do Selo da compra)"
    );
    // As despesas recorrentes não dependem dos impostos.
    assert.equal(label("Despesas recorrentes (período completo)"), "Despesas recorrentes (período completo, sem multirriscos)");
});

test("componente, vista Mensal numa aquisição sem valor: o rótulo não fala de impostos que o total não inclui", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    // Na vista Mensal o total não inclui impostos: o rótulo NÃO pode falar deles.
    const t = text(
        html(Results, {
            scenarios: withBank(
                { valor_aquisicao: "" },
                { impostos_aquisicao_incluidos: false, impostos_aquisicao_motivo: "sem_valor" }
            ),
            display: DISPLAY,
        })
    );
    assert.match(t, /Despesas Totais \(sem multirriscos\) 711,69\u00a0€/);
    assert.match(t, /NÃO estão estimados nesta simulação/);
});

test("componente, vista Até fim: prestação somada com o rótulo certo, totais completos e rotulados", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    const h = html(Results, { scenarios: FIXTURE, display: DISPLAY, initialView: "final" });
    const t = text(h);

    // Cenário 0: 686,19 × 360 = 247 028,40; + seguro 25,50 × 360 = 256 208,40;
    // + 1 000 + 700 + 6 042,04 de escritura = 263 950,44.
    assert.match(t, /Soma das mensalidades até ao fim do prazo \(ao valor do período inicial\) 247\u00a0028,40\u00a0€/);
    assert.doesNotMatch(t, /Mensalidade \(período inicial\)/);
    assert.match(t, /Despesas recorrentes \(período completo, sem multirriscos\) 256\u00a0208,40\u00a0€/);
    assert.match(t, /Custo total da operação \(sem multirriscos\) 263\u00a0950,44\u00a0€/);
    assert.equal(totalBoxes(h).length, 3);
    assert.ok(totalBoxes(h).every((v) => v.trim() !== ""));
});

test("componente, vista Até fim numa aquisição sem valor: o custo total diz que faltam os impostos da compra", async () => {
    const { default: Results } = await loadModule("Components/CreditSimulator/SimulationResults.jsx");
    const scenarios = withBank(
        { valor_aquisicao: "" },
        { impostos_aquisicao_incluidos: false, impostos_aquisicao_motivo: "sem_valor" }
    );
    const t = text(html(Results, { scenarios, display: DISPLAY, initialView: "final" }));

    assert.match(t, /Custo total da operação \(sem multirriscos nem IMT e Imposto do Selo da compra\) \d/);
    assert.match(t, /Despesas recorrentes \(período completo, sem multirriscos\) \d/);
});

// ---------------------------------------------------------------------------
// O resumo do topo da página usa a mesma grafia
// ---------------------------------------------------------------------------

test("página de resultados: o resumo usa formatEuros (4 e 6 dígitos agrupados)", async () => {
    globalThis.route = () => "#";
    const { default: Page } = await loadModule("Pages/Public/SimularCreditoResultados.jsx");
    const h = html(Page, {
        inputs: { loan_amount: 180000, term_years: 30, acquisition_value: 8500 },
        financingTypeLabel: "Aquisição",
        scenarios: FIXTURE,
        display: DISPLAY,
    });
    const summary = text(h.slice(h.indexOf('data-testid="simulation-summary"')));

    assert.match(summary, /Montante do empréstimo 180\u00a0000,00\u00a0€/);
    // 8 500 é o caso que o Intl pt-PT deixava «8500»: tem de sair agrupado.
    assert.match(summary, /Valor de aquisição 8\u00a0500,00\u00a0€/);
});

