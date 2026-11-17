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
  return [...m[1].replace(/\/\/[^\n]*/g, '').matchAll(/'([^']*)'/g)].map((x) => x[1]);
}

test('the denylist is the same on both sides (lib.js = MidaBrowser.php)', () => {
  const php = fs.readFileSync(path.join(DIR, '..', '..', 'app', 'Services', 'Mida', 'Browser', 'MidaBrowser.php'), 'utf8');
  assert.deepEqual([...L.DENIED_DOMAINS], phpList(php, 'DENIED_DOMAINS'));
  assert.deepEqual([...L.DENIED_LABELS], phpList(php, 'DENIED_LABELS'));
  assert.deepEqual([...L.LOGGED_IN_DOMAINS], phpList(php, 'LOGGED_IN_DOMAINS'));
  assert.deepEqual([...L.DOCUMENT_EXTENSIONS], phpList(php, 'DOCUMENT_EXTENSIONS'));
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

// ---------------------------------------------------------------- LF-100716 fix round 1

test('MED-1: the policy portal is denied on the whole web, still allowed on the list', () => {
  assert.equal(L.webAllowed(PAGE), false);
  assert.equal(L.webAllowed('https://sub.online.realvidaseguros.pt/'), false);
  assert.equal(L.webAllowed('https://www.realvidaseguros.pt/'), true, 'the public site stays open');
  assert.equal(L.hostAllowed(PAGE, [RV], [RV]), true);
  // Same host as the server default (config services.mida.browser_hosts).
  const cfg = fs.readFileSync(path.join(DIR, '..', '..', 'config', 'services.php'), 'utf8');
  assert.match(cfg, new RegExp(`'browser_hosts' => EnvDefault::get\\('MIDA_BROWSER_HOSTS', '${L.POLICY_HOSTS.join(',').replace(/\./g, '\\.')}'\\)`));
});

test('logged-in sites and the new private-name suffixes are denied (and subdomains)', () => {
  for (const host of ['outlook.cloud.microsoft', 'proton.me', 'account.proton.me', 'app.tuta.com', 'drive.google.com', 'docs.google.com',
    'accounts.google.com', 'lfimovida.sharepoint.com', 'onedrive.live.com', 'teams.microsoft.com', 'web.whatsapp.com',
    'www.linkedin.com', 'pt-pt.facebook.com', 'www.instagram.com', 'x.com', 'mobile.twitter.com', 'www.portaldasfinancas.gov.pt',
    'sitfiscal.portaldasfinancas.gov.pt', 'app.seg-social.pt', 'www.cgd.pt', 'ind.millenniumbcp.pt', 'www.novobanco.pt',
    'www.santander.pt', 'www.bancobpi.pt', 'www.bancoctt.pt', 'www.montepio.pt', 'www.creditoagricola.pt', 'www.activobank.pt',
    'www.paypal.com', 'mail.lfimovida.pt', 'calendar.google.com', 'myaccount.google.com', 'photos.google.com', 'www.office.com',
    'www.microsoft365.com', 'onedrive.com', 'www.dropbox.com', 'app.revolut.com', 'www.bankinter.pt',
    'nas.box', 'router.home', 'x.ip', 'pc.lan', 'printer.local', 'svc.internal', 'a.localhost',
    'localho.st', 'a.localho.st', 'x.traefik.me', 'x.vcap.me', '127.0.0.1.nip.io', 'x.sslip.io', 'x.lvh.me', 'x.1u.ms', 'x.rbndr.us']) {
    assert.equal(L.webAllowed(`https://${host}/`), false, host);
  }
  for (const host of ['www.dre.pt', 'www.asf.com.pt', 'www.bportugal.pt', 'www.google.com', 'www.boxer.pt', 'www.home.pt']) {
    assert.equal(L.webAllowed(`https://${host}/`), true, host);
  }
});

test('LOW-3: %-escapes, fullwidth dots and trailing dots cannot slip past the host check', () => {
  for (const url of ['https://www.lfimovida%2Ept/', 'https://www。lfimovida．pt/', 'https://www.lfimovida.pt./', 'https://www.lfimovida.pt../',
    'https://mail%2Egoogle.com/', 'https://ｍａｉｌ.google.com/']) {
    assert.equal(L.webAllowed(url), false, url);
  }
  assert.equal(L.hostDenied('www.lfimovida.pt..'), true);
  assert.equal(L.hostDenied('caf\u00e9.pt'), true, 'non-ASCII must arrive punycoded');
});

test('LOW-2: only document types are kept from a whole-web download', () => {
  for (const f of ['a.pdf', 'B.DOCX', '/x/y/c.xlsx', 'C:\\d\\e.csv', 'f.txt', 'g.odt', 'h.ods', 'i.jpg', 'j.jpeg', 'k.png', 'l.doc', 'm.xls', 'noext']) {
    assert.equal(L.documentTypeDenied(f), false, f);
  }
  for (const f of ['setup.exe', 'a.pdf.exe', 'x.zip', 'y.html', 'z.js', 'w.msi', 'v.dmg', 'u.bat', 's.svg']) assert.equal(L.documentTypeDenied(f), true, f);
});

test('DNR rules: the regex rules match labels, IPs and dotless names only', () => {
  const rules = L.dnrRules(7);
  const [, labels, ips, dotless] = rules.map((r) => r.condition.regexFilter && new RegExp(r.condition.regexFilter));
  assert.ok(labels.test('https://mail.empresa.pt/') && labels.test('https://webmail.x.pt/') && !labels.test('https://mailchimp.com/'));
  for (const u of ['https://10.0.0.1/', 'https://[::1]/', 'https://0x7f.1/', 'https://2130706433/', 'https://169.254.169.254/latest']) assert.ok(ips.test(u), u);
  for (const u of ['https://www.example.pt/', 'https://a.b1.pt/x/1.2', 'https://www.realvidaseguros.pt/']) assert.ok(!ips.test(u) && !dotless.test(u), u);
  assert.ok(dotless.test('https://intranet/') && dotless.test('http://router:8080/'));
  assert.deepEqual(Array.from(rules, (r) => r.id), [...L.DNR_RULE_IDS].slice(0, 5), 'rule 6 (allow) only with an allow list');
});

// ------------------------------------------- LF-100716 (TOConline, André 13/11): explicit allow list

test('allow list: beats the logged-in and policy-portal lists on the whole web, nowhere else', () => {
  const allow = ['app.toconline.pt', 'www.cgd.pt', RV];
  assert.equal(L.webAllowed('https://app.toconline.pt/', allow), true);
  assert.equal(L.webAllowed('https://app.toconline.pt/#/faturas', allow), true);
  assert.equal(L.webAllowed('https://www.cgd.pt/', allow), true, 'a logged-in domain named in the allow list');
  assert.equal(L.webAllowed(PAGE, allow), false, 'the policy portal named in the allow list: never beaten (LF-100716 A)');
  // Without the entry: unchanged.
  assert.equal(L.webAllowed('https://www.cgd.pt/'), false);
  assert.equal(L.webAllowed(PAGE), false);
  assert.equal(L.webAllowed('https://www.cgd.pt/', ['app.toconline.pt']), false, 'only the listed host');
  // List mode ignores it.
  assert.equal(L.urlAllowed('https://app.toconline.pt/', { builtIn: [RV], hosts: [RV], allow }), false);
  assert.equal(L.urlAllowed('https://app.toconline.pt/', { web: true, allow }), true);
});

test('allow list: never beats the fixed denylist (platform, webmail, mail labels, IPs, private names, http)', () => {
  const allow = ['lf.outsmartis.dev', 'lfimovida.pt', 'mail.google.com', 'webmail.empresa.pt', '10.0.0.5', '192.168.1.1', 'printer.local',
    'x.nip.io', 'intranet', 'app.toconline.pt'];
  for (const url of ['https://lf.outsmartis.dev/', 'https://www.lfimovida.pt/', 'https://mail.google.com/', 'https://webmail.empresa.pt/',
    'https://10.0.0.5/', 'https://192.168.1.1/', 'https://printer.local/', 'https://x.nip.io/', 'https://intranet/',
    'http://app.toconline.pt/', 'https://app.toconline.pt:8443/', 'https://u:p@app.toconline.pt/']) {
    assert.equal(L.webAllowed(url, allow), false, url);
  }
  assert.deepEqual([...L.allowList(allow)], ['app.toconline.pt']);
});

test('allow list: an entry naming the policy portal is dropped (never beats it)', () => {
  const RVH = L.POLICY_HOSTS[0];
  assert.deepEqual([...L.allowList([RVH, 'app.toconline.pt'])], ['app.toconline.pt']);
  assert.equal(L.webAllowed(`https://${RVH}/`, [RVH]), false);
  assert.ok(!JSON.stringify(L.dnrRules(10, [RVH])).includes('"id":6'), 'no allow rule for the portal');
});

test('allow list: exact host only (google.com does not unlock its subdomains), page and DNR', () => {
  const allow = ['google.com', 'cgd.pt', 'drive.google.com'];
  assert.equal(L.webAllowed('https://google.com/', allow), true);
  for (const u of ['https://docs.google.com/', 'https://accounts.google.com/', 'https://www.cgd.pt/', 'https://x.cgd.pt/']) assert.equal(L.webAllowed(u, allow), false, u);
  assert.equal(L.webAllowed('https://drive.google.com/', allow), true, 'the exact host, when listed');
  assert.equal(L.webAllowed('https://sub.drive.google.com/', allow), false, 'a subdomain of a listed logged-in host');
  const rule = L.dnrRules(10, ['google.com', 'drive.google.com']).find((r) => r.id === 6);
  const re = new RegExp(rule.condition.regexFilter);
  assert.ok(re.test('https://google.com/x') && re.test('https://google.com:443/') && re.test('https://google.com') && re.test('https://drive.google.com/'));
  assert.ok(!re.test('https://docs.google.com/') && !re.test('https://sub.drive.google.com/') && !re.test('https://google.com.evil.pt/')
    && !re.test('https://evil.pt/google.com') && !re.test('https://xgoogle.com/') && !re.test('https://googleXcom/'));
});

test('allow list: the DNR rules exclude it only from the logged-in/portal rule, never from the fixed rules', () => {
  const rules = L.dnrRules(10, ['app.toconline.pt', 'www.cgd.pt', 'lf.outsmartis.dev', 'mail.google.com']);
  assert.deepEqual([...rules.map((r) => r.id)], [...L.DNR_RULE_IDS]);
  for (const r of rules.slice(0, 5)) assert.equal(r.condition.excludedRequestDomains, undefined, `rule ${r.id}`);
  assert.equal(rules[5].action.type, 'allow');
  assert.match(rules[5].condition.regexFilter, /^\^https:\/\/\(app\\\.toconline\\\.pt\|www\\\.cgd\\\.pt\)/);
  assert.ok(rules[0].condition.requestDomains.includes('mail.google.com'));
  assert.ok(!rules[0].condition.requestDomains.includes('cgd.pt'), 'logged-in sites moved to rule 5');
  assert.equal(L.dnrRules(10, []).length, 5, 'no allow rule without a list');
});

test('allow list: a malformed allow payload is a bad request', () => {
  assert.equal(L.validateCommand({ id: 1, type: 'start', payload: { url: 'https://a.pt/', hosts: [], allow: 'app.toconline.pt' } }), 'bad_request');
  assert.equal(L.validateCommand({ id: 1, type: 'start', payload: { url: 'https://a.pt/', hosts: [], allow: ['app.toconline.pt'] } }), null);
});

test('invoices: pdf, xml, csv and xlsx are document types', () => {
  for (const f of ['FT 2026-10.pdf', 'saft.xml', 'faturas.csv', 'faturas.xlsx']) assert.equal(L.documentTypeDenied(f), false, f);
  assert.equal(L.documentTypeDenied('setup.exe'), true);
});
