// LF-1594 — «Rever» abre com o título «Rever» (não «Produção») e o microsite
// mostra o cargo da pessoa, com «Consultor Exclusivo» só como recurso.
//
//   node --test tests/js/reviewTitleMicrositeRole.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (p) => readFileSync(join(root, p), 'utf8');

test('the Rever page is titled «Rever» in the header, the tab and the page title', () => {
    const src = read('resources/js/Pages/Proposal/ReviewProposals.jsx');
    assert.doesNotMatch(src, /["'>\s]Produção["'<\s]/, 'no «Produção» title left on the Rever page');
    assert.match(src, /"insurances" \? "Rever"/);
    assert.match(src, /leading-tight">\s*Rever\s*<\/h2>/);
});

test('the microsite prints the agent role label and keeps «Consultor Exclusivo» only as fallback', () => {
    const src = read('resources/js/Pages/Public/Microsite.jsx');
    assert.match(src, /\{agent\.roleLabel \|\| "Consultor Exclusivo"\}/);
    assert.doesNotMatch(src, />\s*Consultor Exclusivo\s*</, 'no hard-coded label for every role');
});
