/**
 * Simulators: what the results slot under the form should render (LF-100172).
 *
 * The public health simulators used to append the result cards under the form
 * only after the API answered and then `window.scrollTo(document.body.scrollHeight)`.
 * Measured on lf.outsmartis.dev: the footer (in view while the form is short)
 * jumped by CLS 0.40 when the cards were inserted, and the smooth scroll ran
 * ~2.3 s PAST the results into the footer. Francisco: «ao carregar tem movimentos».
 *
 * The slot now has three states, resolved by this pure function so both health
 * flows (API-driven and static RVS) share the same rule and it can be tested:
 *
 *   'idle'    — nothing under the form.
 *   'loading' — a fixed-height skeleton occupies the slot while the API runs;
 *               the page scrolls once to the top of the slot, on the click.
 *               Stale results from a previous run are hidden (they would be
 *               replaced anyway, and keeping them makes the swap jump).
 *   'results' — the result component, rendered in the same slot the skeleton
 *               held, so nothing above the fold moves and no second scroll runs.
 *
 * @param {{loading: boolean, isResult: boolean, resultData: any}} s
 * @returns {'idle'|'loading'|'results'}
 */
export function resultsSlotState({ loading, isResult, resultData }) {
    if (loading) {
        return 'loading';
    }
    if (isResult && resultData) {
        return 'results';
    }
    return 'idle';
}
