// Detects whether a Portuguese NIF likely belongs to a company or an individual
// based on the first digit:
//   1 / 2 / 3 → pessoa singular (cidadão nacional)
//   5         → sociedades comerciais (Lda, SA, ...)
//   6         → entidades públicas ou equiparadas
//   7         → não residentes ou casos específicos
//   8         → associações, fundações, outras coletivas não comerciais
//   9         → situações especiais (ex.: não residentes)
// Foreign or empty NIFs return null so the user's manual choice is preserved.
export function detectEntityTypeFromNIF(nif, isForeign) {
    if (isForeign) return null;
    if (typeof nif !== "string") return null;

    const firstDigitMatch = nif.replace(/\s/g, "").match(/^[0-9]/);
    if (!firstDigitMatch) return null;

    const firstDigit = firstDigitMatch[0];

    if (["1", "2", "3"].includes(firstDigit)) return "singular";
    if (["5", "6", "7", "8", "9"].includes(firstDigit)) return "company";

    return null;
}
