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
    consultantCopyWarning,
    holderKeys,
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
    assert.deepStrictEqual(p, { to: ['holder1', 'holder2'], banks: [], cc_consultant: true, subject: 'Processo nº 5 — x', body: 'Olá', document_ids: [3, 4] });
    // LF-1469 (ronda 4): só bancos, sem titulares.
    assert.deepStrictEqual(sendPayload({ chosen: { banks: [7, 9] } }), { to: [], banks: [7, 9], cc_consultant: false, subject: '', body: '', document_ids: [] });
    assert.deepStrictEqual(sendPayload({ chosen: { holder2: true } }).to, ['holder2']);
});

test('LF-1494: a company process offers holder3 and beyond, in order, and sends only the ticked ones', () => {
    const recipients = { holder2: { email: 'b@x.pt' }, holder10: { email: 'j@x.pt' }, holder1: { email: 'a@x.pt' }, holder3: { email: 'c@x.pt' }, consultant: { email: 'k@x.pt' } };
    assert.deepStrictEqual(holderKeys(recipients), ['holder1', 'holder2', 'holder3', 'holder10']);
    assert.deepStrictEqual(defaultRecipients(recipients), { holder1: true, holder2: false, consultant: false, holder3: false, holder10: false });
    assert.deepStrictEqual(sendPayload({ chosen: { holder1: false, holder3: true, holder10: true, consultant: false } }).to, ['holder3', 'holder10']);
});

test('sizes read in pt-PT', () => {
    assert.strictEqual(sizeLabel(2.5 * MB), '2,5 MB');
    assert.strictEqual(sizeLabel(830 * 1024), '830 KB');
    assert.strictEqual(sizeLabel(10), '1 KB');
});

test('each holder link reads with who, what came in and until when', () => {
    assert.strictEqual(
        replyStateLabel({ recipient: 'Joana', state: 'open', expires_at: '03-11-2026', files_count: 2, last_reply_at: '04-10-2026 10:00' }),
        'Joana: 2 ficheiros recebidos (último em 04-10-2026 10:00) · link aberto até 03-11-2026'
    );
    assert.strictEqual(replyStateLabel({ recipient: 'Pedro', state: 'open', expires_at: '03-11-2026', files_count: 0 }), 'Pedro: a aguardar resposta · link aberto até 03-11-2026');
    assert.strictEqual(replyStateLabel({ recipient: 'Pedro', state: 'expired', files_count: 0 }), 'Pedro: link expirado');
    assert.strictEqual(replyStateLabel({ state: 'closed', files_count: 1 }), '1 ficheiro recebido · link fechado');
});

test('the consultant-copy warning shows only for documents he cannot see', () => {
    assert.strictEqual(consultantCopyWarning({ consultant: false }, [1], []), null);
    assert.strictEqual(consultantCopyWarning({ consultant: true }, [], []), null);
    assert.strictEqual(consultantCopyWarning({ consultant: true }, [1, 2], [1, 2]), null);
    assert.match(consultantCopyWarning({ consultant: true }, [1, 3], [1]), /consultor em cópia/);
});

console.log(`\n${passed} passed`);
