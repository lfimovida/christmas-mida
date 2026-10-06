// LF-100449: o cartão «Comunicação com os Bancos» acompanha o contacto
// resolvido pelo servidor, menos o campo que a gestora está a escrever.
// Run: `node tests/js/bankContactSync.test.mjs`.
import assert from 'node:assert';
import { syncContactFields } from '../../resources/js/lib/bankContactSync.js';

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

const before = { gestor_nome: 'Silva Antigo', email: 'antigo@cgd.pt', gestor_contacto: '210000001' };
const fresh = { gestor_nome: 'Silva Antigo', email: 'corrigido-no-mapa@cgd.pt', gestor_contacto: '210000001' };

test('an email corrected elsewhere (Mapa matrix) reaches the card, so the next send does not write the old one back', () => {
    const out = syncContactFields(before, fresh, new Set());
    assert.strictEqual(out.email, 'corrigido-no-mapa@cgd.pt');
    assert.strictEqual(out.gestor_nome, 'Silva Antigo');
});

test('no dirty set at all behaves like an empty one', () => {
    assert.strictEqual(syncContactFields(before, fresh, undefined).email, 'corrigido-no-mapa@cgd.pt');
});

test('a field she is typing in is never replaced, the others still follow the server', () => {
    const typing = { ...before, gestor_nome: 'Ana Ag' };
    const out = syncContactFields(typing, { ...fresh, gestor_nome: 'Outro Nome' }, new Set(['gestor_nome']));
    assert.strictEqual(out.gestor_nome, 'Ana Ag');
    assert.strictEqual(out.email, 'corrigido-no-mapa@cgd.pt');
});

test('after a save the field follows the server again (a cleared field shows the shared value)', () => {
    const cleared = { ...before, email: '' };
    const out = syncContactFields(cleared, { ...fresh, email: 'partilhado@cgd.pt' }, new Set());
    assert.strictEqual(out.email, 'partilhado@cgd.pt');
});

console.log(`${passed} passed`);
