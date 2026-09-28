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

/**
 * Class strings for SimulatorResultSkeleton (and, through it, for the error
 * panel) — LF-100172 / LF-100176, post-Chrome fixes of 05/09.
 *
 * Measured on the pr263/pr268 stagings at 1366×768: the swap skeleton → result
 * only stays still when BOTH occupy the same box. Three things went wrong:
 *
 *   - the error panel had its own `min-h-[70vh]` (537 px) while the skeleton
 *     it replaced measured 768 px (health, VH, VP) or ~1176 px (Acidentes
 *     Pessoais, 4 cards): the slot shrank and the footer entered the viewport
 *     (CLS 0.051 / 0.025 / 0.142). The error is therefore rendered INSIDE the
 *     skeleton (same wrapper, same cards) instead of in a separate box;
 *   - VH / VP wrap their result in `mt-4 md:mt-8` + `lg:px-40` that the
 *     skeleton did not have: the heading moved 123 → 160 / 128 px. Callers now
 *     pass the result block's own wrapper classes (`wrapperClassName`) and, for
 *     VH, the heading section's extra spacing (`headingClassName`);
 *   - the Acidentes Pessoais result is a white card with a small h2 and four
 *     columns; the blue «RESULTADOS DA SIMULAÇÃO» skeleton read as a flash.
 *     `variant: 'card'` mirrors that result.
 *
 * Defaults are the health result's wrapper (SimulatorHealthResult.jsx) for
 * `gradient` and the Acidentes Pessoais result's wrapper for `card`.
 */
export const RESULT_SKELETON_WRAPPER = {
    gradient: 'pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue min-h-[70vh]',
    card: 'mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40',
};

/**
 * @param {{variant?: 'gradient'|'card', align?: 'center'|'left', wrapperClassName?: string, headingClassName?: string, error?: boolean}} o
 * @returns {{variant: 'gradient'|'card', wrapper: string, heading: string, title: string, status: string, grid: string}}
 */
export function resultSkeletonClasses({
    variant = 'gradient',
    align = 'center',
    wrapperClassName,
    headingClassName,
    error = false,
} = {}) {
    const v = variant === 'card' ? 'card' : 'gradient';
    const left = align === 'left';
    // While loading the shapes pulse; on error they stay (same height) but
    // fade behind the "unavailable" panel.
    const motion = error ? 'opacity-40' : 'animate-pulse';
    return {
        variant: v,
        wrapper: wrapperClassName || RESULT_SKELETON_WRAPPER[v],
        heading: ['flex justify-center mb-8', headingClassName].filter(Boolean).join(' '),
        title: left ? 'w-full flex justify-between items-center' : 'w-full text-center',
        status: left ? 'text-left' : 'text-center',
        grid: v === 'card'
            ? `grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 ${motion}`
            : `grid mb-4 grid-cols-1 md:grid-cols-3 gap-2 md:gap-1 ${motion}`,
    };
}

/**
 * LF-100310 — o token que o pedido de contacto (`useContactPreference`) recebe.
 *
 * Só há pedido de contacto enquanto o slot MOSTRA resultados. O formulário fica
 * visível por cima dos resultados, e re-submeter não desliga `isResult`: durante
 * o loading (skeleton) e depois de uma falha de rede (painel de erro) o
 * `isResult` continua a true com o token da simulação ANTERIOR. Ligado a
 * `isResult`, o temporizador de 20 s continuava a correr e abria o «Deseja ser
 * contactado?» por cima do skeleton ou do erro, a gravar contra uma simulação
 * que já não estava no ecrã. Ligado ao slot, sair de 'results' limpa o
 * temporizador e a resposta; o token novo recomeça o ciclo.
 *
 * @param {{isPublic: boolean, slot: 'idle'|'loading'|'error'|'results', resultData: any}} s
 * @returns {string|null}
 */
export function contactPromptToken({ isPublic, slot, resultData }) {
    if (!isPublic || slot !== 'results') {
        return null;
    }
    return resultData?.simulation_token || null;
}
