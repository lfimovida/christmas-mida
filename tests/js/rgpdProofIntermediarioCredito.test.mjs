// LF-1476 — a prova de consentimento RGPD vai para os bancos: a linha 1
// identifica o intermediário de crédito registado (e a gestora atribuída),
// nunca o consultor, que não é intermediário de crédito.
//
// Run: `node tests/js/rgpdProofIntermediarioCredito.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const detail = readFileSync(resolve(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');
const controller = readFileSync(resolve(root, 'app/Http/Controllers/ProcessManagementController.php'), 'utf8');

// O componente da prova, do início da função até à seguinte.
const start = detail.indexOf('function RgpdConsentProofModal(');
const end = detail.indexOf('\nfunction ', start + 1);
const proofModal = detail.slice(start, end === -1 ? undefined : end);

test('o bloco da prova existe e foi isolado', () => {
    assert.ok(start >= 0, 'RgpdConsentProofModal não encontrado');
    assert.match(proofModal, /Prova de consentimento/);
});

test('a prova não desenha o consultor', () => {
    assert.doesNotMatch(proofModal, /consultant_name/);
    // A etiqueta da linha 1.
    assert.doesNotMatch(proofModal, /Consultor Respons[áa]vel:/);
});

// LF-1489 — o texto legal de «Exercício de Direitos» também deixa de mandar o
// titular ao consultor: o pedido vai para a L&F (email) ou pelo link de retirada.
test('o «Exercício de Direitos» não remete para o consultor', () => {
    const at = proofModal.indexOf('Exercício de Direitos:');
    assert.ok(at >= 0, '«Exercício de Direitos» não encontrado na prova');
    const paragraph = proofModal.slice(at, proofModal.indexOf('</p>', at));
    assert.doesNotMatch(paragraph, /consultor/i);
    assert.match(paragraph, /financiamento@lfimovida\.pt/);
    assert.match(paragraph, /link de retirada/);
});

test('a linha 1 é o intermediário de crédito e a gestora atribuída', () => {
    assert.match(proofModal, /1\. Intermediário de Crédito:/);
    assert.match(proofModal, /Liberdade Financeira, Lda/);
    assert.match(proofModal, /Gestora responsável: \$\{proof\.credit_manager_name\}/);
});

test('o controlador não envia o nome do consultor no payload da prova', () => {
    const at = controller.indexOf('$proof = $consent->signed_at ? [');
    assert.ok(at >= 0, 'construção da prova não encontrada');
    const proofPayload = controller.slice(at, controller.indexOf('] : null;', at));
    assert.doesNotMatch(proofPayload, /consultant_name/);
    assert.match(proofPayload, /'credit_manager_name'\s*=>\s*\$creditManagerName/);
});

// LF-1489 — a página pública onde o titular assina diz o mesmo que a prova:
// retirada pelo email de confirmação ou por escrito para financiamento@, sem
// remeter para o consultor.
const consentPage = readFileSync(resolve(root, 'resources/js/Pages/Public/RgpdConsent.jsx'), 'utf8');

test('a página de assinatura não remete os direitos para o consultor', () => {
    const at = consentPage.indexOf('retirar o teu consentimento</span>');
    assert.ok(at >= 0, 'frase da retirada não encontrada');
    const sentence = consentPage.slice(at, consentPage.indexOf('</p>', at));
    assert.doesNotMatch(sentence, /consultor/i);
    assert.match(sentence, /financiamento@lfimovida\.pt/);
    assert.doesNotMatch(consentPage, /contacta o\s+consultor respons[áa]vel/);
});

// LF-1494 — num tipo com documentos em pausa a página não promete um pedido.
test('a página de assinatura não promete documentos num tipo em pausa', () => {
    const at = consentPage.indexOf('Vamos pedir-te estes documentos depois de autorizares.');
    assert.ok(at >= 0);
    assert.match(consentPage.slice(Math.max(0, at - 200), at), /!documentsPaused &&/);
});
