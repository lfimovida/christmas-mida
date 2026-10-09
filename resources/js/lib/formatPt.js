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

/** Inteiro sem padding nem zeros à esquerda: 14 → «14», 5229 → «5.229». */
export const formatCountPt = (value, fallback = EM_DASH) => formatNumberPt(Math.round(Number(value)), { min: 0, max: 0, fallback });

/** 2873189.34 → «2.873.189,34 €» (espaço inquebrável antes do €); `decimals: "auto"` = 0 a 2 casas. */
export function formatMoneyPt(value, { decimals = 2, fallback = EM_DASH } = {}) {
    if (isBlank(value)) return fallback;
    const range = decimals === "auto" ? { min: 0, max: 2 } : { min: decimals, max: decimals };
    return `${formatNumberPt(value, range)}\u00a0€`;
}

/** pluralise(1, "apólice", "apólices") → «1 apólice»; 0 e 2+ → plural. */
export function pluralise(count, singular, plural, { format = formatCountPt } = {}) {
    const n = Number(count);
    return `${format(n)} ${n === 1 ? singular : plural}`;
}

/** «014» → «14»: tira o zero à esquerda a contagens que o servidor devolve com padding; o resto passa intacto. */
export const unpadCount = (value) => (typeof value === "string" && /^\d+$/.test(value) ? String(parseInt(value, 10)) : value);
