/**
 * Health-insurance simulator (Real Vida / RVS): which optional coverages may be
 * held together, and what picking one does to the rest.
 *
 * Two rules live here.
 *
 * 1. AT MOST ONE VALUE PER CATEGORY (LF-213, PR #209). A coverage offered at,
 *    say, 1.000 € and 2.000 € is one category with two values; picking one
 *    clears the other. Option keys are `${planType}-${coverageCode}-${capital}`;
 *    the category is the coverage within a plan (planType + code) and the
 *    trailing capital is the value.
 *
 * 2. THE REAL VIDA EXCLUSION MATRIX (LF-100172 / LF-100173 §5) — exclusions
 *    BETWEEN different coverage codes, plus one dependency. This was the half of
 *    LF-213 that stood blocked: the matrix was not in the repo and wiring it
 *    would have been guessing. It no longer is. On 02/09/2026 it was transcribed
 *    from Real Vida's OWN simulator code — their site ships an unminified
 *    development build, `simulador.realvidaseguros.pt/_next/static/chunks/
 *    components_simulador_SaudeResultado_index_js.js` — and written up in
 *    `ProjectsTasks/lf-seguros/LF-100173.md` §5.
 *
 *    CAVEAT, and it is not a small one: that is READ OFF THEIR CODE, not a
 *    specification Real Vida signed. Written confirmation is still OUTSTANDING
 *    (LF-100173 §8, question 2). Treat the tables below as our best reading of
 *    their behaviour, and re-check them against their answer when it arrives.
 *
 * THE TWO RULES STACK — rule 1 STAYS ON TOP of the matrix, and deleting it to
 * "match the transcribed matrix" would be a regression, not a tidy-up. Their
 * matrix gives plan 42 (Total) a single group, `[45, 43_250, 43_500]`, and no
 * group for the two Ambulatório capitals. That is not because the Total lets you
 * hold both: it is because THEIR SCREEN NEVER DRAWS THOSE ROWS IN THE TOTAL —
 * Ambulatório, Reforços, Internacional and Morte por Acidente are already
 * included in the Total's premium, so there is nothing there to exclude. OUR
 * screen draws them, because the API returns the Completo's same ten optionals
 * in the Total response (LF-100173 §2.1, §6.4). So their matrix is complete FOR
 * THEIR SCREEN and incomplete FOR OURS. Drop rule 1 and the Total would let a
 * customer hold Ambulatório 1.000 € and 2.000 € at once — an exclusion PR #209
 * already shipped, undone in the name of fidelity to a table written for a
 * different screen.
 *
 * That is the general hazard of transcribing someone else's rules: you inherit
 * the assumptions of the UI they were written for, and those assumptions are
 * invisible in the table.
 *
 * Their own footnotes, which are the reasons behind the groups:
 *   - «A cobertura de Morte por Acidente e a cobertura de Ambulatório em Caso de
 *     Acidente são de subscrição cumulativa» — code 4 is ONE coverage covering
 *     both; they never exclude each other.
 *   - «A cobertura de Ambulatório em Caso de Acidente não pode ser subscrita em
 *     simultâneo com a cobertura de Ambulatório» — hence 4 sits in the same
 *     group as 42 (Capital Ambulatório).
 *   - «O Reforço de capital de Ambulatório por Doenças Graves apenas disponível
 *     na opção 2 000 € Ambulatório – Capital» — hence 36 depends on 42 @ 2000.
 *   - «Ambulatório Consultas — disponível apenas na Rede» — hence 46 in that
 *     group too.
 * There is NO exclusion involving 17 (Reforço Hospitalização) or 23
 * (Internacional): those are free to combine with anything.
 *
 * WHY THIS IS ENFORCED HERE AND NOWHERE ELSE: the selection never leaves the
 * browser. It is local React state in `SimulatorHealthResult.jsx` summing
 * `premioTotal` lines for display; no request carries it, so no server can
 * reject an impossible combination. Before this, the screen priced
 * «Estomatologia 500 €» together with «Dentinet» at 41,01 € — a policy Real
 * Vida does not sell. There is no second line of defence.
 */

/**
 * Mutually exclusive groups, per plan (`disableGroup` in their code): picking
 * any member clears every other member of the same group. Keys are ours
 * (`${planType}-${code}-${capital}`); their names are `plano[codigo]` /
 * `plano[codigo_capital]`.
 *
 * The groups differ BY PLAN and are written out per plan on purpose — Simples
 * offers Ambulatório at a single capital (the API sends `capital: 0`) while
 * Completo offers 1.000 € and 2.000 €, so one global rule would be wrong.
 */
export const healthExclusionGroups = {
    // Simples: Capital Ambulatório 1.000 € OU Ambulatório Consultas OU Morte
    // por Acidente (+ Ambulatório em Caso de Acidente).
    40: [
        ["40-42-0", "40-46-0", "40-4-0"],
        ["40-45-0", "40-43-250", "40-43-500"],
    ],
    // Completo: o mesmo, com os dois capitais de Ambulatório dentro do grupo.
    41: [
        ["41-42-1000", "41-42-2000", "41-46-0", "41-4-0"],
        ["41-45-0", "41-43-250", "41-43-500"],
    ],
    // Total: no simulador deles só Estomatologia/Dentinet são escolhíveis — o
    // resto já está incluído no plano. A nossa API devolve na mesma as 10
    // opcionais do Completo (LF-100173 §2.1 e §6.4), por isso este grupo é o
    // único que a matriz deles cobre aqui. Ver a nota no fim do ficheiro.
    //
    // NÃO acrescentar aqui um grupo para os capitais de Ambulatório a pensar que
    // falta: a exclusão entre 42-42-1000 e 42-42-2000 já existe, vem da regra 1
    // (uma capital por cobertura) e está testada. E NÃO apagar a regra 1 para
    // «ficar igual à matriz deles» — ver o parágrafo THE TWO RULES STACK no topo
    // do ficheiro. A matriz deles está completa para o ecrã DELES.
    42: [
        ["42-45-0", "42-43-250", "42-43-500"],
    ],
};

/**
 * Dependencies (`dependenceGroup` in their code): picking the dependent
 * auto-selects everything it requires, and losing a requirement — by
 * unselecting it OR by it being cleared through an exclusion group — unselects
 * the dependent.
 *
 * Only one, and only in Completo: Reforço de capital de Ambulatório por Doenças
 * Graves (36) exists only on top of Ambulatório 2.000 € (42 @ 2000).
 */
export const healthDependencies = {
    "41-36-0": ["41-42-2000"],
};

/**
 * The category an option key belongs to: everything except the trailing value.
 * @param {string} key
 * @returns {string}
 */
export function optionCategory(key) {
    const parts = String(key).split("-");
    if (parts.length <= 1) {
        return String(key);
    }
    return parts.slice(0, -1).join("-");
}

/** The plan segment of an option key (`41-42-2000` → `41`). */
function optionPlan(key) {
    return String(key).split("-")[0];
}

/**
 * The exclusion-group mates of `key` (rule 2). The other values of its own
 * category (rule 1) are computed from the key itself, not listed here, so a
 * capital the matrix never mentions is still exclusive with its siblings.
 * @param {string} key
 * @returns {Set<string>}
 */
function groupMatesOf(key) {
    const mates = new Set();
    for (const group of healthExclusionGroups[optionPlan(key)] || []) {
        if (!group.includes(key)) {
            continue;
        }
        for (const member of group) {
            if (member !== key) {
                mates.add(member);
            }
        }
    }
    return mates;
}

/** Add `key` (and whatever it requires), clearing everything it conflicts with. */
function select(set, key, seen = new Set()) {
    if (seen.has(key)) {
        return;
    }
    seen.add(key);

    const mates = groupMatesOf(key);
    const category = optionCategory(key);
    for (const existing of Array.from(set)) {
        if (mates.has(existing) || optionCategory(existing) === category) {
            set.delete(existing);
        }
    }
    set.add(key);

    for (const required of healthDependencies[key] || []) {
        if (!set.has(required)) {
            select(set, required, seen);
        }
    }
}

/**
 * Drop any selected option whose requirements are no longer all selected. Runs
 * to a fixed point so a chain (were one ever added) unwinds in one go.
 */
function dropUnsatisfiedDependents(set) {
    let changed = true;
    while (changed) {
        changed = false;
        for (const key of Array.from(set)) {
            const required = healthDependencies[key];
            if (required && !required.every((dep) => set.has(dep))) {
                set.delete(key);
                changed = true;
            }
        }
    }
}

/**
 * Toggle one optional coverage under both rules above. Selecting clears the
 * other values of its category and its exclusion-group mates, and pulls in
 * anything it requires; unselecting removes it and anything that required it.
 * Pure — returns a new Set.
 *
 * @param {Set<string>|Iterable<string>} selected current selection
 * @param {string} key the toggled option's key
 * @returns {Set<string>}
 */
export function toggleHealthOption(selected, key) {
    const next = new Set(selected);

    if (next.has(key)) {
        next.delete(key);
    } else {
        select(next, key);
    }

    dropUnsatisfiedDependents(next);
    return next;
}

/*
 * ABERTO, e deliberadamente não resolvido aqui (LF-100173 §6.4 e §8 pergunta 4):
 * no plano Total (42) a API devolve como opcionais as mesmas 10 coberturas do
 * Completo, mas o simulador da Real Vida só deixa escolher Estomatologia/
 * Dentinet no Total — o resto já está incluído no prémio. A matriz deles, por
 * isso, não diz nada sobre 42-42-1000 / 42-46-0 / 42-4-0 / 42-36-0: não é que
 * sejam cumuláveis, é que o ecrã deles nunca as mostra. O nosso mostra.
 * Consequência: no Total continua a ser possível marcar Ambulatório 2.000 € e
 * Consultas ao mesmo tempo, e pagar por coberturas já incluídas. A correção
 * certa é não oferecer essas linhas no Total, não inventar grupos que a fonte
 * não tem — fica para a resposta da Real Vida.
 */
