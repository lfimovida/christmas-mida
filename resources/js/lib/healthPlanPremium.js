/**
 * Prémio anual base de um plano do seguro de saúde (Real Vida), tal como a API
 * `sims/health/aggregate/ext` o devolve (LF-100173).
 *
 * PROVENIÊNCIA: este ficheiro é o do PR #265 (`claude/lf-100173`, 02/09/2026,
 * com a revisão adversarial de 04/09), trazido para aqui sem alterações. Ficou
 * parado três semanas numa pergunta de negócio — corrigir isto SOBE os preços
 * públicos — a que o André respondeu a 23/09: mostrar os preços reais, os
 * mesmos que o simulador da Real Vida mostra. Os dois defeitos são a mesma
 * frase («o Total contém mais do que lista») e tocam nos mesmos ficheiros, por
 * isso vêm juntos.
 *
 * Cada plano em `opcoesPlano[]` traz:
 *  - `premioTotal`     — prémio anual do plano SEM opcionais, JÁ com o desconto de
 *                        agregado familiar e com os encargos legais (INEM 5% +
 *                        Imposto do Selo 2,5%). É o valor que o simulador da própria
 *                        Real Vida apresenta e o que o cliente paga.
 *  - `premioComercial` — prémio ANTES do desconto de agregado e SEM encargos. Numa
 *                        pessoa só é 7,5% abaixo do `premioTotal`; num agregado com
 *                        descontos pode até ficar ACIMA dele.
 *  - `coberturasObrigatorias[].premioTotal` — a soma só coincide com o `premioTotal`
 *                        do plano nos planos Simples (40) e Completo (41). No plano
 *                        Total (42) a API devolve as mesmas coberturas obrigatórias do
 *                        Completo mas um `premioTotal` ~3x maior (inclui Ambulatório
 *                        3.000 €, reforços, Internacional, Morte por Acidente…, que
 *                        não lista), pelo que somar as obrigatórias dava ao Total o
 *                        preço do Completo.
 *
 * A resposta traz ainda `opcoesPlanoAgregado[]`: os mesmos três planos POR PESSOA
 * (`tipoAgregado`, `desconto`, `opcoesPlano[]`), e aí o `premioTotal` de cada
 * pessoa soma o `premioTotal` do plano do agregado — também no Total (verificado
 * nas 8 respostas reais de 02/09/2026, 69 planos).
 *
 * Regra: usar `premioTotal` do plano. Se a API não o trouxer, somar o `premioTotal`
 * do mesmo plano por pessoa em `opcoesPlanoAgregado`. Só em último recurso somar as
 * coberturas obrigatórias, e só nos planos 40/41 — no 42 essa soma é o preço do
 * Completo (o bug que este helper corrige), por isso devolve 0 em vez de um número
 * errado mas plausível.
 *
 * @param {object|null|undefined} plan um elemento de `opcoesPlano`
 * @param {object|null|undefined} [response] a resposta completa da API (para o recurso por pessoa)
 * @returns {number} prémio anual base (0 quando não há dados)
 */
export function healthPlanBasePremium(plan, response) {
    const total = premiumValue(plan?.premioTotal);
    if (total > 0) {
        return total;
    }

    const perPerson = perPersonPremium(plan?.tipo, response);
    if (perPerson > 0) {
        return perPerson;
    }

    if (plan?.tipo === 42) {
        return 0;
    }

    return sumMandatory(plan);
}

// Só números (ou strings numéricas, como a API pode serializar); `true` não é 1.
function premiumValue(value) {
    if (typeof value !== "number" && typeof value !== "string") {
        return 0;
    }
    const premium = Number(value);
    return Number.isFinite(premium) ? premium : 0;
}

function sumMandatory(plan) {
    const mandatory = Array.isArray(plan?.coberturasObrigatorias) ? plan.coberturasObrigatorias : [];

    return mandatory.reduce((sum, cov) => sum + premiumValue(cov?.premioTotal), 0);
}

function perPersonPremium(tipo, response) {
    const people = Array.isArray(response?.opcoesPlanoAgregado) ? response.opcoesPlanoAgregado : [];
    if (tipo === undefined || tipo === null || people.length === 0) {
        return 0;
    }

    let sum = 0;
    for (const person of people) {
        const plans = Array.isArray(person?.opcoesPlano) ? person.opcoesPlano : [];
        const match = plans.find((p) => p?.tipo === tipo);
        const premium = premiumValue(match?.premioTotal);
        if (premium <= 0) {
            return 0; // uma pessoa sem valor invalida a soma
        }
        sum += premium;
    }

    return sum;
}
