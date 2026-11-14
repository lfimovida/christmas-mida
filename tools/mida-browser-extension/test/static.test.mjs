// Source-level guards for rules a unit test of lib.js cannot reach on its own.
import test from 'node:test';
import assert from 'node:assert/strict';
import { src } from './helpers.mjs';

const code = (f) => src(f).replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
const FILES = ['lib.js', 'background.js', 'driver.js', 'bridge.js', 'options.js'];

test('manifest: MV3, minimum permissions, no cookies/webRequest/<all_urls>', () => {
  const m = JSON.parse(src('manifest.json'));
  assert.equal(m.manifest_version, 3);
  // LF-100716: DNR only in its host-access form (rules block the run tab's requests to the denylist).
  // LF-100714: tabGroups for the run tab's «Mida» group. Never debugger, cookies, history or webRequest.
  assert.deepEqual(m.permissions.sort(), ['declarativeNetRequestWithHostAccess', 'downloads', 'scripting', 'storage', 'tabGroups', 'tabs']);
  for (const p of ['debugger', 'cookies', 'history', 'webRequest', 'webRequestBlocking']) assert.ok(!m.permissions.includes(p), p);
  assert.deepEqual(m.host_permissions, [
    'https://*.realvidaseguros.pt/*', 'https://lf.outsmartis.dev/*', 'https://lfimovida.pt/*',
    'https://www.lfimovida.pt/*',
  ]);
  assert.ok(!/localhost|127\.0\.0\.1|http:\/\//.test(JSON.stringify(m)), 'no plain-http or localhost origin');
  assert.ok(!/localhost/.test(code('lib.js')), 'lib.js PLATFORM_ORIGINS has no localhost');
  assert.ok(!JSON.stringify(m).includes('<all_urls>'));
  assert.ok(!('externally_connectable' in m));
  assert.equal(m.content_scripts.length, 1);
  assert.deepEqual(m.content_scripts[0].js, ['lib.js', 'bridge.js']);
  assert.ok(m.content_scripts[0].matches.every((x) => !x.includes('realvida')));
});

test('no cookie access, no credential storage, no form values read anywhere', () => {
  for (const f of FILES) {
    const c = code(f);
    assert.ok(!/chrome\.cookies|document\.cookie/.test(c), `${f}: cookies`);
    // lib.js rejects URLs with userinfo (u.password); nothing else may mention passwords.
    assert.ok(!/password/i.test(c.replace('u.username || u.password', '')), `${f}: password`);
    // options.js reads its own textarea (the host list), never a page.
    if (f !== 'options.js') assert.ok(!/\.value\b/.test(c), `${f}: reads .value`);
    assert.ok(!/localStorage|sessionStorage|indexedDB/.test(c), `${f}: web storage`);
  }
});

test('the driver never types, focuses, submits or synthesises events', () => {
  const c = code('driver.js');
  for (const re of [/\.focus\(/, /\.submit\(/, /requestSubmit/, /dispatchEvent/, /new\s+\w*Event\(/, /\.click\(/,
    /execCommand/, /\.select\(/, /setRangeText|setSelectionRange/, /innerHTML\s*=(?![\s\S]{0,12}'<style>)/]) {
    assert.ok(!re.test(c), `driver.js matches ${re}`);
  }
  // The only page-world code is the worker's __doPostBack call with parsed arguments.
  assert.equal((code('background.js').match(/world: world/g) || []).length, 1);
  assert.equal((code('background.js').match(/'MAIN'/g) || []).length, 1);
});

test('console output only through the status-word logger', () => {
  for (const f of FILES) {
    const uses = code(f).match(/console\.\w+\(/g) || [];
    const sinks = code(f).match(/makeLogger\(function \(s\) \{ console\.log\(s\); \}\)/g) || [];
    assert.equal(uses.length, sinks.length, `${f}: console use outside makeLogger`);
  }
});

test('visible control: frame, banner text, Parar button, 600 ms cursor', () => {
  const d = src('driver.js');
  assert.match(d, /border:4px solid/);
  assert.match(d, /position:fixed;inset:0/);
  assert.ok(d.includes('A Mida está a controlar este separador'));
  assert.ok(d.includes('>Parar</button>'));
  assert.match(d, /transition:left \.6s ease,top \.6s ease/);
  assert.match(src('lib.js'), /cursorMs: 600/);
  assert.match(d, /kind: 'driver-stop'/);
  // LF-100714: a real input pauses; «Continuar» resumes; synthetic events never count.
  assert.ok(d.includes('>Continuar</button>'));
  assert.match(d, /kind: 'driver-pause'/);
  assert.match(d, /kind: 'driver-resume'/);
  assert.match(d, /if \(!e\.isTrusted \|\| !ui/);
  assert.match(d, /mode: 'closed'/);
  // t42 review of #1168: `.banner button{all:unset}` resets display, so «Continuar» needs its own [hidden] rule
  // (a test reading only the hidden attribute would stay green while the button shows).
  assert.ok(d.includes('.banner button{all:unset'), 'the reset is still there, so the rule below is needed');
  assert.ok(d.includes("'.banner button[hidden]{display:none}'"), '«Continuar» stays hidden while Mida runs');
  // LOW: the banner is not capped at half the window (no left:50% + translateX).
  assert.ok(!/\.banner\{[^}]*translateX/.test(d));
  assert.match(d, /\.banner\{[^}]*max-width:calc\(100vw - 16px\)/);
});

test('no bytes of a document are ever sent to the platform', () => {
  for (const f of FILES) assert.ok(!/base64|btoa|FileReader|arrayBuffer|getReader/.test(code(f)), f);
  assert.ok(!/\bfetch\(/.test(code('driver.js')));
});
