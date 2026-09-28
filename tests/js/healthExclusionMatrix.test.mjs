// LF-100172 / LF-100173 §5 — a matriz de exclusões da Real Vida.
//
// A seleção de opcionais NUNCA sai do browser: é estado React local que soma
// linhas `premioTotal` para mostrar um preço, sem pedido nenhum. Nada a jusante
// pode recusar uma combinação impossível. Na validação em browser o ecrã
// segurou «Estomatologia 500 €» E «Dentinet» ao mesmo tempo e mostrou 41,01 € —
// uma apólice que a Real Vida não vende. Estas asserções são a única defesa.
//
// A matriz foi transcrita a 02/09/2026 do código do simulador da própria Real
// Vida (o site deles publica um build de desenvolvimento) e está em
// ProjectsTasks/lf-seguros/LF-100173.md §5. Falta a CONFIRMAÇÃO ESCRITA deles
// (§8, pergunta 2).
//
//   node tests/js/healthExclusionMatrix.test.mjs

import {
    toggleHealthOption,
    optionCategory,
    healthExclusionGroups,
    healthDependencies,
} from "../../resources/js/lib/healthOptionSelection.js";
import { loadComponent, renderPage } from "./renderPage.mjs";

let failures = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error("  FAIL:", msg);
        failures++;
    } else {
        console.log("  ok:", msg);
    }
}
const sorted = (set) => Array.from(set).sort();
const pick = (...keys) => keys.reduce((s, k) => toggleHealthOption(s, k), new Set());

// As opcionais que cada plano OFERECE. Nos planos 40 e 41 são as do inventário
// de respostas da API (LF-100173 §2.1); o Simples não traz 17 nem 36.
//
// O TOTAL É A EXCEÇÃO, e é uma correção, não uma omissão: a API devolve lá as
// mesmas 10 do Completo, mas oito delas já estão pagas pelo prémio do Total e
// deixaram de ser oferecidas (LF-100173 §8 pergunta 4;
// `healthIncludedCoverages`, e a prova em `healthTotalIncluidas.test.mjs`).
// Escrever aqui as 10 punha este ficheiro a testar exclusões entre linhas que
// ninguém pode marcar.
const OPCIONAIS = {
    40: ["40-4-0", "40-23-0", "40-42-0", "40-46-0", "40-43-250", "40-43-500", "40-45-0"],
    41: ["41-4-0", "41-23-0", "41-17-0", "41-36-0", "41-42-1000", "41-42-2000", "41-46-0", "41-43-250", "41-43-500", "41-45-0"],
    42: ["42-43-250", "42-43-500", "42-45-0"],
};

// E o que a API DEVOLVE, que no Total não é a mesma coisa. O fixture do ecrã, lá
// em baixo, usa esta lista: é ela que põe o componente perante o problema real.
const OPCIONAIS_DA_API = {
    ...OPCIONAIS,
    42: ["42-4-0", "42-23-0", "42-17-0", "42-36-0", "42-42-1000", "42-42-2000", "42-46-0", "42-43-250", "42-43-500", "42-45-0"],
};

// ---------------------------------------------------------------------------
console.log("\n# A matriz corresponde ao que está no cartão");
// ---------------------------------------------------------------------------
assert(
    JSON.stringify(healthExclusionGroups[40]) ===
        JSON.stringify([["40-42-0", "40-46-0", "40-4-0"], ["40-45-0", "40-43-250", "40-43-500"]]),
    "Simples (40): [42, 46, 4] e [45, 43_250, 43_500]",
);
assert(
    JSON.stringify(healthExclusionGroups[41]) ===
        JSON.stringify([["41-42-1000", "41-42-2000", "41-46-0", "41-4-0"], ["41-45-0", "41-43-250", "41-43-500"]]),
    "Completo (41): [42_1000, 42_2000, 46, 4] e [45, 43_250, 43_500]",
);
assert(
    JSON.stringify(healthExclusionGroups[42]) === JSON.stringify([["42-45-0", "42-43-250", "42-43-500"]]),
    "Total (42): só [45, 43_250, 43_500]",
);
assert(
    JSON.stringify(healthDependencies) === JSON.stringify({ "41-36-0": ["41-42-2000"] }),
    "uma só dependência: 36 exige 42_2000, no Completo",
);
// Toda a chave escrita na matriz tem de ser uma opcional que a API devolve
// nesse plano — senão a regra está escrita para uma linha que ninguém vê.
for (const [plano, grupos] of Object.entries(healthExclusionGroups)) {
    for (const grupo of grupos) {
        for (const chave of grupo) {
            assert(OPCIONAIS[plano].includes(chave), `${chave} é uma opcional real do plano ${plano}`);
        }
    }
}

// ---------------------------------------------------------------------------
console.log("\n# CONTROLO POSITIVO — combinações legais continuam a poder ser marcadas");
// Sem isto, uma função que limpasse TUDO passaria em todos os testes de exclusão.
// ---------------------------------------------------------------------------
const legal40 = pick("40-23-0", "40-42-0", "40-43-500");
assert(sorted(legal40).join(",") === "40-23-0,40-42-0,40-43-500", "Simples: Internacional + Ambulatório + Estomatologia 500 coexistem");

const legal41 = pick("41-17-0", "41-23-0", "41-42-2000", "41-36-0", "41-45-0");
assert(legal41.size === 5, `Completo: as cinco coberturas compatíveis coexistem (vi ${sorted(legal41).join(",")})`);

// No Total só há duas escolhas e são exclusivas entre si — a última ganha.
const legal42 = pick("42-43-250");
assert(legal42.size === 1 && legal42.has("42-43-250"), `Total: Estomatologia 250 marca-se (vi ${sorted(legal42).join(",")})`);

// Varredura: para cada plano, QUALQUER par que a matriz não proíba tem de
// coexistir. (36 fica de fora — arrasta uma dependência e tem secção própria.)
let paresLegais = 0;
let paresIlegais = 0;
for (const [plano, chaves] of Object.entries(OPCIONAIS)) {
    const grupos = healthExclusionGroups[plano] || [];
    const sweep = chaves.filter((k) => !healthDependencies[k]);
    for (let i = 0; i < sweep.length; i++) {
        for (let j = i + 1; j < sweep.length; j++) {
            const [a, b] = [sweep[i], sweep[j]];
            const mesmaCategoria = optionCategory(a) === optionCategory(b);
            const mesmoGrupo = grupos.some((g) => g.includes(a) && g.includes(b));
            const s = pick(a, b);
            if (mesmaCategoria || mesmoGrupo) {
                paresIlegais++;
                if (!(s.size === 1 && s.has(b))) {
                    assert(false, `${a} + ${b} devia ser exclusivo (deu ${sorted(s).join(",")})`);
                }
            } else {
                paresLegais++;
                if (!(s.size === 2 && s.has(a) && s.has(b))) {
                    assert(false, `${a} + ${b} devia coexistir (deu ${sorted(s).join(",")})`);
                }
            }
        }
    }
}
assert(paresLegais > 0 && paresIlegais > 0, `varredura de pares: ${paresLegais} legais e ${paresIlegais} exclusivos, nos três planos`);
assert(true, `os ${paresLegais} pares legais coexistem e os ${paresIlegais} exclusivos limpam-se`);

// ---------------------------------------------------------------------------
console.log("\n# Grupo Ambulatório / Consultas / Morte por Acidente");
// «A cobertura de Ambulatório em Caso de Acidente não pode ser subscrita em
// simultâneo com a cobertura de Ambulatório»; «Ambulatório Consultas —
// disponível apenas na Rede».
// ---------------------------------------------------------------------------
// Simples: o Ambulatório tem um só capital, e a API manda capital 0.
assert(sorted(pick("40-42-0", "40-46-0")).join(",") === "40-46-0", "Simples: Consultas limpa Ambulatório");
assert(sorted(pick("40-46-0", "40-4-0")).join(",") === "40-4-0", "Simples: Morte por Acidente limpa Consultas");
assert(sorted(pick("40-4-0", "40-42-0")).join(",") === "40-42-0", "Simples: Ambulatório limpa Morte por Acidente");

// Completo: os DOIS capitais de Ambulatório estão dentro do mesmo grupo.
assert(sorted(pick("41-42-1000", "41-46-0")).join(",") === "41-46-0", "Completo: Consultas limpa Ambulatório 1.000");
assert(sorted(pick("41-42-2000", "41-46-0")).join(",") === "41-46-0", "Completo: Consultas limpa Ambulatório 2.000");
assert(sorted(pick("41-4-0", "41-42-2000")).join(",") === "41-42-2000", "Completo: Ambulatório 2.000 limpa Morte por Acidente");
assert(sorted(pick("41-46-0", "41-4-0")).join(",") === "41-4-0", "Completo: Morte por Acidente limpa Consultas");

// É POR PLANO: o grupo do Simples usa 42-0, o do Completo 42-1000/42-2000. Uma
// regra global escrita com as chaves do Completo não apanharia o Simples.
assert(
    sorted(pick("40-42-0", "41-46-0")).join(",") === "40-42-0,41-46-0",
    "planos diferentes não se limpam um ao outro",
);

// Total: FECHADO a 23/09/2026. A matriz deles não tinha este grupo no Total
// porque o ecrã deles nunca desenha estas linhas lá — e agora o nosso também
// não: já vêm no prémio. A pergunta não era «que exclusões faltam no Total»,
// era «porque é que estas coberturas estão à venda no Total».
assert(
    pick("42-42-2000", "42-46-0").size === 0,
    "FECHADO — no Total, nem Ambulatório nem Consultas se marcam: já estão incluídas",
);

// ---------------------------------------------------------------------------
console.log("\n# Grupo Dentinet / Estomatologia — o bug reportado");
// ---------------------------------------------------------------------------
for (const plano of [40, 41, 42]) {
    const s = pick(`${plano}-43-500`, `${plano}-45-0`);
    assert(
        s.size === 1 && s.has(`${plano}-45-0`),
        `plano ${plano}: Dentinet limpa Estomatologia 500 (a combinação de 41,01 € deixa de existir)`,
    );
    const t = pick(`${plano}-45-0`, `${plano}-43-250`);
    assert(t.size === 1 && t.has(`${plano}-43-250`), `plano ${plano}: Estomatologia 250 limpa Dentinet`);
    const u = pick(`${plano}-43-250`, `${plano}-43-500`);
    assert(u.size === 1 && u.has(`${plano}-43-500`), `plano ${plano}: os dois capitais de Estomatologia continuam exclusivos`);
}

// ---------------------------------------------------------------------------
console.log("\n# Dependência 36 → 42_2000 (Reforço de Ambulatório por Doenças Graves)");
// «O Reforço de capital de Ambulatório por Doenças Graves apenas disponível na
// opção 2 000 € Ambulatório – Capital».
// ---------------------------------------------------------------------------
assert(
    sorted(pick("41-36-0")).join(",") === "41-36-0,41-42-2000",
    "marcar o Reforço marca automaticamente Ambulatório 2.000",
);
assert(
    sorted(pick("41-42-1000", "41-36-0")).join(",") === "41-36-0,41-42-2000",
    "marcar o Reforço troca Ambulatório 1.000 por 2.000",
);
assert(
    sorted(toggleHealthOption(pick("41-36-0"), "41-42-2000")).join(",") === "",
    "desmarcar Ambulatório 2.000 desmarca o Reforço",
);
assert(
    sorted(toggleHealthOption(pick("41-36-0"), "41-36-0")).join(",") === "41-42-2000",
    "desmarcar o Reforço deixa Ambulatório 2.000 — a dependência só puxa num sentido",
);
assert(
    sorted(toggleHealthOption(pick("41-36-0"), "41-42-1000")).join(",") === "41-42-1000",
    "trocar para Ambulatório 1.000 (mesma categoria) faz cair o Reforço",
);
assert(
    sorted(toggleHealthOption(pick("41-36-0"), "41-46-0")).join(",") === "41-46-0",
    "escolher Consultas limpa Ambulatório 2.000 pelo grupo — e o Reforço cai com ele",
);
assert(
    sorted(toggleHealthOption(pick("41-17-0", "41-23-0", "41-36-0"), "41-4-0")).join(",") === "41-17-0,41-23-0,41-4-0",
    "a queda do Reforço não arrasta coberturas sem relação com ele",
);
// O Reforço do Total não precisa de dependência nenhuma: não se compra lá.
assert(
    pick("42-36-0").size === 0,
    "FECHADO — no Total o Reforço não se marca de todo: vem no prémio (1.500 €)",
);

// ---------------------------------------------------------------------------
console.log("\n# Sem exclusão para 17 e 23; e a pureza da função");
// ---------------------------------------------------------------------------
for (const livre of ["41-17-0", "41-23-0"]) {
    for (const outra of OPCIONAIS[41]) {
        if (outra === livre || healthDependencies[outra]) continue;
        const s = pick(outra, livre);
        assert(s.size === 2, `${livre} coexiste com ${outra} (a matriz não os exclui)`);
    }
}
const entrada = new Set(["41-45-0"]);
const saida = toggleHealthOption(entrada, "41-43-500");
assert(entrada.size === 1 && entrada.has("41-45-0"), "o conjunto de entrada não é mutado");
assert(saida !== entrada, "devolve um conjunto novo");

// ---------------------------------------------------------------------------
console.log("\n# Regra 1 (uma capital por cobertura): redundante hoje, indispensável amanhã");
// O ficheiro de regras afirma que a regra 1 fica POR CIMA da matriz e não se
// apaga. A afirmação é fácil de ler como zelo — mede-se aqui, nos dois sentidos.
//
// Veio à baila com o Total: com só duas linhas à venda lá, o grupo
// [45, 43_250, 43_500] é o único que se pode aplicar, e a regra 1 não apanha
// nada que ele já não apanhe. A tentação seria «então já não é precisa».
// ---------------------------------------------------------------------------
let redundantes = 0;
for (const [plano, chaves] of Object.entries(OPCIONAIS)) {
    const grupos = healthExclusionGroups[plano] || [];
    for (let i = 0; i < chaves.length; i++) {
        for (let j = i + 1; j < chaves.length; j++) {
            const [a, b] = [chaves[i], chaves[j]];
            if (optionCategory(a) !== optionCategory(b)) continue;
            redundantes++;
            assert(
                grupos.some((g) => g.includes(a) && g.includes(b)),
                `${a} + ${b}: a regra 1 apanha-os, e a matriz TAMBÉM (por isso é redundante hoje)`,
            );
        }
    }
}
assert(redundantes > 0, `medido: ${redundantes} pares que a regra 1 apanha e a matriz já apanhava — em TODOS os planos, não só no Total`);

// E o sentido que importa: uma capital que a matriz NÃO enumera. Se a Real Vida
// passar a vender Estomatologia a 1.000 €, a matriz fica calada e só a regra 1
// impede o ecrã de vender dois capitais da mesma cobertura ao mesmo tempo.
const CAPITAL_NOVA = "41-43-1000";
assert(
    !(healthExclusionGroups[41] || []).some((g) => g.includes(CAPITAL_NOVA)),
    `controlo: a matriz nunca ouviu falar de ${CAPITAL_NOVA}`,
);
const comCapitalNova = pick("41-43-500", CAPITAL_NOVA);
assert(
    comCapitalNova.size === 1 && comCapitalNova.has(CAPITAL_NOVA),
    `${CAPITAL_NOVA} continua a limpar 41-43-500 — é a regra 1 sozinha a segurar (deu ${sorted(comCapitalNova).join(",")})`,
);
// …e não se torna exclusiva com o que não é dela: a regra 1 é por CATEGORIA.
assert(pick("41-17-0", CAPITAL_NOVA).size === 2, `${CAPITAL_NOVA} coexiste com o Reforço de Hospitalização`);

// ---------------------------------------------------------------------------
console.log("\n# As chaves da matriz são as que o ecrã produz de facto");
// Uma matriz correta escrita com chaves de outro formato não protege nada. Isto
// renderiza o componente real com a resposta da API e confronta os `id` das
// caixas de seleção com as chaves da matriz.
// ---------------------------------------------------------------------------
const codigos = { 4: ["MORTE POR ACIDENTE", 0], 23: ["INTERNACIONAL", 0], 17: ["CMP SAUDE 1", 0], 36: ["CMP SAUDE 2", 0], 46: ["CONSULTAS", 0], 45: ["DENTINET", 0] };
const opcionaisDaApi = (tipo) =>
    OPCIONAIS_DA_API[tipo].map((chave) => {
        const [, codigo, capital] = chave.split("-");
        return {
            codigo: Number(codigo),
            capital: Number(capital),
            descricao: codigos[codigo] ? codigos[codigo][0] : codigo === "42" ? "AMBULATORIO" : "ESTOMATOLOGIA",
            premioTotal: 100,
        };
    });
const SimulatorHealthResult = await loadComponent("Components/Simulator/SimulatorHealthResult.jsx");
const html = renderPage(SimulatorHealthResult, {
    data: {
        numberOfPeople: 1,
        opcoesPlano: [40, 41, 42].map((tipo) => ({
            tipo,
            premioTotal: 400,
            coberturasObrigatorias: [{ codigo: 0, descricao: "COBERTURA PRINCIPAL", capital: 20000, premioTotal: 145 }],
            coberturasOpcionais: opcionaisDaApi(tipo),
        })),
    },
});
// As chaves da matriz são OPÇÕES. Uma cobertura de várias linhas comerciais
// (4, 23) tem uma caixa por linha desde o LF-100303 — `cobertura-40-4-0-linha-1`,
// `-linha-2` — todas a mesma opção; o sufixo da linha cai antes de comparar.
const idsNoEcra = new Set([...html.matchAll(/ id="cobertura-([^"]+)"/g)].map((m) => m[1].replace(/-linha-\d+$/, "")));
const esperadasNoEcra = OPCIONAIS[40].length + OPCIONAIS[41].length + OPCIONAIS[42].length; // 7 + 10 + 3
assert(
    idsNoEcra.size === esperadasNoEcra,
    `o ecrã renderiza as ${esperadasNoEcra} opcionais dos três planos, 3 delas no Total (vi ${idsNoEcra.size})`,
);
// E o que o fixture manda ao ecrã para o Total continuam a ser as DEZ da API:
// é o componente que tira as oito, não o fixture que as omite. Sem esta
// asserção, um fixture encolhido dava o mesmo número e não provava nada.
assert(
    opcionaisDaApi(42).length === 10,
    `o Total chega ao ecrã com as 10 opcionais da API (vi ${opcionaisDaApi(42).length}) e sai com ${[...idsNoEcra].filter((k) => k.startsWith("42-")).length} caixas`,
);
for (const [plano, grupos] of Object.entries(healthExclusionGroups)) {
    for (const grupo of grupos) {
        for (const chave of grupo) {
            assert(idsNoEcra.has(chave), `a regra escrita para ${chave} (plano ${plano}) aponta para uma caixa que existe no ecrã`);
        }
    }
}
for (const [dependente, exigidas] of Object.entries(healthDependencies)) {
    assert(idsNoEcra.has(dependente), `o dependente ${dependente} existe no ecrã`);
    for (const exigida of exigidas) {
        assert(idsNoEcra.has(exigida), `a dependência ${exigida} existe no ecrã`);
    }
}

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nAll RVS exclusion-matrix assertions passed.");
