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

// Rótulo do cenário de uma FINE submetida (LF-100181). Cada PDF de FINE traz um
// só cenário; sem tipo significa "não identificado" — nunca "serve todos", que
// era a leitura errada. Usado na lista "FINES submetidas" e nos seletores.
export const SIM_FINE_SCENARIO_NONE_LABEL = "Sem cenário (não identificado)";

export function simFineScenarioLabel(type) {
    return simScenarioTypeLabel(type) || SIM_FINE_SCENARIO_NONE_LABEL;
}

// Opções do seletor de cenário de uma FINE: os cinco tipos + "não identificado"
// (valor ""), que é o que o backend guarda como NULL.
export function simFineScenarioOptions() {
    return [
        ...SIM_SCENARIO_TYPES.map(t => ({ value: t.key, label: t.label })),
        { value: "", label: SIM_FINE_SCENARIO_NONE_LABEL },
    ];
}

// Nome a mostrar num separador de cenário: o tipo, o nome livre, ou a ordem.
// LF-1467: um cenário EXTRA do mesmo tipo (`key`) mostra o NOME que a GC lhe
// deu; os cenários de sempre mostram o tipo, como antes.
export function simScenarioHasOwnName(scenario) {
    return !!scenario?.key && String(scenario?.name ?? "").trim() !== "";
}

export function simScenarioLabel(scenario, index = 0) {
    if (simScenarioHasOwnName(scenario)) return String(scenario.name).trim();
    return simScenarioTypeLabel(scenario?.type) || scenario?.name || `Cenário ${index + 1}`;
}

// Rótulos de TODOS os separadores, numerando os que partilham o mesmo tipo.
// Uma FINE pode trazer duas ofertas diferentes que caem ambas em "outros"
// (Euribor 3M e 1M, por exemplo): duas abas com o mesmo nome seriam
// indistinguíveis para a GC e para o cliente.
export function simScenarioLabels(scenarios = []) {
    const totals = scenarios.reduce((acc, s) => {
        const key = s?.type || null;
        // LF-1467: os cenários extra têm nome próprio e não entram na numeração:
        // o de sempre fica «Taxa mista», como o cliente, o relatório e a Mida o veem.
        if (key && !simScenarioHasOwnName(s)) acc[key] = (acc[key] || 0) + 1;
        return acc;
    }, {});
    const seen = {};
    return scenarios.map((s, i) => {
        const label = simScenarioLabel(s, i);
        const key = s?.type || null;
        if (!key || simScenarioHasOwnName(s) || totals[key] < 2) return label;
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
/**
 * Índice, em `scenarios`, do cenário que corresponde a `previous` — o que
 * estava aberto antes de os cenários serem reconstruídos a partir do servidor.
 * Por TIPO quando o tem (é o identificador dos cinco cenários de taxa), senão
 * por nome; sem correspondência, a posição anterior (`fallbackIdx`) limitada
 * ao tamanho da lista. É o que mantém a GC no separador em que estava quando o
 * auto-save do cenário acabado de criar volta como props (08/09).
 */
// LF-1467 (revisão A r2 HIGH-1) — o token de concorrência do editor depois de o
// servidor criar o separador de um «Novo cenário». Só adota a versão nova se o
// token era a versão de ANTES desse separador (`base_version`): com outro token
// (outra GC gravou entretanto) fica o antigo, e o próximo autosave dá 409 em
// vez de apagar as colunas dela.
export function simTokenAfterServerTab(current, scenario) {
    const next = scenario?.map_version;
    const before = scenario?.base_version;
    if (next == null || before == null) return current;
    return Number(current ?? 0) === Number(before) ? Number(next) : current;
}

// LF-1467 (revisão A r4 MED) — as colunas que o servidor copiou para o
// separador base quando a GC apagou um cenário extra (FINEs devolvidas como
// ofertas). O autosave devolve-as com a versão que já as inclui; o editor junta-
// -as ao seu separador base ANTES de adotar essa versão, para que o próximo
// autosave as leve — senão passava a verificação de versão e apagava-as.
// `columns`: [{ scenario_type, bank: <linha do mapa, como scenariosFor> }].
// Uma coluna com um nome que o separador já tem não é duplicada.
export function simMergeReturnedColumns(scenarios = [], columns = []) {
    if (!Array.isArray(columns) || columns.length === 0) return scenarios;
    const next = [...scenarios];
    for (const entry of columns) {
        const type = entry?.scenario_type || null;
        const row = entry?.bank;
        if (!row?.bank_name) continue;
        const idx = next.findIndex(s => !s?.key && (s?.type || null) === type);
        if (idx < 0) continue;
        const tab = next[idx];
        const norm = (v) => String(v ?? "").trim().toUpperCase();
        if ((tab.banks || []).some(b => norm(b) === norm(row.bank_name))) continue;
        const col = simScenarioFromBackend({ type, banks: [row] }, "", "");
        const extend = (group, fresh) => {
            const out = {};
            const keys = new Set([...Object.keys(group || {}), ...Object.keys(fresh || {})]);
            const n = (tab.banks || []).length;
            for (const k of keys) {
                const current = Array.isArray(group?.[k]) ? group[k] : Array(n).fill("");
                out[k] = [...current, fresh?.[k]?.[0] ?? ""];
            }
            return out;
        };
        next[idx] = {
            ...tab,
            banks: [...(tab.banks || []), row.bank_name],
            expenses: extend(tab.expenses, col.expenses),
            rates: extend(tab.rates, col.rates),
        };
    }
    return next;
}

export function simMatchingScenarioIndex(scenarios = [], previous = null, fallbackIdx = 0) {
    const n = scenarios.length;
    const clamp = (i) => Math.min(Math.max(i, 0), Math.max(n - 1, 0));
    if (!previous || n === 0) return clamp(fallbackIdx);
    // LF-1467: a chave de um cenário extra é a sua identidade (o nome edita-se).
    if (previous.key) {
        const byKey = scenarios.findIndex(s => s.key === previous.key);
        if (byKey >= 0) return byKey;
    }
    if (previous.type) {
        // Dois cenários do mesmo tipo: o de sempre não é o extra.
        const byType = scenarios.findIndex(s => s.type === previous.type && !s.key);
        if (byType >= 0) return byType;
    }
    if (previous.type) {
        const byType = scenarios.findIndex(s => s.type === previous.type);
        if (byType >= 0) return byType;
    }
    const prevName = (previous.name || "").trim();
    if (prevName !== "") {
        const byName = scenarios.findIndex(s => !s.type && (s.name || "").trim() === prevName);
        if (byName >= 0) return byName;
    }
    return clamp(fallbackIdx);
}

// Linhas que não contam como "valor preenchido": as herdadas do processo e os
// metadados de cada coluna.
const SIM_NOT_OFFER_EXPENSES = [
    "valorAquisicao",
    "valorEmprestimo",
    "seguroVidaFonte", // proveniência, não um valor
    "sourceBankFineId", // proveniência (LF-100233), não um valor
    // LF-1150: "esta coluna tem valor próprio" é metadado; o valor está em
    // impostosEscritura, que já conta.
    "impostosEscrituraProprio",
    // LF-1163: de onde veio o valor dos impostos (o nosso cálculo ou à mão) é
    // proveniência, não um valor.
    "impostosEscrituraFonte",
];

// LF-1163: um valor de IMT + Selo CALCULADO por nós deriva da aquisição, do
// empréstimo e da duração — não é uma oferta do banco. Não faz de um separador
// vazio um separador preenchido.
function simCellCountsAsValue(expenses, key, col) {
    const v = expenses?.[key]?.[col];
    if (v == null || String(v).trim() === "") return false;
    if (key === SIM_TAX_KEY && expenses?.impostosEscrituraFonte?.[col] === SIM_TAX_SOURCE_CALCULATED) return false;
    return true;
}

export function simScenarioIsFilled(scenario) {
    if (!scenario) return false;
    const expenses = scenario.expenses || {};
    return Object.entries(expenses).some(([key, values]) =>
            !SIM_NOT_OFFER_EXPENSES.includes(key) && (values || []).some((_, col) => simCellCountsAsValue(expenses, key, col))
        )
        || Object.values(scenario.rates || {}).some(values => (values || []).some(v => v != null && String(v).trim() !== ""));
}

// LF-100211 (U2): a COLUNA `col` do cenário já tem valores? Mesma regra do
// simScenarioIsFilled, só para uma coluna — o aviso «substituíram os valores»
// de uma FINE media o separador inteiro e aparecia numa coluna nova.
export function simColumnIsFilled(scenario, col) {
    if (!scenario || col == null || col < 0) return false;
    const expenses = scenario.expenses || {};
    return Object.keys(expenses).some(key => !SIM_NOT_OFFER_EXPENSES.includes(key) && simCellCountsAsValue(expenses, key, col))
        || Object.values(scenario.rates || {}).some(values => {
            const v = values?.[col];
            return v != null && String(v).trim() !== "";
        });
}

// Um cenário novo do mesmo processo: as colunas de banco do `source` (todas,
// ou só as que `keepColumn(nome, i)` aceita) com os valores herdados do
// processo (aquisição / empréstimo); tudo o resto vazio.
//
// LF-100211 (B1): uma FINE que cria um separador passa só as colunas do
// empréstimo ATUAL — copiar todas as colunas VAZIAS dos outros bancos fazia o
// relatório desse cenário anunciar 6 bancos para 1 oferta.
export function simScenarioLike(source, type, keepColumn = null, { key = null, name = "" } = {}) {
    const cols = (source?.banks || [])
        .map((_, i) => i)
        .filter(i => !keepColumn || keepColumn(source.banks[i], i));
    return {
        name: name || "",
        type,
        // LF-1467: só um cenário extra (aberto por «Novo cenário») tem chave.
        ...(key ? { key } : {}),
        // Um cenário novo é uma OFERTA nova: as células ficam vazias. O comum
        // dos impostos é legado (LF-1150, revertido a 08/09) e vai sempre vazio.
        impostosEscrituraComum: "",
        banks: cols.map(i => source.banks[i]),
        expenses: Object.fromEntries(Object.keys(source.expenses || {}).map(key => [
            key,
            cols.map(i => (
                key === "valorAquisicao" || key === "valorEmprestimo" ? (source.expenses[key]?.[i] || "") : ""
            )),
        ])),
        rates: Object.fromEntries(Object.keys(source.rates || {}).map(key => [key, cols.map(() => "")])),
    };
}

export function simFilledScenarioCount(scenarios = []) {
    return scenarios.filter(simScenarioIsFilled).length;
}

// Impostos de escritura (IMT + Imposto do Selo) — UM VALOR POR COLUNA.
//
// LF-1150 (04/09) tinha-os posto ao nível do cenário, iguais em todas as
// colunas. A 08/09 o Francisco reverteu a regra: cada banco pode aprovar um
// montante diferente (a CGD 210k, o BPI 300k) e o Imposto do Selo sobre o
// crédito (0,6 % do empréstimo) muda com ele — logo a simulação e os impostos
// são diferentes de banco para banco. A linha volta a ser de cada coluna, como
// os Custos Contratuais e o DPA; o que fica do LF-1150 é a comodidade de copiar
// um valor às outras colunas com um clique (simTaxCopyToOthers).
//
// `expenses.impostosEscritura[i]` continua a ser o valor EFETIVO da coluna —
// é o que a grelha, os totais, o PDF e a página do cliente leem. As chaves
// `impostosEscrituraComum` / `impostosEscrituraProprio` mantêm-se no modelo
// por compatibilidade com mapas gravados entre 04/09 e 08/09 (o servidor
// materializa sempre o efetivo por linha), mas já não governam nada: o comum
// vai sempre vazio na gravação, para o servidor guardar cada coluna tal e qual.
export const SIM_TAX_KEY = "impostosEscritura";
export const SIM_TAX_OWN_KEY = "impostosEscrituraProprio";
// LF-1163: proveniência da célula quando o valor é o nosso cálculo (o mesmo
// valor de ProcessManagementController::DEED_TAXES_SOURCE).
export const SIM_TAX_SOURCE_KEY = "impostosEscrituraFonte";
export const SIM_TAX_SOURCE_CALCULATED = "calculado_lf";

// André, 23/10: um Crédito Pessoal ou um Crédito ao Consumo não tem escritura de imóvel — não há
// impostos de escritura a calcular (o servidor recusa-os também, ver
// ProcessManagementController::deedTaxFinancingType). A célula fica para a GC.
// Mesma lista que App\Support\FinancingType::WITHOUT_PROPERTY (LF-1460).
export const SIM_NO_DEED_FINANCING_TYPES = ["Crédito Pessoal", "Crédito ao Consumo"];

export function simFinancingTypeHasDeed(financingType) {
    return !SIM_NO_DEED_FINANCING_TYPES.includes(String(financingType || "").trim());
}

/**
 * Escrever NUMA célula escreve só nessa célula. Muta o cenário (é sempre
 * chamado sobre um clone).
 */
export function simTaxSetCell(scenario, bankIdx, value) {
    if (!scenario?.expenses) return scenario;
    if (!scenario.expenses[SIM_TAX_KEY]) {
        scenario.expenses[SIM_TAX_KEY] = (scenario.banks || []).map(() => "");
    }
    scenario.expenses[SIM_TAX_KEY][bankIdx] = value == null ? "" : String(value);
    return scenario;
}

/**
 * Copiar o valor da coluna `bankIdx` para TODAS as outras colunas do cenário —
 * ação explícita da GC, nunca automática. Devolve o cenário mutado.
 */
export function simTaxCopyToOthers(scenario, bankIdx) {
    if (!scenario?.expenses) return scenario;
    const cells = scenario.expenses[SIM_TAX_KEY] || [];
    const value = cells[bankIdx];
    if (value == null || String(value).trim() === "") return scenario;
    const sources = scenario.expenses[SIM_TAX_SOURCE_KEY];
    for (let i = 0; i < (scenario.banks || []).length; i++) {
        if (i !== bankIdx) {
            cells[i] = String(value);
            // LF-1163: um valor copiado não é o cálculo DESTA coluna (o Selo do
            // crédito depende do empréstimo de cada uma) — passa a ser da GC.
            if (sources) sources[i] = "";
        }
    }
    return scenario;
}

/**
 * LF-1163 — colunas cujos impostos de escritura podemos (re)calcular sozinhos.
 *
 * Só se escreve onde a GC não escreveu: célula vazia, ou com um valor que já
 * era o nosso cálculo (e então segue a aquisição / o empréstimo / a duração
 * quando mudam). Nunca na coluna do empréstimo ATUAL de uma Transferência, e
 * só em colunas que já têm uma oferta (um separador vazio fica vazio). Precisa
 * do Valor do empréstimo e da Duração; a aquisição é opcional (sem ela só há
 * Selo do crédito).
 *
 * `key` muda quando muda alguma entrada do cálculo — é o que o editor usa
 * para não pedir duas vezes a mesma conta.
 */
export function simDeedTaxAutoTargets(scenario) {
    if (!scenario?.expenses) return [];
    const ex = scenario.expenses;
    const out = [];
    (scenario.banks || []).forEach((bank, col) => {
        if (simBankIsCurrentLoan(bank)) return;
        const current = String(ex[SIM_TAX_KEY]?.[col] ?? "").trim();
        const calculated = ex[SIM_TAX_SOURCE_KEY]?.[col] === SIM_TAX_SOURCE_CALCULATED;
        if (current !== "" && !calculated) return;
        const loan = String(ex.valorEmprestimo?.[col] ?? "").trim();
        const duracao = String(ex.duracao?.[col] ?? "").trim();
        if (simParseNum(loan) <= 0 || duracao === "") return;
        if (!simColumnIsFilled(scenario, col)) return;
        const valorAquisicao = String(ex.valorAquisicao?.[col] ?? "").trim();
        out.push({ col, bank, valorAquisicao, valorEmprestimo: loan, duracao, key: `${bank}|${valorAquisicao}|${loan}|${duracao}` });
    });
    return out;
}

/**
 * LF-1163 — o que o editor já pediu (ou encontrou feito), por SEPARADOR.
 *
 * A primeira versão guardava-o pela posição do separador: apagar um separador
 * punha o seguinte na posição dele, as entradas deixavam de bater certo e as
 * células vazias de um mapa já gravado eram preenchidas sozinhas. Cada
 * separador leva agora uma identidade só desta sessão (`SIM_TAB_UID`, que o
 * payload de gravação não lê) e o registo é por essa identidade.
 *
 *  - prime(scenarios): o mapa como veio do servidor fica como está — regista as
 *    entradas de todas as colunas calculáveis, sem pedir nada;
 *  - pending(scenario): as colunas deste separador cujas entradas ainda não
 *    foram pedidas (um separador sem identidade é novo nesta sessão: uma FINE);
 *  - mark(uid, target): o pedido saiu;
 *  - carry(rebuilt, previous): quando o servidor devolve os MESMOS separadores
 *    (mesmo número, mesmo tipo e chave, pela mesma ordem — o eco de uma
 *    gravação), o reconstruído herda as identidades; senão é um mapa outro e é
 *    registado como aberto agora. Devolve true quando herdou.
 *
 * A identidade é escrita no próprio objeto do separador (o JSON dos clones do
 * editor leva-a consigo); não entra na gravação nem no ecrã.
 */
export const SIM_TAB_UID = "_tabUid";

export function simDeedTaxLedger() {
    let seq = 0;
    const asked = new Map();
    const uid = (scenario) => {
        if (scenario[SIM_TAB_UID] == null) scenario[SIM_TAB_UID] = ++seq;
        return scenario[SIM_TAB_UID];
    };
    const slot = (id, target) => `${id}|${target.col}`;
    const prime = (scenarios) => (scenarios || []).forEach((scenario) => {
        const id = uid(scenario);
        simDeedTaxAutoTargets(scenario).forEach(t => asked.set(slot(id, t), t.key));
    });

    return {
        uid,
        prime,
        pending: (scenario) => {
            if (!scenario?.expenses) return [];
            const id = uid(scenario);
            return simDeedTaxAutoTargets(scenario).filter(t => asked.get(slot(id, t)) !== t.key);
        },
        mark: (id, target) => asked.set(slot(id, target), target.key),
        carry: (rebuilt, previous) => {
            const same = Array.isArray(previous) && previous.length === rebuilt.length
                && rebuilt.every((sc, i) => (sc?.type || null) === (previous[i]?.type || null)
                    && (sc?.key || null) === (previous[i]?.key || null));
            if (!same) {
                prime(rebuilt);
                return false;
            }
            rebuilt.forEach((sc, i) => {
                if (previous[i]?.[SIM_TAB_UID] != null) sc[SIM_TAB_UID] = previous[i][SIM_TAB_UID];
            });
            return true;
        },
    };
}

/**
 * LF-1163 — escreve o cálculo na coluna `col`, se a célula ainda o aceitar
 * (vazia ou já calculada: a GC pode ter escrito à mão durante o pedido).
 * Muta o cenário (chamado sobre um clone). Devolve true quando escreveu.
 */
export function simDeedTaxApply(scenario, col, value) {
    if (!scenario?.expenses || col == null || col < 0) return false;
    const ex = scenario.expenses;
    const current = String(ex[SIM_TAX_KEY]?.[col] ?? "").trim();
    if (current !== "" && ex[SIM_TAX_SOURCE_KEY]?.[col] !== SIM_TAX_SOURCE_CALCULATED) return false;
    if (!ex[SIM_TAX_KEY]) ex[SIM_TAX_KEY] = (scenario.banks || []).map(() => "");
    if (!ex[SIM_TAX_SOURCE_KEY]) ex[SIM_TAX_SOURCE_KEY] = (scenario.banks || []).map(() => "");
    ex[SIM_TAX_KEY][col] = value;
    ex[SIM_TAX_SOURCE_KEY][col] = SIM_TAX_SOURCE_CALCULATED;
    return true;
}

/**
 * LF-1163 (#697 validation, F1) — writes one value applied from a FINE into
 * column `col`. A deed-tax figure from the bank's FINE is the bank's, not our
 * calculation: its provenance is cleared, so the auto-recalculation never
 * replaces it with ours. Mutates the scenario (called on a clone).
 */
export function simFineApplyCell(scenario, bucket, key, col, value) {
    const cells = scenario?.[bucket]?.[key];
    if (!cells || col == null || col < 0) return false;
    cells[col] = value;
    if (bucket === "expenses" && key === SIM_TAX_KEY && scenario.expenses[SIM_TAX_SOURCE_KEY]) {
        scenario.expenses[SIM_TAX_SOURCE_KEY][col] = "";
    }
    return true;
}

// Títulos das vistas. São CUSTOS, não poupanças: cada tabela mostra o que o
// cliente PAGA em cada banco (prestação + seguros, e os custos únicos da
// escritura). Chamar-lhes "Poupança Mensal" era um erro de rótulo com
// consequência — o cliente lia a coluna mais alta como a que lhe poupava mais.
// A palavra "poupança" continua correta onde há mesmo uma poupança: a
// comparação com a prestação ATUAL numa transferência (FineReportWriter).
export const SIM_VIEWS = [
    { key: "primeiroMes", label: "1º Mês", title: "Custos de escritura — a pagar no início do processo" },
    { key: "mensal", label: "Mensal", title: "Custos Mensais" },
    { key: "anual", label: "Anual", title: "Custos Anuais" },
    { key: "final", label: "Até fim do empréstimo", title: "Custo Total Até ao Fim do Empréstimo" },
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

// Uma célula NUNCA PREENCHIDA não é um zero.
//
// Todas as colunas de dinheiro do mapa são TEXTO na base de dados
// (create_funding_simulation_maps_table): uma célula que ninguém preencheu vale
// "", não "0". Somá-la como zero fazia a comparação entre bancos mentir. Quando
// a cotação SOAP da Real Vida falha, o Seguro de Vida fica DELIBERADAMENTE em
// branco para a GC preencher à mão (ProcessManagementController devolve 422), e
// a coluna desse banco aparecia 14.400€ mais barata do que a do banco ao lado só
// porque o segurador esteve em baixo. Idem para a Duração: sem prazo, o "Custo
// total da operação" colapsava para os custos de escritura e o banco "ganhava"
// por 80×. Nada na página avisava.
//
// Regra, daqui para a frente: EM BRANCO ≠ 0. Um 0 escrito pela GC continua a
// valer zero — é uma AFIRMAÇÃO ("este banco não cobra isto") — mas o que não
// existe não entra em total nenhum.
export function simIsBlank(v) {
    return v == null || String(v).trim() === "";
}

// Como simParseNum, mas devolve null quando a célula está VAZIA. É esta a
// versão a usar em tudo o que alimenta um total.
export function simParseNumOrNull(v) {
    return simIsBlank(v) ? null : simParseNum(v);
}

// Parse a PT-formatted number ("1.234,56 €", "3", "3,5") into a float.
//
// "1.500" (só pontos, em grupos de três) são MIL E QUINHENTOS, não 1,5. As GCs
// escrevem células assim à mão — é por isso que FineReportWriter::mapNumber
// carrega a mesma heurística. Sem ela, a mesma célula valia 1.500,00€ no email
// e 1,50€ nesta página: todas as colunas de dinheiro do mapa são texto na base
// de dados, por isso a correção depende inteiramente de os parsers coincidirem.
// "1.5" (um só dígito depois do ponto) não corresponde ao padrão e continua a
// ser o decimal 1,5.
export function simParseNum(v) {
    if (v == null || v === "") return 0;
    if (typeof v === "number") return v;
    let s = String(v).trim().replace(/[€\s]/g, "");
    if (/^-?\d{1,3}(\.\d{3})+$/.test(s)) {
        s = s.replace(/\./g, "");
    } else if (s.includes(",") && s.includes(".")) {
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

// LF-100484 — a «Estrutura da taxa» é texto (vem da FINE: «Euribor a 12 meses +
// spread 1,10%») e o spread é uma célula à parte. Editar o spread deixava o texto
// com o valor antigo e a página do cliente mostrava os dois. Chama-se ao SAIR do
// campo (nunca por tecla), com o spread que o campo tinha ao entrar (`oldSpread`)
// e o que tem agora (`newSpread`). Troca só o número antigo, e só nas formas
// «spread N%» e «+ N%» (a placeholder do editor), pelo novo em pt-PT com 2
// decimais («1,80%», como CreditSimulatorService::fmtPct). Se o número antigo não
// aparecer (ou aparecer mais de uma vez nessas formas), devolve o texto como está.
function simSpreadNumber(v) {
    const raw = String(v ?? "").replace(/%/g, "").trim();
    if (!/^\d+(?:[.,]\d+)?$/.test(raw)) return null;
    return parseFloat(raw.replace(",", "."));
}

export function simSyncRateStructure(text, oldSpread, newSpread) {
    const current = text == null ? "" : String(text);
    const oldN = simSpreadNumber(oldSpread);
    const newN = simSpreadNumber(newSpread);
    if (current.trim() === "" || oldN === null || newN === null || oldN === newN) return current;
    const re = /((?:spread\s+|\+\s*))(\d+(?:[.,]\d+)?)(\s*%)/gi;
    const hits = [...current.matchAll(re)].filter((m) => simSpreadNumber(m[2]) === oldN);
    if (hits.length !== 1) return current;
    const m = hits[0];
    const fmt = newN.toFixed(2).replace(".", ",");
    const start = m.index + m[1].length;
    return current.slice(0, start) + fmt + current.slice(start + m[2].length);
}

// Valor calculado de uma célula, para uma vista, ou NULL se a célula (ou algo
// de que ela depende) estiver em branco. É a função-base: as versões numéricas
// abaixo derivam desta.
export function simCellValueOrNull(scenario, key, kind, bankIdx, view) {
    const base = simParseNumOrNull(scenario.expenses?.[key]?.[bankIdx]);
    if (base === null) return null;
    // Principal, duração e custos únicos da escritura não escalam com a vista
    // (o custo único é sempre o valor simples — uma vez, na escritura).
    if (kind === "principal" || kind === "duration" || kind === "onetime") return base;
    // Despesas mensais recorrentes (prestação + seguros):
    if (view === "anual") return base * 12;
    if (view === "final") {
        // Sem prazo não há "até ao fim do empréstimo" nenhum — nem sequer zero.
        const duracao = simParseNumOrNull(scenario.expenses?.duracao?.[bankIdx]);
        return duracao === null ? null : base * 12 * duracao;
    }
    return base; // mensal
}

// Compat numérica (0 em vez de null) para quem só precisa de um número.
// NÃO usar no caminho dos totais — é aí que o 0 mente.
export function simCellValue(scenario, key, kind, bankIdx, view) {
    return simCellValueOrNull(scenario, key, kind, bankIdx, view) ?? 0;
}

// As linhas de despesa de que DEPENDE cada total. Uma célula em branco numa
// destas linhas torna o total dessa coluna incomparável — e é isso, e não um
// zero, que tem de aparecer.
export const SIM_RECURRING_TOTAL_KEYS = SIM_TOTAL_KEYS;                       // mensal / anual
export const SIM_RECURRING_FINAL_KEYS = [...SIM_TOTAL_KEYS, "duracao"];        // recorrentes × prazo
export const SIM_ESCRITURA_TOTAL_KEYS = SIM_ONETIME_KEYS;                      // custos únicos

/**
 * As chaves de que depende o "grand total" de uma vista.
 *
 * `exclude` — linhas deixadas FORA do total por quem o desenha (LF-100420: o
 * simulador público não cota o Multirriscos). Não é a regra do branco a ser
 * contornada: o total passa a ser OUTRO total, mais estreito, e quem o desenha
 * tem de o dizer no rótulo (ver `excluded` em simBuildView).
 */
export function simTotalKeysForView(view, exclude = []) {
    const keys = view === "primeiroMes"
        ? SIM_ESCRITURA_TOTAL_KEYS
        : view === "final"
            ? [...SIM_RECURRING_FINAL_KEYS, ...SIM_ESCRITURA_TOTAL_KEYS]
            : SIM_RECURRING_TOTAL_KEYS;
    return keys.filter(k => !exclude.includes(k));
}

/** Rótulos das linhas em falta nesta coluna, de entre `keys` (vazio = completo). */
export function simMissingLabels(scenario, bankIdx, keys) {
    return keys
        .filter(k => simIsBlank(scenario.expenses?.[k]?.[bankIdx]))
        .map(k => SIM_EXPENSE_ROWS.find(r => r.key === k)?.label || k);
}

// Total das despesas recorrentes, escalado conforme a vista. NULL quando falta
// alguma das parcelas (ou o prazo, na vista "final"). As linhas em `exclude`
// não entram nem na soma nem na verificação do branco (ver simTotalKeysForView).
export function simRecurringTotalOrNull(scenario, bankIdx, view, exclude = []) {
    const summed = SIM_TOTAL_KEYS.filter(k => !exclude.includes(k));
    const keys = view === "final" ? [...summed, "duracao"] : summed;
    if (simMissingLabels(scenario, bankIdx, keys).length > 0) return null;
    const num = (k) => simParseNum(scenario.expenses[k][bankIdx]);
    const recurring = summed.reduce((acc, k) => acc + num(k), 0);
    if (view === "anual") return recurring * 12;
    if (view === "final") return recurring * 12 * num("duracao");
    return recurring; // mensal
}

// Soma dos custos únicos da escritura (uma vez — nunca ×12/duração). NULL
// quando falta alguma das parcelas: um IMT por preencher são milhares de euros,
// não zero.
export function simOnetimeTotalOrNull(scenario, bankIdx, exclude = []) {
    const summed = SIM_ONETIME_KEYS.filter(k => !exclude.includes(k));
    if (simMissingLabels(scenario, bankIdx, summed).length > 0) return null;
    return summed.reduce((acc, k) => acc + simParseNum(scenario.expenses[k][bankIdx]), 0);
}

// "Grand total" de uma vista, ou NULL se não for comparável:
//  - 1º mês  → só custos de escritura
//  - período → recorrentes (período completo) + custos de escritura
//  - mensal/anual → só recorrentes
export function simTotalValueOrNull(scenario, bankIdx, view, exclude = []) {
    if (view === "primeiroMes") return simOnetimeTotalOrNull(scenario, bankIdx, exclude);
    if (view === "final") {
        const recurring = simRecurringTotalOrNull(scenario, bankIdx, "final", exclude);
        const onetime = simOnetimeTotalOrNull(scenario, bankIdx, exclude);
        return recurring === null || onetime === null ? null : recurring + onetime;
    }
    return simRecurringTotalOrNull(scenario, bankIdx, view, exclude);
}

// Compat numérica dos totais (0 em vez de null). Mantidas porque há chamadores
// que só querem um número (ex.: o valor gravado em `despesas_totais`); nenhuma
// superfície visível ao cliente as usa.
export function simRecurringTotal(scenario, bankIdx, view) {
    return simRecurringTotalOrNull(scenario, bankIdx, view) ?? 0;
}
export function simOnetimeTotal(scenario, bankIdx) {
    return simOnetimeTotalOrNull(scenario, bankIdx) ?? 0;
}
export function simTotalValue(scenario, bankIdx, view) {
    return simTotalValueOrNull(scenario, bankIdx, view) ?? 0;
}

// Build a fully-computed, string-formatted table for one view (used by the PDF).
/**
 * @param {object} [opts]
 * @param {(bankName: string) => boolean} [opts.hasFine] — diz se o banco da
 *   coluna já entregou a FINE. Com esta função, a nota do total incompleto
 *   distingue "o banco ainda não enviou a FINE" (não há nada para a GC
 *   completar) de "a FINE veio mas faltam campos" (a GC completa-os). Sem ela,
 *   a nota lista sempre os campos em falta.
 * @param {string[]} [opts.excludeFromTotals] — linhas deixadas FORA de todos os
 *   totais (LF-100420: o simulador público não cota o Multirriscos, e com ele
 *   em branco nenhum total aparecia). Cada linha de total devolve em
 *   `excluded` os rótulos das linhas que lhe foram retiradas, para quem a
 *   desenha o dizer — um total mais estreito calado subestimava o custo.
 * @param {(n: number) => string} [opts.formatMoney] — formatador do dinheiro
 *   APRESENTADO. Por defeito simFmtMoney, cujo texto é também o que o editor da
 *   GC grava nas células; a página do cliente passa o formatador pt-PT.
 */
// LF-1819 — a Duração mostrava «40» sem unidade (validação de 13/11).
// «1 ano», «40 anos», «25,5 anos» (vírgula decimal pt-PT).
export function simFmtYears(val) {
    const n = Number(val);
    if (!Number.isFinite(n)) return String(val);
    return `${String(n).replace(".", ",")} ${n === 1 ? "ano" : "anos"}`;
}

export function simBuildView(scenario, viewKey, opts = {}) {
    const view = SIM_VIEWS.find(v => v.key === viewKey) || SIM_VIEWS[0];
    const rows = simRowsForView(viewKey);
    const exclude = Array.isArray(opts.excludeFromTotals) ? opts.excludeFromTotals : [];
    const fmtMoney = typeof opts.formatMoney === "function" ? opts.formatMoney : simFmtMoney;
    const expenseRows = rows.map(row => ({
        label: viewKey === "final" && row.kind === "onetime"
            ? `${row.label} (uma vez, na escritura)`
            : row.label,
        // "" numa célula em branco (o "—" é posto por quem desenha a tabela);
        // NUNCA "0,00€", que era indistinguível de um zero escrito pela GC.
        values: scenario.banks.map((_, i) => {
            const val = simCellValueOrNull(scenario, row.key, row.kind, i, viewKey);
            if (val === null) return "";
            return row.kind === "duration" ? simFmtYears(val) : fmtMoney(val);
        }),
    }));

    // Uma linha de total: valor formatado por coluna, "" onde não é comparável,
    // e a lista das linhas em falta que o explicam (por coluna).
    const buildTotalRow = (label, allKeys, compute, highlight) => {
        const keys = allKeys.filter(k => !exclude.includes(k));
        const missing = scenario.banks.map((_, i) => simMissingLabels(scenario, i, keys));
        return {
            label,
            highlight,
            missing,
            // As linhas de que este total depende (já sem as excluídas).
            keys,
            excluded: allKeys
                .filter(k => exclude.includes(k))
                .map(k => SIM_EXPENSE_ROWS.find(r => r.key === k)?.label || k),
            values: scenario.banks.map((_, i) => {
                const val = compute(i);
                return val === null ? "" : fmtMoney(val);
            }),
        };
    };

    // Total(s). No "período completo" a decomposição vem em 3 linhas.
    const totalRows = viewKey === "final"
        ? [
            buildTotalRow("Despesas recorrentes (período completo)", SIM_RECURRING_FINAL_KEYS, i => simRecurringTotalOrNull(scenario, i, "final", exclude), false),
            // "impostos incluídos" é literal e é preciso dizê-lo: esta soma
            // inclui o IMT + Imposto do Selo, ao contrário do "Valor
            // aproximado a pagar de Escritura" do relatório por email
            // (FineReportWriter), que só junta Custos Contratuais + DPA. Com
            // CC 202,80 + DPA 915,00 + IMT/Selo 8.500,00 são 1.117,80€ ali e
            // 9.617,80€ aqui — a mesma palavra, ~8.500€ de diferença. Cada
            // lado passa a nomear o seu âmbito.
            buildTotalRow("Custos de escritura, impostos incluídos (uma vez)", SIM_ESCRITURA_TOTAL_KEYS, i => simOnetimeTotalOrNull(scenario, i, exclude), false),
            buildTotalRow("Custo total da operação", simTotalKeysForView("final"), i => simTotalValueOrNull(scenario, i, "final", exclude), true),
        ]
        : [
            buildTotalRow("Despesas Totais", simTotalKeysForView(viewKey), i => simTotalValueOrNull(scenario, i, viewKey, exclude), true),
        ];
    // Backward-compat: totalRow = grand-total values (última linha).
    const totalRow = totalRows[totalRows.length - 1].values;

    // Colunas cujo total EM DESTAQUE não é comparável, e porquê. Quem desenha a
    // tabela (página do cliente, PDF, editor da GC) usa isto para dizer que o
    // total foi suprimido em vez de apresentar um número que não existe.
    const highlightRow = totalRows[totalRows.length - 1];
    const incomplete = scenario.banks
        .map((bank, i) => ({ bank, missing: highlightRow.missing[i] }))
        .filter(entry => entry.missing.length > 0);
    // 08/09 (Francisco): a nota dizia "falta Custos Contratuais, DPA — a tua
    // Gestora de Crédito completa-a" a bancos que simplesmente ainda não tinham
    // entregue a FINE. Quando se sabe que não há FINE, é isso que se diz.
    const hasFine = typeof opts.hasFine === "function" ? opts.hasFine : null;
    const withoutFine = hasFine ? incomplete.filter(e => !hasFine(e.bank)) : [];
    const missingFields = hasFine ? incomplete.filter(e => hasFine(e.bank)) : incomplete;
    const joinBanks = (list) => list.length <= 1
        ? list.join("")
        : list.slice(0, -1).join(", ") + " e " + list[list.length - 1];
    const noteParts = [];
    if (withoutFine.length > 0) {
        noteParts.push(
            `${joinBanks(withoutFine.map(e => e.bank))} ${withoutFine.length === 1 ? "ainda não enviou" : "ainda não enviaram"} a FINE`
        );
    }
    if (missingFields.length > 0) {
        noteParts.push(
            missingFields.map(e => `${e.bank} — falta ${e.missing.join(", ")}`).join("; ")
            + ", que a tua Gestora de Crédito completa"
        );
    }
    const incompleteNote = incomplete.length > 0
        ? "Total incompleto: " + noteParts.join(". ")
            + ". Sem estes valores a comparação com os outros bancos não é possível."
        : null;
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
    return { title: view.title, caveat, banks: scenario.banks, expenseRows, totalRows, totalRow, rateRows, incomplete, incompleteNote };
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
        // LF-1467: identidade de um cenário extra do mesmo tipo (null = o de sempre).
        key: sc.key || null,
        // LF-100522: a impressão que o servidor calculou (ver simScenarioFingerprint).
        serverFingerprint: sc.fingerprint || null,
        // LF-1150: IMT + Imposto do Selo do cenário. "" num mapa gravado antes
        // desta funcionalidade — cada coluna vale o que já lá estava.
        impostosEscrituraComum: sc.impostos_escritura_comum || "",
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
            // LF-100233 — qual BankFine preencheu esta coluna, se alguma; usado
            // só para o aviso de "FINE apagada" (a exclusão real é no servidor).
            // Sempre string: o frontend carimba String(id), e um número vindo do
            // servidor mudava a chave do payload (simMapPayloadKey) sem mudar nada.
            sourceBankFineId: col(b => (b.source_bank_fine_id == null ? "" : String(b.source_bank_fine_id))),
            multirriscos: col(b => b.multirriscos),
            outrasObrigacoes: col(b => b.outras_obrigacoes),
            custosOperacao: col(b => b.custos_operacao),
            // Valor EFETIVO da coluna (já materializado pelo servidor).
            impostosEscritura: col(b => b.impostos_escritura),
            // Colunas que DIVERGEM do valor comum do cenário (LF-1150).
            impostosEscrituraProprio: col(b => (b.impostos_escritura_proprio ? "1" : "")),
            // LF-1163: "calculado_lf" quando a célula traz o nosso cálculo de
            // IMT + Selo (simulador de crédito); vazio quando foi escrita à mão.
            impostosEscrituraFonte: col(b => b.impostos_escritura_fonte),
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
        // LF-1150: valor comum dos impostos da escritura, ainda por preencher.
        impostosEscrituraComum: "",
        banks,
        expenses: {
            valorAquisicao: Array(n).fill(acq),
            valorEmprestimo: Array(n).fill(cap),
            prestacao: Array(n).fill(""),
            duracao: Array(n).fill(""),
            seguroVida: Array(n).fill(""),
            seguroVidaFonte: Array(n).fill(""),
            sourceBankFineId: Array(n).fill(""),
            multirriscos: Array(n).fill(""),
            outrasObrigacoes: Array(n).fill(""),
            custosOperacao: Array(n).fill(""),
            impostosEscritura: Array(n).fill(""),
            impostosEscrituraProprio: Array(n).fill(""),
            impostosEscrituraFonte: Array(n).fill(""),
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

// ---- LF-100232: composição da linha DPA por banco ----
//
// Cada banco compõe a despesa DPA de forma diferente (UCI: solicitadoria + Casa
// Pronta; Santander: cinco registos…). A lista vem das definições do simulador
// (CreditSimulatorSettings::dpaCompositionsByBank), já indexada pelo código
// canónico do banco. Um banco sem entrada devolve [] — linha DPA genérica.

/** Parcelas do DPA do banco da coluna, ou [] quando não há composição conhecida. */
export function simDpaCompositionFor(compositions, bankName) {
    if (!compositions || simBankIsCurrentLoan(bankName)) return [];
    const code = simBankCanonical(bankName);
    const parts = code === '' ? null : compositions[code];
    return Array.isArray(parts) ? parts : [];
}

/** ["Registos prediais", "Documentos particulares"] → "Registos prediais + Documentos particulares" (split back on the server). */
export function simDpaPartsToText(parts) {
    return (parts || []).join(' + ');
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
 * Impressão digital de um cenário, como o servidor a guarda.
 *
 * LF-100522: para um cenário sem tipo o servidor usa um hash do nome
 * (`name#sha256`) e o navegador NÃO o recalcula: cada cenário que vem do
 * servidor traz a sua impressão (`serverFingerprint`, de
 * SimulationMapService::scenarioFingerprint). Só os separadores criados nesta
 * página, sem impressão do servidor, caem no cálculo local — e esse só sabe a
 * forma dos cenários com tipo (`type:<tipo>#<chave>`, LF-1467).
 */
export function simScenarioFingerprint(scenario) {
    if (scenario?.serverFingerprint) return scenario.serverFingerprint;
    const type = String(scenario?.type ?? '').trim();
    if (type !== '') {
        const key = String(scenario?.key ?? '').trim();
        return `type:${type}${key !== '' ? `#${key}` : ''}`;
    }
    return `name:${String(scenario?.name ?? '').trim()}`;
}

/**
 * Espelho de SimulationMapService::fingerprintMatches(): a impressão guardada
 * é a atual do cenário, ou (só sem tipo) a forma antiga `name:<nome>` dos links
 * enviados antes do LF-100522.
 */
export function simFingerprintMatches(stored, scenario) {
    if (stored === simScenarioFingerprint(scenario)) return true;
    const type = String(scenario?.type ?? '').trim();
    return type === '' && stored === `name:${String(scenario?.name ?? '').trim()}`;
}

/**
 * LF-1109 — índice da coluna que o mapa da GC destaca como a escolha do
 * cliente, ou -1.
 *
 * `bankChoice` é a prop do detalhe: `selected_bank_name`, e o cenário resolvido
 * no servidor (`selected_scenario_index`, `scenario_unresolved` —
 * SimulationMapService::chosenScenario). Regras:
 *  - sem escolha, ou cenário não resolvido (separadores renumerados depois da
 *    escolha) → nenhuma coluna;
 *  - com cenário, só o separador desse cenário destaca; sem cenário (escolha
 *    antiga) destaca pelo nome em qualquer separador;
 *  - com impressão digital, o separador tem de ser ainda o MESMO cenário: se a
 *    GC apagar um separador acima, a renumeração acontece nesta página antes
 *    de a live-sync trazer a prop nova, e a posição passaria a apontar para
 *    outra oferta;
 *  - o nome exato (normalizado) ganha ao canónico: «CGD/160.000» e
 *    «CGD/125.000» são as duas CGD, mas o cliente escolheu uma delas; o
 *    canónico só entra quando a GC renomeou a coluna («Caixa Geral de
 *    Depósitos»). A coluna ATUAL nunca responde por um banco.
 */
export function simChosenBankColumn(scenario, scenarioIdx, bankChoice) {
    const chosen = bankChoice?.selected_bank_name;
    if (!scenario || !chosen || bankChoice?.scenario_unresolved) return -1;
    const selectedIdx = bankChoice?.selected_scenario_index;
    if (selectedIdx !== null && selectedIdx !== undefined && Number(selectedIdx) !== scenarioIdx) return -1;
    const fingerprint = bankChoice?.selected_scenario_fingerprint;
    if (fingerprint && !simFingerprintMatches(fingerprint, scenario)) return -1;

    const target = simBankNormalize(chosen);
    const targetIsCurrent = simBankIsCurrentLoan(chosen);
    const exact = (scenario.banks || []).findIndex(b =>
        target !== '' && simBankNormalize(b) === target && simBankIsCurrentLoan(b) === targetIsCurrent);
    return exact !== -1 ? exact : simBankColumnIndex(scenario, chosen);
}

/**
 * LF-100233 — nomes dos bancos cuja coluna aponta para uma FINE
 * (`sourceBankFineId`) que já não existe em `fines` (a lista viva vinda do
 * processo, a mesma que alimenta "FINEs submetidas"). Espelha em JS a mesma
 * regra do FineReportWriter::writeFor() (PHP) — uma coluna sem
 * sourceBankFineId nunca foi rastreada (preenchida à mão) e não conta.
 * LF-100411: uma FINE que ainda existe mas já não é desta coluna (a GC mudou
 * o banco da FINE ou renomeou a coluna) conta como apagada, como no servidor
 * (simFineBelongsToColumn).
 * Derivado do estado já carregado na página, por isso fica sempre atual: ao
 * recarregar, ou depois de apagar/reenviar uma FINE, o resultado reflete
 * logo o estado novo, sem depender de ter clicado "Gerar rascunho".
 */
export function simOrphanedBankNames(scenarios = [], fines = []) {
    const liveById = new Map((fines || []).map(f => [String(f.id), f]));
    const names = new Set();
    for (const scenario of (scenarios || [])) {
        const sourceIds = scenario?.expenses?.sourceBankFineId || [];
        (scenario?.banks || []).forEach((name, i) => {
            const sourceId = sourceIds[i];
            if (!sourceId) return; // nunca rastreada — preenchida à mão
            const source = liveById.get(String(sourceId));
            // LF-100411: uma FINE viva que a GC passou para outro banco (ou uma
            // coluna renomeada para outro banco) já não sustenta esta coluna —
            // como no servidor, conta como sem FINE válida.
            if (!source || !simFineBelongsToColumn(source, name)) names.add(name);
        });
    }
    return [...names];
}

/**
 * LF-100411 — a FINE ainda pertence a esta coluna do mapa? Espelho de
 * SimulationMapService::fineBelongsToColumn() (PHP), que o FineReportWriter
 * usa para excluir o banco do rascunho da Mida: o mesmo banco (canónico), a
 * coluna da sua própria oferta a mais (`offer_label`), ou — banco fora da
 * tabela de aliases — um cabeçalho que começa pelo nome do banco. Os casos
 * estão em tests/js/fixtures/fineBelongsToColumn.json, corridos nos dois lados.
 */
export function simFineBelongsToColumn(fine, column) {
    if (simBankMatches(fine?.bank_name, column)) return true;
    const norm = simBankNormalize(column);
    if (fine?.offer_label != null && simBankNormalize(fine.offer_label) === norm) return true;
    const bank = simBankNormalize(fine?.bank_name);
    return bank !== '' && norm.startsWith(bank + ' ');
}

/**
 * LF-100233 — o que a confirmação do «Enviar» do relatório ao cliente lista:
 * por cenário que segue no PDF do mapa (os preenchidos, como o gerador do
 * PDF), as colunas cuja FINE de origem já não existe. Por cenário, não no
 * conjunto: a mesma CGD pode ter a FINE apagada num separador e viva noutro.
 * `labels` são os rótulos das abas (simScenarioLabels); o rótulo só segue
 * quando há mais do que um cenário preenchido — a mesma regra do PDF.
 * Devolve [] quando não há nada a confirmar.
 */
export function simSendFineWarnings(scenarios = [], fines = [], labels = []) {
    const filled = simFilledScenarioCount(scenarios || []);
    const out = [];
    (scenarios || []).forEach((scenario, idx) => {
        if (!simScenarioIsFilled(scenario)) return;
        const banks = simOrphanedBankNames([scenario], fines);
        if (!banks.length) return;
        out.push({ label: filled > 1 ? (labels[idx] ?? null) : null, banks });
    });
    return out;
}

/**
 * LF-100233 — ao reenviar a FINE de um banco (mesmo banco, mesmo cenário), o
 * servidor apaga a anterior e cria uma nova com outro id. Todas as colunas que
 * apontavam para uma das FINEs substituídas passam a apontar para a nova —
 * tenha a GC marcado campos ou não (sem isto, reenviar sem marcar nada deixava
 * a coluna a apontar para uma FINE que já não existe, e o banco saía do
 * relatório como «sem FINE válida»). Devolve cenários novos (sem mutar) e o
 * mesmo objeto quando nada muda.
 */
export function simRemapSourceFineIds(scenarios = [], replacedIds = [], newId = null) {
    if (!newId || !replacedIds?.length) return scenarios;
    const replaced = new Set(replacedIds.map(String));
    let changed = false;
    const next = (scenarios || []).map((scenario) => {
        const ids = scenario?.expenses?.sourceBankFineId;
        if (!ids || !ids.some((id) => id && replaced.has(String(id)))) return scenario;
        changed = true;
        return {
            ...scenario,
            expenses: {
                ...scenario.expenses,
                sourceBankFineId: ids.map((id) => (id && replaced.has(String(id)) ? String(newId) : id)),
            },
        };
    });
    return changed ? next : scenarios;
}

/**
 * LF-100233 — o que o aviso junto ao rascunho da Mida pode afirmar.
 *
 * `orphanNames` são os bancos do cenário ativo que HOJE não têm FINE válida
 * (simOrphanedBankNames). `draftExcludedBanks` é o `excluded_banks` devolvido
 * pelo servidor quando o rascunho foi gerado NESTA sessão, ou `null` quando o
 * rascunho mostrado é anterior (veio da base de dados, ou a geração falhou).
 *
 * - `excluded`: bancos que o servidor excluiu mesmo deste rascunho — só estes
 *   se podem dizer «excluídos».
 * - `stale`: órfãos que este rascunho NÃO excluiu (rascunho anterior, ou FINE
 *   apagada depois de gerar): o rascunho ainda os pode incluir, gera de novo.
 */
export function simDraftFineNotice(orphanNames = [], draftExcludedBanks = null) {
    const excluded = Array.isArray(draftExcludedBanks) ? [...draftExcludedBanks] : [];
    // Pelo nome da COLUNA, não pelo banco: desde a LF-100380 a CGD pode ter
    // duas colunas (duas ofertas), e a exclusão de uma não diz nada da outra.
    const colKey = (n) => String(n ?? "").trim().toUpperCase();
    const covered = new Set(excluded.map(colKey));
    const stale = (orphanNames || []).filter((n) => !covered.has(colKey(n)));
    return { excluded, stale };
}

/**
 * Acrescenta a coluna do banco ao cenário (mutando-o) e devolve o novo índice.
 * Todas as linhas crescem em conjunto, senão os arrays ficavam desalinhados.
 */
// Revisão L-17: `seeds` ({ valorAquisicao, valorEmprestimo }) semeia a coluna
// nova com os valores do processo, como qualquer outra coluna do mapa.
export function simAppendBankColumn(scenario, bankName, seeds = null) {
    scenario.banks.push(bankName || "");
    for (const key of Object.keys(scenario.expenses)) {
        const seed = seeds && Object.prototype.hasOwnProperty.call(seeds, key) ? seeds[key] : "";
        scenario.expenses[key].push(seed || "");
    }
    for (const key of Object.keys(scenario.rates)) scenario.rates[key].push("");
    // Uma coluna nova nasce vazia em TODAS as linhas — também nos impostos de
    // escritura, que desde 08/09 voltaram a ser de cada banco.
    return scenario.banks.length - 1;
}


/**
 * LF-100451 — colunas cujo «Valor de Aquisição» já não é o do pedido. O mapa
 * grava o valor por coluna (herdado do pedido ao nascer, ou escrito por uma
 * FINE), por isso mudar o valor no pedido depois NÃO chega às colunas já
 * gravadas. Isto devolve as que divergem, para o mapa as assinalar como
 * desatualizadas. Células vazias não contam; sem valor no pedido, nada diverge.
 *
 * @returns {Array<{scenarioIdx: number, col: number, bank: string, value: string}>}
 */
export function simAcquisitionDrift(scenarios = [], acquisition = "") {
    const process = acquisition ? Math.round(simParseNum(acquisition) * 100) : 0;
    if (!(process > 0)) return [];
    const drift = [];
    scenarios.forEach((scenario, scenarioIdx) => {
        (scenario?.expenses?.valorAquisicao || []).forEach((value, col) => {
            if (String(value ?? "").trim() === "") return;
            // A coluna ATUAL (Transferência) é o crédito que o cliente já tem: o seu
            // valor de aquisição pode legitimamente ser outro.
            if (simBankIsCurrentLoan(scenario.banks?.[col] || "")) return;
            if (Math.round(simParseNum(value) * 100) !== process) {
                drift.push({ scenarioIdx, col, bank: scenario.banks?.[col] || "", value: String(value) });
            }
        });
    });
    return drift;
}

/** Repõe o valor do pedido em todas as colunas que divergem (ver simAcquisitionDrift). */
export function simApplyAcquisition(scenarios = [], acquisition = "") {
    const drift = simAcquisitionDrift(scenarios, acquisition);
    if (drift.length === 0) return scenarios;
    const fmt = simFmtMoney(simParseNum(acquisition));
    return scenarios.map((scenario, scenarioIdx) => {
        const cols = drift.filter(d => d.scenarioIdx === scenarioIdx).map(d => d.col);
        if (cols.length === 0) return scenario;
        const valorAquisicao = scenario.expenses.valorAquisicao.map((v, i) => (cols.includes(i) ? fmt : v));
        return { ...scenario, expenses: { ...scenario.expenses, valorAquisicao } };
    });
}
