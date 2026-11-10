import assert from 'node:assert/strict';
import test from 'node:test';
import { DEFAULT_HOSTS, isAtDetourUrl, isAtLoginUrl, isSsLoginUrl, resolveHosts } from '../lib/hosts.mjs';
import { logoutUrl, parseDocs } from '../lib/robot.mjs';
import { countPages, isPdf, makeLogger, safeErrorNote, safePath } from '../lib/safe.mjs';
import { makePdf } from './mock-portal.mjs';

test('safePath drops the query and masks long digit runs', () => {
    assert.equal(
        safePath('https://www.portaldasfinancas.gov.pt/pt/consultaCertidao.action?nif=123456789&certidaoId=1'),
        'www.portaldasfinancas.gov.pt/pt/consultaCertidao.action',
    );
    assert.equal(safePath('https://www.seg-social.pt/ptss/fraw/download/123456/20261030_120000_123456.pdf?dswid=3'), 'www.seg-social.pt/ptss/fraw/download/<n>/<n>_<n>_<n>.pdf');
    assert.equal(safePath('not a url'), '<invalid-url>');
});

test('the logger keeps only allowlisted fields', () => {
    const lines = [];
    const log = makeLogger((l) => lines.push(l));
    log('doc', { doc: 'at_irs', status: 'ok', text: 'NOME DO CLIENTE', nif: '123456789', path: 'https://x.pt/a?nif=123456789' });
    const out = JSON.parse(lines[0]);
    assert.equal(out.doc, 'at_irs');
    assert.equal(out.path, 'x.pt/a');
    assert.equal(out.text, undefined);
    assert.equal(out.nif, undefined);
    assert.ok(!lines[0].includes('123456789'));
});

test('error notes never carry the message text', () => {
    const e = new Error('locator resolved to <td>JOÃO SILVA 123456789</td>');
    assert.equal(safeErrorNote(e), 'Error');
    const t = new Error('Timeout 5000ms exceeded');
    t.name = 'TimeoutError';
    assert.equal(safeErrorNote(t), 'timeout');
});

test('PDF checks', () => {
    const pdf = makePdf('x', 3);
    assert.ok(isPdf(pdf));
    assert.equal(countPages(pdf), 3);
    assert.ok(!isPdf(Buffer.from('<html>')));
});

test('login and detour detection from the URL only', () => {
    const h = DEFAULT_HOSTS;
    assert.ok(isAtLoginUrl('https://www.acesso.gov.pt/loginRedirectForm?path=/x&partID=PFIN', h));
    assert.ok(isAtLoginUrl('https://www.acesso.gov.pt/v2/loginForm?partID=M3SV', h));
    assert.ok(!isAtLoginUrl('https://www.acesso.gov.pt/logout?partID=PFIN', h));
    assert.ok(!isAtLoginUrl('https://irs.portaldasfinancas.gov.pt/v2/loginForm', h));
    assert.ok(isSsLoginUrl('https://app.seg-social.pt/sso/login?service=x', h));
    assert.ok(isAtDetourUrl('https://sitfiscal.portaldasfinancas.gov.pt/pessoal/contactos/dadosPessoais', h));
});

test('doc ids, hosts and logout URLs', () => {
    assert.deepEqual(parseDocs('at_irs, at_irs,ss_nao_divida'), ['at_irs', 'ss_nao_divida']);
    assert.equal(parseDocs('all').length, 7);
    assert.throws(() => parseDocs('at_irs,bdp_mapa'), /unknown doc/);
    assert.throws(() => resolveHosts({ evil: 'http://x' }), /unknown host key/);
    assert.equal(logoutUrl('at', h()), 'https://www.acesso.gov.pt/logout?partID=PFIN&path=/pt/fecharSessao.action');
    assert.equal(logoutUrl('ss', h()), 'https://www.seg-social.pt/ptss/caslogout');
    function h() {
        return DEFAULT_HOSTS;
    }
});
