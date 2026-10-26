// LF-100551 — o link público do pedido de documentos de um processo fechado
// (Escriturado, Cancelado, Descontinuado) diz que já não está disponível e não
// mostra nada do processo. O servidor já não manda dados nenhuns
// (DocumentUploadController::show); aqui verifica-se o que o cliente vê, no
// HTML real da página.
//
// Correr: `node tests/js/documentsRequestUnavailable.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const DocumentsRequest = await loadPage('Public/DocumentsRequest.jsx');

test('processo fechado: a página diz-o em português formal e não mostra a lista', () => {
    // Exatamente os props que o servidor manda num processo fechado.
    const html = plain(renderPage(DocumentsRequest, { token: 'tok', linkUnavailable: true }));

    assert.ok(html.includes('Este link já não está disponível'), 'o estado é explícito');
    assert.ok(html.includes('contacte a sua Gestora de Crédito'), 'e diz ao cliente o que fazer');
    assert.ok(!html.includes('Documentos necessários para'), 'sem o cabeçalho do pedido');
    assert.ok(!html.includes('Submeter'), 'sem botão de submeter');
});

test('processo aberto: a página é a de sempre', () => {
    const slot = { holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', uploaded: [] };
    const html = plain(renderPage(DocumentsRequest, {
        token: 'tok',
        financingType: 'Crédito Pessoal',
        isSubmitted: false,
        isApproved: false,
        canSubmit: false,
        hasPending: false,
        firstHolder: { name: 'Ana Sousa' },
        hasSecondHolder: false,
        requiredDocuments: [{ id: 19, order: 1, title: 'Cartão de Cidadão', subtitle: '', is_required: true, is_per_holder: true, slots: [slot] }],
    }));

    assert.ok(!html.includes('Este link já não está disponível'), 'sem estado de indisponível');
    assert.ok(html.includes('Documentos necessários para'), 'o cabeçalho está lá');
    assert.ok(html.includes('Cartão de Cidadão'), 'com a lista');
});

console.log(`\n${passed} testes OK`);
