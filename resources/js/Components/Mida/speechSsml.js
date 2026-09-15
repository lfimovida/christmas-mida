const escapeXml = (text) =>
    String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");

// Match either a currency amount (grouped or not) or a number that clearly uses
// Portuguese thousands groups. Dates and version numbers do not satisfy the latter.
const SPEAKABLE_NUMBER =
    /(?<![\d.])(?:(\d+(?:\.\d{3})*(?:,\d+)?)\s*(€|euros?)(?!\w)|(\d{1,3}(?:\.\d{3})+(?:,\d+)?)(?![\d.]))/gi;

const SMALL_NUMBERS = [
    "zero", "um", "dois", "três", "quatro", "cinco", "seis", "sete", "oito", "nove",
    "dez", "onze", "doze", "treze", "catorze", "quinze", "dezasseis", "dezassete", "dezoito", "dezanove",
];
const TENS = ["", "", "vinte", "trinta", "quarenta", "cinquenta", "sessenta", "setenta", "oitenta", "noventa"];
const HUNDREDS = ["", "cento", "duzentos", "trezentos", "quatrocentos", "quinhentos", "seiscentos", "setecentos", "oitocentos", "novecentos"];

function belowOneThousand(value) {
    if (value < 20) return SMALL_NUMBERS[value];
    if (value < 100) {
        const remainder = value % 10;
        return TENS[Math.floor(value / 10)] + (remainder ? ` e ${SMALL_NUMBERS[remainder]}` : "");
    }
    if (value === 100) return "cem";

    const remainder = value % 100;
    return HUNDREDS[Math.floor(value / 100)] + (remainder ? ` e ${belowOneThousand(remainder)}` : "");
}

function joinScale(prefix, remainder, remainderWords) {
    if (!remainder) return prefix;
    const connector = remainder < 100 || remainder % 100 === 0 ? " e " : " ";
    return `${prefix}${connector}${remainderWords}`;
}

/** Cardinal numbers used in Mida's insurance amounts (up to 999,999,999). */
export function integerToPortugueseWords(value) {
    if (!Number.isSafeInteger(value) || value < 0 || value > 999_999_999) return null;
    if (value < 1000) return belowOneThousand(value);

    if (value < 1_000_000) {
        const thousands = Math.floor(value / 1000);
        const remainder = value % 1000;
        const prefix = thousands === 1 ? "mil" : `${belowOneThousand(thousands)} mil`;
        return joinScale(prefix, remainder, belowOneThousand(remainder));
    }

    const millions = Math.floor(value / 1_000_000);
    const remainder = value % 1_000_000;
    const prefix = millions === 1 ? "um milhão" : `${belowOneThousand(millions)} milhões`;
    return joinScale(prefix, remainder, integerToPortugueseWords(remainder));
}

function splitPortugueseNumber(value) {
    const [integerPart, decimalPart = ""] = value.replace(/\./g, "").split(",");
    const integer = Number(integerPart);
    return { integer, decimalPart };
}

function currencyToPortugueseWords(value) {
    const { integer, decimalPart } = splitPortugueseNumber(value);
    if (decimalPart.length > 2) return null;

    const integerWords = integerToPortugueseWords(integer);
    if (!integerWords) return null;

    const cents = decimalPart === "" ? 0 : Number(decimalPart.padEnd(2, "0"));
    const parts = [];
    if (integer > 0 || cents === 0) parts.push(`${integerWords} ${integer === 1 ? "euro" : "euros"}`);
    if (cents > 0) {
        const centWords = integerToPortugueseWords(cents);
        parts.push(`${centWords} ${cents === 1 ? "cêntimo" : "cêntimos"}`);
    }
    return parts.join(" e ");
}

function numberToPortugueseWords(value) {
    const { integer, decimalPart } = splitPortugueseNumber(value);
    const integerWords = integerToPortugueseWords(integer);
    if (!integerWords) return null;
    if (!decimalPart) return integerWords;

    const decimalWords = decimalPart.startsWith("0")
        ? [...decimalPart].map((digit) => SMALL_NUMBERS[Number(digit)]).join(" ")
        : integerToPortugueseWords(Number(decimalPart));
    return decimalWords ? `${integerWords} vírgula ${decimalWords}` : null;
}

/** Replace ambiguous numeric notation with deterministic pt-PT words for either voice tier. */
export function expandPortugueseNumbersForSpeech(text) {
    const source = String(text ?? "");
    let spoken = "";
    let cursor = 0;

    for (const match of source.matchAll(SPEAKABLE_NUMBER)) {
        spoken += source.slice(cursor, match.index);

        const currencyAmount = match[1];
        if (currencyAmount) {
            const words = currencyToPortugueseWords(currencyAmount);
            spoken += words ?? match[0];
        } else {
            const words = numberToPortugueseWords(match[3]);
            spoken += words ?? match[0];
        }

        cursor = match.index + match[0].length;
    }

    return spoken + source.slice(cursor);
}

/** Escape the final spoken wording before placing it inside the Azure SSML document. */
export function speechTextToSsml(text) {
    return escapeXml(expandPortugueseNumbersForSpeech(text));
}

export default speechTextToSsml;
