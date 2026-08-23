/**
 * Health-insurance simulator: keep optional-coverage selection to at most one
 * value per category (LF-213).
 *
 * The card: "quando se escolhe um valor não deve deixar ter dois na mesma
 * categoria" — a coverage offered at, say, 1.000€ and 2.000€ is one category
 * with two values; picking one has to clear the other. Before this, the result
 * screen let both be ticked at once, inflating the premium with a combination
 * the insurer never offers.
 *
 * Option keys are `${planType}-${coverageCode}-${capital}`. The category is the
 * coverage within a plan (planType + code); the trailing capital is the value.
 */

/**
 * The category an option key belongs to: everything except the trailing value.
 * @param {string} key
 * @returns {string}
 */
export function optionCategory(key) {
    const parts = String(key).split("-");
    if (parts.length <= 1) {
        return String(key);
    }
    return parts.slice(0, -1).join("-");
}

/**
 * Toggle one optional coverage, enforcing mutual exclusion within its category.
 * Selecting an option clears any other already-selected option in the same
 * category; unselecting just removes it. Pure — returns a new Set.
 *
 * @param {Set<string>|Iterable<string>} selected current selection
 * @param {string} key the toggled option's key
 * @returns {Set<string>}
 */
export function toggleHealthOption(selected, key) {
    const next = new Set(selected);

    if (next.has(key)) {
        next.delete(key);
        return next;
    }

    const category = optionCategory(key);
    for (const existing of Array.from(next)) {
        if (optionCategory(existing) === category) {
            next.delete(existing);
        }
    }
    next.add(key);

    return next;
}
