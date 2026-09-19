// LF-100211 — a revisão de uma FINE no Mapa de Simulações, sem React.
import { simScenarioIsFilled, simColumnIsFilled, simBankCanonical, simBankIsCurrentLoan, simScenarioLike } from "./simulationMap.js";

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
export function fineBankOptions(scenarios = [], activeIdx = 0) {
    const ordered = [scenarios[activeIdx], ...scenarios.filter((_, i) => i !== activeIdx)];
    const seen = new Set();
    const names = [];
    for (const scenario of ordered) {
        for (const name of (scenario?.banks || [])) {
            const code = simBankCanonical(name);
            const key = `${code}|${simBankIsCurrentLoan(name)}`;
            if (code === "" || seen.has(key)) continue;
            seen.add(key);
            names.push(name);
        }
    }
    return names;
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
