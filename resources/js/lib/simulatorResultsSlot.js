/**
 * Simulators: what the results slot under the form should render (LF-100172).
 *
 * The public health simulators used to append the result cards under the form
 * only after the API answered and then `window.scrollTo(document.body.scrollHeight)`.
 * Measured on lf.outsmartis.dev: the footer (in view while the form is short)
 * jumped by CLS 0.40 when the cards were inserted, and the smooth scroll ran
 * ~2.3 s PAST the results into the footer. Francisco: «ao carregar tem movimentos».
 *
 * The slot now has four states, resolved by this pure function so every
 * simulator shares the same rule and it can be tested:
 *
 *   'idle'    — nothing under the form.
 *   'loading' — a fixed-height skeleton occupies the slot while the API runs;
 *               the page scrolls once to the top of the slot, on the click.
 *               Stale results from a previous run are hidden (they would be
 *               replaced anyway, and keeping them makes the swap jump).
 *   'error'   — the API answered with an error (HTTP error, `success: false`,
 *               network failure). The slot keeps the skeleton's footprint and
 *               shows the "unavailable" panel: the page must NOT collapse under
 *               the user, who was just scrolled to this slot (measured on the
 *               error path: collapsing the skeleton = CLS 0.27, footer jumping
 *               into view), and a stale result from a previous run must never
 *               reappear beneath an error toast as if it were the new answer.
 *   'results' — the result component, rendered in the same slot the skeleton
 *               held, so nothing above the fold moves and no second scroll runs.
 *
 * @param {{loading: boolean, isResult: boolean, resultData: any, failed?: boolean}} s
 * @returns {'idle'|'loading'|'error'|'results'}
 */
export function resultsSlotState({ loading, isResult, resultData, failed = false }) {
    if (loading) {
        return 'loading';
    }
    if (failed) {
        return 'error';
    }
    if (isResult && resultData) {
        return 'results';
    }
    return 'idle';
}
