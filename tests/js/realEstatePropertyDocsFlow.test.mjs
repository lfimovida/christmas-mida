// LF-100383 — property documents follow the credit documents flow.
//
// 1. The owner's page lists every file on a row: the team's with «Adicionado
//    pela nossa equipa — não pode ser removido.» and no «Remover»; his own
//    draft / waiting / returned files with «Remover»; the devolution note on top.
// 2. The consultant's card: owner files waiting are selectable, the owner's
//    drafts are invisible, and the closing button follows the server's `ready`
//    («Concluir e aprovar» / «Devolver ao proprietário»).
//
// Run: `node tests/js/realEstatePropertyDocsFlow.test.mjs`.
import assert from 'node:assert';
import { loadPage, loadModule, renderPage, plain } from './renderPage.mjs';

let passed = 0;
let failed = 0;
function test(name, fn) {
    try {
        fn();
        passed++;
        console.log('  ok -', name);
    } catch (e) {
        failed++;
        console.log('  FAIL -', name, '\n        ', e.message.split('\n').slice(0, 4).join('\n         '));
    }
}

const OwnerPage = await loadPage('Public/RealEstatePropertyDocuments.jsx');
const Card = await loadPage('../Components/RealEstateProcesses/PropertyDocumentsCard.jsx');
const { concludeBlockedReason } = await loadModule('Components/RealEstateProcesses/PropertyDocumentsCard.jsx');

// ------------------------------------------------ 1. the owner's page
const ownerProps = (documents, extra = {}) => ({
    state: 'open', token: 't', clientName: 'Dono', propertyLabel: 'Rua X', consultantName: 'Consultor',
    documents, draftCount: 0, missingRequired: 0, acceptedFormats: 'pdf', ...extra,
});

test('proprietário: ficheiro da equipa com a etiqueta e sem «Remover»', () => {
    const text = plain(renderPage(OwnerPage, ownerProps([
        { id: 1, title: 'Caderneta Predial', isRequired: true, state: 'accepted', files: [{ id: 10, name: 'caderneta-equipa.pdf', state: 'team', canRemove: false }] },
    ])));
    assert.ok(text.includes('caderneta-equipa.pdf'), text.slice(0, 600));
    assert.ok(text.includes('Adicionado pela nossa equipa — não pode ser removido.'), text.slice(0, 600));
    assert.ok(!text.includes('Remover'), 'saiu «Remover» num ficheiro da equipa');
    assert.ok(text.includes('Acrescentar ficheiro'), 'a linha tem de continuar a aceitar ficheiros');
});

test('proprietário: o seu ficheiro devolvido tem «Remover», o motivo e a nota da devolução no topo', () => {
    const text = plain(renderPage(OwnerPage, ownerProps([
        { id: 1, title: 'Certidão', isRequired: true, state: 'rejected', rejectionNote: 'Ilegível.', files: [{ id: 11, name: 'certidao.pdf', state: 'rejected', note: 'Ilegível.', canRemove: true }] },
    ], { returnNote: '• Certidão: Ilegível.', returnedAt: '2026-07-15T10:00:00+01:00', missingRequired: 1 })));
    assert.ok(text.includes('Tens 1 documento a corrigir'), text.slice(0, 700));
    assert.ok(text.includes('• Certidão: Ilegível.'), 'a nota da devolução não saiu');
    assert.ok(text.includes('Remover'), 'o proprietário tem de poder remover o seu rejeitado');
    assert.ok(text.includes('Enviar outro'));
});

test('proprietário: ficheiro extra rejeitado num documento aceite é só informativo', () => {
    const text = plain(renderPage(OwnerPage, ownerProps([
        { id: 1, title: 'Caderneta Predial', isRequired: true, state: 'accepted', files: [
            { id: 12, name: 'extra.pdf', state: 'not_needed', note: 'Não era preciso.', canRemove: true },
            { id: 10, name: 'equipa.pdf', state: 'team', canRemove: false },
        ] },
    ])));
    assert.ok(text.includes('não precisas de fazer nada'), text.slice(0, 700));
    assert.ok(text.includes('Não era preciso.'));
    assert.ok(!text.includes('a corrigir'), 'não pode pedir para corrigir um documento aceite');
});

test('proprietário: sem devolução, sem faixa vermelha (controlo)', () => {
    const text = plain(renderPage(OwnerPage, ownerProps([
        { id: 1, title: 'Certidão', isRequired: true, state: 'missing', files: [] },
    ])));
    assert.ok(!text.includes('a corrigir') && !text.includes('devolveu'), text.slice(0, 500));
    assert.ok(text.includes('Carregar'));
});

// ------------------------------------------------ 2. the consultant's card
const file = (over) => ({ id: 1, name: 'f.pdf', status: 'pending', submitted: true, staff_upload: false, uploaded_at_formatted: '15-07-2026 10:00:00', url: '#', ...over });
const proc = (files, round) => ({
    id: 5, stage: 'Requisição de Documentos do Imóvel',
    property_documents: [{ id: 1, title: 'Caderneta Predial', is_required: true, applies_now: true, document: null, files }],
    property_documents_round: { pending: 0, rejected: 0, missing_required: 1, ready: null, approved: false, can_invalidate: true, can_return: true, ...round },
    property_documents_missing: 1,
});
const cardText = (p) => plain(renderPage(Card, { process: p, canManage: true, stages: ['Requisição de Documentos do Imóvel'] }));
const cardHtml = (p) => renderPage(Card, { process: p, canManage: true, stages: ['Requisição de Documentos do Imóvel'] });

test('cartão: ficheiro do proprietário por validar é selecionável, com «Aprovar/Rejeitar seleção»', () => {
    const p = proc([file({ id: 7, name: 'caderneta.pdf' })], { pending: 1 });
    const html = cardHtml(p);
    assert.ok(/type="checkbox"[^>]*aria-label="Selecionar caderneta.pdf"|aria-label="Selecionar caderneta.pdf"[^>]*type="checkbox"/.test(html), 'sem caixa de seleção');
    const text = plain(html);
    assert.ok(text.includes('Aprovar seleção') && text.includes('Rejeitar seleção'), text.slice(0, 800));
    assert.ok(text.includes('Ainda há 1 documento por validar.'), 'o fecho tem de dizer porque não está disponível');
});

test('cartão: o rascunho do proprietário não aparece ao consultor', () => {
    const text = cardText(proc([file({ id: 8, name: 'rascunho.pdf', submitted: false })]));
    assert.ok(!text.includes('rascunho.pdf'), 'o rascunho apareceu');
});

test('cartão: ficheiro da equipa marcado «Equipa», sem caixa de seleção', () => {
    const html = cardHtml(proc([file({ id: 9, name: 'equipa.pdf', staff_upload: true, status: 'approved', uploaded_by: 'Ana' })]));
    assert.ok(plain(html).includes('Equipa · Ana'), plain(html).slice(0, 600));
    assert.ok(!html.includes('aria-label="Selecionar equipa.pdf"'));
});

test('cartão: botão de fecho segue o `ready`', () => {
    const ok = cardText(proc([file({ status: 'approved' })], { ready: 'approve', missing_required: 0 }));
    assert.ok(ok.includes('Concluir e aprovar'));
    // On top, before the first document (Ricardo, 28/09/2026).
    assert.ok(ok.indexOf('Concluir e aprovar') < ok.indexOf('Caderneta Predial'), 'o fecho tem de vir antes do primeiro documento');
    const missing = cardText(proc([], { missing_required: 2 }));
    assert.strictEqual(missing.split('Faltam').length - 1, 1, 'o «Faltam» não se repete');
    assert.ok(missing.indexOf('Faltam 2 documentos obrigatórios.') > -1 && missing.indexOf('Faltam 2 documentos obrigatórios.') < missing.indexOf('Caderneta Predial'));
    const ret = cardText(proc([file({ status: 'rejected', note: 'x' })], { ready: 'return', rejected: 1 }));
    assert.ok(ret.includes('Devolver ao proprietário'), ret.slice(-600));
    assert.ok(ret.includes('1 documento rejeitado por devolver'));
    // On top, before the first document — not only at the bottom (Ricardo, 28/09/2026).
    const top = ret.indexOf('1 documento rejeitado por devolver');
    assert.ok(top > -1 && top < ret.indexOf('Caderneta Predial'), 'o aviso tem de vir antes do primeiro documento');
    assert.strictEqual(ret.split('Devolver ao proprietário').length - 1, 1, 'um só botão, no aviso de cima');
    assert.strictEqual(ret.split('rejeitado por devolver').length - 1, 1, 'a frase não se repete no fundo');
    assert.ok(!ret.includes('Concluir e aprovar'), 'com rejeições por devolver não há «Concluir»');
});

// The owner always goes through the link (Ricardo, 28/09/2026): outside the
// documents stage, or before the link went out, the round cannot be closed.
test('cartão: «Concluir e aprovar» desativado fora da etapa ou sem o link enviado', () => {
    const concludeDisabled = (html) => /<button[^>]*disabled=""[^>]*>Concluir e aprovar<\/button>/.test(html);
    const ready = { ready: 'approve', missing_required: 0 };

    const inStage = cardHtml(proc([file({ status: 'approved', staff_upload: true })], { ...ready, can_conclude: true }));
    assert.ok(!concludeDisabled(inStage), 'na etapa, com o link enviado, tem de estar ativo');
    assert.ok(plain(inStage).includes('Tudo validado.'));

    const noLink = cardHtml(proc([file({ status: 'approved', staff_upload: true })], { ...ready, can_conclude: false }));
    assert.ok(concludeDisabled(noLink));
    assert.ok(plain(noLink).includes('O pedido ao proprietário ainda não saiu'), plain(noLink).slice(0, 700));

    // Before the stage the card starts collapsed, so the reason is checked on
    // the helper the card uses.
    assert.strictEqual(concludeBlockedReason({ can_conclude: false }, false),
        'Podes adiantar documentos. O pedido ao proprietário sai quando o processo chegar a «Requisição de Documentos do Imóvel», e só aí se concluem.');
    assert.strictEqual(concludeBlockedReason({ can_conclude: true }, false), null);
});

test('cartão: «Seleciona-o» com um documento por validar, «Seleciona-os» com vários', () => {
    const one = cardText({ ...proc([file({ id: 7 })], { pending: 1 }), property_documents_awaiting_review: 1 });
    assert.ok(one.includes('1 documento recebido do proprietário por validar. Seleciona-o e aprova ou rejeita.'), one.slice(0, 900));
    const two = cardText({ ...proc([file({ id: 7 }), file({ id: 8 })], { pending: 2 }), property_documents_awaiting_review: 2 });
    assert.ok(two.includes('2 documentos recebidos do proprietário por validar. Seleciona-os e aprova ou rejeita.'), two.slice(0, 900));
});

test('cartão: «Invalidar» só num ficheiro do proprietário aprovado', () => {
    assert.ok(cardText(proc([file({ status: 'approved' })])).includes('Invalidar'));
    assert.ok(!cardText(proc([file({ status: 'approved', staff_upload: true })])).includes('Invalidar'));
    assert.ok(!cardText(proc([file({ status: 'approved' })], { can_invalidate: false })).includes('Invalidar'));
});

// ------------------------------------------------ 3. what «Remover» warns
const { removalWarning } = await loadModule('Components/RealEstateProcesses/PropertyDocumentsCard.jsx');

test('remover: o único aprovado de um obrigatório avisa que volta a faltar, reabre a ronda e não recua', () => {
    const f = file({ id: 1, name: 'c.pdf', status: 'approved', staff_upload: true });
    const item = { title: 'Caderneta Predial', is_required: true, files: [f] };
    const text = removalWarning(item, f, { approvedRound: true, stage: 'Marketing do Imóvel' });
    assert.ok(text.includes('volta a ficar em falta'), text);
    assert.ok(text.includes('voltar a «Concluir e aprovar»'), text);
    assert.ok(text.includes('não recua de etapa'), text);
    assert.ok(text.includes('não pode ser recuperado'), text);
});

test('remover: com outro aprovado, o documento continua aceite', () => {
    const a = file({ id: 1, status: 'approved' }), b = file({ id: 2, status: 'approved', staff_upload: true });
    const text = removalWarning({ title: 'Caderneta Predial', is_required: true, files: [a, b] }, a, { approvedRound: true });
    assert.ok(text.includes('continua aceite'), text);
    assert.ok(!text.includes('volta a ficar em falta'), text);
});

test('remover: ficheiro do proprietário por validar diz que ele não é avisado', () => {
    const f = file({ id: 3, status: 'pending' });
    const text = removalWarning({ title: 'Certidão', is_required: true, files: [f] }, f, {});
    assert.ok(text.includes('não é avisado'), text);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
