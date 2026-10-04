// LF-1459: as regras do compositor «Enviar email ao cliente» e da página de
// resposta (limites, destinatários por omissão, corpo do pedido).
// Run: `node tests/js/clientEmail.test.mjs`.
import assert from 'node:assert';
import {
    attachmentProblems,
    defaultRecipients,
    sendPayload,
    sizeLabel,
    replyStateLabel,
} from '../../resources/js/lib/clientEmail.js';

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

const MB = 1024 * 1024;
const limits = { max_file_bytes: 10 * MB, max_total_bytes: 20 * MB, max_files: 10 };

test('a 10 MB PDF is fine, one byte more is refused', () => {
    assert.deepStrictEqual(attachmentProblems([{ name: 'a.pdf', size: 10 * MB }], [], limits), []);
    const p = attachmentProblems([{ name: 'a.pdf', size: 10 * MB + 1 }], [], limits);
    assert.strictEqual(p.length, 1);
    assert.match(p[0], /máximo por ficheiro/);
});

test('only PDF, JPG and PNG (any case)', () => {
    assert.deepStrictEqual(attachmentProblems([{ name: 'A.PDF', size: 1 }, { name: 'b.JPEG', size: 1 }, { name: 'c.png', size: 1 }], [], limits), []);
    for (const name of ['x.docx', 'x.exe', 'semextensao', 'x.pdf.exe']) {
        assert.match(attachmentProblems([{ name, size: 1 }], [], limits)[0], /não é PDF, JPG ou PNG/, name);
    }
});

test('the 20 MB total counts the process documents too', () => {
    const files = [{ name: 'a.pdf', size: 9 * MB }, { name: 'b.pdf', size: 9 * MB }];
    assert.deepStrictEqual(attachmentProblems(files, [{ size: 2 * MB }], limits), []);
    assert.match(attachmentProblems(files, [{ size: 2 * MB + 1 }], limits)[0], /máximo por email/);
});

test('no more than max_files attachments, uploads and documents together', () => {
    const files = Array.from({ length: 6 }, (_, i) => ({ name: `${i}.pdf`, size: 1 }));
    const docs = Array.from({ length: 5 }, () => ({ size: 1 }));
    assert.match(attachmentProblems(files, docs, limits)[0], /No máximo 10/);
    assert.deepStrictEqual(attachmentProblems(files, docs.slice(1), limits), []);
});

test('the first holder is the default recipient only when he has an email', () => {
    assert.deepStrictEqual(defaultRecipients({ holder1: { email: 'a@b.pt' }, holder2: { email: 'c@d.pt' } }), { holder1: true, holder2: false, consultant: false });
    assert.strictEqual(defaultRecipients({ holder1: { email: null } }).holder1, false);
    assert.strictEqual(defaultRecipients(null).holder1, false);
});

test('the payload names the holders, the copy and the documents as the server expects', () => {
    const p = sendPayload({ chosen: { holder1: true, holder2: true, consultant: true }, subject: '  Processo nº 5 — x ', body: 'Olá', documentIds: [3, 4] });
    assert.deepStrictEqual(p, { to: ['holder1', 'holder2'], cc_consultant: true, subject: 'Processo nº 5 — x', body: 'Olá', document_ids: [3, 4] });
    assert.deepStrictEqual(sendPayload({ chosen: { holder2: true } }).to, ['holder2']);
});

test('sizes read in pt-PT', () => {
    assert.strictEqual(sizeLabel(2.5 * MB), '2,5 MB');
    assert.strictEqual(sizeLabel(830 * 1024), '830 KB');
    assert.strictEqual(sizeLabel(10), '1 KB');
});

test('the reply state reads as the gestora needs it', () => {
    assert.strictEqual(replyStateLabel({ state: 'received', replied_at: '04-10-2026 10:00' }), 'Cliente respondeu em 04-10-2026 10:00');
    assert.strictEqual(replyStateLabel({ state: 'expired' }), 'Link de resposta expirado');
    assert.match(replyStateLabel({ state: 'open', expires_at: '03-11-2026' }), /até 03-11-2026/);
});

console.log(`\n${passed} passed`);
