// LF-1494 — a company process with every managing partner signed shows ONE
// notice, in the stage card, where the jump to «Simulação banco» is made
// (Ricardo, 13/10: two blocks said the same thing).
//
// Run: `node tests/js/companyRgpdCompleteNotice.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const detail = readFileSync(resolve(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');

test('«RGPD completo» is said once, inside the stage card', () => {
    const hits = detail.match(/RGPD completo — todos os sócios-gerentes assinaram\./g) || [];
    assert.strictEqual(hits.length, 1);
    const start = detail.indexOf('function ProcessStageCard(');
    const end = detail.indexOf('\nfunction ', start + 1);
    assert.ok(detail.slice(start, end).includes('RGPD completo — todos os sócios-gerentes assinaram.'));
});

test('the green notice only shows while the process still sits in «RGPD enviado»', () => {
    assert.match(detail, /const readyToJump = documentsPaused && rgpdComplete && anchorStage === "RGPD enviado";/);
});
