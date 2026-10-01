// LF-100211 — a revisão de uma FINE no Mapa de Simulações, sem React.
import { simParseNum, simFmtMoney, simScenarioIsFilled, simColumnIsFilled, simBankCanonical, simBankIsCurrentLoan, simBankNormalize, simScenarioLike, SIM_BANK_ALIASES } from "./simulationMap.js";

/**
 * Revisão O-1 — o separador de destino de cada bloco (cenário) de uma FINE,
 * resolvido UMA vez e usado pela pré-visualização e pela aplicação. A
 * pré-visualização comparava o 2.º bloco de um tipo com o 1.º separador desse
 * tipo, e a aplicação mandava-o para um separador novo: «(atual: …)» e checks
 * de outro separador, sem «novo cenário», e a 2.ª oferta ficava por aplicar.
 *
 * Por ordem, cada bloco vai para:
 *  - sem tipo: o separador ativo;
 *  - o n-ésimo bloco de um tipo: o n-ésimo separador desse tipo;
 *  - senão, um separador sem tipo e ainda vazio (o ativo primeiro), adotado;
 *  - senão, um separador novo (idx -1).
 *
 * @returns {Array<{kind: "existing"|"adopt"|"new", idx: number}>}
 */
export function fineGroupTargets(scenarios = [], groups = [], activeIdx = 0) {
    const types = scenarios.map(s => s?.type || null);
    const used = new Set();
    const canAdopt = (i) => i >= 0 && i < scenarios.length && !used.has(i) && !types[i] && !simScenarioIsFilled(scenarios[i]);

    return groups.map((group) => {
        if (!group?.type) {
            used.add(activeIdx);
            return { kind: "existing", idx: activeIdx };
        }
        let idx = types.findIndex((type, i) => type === group.type && !used.has(i));
        if (idx >= 0) {
            used.add(idx);
            return { kind: "existing", idx };
        }
        idx = canAdopt(activeIdx) ? activeIdx : types.findIndex((_, i) => canAdopt(i));
        if (idx >= 0) {
            types[idx] = group.type;
            used.add(idx);
            return { kind: "adopt", idx };
        }
        return { kind: "new", idx: -1 };
    });
}

/**
 * Revisão O-2 — as colunas de banco de TODOS os separadores, sem repetidos, as
 * do separador ativo primeiro. A revisão só via as colunas do separador aberto:
 * com «Cenário 1» aberto, a FINE de um banco que só tinha coluna noutro
 * separador não era reconhecida e aparecia como «(nova coluna)». Repetido = o
 * mesmo nome canónico E o mesmo lado da coluna ATUAL («BCP ATUAL» não é «BCP»).
 * A coluna de destino continua a ser resolvida por nome em cada separador.
 */
export function fineBankOptions(scenarios = [], activeIdx = 0, fines = []) {
    const ordered = [scenarios[activeIdx], ...scenarios.filter((_, i) => i !== activeIdx)];
    const seen = new Set();
    const names = [];
    const at = new Map();
    for (const scenario of ordered) {
        for (const name of (scenario?.banks || [])) {
            const code = simBankCanonical(name);
            const key = `${code}|${simBankIsCurrentLoan(name)}`;
            if (code === "") continue;
            if (seen.has(key)) {
                // LF-100380: o banco é representado pelo cabeçalho que é SÓ o
                // banco («CGD»), não pelo de uma oferta a mais («CGD – Obras»)
                // que calhou vir primeiro.
                const i = at.get(key);
                if (!fineIsBareBankHeader(names[i]) && fineIsBareBankHeader(name)) names[i] = name;
                continue;
            }
            seen.add(key);
            at.set(key, names.length);
            names.push(name);
        }
    }
    // LF-100380: um banco cuja única coluna é a de uma oferta a mais («CGD –
    // Obras») aparece pelo código («CGD»): escolher a oferta como «o banco»
    // escrevia a FINE principal numa segunda coluna com esse nome.
    const offerNames = new Set((fines || []).filter((f) => f?.offer_label).map((f) => simBankNormalize(f.offer_label)));
    return names.map((name) => (offerNames.has(simBankNormalize(name)) ? simBankCanonical(name) : name));
}

/**
 * O separador que uma FINE cria: só as colunas do empréstimo ATUAL da origem
 * (LF-100211 B1). Numa Transferência a coluna ATUAL existe SEMPRE — quando o
 * separador de origem não a tem (a GC removeu-a ou renomeou-a), nasce uma com
 * os valores do processo (`seeds`: valorAquisicao / valorEmprestimo); sem ela o
 * relatório desse cenário não tem com que comparar. A coluna do banco da FINE
 * junta-se depois, com simAppendBankColumn.
 *
 * Revisão C-4: o empréstimo atual não muda de cenário para cenário — a coluna
 * ATUAL vem INTEIRA (prestação, prazo, spread, TAN, estrutura) do primeiro
 * separador que a tenha preenchida (a origem primeiro, depois `scenarios`). Só
 * com a aquisição/empréstimo do processo, o relatório desse separador ficava
 * sem a situação atual com que comparar.
 */
export function fineNewScenario(source, type, { isTransfer = false, seeds = null, scenarios = [] } = {}) {
    const tab = simScenarioLike(source, type, (name) => simBankIsCurrentLoan(name));
    if (!isTransfer) return tab;

    let donor = null;
    let donorCol = -1;
    for (const candidate of [source, ...scenarios.filter(s => s !== source)]) {
        const col = (candidate?.banks || []).findIndex(name => simBankIsCurrentLoan(name));
        if (col >= 0 && simColumnIsFilled(candidate, col)) {
            donor = candidate;
            donorCol = col;
            break;
        }
    }

    let atual = tab.banks.findIndex(name => simBankIsCurrentLoan(name));
    if (atual < 0) {
        tab.banks.unshift(donor ? donor.banks[donorCol] : "ATUAL");
        for (const key of Object.keys(tab.expenses)) tab.expenses[key].unshift((seeds && seeds[key]) || "");
        for (const key of Object.keys(tab.rates)) tab.rates[key].unshift("");
        atual = 0;
    }
    if (donor) {
        for (const key of Object.keys(tab.expenses)) tab.expenses[key][atual] = donor.expenses?.[key]?.[donorCol] ?? "";
        for (const key of Object.keys(tab.rates)) tab.rates[key][atual] = donor.rates?.[key]?.[donorCol] ?? "";
    }
    return tab;
}

// ---- LF-100380: duas ofertas do mesmo banco no mesmo cenário ----
//
// A CGD pode mandar duas FINEs com o mesmo tipo de taxa («aquisição» e
// «aquisição + obras»). O servidor já não substitui uma pela outra sem que a
// GC escolha: substituir UMA FINE concreta, ou criar um novo cenário de
// comparação — uma coluna a mais no mapa, cujo cabeçalho é o nome da oferta.

/** Tamanho máximo do nome de uma oferta (BankFine::OFFER_LABEL_MAX). */
export const FINE_OFFER_LABEL_MAX = 60;

let fineAliasNorms = null;
function fineIsBareBankName(norm) {
    if (!fineAliasNorms) {
        fineAliasNorms = new Set(Object.values(SIM_BANK_ALIASES).flat().map(simBankNormalize).filter(Boolean));
    }
    return fineAliasNorms.has(norm);
}

/**
 * Cabeçalho da coluna de uma oferta a mais, ou null quando o nome não serve.
 * Espelho de BankFine::offerColumnName() (PHP): um nome que não designa o
 * banco ganha-o à frente («Aquisição + obras» → «CGD – Aquisição + obras»); um
 * nome que é só o banco, ou o do empréstimo atual, é recusado.
 */
export function fineOfferColumnName(bankName, label) {
    const bank = String(bankName ?? "").replace(/\s+/g, " ").trim();
    let name = String(label ?? "").replace(/\s+/g, " ").trim();
    if (!name || !bank) return null;
    const bankNorm = simBankNormalize(bank);
    let norm = simBankNormalize(name);
    const labelCode = simBankCanonical(name);
    const bankCode = simBankCanonical(bank);
    // O prefixo só vale se o nome não designar OUTRO banco conhecido (revisão r12).
    const namesOther = labelCode !== bankCode && Object.prototype.hasOwnProperty.call(SIM_BANK_ALIASES, labelCode);
    const namesBank = labelCode === bankCode
        || (bankNorm !== "" && norm.startsWith(bankNorm + " ") && !namesOther);
    if (!namesBank) {
        name = `${bank} – ${name}`;
        norm = simBankNormalize(name);
    }
    if (norm === "" || norm === bankNorm || fineIsBareBankName(norm)) return null;
    if (simBankIsCurrentLoan(name)) return null;
    return name.slice(0, FINE_OFFER_LABEL_MAX);
}

/**
 * As FINEs já submetidas que ocupam o lugar desta: o mesmo banco no mesmo
 * cenário. A MESMA chave que o servidor usa em submitAnalysedFine: o contacto
 * do banco, ou o nome que designa o mesmo banco (canonicamente) — uma coluna
 * renomeada («CGD – AQUISIÇÃO») continua a ser a CGD (revisão r10 F1).
 */
export function fineSlotConflicts(fines = [], { bankContactId = null, bankName = "", scenarioType = null } = {}) {
    const type = scenarioType || null;
    const code = simBankCanonical(bankName);
    return (fines || []).filter((f) => {
        const sameBank = (bankContactId && String(f.bank_contact_id ?? "") === String(bankContactId))
            || (code !== "" && simBankCanonical(f.bank_name) === code);
        // «BCP ATUAL» nunca partilha o lugar das ofertas do BCP (revisão r11 M1).
        return sameBank && simBankIsCurrentLoan(f.bank_name) === simBankIsCurrentLoan(bankName)
            && (f.scenario_type || null) === type;
    });
}

/** Como a GC vê cada FINE em conflito no diálogo. */
export function fineConflictLabel(fine, bankName = "") {
    const name = fine?.offer_label || bankName || fine?.bank_name || "FINE";
    return fine?.original_name ? `${name} (${fine.original_name})` : name;
}

/**
 * O nome sugerido para o novo cenário de comparação: o banco + a finalidade
 * que a FINE indica («CGD – Aquisição e obras»); sem finalidade, «CGD –
 * Opção 2». Nunca um nome que já está a uso neste lugar.
 */
export function fineDefaultOfferLabel(bankName, purpose, conflicts = []) {
    const taken = new Set((conflicts || []).map((f) => simBankNormalize(f.offer_label || f.bank_name || bankName)));
    taken.add(simBankNormalize(bankName));
    const base = fineOfferColumnName(bankName, purpose) || fineOfferColumnName(bankName, `Opção ${(conflicts || []).length + 1}`);
    if (!base) return "";
    let candidate = base;
    for (let n = 2; taken.has(simBankNormalize(candidate)) && n < 50; n++) {
        candidate = `${base.slice(0, FINE_OFFER_LABEL_MAX - 5)} (${n})`;
    }
    return candidate;
}

/**
 * A coluna do separador onde esta FINE escreve.
 *  - `fineId` (substituir): a coluna que essa FINE preencheu (sourceBankFineId);
 *  - `offerLabel`: a coluna com esse cabeçalho, ou -1 (cria-se, com esse nome);
 *  - senão, a coluna PRINCIPAL do banco — pelo nome canónico, saltando as
 *    colunas das ofertas a mais (cabeçalho = offer_label de uma FINE viva, ou
 *    preenchidas por uma dessas FINEs). Sem isto a FINE principal da CGD
 *    escrevia por cima da coluna «CGD – Aquisição + obras».
 */
export function fineTargetColumnIndex(scenario, bankName, { fineId = null, offerLabel = null, fines = [] } = {}) {
    if (!scenario) return -1;
    const banks = scenario.banks || [];
    const ids = scenario.expenses?.sourceBankFineId || [];
    if (fineId) {
        const byId = ids.findIndex((id) => id && String(id) === String(fineId));
        if (byId >= 0) return byId;
    }
    if (offerLabel) {
        const norm = simBankNormalize(offerLabel);
        return banks.findIndex((b) => simBankNormalize(b) === norm);
    }
    const target = simBankCanonical(bankName);
    if (target === "") return -1;
    const isCurrent = simBankIsCurrentLoan(bankName);
    const extra = (fines || []).filter((f) => f?.offer_label);
    const extraNames = new Set(extra.map((f) => simBankNormalize(f.offer_label)));
    const extraIds = new Set(extra.map((f) => String(f.id)));
    // O banco tem uma oferta a mais viva? Só então um cabeçalho que não é SÓ
    // o banco («CGD – Terreno») deixa de ser a coluna principal. Sem ofertas a
    // mais, qualquer coluna do banco serve, como antes («CGD/125.000» feita à
    // mão, «CGD Habitação»).
    // Por separador, como no servidor ($hasExtraOffer): só as ofertas do cenário
    // deste separador (ou sem cenário) contam.
    const bankHasExtra = extra.some((f) => simBankCanonical(f.bank_name) === target && fineFitsScenario(f, scenario));
    const chosen = simBankNormalize(bankName);
    // Uma coluna carimbada com a FINE principal do banco É a coluna principal,
    // mesmo renomeada («CGD – Aquisição»), como no servidor (revisão r7/r8).
    const mainIds = new Set((fines || []).filter((f) => f && !f.offer_label && simBankCanonical(f.bank_name) === target && fineFitsScenario(f, scenario)).map((f) => String(f.id)));
    return banks.findIndex((b, i) => simBankCanonical(b) === target
        && simBankIsCurrentLoan(b) === isCurrent
        && (isCurrent || !bankHasExtra || fineIsBareBankHeader(b) || simBankNormalize(b) === chosen || (ids[i] && mainIds.has(String(ids[i]))))
        && !extraNames.has(simBankNormalize(b))
        && !(ids[i] && extraIds.has(String(ids[i]))));
}

/** A FINE serve este separador? (a mesma regra do finesForScenario) */
function fineFitsScenario(fine, scenario) {
    return !fine?.scenario_type || (!!scenario?.type && fine.scenario_type === scenario.type);
}

/**
 * LF-100380 — a nota «sem FINE» do PDF do mapa, por COLUNA (a mesma regra da
 * página do cliente): a coluna de uma oferta a mais só tem FINE com a sua; a
 * FINE principal do banco conta para um cabeçalho que é só o banco e — sem
 * ofertas a mais do banco neste separador — para qualquer coluna do banco.
 */
export function fineColumnHasFine(fines = [], columnName = "", scenario = null) {
    // A mesma tolerância de sempre desta nota: num separador sem tipo, qualquer
    // FINE do banco conta.
    const live = (fines || []).filter((f) => !f?.scenario_type || !scenario?.type || f.scenario_type === scenario.type);
    const norm = simBankNormalize(columnName);
    if (live.some((f) => f.offer_label && simBankNormalize(f.offer_label) === norm)) return true;
    const code = simBankCanonical(columnName);
    if (code === "") return false;
    const bankHasExtra = live.some((f) => f.offer_label && simBankCanonical(f.bank_name) === code);
    // A coluna carimbada com a FINE principal do banco é a principal, mesmo
    // renomeada (revisão r7/r8).
    const col = (scenario?.banks || []).indexOf(columnName);
    const sourceId = col >= 0 ? scenario?.expenses?.sourceBankFineId?.[col] : null;
    // A coluna de uma oferta a mais renomeada continua presa à sua FINE (como
    // no servidor) — revisão r9 L1.
    if (sourceId && live.some((f) => f.offer_label && String(f.id) === String(sourceId) && simBankCanonical(f.bank_name) === code)) return true;
    const isMainColumn = !!sourceId && live.some((f) => !f.offer_label && String(f.id) === String(sourceId) && simBankCanonical(f.bank_name) === code);
    if (bankHasExtra && !fineIsBareBankHeader(columnName) && !isMainColumn) return false;
    return live.some((f) => !f.offer_label && simBankCanonical(f.bank_name) === code);
}

/**
 * O cabeçalho designa SÓ o banco (a oferta principal)? Um alias de um banco
 * conhecido, ou — banco fora da tabela — o nome inteiro é a identidade.
 * Espelho de SimulationMapService::isBareBankHeader() (PHP).
 */
export function fineIsBareBankHeader(name) {
    const norm = simBankNormalize(name);
    if (norm === "") return false;
    if (fineIsBareBankName(norm)) return true;
    return simBankCanonical(name) === norm.toUpperCase();
}

/**
 * LF-100380 — a short caption that tells apart the map columns of one bank
 * when that bank has more than one in the tab (two offers of the CGD). Long
 * bank names truncate the header input, so «CCAM DOURO E SABOR C R L» and
 * «CCAM DOURO E SABOR C R L – Aquisição + obras» looked identical. Returns the
 * offer part of the header (after « – »), «principal» for the column that is
 * only the bank, the whole header otherwise — or null when the bank has a
 * single column (nothing to tell apart). The current-loan column is never an
 * offer.
 */
export function fineColumnOfferCaption(banks = [], index = 0) {
    const name = String((banks || [])[index] ?? '').trim();
    const code = simBankCanonical(name);
    if (!name || code === '' || simBankIsCurrentLoan(name)) return null;
    // Same bank: the same canonical code, or — for a bank outside the alias
    // table, whose code is its whole name — one header starting with the other
    // (the server's fineBelongsToColumn rule).
    const norm = simBankNormalize(name);
    const sameBank = (b) => {
        if (simBankCanonical(b) === code) return true;
        const other = simBankNormalize(b);
        return other !== '' && (norm.startsWith(other + ' ') || other.startsWith(norm + ' '));
    };
    const siblings = (banks || []).filter((b) => sameBank(b) && !simBankIsCurrentLoan(b));
    if (siblings.length < 2) return null;
    const offer = name.match(/\s[–-]\s(.+)$/);
    if (offer) return offer[1].trim();
    return fineIsBareBankHeader(name) ? 'principal' : name;
}

/**
 * Aviso (não bloqueante) do diálogo de revisão quando a FINE não foi lida da
 * camada de texto do PDF: `ocr` = reconhecimento de texto local, `vision` =
 * páginas lidas como imagem. `lowQuality` só vem do OCR e reforça o aviso.
 * Devolve null para uma FINE lida do texto (ou resposta antiga sem `source`).
 */
export function fineSourceWarning(source, lowQuality = false) {
    if (source === 'ocr') {
        return lowQuality
            ? 'Esta FINE foi lida por reconhecimento de texto (OCR) e a leitura parece fraca (digitalização de má qualidade?). Confirma TODOS os valores com o documento antes de aplicar.'
            : 'Esta FINE foi lida por reconhecimento de texto (OCR). Confirma os valores com o documento antes de aplicar.';
    }
    if (source === 'vision') {
        return 'Esta FINE foi lida a partir das imagens das páginas. Confirma os valores com o documento antes de aplicar.';
    }
    return null;
}

/**
 * LF-100451 — o valor de aquisição do PEDIDO (definido pela gestora) prevalece
 * sobre o que a FINE indica. Devolve null quando não há conflito (o pedido não
 * tem valor, ou a FINE concorda com ele); senão os dois valores já formatados,
 * para o aviso «A FINE indica X; o pedido tem Y — fica o do pedido» e para
 * decidir que o campo da FINE começa desmarcado. Nunca bloqueia nada.
 *
 * @returns {null | {fine: string, process: string}}
 */
export function fineAcquisitionConflict(proposed, processValue) {
    const process = simParseNum(processValue);
    if (!(process > 0)) return null;
    const fine = simParseNum(proposed);
    if (Math.round(fine * 100) === Math.round(process * 100)) return null;
    return { fine: simFmtMoney(fine), process: simFmtMoney(process) };
}
