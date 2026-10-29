import { test } from 'node:test';
import assert from 'node:assert/strict';
import { wordErrors } from '../lib/transcript-quality.js';
test('WER normalizes punctuation/case but preserves Portuguese distinctions', () => {
    assert.equal(wordErrors('És a maior!', 'ÉS, a maior.').wer, 0);
    assert.equal(wordErrors('és', 'es').substitutions, 1);
});
test('WER counts missing, inserted and substituted words without pretending empty reference is accuracy', () => {
    assert.equal(wordErrors('um dois três', 'um').deletions, 2);
    assert.equal(wordErrors('um', 'um dois três').insertions, 2);
    assert.equal(wordErrors('És a maior', 'Em Nova Iorque').wer, 1);
    assert.equal(wordErrors('', 'fala inventada').wer, null);
    assert.equal(wordErrors('fala', '').wer, 1);
});
