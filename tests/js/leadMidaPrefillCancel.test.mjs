// LF-100598 — Cancelar um formulário de lead preenchido pela Mida repõe-no;
// um rascunho manual sobrevive ao Cancelar como antes.
//
//   node --test tests/js/leadMidaPrefillCancel.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { dismissMidaPrefill } from '../../resources/js/Components/Mida/prefill.js';

const EMPTY = { name: '', phone: '', email: '' };

// Maqueta mínima do ecrã: estado do useForm montado + marca da Mida.
function screen() {
    const s = { data: { ...EMPTY }, prefilled: false, open: false };
    s.reset = () => { s.data = { ...EMPTY }; };
    s.midaOpens = (v) => { s.data = { ...s.data, ...v }; s.prefilled = true; s.open = true; };
    s.cancel = () => { s.prefilled = dismissMidaPrefill(s.prefilled, s.reset); s.open = false; };
    return s;
}

test('depois de um pré-preenchimento da Mida, Cancelar e reabrir dá o formulário vazio', () => {
    const s = screen();
    s.midaOpens({ name: 'Ana Teste', phone: '910000000', email: 'ana@invalid.example' });
    s.cancel();
    s.open = true; // reabrir à mão
    assert.deepEqual(s.data, EMPTY);
});

test('um rascunho manual sobrevive a Cancelar', () => {
    const s = screen();
    s.open = true;
    s.data = { ...EMPTY, name: 'Rascunho' };
    s.cancel();
    s.open = true;
    assert.equal(s.data.name, 'Rascunho');
});

test('o ecrã das leads usa o helper nos dois caminhos de fecho', () => {
    const src = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../resources/js/Pages/Leads/Index.jsx'), 'utf8');
    assert.match(src, /onClose=\{closeCreate\}/);
    assert.match(src, /onClick=\{closeCreate\}/);
    assert.match(src, /dismissMidaPrefill\(prefilledByMida, reset\)/);
});
