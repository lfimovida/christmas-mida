// LF-100172 — the results slot under the simulator form must never show a
// stale result while a new simulation loads, and must show the skeleton
// exactly while loading, so the page does not move when the cards arrive.
//
//   node --test tests/js/simulatorResultsSlot.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { resultsSlotState } from '../../resources/js/lib/simulatorResultsSlot.js';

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
