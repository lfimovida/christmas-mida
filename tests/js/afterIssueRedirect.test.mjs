// LF-1503 (ticket TK-3) — depois de emitir um seguro, ninguém aterra num 404,
// e o Coordenador Nacional volta a ter o cartão «Rever Propostas».
//
// • Depois de emitir, quem decide o destino é o servidor
//   (InsuranceProposalEmissionController::afterIssueRedirect, LF-1756):
//   «Rever Propostas» só quando ReviewProposalsAccess::allows; senão a página
//   inicial. O CCUpload.jsx já não navega por conta própria: um back() para
//   «carregar-cc» com a sessão limpa dava «A sessão da proposta expirou».
// • A página inicial do Nacional pede o cartão (não tem «Área
//   Administrativa»); a do Coordenador não o pede (já o tem lá). O cartão
//   decide por routeAccess.reviewProposals (homepageReviewProposalsCard.test.mjs).
//   Não se renderiza a página inteira: o HomepageLayout precisa de um DOM.
// O lado do servidor (cada papel que emite abre o destino) está em
// tests/Feature/NationalCoordinatorReviewProposalsTest.php.
//
// Run: `node tests/js/afterIssueRedirect.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (rel) => readFileSync(resolve(root, 'resources/js', rel), 'utf8');

test('o servidor escolhe o destino depois de emitir pelo ReviewProposalsAccess', () => {
    const php = readFileSync(resolve(root, 'app/Http/Controllers/InsuranceProposalEmissionController.php'), 'utf8');
    assert.match(php, /ReviewProposalsAccess::allows\(Auth::user\(\)\) \? 'proposal\.review' : 'homepage'/);
    assert.strictEqual((php.match(/return \$this->afterIssueRedirect\(\);/g) || []).length, 2, 'envio real e de treino');
});

test('CCUpload.jsx já não navega depois de emitir (nem para proposal.review fixo)', () => {
    const src = read('Pages/Proposal/Insurances/CCUpload.jsx');
    assert.ok(!/router\.visit\(/.test(src), 'o redirect do servidor já leva ao destino');
    assert.ok(!/proposal\.review/.test(src), 'ainda há um destino fixo no front');
});

test('a página inicial do Nacional pede o cartão; a do Coordenador não', () => {
    assert.match(read('Pages/Homepage/NationalCoordinator.jsx'), /<CoordinatorHomepage auth=\{auth\} userRole=\{userRole\} withReviewProposals \/>/);
    const coordinator = read('Pages/Homepage/Coordinator.jsx');
    assert.match(coordinator, /withReviewProposals = false/);
    assert.match(coordinator, /\{withReviewProposals && <ReviewProposalsCard invertColors \/>\}/);
});
