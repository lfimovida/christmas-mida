// LF-1152 — regras do formulário do simulador de saúde (Multicare e RVS).
//
// Vivem aqui, fora dos componentes, para terem teste JS: até agora o
// `validateForm()` de SimulatorHealth.jsx não tinha cobertura nenhuma —
// reverter o `parseInt` da comparação do cônjuge só era apanhado pelo servidor
// (LF-100177). O componente chama estas funções e limita-se a guardar o
// resultado no estado. (Havia um segundo componente, SimulatorHealthRVS.jsx,
// que também as chamava; foi retirado pelo LF-100175.)
//
// Sem dependências: corre em node puro (`tests/js/healthFormRules.test.mjs`).

/** family_relationships.rv_code de «Cônjuge» (o grauParentesco da API). */
export const SPOUSE_RELATIONSHIP_CODE = 2;
/** Idade mínima de um cônjuge no agregado (regra da Real Vida). */
export const SPOUSE_MIN_AGE = 16;
export const POLICYHOLDER_MIN_AGE = 18;
export const POLICYHOLDER_MAX_AGE = 66;

export const MESSAGES = Object.freeze({
    pickOne: "Seleccione uma das opções",
    policyHolderAgeMissing: "Indique a idade do tomador",
    policyHolderAgeRange: "Limite de idade entre os 18 e os 66 anos",
    householdAgeMissing: "Introduza a idade",
    spouseTooYoung: "Idade do cônjuge deve ser igual ou superior a 16 anos",
    relationshipMissing: "Selecione o grau de parentesco",
});

/**
 * O selector de parentesco entrega o rv_code tal como vem do servidor — número
 * ou string ("2"). A comparação tem de ser numérica: `=== 2` deixava passar um
 * cônjuge de 15 anos sempre que o código chegava como string (LF-100177).
 */
export function isSpouse(relationship) {
    return parseInt(relationship, 10) === SPOUSE_RELATIONSHIP_CODE;
}

/**
 * Valida o formulário de saúde tal como o visitante o vê.
 *
 * @param {object} form
 * @param {boolean} form.hasPolicyholder   «Este seguro é para si?» marcado
 * @param {boolean} form.householdSelected «Adicione o seu agregado familiar» marcado
 * @param {string|number} form.policyHolderAge
 * @param {Array<{age?: string|number, relationship?: string|number}>} form.houseHolders
 * @returns {{isValid: boolean, errors: {generic: string, policyHolderAge: string, houseHolders: Array<object>}}}
 */
export function validateHealthForm({ hasPolicyholder, householdSelected, policyHolderAge, houseHolders }) {
    const errors = {
        generic: "",
        policyHolderAge: "",
        houseHolders: [],
    };
    let isValid = true;

    if (!hasPolicyholder && !householdSelected) {
        errors.generic = MESSAGES.pickOne;
        isValid = false;
    }

    if (hasPolicyholder) {
        const age = parseInt(policyHolderAge, 10);
        if (policyHolderAge === "" || policyHolderAge === null || policyHolderAge === undefined) {
            errors.policyHolderAge = MESSAGES.policyHolderAgeMissing;
            isValid = false;
        } else if (Number.isNaN(age) || age < POLICYHOLDER_MIN_AGE || age > POLICYHOLDER_MAX_AGE) {
            errors.policyHolderAge = MESSAGES.policyHolderAgeRange;
            isValid = false;
        }
    }

    if (householdSelected) {
        (Array.isArray(houseHolders) ? houseHolders : []).forEach((item, index) => {
            const entryErrors = {};
            const row = item || {};
            const hasAge = row.age !== "" && row.age !== null && row.age !== undefined;
            if (!hasAge) {
                entryErrors.age = MESSAGES.householdAgeMissing;
                isValid = false;
            } else if (parseInt(row.age, 10) < SPOUSE_MIN_AGE && isSpouse(row.relationship)) {
                entryErrors.age = MESSAGES.spouseTooYoung;
                isValid = false;
            }
            if (row.relationship === "" || row.relationship === null || row.relationship === undefined) {
                entryErrors.relationship = MESSAGES.relationshipMissing;
                isValid = false;
            }
            errors.houseHolders[index] = entryErrors;
        });
    }

    return { isValid, errors };
}

/**
 * O agregado depois de carregar em «−» numa linha: a linha sai do ESTADO, não
 * só do ecrã. Antes ficava em `formData.houseHolders` e seguia no pedido — o
 * servidor devolvia 422 sobre um cônjuge que o visitante já não via.
 */
export function householdWithoutRow(houseHolders, index) {
    return (Array.isArray(houseHolders) ? houseHolders : []).filter((_, i) => i !== index);
}

/**
 * O agregado depois de desmarcar «Adicione o seu agregado familiar»: vazio.
 * (Função e não literal para o componente e o teste partilharem a regra.)
 */
export function clearedHousehold() {
    return [];
}
