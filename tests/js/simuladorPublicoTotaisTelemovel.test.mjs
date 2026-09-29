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

test("a prestação nas vistas escaladas chama-se pelo que o número é", () => {
    const label = (view) => simBuildView(mappedFixa(), view).expenseRows.find((r) => r.label.startsWith("Mensalidade")).label;
    assert.equal(label("mensal"), "Mensalidade (período inicial)");
    assert.equal(label("anual"), "Mensalidades de um ano (período inicial)");
    assert.equal(label("final"), "Mensalidades até ao fim do prazo (à do período inicial)");
    // E o número ao lado é mesmo a soma (656,93 × 12 × 30).
    const final = simBuildView(mappedFixa(), "final").expenseRows.find((r) => r.label.startsWith("Mensalidades até"));
    assert.equal(final.values[0], "236494,80€");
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
