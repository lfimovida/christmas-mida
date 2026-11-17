// LF-1163 — IMT + Imposto do Selo CALCULADOS por coluna no Mapa de Simulações.
//
//   node tests/js/simMapDeedTaxes.test.mjs
//
// A conta é do servidor (a do simulador de crédito); aqui fica a regra do
// editor: em que colunas se pré-preenche, que nunca se escreve por cima de um
// valor da GC, e que um valor calculado não faz de um separador vazio um
// separador preenchido.

import {
    SIM_TAB_UID,
    SIM_TAX_SOURCE_CALCULATED,
    simColumnIsFilled,
    simDeedTaxApply,
    simDeedTaxAutoTargets,
    simDeedTaxLedger,
    simFineApplyCell,
    simFinancingTypeHasDeed,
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

// --- revisão: o que já foi pedido é por SEPARADOR, não pela posição ---------
const clone = (x) => JSON.parse(JSON.stringify(x));
const offerTab = (banks, type, { emptyTaxCol = null } = {}) => {
    const s = scenarioWith(banks);
    s.type = type;
    s.expenses.duracao = banks.map(() => "30");
    s.expenses.prestacao = banks.map(() => "850,00€");
    s.expenses.impostosEscritura = banks.map((_, i) => (i === emptyTaxCol ? "" : "9000,00€"));
    return s;
};
{
    // Mapa gravado: o separador 1 tem uma célula de impostos VAZIA (CGD) com
    // oferta e duração — calculável, mas o mapa já está na página do cliente.
    const saved = [offerTab(["CGD", "BPI"], "fixa"), offerTab(["CGD", "BPI"], "mista", { emptyTaxCol: 0 })];
    saved[0].expenses.valorEmprestimo = ["150000,00€", "150000,00€"];
    saved[0].expenses.impostosEscritura = ["", ""]; // separador 0: duas células vazias
    const ledger = simDeedTaxLedger();
    ledger.prime(saved);
    assert(saved.every(sc => sc[SIM_TAB_UID] != null), "abrir: cada separador ganha identidade");
    assert(saved.every(sc => ledger.pending(sc).length === 0), "abrir um mapa gravado não pede nenhum cálculo");

    // Apagar o separador 0: o 1 passa para a posição 0. Pela posição, as suas
    // entradas (outro empréstimo) não batiam com as do 0 e a célula vazia era
    // preenchida sozinha.
    const afterDelete = clone(saved).filter((_, i) => i !== 0);
    assert(ledger.pending(afterDelete[0]).length === 0,
        "apagar um separador não faz o seguinte ser calculado sozinho");

    // O eco da gravação (mesmos separadores) herda as identidades.
    const echo = clone(afterDelete).map(sc => { delete sc[SIM_TAB_UID]; return sc; });
    assert(ledger.carry(echo, afterDelete) === true, "o eco de uma gravação são os mesmos separadores");
    assert(echo[0][SIM_TAB_UID] === afterDelete[0][SIM_TAB_UID], "e ficam com a mesma identidade");
    assert(ledger.pending(echo[0]).length === 0, "sem pedidos novos");

    // Um mapa outro (outra GC mudou os separadores) conta como aberto agora.
    const other = [offerTab(["CGD"], "variavel_6m", { emptyTaxCol: 0 }), offerTab(["BPI"], "fixa", { emptyTaxCol: 0 })];
    assert(ledger.carry(other, echo) === false, "separadores diferentes não herdam");
    assert(other.every(sc => ledger.pending(sc).length === 0), "e o mapa que chega fica como está");

    // Mudar uma entrada nesta sessão continua a recalcular — só essa coluna.
    const edited = clone(echo[0]);
    edited.expenses.valorEmprestimo[0] = "180000,00€";
    assert(eq(ledger.pending(edited).map(t => t.col), [0]), "o empréstimo mudado é calculado");
    ledger.mark(edited[SIM_TAB_UID], ledger.pending(edited)[0]);
    assert(ledger.pending(edited).length === 0, "e não é pedido duas vezes");

    // Um separador criado nesta sessão (uma FINE) não tem identidade: é novo.
    const fresh = offerTab(["SANTANDER"], "fixa", { emptyTaxCol: 0 });
    assert(eq(ledger.pending(fresh).map(t => t.col), [0]), "um separador novo é calculado");
    assert(fresh[SIM_TAB_UID] != null && fresh[SIM_TAB_UID] !== echo[0][SIM_TAB_UID], "com identidade própria");
}

// #697 validation (F1): a FINE applied over a CALCULATED tax cell brings the
// bank's own figure. It must stop being «calculated», or the next change to the
// column's loan/duration recalculates it and replaces the bank's value with ours.
{
    const s = scenarioWith(["BPI", "CGD"]);
    s.expenses.duracao = ["30", "30"];
    s.expenses.prestacao = ["850,00€", "900,00€"];
    simDeedTaxApply(s, 0, "10242,04€");
    // The bank's FINE: its loan, its duration and its deed taxes.
    simFineApplyCell(s, "expenses", "valorEmprestimo", 0, "180000,00€");
    simFineApplyCell(s, "expenses", "duracao", 0, "37");
    // LF-1127: one FINE writes ONE column — the other bank's cells stay as they were.
    assert(s.expenses.valorEmprestimo[0] === "180000,00€" && s.expenses.duracao[0] === "37", "the FINE writes its own column");
    assert(s.expenses.duracao[1] === "30" && s.expenses.prestacao[1] === "900,00€", "and leaves the other bank's column alone");
    assert(simFineApplyCell(s, "expenses", "impostosEscritura", 0, "1080,00€"), "the FINE writes the deed-tax cell");
    assert(s.expenses.impostosEscritura[0] === "1080,00€", "the cell holds the bank's figure");
    assert(s.expenses.impostosEscrituraFonte[0] === "", "and is no longer marked as calculated");
    assert(!simDeedTaxAutoTargets(s).some(t => t.col === 0), "so the auto-recalculation leaves it alone");
    assert(simDeedTaxApply(s, 0, "10122,04€") === false, "and a late reply cannot overwrite it");
    assert(simColumnIsFilled(s, 0), "the bank's tax counts as an offer value");
    // Other FINE cells do not touch the tax provenance of their column.
    simDeedTaxApply(s, 1, "10242,04€");
    simFineApplyCell(s, "rates", "spread", 1, "0,5%");
    assert(s.expenses.impostosEscrituraFonte[1] === SIM_TAX_SOURCE_CALCULATED, "a spread from a FINE keeps the calculated tax as ours");
    assert(simFineApplyCell(s, "expenses", "naoExiste", 0, "1") === false, "an unknown row is ignored");
}

// André, 23/10: o Crédito Pessoal não tem escritura — o editor não calcula
// impostos de escritura nesse tipo; os outros continuam a calcular.
{
    assert(simFinancingTypeHasDeed("Crédito Pessoal") === false, "Crédito Pessoal: sem escritura");
    assert(simFinancingTypeHasDeed(" Crédito Pessoal ") === false, "Crédito Pessoal com espaços: sem escritura");
    assert(simFinancingTypeHasDeed("Crédito ao Consumo") === false, "Crédito ao Consumo: sem escritura");
    for (const t of ["Nova Aquisição", "Transferência", "Financiamento a 100%", "Crédito Empresarial", "Construção - Linha de Crédito", "", null]) {
        assert(simFinancingTypeHasDeed(t) === true, `${JSON.stringify(t)}: com escritura`);
    }
}

if (failures) {
    console.error(`\n${failures} falha(s)`);
    process.exit(1);
}
console.log("\nTodos os testes passaram.");
