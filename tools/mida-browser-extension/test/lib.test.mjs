import test from 'node:test';
import assert from 'node:assert/strict';
import { loadLib, el, RV, PAGE, CTX } from './helpers.mjs';

const L = loadLib();
const plain = (o) => JSON.parse(JSON.stringify(o)); // vm-realm objects -> this realm

test('only <a href> is clickable: button, input, select, textarea, option, label, div refused', () => {
  for (const tag of ['button', 'input', 'select', 'textarea', 'option', 'label', 'div', 'span', 'form', 'img']) {
    const r = L.clickGuard(el(tag, { href: '/x.aspx' }), { allowPostback: true }, CTX);
    assert.deepEqual(plain(r), { ok: false, error: 'not_a_link' }, tag);
  }
});

test('role="link" on a non-<a> is refused; on an <a> it is clickable', () => {
  assert.equal(L.clickGuard(el('div', { role: 'link', href: '/x' }), {}, CTX).error, 'not_a_link');
  assert.equal(L.clickGuard(el('a', { role: 'link', href: '/x.aspx' }), {}, CTX).ok, true);
});

test('an <a> inside a <form> is clickable (WebForms wraps the page); an <a> inside a control is not', () => {
  const form = el('form', { method: 'post' }, el('body'));
  assert.equal(L.clickGuard(el('a', { href: 'Docs.aspx' }, el('div', {}, form)), {}, CTX).ok, true);
  for (const ctl of ['button', 'select', 'textarea', 'label']) {
    const a = el('a', { href: 'Docs.aspx' }, el(ctl, {}, form));
    assert.equal(L.clickGuard(a, {}, CTX).error, 'not_a_link', ctl);
  }
});

test('<a> without a usable href is not a link; missing element is element_not_found', () => {
  for (const h of [null, '', '#', '#top', 'mailto:x@y.pt', 'tel:123', 'data:text/html,hi', 'ftp://x/y']) {
    assert.equal(L.clickGuard(el('a', h === null ? {} : { href: h }), {}, CTX).error, 'not_a_link', String(h));
  }
  assert.equal(L.clickGuard(null, {}, CTX).error, 'element_not_found');
});

test('javascript: hrefs are refused, including obfuscated and extended ones', () => {
  const bad = [
    'javascript:alert(1)',
    'JavaScript:void(0)',
    ' javascript:__doPostBack("a","b")',
    'java\tscript:__doPostBack(\'a\',\'\')x',
    'javascript:__doPostBack(\'a\',\'\');alert(1)',
    'javascript:__doPostBack(\'a\',\'\'),fetch(1)',
    'javascript:WebForm_DoPostBackWithOptions(new WebForm_PostBackOptions("a", "", true, "", "", false, true))',
    'javascript:__doPostBack(\'a\\\'\',\'\')',
    'javascript:__doPostBack(a,b)',
  ];
  for (const h of bad) {
    assert.equal(L.classifyHref(h, PAGE).kind, null, h);
    assert.equal(L.clickGuard(el('a', { href: h }), { allowPostback: true }, CTX).error, 'not_a_link', h);
  }
});

test('__doPostBack links are kind postback and clickable only with allowPostback === true', () => {
  const h = "javascript:__doPostBack('ctl00$Main$gvApolices','Page$2')";
  assert.deepEqual(plain(L.classifyHref(h, PAGE)), { kind: 'postback', target: 'ctl00$Main$gvApolices', argument: 'Page$2' });
  assert.deepEqual(plain(L.classifyHref("javascript: __doPostBack( 'a' , '' ) ;", PAGE)), { kind: 'postback', target: 'a', argument: '' });
  const a = el('a', { href: h });
  for (const v of [undefined, false, 'true', 1, null]) {
    assert.equal(L.clickGuard(a, { allowPostback: v }, CTX).error, 'postback_not_allowed', String(v));
  }
  assert.equal(L.clickGuard(a, undefined, CTX).error, 'postback_not_allowed');
  const ok = L.clickGuard(a, { allowPostback: true }, CTX);
  assert.deepEqual(plain(ok), { ok: true, kind: 'postback', target: 'ctl00$Main$gvApolices', argument: 'Page$2' });
});

test('href links resolve to absolute URLs, kind href, fragment dropped', () => {
  assert.deepEqual(plain(L.classifyHref('Docs.aspx?id=3#top', PAGE)), { kind: 'href', href: `https://${RV}/Agentes/Docs.aspx?id=3` });
  assert.equal(L.clickGuard(el('a', { href: '/Agentes/Docs.aspx' }), {}, CTX).kind, 'href');
});

test('host check: must be in BOTH the built-in list and the platform list', () => {
  const url = `https://${RV}/x.aspx`;
  assert.equal(L.hostAllowed(url, [RV], [RV]), true);
  assert.equal(L.hostAllowed(url, [RV], []), false);
  assert.equal(L.hostAllowed(url, [], [RV]), false);
  assert.equal(L.hostAllowed(url, [RV], ['other.pt']), false);
  assert.equal(L.hostAllowed('https://evil.pt/', [RV, 'evil.pt'], [RV]), false);
  assert.equal(L.hostAllowed('https://evil.pt/', [RV], [RV, 'evil.pt']), false);
  assert.deepEqual(plain(L.effectiveHosts([RV, 'a.pt'], ['A.PT', RV, 'b.pt'])), [RV, 'a.pt']);
});

test('host check refuses lookalikes, http, credentials in URL, wildcards, non-URLs', () => {
  for (const u of [
    `https://${RV}.evil.com/`, `https://evil.com/${RV}`, `https://x${RV}/`, `http://${RV}/`,
    `https://user:pw@${RV}/`, `https://${RV}@evil.com/`, 'javascript:alert(1)', 'not a url', '', null,
  ]) {
    assert.equal(L.hostAllowed(u, [RV], [RV]), false, String(u));
  }
  assert.deepEqual(plain(L.normalizeHostList(['*.realvidaseguros.pt', ' Online.RealVidaSeguros.pt ', 'a b', 5, RV])), [RV]);
  assert.equal(L.hostAllowed(`https://${RV}./x`, [RV], [RV]), true); // trailing-dot FQDN is the same host
});

test('clicking an href link to an off-list host is refused before anything happens', () => {
  assert.equal(L.clickGuard(el('a', { href: 'https://evil.pt/x' }), {}, CTX).error, 'host_not_allowed');
  assert.equal(L.clickGuard(el('a', { href: `https://${RV}/x` }), {}, { ...CTX, hosts: [] }).error, 'host_not_allowed');
});

test('downloads only on the same allowlisted host as the page', () => {
  assert.equal(L.fetchAllowed(`https://${RV}/Doc.ashx?id=1`, PAGE, [RV], [RV]), true);
  assert.equal(L.fetchAllowed('https://docs.realvidaseguros.pt/a.pdf', PAGE, [RV, 'docs.realvidaseguros.pt'], [RV, 'docs.realvidaseguros.pt']), false);
  assert.equal(L.fetchAllowed(`https://${RV}/a.pdf`, 'https://evil.pt/', [RV], [RV]), false);
  assert.equal(L.fetchAllowed(`https://${RV}/a.pdf`, PAGE, [RV], []), false);
});

test('download results carry basename, size and state only (no path, no bytes)', () => {
  const r = L.downloadResult({
    id: 7, filename: '/home/ana/Transferências/Apolice 123.pdf', fileSize: 2048, bytesReceived: 2048,
    state: 'complete', url: `https://${RV}/Doc.ashx?id=1`, referrer: PAGE,
  });
  assert.deepEqual(plain(r), { filename: 'Apolice 123.pdf', size: 2048, state: 'complete' });
  assert.equal(L.downloadBasename('C:\\Users\\ana\\Downloads\\a.pdf'), 'a.pdf');
  assert.equal(L.downloadResult({ filename: 'x.pdf', fileSize: -1, bytesReceived: 10, state: 'in_progress' }).size, 10);
});

test('snapshot: text collapsed and capped at 6000, link text at 120, at most 150 links', () => {
  const candidates = [];
  for (let i = 0; i < 200; i++) candidates.push({ text: 'x'.repeat(300), rawHref: `/p${i}.aspx` });
  const { snapshot, tagged } = L.assembleSnapshot({
    url: PAGE, title: '  Apólices \n agente ', textParts: ['a  b\n\n', 'y'.repeat(7000)], candidates,
  });
  assert.equal(snapshot.text.length, 6000);
  assert.ok(snapshot.text.startsWith('a b y'));
  assert.equal(snapshot.title, 'Apólices agente');
  assert.equal(snapshot.links.length, 150);
  assert.equal(snapshot.links[0].text.length, 120);
  assert.deepEqual(plain(snapshot.links.map((l) => l.n).slice(0, 3)), [1, 2, 3]);
  assert.equal(tagged.length, 150);
});

test('snapshot: refused links are dropped, kinds and postback marker reported, tags map to candidate index', () => {
  const { snapshot, tagged } = L.assembleSnapshot({
    url: PAGE, title: 't', textParts: [],
    candidates: [
      { text: 'Bad', rawHref: 'javascript:alert(1)' },
      { text: 'Docs', rawHref: 'Docs.aspx' },
      { text: 'Mail', rawHref: 'mailto:a@b.pt' },
      { text: 'Pág. 2', rawHref: "javascript:__doPostBack('gv','Page$2')" },
    ],
  });
  assert.deepEqual(plain(snapshot.links), [
    { n: 1, text: 'Docs', href: `https://${RV}/Agentes/Docs.aspx`, kind: 'href' },
    { n: 2, text: 'Pág. 2', href: 'postback', kind: 'postback', target: 'gv' },
  ]);
  assert.deepEqual(plain(tagged), [{ index: 1, n: 1 }, { index: 3, n: 2 }]);
});

test('snapshot text never comes from form controls, scripts or the overlay', () => {
  for (const tag of ['input', 'textarea', 'select', 'option', 'button', 'script', 'style', 'noscript']) {
    assert.equal(L.isExcludedTextContainer(el('span', {}, el(tag, { type: 'password' }, el('form')))), true, tag);
  }
  assert.equal(L.isExcludedTextContainer(el('div', {}, el('div', { 'data-mida-overlay': '' }))), true);
  assert.equal(L.isExcludedTextContainer(el('td', {}, el('form'))), false);
});

test('bridge accepts only same-window posts from platform origins with source mida-platform', () => {
  const win = {};
  const ok = { source: win, origin: 'https://lf.outsmartis.dev', data: { source: 'mida-platform', id: 'a1', type: 'hello' } };
  assert.deepEqual(plain(L.bridgeAccept(ok, win)), { id: 'a1', type: 'hello' });
  assert.equal(L.bridgeAccept({ ...ok, source: {} }, win), null); // iframe / other window
  assert.equal(L.bridgeAccept({ ...ok, origin: 'https://evil.pt' }, win), null);
  assert.equal(L.bridgeAccept({ ...ok, origin: 'http://lfimovida.pt' }, win), null);
  assert.equal(L.bridgeAccept({ ...ok, data: { ...ok.data, source: 'mida-extension' } }, win), null); // our own reply
  assert.equal(L.bridgeAccept({ ...ok, data: { source: 'mida-platform', type: 'hello' } }, win), null); // no id
  for (const o of ['https://lfimovida.pt', 'https://www.lfimovida.pt']) {
    assert.ok(L.bridgeAccept({ ...ok, origin: o }, win), o);
  }
  for (const o of ['http://localhost:8000', 'http://localhost', 'https://localhost:8000', 'http://127.0.0.1:8000']) {
    assert.equal(L.bridgeAccept({ ...ok, origin: o }, win), null, o);
    assert.equal(L.isPlatformOrigin(o), false, o);
  }
});

test('replies carry the request id; unknown error codes are not passed through', () => {
  assert.deepEqual(plain(L.bridgeReply('a1', { ok: true, result: { v: 1 } })), { source: 'mida-extension', id: 'a1', ok: true, result: { v: 1 } });
  assert.deepEqual(plain(L.bridgeReply(7, { ok: false, error: 'stopped_by_user' })), { source: 'mida-extension', id: 7, ok: false, error: 'stopped_by_user' });
  assert.equal(L.bridgeReply(7, { ok: false, error: '<page text>' }).error, 'bad_request');
  assert.equal(L.bridgeReply(7, undefined).ok, false);
});

test('page-side acceptReply only resolves ids the page sent, once', () => {
  const got = [];
  const pending = new Map([['mine', (d) => got.push(d.id)]]);
  assert.equal(L.acceptReply(pending, { source: 'mida-extension', id: 'other', ok: true }), false);
  assert.equal(L.acceptReply(pending, { source: 'mida-platform', id: 'mine' }), false);
  assert.equal(L.acceptReply(pending, { source: 'mida-extension', id: 'mine', ok: true }), true);
  assert.equal(L.acceptReply(pending, { source: 'mida-extension', id: 'mine', ok: true }), false);
  assert.deepEqual(got, ['mine']);
});

test('command validation', () => {
  const v = (type, payload, id = 'x') => L.validateCommand({ id, type, payload });
  assert.equal(v('hello'), null);
  assert.equal(v('nope'), 'bad_request');
  assert.equal(L.validateCommand({ type: 'hello' }), 'bad_request');
  assert.equal(v('start', { url: PAGE }), 'bad_request');
  assert.equal(v('start', { url: PAGE, hosts: [RV] }), null);
  assert.equal(v('click', { n: '3', hosts: [RV] }), 'bad_request');
  assert.equal(v('click', { n: 0, hosts: [RV] }), 'bad_request');
  assert.equal(v('click', { n: 3, hosts: [RV] }), null);
  assert.equal(v('fetch', { hosts: [RV] }), 'bad_request');
  assert.equal(v('fetch', { url: 'a.pdf', hosts: [RV] }), 'bad_request');
  assert.equal(v('fetch', { n: 2, url: 'a.pdf', hosts: [RV] }), 'bad_request');
  assert.equal(v('fetch', { n: 2, hosts: [RV] }), null);
  assert.equal(v('open', { url: PAGE, hosts: 'x' }), 'bad_request');
  assert.equal(L.validateCommand(null), 'bad_request');
});

test('logger prints status words only; anything else becomes "other"', () => {
  const lines = [];
  const log = L.makeLogger((s) => lines.push(s));
  log('click', 'stopped_by_user');
  log('Apólice 123 de Maria Silva', 'https://x/?nif=123');
  assert.deepEqual(lines, ['[mida] click stopped_by_user', '[mida] other other']);
});

test('snapshot: postback links carry the control id as target, capped at 200; href links have none', () => {
  const id = 'ctl00$Main$grid$ctl02$lnkDocs';
  const long = 'c'.repeat(250);
  const { snapshot } = L.assembleSnapshot({
    url: PAGE, title: 't', textParts: [],
    candidates: [
      { text: 'Docs', rawHref: `javascript:__doPostBack('${id}','')` },
      { text: 'Long', rawHref: `javascript:__doPostBack('${long}','x')` },
      { text: 'Href', rawHref: 'Docs.aspx' },
    ],
  });
  assert.equal(snapshot.links[0].target, id);
  assert.equal(snapshot.links[1].target.length, 200);
  assert.equal('target' in snapshot.links[2], false);
});

test('download match: after the action, allowlisted referrer/final URL, exact href; no fallback', () => {
  const since = Date.parse('2026-11-12T10:00:00.000Z');
  const doc = `https://${RV}/Doc.ashx?id=1`;
  const base = { startTime: '2026-11-12T10:00:01.000Z', referrer: PAGE, url: doc, finalUrl: doc };
  const o = { builtIn: [RV], hosts: [RV], since };
  assert.equal(L.downloadMatches(base, o), true);
  assert.equal(L.downloadMatches(base, { ...o, href: doc }), true);
  assert.equal(L.downloadMatches({ ...base, startTime: '2026-11-12T09:59:57.000Z' }, o), false); // older than the 2 s slack
  assert.equal(L.downloadMatches({ ...base, startTime: '2026-11-12T09:59:59.000Z' }, o), true); // Chrome rounding, within slack
  assert.equal(L.downloadMatches({ ...base, startTime: undefined }, o), false);
  assert.equal(L.downloadMatches({ ...base, referrer: 'https://news.pt/', url: 'https://news.pt/a.pdf', finalUrl: 'https://news.pt/a.pdf' }, o), false);
  assert.equal(L.downloadMatches({ ...base, referrer: '', url: 'blob:x', finalUrl: doc }, o), true); // final URL on host
  assert.equal(L.downloadMatches({ ...base, url: `https://${RV}/Doc.ashx?id=2`, finalUrl: `https://${RV}/Doc.ashx?id=2` }, { ...o, href: doc }), false);
  assert.equal(L.downloadMatches({ ...base, url: doc, finalUrl: `https://${RV}/f/1.pdf` }, { ...o, href: doc }), true); // redirected
  assert.equal(L.downloadMatches(base, { ...o, hosts: [] }), false);
  assert.equal(L.downloadMatches(null, o), false);
});

test('LF-1676: the public Real Vida site is built in; its PDFs download only on an exact href match', () => {
  const WWW = 'www.realvidaseguros.pt';
  assert.deepEqual(plain(L.DEFAULT_HOSTS), [RV, WWW]);
  const page = `https://${WWW}/particulares/seguros-de-vida/real-habitacao`;
  const doc = `https://${WWW}/documentos/0123456789abcdef0123456789abcdef01234567.pdf`;
  assert.equal(L.fetchAllowed(doc, page, [WWW], [WWW]), true);
  assert.equal(L.fetchAllowed(doc, page, [RV, WWW], [RV]), false); // the platform did not send this host
  const since = Date.parse('2026-11-12T10:00:00.000Z');
  const o = { builtIn: [RV, WWW], hosts: [WWW], since, href: doc };
  const item = { startTime: '2026-11-12T10:00:01.000Z', referrer: page, url: doc, finalUrl: doc };
  assert.equal(L.downloadMatches(item, o), true);
  assert.equal(L.downloadMatches({ ...item, url: `https://${WWW}/documentos/other.pdf`, finalUrl: `https://${WWW}/documentos/other.pdf` }, o), false);
});

// #1176 t44 LOW-1: the user-name step of a two-step login is not typeable (no password field on that page yet).
test('#1176: login / user-name / email / NIF fields are never typeable; a plain search is', () => {
  const L2 = loadLib();
  const f = (o) => ({ tag: 'input', type: 'text', autocomplete: '', name: '', id: '', label: '', ...o });
  for (const o of [{ name: 'username' }, { name: 'user' }, { id: 'login' }, { label: 'Utilizador' }, { label: 'E-mail' },
    { name: 'email' }, { label: 'NIF' }, { label: 'Número de contribuinte' }]) {
    assert.equal(L2.fieldTypeable(f(o)), false, JSON.stringify(o));
  }
  for (const o of [{ label: 'Pesquisar produto' }, { name: 'q' }, { label: 'Filtrar por ano' }, { id: 'txtUserSearchBox' }]) {
    assert.equal(L2.fieldTypeable(f(o)), true, JSON.stringify(o));
  }
  assert.equal(L2.fieldTypeable(f({ label: 'Pesquisa', handlers: "__doPostBack('a','')" })), false);
  assert.equal(L2.fieldTypeable(f({ label: 'Pesquisa', handlers: 'filtra(this.value)' })), true);
});
