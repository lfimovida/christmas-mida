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
