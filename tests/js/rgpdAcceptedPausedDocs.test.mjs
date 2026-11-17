// LF-1494 — on a financing type whose documents are paused («Crédito
// Empresarial (Hipotecário)» until the bank sends its list), the signed-consent
// screen must not list a private person's documents: before signing the partner
// read «A gestora de crédito indica-te mais tarde os documentos necessários.».
// Renders the real page. Run: `node tests/js/rgpdAcceptedPausedDocs.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const RgpdConsent = await loadPage('Public/RgpdConsent.jsx');

const accepted = (extra) => plain(renderPage(RgpdConsent, {
    state: 'accepted',
    token: 'tok',
    clientName: 'Bruno Teste',
    clientData: { name: 'Bruno Teste', email: 'socio2@example.pt', nif: '234567899', phone: '912000002' },
    signedAt: '2026-07-15T10:00:00+01:00',
    marketingConsent: false,
    scopeDocuments: [],
    ...extra,
}));

test('documents paused: the signed screen promises no private-person documents', () => {
    const html = accepted({
        documentsPaused: true,
        company: { name: 'Construções Teste, Lda', nif: '509876543', email: 'geral@example.pt' },
    });
    assert.ok(html.includes('Documentos abrangidos'), 'the documents line is still there');
    assert.ok(html.includes('indica-te mais tarde os documentos necessários'), 'same wording as before signing');
    assert.ok(!html.includes('cartão de cidadão'), 'no private-person example list');
});

test('other types keep the example list when there is no document list', () => {
    const html = accepted({ documentsPaused: false });
    assert.ok(html.includes('cartão de cidadão'), 'example list unchanged');
    assert.ok(!html.includes('indica-te mais tarde'), 'no paused wording');
});

test('a document list, when there is one, is still shown', () => {
    const html = accepted({
        documentsPaused: false,
        scopeDocuments: [{ title: 'Cartão de Cidadão' }, { title: 'Recibos de vencimento' }],
    });
    assert.ok(html.includes('Cartão de Cidadão, Recibos de vencimento.'), 'the list is shown');
});

console.log(`  ${passed} passed`);
