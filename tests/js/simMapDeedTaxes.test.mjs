// LF-1163 — IMT + Imposto do Selo CALCULADOS por coluna no Mapa de Simulações.
//
//   node tests/js/simMapDeedTaxes.test.mjs
//
// A conta é do servidor (a do simulador de crédito); aqui fica a regra do
// editor: em que colunas se pré-preenche, que nunca se escreve por cima de um
// valor da GC, e que um valor calculado não faz de um separador vazio um
// separador preenchido.

import {
    SIM_TAX_SOURCE_CALCULATED,
    simColumnIsFilled,
    simDeedTaxApply,
    simDeedTaxAutoTargets,
    simScenarioIsFilled,
    simTaxCopyToOthers,
} from "../../resources/js/lib/simulationMap.js";

let failures = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error("  FAIL:", msg);
        failures++;
    } else {
        console.log("  ok:", msg);
    }
}
const eq = (a, b) => JSON.stringify(a) === JSON.stringify(b);

const scenarioWith = (banks) => ({
    name: "Cenário 1",
    type: null,
    impostosEscrituraComum: "",
    banks: [...banks],
    expenses: {
        valorAquisicao: banks.map(() => "250000,00€"),
        valorEmprestimo: banks.map(() => "200000,00€"),
        prestacao: banks.map(() => ""),
        duracao: banks.map(() => ""),
        seguroVida: banks.map(() => ""),
        seguroVidaFonte: banks.map(() => ""),
        multirriscos: banks.map(() => ""),
        outrasObrigacoes: banks.map(() => ""),
        custosOperacao: banks.map(() => ""),
        impostosEscritura: banks.map(() => ""),
        impostosEscrituraProprio: banks.map(() => ""),
        impostosEscrituraFonte: banks.map(() => ""),
    },
    rates: { spread: banks.map(() => ""), euribor: banks.map(() => ""), estruturaTaxa: banks.map(() => "") },
});

// --- um separador novo (só valores herdados) não é calculado -----------------
{
    const s = scenarioWith(["CGD", "BPI"]);
    assert(eq(simDeedTaxAutoTargets(s), []), "sem oferta nem duração nenhuma coluna é calculada");
}

// --- colunas com oferta e duração são calculadas, com as suas entradas -------
{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    s.expenses.duracao = ["30", "30", ""];
    s.expenses.prestacao = ["850,00€", "", "900,00€"];
    s.expenses.valorEmprestimo[1] = "300000,00€";
    const targets = simDeedTaxAutoTargets(s);
    assert(eq(targets.map(t => t.col), [0, 1]), "CGD e BPI (com duração) são calculadas; o Santander sem duração não");
    assert(targets[1].valorEmprestimo === "300000,00€", "o BPI vai com o SEU empréstimo");
    assert(targets[0].key !== targets[1].key, "a chave muda com as entradas da coluna");
}

// --- nunca por cima de um valor da GC; segue o seu próprio cálculo -----------
{
    const s = scenarioWith(["CGD", "BPI"]);
    s.expenses.duracao = ["30", "30"];
    s.expenses.impostosEscritura = ["9000,00€", "10242,04€"];
    s.expenses.impostosEscrituraFonte = ["", SIM_TAX_SOURCE_CALCULATED];
    const targets = simDeedTaxAutoTargets(s);
    assert(eq(targets.map(t => t.col), [1]), "a célula escrita à mão (CGD) fica de fora; a calculada (BPI) acompanha");

    assert(simDeedTaxApply(s, 0, "1,00€") === false, "apply recusa uma célula da GC");
    assert(s.expenses.impostosEscritura[0] === "9000,00€", "e não lhe toca");
    assert(simDeedTaxApply(s, 1, "11000,00€") === true, "apply reescreve um valor já calculado");
    assert(s.expenses.impostosEscritura[1] === "11000,00€", "com o novo cálculo");
}

// --- escreve e marca a proveniência numa célula vazia ------------------------
{
    const s = scenarioWith(["CGD"]);
    delete s.expenses.impostosEscrituraFonte; // mapa gravado antes do LF-1163
    assert(simDeedTaxApply(s, 0, "10242,04€") === true, "uma célula vazia aceita o cálculo");
    assert(s.expenses.impostosEscritura[0] === "10242,04€", "o valor fica na célula");
    assert(s.expenses.impostosEscrituraFonte[0] === SIM_TAX_SOURCE_CALCULATED, "marcada como calculada");
}

// --- a coluna do empréstimo ATUAL de uma Transferência nunca é calculada -----
{
    const s = scenarioWith(["ATUAL", "CGD"]);
    s.expenses.duracao = ["30", "30"];
    s.expenses.prestacao = ["700,00€", "650,00€"];
    assert(eq(simDeedTaxAutoTargets(s).map(t => t.col), [1]), "ATUAL fica de fora");
}

// --- um valor calculado não é uma oferta --------------------------------------
{
    const s = scenarioWith(["CGD", "BPI"]);
    s.expenses.impostosEscritura = ["10242,04€", ""];
    s.expenses.impostosEscrituraFonte = [SIM_TAX_SOURCE_CALCULATED, ""];
    assert(!simScenarioIsFilled(s), "só um IMT + Selo calculado não preenche o separador");
    assert(!simColumnIsFilled(s, 0), "nem a coluna");
    s.expenses.impostosEscrituraFonte = ["", ""];
    assert(simScenarioIsFilled(s), "escrito à mão, conta como sempre contou");
    assert(simColumnIsFilled(s, 0), "também na coluna");
}

// --- copiar às outras colunas: o valor copiado passa a ser da GC -------------
{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    s.expenses.impostosEscritura = ["10242,04€", "", ""];
    s.expenses.impostosEscrituraFonte = [SIM_TAX_SOURCE_CALCULATED, SIM_TAX_SOURCE_CALCULATED, ""];
    simTaxCopyToOthers(s, 0);
    assert(eq(s.expenses.impostosEscritura, ["10242,04€", "10242,04€", "10242,04€"]), "o valor vai para todas");
    assert(eq(s.expenses.impostosEscrituraFonte, [SIM_TAX_SOURCE_CALCULATED, "", ""]),
        "só a origem continua calculada — o Selo do crédito das outras depende do seu empréstimo");
}

if (failures) {
    console.error(`\n${failures} falha(s)`);
    process.exit(1);
}
console.log("\nTodos os testes passaram.");
