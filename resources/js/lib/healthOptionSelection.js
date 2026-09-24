/**
 * Health-insurance simulator (Real Vida / RVS): which optional coverages may be
 * held together, and what picking one does to the rest.
 *
 * Three rules live here.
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
 * 3. WHAT THE PLAN ALREADY INCLUDES (LF-100173 §8 q4, closed 23/09/2026) —
 *    `healthIncludedCoverages`, below. In the Total, eight of the ten coverages
 *    the API returns as optional are already paid for by the plan's premium, so
 *    they are not offered for sale there at all. This is the reason their matrix
 *    said so little about the Total: THEIR SCREEN NEVER DREW THOSE ROWS. Ours
 *    did, and a customer could pay for them twice.
 *
 * THE RULES STACK — rule 1 STAYS ON TOP of the matrix, and deleting it to
 * "match the transcribed matrix" would be a regression, not a tidy-up.
 *
 * Measured, not assumed: against TODAY's data rule 1 catches no pair that rule 2
 * does not already catch, in ANY of the three plans — both Ambulatório capitals
 * sit inside the Completo's group, and the two Estomatologia capitals sit inside
 * the `[45, 43_250, 43_500]` group of all three. So "redundant in the Total" is
 * true and is not a reason to touch it: it is equally redundant in 40 and 41,
 * and it is not Total-specific code — there is nothing "for the Total" to
 * remove. What it protects is the case the matrix cannot: a capital the matrix
 * does not ENUMERATE. Let Real Vida add Estomatologia at 1.000 €, or Ambulatório
 * at a third capital, and rule 2 is silent while rule 1 still holds the line.
 * `tests/js/healthExclusionMatrix.test.mjs` proves exactly that, with a capital
 * the matrix has never heard of.
 *
 * That is the general hazard of transcribing someone else's rules: you inherit
 * the assumptions of the UI they were written for, and those assumptions are
 * invisible in the table. Rule 3 is the same lesson from the other side — their
 * table was silent about the Total because their screen had nothing to say.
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
 * O QUE O PLANO TOTAL JÁ INCLUI — e por isso NÃO pode voltar a ser vendido lá
 * (LF-100173 §2.1, §5 e §8 pergunta 4; medição em dev de 23/09/2026).
 *
 * O DEFEITO, numa frase: no Total (`tipo: 42`) o ecrã oferecia como opcionais a
 * pagar oito coberturas que o prémio do Total JÁ CONTÉM. Quem as marcasse
 * pagava-as duas vezes. Está escrito no cartão desde 02/09: «No nosso ecrã com
 * caixas um utilizador pode “juntar” Ambulatório 2 000 € ao Total e pagar duas
 * vezes.»
 *
 * PORQUE É QUE ISTO ESTEVE PARADO: parecia precisar da arbitragem da Real Vida,
 * porque a API se contradiz. Não precisa — quatro fontes independentes dizem o
 * mesmo e só uma diz o contrário:
 *
 *   1. TABELA COMERCIAL da Real Vida: no Total, Ambulatório 3.000 €, os dois
 *      Reforços, Internacional e Morte por Acidente vêm na coluna «incluídas».
 *   2. SIMULADOR DA PRÓPRIA REAL VIDA: no Total só desenha duas escolhas,
 *      Estomatologia e Dentinet. É por isso que a matriz de exclusões deles dá
 *      ao Total um único grupo — não há mais linhas para excluir.
 *   3. `opcoesPlanoAgregado`, NA MESMA RESPOSTA: para o mesmo pedido e o mesmo
 *      `tipo: 42` devolve OBRIGATÓRIAS `{0, 4, 17, 19, 22, 23, 36, 42}` e
 *      opcionais só `{43@250, 43@500, 45}`.
 *   4. ARITMÉTICA, que não depende de ninguém: nos planos 40 e 41 o
 *      `premioTotal` do plano é igual à soma das obrigatórias. No 42 NÃO é —
 *      a soma das três obrigatórias que o ramo de topo declara dá 403,90 €
 *      contra um `premioTotal` de 1.205,34 €. O plano cobra, de forma
 *      demonstrável, coberturas que não lista.
 *
 *   A ÚNICA voz discordante é o `opcoesPlano` de topo — o ramo que este ecrã lê
 *   — que no Total devolve as DEZ opcionais do Completo. Medido em dev a
 *   23/09/2026 com credenciais reais (tomador de 35 anos, sem agregado):
 *     topo,      tipo 42 → opcionais 4, 17, 23, 36, 42@1000, 42@2000,
 *                          43@250, 43@500, 45, 46
 *     agregado,  tipo 42 → obrigatórias 0, 4, 17, 19, 22, 23, 36, 42
 *   Nos planos 40 e 41 os dois ramos são IDÊNTICOS. A discordância existe só no
 *   Total, e é estrutural entre os ramos (não muda com o agregado).
 *
 * Quatro contra uma, e a que discorda é a que a aritmética da própria resposta
 * desmente. A pergunta 4 do §8 continua a merecer resposta escrita da Real Vida
 * — mas para saber POR QUE RAZÃO a API se contradiz, não para decidir o que
 * cobrar ao cliente. Esta lista é conhecimento POR PLANO e é inevitável ser
 * explícita: é a API que está errada, e não há como derivá-la dos dados.
 *
 * NÃO APAGAR sem uma resposta da Real Vida que contrarie as quatro fontes. Sem
 * isto o simulador volta a cobrar duas vezes.
 *
 * ELAS NÃO DESAPARECEM DO ECRÃ, passam para o lado das INCLUÍDAS — ver
 * `splitHealthOptionals`. O Total oferece MAIS do que o Completo, não menos, e
 * escondê-las contava a história ao contrário.
 */
export const healthIncludedCoverages = {
    // Total: 4 Morte por Acidente · 17 Reforço Hospitalização · 23 Internacional
    // · 36 Reforço Ambulatório · 42 Ambulatório Capital · 46 Consultas.
    // Ficam de fora, e SÓ elas, 43 (Capital Estomatologia) e 45 (Rede Dentinet).
    42: [4, 17, 23, 36, 42, 46],
};

/** Esta cobertura já vem no prémio deste plano? */
export function healthCoverageIsIncluded(planType, codigo) {
    return (healthIncludedCoverages[planType] || []).includes(Number(codigo));
}

/**
 * Parte a lista `coberturasOpcionais` de um plano em duas: as que o cliente pode
 * mesmo comprar e as que o plano já inclui.
 *
 * Duas decisões que valem a pena por escrito, porque não são óbvias:
 *
 *   SEM CAPITAL. As incluídas saem com `capital: 0` de propósito. O capital que
 *   a API manda numa opcional é o da COMPRA (o Ambulatório vem como 1.000 € e
 *   2.000 €, que são os capitais do Completo); o que o Total inclui são 3.000 €,
 *   e isso está no catálogo em `porPlano[42]`. Deixar passar o capital da API
 *   fazia o ecrã prometer 1.000 € onde o cliente tem 3.000 € — e o
 *   `usaCapitalDaApi` do catálogo dá primazia ao capital da API, por isso a
 *   única forma de a tabela do plano ganhar é este campo vir a 0.
 *
 *   UMA LINHA POR CÓDIGO. A API manda o código 42 duas vezes (1.000 e 2.000 €).
 *   São duas OFERTAS da mesma cobertura, não duas coberturas: como incluída é
 *   uma linha só, senão o Total mostrava «Ambulatório Capital — 3.000 €» a
 *   dobrar.
 *
 * @param {number} planType 40 | 41 | 42
 * @param {Array<{codigo: number, capital?: number}>} coberturas
 * @returns {{opcionais: Array<object>, incluidas: Array<object>}}
 */
export function splitHealthOptionals(planType, coberturas) {
    const opcionais = [];
    const incluidas = [];
    const jaVistos = new Set();

    for (const cov of coberturas || []) {
        if (!healthCoverageIsIncluded(planType, cov?.codigo)) {
            opcionais.push(cov);
            continue;
        }
        const codigo = Number(cov?.codigo);
        if (jaVistos.has(codigo)) {
            continue;
        }
        jaVistos.add(codigo);
        incluidas.push({ ...cov, capital: 0 });
    }

    return { opcionais, incluidas };
}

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
    // Total: só Estomatologia/Dentinet são escolhíveis — as outras oito já vêm
    // no prémio (`healthIncludedCoverages`, no topo do ficheiro). Este grupo é
    // agora o ÚNICO que pode aplicar-se aqui, e é exatamente o que a matriz
    // deles tem para o Total: desde que o ecrã deixou de oferecer 4, 17, 23,
    // 36, 42 e 46, o nosso Total passou a ter as mesmas linhas que o deles.
    //
    // NÃO acrescentar aqui um grupo para os capitais de Ambulatório: o
    // Ambulatório já não é oferecido no Total. E NÃO apagar a regra 1 (uma
    // capital por cobertura) por ela ficar redundante AQUI — ver o parágrafo
    // THE TWO RULES STACK no topo do ficheiro: ela não é uma regra do Total, é
    // a única que apanha um capital que a matriz não enumere, em qualquer plano.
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

    // Uma cobertura que o plano já inclui NÃO se marca — marcá-la somava o
    // prémio dela por cima de um prémio que já a contém. O ecrã deixou de
    // desenhar a caixa (`splitHealthOptionals`), mas a regra vive aqui também:
    // a seleção nunca sai do browser e não há nada a jusante que a recuse, por
    // isso as duas metades — o que se desenha e o que se aceita — têm de dizer
    // o mesmo mesmo que uma delas mude.
    if (healthCoverageIsIncluded(optionPlan(key), String(key).split("-")[1])) {
        return next;
    }

    if (next.has(key)) {
        next.delete(key);
    } else {
        select(next, key);
    }

    dropUnsatisfiedDependents(next);
    return next;
}

/*
 * RESOLVIDO a 23/09/2026 (LF-100173 §6.4 e §8 pergunta 4), e fica aqui o que
 * ficou aberto e o que fechou, para quem vier a seguir não reabrir o errado.
 *
 * FECHADO: no Total já não é possível marcar Ambulatório, Consultas, Morte por
 * Acidente, Internacional nem os Reforços — não porque tenhamos inventado
 * grupos de exclusão que a matriz da Real Vida não tem, mas porque essas
 * coberturas deixaram de ser OFERECIDAS no Total: já vêm no prémio. É o que a
 * tabela comercial, o simulador deles, o ramo `opcoesPlanoAgregado` e a
 * aritmética do próprio `premioTotal` dizem, todos. Ver
 * `healthIncludedCoverages`, no topo.
 *
 * E é por isso que a matriz deles não falava do Total: não faltava lá nada.
 * Estava completa para um ecrã que só desenha duas linhas no Total. O nosso
 * desenhava dez; agora desenha as mesmas duas.
 *
 * AINDA ABERTO, e é outra pergunta: POR QUE RAZÃO é que a mesma resposta da API
 * devolve essas oito coberturas como opcionais num ramo e como obrigatórias no
 * outro. Isso é a pergunta 4 do §8 e só a Real Vida a pode responder. Não
 * bloqueia nada — qualquer das duas leituras dá o mesmo resultado para o
 * cliente: ele não as compra no Total, porque já as tem.
 */
