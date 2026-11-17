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
    const hits = detail.match(/RGPD completo — todos os \{nouns\.many\} assinaram\./g) || [];
    assert.strictEqual(hits.length, 1);
    const start = detail.indexOf('function ProcessStageCard(');
    const end = detail.indexOf('\nfunction ', start + 1);
    assert.ok(detail.slice(start, end).includes('RGPD completo — todos os {nouns.many} assinaram.'));
});

test('a published type whose request never went out offers the first send in the stage card', () => {
    assert.match(detail, /const requestNotSent = !documentsPaused && docsRequestPending && anchorStage === "RGPD enviado";/);
    assert.match(detail, /RGPD completo — o pedido de documentos ainda não saiu\./);
    assert.match(detail, /Enviar pedido de documentos/);
    assert.match(detail, /const docsRequestPending = !proposal\?\.fundingProposal\?\.documents_paused && rgpdAllSigned && !docsRequest\.has_token;/);
});

test('the green notice only shows while the process still sits in «RGPD enviado»', () => {
    assert.match(detail, /const readyToJump = documentsPaused && rgpdComplete && anchorStage === "RGPD enviado";/);
});

// LF-1494 — wording on a company process (Ricardo, 13/10): «titular» meant
// different things; these two places must not keep the private wording.
const docsCard = readFileSync(resolve(root, 'resources/js/Components/ProcessManagement/ClientSubmittedDocsCard.jsx'), 'utf8');

test('«Outros Documentos» asks whose document it is, in plain words', () => {
    assert.match(docsCard, /De que sócio-gerente é o documento/);
    assert.doesNotMatch(docsCard, /\{holderNouns\.One\} do documento/);
});

test('the partner card does not mention a documents request on a company process', () => {
    assert.match(detail, /isCompany \? ' Este sócio-gerente recebe tudo por email\.'/);
});

// LF-1494 — documents paused: the client has no documents page, so «Outros
// Documentos» and «Documentos do Processo» must not say he will see an upload
// (Ricardo, 13/10). The private wording stays for every other type.
test('documents-paused wording in the documents cards, private wording kept', () => {
    assert.match(docsCard, /function useDocumentsPaused\(\)/);
    const internal = docsCard.match(/Documento interno, por agora\./g) || [];
    assert.ok(internal.length >= 3, 'CC notice, category notice and upload dialog');
    assert.match(docsCard, /Neste tipo de financiamento ainda não há pedido de documentos ao cliente\./);
    assert.match(docsCard, /O cliente vai ver este documento\./, 'private processes keep their notice');
    assert.match(docsCard, /categoryId && !isIdentity && !documentsPaused && !docsSubmitted && !docsApproved/);
});
