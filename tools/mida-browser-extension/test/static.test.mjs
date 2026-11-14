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

// LF-100715 — the ONLY places allowed to name a password: lib.js rejects URLs
// with userinfo and classifies sensitive fields; the driver marks a login page.
const PASSWORD_OK = {
  'lib.js': ['u.username || u.password', "var SENSITIVE_AUTOCOMPLETE = /^(cc-|one-time-code$|current-password$|new-password$)/;", "if (type === 'password') return true;"],
  'driver.js': ["if (d.type.toLowerCase() === 'password') login = true;"],
};

/** The body of `async function typeInto(...)` in driver.js (up to its closing brace at 2-space indent). */
function typeIntoBody() {
  const c = code('driver.js');
  const start = c.indexOf('async function typeInto(');
  assert.ok(start !== -1, 'typeInto exists');
  const end = c.indexOf('\n  }\n', start);
  return { body: c.slice(start, end), rest: c.slice(0, start) + c.slice(end) };
}

test('no cookie access, no credential storage, no form values read anywhere', () => {
  for (const f of FILES) {
    let c = code(f);
    assert.ok(!/chrome\.cookies|document\.cookie/.test(c), `${f}: cookies`);
    for (const ok of PASSWORD_OK[f] || []) {
      assert.ok(c.includes(ok), `${f}: expected allowed line «${ok}»`);
      c = c.replace(ok, '');
    }
    assert.ok(!/password/i.test(c), `${f}: password`);
    // options.js reads its own textarea (the host list), never a page. The driver WRITES one
    // value, in typeInto (next test); it never reads one.
    if (f === 'driver.js') {
      assert.deepEqual(c.match(/\.value\b[^\n]*/g), ['.value = text;'], 'driver.js: the only .value is the write in typeInto');
    } else if (f !== 'options.js') assert.ok(!/\.value\b/.test(c), `${f}: reads .value`);
    assert.ok(!/localStorage|sessionStorage|indexedDB/.test(c), `${f}: web storage`);
  }
});

test('the driver never focuses, submits or synthesises events; it types only in typeInto (LF-100715)', () => {
  const { body, rest } = typeIntoBody();
  for (const re of [/\.focus\(/, /\.submit\(/, /requestSubmit/, /dispatchEvent/, /new\s+\w*Event\(/, /\.click\(/,
    /execCommand/, /\.select\(/, /setRangeText|setSelectionRange/, /\.value\s*=/, /innerHTML\s*=(?![\s\S]{0,12}'<style>)/]) {
    assert.ok(!re.test(rest), `driver.js outside typeInto matches ${re}`);
  }
  // typeInto: the value, then exactly an input and a change event. Never a key, Enter, a click or a submit.
  assert.deepEqual(body.match(/new\s+\w*Event\([^)]*\)/g), ["new Event('input', { bubbles: true })", "new Event('change', { bubbles: true })"]);
  assert.equal((body.match(/dispatchEvent/g) || []).length, 2);
  for (const re of [/Keyboard|keydown|keypress|keyup|Enter/, /\.submit\(|requestSubmit/, /\.click\(/, /\.focus\(/, /execCommand/]) {
    assert.ok(!re.test(body), `typeInto matches ${re}`);
  }
  assert.match(body, /L\.fieldTypeable\(describeField\(el\)\)/, 'the field is re-checked at typing time');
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
