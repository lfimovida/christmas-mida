// LF-100716 — the whole-web («modo inteligente») rules of lib.js, and the
// denylist kept identical to the server's (MidaBrowser::DENIED_DOMAINS / DENIED_LABELS).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { loadLib, el, src, DIR, RV, PAGE } from './helpers.mjs';

const L = loadLib();

const DENIED = [
  'https://lf.outsmartis.dev/mida', 'https://lfimovida.pt/', 'https://www.lfimovida.pt/x', 'https://outra-app.outsmartis.dev/',
  'https://mail.google.com/', 'https://gmail.com/', 'https://outlook.office.com/mail/', 'https://outlook.live.com/',
  'https://webmail.empresa.pt/', 'https://mail.empresa.pt/', 'https://correio.camara.pt/', 'https://owa.banco.pt/',
  'https://127.0.0.1/', 'https://10.0.0.5/', 'https://192.168.1.1/', 'https://169.254.169.254/latest', 'https://[::1]/',
  'https://0x7f.1/', 'https://2130706433/', 'https://localhost/', 'https://printer.local/', 'https://intranet/',
  'https://box.tail1234.ts.net/', 'https://127.0.0.1.nip.io/',
  'http://www.example-restaurante.pt/', 'ftp://example.pt/', 'file:///etc/passwd', 'chrome://settings', 'javascript:alert(1)',
  'https://user:pw@www.example.pt/', 'https://www.example.pt:8443/',
];

test('webAllowed: the denylist (platform, webmail, IPs, private names, non-https, chrome:/file:) is refused', () => {
  for (const url of DENIED) assert.equal(L.webAllowed(url), false, url);
});

test('webAllowed: an ordinary https site is allowed (incl. explicit :443 and Real Vida)', () => {
  for (const url of ['https://www.example-restaurante.pt/menu', 'https://dre.pt/', 'https://www.realvidaseguros.pt/x', 'https://www.example.pt:443/']) {
    assert.equal(L.webAllowed(url), true, url);
  }
});

test('list mode: a denied host is refused even when both lists name it', () => {
  assert.equal(L.hostAllowed('https://lf.outsmartis.dev/', ['lf.outsmartis.dev'], ['lf.outsmartis.dev']), false);
  assert.equal(L.hostAllowed('https://mail.realvidaseguros.pt/', ['mail.realvidaseguros.pt'], ['mail.realvidaseguros.pt']), false);
  assert.equal(L.hostAllowed(PAGE, [RV], [RV]), true);
});

test('urlAllowed: web !== true → list rules; web === true → denylist only', () => {
  const ext = 'https://www.example-restaurante.pt/';
  assert.equal(L.urlAllowed(ext, { builtIn: [RV], hosts: [RV] }), false);
  assert.equal(L.urlAllowed(ext, { builtIn: [RV], hosts: [RV], web: 'true' }), false);
  assert.equal(L.urlAllowed(ext, { builtIn: [RV], hosts: [RV], web: true }), true);
  assert.equal(L.urlAllowed('https://mail.google.com/', { builtIn: [RV], hosts: [RV], web: true }), false);
});

test('clickGuard and fetchAllowed follow the run rule; fetch stays same-host on the whole web', () => {
  const page = 'https://www.example-restaurante.pt/menu';
  const a = (href) => el('a', { href });
  const web = { pageUrl: page, builtIn: [RV], hosts: [RV], web: true };
  assert.equal(L.clickGuard(a('https://dre.pt/lei'), {}, web).ok, true);
  assert.equal(L.clickGuard(a('https://lf.outsmartis.dev/'), {}, web).error, 'host_not_allowed');
  assert.equal(L.clickGuard(a('https://dre.pt/lei'), {}, { ...web, web: false }).error, 'host_not_allowed');
  assert.equal(L.fetchAllowed(page.replace('menu', 'menu.pdf'), page, [RV], [RV], true), true);
  assert.equal(L.fetchAllowed('https://cdn.other.pt/menu.pdf', page, [RV], [RV], true), false);
  assert.equal(L.fetchAllowed(page.replace('menu', 'menu.pdf'), page, [RV], [RV], false), false);
});

test('downloadMatches: on the whole web a download from a denied host is not ours', () => {
  const now = Date.now();
  const item = (u) => ({ url: u, finalUrl: u, referrer: u, startTime: new Date(now).toISOString() });
  assert.equal(L.downloadMatches(item('https://www.example.pt/a.pdf'), { builtIn: [RV], hosts: [RV], web: true, since: now }), true);
  assert.equal(L.downloadMatches(item('https://10.0.0.1/a.pdf'), { builtIn: [RV], hosts: [RV], web: true, since: now }), false);
  assert.equal(L.downloadMatches(item('https://www.example.pt/a.pdf'), { builtIn: [RV], hosts: [RV], since: now }), false);
});

test('validateCommand: web must be a boolean when present', () => {
  assert.equal(L.validateCommand({ id: 1, type: 'start', payload: { url: PAGE, hosts: [RV], web: 'yes' } }), 'bad_request');
  assert.equal(L.validateCommand({ id: 1, type: 'start', payload: { url: PAGE, hosts: [RV], web: true } }), null);
});

/** The string list in `public const NAME = [ ... ];` of MidaBrowser.php. */
function phpList(php, name) {
  const m = new RegExp(`const ${name} = \\[([\\s\\S]*?)\\];`).exec(php);
  assert.ok(m, `MidaBrowser::${name} not found`);
  return [...m[1].matchAll(/'([^']*)'/g)].map((x) => x[1]);
}

test('the denylist is the same on both sides (lib.js = MidaBrowser.php)', () => {
  const php = fs.readFileSync(path.join(DIR, '..', '..', 'app', 'Services', 'Mida', 'Browser', 'MidaBrowser.php'), 'utf8');
  assert.deepEqual([...L.DENIED_DOMAINS], phpList(php, 'DENIED_DOMAINS'));
  assert.deepEqual([...L.DENIED_LABELS], phpList(php, 'DENIED_LABELS'));
  assert.ok(L.DENIED_DOMAINS.length > 10);
});

test('manifest: the whole web is an OPTIONAL https-only permission; options ask for it on the switch', () => {
  const m = JSON.parse(src('manifest.json'));
  assert.deepEqual(m.optional_host_permissions, ['https://*/*']);
  assert.ok(!m.host_permissions.includes('https://*/*'));
  assert.ok(!('optional_permissions' in m));
  const o = src('options.js');
  assert.match(o, /chrome\.permissions\.request\(\{ origins: L\.WEB_ORIGINS \}\)/);
  assert.match(src('options.html'), /<input id="web" type="checkbox">/);
  assert.ok(!/id="web"[^>]*checked/.test(src('options.html')), 'off by default');
});
