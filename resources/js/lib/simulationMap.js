// simulationMap.js
//
// Shared simulation-map logic: row/view definitions, PT number parsing and the
// Mensal / Anual / Até-ao-fim computations. Single source of truth for the
// staff detail page (SimulationMapCard + the PDF) AND the public bank-choice
// page (LF-100065) — the client must see exactly the numbers the GC sees.
// ---- Simulation Map helpers (shared with the PDF generator) ----
// Os mutuantes com quem a L&F tem contrato de vinculação, e por isso as colunas
// com que um cenário novo arranca. O NOVOBANCO faltava — o contrato existe (ver
// LF-267) e sem ele um mapa normal não tinha sequer onde comparar a proposta
// dele.
export const SIM_DEFAULT_BANKS = ["CGD", "BPI", "SANTANDER", "UCI", "CA", "BANKINTER", "NOVOBANCO"];

// Expense rows. kind:
//  - 'principal' → money, unchanged across views, NOT in Despesas Totais (Valor do crédito)
//  - 'duration'  → years, unchanged across views, NOT in Despesas Totais
//  - 'monthly'   → recurring money, ×12 (anual) / ×12×duração (final)
//  - 'onetime'   → one-off escritura cost (Outras Obrigações / Custos da operação):
//                  só aparece/conta na vista "1º Mês" (a escritura); zero nas restantes.
// A prestação (Mensalidade) não é paga no 1º mês (só começa depois da escritura).
export const SIM_EXPENSE_ROWS = [
    { key: "valorAquisicao", label: "Valor de Aquisição", kind: "principal" },
    { key: "valorEmprestimo", label: "Valor do empréstimo", kind: "principal" },
    // "período inicial" é literal: a prestação extraída da FINE é a do período
    // de taxa fixa inicial, e num crédito misto o resto do prazo corre a
    // Euribor + spread, que ninguém sabe hoje (decisão D2 de 20/08). O rótulo
    // diz-lo em todo o lado — editor, PDF e página do cliente (#190 review H-2).
    { key: "prestacao", label: "Mensalidade (período inicial)", kind: "monthly" },
    { key: "duracao", label: "Duração", kind: "duration" },
    { key: "seguroVida", label: "Seguro de Vida", kind: "monthly" },
    { key: "multirriscos", label: "Multirriscos", kind: "monthly" },
    { key: "outrasObrigacoes", label: "Custos Contratuais", kind: "onetime" },
    { key: "custosOperacao", label: "DPA (Documento particular autenticado)", kind: "onetime" },
    // IMT + Imposto do Selo. Linha PRÓPRIA e não somados ao DPA: os impostos
    // não dependem do banco, por isso somá-los à escritura inflacionava todas
    // as colunas por igual e escondia a diferença entre bancos.
    { key: "impostosEscritura", label: "Impostos de escritura (IMT + Selo)", kind: "onetime" },
];
export const SIM_EXPENSE_KEYS = SIM_EXPENSE_ROWS.map(r => r.key);
// Despesas mensais recorrentes (mensalidade + seguros) e custos únicos da escritura.
export const SIM_TOTAL_KEYS = SIM_EXPENSE_ROWS.filter(r => r.kind === "monthly").map(r => r.key);
export const SIM_ONETIME_KEYS = SIM_EXPENSE_ROWS.filter(r => r.kind === "onetime").map(r => r.key);
// Linhas de taxa. "estruturaTaxa" é TEXTO, não percentagem: a estrutura da taxa
// por extenso ("Fixa 24 meses a 3,1%, depois Euribor 6M + spread 0,9%"). Existe
// por causa da decisão D2 da reunião de 20/08 — a prestação FUTURA em taxa
// variável não é calculada nem apresentada (a Euribor a 2–3 anos é
// desconhecida); comunica-se o spread e a estrutura, nunca uma projeção.
export const SIM_RATE_ROWS = [
    { key: "spread", label: "Spread" },
    { key: "euribor", label: "TAN" },
    { key: "estruturaTaxa", label: "Estrutura da taxa", kind: "text" },
];

// Os cinco cenários de taxa que as FINEs descrevem (LF-343). Um cenário SEM
// tipo é um cenário livre "multiopções" (LF-303, só Transferências) ou um mapa
// preenchido antes desta funcionalidade — ambos continuam a funcionar.
export const SIM_SCENARIO_TYPES = [
    { key: "variavel_6m", label: "Taxa variável 6 meses" },
    { key: "variavel_12m", label: "Taxa variável 12 meses" },
    { key: "mista", label: "Taxa mista" },
    { key: "fixa", label: "Taxa fixa" },
    { key: "outros", label: "Outros" },
];

export function simScenarioTypeLabel(type) {
    return SIM_SCENARIO_TYPES.find(t => t.key === type)?.label || null;
}

// Nome a mostrar num separador de cenário: o tipo, o nome livre, ou a ordem.
export function simScenarioLabel(scenario, index = 0) {
    return simScenarioTypeLabel(scenario?.type) || scenario?.name || `Cenário ${index + 1}`;
}

// Rótulos de TODOS os separadores, numerando os que partilham o mesmo tipo.
// Uma FINE pode trazer duas ofertas diferentes que caem ambas em "outros"
// (Euribor 3M e 1M, por exemplo): duas abas com o mesmo nome seriam
// indistinguíveis para a GC e para o cliente.
export function simScenarioLabels(scenarios = []) {
    const totals = scenarios.reduce((acc, s) => {
        const key = s?.type || null;
        if (key) acc[key] = (acc[key] || 0) + 1;
        return acc;
    }, {});
    const seen = {};
    return scenarios.map((s, i) => {
        const label = simScenarioLabel(s, i);
        const key = s?.type || null;
        if (!key || totals[key] < 2) return label;
        seen[key] = (seen[key] || 0) + 1;
        return `${label} ${seen[key]}`;
    });
}

// Um cenário "preenchido" é um em que alguém pôs valores. Os que vêm do próprio
// processo (valor de aquisição / do empréstimo) não contam — senão um cenário
// vazio parecia preenchido. É esta contagem, e não o tipo de processo, que
// decide se o PDF mostra cenários (LF-1090).
// A lista de exclusão TEM de espelhar SimulationMapService::scenarioIsFilled()
// (PHP): as duas respondem à mesma pergunta em superfícies diferentes (projeção
// do servidor vs editor/PDF), e listas diferentes faziam a regra do LF-1090
// disparar numa e não na outra.
export function simScenarioIsFilled(scenario) {
    if (!scenario) return false;
    const ignoredExpenses = [
        "valorAquisicao",
        "valorEmprestimo",
        "seguroVidaFonte", // proveniência, não um valor
    ];
    const anyValue = (bucket, ignored = []) =>
        Object.entries(bucket || {}).some(([key, values]) =>
            !ignored.includes(key) && (values || []).some(v => v != null && String(v).trim() !== "")
        );
    return anyValue(scenario.expenses, ignoredExpenses) || anyValue(scenario.rates);
}

export function simFilledScenarioCount(scenarios = []) {
    return scenarios.filter(simScenarioIsFilled).length;
}
export const SIM_VIEWS = [
    { key: "primeiroMes", label: "1º Mês", title: "Custos de escritura — a pagar no início do processo" },
    { key: "mensal", label: "Mensal", title: "Poupança Mensal" },
    { key: "anual", label: "Anual", title: "Poupança Anual" },
    { key: "final", label: "Até fim do empréstimo", title: "Poupança Até ao Fim do Empréstimo" },
];

// Linhas de despesa visíveis em cada vista:
//  - 1º mês  → esconde as recorrentes (Mensalidade / seguros); mostra valores, duração e os custos únicos
//  - período → mostra tudo (os custos únicos reaparecem, "uma vez, na escritura")
//  - mensal/anual → escondem os custos únicos da escritura
export function simRowsForView(viewKey) {
    if (viewKey === "primeiroMes") return SIM_EXPENSE_ROWS.filter(r => r.kind !== "monthly");
    if (viewKey === "final") return SIM_EXPENSE_ROWS;
    return SIM_EXPENSE_ROWS.filter(r => r.kind !== "onetime");
}

// Parse a PT-formatted number ("1.234,56 €", "3", "3,5") into a float.
export function simParseNum(v) {
    if (v == null || v === "") return 0;
    if (typeof v === "number") return v;
    let s = String(v).trim().replace(/[€\s]/g, "");
    if (s.includes(",") && s.includes(".")) {
        s = s.replace(/\./g, "").replace(",", ".");
    } else if (s.includes(",")) {
        s = s.replace(",", ".");
    }
    const n = parseFloat(s.replace(/[^0-9.\-]/g, ""));
    return isNaN(n) ? 0 : n;
}

export function simFmtMoney(n) {
    return `${(Math.round(n * 100) / 100).toFixed(2).replace(".", ",")}€`;
}

// Append "%" to a rate, preserving whatever decimals the user typed.
export function simFmtPct(v) {
    if (v == null) return "";
    const raw = String(v).replace(/%/g, "").trim();
    return raw === "" ? "" : `${raw}%`;
}

// Computed value of an expense cell for a given view (1º mês / mensal / anual / final).
export function simCellValue(scenario, key, kind, bankIdx, view) {
    const base = simParseNum(scenario.expenses[key][bankIdx]);
    // Principal, duração e custos únicos da escritura não escalam com a vista
    // (o custo único é sempre o valor simples — uma vez, na escritura).
    if (kind === "principal" || kind === "duration" || kind === "onetime") return base;
    // Despesas mensais recorrentes (prestação + seguros):
    if (view === "anual") return base * 12;
    if (view === "final") return base * 12 * simParseNum(scenario.expenses.duracao[bankIdx]);
    return base; // mensal
}

// Total das despesas recorrentes, escalado conforme a vista.
export function simRecurringTotal(scenario, bankIdx, view) {
    const num = (k) => simParseNum(scenario.expenses[k][bankIdx]);
    const recurring = SIM_TOTAL_KEYS.reduce((acc, k) => acc + num(k), 0);
    if (view === "anual") return recurring * 12;
    if (view === "final") return recurring * 12 * num("duracao");
    return recurring; // mensal
}

// Soma dos custos únicos da escritura (uma vez — nunca ×12/duração).
export function simOnetimeTotal(scenario, bankIdx) {
    return SIM_ONETIME_KEYS.reduce((acc, k) => acc + simParseNum(scenario.expenses[k][bankIdx]), 0);
}

// "Grand total" de uma vista (quando é preciso um único número):
//  - 1º mês  → só custos de escritura
//  - período → recorrentes (período completo) + custos de escritura
//  - mensal/anual → só recorrentes
export function simTotalValue(scenario, bankIdx, view) {
    if (view === "primeiroMes") return simOnetimeTotal(scenario, bankIdx);
    if (view === "final") return simRecurringTotal(scenario, bankIdx, "final") + simOnetimeTotal(scenario, bankIdx);
    return simRecurringTotal(scenario, bankIdx, view);
}

// Build a fully-computed, string-formatted table for one view (used by the PDF).
export function simBuildView(scenario, viewKey) {
    const view = SIM_VIEWS.find(v => v.key === viewKey) || SIM_VIEWS[0];
    const rows = simRowsForView(viewKey);
    const expenseRows = rows.map(row => ({
        label: viewKey === "final" && row.kind === "onetime"
            ? `${row.label} (uma vez, na escritura)`
            : row.label,
        values: scenario.banks.map((_, i) => {
            const val = simCellValue(scenario, row.key, row.kind, i, viewKey);
            return row.kind === "duration" ? (val ? String(val) : "") : simFmtMoney(val);
        }),
    }));
    // Total(s). No "período completo" a decomposição vem em 3 linhas.
    const totalRows = viewKey === "final"
        ? [
            { label: "Despesas recorrentes (período completo)", values: scenario.banks.map((_, i) => simFmtMoney(simRecurringTotal(scenario, i, "final"))), highlight: false },
            { label: "Custos de escritura (uma vez)", values: scenario.banks.map((_, i) => simFmtMoney(simOnetimeTotal(scenario, i))), highlight: false },
            { label: "Custo total da operação", values: scenario.banks.map((_, i) => simFmtMoney(simTotalValue(scenario, i, "final"))), highlight: true },
        ]
        : [
            { label: "Despesas Totais", values: scenario.banks.map((_, i) => simFmtMoney(simTotalValue(scenario, i, viewKey))), highlight: true },
        ];
    // Backward-compat: totalRow = grand-total values (última linha).
    const totalRow = totalRows[totalRows.length - 1].values;
    // #190 review H-2 — a vista "Até fim do empréstimo" multiplica a mensalidade
    // do PERÍODO INICIAL por todo o prazo. Num cenário misto ou variável isso é
    // uma projeção à taxa de hoje, e é a linha em destaque da comparação: quem
    // a lê tem de saber com que pressuposto foi feita. Suprimir a vista é uma
    // decisão de produto (André/Liliana) — a ressalva não é.
    const caveat = viewKey === "final"
        ? "Os totais até ao fim do empréstimo assumem que a mensalidade do período inicial se mantém durante todo o prazo. Em taxa variável ou mista a prestação muda quando o período inicial termina, conforme a Euribor em vigor nessa data — que hoje é desconhecida."
        : null;
    // Linhas de taxa sem um único valor não vão para o PDF nem para a página do
    // cliente (evita uma linha "Estrutura da taxa" a "-" em todos os mapas
    // antigos); no editor a linha aparece sempre, para se poder preencher.
    const rateRows = SIM_RATE_ROWS
        .map(row => ({
            label: row.label,
            values: scenario.banks.map((_, i) => (scenario.rates[row.key]?.[i]) || ""),
        }))
        .filter(row => row.values.some(v => String(v).trim() !== ""));
    return { title: view.title, caveat, banks: scenario.banks, expenseRows, totalRows, totalRow, rateRows };
}

// Map a backend scenario (simulationScenarios prop) into editor state shape.
export function simScenarioFromBackend(sc, capital, acquisition = "") {
    const banks = (sc.banks || []).map(b => b.bank_name);
    const col = (getter) => banks.map((_, i) => getter(sc.banks[i]) || "");
    const acqFmt = acquisition ? simFmtMoney(simParseNum(acquisition)) : "";
    return {
        name: sc.name || "",
        // Um dos cinco tipos de cenário (LF-343) ou null nos cenários livres.
        type: sc.type || null,
        banks,
        expenses: {
            // "Valor de Aquisição" por banco — pré-preenchido com o valor submetido
            // no processo, editável pela GC.
            valorAquisicao: col(b => (b.valor_aquisicao ?? acqFmt)),
            // "Valor do empréstimo" por banco — guardado na coluna loan_amount de
            // cada linha (pode diferir entre bancos: propostas de empréstimo diferentes).
            valorEmprestimo: col(b => (b.loan_amount ?? (sc.loan_amount || capital))),
            prestacao: col(b => b.prestacao),
            duracao: col(b => b.duracao),
            seguroVida: col(b => b.seguro_vida),
            // Proveniência do seguro de vida: "simulador_lf" quando foi o nosso
            // simulador a calculá-lo. Nunca vem da FINE do banco (linha 340).
            seguroVidaFonte: col(b => b.seguro_vida_fonte),
            multirriscos: col(b => b.multirriscos),
            outrasObrigacoes: col(b => b.outras_obrigacoes),
            custosOperacao: col(b => b.custos_operacao),
            impostosEscritura: col(b => b.impostos_escritura),
        },
        rates: {
            spread: col(b => b.spread),
            euribor: col(b => b.euribor),
            estruturaTaxa: col(b => b.estrutura_taxa),
        },
    };
}

export function simBlankScenario(indexForName, capital, isTransfer = false, acquisition = "", type = null, exclusiveBank = null) {
    const cap = capital ? simFmtMoney(simParseNum(capital)) : "";
    const acq = acquisition ? simFmtMoney(simParseNum(acquisition)) : "";
    // Um produto vendido através de um único banco arranca com a coluna desse
    // banco e mais nenhuma (LF-267): as seis colunas por omissão eram bancos que
    // o processo não pode sequer alcançar, e o único que podia não aparecia.
    // Continua a ser só o ponto de partida — as colunas são texto livre e a GC
    // acrescenta ou muda o que quiser.
    //
    // exclusiveBank vem do servidor (prop exclusiveBankColumn), já na forma da
    // coluna. A regra não é repetida aqui para não haver duas fontes de verdade.
    const options = exclusiveBank ? [exclusiveBank] : [...SIM_DEFAULT_BANKS];
    // Transferência: 1ª coluna "ATUAL" (situação atual do empréstimo do cliente)
    // + os bancos-opção para onde ele pode transferir.
    const banks = isTransfer ? ["ATUAL", ...options] : [...options];
    const n = banks.length;
    return {
        name: type ? "" : `Cenário ${indexForName + 1}`,
        type,
        banks,
        expenses: {
            valorAquisicao: Array(n).fill(acq),
            valorEmprestimo: Array(n).fill(cap),
            prestacao: Array(n).fill(""),
            duracao: Array(n).fill(""),
            seguroVida: Array(n).fill(""),
            seguroVidaFonte: Array(n).fill(""),
            multirriscos: Array(n).fill(""),
            outrasObrigacoes: Array(n).fill(""),
            custosOperacao: Array(n).fill(""),
            impostosEscritura: Array(n).fill(""),
        },
        rates: { spread: Array(n).fill(""), euribor: Array(n).fill(""), estruturaTaxa: Array(n).fill("") },
    };
}

// ---- Identidade do banco (porta JS de App\Support\BankNameMatcher) ----
//
// Cada cenário tem a SUA lista de colunas: "+ Adicionar banco", "remover" e a
// edição do cabeçalho mexem só no separador ativo, por isso duas abas do mesmo
// mapa podem ter bancos diferentes e por ordem diferente. Resolver a coluna de
// destino pelo ÍNDICE da aba onde a FINE foi analisada escrevia a oferta de um
// banco por baixo do nome de outro (revisão #190, H-1) — exactamente o erro que
// o BankNameMatcher existe para evitar do lado do servidor. Aqui resolve-se
// sempre por NOME canónico.
//
// Mantém-se alinhado com BankNameMatcher::ALIASES; um teste PHP guarda a tabela
// do lado do servidor e SimBankMatchParityTest compara as duas listas.
export const SIM_BANK_ALIASES = {
    CGD: ['cgd', 'caixa geral de depositos', 'caixa geral depositos', 'caixa geral'],
    BPI: ['bpi', 'banco bpi', 'bpi banco', 'banco bpi sa'],
    SANTANDER: ['santander', 'banco santander', 'santander totta', 'banco santander totta', 'banco santander consumer'],
    UCI: ['uci', 'union de creditos inmobiliarios', 'uci portugal'],
    // A última é o nome legal registado do Crédito Agrícola, tal como consta da
    // divulgação ao consumidor (LF-100167). Ver o comentário gémeo em
    // BankNameMatcher::ALIASES.
    CA: ['ca', 'credito agricola', 'caixa agricola', 'ca credito agricola', 'caixa credito agricola', 'caixa de credito agricola', 'caixa central de credito agricola mutuo', 'caixa central caixa central de credito agricola mutuo'],
    BANKINTER: ['bankinter', 'banco bankinter', 'bankinter portugal'],
    NOVOBANCO: ['novobanco', 'novo banco', 'nb'],
    MILLENNIUM: ['millennium', 'millennium bcp', 'bcp', 'banco comercial portugues'],
    ABANCA: ['abanca', 'abanca portugal'],
    EUROBIC: ['eurobic', 'banco bic', 'bic'],
    CEMAH: ['cemah', 'caixa economica montepio', 'montepio', 'banco montepio'],
};

/** Minúsculas, sem acentos e sem os ruídos "banco/sa/lda/portugal". */
export function simBankNormalize(name) {
    let s = String(name ?? '').trim().toLowerCase();
    if (s === '') return '';
    s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    s = s.replace(/[^a-z0-9]+/gi, ' ');
    s = s.replace(/\b(banco|bank|s\.?a\.?|sa|lda|portugal)\b/gi, ' ');
    return s.replace(/\s+/g, ' ').trim().toLowerCase();
}

// alias normalizado => código, do mais específico para o menos — é essa ordem
// que impede "caixa central de credito agricola mutuo" de cair no prefixo de
// outro banco. Construído uma vez.
let simBankLookup = null;
function simBankLookupTable() {
    if (simBankLookup) return simBankLookup;
    const pairs = [];
    const seen = new Set();
    for (const [code, aliases] of Object.entries(SIM_BANK_ALIASES)) {
        for (const alias of aliases) {
            const norm = simBankNormalize(alias);
            if (norm === '' || seen.has(norm)) continue;
            seen.add(norm);
            pairs.push([norm, code]);
        }
    }
    pairs.sort((a, b) => (b[0].length - a[0].length) || a[0].localeCompare(b[0]));
    simBankLookup = pairs;
    return pairs;
}

/**
 * Código canónico de um nome de banco. Um banco desconhecido devolve o seu
 * próprio nome normalizado em maiúsculas, para que duas grafias do mesmo banco
 * desconhecido continuem a encontrar-se.
 */
export function simBankCanonical(name) {
    const norm = simBankNormalize(name);
    if (norm === '') return '';
    const table = simBankLookupTable();
    for (const [alias, code] of table) {
        if (norm === alias) return code;
    }
    for (const [alias, code] of table) {
        if (norm.startsWith(alias + ' ')) return code;
    }
    return norm.toUpperCase();
}

/** Os dois nomes designam o mesmo banco? */
export function simBankMatches(a, b) {
    const ca = simBankCanonical(a);
    return ca !== '' && ca === simBankCanonical(b);
}

/**
 * O cabeçalho designa a coluna do empréstimo ATUAL do cliente (a baseline de
 * uma Transferência) e não uma oferta de banco?
 *
 * Espelho JS de BankNameMatcher::isCurrentLoan() (PHP): «ATUAL» exato via o
 * pseudo-banco canónico, e ainda QUALQUER cabeçalho cujo normalizado contenha
 * o token "atual" (revisão 28/08: uma GC renomeia a coluna para "BCP ATUAL"
 * para anotar o banco do empréstimo — sem esta regra, "BCP ATUAL" canonicaliza
 * para MILLENNIUM e uma FINE do BCP era escrita por cima da situação atual).
 * SimBankMatchParityTest fixa o token nos dois lados.
 */
export function simBankIsCurrentLoan(name) {
    if (simBankCanonical(name) === 'ATUAL') return true;
    return /\batual\b/.test(simBankNormalize(name));
}

/**
 * Índice da coluna desse banco no cenário, ou -1 se ainda não existir lá.
 * A coluna do empréstimo ATUAL nunca responde por um banco (nem o contrário):
 * "BCP ATUAL" é a baseline do cliente, não a coluna onde uma oferta do BCP
 * pode ser escrita.
 */
export function simBankColumnIndex(scenario, bankName) {
    const target = simBankCanonical(bankName);
    if (!scenario || target === '') return -1;
    const targetIsCurrent = simBankIsCurrentLoan(bankName);
    return (scenario.banks || []).findIndex(b =>
        simBankCanonical(b) === target && simBankIsCurrentLoan(b) === targetIsCurrent);
}

/**
 * Acrescenta a coluna do banco ao cenário (mutando-o) e devolve o novo índice.
 * Todas as linhas crescem em conjunto, senão os arrays ficavam desalinhados.
 */
export function simAppendBankColumn(scenario, bankName) {
    scenario.banks.push(bankName || "");
    for (const key of Object.keys(scenario.expenses)) scenario.expenses[key].push("");
    for (const key of Object.keys(scenario.rates)) scenario.rates[key].push("");
    return scenario.banks.length - 1;
}

