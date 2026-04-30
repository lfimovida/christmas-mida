// Detects whether a Portuguese NIF likely belongs to a company or an individual.
// Prefixes 1/2/3 → singular; 5/6/9 → company; 8 (empresário em nome individual)
// and any foreign or empty NIF stay null so the user choice is preserved.
export function detectEntityTypeFromNIF(nif, isForeign) {
    if (isForeign) return null;
    if (typeof nif !== "string") return null;

    const firstDigitMatch = nif.replace(/\s/g, "").match(/^[0-9]/);
    if (!firstDigitMatch) return null;

    const firstDigit = firstDigitMatch[0];

    if (["1", "2", "3"].includes(firstDigit)) return "singular";
    if (["5", "6", "9"].includes(firstDigit)) return "company";

    return null;
}
