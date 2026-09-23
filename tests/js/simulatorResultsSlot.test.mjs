// LF-100172 — the results slot under the simulator form must never show a
// stale result while a new simulation loads, and must show the skeleton
// exactly while loading, so the page does not move when the cards arrive.
//
//   node --test tests/js/simulatorResultsSlot.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { resultsSlotState, resultSkeletonClasses, RESULT_SKELETON_WRAPPER } from '../../resources/js/lib/simulatorResultsSlot.js';

test('nothing under the form before the first simulation', () => {
    assert.equal(resultsSlotState({ loading: false, isResult: false, resultData: null }), 'idle');
});

test('skeleton while the API runs', () => {
    assert.equal(resultsSlotState({ loading: true, isResult: false, resultData: null }), 'loading');
});

test('results once the API answered', () => {
    assert.equal(resultsSlotState({ loading: false, isResult: true, resultData: { opcoesPlano: [] } }), 'results');
});

test('re-simulating hides the previous result and shows the skeleton', () => {
    // The old cards stay in state until the new answer arrives; the slot must
    // still switch to the skeleton, otherwise the swap old->new jumps.
    assert.equal(resultsSlotState({ loading: true, isResult: true, resultData: { opcoesPlano: [] } }), 'loading');
});

test('a failed simulation (isResult reset) leaves the slot empty', () => {
    assert.equal(resultsSlotState({ loading: false, isResult: false, resultData: { opcoesPlano: [] } }), 'idle');
});

test('isResult without data never renders the result component', () => {
    assert.equal(resultsSlotState({ loading: false, isResult: true, resultData: null }), 'idle');
});

// Review of #263 (04/09) — the error state. Measured on lf-staging-pr263: when
// the API failed the skeleton was removed, the page collapsed by 768 px under
// the user (scrollY 1034 -> 630) and the footer jumped into view — CLS 0.27
// with hadRecentInput=false. The slot must keep its footprint and say so.
test('a failed simulation keeps the slot occupied with the error panel', () => {
    assert.equal(resultsSlotState({ loading: false, failed: true, isResult: false, resultData: null }), 'error');
});

test('a failure after a previous result never shows the stale result again', () => {
    // VH/VP/PA did not reset isResult on every failure: the old cards came
    // back under the error toast as if they were the new answer.
    assert.equal(resultsSlotState({ loading: false, failed: true, isResult: true, resultData: { plans: [] } }), 'error');
});

test('re-submitting after a failure shows the skeleton, not the error', () => {
    assert.equal(resultsSlotState({ loading: true, failed: true, isResult: false, resultData: null }), 'loading');
});

test('callers that do not track failures keep the old three states', () => {
    assert.equal(resultsSlotState({ loading: false, isResult: true, resultData: { x: 1 } }), 'results');
    assert.equal(resultsSlotState({ loading: false, isResult: false, resultData: null }), 'idle');
});

// Post-Chrome fixes of 05/09 (#263/#268) — the skeleton's classes are the
// result's classes, and the error state keeps the skeleton's box.
const HEALTH_RESULT_WRAPPER = 'pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue';

test('gradient skeleton defaults to the health result wrapper (plus the min height)', () => {
    const c = resultSkeletonClasses();
    assert.equal(c.variant, 'gradient');
    assert.ok(c.wrapper.startsWith(HEALTH_RESULT_WRAPPER), c.wrapper);
    assert.equal(c.heading, 'flex justify-center mb-8');
    assert.equal(c.title, 'w-full text-center');
    assert.match(c.grid, /md:grid-cols-3/);
    assert.match(c.grid, /animate-pulse/);
});

test('wrapperClassName replaces the wrapper wholesale (VH / VP pass their result block classes)', () => {
    const vh = 'pt-8 md:pt-16 lg:pt-32 mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue';
    const c = resultSkeletonClasses({ wrapperClassName: vh, headingClassName: 'mt-4 md:mt-8 pl-2 md:pl-4', align: 'left' });
    assert.equal(c.wrapper, vh);
    assert.equal(c.heading, 'flex justify-center mb-8 mt-4 md:mt-8 pl-2 md:pl-4');
    assert.equal(c.title, 'w-full flex justify-between items-center');
    assert.equal(c.status, 'text-left');
});

test('card variant mirrors the Acidentes Pessoais result: its wrapper and a 4-column grid', () => {
    const c = resultSkeletonClasses({ variant: 'card' });
    assert.equal(c.variant, 'card');
    assert.equal(c.wrapper, RESULT_SKELETON_WRAPPER.card);
    assert.equal(c.wrapper, 'mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40');
    assert.match(c.grid, /lg:grid-cols-4/);
    assert.doesNotMatch(c.wrapper, /bg-gradient/);
});

test('unknown variants fall back to gradient', () => {
    assert.equal(resultSkeletonClasses({ variant: 'nope' }).variant, 'gradient');
});

test('error state keeps the same wrapper and grid, only stops the pulse', () => {
    for (const variant of ['gradient', 'card']) {
        const loading = resultSkeletonClasses({ variant });
        const failed = resultSkeletonClasses({ variant, error: true });
        assert.equal(failed.wrapper, loading.wrapper);
        assert.equal(failed.heading, loading.heading);
        assert.equal(failed.grid.replace('opacity-40', 'animate-pulse'), loading.grid);
        assert.doesNotMatch(failed.grid, /animate-pulse/);
    }
});
