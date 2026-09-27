// LF-100235 — o prazo máximo de uma simulação de crédito, pela idade.
//
// Regra da L&F (feedback do cliente): «eu que tenho 50 anos não posso fazer um
// crédito com a vigência do contrato de mais 40 anos porque isso terminaria aos
// 90 anos» — o crédito tem de estar PAGO à idade limite (75), e o prazo máximo
// sai da idade do proponente MAIS VELHO. Com 50 anos, o máximo são 25.
//
// Estas regras estavam dentro de SimulationFields.jsx, onde não havia como as
// testar nem como reparar a parte que faltava: o componente CALCULAVA o limite
// (punha-o no `max` do campo e numa nota cinzenta) mas não EXPLICAVA nada a
// quem já tinha escrito um prazo maior — o único aviso era o balão nativo do
// browser («Value must be less than or equal to 25»), que não diz porquê. Aqui
// ficam o cálculo e as frases, para o componente só desenhar.
//
// O servidor valida o mesmo (CreditSimulatorService::maxTermYearsByAge +
// CreditSimulatorController::simulationRules): isto é conveniência e
// explicação, nunca a única barreira.
//
// Sem JSX nem aliases `@/`: corre em node puro (tests/js/creditTermByAge.test.mjs).

/** Idade limite por defeito; o valor em vigor vem do servidor (`limits`). */
export const DEFAULT_MAX_AGE_AT_PAYOFF = 75;

/**
 * "YYYY-MM-DD" → meia-noite LOCAL.
 *
 * `new Date("1976-09-21")` é meia-noite UTC, e num fuso a oeste de Greenwich
 * isso é ainda o dia 20 — a idade saía um ano a menos no dia do aniversário.
 * A data de nascimento é uma data de calendário, não um instante.
 */
export function parseLocalDate(value) {
    if (typeof value !== "string") return null;
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value.trim());
    if (!m) return null;
    const [year, month, day] = [Number(m[1]), Number(m[2]), Number(m[3])];
    const d = new Date(year, month - 1, day);
    // Apanha "2026-02-30" e companhia: o Date normaliza-os em silêncio.
    if (d.getFullYear() !== year || d.getMonth() !== month - 1 || d.getDate() !== day) return null;
    return d;
}

/** Idade em anos COMPLETOS; null se a data for vazia, ilegível ou futura. */
export function ageFromBirthDate(value, today = new Date()) {
    const birth = parseLocalDate(value);
    if (!birth) return null;
    let age = today.getFullYear() - birth.getFullYear();
    const m = today.getMonth() - birth.getMonth();
    if (m < 0 || (m === 0 && today.getDate() < birth.getDate())) age--;
    // Uma data no futuro não é uma idade negativa: é uma data que ainda não
    // conta (o servidor recusa-a com `before:today`).
    return age < 0 ? null : age;
}

/**
 * A idade do proponente MAIS VELHO, de entre as datas que forem legíveis.
 * Dois titulares em que só um tem data → manda o que tem. Nenhuma data
 * legível → null, e o limite de idade não se aplica.
 */
export function oldestAgeOf(birthDates = [], today = new Date()) {
    const ages = (Array.isArray(birthDates) ? birthDates : [])
        .map((d) => ageFromBirthDate(d, today))
        .filter((a) => a !== null);

    return ages.length ? Math.max(...ages) : null;
}

const plural = (n, one, many) => (Number(n) === 1 ? one : many);

/**
 * Tudo o que o campo "Prazo (anos)" precisa de saber.
 *
 * @param {object} o
 * @param {Array<?string>} o.birthDates datas dos proponentes ("YYYY-MM-DD")
 * @param {number} o.maxAgeAtPayoff idade a que o crédito tem de estar pago
 * @param {?number} o.maxTermYears teto do segurador (do servidor)
 * @param {number} o.minTermYears piso do crédito à habitação (do servidor)
 * @param {*} o.chosenTerm o prazo que a pessoa já escreveu
 * @param {Date} o.today
 * @returns {{
 *   oldestAge: ?number, yearsLeftToLimit: ?number, maxTermByAge: ?number, effectiveMaxTerm: ?number,
 *   ageLimitsTerm: boolean, impossible: boolean, chosenExceeds: boolean,
 *   hint: string, warning: ?string
 * }}
 */
export function termLimitsByAge({
    birthDates = [],
    maxAgeAtPayoff = DEFAULT_MAX_AGE_AT_PAYOFF,
    maxTermYears = null,
    minTermYears = 5,
    chosenTerm = null,
    today = new Date(),
} = {}) {
    const limitAge = Number(maxAgeAtPayoff) || DEFAULT_MAX_AGE_AT_PAYOFF;
    const ceiling = Number.isFinite(Number(maxTermYears)) && maxTermYears !== null ? Number(maxTermYears) : null;
    const floor = Number.isFinite(Number(minTermYears)) ? Number(minTermYears) : 5;

    const oldestAge = oldestAgeOf(birthDates, today);
    // Os anos que SOBRAM até à idade limite, sem corte: podem ser negativos
    // (com 76 anos e o limite nos 75 sobram −1). É o `maxTermByAge` que corta
    // em 0, porque não há prazos negativos — mas a MENSAGEM precisa do número
    // verdadeiro, senão diz «sobrariam 0 anos» a quem já passou a idade limite.
    const yearsLeftToLimit = oldestAge === null ? null : limitAge - oldestAge;
    const maxTermByAge = yearsLeftToLimit === null ? null : Math.max(0, yearsLeftToLimit);

    let effectiveMaxTerm = ceiling;
    if (maxTermByAge !== null) {
        effectiveMaxTerm = ceiling === null ? maxTermByAge : Math.min(ceiling, maxTermByAge);
    }

    const ageLimitsTerm = maxTermByAge !== null && (ceiling === null || maxTermByAge < ceiling);
    // Não há prazo utilizável: o máximo pela idade fica abaixo do piso do
    // crédito à habitação (com 75 anos são 0 anos; com 74, 1 ano).
    const impossible = effectiveMaxTerm !== null && effectiveMaxTerm < floor;

    const chosen = chosenTerm === "" || chosenTerm === null || chosenTerm === undefined ? null : Number(chosenTerm);
    const chosenExceeds =
        chosen !== null && Number.isFinite(chosen) && effectiveMaxTerm !== null && chosen > effectiveMaxTerm;

    const hint = impossible
        ? `Prazo mínimo de ${floor} ${plural(floor, "ano", "anos")}.`
        : `Entre ${floor} e ${effectiveMaxTerm ?? "—"} anos.${
              ageLimitsTerm
                  ? ` Máximo ${effectiveMaxTerm} pela idade — o crédito tem de estar pago aos ${limitAge}.`
                  : ""
          }`;

    const oldestNote =
        Array.isArray(birthDates) && birthDates.filter(Boolean).length > 1
            ? " Conta a idade do proponente mais velho."
            : "";

    let warning = null;
    if (impossible) {
        // A MESMA frase que o servidor devolve no 422
        // (CreditSimulatorController::ageMakesSimulationImpossibleMessage).
        // São duas linguagens a dizer o mesmo ao mesmo utilizador: mudar uma sem
        // a outra é a pergunta 2 da L&F a tornar-se cara.
        warning =
            (yearsLeftToLimit !== null && yearsLeftToLimit <= 0
                ? `Com ${oldestAge} anos não é possível simular: o crédito tem de estar pago aos ${limitAge} anos, ` +
                  "idade que já foi atingida."
                : `Com ${oldestAge} anos não é possível simular: para o crédito estar pago aos ${limitAge} anos ` +
                  `${plural(yearsLeftToLimit, "sobraria", "sobrariam")} apenas ${yearsLeftToLimit} ` +
                  `${plural(yearsLeftToLimit, "ano", "anos")}, e o prazo mínimo é de ${floor} anos.`) + oldestNote;
    } else if (chosenExceeds && ageLimitsTerm) {
        warning =
            `Um prazo de ${chosen} anos terminaria aos ${oldestAge + chosen} anos. Com ${oldestAge} anos o prazo ` +
            `máximo é de ${effectiveMaxTerm} anos: o crédito tem de estar pago aos ${limitAge}.` + oldestNote;
    } else if (chosenExceeds) {
        warning = `O prazo máximo aceite é de ${effectiveMaxTerm} anos.`;
    }

    return {
        oldestAge,
        yearsLeftToLimit,
        maxTermByAge,
        effectiveMaxTerm,
        ageLimitsTerm,
        impossible,
        chosenExceeds,
        hint,
        warning,
    };
}
