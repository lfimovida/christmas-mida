// LF-1485 — um só formatador de números e dinheiro pt-PT para os dashboards.
//
// Regra: ponto nos milhares, vírgula nos decimais, espaço inquebrável antes do
// «€» («2.873.189,34 €»). Os dashboards misturavam «2 873 189,34 €» (Intl pt-PT
// com useGrouping), «5.229,48€» (de-DE sem espaço) e um eixo en-US («1,400»).
//
// O Intl pt-PT tem minimumGroupingDigits: 2 e NÃO agrupa números de 4 dígitos
// («5229,48»), enquanto o PHP agrupa («5 229,48»). Por isso formatamos com o
// en-US (que agrupa sempre) e trocamos os separadores à mão: não depende dos
// dados de locale do browser.

const EM_DASH = "—";

const numberFormats = new Map();
const baseFormat = (min, max) => {
    const key = `${min}/${max}`;
    if (!numberFormats.has(key)) {
        numberFormats.set(key, new Intl.NumberFormat("en-US", { minimumFractionDigits: min, maximumFractionDigits: max, useGrouping: true }));
    }
    return numberFormats.get(key);
};

const isBlank = (v) => v === null || v === undefined || v === "" || !Number.isFinite(Number(v));

/** 5229.48 → «5.229,48»; sem `max` aceita até 3 decimais, como o antigo de-DE. */
export function formatNumberPt(value, { min = 0, max = Math.max(min, 3), fallback = EM_DASH } = {}) {
    if (isBlank(value)) return fallback;
    const text = baseFormat(min, max).format(Number(value));
    return text.replace(/[,.]/g, (c) => (c === "," ? "." : ","));
}

/** Inteiro sem padding nem zeros à esquerda: 14 → «14», 5229 → «5.229». null/undefined contam como 0, como o `|| 0` dos cartões. */
export const formatCountPt = (value, fallback = EM_DASH) =>
    formatNumberPt(value === null || value === undefined ? 0 : Math.round(Number(value)), { min: 0, max: 0, fallback });

/** 12.5 → «12,5%»; sem sufixo de espaço (cada ecrã mantém o seu), até 1 decimal e sem «,0» inútil. */
export function formatPercentPt(value, { max = 1, fallback = EM_DASH } = {}) {
    const text = formatNumberPt(value, { min: 0, max, fallback: null });
    return text === null ? fallback : `${text}%`;
}

/** 2873189.34 → «2.873.189,34 €» (espaço inquebrável antes do €). Dinheiro leva sempre 2 casas. */
export function formatMoneyPt(value, { decimals = 2, fallback = EM_DASH } = {}) {
    if (isBlank(value)) return fallback;
    return `${formatNumberPt(value, { min: decimals, max: decimals })}\u00a0€`;
}

/** pluralise(1, "apólice", "apólices") → «1 apólice»; 0 e 2+ → plural. */
export function pluralise(count, singular, plural, { format = formatCountPt } = {}) {
    const n = count === null || count === undefined ? 0 : Number(count);
    return `${format(n)} ${n === 1 ? singular : plural}`;
}

/** «014» → «14», «1234» → «1.234»: tira o zero à esquerda e agrupa os milhares; o resto («3/10», números) passa intacto. */
export const unpadCount = (value) => (typeof value === "string" && /^\d+$/.test(value) ? formatCountPt(parseInt(value, 10)) : value);
