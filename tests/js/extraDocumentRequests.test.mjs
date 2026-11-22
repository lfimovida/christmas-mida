// LF-1101 — os títulos que o cartão «Outros documentos» envia ao servidor.
//
// Correr: `node tests/js/extraDocumentRequests.test.mjs`.
import assert from 'node:assert';
import { extraTitlesToSend, extraRequestsToSend, templateFileProblem } from '../../resources/js/lib/extraDocumentRequests.js';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('sem vazios e sem espaços a mais', () => {
    assert.deepStrictEqual(extraTitlesToSend(['', '   ', '  CV  ', 'Relatório   de  contas']), ['CV', 'Relatório de contas']);
});

test('sem repetidos, ignorando maiúsculas', () => {
    assert.deepStrictEqual(extraTitlesToSend(['CV', 'cv', 'Cv ']), ['CV']);
});

test('cortados ao limite do servidor', () => {
    assert.strictEqual(extraTitlesToSend(['a'.repeat(200)], 120)[0].length, 120);
});

test('nada para enviar = lista vazia (o botão fica desligado)', () => {
    assert.deepStrictEqual(extraTitlesToSend(['']), []);
    assert.deepStrictEqual(extraTitlesToSend(undefined), []);
});

// ——— LF-1792: o formulário de cada linha ———

test('o formulário segue o título da sua linha, depois da limpeza', () => {
    const a = { name: 'rgpd.pdf' };
    const b = { name: 'mapa.docx' };
    const { titles, templates } = extraRequestsToSend(['', 'RGPD do banco', 'cv', 'CV', 'Mapa'], [null, a, null, null, b]);
    assert.deepStrictEqual(titles, ['RGPD do banco', 'cv', 'Mapa']);
    assert.deepStrictEqual(Object.keys(templates), ['0', '2']);
    assert.strictEqual(templates[0], a);
    assert.strictEqual(templates[2], b);
});

test('um formulário numa linha vazia ou repetida não segue', () => {
    const f = { name: 'x.pdf' };
    assert.deepStrictEqual(extraRequestsToSend(['', 'CV', 'cv'], [f, null, f]), { titles: ['CV'], templates: {} });
    assert.deepStrictEqual(extraRequestsToSend(undefined), { titles: [], templates: {} });
});

test('os títulos são os mesmos de extraTitlesToSend', () => {
    const drafts = ['  CV ', 'cv', 'Relatório   de contas', ''];
    assert.deepStrictEqual(extraRequestsToSend(drafts).titles, extraTitlesToSend(drafts));
});

test('tipo e tamanho do formulário avisados antes de enviar', () => {
    assert.strictEqual(templateFileProblem(null), null);
    assert.strictEqual(templateFileProblem({ name: 'RGPD.PDF', size: 1000 }), null);
    assert.strictEqual(templateFileProblem({ name: 'f.docx', size: 16 * 1024 * 1024 }), null);
    assert.match(templateFileProblem({ name: 'f.exe', size: 10 }), /PDF/);
    assert.match(templateFileProblem({ name: 'semextensao', size: 10 }), /PDF/);
    assert.match(templateFileProblem({ name: 'f.pdf', size: 16 * 1024 * 1024 + 1 }, 16), /16 MB/);
});

console.log(`\n${passed} testes OK`);
