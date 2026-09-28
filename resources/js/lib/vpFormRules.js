// LF-100259 (item 1) — regras de validação do simulador Vida Pleno.
//
// O `handleSubmit` de SimulatorVP.jsx tinha nove `return` de validação que só
// disparavam um toast; em dev, com o Fracionamento vazio, «Simular» não
// mostrava nada (sem texto de erro, sem pedido de rede). Agora as regras vivem
// aqui, devolvem um erro POR CAMPO — que o componente desenha debaixo do campo,
// como o simulador de saúde faz com `errors` + <InputError> — e o toast passa
// a ser só um reforço.
//
// Sem JSX nem aliases `@/`: corre em node puro (`tests/js/vpFormRules.test.mjs`).
import { validateNIF } from "../Utils/nifValidation.js";

export const REQUIRED = "Campo obrigatório";

export const VP_MESSAGES = Object.freeze({
    required: REQUIRED,
    dateNotFuture: "A data de início do contrato deve ser amanhã ou uma data futura.",
    risk18Range: "O valor do Subsídio Diário por Hospitalização por Acidente deve estar entre 10 e 50 euros.",
    risk52Missing: "Deve selecionar a percentagem do Capital Seguro para Doenças Graves.",
    risk52Invalid: "A percentagem selecionada não é válida para o capital indicado.",
});

/** Nome de cada campo tal como o visitante o lê (para o resumo junto ao botão). */
export const VP_FIELD_LABELS = Object.freeze({
    birthDay1Insurance: "Data de nascimento da 1ª Pessoa Segura",
    birthDay2Insurance: "Data de nascimento da 2ª Pessoa Segura",
    capital: "Capital Seguro",
    parcel: "Fracionamento",
    date: "Data de Início do Contrato",
    policyHolderNIF: "NIF",
    risk18value: "Subsídio Diário por Hospitalização por Acidente",
    risk52Value: "Percentagem para Doenças Graves",
});

/**
 * Texto do toast por campo — os mesmos títulos/descrições que os `return`
 * antigos mostravam, para o Chrome e o manual não mudarem de vocabulário.
 */
const TOASTS = Object.freeze({
    birthDay1Insurance: { message: "Campo obrigatório", description: "Por favor, preencha a data de nascimento da 1.ª pessoa segura." },
    birthDay2Insurance: { message: "Campo obrigatório", description: "Por favor, preencha a data de nascimento da 2.ª pessoa segura." },
    capital: { message: "Campo obrigatório", description: "Por favor, preencha o Capital Seguro." },
    parcel: { message: "Campo obrigatório", description: "Por favor, selecione o Fraccionamento." },
    date: { message: "Campo obrigatório", description: "Por favor, preencha a Data de Início do Contrato." },
    policyHolderNIF: { message: "NIF inválido", description: null },
    dateNotFuture: { message: "Data inválida", description: VP_MESSAGES.dateNotFuture },
    risk18value: { message: "Valor inválido", description: VP_MESSAGES.risk18Range },
    risk52Missing: { message: "Percentagem obrigatória", description: VP_MESSAGES.risk52Missing },
    risk52Invalid: { message: "Percentagem inválida", description: VP_MESSAGES.risk52Invalid },
});

const blank = (value) => value === undefined || value === null || value === "";

const hasRisk = (risks, code) =>
    Array.isArray(risks) && (risks.includes(String(code)) || risks.includes(Number(code)));

/**
 * "YYYY-MM-DD" (o value de um <input type="date">) como meia-noite LOCAL.
 * `new Date("2026-09-21")` é meia-noite UTC — a oeste de Greenwich cai no dia
 * anterior e "amanhã" era recusado; a leste passava por acaso.
 */
export function parseLocalDate(value) {
    if (typeof value !== "string") return null;
    const m = value.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return null;
    const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    return Number.isNaN(d.getTime()) ? null : d;
}

/** Amanhã, meia-noite local, a partir de `now`. */
export function tomorrowOf(now = new Date()) {
    const t = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    t.setDate(t.getDate() + 1);
    return t;
}

/**
 * Valida o formulário Vida Pleno. Nunca lança; devolve TODOS os erros de uma
 * vez (um por campo) e o toast do primeiro, pela ordem em que os campos
 * aparecem no ecrã.
 *
 * @param {object} formData  o estado do formulário de SimulatorVP
 * @param {object} [options]
 * @param {number[]} [options.validRisk52Codes]  códigos 1-6 admitidos para o capital actual
 * @param {Date} [options.now]  «hoje» (injectável nos testes)
 * @returns {{isValid: boolean, errors: Object<string,string>, toast: ({message:string, description:?string}|null), firstField: (string|null)}}
 */
export function validateVpForm(formData, { validRisk52Codes = [], now = new Date() } = {}) {
    const form = formData || {};
    const errors = {};
    let toast = null;
    let firstField = null;
    const fail = (field, message, toastKey) => {
        if (errors[field]) return; // primeira regra do campo ganha
        errors[field] = message;
        if (!toast) {
            toast = { ...TOASTS[toastKey || field] };
            firstField = field;
        }
    };

    if (blank(form.birthDay1Insurance)) {
        fail("birthDay1Insurance", REQUIRED);
    }

    if (Number(form.numberOfInsurances) === 2 && blank(form.birthDay2Insurance)) {
        fail("birthDay2Insurance", REQUIRED);
    }

    if (blank(form.capital)) {
        fail("capital", REQUIRED);
    }

    if (blank(form.parcel)) {
        fail("parcel", REQUIRED);
    }

    if (blank(form.date)) {
        fail("date", REQUIRED);
    } else {
        const selected = parseLocalDate(form.date);
        if (!selected || selected < tomorrowOf(now)) {
            fail("date", VP_MESSAGES.dateNotFuture, "dateNotFuture");
        }
    }

    // NIF é opcional; quando preenchido tem de ter o formato certo.
    const nifError = validateNIF(form.policyHolderNIF, !!form.policyHolderNIFIsForeign, true);
    if (nifError) {
        fail("policyHolderNIF", nifError);
        if (firstField === "policyHolderNIF") toast.description = nifError;
    }

    // Subsídio Diário por Hospitalização por Acidente (risco 18): 10–50 €.
    if (hasRisk(form.risks, 18)) {
        const value = parseFloat(form.risk18value);
        if (Number.isNaN(value) || value < 10 || value > 50) {
            fail("risk18value", VP_MESSAGES.risk18Range);
        }
    }

    // Doenças Graves (risco 52): a API espera um código 1-6 válido para o capital.
    if (hasRisk(form.risks, 52)) {
        if (blank(form.risk52Value)) {
            fail("risk52Value", VP_MESSAGES.risk52Missing, "risk52Missing");
        } else if (!validRisk52Codes.includes(parseInt(form.risk52Value, 10))) {
            fail("risk52Value", VP_MESSAGES.risk52Invalid, "risk52Invalid");
        }
    }

    return { isValid: Object.keys(errors).length === 0, errors, toast, firstField };
}

/** Os rótulos dos campos com erro, pela ordem do ecrã — para o resumo junto ao botão. */
export function erroredFieldLabels(errors) {
    return Object.keys(VP_FIELD_LABELS)
        .filter((field) => errors && errors[field])
        .map((field) => VP_FIELD_LABELS[field]);
}

/**
 * Os `errors` de uma resposta 422 do Laravel ({ campo: ["mensagem", …] }) na
 * forma que o formulário desenha ({ campo: "mensagem" }). De cada campo fica a
 * primeira mensagem — a mesma que o servidor põe em `error`.
 *
 * LOW-1 (revisão #337): o servidor já mandava estes erros (capital abaixo do
 * mínimo do produto, idade fora dos limites) e ninguém os lia — a mensagem
 * aparecia só no painel e no toast, nunca debaixo do campo, ao contrário do
 * que o cartão e o PR diziam. As chaves do servidor (`capital`,
 * `birthDay1Insurance`, `birthDay2Insurance`, …) são as mesmas que o
 * formulário usa em `fieldErrors`, por isso mapeiam-se directamente.
 */
export function serverFieldErrors(errors) {
    if (!errors || typeof errors !== "object" || Array.isArray(errors)) return {};

    return Object.fromEntries(
        Object.entries(errors)
            .map(([field, messages]) => [field, Array.isArray(messages) ? messages[0] : messages])
            .filter(([, message]) => typeof message === "string" && message !== "")
    );
}
