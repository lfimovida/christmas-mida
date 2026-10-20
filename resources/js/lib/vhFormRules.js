// LF-100369 D7 — regras do simulador Vida Habitação, por campo.
//
// Antes cada regra era um `return` com toast no canto: aparecia UM erro de
// cada vez, desaparecia em ~4 s, e o campo em falta podia estar fora do ecrã.
// Agora devolve-se um erro por campo, que o componente desenha debaixo de cada
// campo (como o Vida Pleno, LF-100259), e o foco vai para o primeiro.
//
// Sem JSX nem aliases `@/`: corre em node puro (tests/js/vhFormRules.test.mjs).
import { validateNIF } from "../Utils/nifValidation.js";
import { parseLocalDate, tomorrowOf, REQUIRED } from "./vpFormRules.js";

export const VH_MESSAGES = Object.freeze({
    dateNotFuture: "A data de início do contrato deve ser amanhã ou uma data futura.",
    spreadRange: "O valor de Spread deve estar entre 0 e 2,5 %.",
    euriborRange: "O valor da taxa Euribor deve estar entre 0 e 5 %.",
});

/** Ordem dos campos no ecrã: o primeiro erro é o primeiro a receber foco. */
export const VH_FIELD_ORDER = ["policyHolderNIF", "spread", "euribor", "dataInicio", "prazo", "projeccao"];

const blank = (v) => v === undefined || v === null || String(v).trim() === "";

export function validateVhForm(formData, { now = new Date() } = {}) {
    const errors = {};

    const nifError = validateNIF(formData.policyHolderNIF, formData.policyHolderNIFIsForeign, true);
    if (nifError) errors.policyHolderNIF = nifError;

    if (!blank(formData.spread)) {
        const v = parseFloat(formData.spread);
        if (Number.isNaN(v) || v < 0 || v > 2.5) errors.spread = VH_MESSAGES.spreadRange;
    }
    if (!blank(formData.euribor)) {
        const v = parseFloat(formData.euribor);
        if (Number.isNaN(v) || v < 0 || v > 5) errors.euribor = VH_MESSAGES.euriborRange;
    }
    if (!blank(formData.dataInicio)) {
        const d = parseLocalDate(formData.dataInicio);
        if (!d || d < tomorrowOf(now)) errors.dataInicio = VH_MESSAGES.dateNotFuture;
    }
    if (blank(formData.prazo)) errors.prazo = REQUIRED;
    if (blank(formData.projeccao)) errors.projeccao = REQUIRED;

    const first = VH_FIELD_ORDER.find((k) => errors[k]) ?? null;
    return { errors, isValid: first === null, first };
}
