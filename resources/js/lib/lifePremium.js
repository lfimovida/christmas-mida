// Prémio fracionado do seguro Vida Habitação (Real Vida) — lógica pura do
// simulador VH, extraída do componente para poder ser testada com os números
// reais da API (LF-1145).
//
// A API devolve o prémio ANUAL do 1.º ano (`premioTotalAnual`); o fracionamento
// é uma divisão simples, sem agravamento (verificado em cotações de leitura:
// Mensal 5,73 = 68,768 ÷ 12; Trimestral 85,46 = 341,852 ÷ 4). Os códigos são os
// `rv_code` da tabela payment_splittings.
export const LIFE_SPLITTING_FACTORS = {
    "65": 1,   // Anual
    "77": 12,  // Mensal
    "83": 2,   // Semestral
    "84": 4,   // Trimestral
};

export const LIFE_PERIOD_LABELS = {
    "65": "/anual",
    "77": "/mensal",
    "83": "/semestral",
    "84": "/trimestral",
};

// Regra da Real Vida (rodapé do simulador deles): «O valor do prémio
// fraccionado não pode ser inferior a 10€».
export const LIFE_MIN_FRACTIONED_PREMIUM = 10.0;

// Ordem em que se tenta um fracionamento mais largo quando o recibo fica
// abaixo do mínimo: Mensal → Trimestral → Semestral → Anual.
export const LIFE_FRACTIONATION_ORDER = ["77", "84", "83", "65"];

export function lifePeriodLabel(paymentCode) {
    return LIFE_PERIOD_LABELS[String(paymentCode)] || "";
}

export function lifeSplittingFactor(paymentCode) {
    return LIFE_SPLITTING_FACTORS[String(paymentCode)] || 12;
}

// Prémio por recibo a partir do anual (0 quando não há prémio).
export function lifeFractionedPremium(annualPremium, paymentCode) {
    const annual = parseFloat(annualPremium);
    if (!annual || Number.isNaN(annual)) return 0;
    return annual / lifeSplittingFactor(paymentCode);
}

// Aplica o mínimo de 10 € por recibo: mantém o fracionamento pedido se o
// recibo o cumpre; senão passa ao seguinte da ordem e devolve o aviso a
// mostrar. `paymentSplittings` só serve para o nome legível no aviso.
export function lifeAdjustFractionation(annualPremium, currentPaymentCode, paymentSplittings = []) {
    const currentIndex = LIFE_FRACTIONATION_ORDER.indexOf(String(currentPaymentCode));
    if (currentIndex === -1) {
        return {
            isValid: true,
            adjustedPaymentCode: currentPaymentCode,
            adjustedPremium: lifeFractionedPremium(annualPremium, currentPaymentCode),
            warning: null,
        };
    }

    const currentPremium = lifeFractionedPremium(annualPremium, currentPaymentCode);
    if (currentPremium >= LIFE_MIN_FRACTIONED_PREMIUM) {
        return { isValid: true, adjustedPaymentCode: currentPaymentCode, adjustedPremium: currentPremium, warning: null };
    }

    const nameOf = (code) => {
        const found = (paymentSplittings || []).find(ps => String(ps.rv_code) === code);
        return found ? found.name : code;
    };
    const warningFor = (code) =>
        `O valor do prémio fraccionado não pode ser inferior a 10,00 €. O fracionamento foi alterado para ${nameOf(code)}.`;

    for (let i = currentIndex + 1; i < LIFE_FRACTIONATION_ORDER.length; i++) {
        const nextCode = LIFE_FRACTIONATION_ORDER[i];
        const nextPremium = lifeFractionedPremium(annualPremium, nextCode);
        if (nextPremium >= LIFE_MIN_FRACTIONED_PREMIUM) {
            return { isValid: false, adjustedPaymentCode: nextCode, adjustedPremium: nextPremium, warning: warningFor(nextCode) };
        }
    }

    const lastCode = LIFE_FRACTIONATION_ORDER[LIFE_FRACTIONATION_ORDER.length - 1];
    return {
        isValid: false,
        adjustedPaymentCode: lastCode,
        adjustedPremium: lifeFractionedPremium(annualPremium, lastCode),
        warning: warningFor(lastCode),
    };
}
