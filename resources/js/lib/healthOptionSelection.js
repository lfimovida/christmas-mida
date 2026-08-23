/**
 * Health-insurance simulator: keep optional-coverage selection to at most one
 * value per category (LF-213).
 *
 * SCOPE — this covers ONLY the second half of the card: "quando se escolhe um
 * valor não deve deixar ter dois na mesma categoria." A coverage offered at,
 * say, 1.000€ and 2.000€ is one category with two values; picking one clears the
 * other. Option keys are `${planType}-${coverageCode}-${capital}`; the category
 * is the coverage within a plan (planType + code) and the trailing capital is
 * the value.
 *
 * NOT covered here: the card's first half — "há opções que retiram a seleção de
 * OUTRAS" — i.e. exclusions BETWEEN different coverage codes (e.g. whether
 * Estomatologia and Dentinet may be held together). That is a product rule that
 * lives in the RVS exclusion matrix (the card points at a WhatsApp video /
 * rvs.pt), which is not in the repo. Wiring cross-coverage exclusions without
 * that matrix would be guessing, so LF-213 is only partially addressed here and
 * the cross-coverage half is FLAGGED as blocked on that spec.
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
