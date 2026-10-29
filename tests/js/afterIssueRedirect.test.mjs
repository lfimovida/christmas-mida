// LF-1503 (ticket TK-3) — depois de emitir um seguro, ninguém aterra num 404,
// e o Coordenador Nacional volta a ter o cartão «Rever Propostas».
//
// • afterIssueRouteName(routeAccess): «Rever Propostas» só quando o servidor
//   diz que a rota deixa entrar (routeAccess.reviewProposals ===
//   ReviewProposalsAccess::allows); senão a página inicial.
// • CCUpload.jsx usa essa função no redirect do onSuccess (antes ia sempre
//   para proposal.review).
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
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (rel) => readFileSync(resolve(root, 'resources/js', rel), 'utf8');

const { afterIssueRouteName } = await import(pathToFileURL(resolve(root, 'resources/js/Utils/afterIssue.js')).href);

test('afterIssueRouteName: «Rever Propostas» só com reviewProposals === true', () => {
    assert.strictEqual(afterIssueRouteName({ reviewProposals: true }), 'proposal.review');
    assert.strictEqual(afterIssueRouteName({ reviewProposals: false }), 'homepage');
    assert.strictEqual(afterIssueRouteName({}), 'homepage');
    assert.strictEqual(afterIssueRouteName(undefined), 'homepage');
    assert.strictEqual(afterIssueRouteName({ reviewProposals: 'true' }), 'homepage');
});

test('CCUpload.jsx redireciona pelo afterIssueRouteName, não para proposal.review fixo', () => {
    const src = read('Pages/Proposal/Insurances/CCUpload.jsx');
    assert.match(src, /import \{ afterIssueRouteName \} from "@\/Utils\/afterIssue";/);
    assert.match(src, /router\.visit\(route\(afterIssueRouteName\(routeAccess\)\)/);
    assert.ok(!/router\.visit\(route\(['"]proposal\.review['"]\)/.test(src), 'ainda há um redirect fixo para proposal.review');
    assert.match(src, /const routeAccess = usePage\(\)\.props\?\.routeAccess;/);
});


test('a página inicial do Nacional pede o cartão; a do Coordenador não', () => {
    assert.match(read('Pages/Homepage/NationalCoordinator.jsx'), /<CoordinatorHomepage auth=\{auth\} userRole=\{userRole\} withReviewProposals \/>/);
    const coordinator = read('Pages/Homepage/Coordinator.jsx');
    assert.match(coordinator, /withReviewProposals = false/);
    assert.match(coordinator, /\{withReviewProposals && <ReviewProposalsCard invertColors \/>\}/);
});
