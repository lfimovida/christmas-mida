// LF-100716 (TOConline, 13/11) — single-page apps: a snapshot reads OPEN shadow
// roots (capped; closed roots stay invisible) and hash-route links («#/faturas»)
// become followable links. Still only <a href>: no buttons, typing or submit.
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { loadLib, el, src } from './helpers.mjs';

const L = loadLib();
const TOC = 'https://app.toconline.pt/';
const WEBCTX = { pageUrl: `${TOC}#/inicio`, web: true, allow: ['app.toconline.pt'] };

// ------------------------------------------------------------- fake DOM
// Elements: {tag, attrs, children, text, shadow: [children] (open), closed: [children]}.
// querySelectorAll on a root walks its own tree only (never into a shadow root), like the DOM.

function build(spec, parent, parentNode) {
  const attrs = { ...(spec.attrs || {}) };
  const e = {
    tagName: spec.tag.toUpperCase(), parentElement: parent, parentNode: parentNode || parent, isConnected: true,
    getAttribute: (k) => (k in attrs ? attrs[k] : null), setAttribute: (k, v) => { attrs[k] = String(v); },
    removeAttribute: (k) => { delete attrs[k]; }, getClientRects: () => [1],
    scrollIntoView() {}, getBoundingClientRect: () => ({ left: 0, top: 0, width: 10, height: 10 }), innerText: spec.text || '',
    shadowRoot: null, children: [], texts: [], events: [],
    // LF-100715: a field's value is only ever WRITTEN by typeInto (the snapshot never reads it).
    value: spec.value, dispatchEvent(ev) { this.events.push(ev.type); return true; },
  };
  if (spec.text) e.texts.push({ nodeValue: spec.text, parentElement: e });
  e.children = (spec.children || []).map((c) => build(c, e));
  if (spec.shadow) e.shadowRoot = makeRoot(spec.shadow, e);
  if (spec.closed) makeRoot(spec.closed, e); // attached but closed: el.shadowRoot stays null
  return e;
}

function makeRoot(children, host) {
  const root = { host, kids: [] };
  root.kids = children.map((c) => build(c, null, root));
  root.querySelectorAll = (sel) => select(root.kids, sel);
  return root;
}

function walk(list, out) { for (const e of list) { out.push(e); walk(e.children, out); } return out; }

function select(kids, sel) {
  const all = walk(kids, []);
  const r = sel === '*' ? all : sel === 'a[href]' ? all.filter((e) => e.tagName === 'A' && e.getAttribute('href') !== null)
    : sel === '[data-mida-n]' ? all.filter((e) => e.getAttribute('data-mida-n') !== null)
    : sel === '[data-mida-f]' ? all.filter((e) => e.getAttribute('data-mida-f') !== null)
    : sel === 'input' ? all.filter((e) => e.tagName === 'INPUT') : [];
  r.forEach = Array.prototype.forEach;
  return r;
}

function fakeDocument(bodyChildren, url = `${TOC}#/inicio`) {
  const doc = makeRoot([{ tag: 'body', children: bodyChildren }], null);
  delete doc.host;
  doc.body = doc.kids[0];
  doc.documentElement = doc.body;
  doc.title = 'TOConline';
  doc.createTreeWalker = (root) => {
    const nodes = walk(root === doc.body ? [doc.body] : root.kids, []).flatMap((e) => e.texts);
    let i = 0;
    return { nextNode: () => nodes[i++] || null };
  };
  doc.createElement = () => ({ setAttribute() {}, style: {}, isConnected: true, remove() {},
    attachShadow: () => ({ set innerHTML(v) {}, querySelector: () => ({ addEventListener() {}, style: {} }) }) });
  doc.body.appendChild = () => {};
  return { doc, location: { href: url, assign: (u) => { assigned.push(u); } } };
}
const assigned = [];

function runDriver(bodyChildren, url) {
  const { doc, location } = fakeDocument(bodyChildren, url);
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    chrome: { runtime: { sendMessage() {} } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  ctx.MidaLib.LIMITS.cursorMs = 0;
  vm.runInContext(src('driver.js'), ctx);
  return { snap: JSON.parse(JSON.stringify(ctx.__midaDriver.snapshot())), driver: ctx.__midaDriver, doc };
}

const APP = [
  { tag: 'p', text: 'Texto do documento' },
  { tag: 'toc-app', shadow: [
    { tag: 'nav', children: [{ tag: 'a', attrs: { href: '#/faturas' }, text: 'Faturas' }] },
    { tag: 'p', text: 'Painel da empresa' },
    { tag: 'toc-list', shadow: [
      { tag: 'a', attrs: { href: '#/faturas/2026-10' }, text: 'Outubro' },
      { tag: 'span', text: 'Lista interna' },
    ] },
    { tag: 'toc-secret', closed: [{ tag: 'a', attrs: { href: '#/segredo' }, text: 'Fechado' }, { tag: 'span', text: 'Texto fechado' }] },
    { tag: 'button', shadow: [{ tag: 'a', attrs: { href: '#/dentro-do-botao' }, text: 'No botão' }] },
  ] },
];

// ------------------------------------------------------------- shadow roots

test('snapshot: text and <a href> inside nested OPEN shadow roots are read; a CLOSED root is not', () => {
  const { snap } = runDriver(APP);
  assert.deepEqual(snap.links.map((l) => l.text), ['Faturas', 'Outubro']);
  assert.deepEqual(snap.links.map((l) => l.href), [`${TOC}#/faturas`, `${TOC}#/faturas/2026-10`]);
  for (const t of ['Texto do documento', 'Painel da empresa', 'Lista interna']) assert.ok(snap.text.includes(t), t);
  assert.ok(!snap.text.includes('Texto fechado'), 'closed root stays invisible');
  assert.ok(!snap.text.includes('No botão'), 'a link inside a control (crossing the shadow host) is neither text nor a link');
});

test('openRoots: nested open roots found, closed ignored; depth, root and element caps', () => {
  const { doc } = fakeDocument(APP);
  const r = L.openRoots(doc);
  assert.equal(r.roots.length, 4, 'document + toc-app + toc-list + button');
  assert.equal(r.capped, false);

  // Depth: a chain of 12 nested roots stops at LIMITS.shadowDepth.
  let spec = { tag: 'x-leaf' };
  for (let i = 0; i < 12; i++) spec = { tag: 'x-n', shadow: [spec] };
  const deep = L.openRoots(fakeDocument([spec]).doc);
  assert.equal(deep.roots.length, 1 + L.LIMITS.shadowDepth);
  assert.equal(deep.capped, true);

  // Roots: 300 sibling components stop at LIMITS.shadowRoots.
  const many = L.openRoots(fakeDocument(Array.from({ length: 300 }, () => ({ tag: 'x-c', shadow: [{ tag: 'span' }] }))).doc);
  assert.equal(many.roots.length, L.LIMITS.shadowRoots);
  assert.equal(many.capped, true);

  // Elements scanned.
  const big = L.openRoots(fakeDocument(Array.from({ length: L.LIMITS.shadowElements + 10 }, () => ({ tag: 'i' }))).doc);
  assert.equal(big.capped, true);
});

test('parentOf crosses a shadow root to its host (controls and our overlay still seen)', () => {
  const { doc } = fakeDocument(APP);
  const button = L.openRoots(doc).roots.flatMap((r) => walk(r.kids, [])).find((e) => e.tagName === 'BUTTON');
  const a = button.shadowRoot.kids[0];
  assert.equal(L.parentOf(a), button);
  assert.equal(L.clickGuard(a, {}, WEBCTX).error, 'not_a_link');
  const overlay = el('div', { 'data-mida-overlay': '' });
  const inner = { tagName: 'SPAN', parentElement: null, parentNode: { host: overlay }, getAttribute: () => null };
  assert.equal(L.isExcludedTextContainer(inner), true);
});

// ------------------------------------------------------------- hash routes

test('classifyHref: hash routes keep the route and resolve to the same-host URL; other fragments do not', () => {
  const page = `${TOC}#/inicio`;
  assert.deepEqual({ ...L.classifyHref('#/faturas', page) }, { kind: 'href', href: `${TOC}#/faturas` });
  assert.deepEqual({ ...L.classifyHref('#!/faturas', page) }, { kind: 'href', href: `${TOC}#!/faturas` });
  assert.deepEqual({ ...L.classifyHref('/app#/faturas', page) }, { kind: 'href', href: `${TOC}app#/faturas` });
  assert.equal(L.classifyHref('/doc.pdf#page=2', page).href, `${TOC}doc.pdf`, 'a non-route fragment is dropped');
  for (const h of ['#', '#top', '#faturas']) assert.equal(L.classifyHref(h, page).kind, null, h);
});

test('clickGuard: a same-host hash route is followable; another host by hash route is refused by the host rules', () => {
  const g = L.clickGuard(el('a', { href: '#/faturas' }), {}, WEBCTX);
  assert.equal(g.ok, true);
  assert.equal(g.href, `${TOC}#/faturas`);
  // List mode: only the listed hosts.
  assert.equal(L.clickGuard(el('a', { href: 'https://outro.example.pt/#/x' }), {}, { pageUrl: `${TOC}#/inicio`, builtIn: ['app.toconline.pt'], hosts: ['app.toconline.pt'] }).error, 'host_not_allowed');
  // Whole web: the denylist still applies to the resolved URL.
  for (const h of ['https://lf.outsmartis.dev/#/admin', 'https://192.168.1.1/#/x', 'https://www.cgd.pt/#/conta']) {
    assert.equal(L.clickGuard(el('a', { href: h }), {}, WEBCTX).error, 'host_not_allowed', h);
  }
});

test('driver click on a hash route: location.assign of the absolute same-host URL, nothing else', async () => {
  const { driver, snap } = runDriver(APP);
  assigned.length = 0;
  const n = snap.links.find((l) => l.text === 'Faturas').n;
  const r = await driver.click(n, {}, { web: true, allow: ['app.toconline.pt'] });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.deepEqual(assigned, [`${TOC}#/faturas`]);
});

// ------------------------------------------------------------- the person takes the tab back

test('pause watch: listens on WINDOW in the capture phase, so a page stopPropagation on document cannot hide a real input', () => {
  const { doc, location } = fakeDocument([{ tag: 'p', text: 'x' }]);
  const onWindow = [];
  const onDocument = [];
  const sent = [];
  doc.addEventListener = (type, fn, capture) => onDocument.push({ type, fn, capture });
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    window: { addEventListener: (type, fn, capture) => onWindow.push({ type, fn, capture }) },
    chrome: { runtime: { sendMessage: (m) => sent.push(m) } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  vm.runInContext(src('driver.js'), ctx);
  ctx.__midaDriver.showOverlay();

  assert.deepEqual(onWindow.map((l) => [l.type, l.capture]), [['pointerdown', true], ['keydown', true], ['submit', true]]);
  assert.deepEqual(onDocument, [], 'nothing on document: a page capture listener on window/document would run first there');

  const down = onWindow[0].fn;
  down({ isTrusted: false, composedPath: () => [] });
  assert.deepEqual(sent, [], 'a synthetic event never pauses');
  down({ isTrusted: true, composedPath: () => [] });
  assert.deepEqual(sent.map((m) => m.kind), ['driver-pause']);
  assert.equal(typeof sent[0].pause, 'string', 'the notice carries the pause id');
});

// ------------------------------------------------------------- LF-100715: fields, login, typing, no submit

const FORM = [
  { tag: 'p', text: 'Pesquisa de produtos' },
  { tag: 'input', attrs: { type: 'search', 'aria-label': 'Pesquisar produto' }, value: 'SEGREDO-VALOR-1' },
  { tag: 'input', attrs: { type: 'text', name: 'cardnumber', placeholder: 'Número do cartão' }, value: '4111111111111111' },
  { tag: 'input', attrs: { type: 'text', autocomplete: 'billing cc-number', placeholder: 'Pagamento' } },
  { tag: 'input', attrs: { type: 'text', autocomplete: 'one-time-code', placeholder: 'Código' } },
  { tag: 'input', attrs: { type: 'email', placeholder: 'Email' } },
  { tag: 'input', attrs: { type: 'text', placeholder: 'Desligado', disabled: '' } },
  { tag: 'input', attrs: { placeholder: 'Filtrar por ano' }, value: 'SEGREDO-VALOR-2' },
];

function driverOn(body) {
  const { doc, location } = fakeDocument(body);
  const onWindow = [];
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    Event: class { constructor(type, o) { this.type = type; this.bubbles = !!(o && o.bubbles); } },
    window: { addEventListener: (type, fn, capture) => onWindow.push({ type, fn, capture }), innerHeight: 800, scrollBy() {} },
    chrome: { runtime: { sendMessage() {} } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  ctx.MidaLib.LIMITS.cursorMs = 0;
  vm.runInContext(src('driver.js'), ctx);
  return { driver: ctx.__midaDriver, doc, onWindow, inputs: walk(doc.kids, []).filter((e) => e.tagName === 'INPUT') };
}

test('LF-100715 snapshot: typeable fields listed by label and kind, NEVER a value; card, cc-*, one-time-code, email and disabled left out', () => {
  const { driver } = driverOn(FORM);
  const snap = JSON.parse(JSON.stringify(driver.snapshot()));
  assert.deepEqual(snap.fields, [{ f: 1, label: 'Pesquisar produto', type: 'search' }, { f: 2, label: 'Filtrar por ano', type: 'text' }]);
  assert.equal(snap.login, false);
  const all = JSON.stringify(snap);
  for (const secret of ['SEGREDO-VALOR', '4111111111111111', 'cart', 'Pagamento', 'Código']) assert.ok(!all.includes(secret), secret);
});

test('LF-100715 snapshot: a visible password field marks the page as a login (and the field is never listed)', () => {
  const { driver } = driverOn([{ tag: 'input', attrs: { type: 'text', name: 'user', placeholder: 'Utilizador' } },
    { tag: 'input', attrs: { type: 'password', name: 'pw' }, value: 'hunter2' }]);
  const snap = JSON.parse(JSON.stringify(driver.snapshot()));
  assert.equal(snap.login, true);
  // #1176 t44 LOW-1: the user-name field of a login form is not typeable either (two-step logins).
  assert.deepEqual(snap.fields.map((f) => f.label), []);
  assert.ok(!JSON.stringify(snap).includes('hunter2'));
});

test('LF-100715 typeInto: writes field f of the last snapshot + an input event only; never change, a key or a submit', async () => {
  const { driver, inputs } = driverOn(FORM);
  driver.snapshot();
  const ctx = { builtIn: [], hosts: [], web: true, allow: [] };
  const r = await driver.typeInto(1, 'Real Habitação', ctx);
  assert.deepEqual(JSON.parse(JSON.stringify(r)), { ok: true });
  assert.equal(inputs[0].value, 'Real Habitação');
  // #1176 t3z: no 'change': a WebForms AutoPostBack onchange would form.submit() (no submit event to cancel).
  assert.deepEqual(inputs[0].events, ['input']);
  assert.equal((await driver.typeInto(9, 'x', ctx)).error, 'field_not_found');
  assert.equal((await driver.typeInto(1, 'a\nb', ctx)).error, 'text_not_allowed');
});

test('LF-100715 typeInto: a field the page turned into a password (or a card field) after the snapshot is refused', async () => {
  const { driver, inputs } = driverOn(FORM);
  driver.snapshot();
  inputs[0].setAttribute('type', 'password');
  const r = await driver.typeInto(1, 'abc', { builtIn: [], hosts: [], web: true, allow: [] });
  assert.equal(r.error, 'field_not_allowed');
  assert.equal(inputs[0].value, 'SEGREDO-VALOR-1', 'untouched');
  inputs[6].setAttribute('name', 'cvv');
  assert.equal((await driver.typeInto(2, 'abc', { builtIn: [], hosts: [], web: true, allow: [] })).error, 'field_not_allowed');
});

test('LF-100715 submit guard: a form submit is cancelled while Mida controls the tab; after the person pauses it goes through', () => {
  const { driver, onWindow } = driverOn(FORM);
  driver.showOverlay();
  const submit = onWindow.find((l) => l.type === 'submit').fn;
  const ev = () => ({ isTrusted: false, prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; } });
  const a = ev();
  submit(a);
  assert.equal(a.prevented && a.stopped, true, 'a page script submit is cancelled');
  onWindow.find((l) => l.type === 'pointerdown').fn({ isTrusted: true, composedPath: () => [] });
  const b = ev();
  submit(b);
  assert.equal(b.prevented, false, 'the person took the tab back: their submit is theirs');
});

test('pause watch (t3z M4): a real click on the banner\'s own buttons is not «the person» and never pauses; setPaused toggles «Continuar»', () => {
  const { doc, location } = fakeDocument([{ tag: 'p', text: 'x' }]);
  const onWindow = [];
  const sent = [];
  const parts = {};
  let host = null;
  const make = doc.createElement;
  doc.createElement = () => {
    host = make();
    host.attachShadow = () => ({ set innerHTML(v) {}, querySelector: (sel) => (parts[sel] = parts[sel] || { addEventListener() {}, style: {}, hidden: true, textContent: '' }) });
    return host;
  };
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    window: { addEventListener: (type, fn, capture) => onWindow.push({ type, fn, capture }) },
    chrome: { runtime: { sendMessage: (m) => sent.push(m) } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  vm.runInContext(src('driver.js'), ctx);
  ctx.__midaDriver.showOverlay();
  const [down, key] = onWindow.map((l) => l.fn);

  down({ isTrusted: true, composedPath: () => [{}, host, doc.body] });
  key({ isTrusted: true, composedPath: () => [host] });
  assert.deepEqual(sent, [], 'a click or key inside the banner (e.g. «Continuar») does not pause again');
  assert.equal(parts['.resume'].hidden, true);

  down({ isTrusted: true, composedPath: () => [doc.body] });
  assert.deepEqual(sent.map((m) => m.kind), ['driver-pause'], 'a real click on the page pauses');
  assert.equal(parts['.resume'].hidden, false, '«Continuar» shows while paused');
  assert.match(parts['.msg'].textContent, /em pausa/);

  ctx.__midaDriver.setPaused(false);
  assert.equal(parts['.resume'].hidden, true, '«Continuar» hides again when Mida resumes');
  assert.match(parts['.msg'].textContent, /a controlar/);
});

// ------------------------------------------------------------- #1176 t3z: AutoPostBack fields
const AUTOPOSTBACK = 'javascript:setTimeout(\'__doPostBack(\\\'ctl00$Main$txtPesquisa\\\',\\\'\\\')\', 0)';

test('#1176 (t3z): a field with an inline postback/submit handler is never listed', () => {
  const { driver } = driverOn([
    { tag: 'input', attrs: { type: 'text', placeholder: 'Pesquisa apólice', onchange: AUTOPOSTBACK } },
    { tag: 'input', attrs: { type: 'text', placeholder: 'Filtro', onkeyup: 'this.form.submit()' } },
    { tag: 'input', attrs: { type: 'text', placeholder: 'Ano', oninput: 'filtra(this.value)' } },
  ]);
  const snap = JSON.parse(JSON.stringify(driver.snapshot()));
  assert.deepEqual(snap.fields.map((f) => f.label), ['Ano'], 'a plain oninput filter stays; postback/submit handlers go');
});

test('#1176 (t3z): a field that gets a postback handler after the snapshot is refused at type time, nothing typed', async () => {
  const { driver, inputs } = driverOn([{ tag: 'input', attrs: { type: 'text', placeholder: 'Pesquisa apólice' } }]);
  driver.snapshot();
  inputs[0].setAttribute('onchange', AUTOPOSTBACK);
  const r = await driver.typeInto(1, 'Real Habitação', { builtIn: [], hosts: [], web: true, allow: [] });
  assert.equal(r.error, 'field_not_allowed');
  assert.deepEqual(inputs[0].events || [], []);
});

test('LF-100714 (Vitor 1): a real input during the cursor animation stops the click and the download; after «Continuar» they work again', async () => {
  const { doc, location } = fakeDocument(APP);
  const onWindow = [];
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    window: { addEventListener: (type, fn, capture) => onWindow.push({ type, fn, capture }) },
    chrome: { runtime: { sendMessage() {} } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  ctx.MidaLib.LIMITS.cursorMs = 60;
  vm.runInContext(src('driver.js'), ctx);
  const driver = ctx.__midaDriver;
  const n = JSON.parse(JSON.stringify(driver.snapshot())).links.find((l) => l.text === 'Faturas').n;
  const personClicks = () => setTimeout(() => onWindow[0].fn({ isTrusted: true, composedPath: () => [doc.body] }), 15);
  const opts = { web: true, allow: ['app.toconline.pt'] };

  assigned.length = 0;
  personClicks();
  const refused = await driver.click(n, {}, opts);
  assert.equal(refused.error, 'paused');
  assert.equal(typeof refused.pause, 'string', 'the refusal names its pause');
  assert.deepEqual(assigned, [], 'location.assign never ran');

  driver.setPaused(false);
  personClicks();
  assert.equal((await driver.resolveDownload(n, {}, opts)).error, 'paused', 'download prepared during a pause is refused');

  driver.setPaused(false);
  const r = await driver.click(n, {}, opts);
  assert.equal(r.ok, true, 'after «Continuar» the click works');
  assert.deepEqual(assigned, [`${TOC}#/faturas`]);
});

test('LF-100714 (Vitor) × LF-100715: typeInto with a pause during the cursor animation types nothing', async () => {
  const { driver, inputs, onWindow, doc } = driverOn(FORM);
  driver.snapshot();
  driver.showOverlay();
  const ctx = { builtIn: [], hosts: [], web: true, allow: [] };
  const before = inputs[0].value;
  const typing = driver.typeInto(1, 'Real Habitação', ctx);
  onWindow.find((l) => l.type === 'pointerdown').fn({ isTrusted: true, composedPath: () => [doc.body] });
  assert.equal((await typing).error, 'paused');
  assert.equal(inputs[0].value, before, 'the field keeps its value: nothing typed');
  assert.deepEqual(inputs[0].events || [], [], 'no input event');
});

test('LF-100714 (Vitor re-test 1): «Continuar» BEFORE the cursor animation ends still cancels the prepared click and download', async () => {
  const { doc, location } = fakeDocument(APP);
  const onWindow = [];
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    window: { addEventListener: (type, fn, capture) => onWindow.push({ type, fn, capture }) },
    chrome: { runtime: { sendMessage() {} } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  ctx.MidaLib.LIMITS.cursorMs = 80;
  vm.runInContext(src('driver.js'), ctx);
  const driver = ctx.__midaDriver;
  driver.showOverlay();
  const n = JSON.parse(JSON.stringify(driver.snapshot())).links.find((l) => l.text === 'Faturas').n;
  const opts = { web: true, allow: ['app.toconline.pt'] };
  // Vitor's sequence: Mida starts the action; the person clicks the page; then presses «Continuar»; the animation ends.
  const pauseThenResume = () => {
    setTimeout(() => onWindow.find((l) => l.type === 'pointerdown').fn({ isTrusted: true, composedPath: () => [doc.body] }), 15);
    setTimeout(() => driver.setPaused(false), 35);
  };
  assigned.length = 0;
  pauseThenResume();
  assert.equal((await driver.click(n, {}, opts)).error, 'paused');
  assert.deepEqual(assigned, [], 'the click prepared before the pause was not made');
  pauseThenResume();
  assert.equal((await driver.resolveDownload(n, {}, opts)).error, 'paused', 'nor the download');
  const r = await driver.click(n, {}, opts);
  assert.equal(r.ok, true, 'a NEW action after «Continuar» works');
  assert.deepEqual(assigned, [`${TOC}#/faturas`]);
});

test('LF-100714 (Vitor re-test 1) × LF-100715: «Continuar» before the animation ends still types nothing', async () => {
  const { driver, inputs, onWindow, doc } = driverOn(FORM);
  driver.snapshot();
  driver.showOverlay();
  const before = inputs[0].value;
  const ctx = { builtIn: [], hosts: [], web: true, allow: [] };
  const typing = driver.typeInto(1, 'Real Habitação', ctx);
  onWindow.find((l) => l.type === 'pointerdown').fn({ isTrusted: true, composedPath: () => [doc.body] });
  driver.setPaused(false); // «Continuar» at once, while the cursor is still moving
  assert.equal((await typing).error, 'paused');
  assert.equal(inputs[0].value, before, 'the pending text was not typed');
  assert.deepEqual(inputs[0].events || [], []);
});

test('LF-100714 (Vitor 2nd re-test 1): the refusal and the «Continuar» message carry the SAME pause id as the notice; a new pause gets a new id', async () => {
  const { doc, location } = fakeDocument(APP);
  const onWindow = [];
  const sent = [];
  const parts = {};
  const make = doc.createElement;
  doc.createElement = () => {
    const host = make();
    host.attachShadow = () => ({ set innerHTML(v) {}, querySelector: (sel) => (parts[sel] = parts[sel] || { addEventListener(t, f) { this.fn = f; }, style: {}, hidden: true, textContent: '' }) });
    return host;
  };
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    window: { addEventListener: (type, fn, capture) => onWindow.push({ type, fn, capture }) },
    chrome: { runtime: { sendMessage: (m) => sent.push(JSON.parse(JSON.stringify(m))) } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  ctx.MidaLib.LIMITS.cursorMs = 60;
  vm.runInContext(src('driver.js'), ctx);
  const driver = ctx.__midaDriver;
  driver.showOverlay();
  const n = JSON.parse(JSON.stringify(driver.snapshot())).links.find((l) => l.text === 'Faturas').n;
  const opts = { web: true, allow: ['app.toconline.pt'] };
  const clicking = driver.click(n, {}, opts);
  setTimeout(() => onWindow.find((l) => l.type === 'pointerdown').fn({ isTrusted: true, composedPath: () => [doc.body] }), 15);
  const refused = await clicking;
  parts['.resume'].fn({ isTrusted: true });
  assert.deepEqual(sent.map((m) => m.kind), ['driver-pause', 'driver-resume']);
  assert.equal(refused.pause, sent[0].pause, 'reply id = notice id');
  assert.equal(sent[1].pause, sent[0].pause, '«Continuar» id = notice id');
  onWindow.find((l) => l.type === 'pointerdown').fn({ isTrusted: true, composedPath: () => [doc.body] });
  assert.notEqual(sent[2].pause, sent[0].pause, 'a new pause, a new id');
  // The worker re-showing a pause on a new page passes its id: «Continuar» there resolves the same pause.
  driver.setPaused(false);
  driver.setPaused(true, 'p-from-worker');
  parts['.resume'].fn({ isTrusted: true });
  assert.equal(sent.at(-1).pause, 'p-from-worker');
});

// ------------------------------------------------------------- Vitor 17/11 (#1176 FAIL): «Parar» and late field changes

test('Vitor 17/11: «Parar» from the platform (driver.stop) during the cursor animation types nothing', async () => {
  const { driver, inputs } = driverOn(FORM);
  driver.snapshot();
  const before = inputs[0].value;
  const typing = driver.typeInto(1, 'Real Habitação', { builtIn: [], hosts: [], web: true, allow: [] });
  driver.stop(); // the worker's doStop, while the cursor is still moving
  assert.equal((await typing).error, 'stopped_by_user');
  assert.equal(inputs[0].value, before, 'nothing typed');
  assert.deepEqual(inputs[0].events || [], [], 'no input event');
});

test('Vitor 17/11: «Parar» on the banner (a real click) during the animation cancels the pending write, click and download', async () => {
  const { doc, location } = fakeDocument(FORM.concat(APP));
  const onWindow = [];
  const parts = {};
  const make = doc.createElement;
  doc.createElement = () => {
    const host = make();
    host.attachShadow = () => ({ set innerHTML(v) {}, querySelector: (sel) => (parts[sel] = parts[sel] || { style: {}, hidden: true, textContent: '',
      on: {}, addEventListener(type, fn) { this.on[type] = fn; } }) });
    return host;
  };
  const ctx = { document: doc, location, URL, console: { log() {} }, NodeFilter: { SHOW_TEXT: 4 }, WeakMap, Map, setTimeout, Promise,
    Event: class { constructor(type) { this.type = type; } },
    window: { addEventListener: (type, fn, capture) => onWindow.push({ type, fn, capture }) },
    chrome: { runtime: { sendMessage() {} } } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx);
  ctx.MidaLib.LIMITS.cursorMs = 40;
  vm.runInContext(src('driver.js'), ctx);
  const driver = ctx.__midaDriver;
  const snap = JSON.parse(JSON.stringify(driver.snapshot()));
  const n = snap.links.find((l) => l.text === 'Faturas').n;
  const inputs = walk(doc.kids, []).filter((e) => e.tagName === 'INPUT');
  const opts = { builtIn: [], hosts: [], web: true, allow: ['app.toconline.pt'] };
  const parar = () => setTimeout(() => parts['.stop'].on.click({ isTrusted: true }), 10);

  const before = inputs[0].value;
  parar();
  assert.equal((await driver.typeInto(1, 'Real Habitação', opts)).error, 'stopped_by_user');
  assert.equal(inputs[0].value, before, 'nothing typed after «Parar»');
  assigned.length = 0;
  driver.showOverlay();
  parar();
  assert.equal((await driver.click(n, {}, opts)).error, 'stopped_by_user');
  assert.deepEqual(assigned, [], 'no link followed after «Parar»');
  driver.showOverlay();
  parar();
  assert.equal((await driver.resolveDownload(n, {}, opts)).error, 'stopped_by_user', 'no download after «Parar»');
  // A page script's synthetic click on «Parar» does not count, and a NEW action after a stop works.
  driver.showOverlay();
  setTimeout(() => parts['.stop'].on.click({ isTrusted: false }), 10);
  assert.equal((await driver.click(n, {}, opts)).ok, true);
});

test('Vitor 17/11: a field that turns sensitive DURING the cursor animation is refused at write time, nothing typed', async () => {
  for (const change of [
    (e) => e.setAttribute('type', 'password'),
    (e) => e.setAttribute('autocomplete', 'cc-number'),
    (e) => e.setAttribute('aria-label', 'Palavra-passe'),
    (e) => e.setAttribute('onchange', AUTOPOSTBACK),
    (e) => e.setAttribute('disabled', ''),
  ]) {
    const { driver, inputs } = driverOn(FORM);
    driver.snapshot();
    const before = inputs[0].value;
    const typing = driver.typeInto(1, 'abc', { builtIn: [], hosts: [], web: true, allow: [] });
    change(inputs[0]); // after the first check, while the cursor moves
    assert.equal((await typing).error, 'field_not_allowed', change.toString());
    assert.equal(inputs[0].value, before, `untouched: ${change}`);
    assert.deepEqual(inputs[0].events || [], []);
  }
});

test('Vitor 17/11: a field the page swapped or removed during the animation is not written', async () => {
  const { driver, inputs } = driverOn(FORM);
  driver.snapshot();
  const before = inputs[0].value;
  const typing = driver.typeInto(1, 'abc', { builtIn: [], hosts: [], web: true, allow: [] });
  inputs[0].removeAttribute('data-mida-f');
  assert.equal((await typing).error, 'field_not_found');
  assert.equal(inputs[0].value, before);
});

test('Vitor 17/11: the page left the run hosts during the animation: nothing typed', async () => {
  const { driver, inputs, doc } = driverOn(FORM);
  driver.snapshot();
  const before = inputs[0].value;
  const ctx = { builtIn: [], hosts: [], web: true, allow: [] };
  const typing = driver.typeInto(1, 'abc', ctx);
  ctx.web = false; // same object: the list rule no longer allows the page
  assert.equal((await typing).error, 'host_not_allowed');
  assert.equal(inputs[0].value, before);
});
