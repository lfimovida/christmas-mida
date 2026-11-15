// The collectors against the local mock portal, through a real headless
// Chrome attached over CDP (skipped when no Chrome is installed).
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { identityHash, nifHmac } from '../lib/identity.mjs';
import { runRobot } from '../lib/robot.mjs';
import { isPdf, makeLogger, sha256 } from '../lib/safe.mjs';
import { findChrome, launchChrome } from './chrome.mjs';
import { startMockPortal } from './mock-portal.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const TIMEOUTS = { nav: 15_000, element: 5_000, pdf: 10_000, ssoGrace: 1_500 };
const ALL = 'at_irs,at_liquidacao,at_nao_divida,at_domicilio,at_predial_negativa,at_caderneta,ss_nao_divida';

describe('portal robot against the mock portal', { skip: findChrome() ? false : 'no Chrome installed' }, () => {
    let chrome;
    const outs = [];

    before(async () => {
        chrome = await launchChrome();
    });
    after(async () => {
        for (const d of outs) fs.rmSync(d, { recursive: true, force: true });
        if (chrome) await chrome.kill();
    });

    async function run(scenario, docs, opts = {}) {
        const mock = await startMockPortal(scenario);
        const outDir = fs.mkdtempSync(path.join(HERE, '..', '.test-out-'));
        outs.push(outDir);
        const lines = [];
        try {
            const { manifest, browser } = await runRobot({
                cdp: chrome.wsEndpoint,
                docs,
                outDir,
                hosts: mock.hosts,
                timeouts: TIMEOUTS,
                log: makeLogger((l) => lines.push(l)),
                ...opts,
            });
            await browser.close();
            const byDoc = (doc) => manifest.results.filter((r) => r.doc === doc);
            return { manifest, mock, outDir, lines, byDoc };
        } finally {
            await mock.close();
        }
    }

    test('happy path with --allow-issue: every document, each delivery style, logout on both portals', async () => {
        const { manifest, mock, outDir, byDoc } = await run({}, ALL, { allowIssue: true });

        for (const r of manifest.results) assert.equal(r.status, 'ok', `${r.doc}: ${r.status} ${r.note}`);
        assert.equal(byDoc('at_caderneta').length, 2, 'one PDF per property');
        assert.deepEqual(byDoc('at_caderneta').map((r) => r.file), ['at_caderneta_1.pdf', 'at_caderneta_2.pdf']);
        for (const r of manifest.results) {
            const buf = fs.readFileSync(path.join(outDir, r.file));
            assert.ok(isPdf(buf));
            assert.equal(sha256(buf), r.sha256);
        }
        assert.equal(byDoc('at_liquidacao')[0].pages, 2);
        // the most recent IRS year, the existing Domicílio certificate (not a new one)
        assert.equal(mock.state.irsDecl, String(9000 + 2024));
        assert.equal(mock.state.liquidacaoYear, '2024');
        assert.equal(byDoc('at_domicilio')[0].note, 'existing_certificate');
        assert.deepEqual(mock.issued, { N: 1, O: 0, '20': 1, ss: 0 });
        assert.ok(mock.state.atLoggedOut && mock.state.ssLoggedOut, 'logged out of AT and SS');
        assert.equal(mock.state.loginFormPosted, undefined);
        // the manifest carries no personal data from the pages
        const raw = fs.readFileSync(path.join(outDir, 'manifest.json'), 'utf8');
        assert.ok(!raw.includes('999999990') && !raw.includes('CONTRIBUINTE'));
    });

    test('without --allow-issue nothing new is issued; what exists is still fetched', async () => {
        const { byDoc, mock } = await run({ ssDeclarationExpired: true }, ALL);
        assert.deepEqual(mock.issued, { N: 0, O: 0, '20': 0, ss: 0 });
        assert.equal(byDoc('at_nao_divida')[0].status, 'not_available');
        assert.equal(byDoc('at_nao_divida')[0].note, 'issue_not_allowed');
        assert.equal(byDoc('at_predial_negativa')[0].status, 'not_available');
        assert.equal(byDoc('at_domicilio')[0].status, 'ok');
        assert.equal(byDoc('ss_nao_divida')[0].status, 'not_available');
        assert.equal(byDoc('ss_nao_divida')[0].note, 'expired_issue_not_allowed');
        assert.equal(byDoc('at_irs')[0].status, 'ok');
    });

    test('an expired SS declaration is renewed only with --allow-issue (PrimeFaces blocker, attachment download)', async () => {
        const { byDoc, mock } = await run({ ssDeclarationExpired: true, ssBlockerMs: 900 }, 'ss_nao_divida', { allowIssue: true });
        assert.equal(byDoc('ss_nao_divida')[0].status, 'ok');
        assert.equal(mock.issued.ss, 1);
    });

    test('no active Domicílio certificate: issued only with --allow-issue', async () => {
        const off = await run({ domicilioActive: false }, 'at_domicilio');
        assert.equal(off.byDoc('at_domicilio')[0].status, 'not_available');
        assert.equal(off.byDoc('at_domicilio')[0].note, 'no_active_row');
        assert.equal(off.mock.issued.O, 0);
        const on = await run({ domicilioActive: false }, 'at_domicilio', { allowIssue: true });
        assert.equal(on.byDoc('at_domicilio')[0].status, 'ok');
        assert.equal(on.byDoc('at_domicilio')[0].note, 'issued');
        assert.equal(on.mock.issued.O, 1);
    });

    test('the active Domicílio is found through the form, not a direct GET of the list', async () => {
        const { byDoc, mock, lines } = await run({}, 'at_domicilio');
        assert.equal(byDoc('at_domicilio')[0].status, 'ok');
        assert.equal(byDoc('at_domicilio')[0].note, 'existing_certificate');
        assert.equal(mock.state.fetchedExisting, 'O');
        const paths = mock.requests.filter((r) => r.host === 'www').map((r) => r.path);
        assert.ok(paths.includes('/pt/consultaCertidoesForm.action'));
        assert.ok(paths.indexOf('/pt/consultaCertidoesForm.action') < paths.indexOf('/pt/consultaCertidoes.action'));
        const list = lines.map((l) => JSON.parse(l)).find((l) => l.event === 'certificate_list');
        assert.deepEqual([list.rows, list.links, list.matches], [2, 1, 1]); // counts only
    });

    test('the list reached without the form is empty: what the old direct GET got', async () => {
        const mock = await startMockPortal({});
        try {
            const res = await fetch(`${mock.hosts.www}/pt/consultaCertidoes.action?tipoCertidao=&estado=&dataInicial=&dataFinal=&continuarButton=Continuar`);
            assert.ok(!(await res.text()).includes('tipoCertidao=O'));
        } finally {
            await mock.close();
        }
    });

    test('each reason for not reusing a certificate is told apart, with counts only in the logs', async () => {
        const noLink = await run({ domicilioListed: false }, 'at_domicilio');
        assert.equal(noLink.byDoc('at_domicilio')[0].note, 'no_link_of_type');
        const broken = await run({ certListBroken: true }, 'at_domicilio');
        assert.equal(broken.byDoc('at_domicilio')[0].note, 'list_not_shown');
        const expired = await run({ domicilioActive: false }, 'at_domicilio');
        assert.equal(expired.byDoc('at_domicilio')[0].note, 'no_active_row');
        for (const r of [noLink, broken, expired]) {
            assert.equal(r.byDoc('at_domicilio')[0].status, 'not_available');
            assert.equal(r.mock.issued.O, 0);
            const all = r.lines.join('\n');
            assert.ok(!/Activa|Expirada|999999990|C2/.test(all));
        }
    });

    test('AT session expired: login_required, the login page is never touched, SS goes on', async () => {
        const { manifest, mock, byDoc } = await run({ atLoggedIn: false }, ALL, { allowIssue: true });
        assert.equal(byDoc('at_irs')[0].status, 'login_required');
        assert.equal(byDoc('at_irs')[0].note, 'at_login_page');
        for (const d of ['at_liquidacao', 'at_nao_divida', 'at_domicilio', 'at_predial_negativa', 'at_caderneta']) {
            assert.equal(byDoc(d)[0].status, 'login_required');
            assert.equal(byDoc(d)[0].note, 'session_ended_earlier');
        }
        assert.equal(byDoc('ss_nao_divida')[0].status, 'ok');
        assert.equal(mock.state.loginFormPosted, undefined, 'never submitted the login form');
        const acessoRequests = mock.requests.filter((r) => r.host === 'acesso');
        assert.ok(acessoRequests.every((r) => r.method === 'GET'));
        // one visit to the login page (the redirect), then only the logout
        assert.deepEqual(
            acessoRequests.map((r) => r.path),
            ['/loginRedirectForm', '/logout'],
        );
        assert.equal(manifest.results.filter((r) => r.status === 'ok').length, 1);
    });

    test('SS session expired: login_required, nothing clicked', async () => {
        const { byDoc, mock } = await run({ ssLoggedIn: false }, 'ss_nao_divida', { allowIssue: true });
        assert.equal(byDoc('ss_nao_divida')[0].status, 'login_required');
        // the identity check (MED-2) reads the SS home first, which sends an expired session to the login
        assert.equal(byDoc('ss_nao_divida')[0].note, 'ss_login_page');
        assert.ok(mock.requests.every((r) => r.method === 'GET'));
    });

    test('the dadosPessoais detour is not clicked through: straight back to the document URL', async () => {
        const { byDoc, mock } = await run({ dadosPessoaisDetourOnce: true }, 'at_irs');
        assert.equal(byDoc('at_irs')[0].status, 'ok');
        const paths = mock.requests.map((r) => `${r.host}${r.path}`);
        assert.ok(paths.includes('sitfiscal/pessoal/contactos/dadosPessoais'));
        assert.equal(paths.filter((p) => p === 'irs/comprovativo/obterComprovativoForm').length, 2);
    });

    test('unexpected screens stop that document only', async () => {
        const { byDoc, mock } = await run({ irsNoTable: true, predialNegativaRefused: true }, 'at_irs,at_predial_negativa,at_liquidacao', {
            allowIssue: true,
        });
        assert.equal(byDoc('at_irs')[0].status, 'unexpected_screen');
        assert.equal(byDoc('at_predial_negativa')[0].status, 'unexpected_screen');
        assert.equal(byDoc('at_predial_negativa')[0].note, 'after_confirm');
        assert.equal(byDoc('at_liquidacao')[0].status, 'ok');
        assert.equal(mock.issued['20'], 0);
    });

    test('a taxpayer without property: caderneta not_available', async () => {
        const { byDoc } = await run({ properties: [] }, 'at_caderneta');
        assert.equal(byDoc('at_caderneta')[0].status, 'not_available');
        assert.equal(byDoc('at_caderneta')[0].note, 'no_properties');
    });

    test('the AT session ends between two properties: the cadernetas already fetched are kept', async () => {
        const { byDoc, outDir } = await run(
            { properties: [{ predioId: 111 }, { predioId: 222 }, { predioId: 333 }], cadernetasBeforeSessionEnds: 1 },
            'at_caderneta,at_domicilio',
        );
        const cad = byDoc('at_caderneta');
        assert.deepEqual(cad.map((r) => r.status), ['ok', 'login_required']);
        assert.equal(cad[0].file, 'at_caderneta_1.pdf');
        assert.ok(isPdf(fs.readFileSync(path.join(outDir, 'at_caderneta_1.pdf'))));
        // the rest of the AT is not tried on a session that is gone
        assert.equal(byDoc('at_domicilio')[0].status, 'login_required');
        assert.equal(byDoc('at_domicilio')[0].note, 'session_ended_earlier');
    });

    test('logs carry no page text, no NIF, no query strings', async () => {
        const { lines } = await run({}, ALL, { allowIssue: true });
        const all = lines.join('\n');
        assert.ok(lines.length > 10);
        assert.ok(!all.includes('999999990'));
        assert.ok(!all.includes('CONTRIBUINTE'));
        assert.ok(!all.includes('?'), 'no query strings');
        assert.ok(!/Regularizada|CONFIRMADO|Dados de Contacto|Identifica/.test(all), 'no page text');
    });
    // MED-2 (review of #805): the account logged in on the portal must be the holder's
    const KEY = 'k'.repeat(32);
    for (const portal of ['at', 'ss']) {
        const docs = portal === 'at' ? 'at_irs,at_domicilio' : 'ss_nao_divida';
        test(portal.toUpperCase() + ': another taxpayer logged in: nothing is fetched, status identity_mismatch, no NIF anywhere', async () => {
            const { manifest, mock, lines, outDir } = await run({ nif: '123456789' }, docs, { allowIssue: true, identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
            assert.ok(manifest.results.length > 0);
            for (const r of manifest.results) assert.equal(r.status, 'identity_mismatch', r.doc);
            assert.deepEqual(fs.readdirSync(outDir).filter((n) => n.endsWith('.pdf')), [], 'no document saved');
            assert.deepEqual(mock.issued, { N: 0, O: 0, '20': 0, ss: 0 });
            const all = lines.join('\n') + JSON.stringify(manifest);
            assert.ok(!all.includes('123456789') && !all.includes('999999990'), 'no NIF in logs or manifest');
            assert.equal(manifest.identity[portal], identityHash(manifest.identity.salt, '123456789'));
        });
        test(portal.toUpperCase() + ': the holder logged in: fetched, the manifest carries the salted hash', async () => {
            const { manifest } = await run({}, docs, { allowIssue: true, identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
            for (const r of manifest.results) assert.equal(r.status, 'ok', r.doc);
            assert.equal(manifest.identity[portal], identityHash(manifest.identity.salt, '999999990'));
        });
    }
    // LF-1560, first live run (05/11/2026): the real AT form shows the NIF only as text after «Nº Contribuinte:»
    test('AT: the NIF in the old hidden form field is still read', async () => {
        const { manifest } = await run({ atNifMarkup: 'input' }, 'at_domicilio', { allowIssue: true, identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
        assert.equal(manifest.results[0].status, 'ok');
    });
    test('AT: the NIF line filled in after load is waited for', async () => {
        const { manifest } = await run({ atNifDelayMs: 1500 }, 'at_domicilio', { allowIssue: true, identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
        assert.equal(manifest.results[0].status, 'ok');
    });
    // LF-1560, live run 05/11/2026: after «Confirmar» the robot saw no «Obter» on emissaoCertidao.action
    test('AT issue: an «Obter» that is not shown is still clicked', async () => {
        const { manifest, mock } = await run({ issueObter: 'hidden' }, 'at_nao_divida', { allowIssue: true, identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
        assert.equal(manifest.results[0].status, 'ok');
        assert.equal(mock.issued.N, 1);
    });
    test('AT issue: no «Obter» on the issue page → the new certificate is taken from «Consultar Certidões»', async () => {
        const { manifest, lines } = await run({ issueObter: 'missing' }, 'at_nao_divida', { allowIssue: true, identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
        assert.equal(manifest.results[0].status, 'ok');
        const seen = lines.find((l) => l.includes('"issue_page"'));
        assert.ok(seen, 'what the page had is logged');
        // through the logger's allowed fields: the address (no query) and form names, no page text
        assert.match(seen, /"path":"[^"]*\/pt\/emissaoCertidao\.action"/);
        assert.match(seen, /"reason":"forms=pesquisa;obterBtn_in_html=0;frames=0"/);
        assert.match(seen, /"count":0/);
    });
    test('AT certificate form without a NIF: identity_unknown, nothing issued (fail closed)', async () => {
        const { manifest, mock } = await run({ atNifMarkup: 'none' }, 'at_domicilio', { allowIssue: true, identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
        assert.equal(manifest.results[0].status, 'identity_unknown');
        assert.deepEqual(mock.issued, { N: 0, O: 0, '20': 0, ss: 0 });
    });
    test('SS home without a readable NIF: identity_unknown, nothing fetched (fail closed)', async () => {
        const { manifest } = await run({ nif: '' }, 'ss_nao_divida', { identityKey: KEY, expectNifHmac: nifHmac(KEY, '999999990') });
        assert.equal(manifest.results[0].status, 'identity_unknown');
    });
});
