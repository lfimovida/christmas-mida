import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { src, RV, PAGE } from './helpers.mjs';

function events() {
  const ls = [];
  return {
    ls,
    addListener: (f) => ls.push(f),
    removeListener: (f) => { const i = ls.indexOf(f); if (i >= 0) ls.splice(i, 1); },
    fire: (...a) => ls.slice().forEach((f) => f(...a)),
  };
}

/** Boot background.js in a fresh realm with a mocked chrome.* and return handles. */
function boot(opts = {}) {
  const tabs = new Map([[1, { id: 1, url: 'https://lf.outsmartis.dev/mida', status: 'complete' }]]);
  if (opts.session && opts.session.runTabId) tabs.set(opts.session.runTabId, { id: opts.session.runTabId, url: PAGE, status: 'complete' });
  let nextTab = 10;
  const calls = { stored: null, exec: [], created: [], updated: [], downloads: [], rules: [], order: [], discarded: [], grouped: [], groupUpdates: [], typed: [], scrolled: [], back: [] };
  const downloads = new Map();
  const driver = opts.driver || {};
  const chrome = {
    runtime: { id: 'ext', onMessage: events() },
    storage: {
      // Vitor (2nd re-test): what the worker wrote to storage.session, and a restart from it (opts.session).
      session: { get: async () => (opts.session ? { run: JSON.parse(JSON.stringify(opts.session)) } : {}), set: async (o) => { calls.stored = JSON.parse(JSON.stringify(o.run)); } },
      // LF-100716: opts.webMode = the «Permitir a web inteira» switch; opts.granted = Chrome's https://*/* permission.
      local: { get: async (k) => (k === 'webMode' && opts.webMode ? { webMode: true } : {}), set: async () => {} },
      onChanged: events(),
    },
    permissions: { contains: async ({ origins }) => opts.granted !== false && JSON.stringify(origins) === '["https://*/*"]' },
    // LF-100716: the run tab's denylist rules (session rules).
    declarativeNetRequest: {
      // Vitor 17/11: opts.rulesFail(u) -> true makes Chrome refuse that update.
      updateSessionRules: async (u) => {
        if (opts.rulesFail && opts.rulesFail(u, calls)) { calls.order.push('rules_refused'); throw new Error('quota'); }
        calls.rules.push(JSON.parse(JSON.stringify(u)));
        calls.order.push(!u.addRules.length ? 'rules_off' : (u.addRules.length === 1 && u.addRules[0].id === 7 && u.removeRuleIds.length === 1 ? 'post_on' : 'rules_on'));
        if (u.addRules.length === 0 && u.removeRuleIds.length === 1 && u.removeRuleIds[0] === 7) calls.order[calls.order.length - 1] = 'post_off';
      },
    },
    // LF-100714: the run tab's «Mida» group.
    tabGroups: { update: async (id, props) => { calls.groupUpdates.push({ id, ...props }); return { id }; } },
    tabs: {
      group: async ({ tabIds }) => { calls.grouped.push(JSON.parse(JSON.stringify(tabIds))); return 5; },
      onUpdated: events(), onRemoved: events(),
      remove: async (id) => { tabs.delete(id); calls.order.push(`remove ${id}`); },
      get: async (id) => { if (!tabs.has(id)) throw new Error('no tab'); return { ...tabs.get(id) }; },
      create: async ({ url, active }) => {
        const t = { id: nextTab++, url, status: 'complete', active };
        tabs.set(t.id, t); calls.created.push({ url, active }); return { ...t };
      },
      // LF-100715: back = the tab's own history (opts.noHistory: nothing to go back to).
      goBack: async (id) => {
        if (opts.noHistory) throw new Error('Cannot find a next page in history.');
        calls.back.push(id);
        setTimeout(() => { chrome.tabs.onUpdated.fire(id, { status: 'loading' }); chrome.tabs.onUpdated.fire(id, { status: 'complete' }); }, 5);
      },
      update: async (id, { url, active }) => {
        const t = tabs.get(id); if (url) t.url = url; calls.updated.push({ id, url, active }); calls.order.push(`goto ${url}`); return { ...t };
      },
    },
    scripting: {
      executeScript: async ({ target, files, func, args, world }) => {
        calls.exec.push({ tabId: target.tabId, files, func: func && func.toString(), args, world });
        if (files) return [{}];
        const s = func.toString();
        const t = tabs.get(target.tabId);
        if (s.includes('.snapshot()')) return [{ result: { url: t.url, title: 'T', text: '', links: [] } }];
        if (s.includes('removeOverlay')) { calls.order.push('driver_stop'); return [{ result: true }]; }
        if (s.includes('__doPostBack')) { calls.order.push('postback'); if (driver.onPostback) driver.onPostback(); return [{ result: driver.postback === undefined ? true : driver.postback }]; }
        // LF-100714 (Vitor): onClick/onResolve run while the driver call is in flight (the cursor animation).
        if (s.includes('.click(')) { if (driver.onClick) driver.onClick(); return [{ result: driver.click || { ok: true, kind: 'href' } }]; }
        if (s.includes('resolveDownload')) { if (driver.onResolve) driver.onResolve(); return [{ result: driver.resolveDownload }]; }
        // LF-100715
        if (s.includes('typeInto')) { calls.typed.push(JSON.parse(JSON.stringify(args))); return [{ result: driver.typeInto || { ok: true } }]; }
        if (s.includes('scrollPage')) { calls.scrolled.push(args[0]); return [{ result: true }]; }
        return [{}];
      },
    },
    downloads: {
      onCreated: events(), onChanged: events(),
      download: async ({ url }) => {
        calls.downloads.push(url);
        const dlUrl = opts.downloadUrl || url;
        const item = { id: 99, url: dlUrl, finalUrl: opts.finalUrl || dlUrl, referrer: opts.referrer || PAGE, filename: opts.filename || '/home/ana/Downloads/Apolice 1.pdf',
          fileSize: 1234, bytesReceived: 1234, state: 'in_progress', startTime: new Date().toISOString() };
        downloads.set(99, item);
        setTimeout(() => {
          chrome.downloads.onCreated.fire({ ...item });
          item.state = opts.downloadEnds || 'complete';
          chrome.downloads.onChanged.fire({ id: 99, state: { current: item.state } });
        }, 5);
        return 99;
      },
      search: async ({ id }) => (downloads.has(id) ? [{ ...downloads.get(id) }] : []),
      cancel: async (id) => { calls.discarded.push(`cancel ${id}`); },
      removeFile: async (id) => { calls.discarded.push(`removeFile ${id}`); },
      erase: async ({ id }) => { calls.discarded.push(`erase ${id}`); },
    },
  };
  const ctx = { chrome, console: { log: (s) => logs.push(s) }, URL, setTimeout, clearTimeout, Promise };
  const logs = [];
  ctx.self = ctx;
  ctx.importScripts = (f) => vm.runInContext(src(f), ctx, { filename: f });
  vm.createContext(ctx);
  vm.runInContext(src('background.js'), ctx, { filename: 'background.js' });
  ctx.MidaLib.LIMITS.quietMs = 30;
  ctx.MidaLib.LIMITS.downloadStartMs = 60;
  const platform = { id: 'ext', frameId: 0, tab: { id: 1 }, url: 'https://lf.outsmartis.dev/mida', origin: 'https://lf.outsmartis.dev' };
  let seq = 0;
  function send(type, payload, sender = platform) {
    return new Promise((resolve) => {
      const keep = chrome.runtime.onMessage.ls[0]({ kind: 'platform-command', cmd: { id: `c${++seq}`, type, payload } }, sender, (r) => resolve(JSON.parse(JSON.stringify(r))));
      if (keep !== true) resolve('ignored');
    });
  }
  return { chrome, tabs, calls, send, platform, logs, downloads, lib: ctx.MidaLib, raw: (m, s) => chrome.runtime.onMessage.ls[0](m, s, () => {}) };
}

const H = [RV];
const START = { url: PAGE, hosts: H, allowPostback: true };

// #1034 review (t44, 1 flake in 4 runs): a fixed 10 ms wait for the worker to
// react raced on a busy box. Poll for the expected value instead (max 2 s).
async function eventually(read, expected, ms = 2000) {
  const end = Date.now() + ms;
  let last;
  while (Date.now() < end) {
    last = await read();
    if (last === expected) return last;
    await new Promise((r) => setTimeout(r, 10));
  }
  return last;
}

test('hello returns version and the built-in host list', async () => {
  const w = boot();
  const r = await w.send('hello', {});
  assert.equal(r.ok, true);
  assert.deepEqual(r.result.hosts, [RV, 'www.realvidaseguros.pt']);
  assert.match(r.result.version, /^\d+\.\d+\.\d+$/);
});

test('start refuses URLs outside the intersection of both host lists, without opening a tab', async () => {
  const w = boot();
  assert.equal((await w.send('start', { url: 'https://evil.pt/', hosts: ['evil.pt'] })).error, 'host_not_allowed');
  assert.equal((await w.send('start', { url: PAGE, hosts: ['other.pt'] })).error, 'host_not_allowed');
  assert.equal((await w.send('start', { url: `http://${RV}/`, hosts: H })).error, 'host_not_allowed');
  assert.equal(w.calls.created.length, 0);
});

test('start opens a new active tab, injects the driver and returns a snapshot; reuses it next time', async () => {
  const w = boot();
  const r = await w.send('start', START);
  assert.equal(r.ok, true);
  assert.equal(r.result.url, PAGE);
  // Vitor 17/11: a blank tab first, its rules, THEN the site.
  assert.deepEqual(w.calls.created, [{ url: 'about:blank', active: true }]);
  assert.deepEqual(w.calls.updated.map((u) => u.url), [PAGE]);
  assert.ok(w.calls.exec.some((c) => c.files && c.files.includes('driver.js')));
  await w.send('start', START);
  assert.equal(w.calls.created.length, 1);
  assert.equal(w.calls.updated.length, 2);
});

test('commands before start report no_run_tab; bad payloads report bad_request', async () => {
  const w = boot();
  assert.equal((await w.send('snapshot', {})).error, 'no_run_tab');
  assert.equal((await w.send('click', { n: 'x', hosts: H })).error, 'bad_request');
});

test('stop: every later command returns stopped_by_user until a new start; overlay removed', async () => {
  const w = boot();
  await w.send('start', START);
  assert.equal((await w.send('stop', {})).ok, true);
  assert.ok(w.calls.exec.some((c) => c.func && c.func.includes('removeOverlay')));
  for (const [t, p] of [['snapshot', {}], ['click', { n: 1, hosts: H }], ['open', { url: PAGE, hosts: H }], ['fetch', { n: 1, hosts: H }]]) {
    assert.equal((await w.send(t, p)).error, 'stopped_by_user', t);
  }
  assert.equal((await w.send('start', START)).ok, true);
  assert.equal((await w.send('snapshot', {})).ok, true);
});

test('the «Parar» message stops only when it comes from the run tab', async () => {
  const w = boot();
  await w.send('start', START);
  w.raw({ kind: 'driver-stop' }, { id: 'ext', tab: { id: 777 } });
  await new Promise((r) => setTimeout(r, 10));
  assert.equal((await w.send('snapshot', {})).ok, true);
  w.raw({ kind: 'driver-stop' }, { id: 'ext', tab: { id: 10 } });
  assert.equal(await eventually(async () => (await w.send('snapshot', {})).error, 'stopped_by_user'), 'stopped_by_user');
});

test('commands are only accepted from the platform origins, top frame, not from the run tab', async () => {
  const w = boot();
  await w.send('start', START);
  assert.equal(await w.send('hello', {}, { ...w.platform, origin: 'https://evil.pt', url: 'https://evil.pt/' }), 'ignored');
  assert.equal(await w.send('hello', {}, { ...w.platform, frameId: 2 }), 'ignored');
  assert.equal(await w.send('hello', {}, { ...w.platform, id: 'other-ext' }), 'ignored');
  assert.equal(await w.send('hello', {}, { ...w.platform, tab: { id: 10 }, origin: `https://${RV}`, url: PAGE }), 'ignored');
  assert.equal((await w.send('hello', {})).ok, true);
});

test('a redirect of the run tab off the allowlist ends the run with host_not_allowed', async () => {
  const w = boot();
  await w.send('start', START);
  w.tabs.get(10).url = 'https://evil.pt/login';
  w.chrome.tabs.onUpdated.fire(10, { url: 'https://evil.pt/login' }, {});
  assert.equal(await eventually(async () => (await w.send('snapshot', {})).error, 'host_not_allowed'), 'host_not_allowed');
  assert.equal((await w.send('start', START)).ok, true);
});

test('open refuses off-list URLs without navigating', async () => {
  const w = boot();
  await w.send('start', START);
  const before = w.calls.updated.length;
  assert.equal((await w.send('open', { url: 'https://evil.pt/', hosts: H })).error, 'host_not_allowed');
  assert.equal((await w.send('open', { url: PAGE, hosts: [] })).error, 'host_not_allowed');
  assert.equal(w.calls.updated.length, before);
});

test('click: driver refusals pass through; a postback is never fired without allowPostback === true', async () => {
  const w = boot({ driver: { click: { ok: true, kind: 'postback', target: 'gv', argument: 'Page$2' } } });
  await w.send('start', START);
  assert.equal((await w.send('click', { n: 1, hosts: H })).error, 'postback_not_allowed');
  assert.equal((await w.send('click', { n: 1, hosts: H, allowPostback: 'true' })).error, 'postback_not_allowed');
  assert.ok(!w.calls.exec.some((c) => c.world === 'MAIN'));
  const r = await w.send('click', { n: 1, hosts: H, allowPostback: true });
  assert.equal(r.ok, true);
  const main = w.calls.exec.filter((c) => c.world === 'MAIN');
  assert.equal(main.length, 1);
  assert.equal(JSON.stringify(main[0].args), '["gv","Page$2"]');
  const w2 = boot({ driver: { click: { ok: false, error: 'not_a_link' } } });
  await w2.send('start', START);
  assert.equal((await w2.send('click', { n: 1, hosts: H })).error, 'not_a_link');
});

test('fetch of an href link downloads to the computer and returns basename/size/state only', async () => {
  const doc = `https://${RV}/Agentes/Doc.ashx?id=5`;
  const w = boot({ driver: { resolveDownload: { ok: true, kind: 'href', href: doc } } });
  await w.send('start', START);
  const r = await w.send('fetch', { n: 3, hosts: H });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.deepEqual(w.calls.downloads, [doc]);
  assert.deepEqual(r.result.download, { filename: 'Apolice 1.pdf', size: 1234, state: 'complete' });
  assert.equal(r.result.snapshot.url, PAGE);
  assert.ok(!JSON.stringify(r).includes('base64'));
  assert.ok(!JSON.stringify(r).includes('/home/ana'));
});

test('fetch by url is gone: only fetch {n} from the last snapshot', async () => {
  const w = boot();
  await w.send('start', START);
  for (const url of [`https://${RV}/a.pdf`, '/a.pdf', 'https://evil.pt/a.pdf', "javascript:__doPostBack('a','')"]) {
    assert.equal((await w.send('fetch', { url, hosts: H })).error, 'bad_request', url);
  }
  assert.deepEqual(w.calls.downloads, []);
  assert.ok(!w.calls.exec.some((c) => c.func && c.func.includes('resolveDownload')));
});

test('href fetch: a download whose URL is not the resolved href is not ours -> download_not_started', async () => {
  const doc = `https://${RV}/Agentes/Doc.ashx?id=5`;
  const w = boot({ downloadUrl: `https://${RV}/Agentes/Doc.ashx?id=6`, driver: { resolveDownload: { ok: true, kind: 'href', href: doc } } });
  await w.send('start', START);
  assert.equal((await w.send('fetch', { n: 1, hosts: H })).error, 'download_not_started');
});

test('href fetch: a link to another allowlisted host is refused before downloading', async () => {
  const w = boot({ driver: { resolveDownload: { ok: true, kind: 'href', href: 'https://docs.realvidaseguros.pt/a.pdf' } } });
  await w.send('start', { ...START, hosts: [RV, 'docs.realvidaseguros.pt'] });
  assert.equal((await w.send('fetch', { n: 1, hosts: [RV, 'docs.realvidaseguros.pt'] })).error, 'host_not_allowed');
  assert.deepEqual(w.calls.downloads, []);
});

test('fetch reports download_interrupted', async () => {
  const w = boot({ downloadEnds: 'interrupted', driver: { resolveDownload: { ok: true, kind: 'href', href: `https://${RV}/a.pdf` } } });
  await w.send('start', START);
  assert.equal((await w.send('fetch', { n: 1, hosts: H })).error, 'download_interrupted');
});

test('fetch of a postback link clicks it and picks up the native download; else download_not_started', async () => {
  let w;
  w = boot({
    driver: {
      resolveDownload: { ok: true, kind: 'postback', target: 'gv', argument: 'Download$1' },
      onPostback: () => setTimeout(() => {
        const now = new Date().toISOString();
        // Unrelated downloads first: one from another site, one that started before the action.
        w.downloads.set(3, { id: 3, url: 'https://news.pt/a.pdf', finalUrl: 'https://news.pt/a.pdf', referrer: 'https://news.pt/', filename: '/x/news.pdf', fileSize: 1, state: 'complete', startTime: now });
        w.chrome.downloads.onCreated.fire({ ...w.downloads.get(3) });
        w.downloads.set(4, { id: 4, url: 'blob:y', finalUrl: 'blob:y', referrer: PAGE, filename: '/x/old.pdf', fileSize: 2, state: 'complete', startTime: '2020-01-01T00:00:00.000Z' });
        w.chrome.downloads.onCreated.fire({ ...w.downloads.get(4) });
        w.downloads.set(5, { id: 5, url: 'blob:x', finalUrl: 'blob:x', referrer: PAGE, filename: 'C:\\Users\\a\\Downloads\\Recibo.pdf', fileSize: 10, state: 'complete', startTime: now });
        w.chrome.downloads.onCreated.fire({ ...w.downloads.get(5) });
      }, 5),
    },
  });
  await w.send('start', START);
  assert.equal((await w.send('fetch', { n: 2, hosts: H })).error, 'postback_not_allowed');
  const r = await w.send('fetch', { n: 2, hosts: H, allowPostback: true });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.deepEqual(r.result.download, { filename: 'Recibo.pdf', size: 10, state: 'complete' });
  assert.ok(r.result.snapshot);

  // Only an unrelated download appears: no fallback to "the first new download".
  let w2;
  w2 = boot({
    driver: {
      resolveDownload: { ok: true, kind: 'postback', target: 'gv', argument: 'x' },
      onPostback: () => setTimeout(() => {
        w2.downloads.set(8, { id: 8, url: 'https://news.pt/a.pdf', finalUrl: 'https://news.pt/a.pdf', referrer: '', filename: '/x/n.pdf', fileSize: 1, state: 'complete', startTime: new Date().toISOString() });
        w2.chrome.downloads.onCreated.fire({ ...w2.downloads.get(8) });
      }, 5),
    },
  });
  await w2.send('start', START);
  assert.equal((await w2.send('fetch', { n: 2, hosts: H, allowPostback: true })).error, 'download_not_started');
});

test('worker console output is status words only', async () => {
  const w = boot();
  await w.send('start', START);
  await w.send('snapshot', {});
  assert.ok(w.logs.length > 0);
  for (const l of w.logs) assert.match(l, /^\[mida\]( [a-z_]+)+$/);
});

// ---------------------------------------------------------------- LF-100716: whole-web mode

const WEB = 'https://www.example-restaurante.pt/menu';

test('LF-100716: switch off → list rules even when the platform asks for the whole web', async () => {
  const w = boot();
  assert.equal((await w.send('hello', {})).result.web, false);
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).error, 'host_not_allowed');
  assert.equal(w.calls.created.length, 0);
  // On the list it still works, and says it is NOT on the whole web.
  const r = await w.send('start', { ...START, web: true });
  assert.equal(r.ok, true);
  assert.equal(r.result.web, false);
});

test('LF-100716: switch on without Chrome\'s permission → list rules', async () => {
  const w = boot({ webMode: true, granted: false });
  assert.equal((await w.send('hello', {})).result.web, false);
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).error, 'host_not_allowed');
});

test('LF-100716: switch on but the server in list mode (web not asked) → list rules', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('hello', {})).result.web, true);
  assert.equal((await w.send('start', { url: WEB, hosts: H })).error, 'host_not_allowed');
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: false })).error, 'host_not_allowed');
  assert.equal(w.calls.created.length, 0);
  // A list run stays a list run: a later command cannot widen it.
  assert.equal((await w.send('start', START)).ok, true);
  assert.equal((await w.send('open', { url: WEB, hosts: H, web: true })).error, 'host_not_allowed');
  assert.deepEqual(w.calls.updated.map((u) => u.url), [PAGE], 'only the start navigated: the open was refused before navigating');
});

test('LF-100716: both on → any https site; the denylist is refused at start and on open', async () => {
  const w = boot({ webMode: true });
  const r = await w.send('start', { url: WEB, hosts: H, web: true });
  assert.equal(r.ok, true);
  assert.equal(r.result.web, true);
  for (const url of ['https://lf.outsmartis.dev/admin', 'https://www.lfimovida.pt/', 'https://mail.google.com/', 'https://webmail.empresa.pt/',
    'https://127.0.0.1/', 'https://192.168.1.1/', 'https://[::1]/', 'http://www.example-restaurante.pt/', 'https://intranet/']) {
    assert.equal((await w.send('open', { url, hosts: H, web: true })).error, 'host_not_allowed', url);
    assert.equal((await w.send('start', { url, hosts: H, web: true })).error, 'host_not_allowed', url);
  }
});

test('LF-100716: a redirect onto a denied host ends a whole-web run', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  w.tabs.get(10).url = 'https://mail.google.com/mail/u/0/';
  w.chrome.tabs.onUpdated.fire(10, { url: 'https://mail.google.com/mail/u/0/' }, {});
  assert.equal(await eventually(async () => (await w.send('snapshot', {})).error, 'host_not_allowed'), 'host_not_allowed');
});

test('LF-100716: turning the switch off mid-run narrows the run back to the list', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  w.chrome.storage.onChanged.fire({ webMode: { newValue: false } }, 'local');
  assert.equal((await w.send('snapshot', {})).error, 'host_not_allowed');
});

test('LF-100716: whole-web fetch still only downloads from the page\'s own host', async () => {
  const w = boot({ webMode: true, driver: { resolveDownload: { ok: true, kind: 'href', href: 'https://cdn.other-site.pt/a.pdf' } } });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  assert.equal((await w.send('fetch', { n: 1, hosts: H, web: true })).error, 'host_not_allowed');
  assert.equal(w.calls.downloads.length, 0);
});

// ---------------------------------------------------------------- LF-100716 fix round 1 (t44 + adversarial)

test('LF-100716 MED-1: the policy portal is never opened by a whole-web run (list runs still reach it)', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', { url: PAGE, hosts: H, web: true })).error, 'host_not_allowed');
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  assert.equal((await w.send('open', { url: PAGE, hosts: H, web: true })).error, 'host_not_allowed');
  assert.equal((await w.send('start', START)).ok, true, 'a policy (list) run still opens the portal');
});

test('LF-100716: logged-in sites (bank, Finanças, Drive, LinkedIn) are refused on a whole-web run', async () => {
  const w = boot({ webMode: true });
  for (const url of ['https://www.cgd.pt/', 'https://www.portaldasfinancas.gov.pt/', 'https://drive.google.com/', 'https://www.linkedin.com/feed/']) {
    assert.equal((await w.send('start', { url, hosts: H, web: true })).error, 'host_not_allowed', url);
  }
  assert.equal(w.calls.created.length, 0);
});

test('LF-100716: a whole-web run puts the denylist rules on the run tab BEFORE it loads, and removes them at stop', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  assert.deepEqual(w.calls.created, [{ url: 'about:blank', active: true }]);
  assert.deepEqual(w.calls.order.slice(0, 2), ['rules_on', `goto ${WEB}`]);
  const on = w.calls.rules[0];
  assert.deepEqual(on.removeRuleIds, [1, 2, 3, 4, 5, 6, 7]);
  // LF-100715: + the POST rule (7), since a whole-web run never allows postbacks.
  assert.equal(on.addRules.length, 6, 'sem lista explícita, sem regra 6; com a regra 7 (POST)');
  assert.equal(on.addRules[5].id, 7);
  for (const r of on.addRules.slice(0, 5)) {
    assert.deepEqual(r.condition.tabIds, [10]);
    assert.deepEqual(r.condition.resourceTypes, ['main_frame', 'sub_frame', 'xmlhttprequest']);
    assert.equal(r.action.type, 'block');
  }
  for (const d of ['mail.google.com', 'lfimovida.pt', 'nip.io']) assert.ok(on.addRules[0].condition.requestDomains.includes(d), d);
  // LF-100716 (TOConline): sites com sessão e o portal numa regra própria (a única que a lista explícita pode excluir).
  for (const d of ['cgd.pt', RV]) assert.ok(on.addRules[4].condition.requestDomains.includes(d), d);
  assert.equal(on.addRules[4].condition.excludedRequestDomains, undefined, 'nunca exclusões (apanhariam subdomínios)');
  await w.send('stop', {});
  assert.deepEqual(w.calls.rules.at(-1), { removeRuleIds: [1, 2, 3, 4, 5, 6, 7], addRules: [] });
});

test('LF-100716: a list run gets no whole-web rules (and clears any left over): only the POST block', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', START)).ok, true);
  assert.ok(w.calls.rules.every((u) => u.addRules.every((r) => r.id === 7)));
  assert.deepEqual(w.calls.rules[0].removeRuleIds, [1, 2, 3, 4, 5, 6, 7]);
});

test('LF-100716: a redirect off-host also removes the run tab rules', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  w.tabs.get(10).url = 'https://mail.google.com/';
  w.chrome.tabs.onUpdated.fire(10, { url: 'https://mail.google.com/' }, {});
  assert.equal(await eventually(async () => w.calls.order.at(-1), 'rules_off'), 'rules_off');
});

test('LF-100716: a whole-web download that ends on a denied host is cancelled and deleted', async () => {
  const w = boot({ webMode: true, finalUrl: 'https://10.0.0.1/a.pdf', referrer: WEB, driver: { resolveDownload: { ok: true, kind: 'href', href: `${WEB}.pdf` } } });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  assert.equal((await w.send('fetch', { n: 1, hosts: H, web: true })).error, 'download_host_not_allowed');
  assert.deepEqual(w.calls.discarded, ['cancel 99', 'removeFile 99', 'erase 99']);
});

test('LF-100716 LOW-2: a whole-web download that is not a document is cancelled and deleted; a PDF is kept', async () => {
  const w = boot({ webMode: true, filename: '/home/ana/Downloads/setup.exe', referrer: WEB, driver: { resolveDownload: { ok: true, kind: 'href', href: `${WEB}.pdf` } } });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  assert.equal((await w.send('fetch', { n: 1, hosts: H, web: true })).error, 'download_type_not_allowed');
  assert.deepEqual(w.calls.discarded, ['cancel 99', 'removeFile 99', 'erase 99']);

  const ok = boot({ webMode: true, referrer: WEB, driver: { resolveDownload: { ok: true, kind: 'href', href: `${WEB}.pdf` } } });
  assert.equal((await ok.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  const r = await ok.send('fetch', { n: 1, hosts: H, web: true });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.deepEqual(ok.calls.discarded, []);
});

test('LF-100716: a list (policy) run keeps any file type, as before', async () => {
  const w = boot({ filename: '/home/ana/Downloads/Apolice.zip', driver: { resolveDownload: { ok: true, kind: 'href', href: `https://${RV}/Doc.ashx?id=1` } } });
  assert.equal((await w.send('start', START)).ok, true);
  const r = await w.send('fetch', { n: 1, hosts: H });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.deepEqual(w.calls.discarded, []);
});

// ---------------------------------------------------------------- LF-100716: downloads a page starts by itself

function pageDownload(w, id, { url, finalUrl, referrer, filename = '' }) {
  const item = { id, url, finalUrl: finalUrl || url, referrer, filename, state: 'in_progress', startTime: new Date().toISOString() };
  w.downloads.set(id, item);
  w.chrome.downloads.onCreated.fire({ ...item });
  return item;
}
const settle = () => new Promise((r) => setTimeout(r, 30));

test('LF-100716: a download the page starts by itself in a whole-web run is checked like fetch_document', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  // Not a document: refused once Chrome knows the file name.
  const exe = pageDownload(w, 50, { url: 'https://www.example-restaurante.pt/get?id=1', referrer: WEB });
  await settle();
  assert.deepEqual(w.calls.discarded, [], 'no name yet: nothing decided');
  exe.filename = '/home/ana/Downloads/setup.exe';
  w.chrome.downloads.onChanged.fire({ id: 50, filename: { current: exe.filename } });
  await settle();
  assert.deepEqual(w.calls.discarded, ['cancel 50', 'removeFile 50', 'erase 50']);
  // Redirected to a denied host: refused at once.
  pageDownload(w, 51, { url: 'https://www.example-restaurante.pt/menu.pdf', finalUrl: 'https://192.168.1.1/menu.pdf', referrer: WEB });
  await settle();
  assert.deepEqual(w.calls.discarded.slice(3), ['cancel 51', 'removeFile 51', 'erase 51']);
  // A PDF from the run's site is kept.
  pageDownload(w, 52, { url: 'https://www.example-restaurante.pt/menu.pdf', referrer: WEB, filename: '/home/ana/Downloads/menu.pdf' });
  await settle();
  assert.equal(w.calls.discarded.length, 6);
});

test('LF-100716: downloads from other tabs, list runs, or after the run stopped are left alone', async () => {
  const w = boot({ webMode: true });
  assert.equal((await w.send('start', { url: WEB, hosts: H, web: true })).ok, true);
  pageDownload(w, 60, { url: 'https://outro.pt/setup.exe', referrer: 'https://outro.pt/', filename: '/d/setup.exe' });
  await w.send('stop', {});
  pageDownload(w, 61, { url: 'https://www.example-restaurante.pt/setup.exe', referrer: WEB, filename: '/d/setup.exe' });
  const list = boot({ webMode: true });
  assert.equal((await list.send('start', START)).ok, true);
  pageDownload(list, 62, { url: `https://${RV}/x.zip`, referrer: PAGE, filename: '/d/x.zip' });
  await settle();
  assert.deepEqual(w.calls.discarded, []);
  assert.deepEqual(list.calls.discarded, []);
});

// ------------------------------------------- LF-100716 (TOConline, André 13/11): explicit allow list

const TOC = 'https://app.toconline.pt/';

test('LF-100716 (TOConline): the run\'s allow list opens a logged-in/portal host on the whole web; not without it, not in list mode', async () => {
  const w = boot({ webMode: true });
  // Without allow: the policy portal and a bank stay refused on the whole web.
  assert.equal((await w.send('start', { url: PAGE, hosts: H, web: true })).error, 'host_not_allowed');
  assert.equal((await w.send('start', { url: 'https://www.cgd.pt/', hosts: H, web: true, allow: ['app.toconline.pt'] })).error, 'host_not_allowed');
  // With allow: allowed (a policy host in allow is dropped: still refused), and DNR rule 6 allows the exact host only.
  assert.equal((await w.send('start', { url: PAGE, hosts: H, web: true, allow: [RV] })).error, 'host_not_allowed', 'allow never beats the policy portal');
  const r = await w.send('start', { url: 'https://www.cgd.pt/', hosts: H, web: true, allow: [RV, 'lf.outsmartis.dev', 'www.cgd.pt'] });
  assert.equal(r.ok, true, JSON.stringify(r));
  const on = w.calls.rules.filter((u) => u.addRules.length).at(-1);
  assert.equal(on.addRules[5].id, 6);
  assert.equal(on.addRules[5].action.type, 'allow');
  assert.equal(on.addRules[5].condition.regexFilter, '^https://(www\\.cgd\\.pt)(?::443)?(?:[/?#]|$)', 'exact host only, never the platform or the portal');
  // A later click with a WIDER allow list than the run's is narrowed to the run's.
  const w2 = boot({ webMode: true });
  assert.equal((await w2.send('start', { url: TOC, hosts: [], web: true, allow: ['app.toconline.pt'] })).ok, true);
  const wider = await w2.send('open', { url: 'https://www.cgd.pt/', hosts: [], web: true, allow: ['app.toconline.pt', 'www.cgd.pt'] });
  assert.equal(wider.error, 'host_not_allowed');
  assert.ok(!w2.calls.updated.some((u) => u.url === 'https://www.cgd.pt/'), 'the tab never goes there');
  // Switch off (list rules): allow is ignored.
  const w3 = boot({ webMode: false });
  assert.equal((await w3.send('start', { url: TOC, hosts: [], web: true, allow: ['app.toconline.pt'] })).error, 'host_not_allowed');
});

test('LF-100716 (TOConline): the allow list never opens the platform, webmail or an IP', async () => {
  const w = boot({ webMode: true });
  for (const url of ['https://lf.outsmartis.dev/', 'https://mail.google.com/', 'https://192.168.1.1/', 'https://webmail.empresa.pt/']) {
    const host = new URL(url).hostname;
    assert.equal((await w.send('start', { url, hosts: [host], web: true, allow: [host] })).error, 'host_not_allowed', url);
  }
  assert.equal(w.calls.created.length, 0);
});

test('LF-100716 (TOConline): an invoice download from an allowed host is kept (pdf and xml)', async () => {
  for (const filename of ['/home/ana/Downloads/FT 2026-10.pdf', '/home/ana/Downloads/saft.xml']) {
    const w = boot({ webMode: true, filename, referrer: TOC, driver: { resolveDownload: { ok: true, kind: 'href', href: `${TOC}doc/1` } } });
    assert.equal((await w.send('start', { url: TOC, hosts: [], web: true, allow: ['app.toconline.pt'] })).ok, true);
    const r = await w.send('fetch', { n: 1, hosts: [], web: true, allow: ['app.toconline.pt'] });
    assert.equal(r.ok, true, `${filename} ${JSON.stringify(r)}`);
    assert.deepEqual(w.calls.discarded, [], filename);
  }
  // A logged-in host named in the allow list: its download is kept too.
  const CGD = 'https://www.cgd.pt/';
  const w = boot({ webMode: true, referrer: CGD, driver: { resolveDownload: { ok: true, kind: 'href', href: `${CGD}doc/1.pdf` } } });
  assert.equal((await w.send('start', { url: CGD, hosts: [], web: true, allow: ['www.cgd.pt'] })).ok, true);
  const r = await w.send('fetch', { n: 1, hosts: [], web: true, allow: ['www.cgd.pt'] });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.deepEqual(w.calls.discarded, []);
});

// ------------------------------------------------------------------ LF-100714

test('LF-100714: the run tab, and only the run tab, goes into a «Mida» tab group', async () => {
  const w = boot();
  await w.send('start', START);
  assert.deepEqual(w.calls.grouped, [[10]]);
  assert.deepEqual(w.calls.groupUpdates, [{ id: 5, title: 'Mida', color: 'purple' }]);
  assert.ok(!w.calls.grouped.flat().includes(1), 'the platform tab is never grouped');
});

test('LF-100714: a real input in the run tab pauses; «Continuar» lets the waiting command through', async () => {
  const w = boot();
  await w.send('start', START);
  w.raw({ kind: 'driver-pause' }, { id: 'ext', tab: { id: 10 } });
  await new Promise((r) => setTimeout(r, 20));
  assert.ok(w.calls.exec.some((c) => c.func && c.func.includes('setPaused') && c.args[0] === true), 'banner shows the pause');
  const waiting = w.send('snapshot', {});
  setTimeout(() => w.raw({ kind: 'driver-resume' }, { id: 'ext', tab: { id: 10 } }), 300);
  assert.equal((await waiting).ok, true);
});

test('LF-100714 (t3z): a pause by clicking a link survives the navigation: the new page gets the driver and the «Continuar» banner', async () => {
  const w = boot();
  await w.send('start', START);
  w.raw({ kind: 'driver-pause' }, { id: 'ext', tab: { id: 10 } });
  await new Promise((r) => setTimeout(r, 20));
  const before = w.calls.exec.length;
  // The click navigated the run tab: a new page on an allowed host finished loading.
  w.tabs.get(10).url = `https://${RV}/outra`;
  w.chrome.tabs.onUpdated.fire(10, { status: 'complete' }, {});
  const reinjected = await eventually(() => w.calls.exec.slice(before).some((c) => c.tabId === 10 && c.files && c.files.includes('driver.js')), true);
  assert.equal(reinjected, true, 'the driver is injected into the new page');
  const shown = await eventually(() => w.calls.exec.slice(before).some((c) => c.tabId === 10 && c.func && c.func.includes('setPaused') && c.args[0] === true), true);
  assert.equal(shown, true, 'the new page shows the pause banner with «Continuar»');
  // «Continuar» from the new page lets the waiting command through.
  const waiting = w.send('snapshot', {});
  setTimeout(() => w.raw({ kind: 'driver-resume' }, { id: 'ext', tab: { id: 10 } }), 100);
  assert.equal((await waiting).ok, true);
});

test('LF-100714: a page load while NOT paused, or in another tab, injects nothing', async () => {
  const w = boot();
  await w.send('start', START);
  const before = w.calls.exec.length;
  w.chrome.tabs.onUpdated.fire(10, { status: 'complete' }, {});
  w.raw({ kind: 'driver-pause' }, { id: 'ext', tab: { id: 10 } });
  await new Promise((r) => setTimeout(r, 20));
  const afterPause = w.calls.exec.length;
  w.chrome.tabs.onUpdated.fire(1, { status: 'complete' }, {});
  await new Promise((r) => setTimeout(r, 30));
  const injects = (from, to) => w.calls.exec.slice(from, to).filter((c) => c.files);
  assert.deepEqual(injects(before, afterPause), [], 'not paused: no inject');
  assert.deepEqual(injects(afterPause), [], 'another tab: no inject');
});

test('LF-100714: paused with no «Continuar» → paused_by_user; a pause from another tab is ignored', async () => {
  const w = boot();
  w.lib.LIMITS.pauseWaitMs = 250;
  await w.send('start', START);
  w.raw({ kind: 'driver-pause' }, { id: 'ext', tab: { id: 777 } });
  await new Promise((r) => setTimeout(r, 20));
  assert.equal((await w.send('snapshot', {})).ok, true, 'not the run tab');
  w.raw({ kind: 'driver-pause' }, { id: 'ext', tab: { id: 10 } });
  await new Promise((r) => setTimeout(r, 20));
  const t0 = Date.now();
  assert.equal((await w.send('click', { n: 1, hosts: H })).error, 'paused_by_user');
  assert.ok(Date.now() - t0 >= 200, 'it waited for the person first');
});

test('LF-100714: «Parar» from the conversation answers at once while a command waits on a pause', async () => {
  const w = boot();
  w.lib.LIMITS.pauseWaitMs = 5000;
  await w.send('start', START);
  w.raw({ kind: 'driver-pause' }, { id: 'ext', tab: { id: 10 } });
  await new Promise((r) => setTimeout(r, 20));
  const waiting = w.send('snapshot', {});
  const t0 = Date.now();
  assert.equal((await w.send('stop', {})).ok, true);
  assert.ok(Date.now() - t0 < 1000, 'stop did not queue behind the paused command');
  assert.equal((await waiting).error, 'stopped_by_user');
});

test('LF-100714: 30 actions per task (start, open, click, fetch; snapshots are free), then run_limit and stopped', async () => {
  const w = boot();
  w.lib.LIMITS.runActions = 3;
  await w.send('start', START); // 1
  assert.equal((await w.send('snapshot', {})).ok, true);
  assert.equal((await w.send('snapshot', {})).ok, true);
  assert.equal((await w.send('click', { n: 1, hosts: H })).ok, true); // 2
  assert.equal((await w.send('open', { url: PAGE, hosts: H })).ok, true); // 3
  assert.equal((await w.send('click', { n: 1, hosts: H })).error, 'run_limit'); // 4
  assert.equal((await w.send('snapshot', {})).error, 'stopped_by_user');
  // A new task starts with a fresh count.
  assert.equal((await w.send('start', START)).ok, true);
  assert.equal((await w.send('click', { n: 1, hosts: H })).ok, true);
});

test('LF-100714: 10 minutes per task, then run_limit', async () => {
  const w = boot();
  w.lib.LIMITS.runMs = 1500; // start alone waits ~300 ms for the tab to load
  await w.send('start', START);
  assert.equal((await w.send('snapshot', {})).ok, true);
  await new Promise((r) => setTimeout(r, 1600));
  assert.equal((await w.send('snapshot', {})).error, 'run_limit');
});

test('LF-100714: the default limits are 10 minutes, 30 actions and a 25 s pause wait', () => {
  const w = boot();
  assert.equal(w.lib.LIMITS.runMs, 600000);
  assert.equal(w.lib.LIMITS.runActions, 30);
  assert.equal(w.lib.LIMITS.pauseWaitMs, 25000);
});

// ------------------------------------------------------------- LF-100715: type, scroll, back, no POST

const SITE_START = { url: PAGE, hosts: H, allowPostback: false };

test('LF-100715 (Vitor 17/11): every run blocks POST navigations from the run tab, the policy portal (postbacks) included', async () => {
  const w = boot();
  assert.equal((await w.send('start', SITE_START)).ok, true);
  const on = w.calls.rules.at(-1);
  assert.deepEqual(on.addRules, [{ id: 7, priority: 3, action: { type: 'block' },
    condition: { tabIds: [10], resourceTypes: ['main_frame', 'sub_frame'], requestMethods: ['post'] } }]);
  await w.send('stop', {});
  assert.deepEqual(w.calls.rules.at(-1).addRules, [], 'removed at stop');

  const portal = boot();
  assert.equal((await portal.send('start', START)).ok, true);
  assert.deepEqual(portal.calls.rules.at(-1).addRules.map((r) => r.id), [7], 'the policy portal run is blocked too (only our own postback lifts it)');
  assert.deepEqual(portal.calls.order.slice(0, 2), ['rules_on', `goto ${PAGE}`], 'before the first load');
});

test('Vitor 17/11: list mode installs the rules BEFORE the site loads; if Chrome refuses them the site is never opened', async () => {
  const w = boot();
  assert.equal((await w.send('start', SITE_START)).ok, true);
  assert.deepEqual(w.calls.order.slice(0, 2), ['rules_on', `goto ${PAGE}`]);

  const bad = boot({ rulesFail: (u) => u.addRules.length > 0 });
  const r = await bad.send('start', SITE_START);
  assert.equal(r.error, 'rules_failed');
  assert.ok(!bad.calls.updated.some((u) => u.url === PAGE), 'the site was never opened');
  assert.ok(bad.calls.order.includes('remove 10'), 'the blank tab it made is closed');
  assert.equal((await bad.send('snapshot', {})).error, 'stopped_by_user', 'and no later command runs');

  // An existing run tab whose new rules are refused is not navigated either (and is not closed).
  let adds = 0;
  const again = boot({ rulesFail: (u) => u.addRules.length > 0 && ++adds > 1 });
  assert.equal((await again.send('start', SITE_START)).ok, true);
  const before = again.calls.updated.length;
  assert.equal((await again.send('start', SITE_START)).error, 'rules_failed');
  assert.equal(again.calls.updated.length, before);
  assert.ok(!again.calls.order.some((o) => o.startsWith('remove')));
});

test('Vitor 17/11: no declarativeNetRequest at all = fail closed (start refused, nothing opened)', async () => {
  const w = boot();
  delete w.chrome.declarativeNetRequest;
  assert.equal((await w.send('start', START)).error, 'rules_failed');
  assert.ok(!w.calls.updated.some((u) => u.url === PAGE));
});

test('Vitor 17/11: a portal postback lifts the POST block only for its own navigation, then puts it back', async () => {
  const w = boot({ driver: { click: { ok: true, kind: 'postback', target: 'ctl00$x', argument: '' },
    onPostback: () => setTimeout(() => { w.chrome.tabs.onUpdated.fire(10, { status: 'loading' }); w.chrome.tabs.onUpdated.fire(10, { status: 'complete' }); }, 5) } });
  assert.equal((await w.send('start', START)).ok, true);
  w.calls.order.length = 0;
  assert.equal((await w.send('click', { n: 1, hosts: H, allowPostback: true })).ok, true);
  assert.deepEqual(w.calls.order, ['post_off', 'postback', 'post_on']);
  assert.deepEqual(w.calls.rules.at(-1).addRules, [{ id: 7, priority: 3, action: { type: 'block' },
    condition: { tabIds: [10], resourceTypes: ['main_frame', 'sub_frame'], requestMethods: ['post'] } }]);
});

test('Vitor 17/11: postback fail-closed paths: lift refused → nothing fired; put-back refused → the run stops; not a link → block back', async () => {
  const click = { ok: true, kind: 'postback', target: 'ctl00$x', argument: '' };
  const lift = boot({ driver: { click }, rulesFail: (u) => u.addRules.length === 0 && u.removeRuleIds.length === 1 });
  await lift.send('start', START);
  assert.equal((await lift.send('click', { n: 1, hosts: H, allowPostback: true })).error, 'rules_failed');
  assert.ok(!lift.calls.order.includes('postback'), 'nothing fired without the block lifted');

  const back = boot({ driver: { click }, rulesFail: (u) => u.addRules.length === 1 && u.removeRuleIds.length === 1 });
  await back.send('start', START);
  assert.equal((await back.send('click', { n: 1, hosts: H, allowPostback: true })).error, 'rules_failed');
  assert.equal(back.calls.order.at(-1), 'driver_stop', 'the run is stopped');
  assert.equal((await back.send('snapshot', {})).error, 'stopped_by_user');

  const nolink = boot({ driver: { click, postback: false } });
  await nolink.send('start', START);
  nolink.calls.order.length = 0;
  assert.equal((await nolink.send('click', { n: 1, hosts: H, allowPostback: true })).error, 'not_a_link');
  assert.deepEqual(nolink.calls.order, ['post_off', 'postback', 'post_on']);
});

test('Vitor 17/11: a run started without postbacks never lifts the block, even if a command asks', async () => {
  const w = boot({ driver: { click: { ok: true, kind: 'postback', target: 'ctl00$x', argument: '' } } });
  await w.send('start', SITE_START);
  w.calls.order.length = 0;
  assert.equal((await w.send('click', { n: 1, hosts: H, allowPostback: true })).error, 'postback_not_allowed');
  assert.deepEqual(w.calls.order, []);
});

test('Vitor 17/11: «Parar» while a postback is in flight: the block is not re-added over the stopped run', async () => {
  let w;
  w = boot({ driver: { click: { ok: true, kind: 'postback', target: 'ctl00$x', argument: '' },
    onPostback: () => setTimeout(() => { w.send('stop', {}); }, 1) } });
  await w.send('start', START);
  w.calls.order.length = 0;
  const r = await w.send('click', { n: 1, hosts: H, allowPostback: true });
  assert.equal(r.error, 'stopped_by_user');
  assert.ok(!w.calls.order.includes('post_on'), w.calls.order.join(','));
  assert.equal(w.calls.rules.at(-1).addRules.length, 0, 'rules stay removed');
});

test('Vitor 17/11: a postback download lifts the block for its own navigation and puts it back', async () => {
  const w = boot({ driver: { resolveDownload: { ok: true, kind: 'postback', target: 'ctl00$dl', argument: '' },
    onPostback: () => setTimeout(() => w.chrome.downloads.download({ url: `https://${RV}/Agentes/Doc.aspx` }), 2) } });
  await w.send('start', START);
  w.calls.order.length = 0;
  const r = await w.send('fetch', { n: 2, hosts: H, allowPostback: true });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.deepEqual(w.calls.order.filter((o) => o.startsWith('post')), ['post_off', 'postback', 'post_on']);
});

test('Vitor 17/11: «Parar» reaches the driver through stop() (cancels an action still animating)', async () => {
  const w = boot();
  await w.send('start', START);
  await w.send('stop', {});
  const call = w.calls.exec.filter((c) => c.func && c.func.includes('removeOverlay')).at(-1);
  assert.match(call.func, /__midaDriver\.stop\(\)/);
});

test('LF-100715: type sends field n and the text to the driver, then a fresh snapshot; never a submit flag', async () => {
  const w = boot();
  await w.send('start', SITE_START);
  const r = await w.send('type', { f: 2, text: 'Real Habitação', hosts: H });
  assert.equal(r.ok, true);
  assert.equal(typeof r.result.url, 'string', 'the answer is the page after typing');
  assert.deepEqual(w.calls.typed[0].slice(0, 2), [2, 'Real Habitação']);
  assert.equal((await w.send('type', { f: 2, text: 'x', hosts: H, submit: true })).error, 'bad_request');
  assert.equal((await w.send('type', { f: 2, text: 'linha\nnova', hosts: H })).error, 'bad_request');
  assert.equal((await w.send('type', { f: 2, text: 'x'.repeat(201), hosts: H })).error, 'bad_request');
  assert.equal(w.calls.typed.length, 1);
});

test('LF-100715: the driver refusing a field passes through (sensitive, gone)', async () => {
  const w = boot({ driver: { typeInto: { ok: false, error: 'field_not_allowed' } } });
  await w.send('start', SITE_START);
  assert.equal((await w.send('type', { f: 1, text: 'abc', hosts: H })).error, 'field_not_allowed');
});

test('LF-100715: scroll and back answer with a snapshot; back with no history is no_history', async () => {
  const w = boot();
  await w.send('start', SITE_START);
  assert.equal((await w.send('scroll', { direction: 'down', hosts: H })).ok, true);
  assert.deepEqual(w.calls.scrolled, ['down']);
  assert.equal((await w.send('scroll', { direction: 'left', hosts: H })).error, 'bad_request');
  assert.equal((await w.send('back', { hosts: H })).ok, true);
  assert.deepEqual(w.calls.back, [10]);
  assert.equal((await w.send('back', { hosts: H, url: 'https://evil.pt/' })).error, 'bad_request', 'back never takes a URL');

  const n = boot({ noHistory: true });
  await n.send('start', SITE_START);
  assert.equal((await n.send('back', { hosts: H })).error, 'no_history');
});

test('#1176 (Vitor 17/11): back after a followed link reopens the page the run left, though Chrome skipped that history entry', async () => {
  // Real Chrome (verified 147): after the driver's location.assign (no user gesture) tabs.goBack throws
  // «Cannot find a next page in history.» — noHistory models exactly that.
  const DOC = `https://${RV}/Agentes/Apolice.aspx?n=1`;
  let w;
  w = boot({ noHistory: true, driver: { onClick: () => setTimeout(() => {
    w.tabs.get(10).url = DOC; w.chrome.tabs.onUpdated.fire(10, { status: 'loading' }); w.chrome.tabs.onUpdated.fire(10, { status: 'complete' });
  }, 5) } });
  await w.send('start', SITE_START);
  const clicked = await w.send('click', { n: 1, hosts: H });
  assert.equal(clicked.result.url, DOC);
  const back = await w.send('back', { hosts: H });
  assert.equal(back.ok, true, `back failed: ${back.error}`);
  assert.equal(back.result.url, PAGE, 'back on the page the link was followed from');
  assert.deepEqual(w.calls.updated.at(-1), { id: 10, url: PAGE, active: undefined });
  assert.deepEqual(w.calls.back, [], 'the tab history (which Chrome skipped) is not used');
  // Nothing left to go back to inside the run: the tab history answers (here none).
  assert.equal((await w.send('back', { hosts: H })).error, 'no_history');
  // A new run never inherits the old run's pages (the old one left PAGE; the new one starts on DOC).
  w.tabs.get(10).url = PAGE;
  assert.equal((await w.send('click', { n: 1, hosts: H })).result.url, DOC);
  await w.send('start', { ...SITE_START, url: DOC });
  assert.equal((await w.send('back', { hosts: H })).error, 'no_history');
});

test('#1176: a remembered page the tab is already on (the person went back by hand) is skipped, not reloaded', async () => {
  const DOC = `https://${RV}/Agentes/Apolice.aspx?n=1`;
  let w;
  w = boot({ noHistory: true, driver: { onClick: () => setTimeout(() => {
    w.tabs.get(10).url = DOC; w.chrome.tabs.onUpdated.fire(10, { status: 'loading' }); w.chrome.tabs.onUpdated.fire(10, { status: 'complete' });
  }, 5) } });
  await w.send('start', SITE_START);
  assert.equal((await w.send('click', { n: 1, hosts: H })).result.url, DOC);
  w.tabs.get(10).url = PAGE; // the person's own «back»
  const updates = w.calls.updated.length;
  assert.equal((await w.send('back', { hosts: H })).error, 'no_history', 'falls to the tab history');
  assert.equal(w.calls.updated.length, updates, 'PAGE is not reloaded on itself');
});

test('#1176: back never reopens a remembered page the command does not allow', async () => {
  const WWW = 'www.realvidaseguros.pt';
  const OTHER = `https://${WWW}/x`;
  let w;
  w = boot({ noHistory: true, driver: { onClick: () => setTimeout(() => {
    w.tabs.get(10).url = PAGE + '?p=2'; w.chrome.tabs.onUpdated.fire(10, { status: 'loading' }); w.chrome.tabs.onUpdated.fire(10, { status: 'complete' });
  }, 5) } });
  await w.send('start', { ...SITE_START, url: OTHER, hosts: [RV, WWW] });
  assert.equal((await w.send('click', { n: 1, hosts: [RV, WWW] })).ok, true);
  const r = await w.send('back', { hosts: H });
  assert.equal(r.error, 'host_not_allowed');
  assert.equal(w.calls.updated.filter((u) => u.url === OTHER).length, 1, 'only the start opened it, back never did');
});

test('LF-100715: type, scroll and back count as actions (the 30-action limit)', async () => {
  const w = boot();
  await w.send('start', SITE_START);
  w.lib.LIMITS.runActions = 3;
  assert.equal((await w.send('scroll', { direction: 'down', hosts: H })).ok, true);
  assert.equal((await w.send('type', { f: 1, text: 'a', hosts: H })).ok, true);
  assert.equal((await w.send('back', { hosts: H })).error, 'run_limit');
});

// ------------------------------------------------------------- LF-100714 (Vitor's validation of #1168)

const RUN = { id: 'ext', tab: { id: 10 } };
const clicks = (w) => w.calls.exec.filter((c) => c.func && c.func.includes('.click(')).length;
const postbacks = (w) => w.calls.exec.filter((c) => c.func && c.func.includes('__doPostBack')).length;

test('LF-100714 (Vitor 1): a pause during the cursor animation: the driver does not click; after «Continuar» the platform gets the current page', async () => {
  const w = boot({ driver: { click: { ok: false, error: 'paused' } } });
  await w.send('start', START);
  const navBefore = w.calls.updated.length;
  const pending = w.send('click', { n: 1, hosts: H });
  setTimeout(() => w.raw({ kind: 'driver-resume' }, RUN), 150);
  const r = await pending;
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.equal(r.result.reread, true, 'a fresh snapshot, not the click result');
  assert.equal(r.result.url, PAGE);
  assert.equal(w.calls.updated.length, navBefore, 'the worker navigated nowhere');
  assert.ok(!JSON.stringify(r).includes('"paused"'), 'the internal «paused» never reaches the platform');
});

test('LF-100714 (Vitor 1): the driver refusing because of a pause, with no «Continuar» → paused_by_user', async () => {
  let w;
  // Real sequence: the driver's own pause message is sent in the same tick as its refusal.
  w = boot({ driver: { click: { ok: false, error: 'paused' }, onClick: () => w.raw({ kind: 'driver-pause' }, RUN) } });
  w.lib.LIMITS.pauseWaitMs = 200;
  await w.send('start', START);
  assert.equal((await w.send('click', { n: 1, hosts: H })).error, 'paused_by_user');
});

test('LF-100714 (Vitor 1): a pause that arrives while a postback click is being prepared: __doPostBack is never fired', async () => {
  let w;
  w = boot({ driver: { click: { ok: true, kind: 'postback', target: 'x', argument: '' }, onClick: () => w.raw({ kind: 'driver-pause' }, RUN) } });
  await w.send('start', START);
  const pending = w.send('click', { n: 1, hosts: H, allowPostback: true });
  setTimeout(() => w.raw({ kind: 'driver-resume' }, RUN), 200);
  const r = await pending;
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.equal(r.result.reread, true);
  assert.equal(postbacks(w), 0, 'the prepared postback was cancelled');
});

test('LF-100714 (Vitor 1): a pause during a download\'s cursor animation: nothing is downloaded', async () => {
  for (const variant of ['driver', 'message']) {
    let w;
    const driver = variant === 'driver'
      ? { resolveDownload: { ok: false, error: 'paused' } }
      : { resolveDownload: { ok: true, kind: 'href', href: `https://${RV}/doc.pdf` }, onResolve: () => w.raw({ kind: 'driver-pause' }, RUN) };
    w = boot({ driver });
    await w.send('start', START);
    const pending = w.send('fetch', { n: 1, hosts: H });
    setTimeout(() => w.raw({ kind: 'driver-resume' }, RUN), 200);
    const r = await pending;
    assert.equal(r.ok, true, `${variant}: ${JSON.stringify(r)}`);
    assert.equal(r.result.reread, true, variant);
    assert.deepEqual(w.calls.downloads, [], `${variant}: no download started`);
  }
});

test('LF-100714 (Vitor 2): the page changed during the pause: after «Continuar» a click with the old link number is not made; the new page is returned', async () => {
  const w = boot();
  await w.send('start', START);
  w.raw({ kind: 'driver-pause' }, RUN);
  await new Promise((r) => setTimeout(r, 20));
  // The person navigates while paused.
  w.tabs.get(10).url = `https://${RV}/Agentes/Outra.aspx`;
  const pending = w.send('click', { n: 3, hosts: H });
  setTimeout(() => w.raw({ kind: 'driver-resume' }, RUN), 150);
  const r = await pending;
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.equal(r.result.reread, true);
  assert.equal(r.result.url, `https://${RV}/Agentes/Outra.aspx`, 'the current page, so Mida picks a link that exists');
  assert.equal(clicks(w), 0, 'the stale click was never sent to the page');
});

test('LF-100714 (Vitor 2): paused and resumed BETWEEN two commands: the next click is re-read first; a click after that snapshot goes through', async () => {
  const w = boot();
  await w.send('start', START);
  w.raw({ kind: 'driver-pause' }, RUN);
  await new Promise((r) => setTimeout(r, 20));
  w.raw({ kind: 'driver-resume' }, RUN);
  await new Promise((r) => setTimeout(r, 20));
  const r1 = await w.send('click', { n: 1, hosts: H });
  assert.equal(r1.result.reread, true, 'the platform had not seen the page since the pause');
  assert.equal(clicks(w), 0);
  const r2 = await w.send('click', { n: 1, hosts: H });
  assert.equal(r2.ok, true);
  assert.equal(r2.result.reread, undefined, 'after the re-read the click is normal');
  assert.equal(clicks(w), 1);
});

test('LF-100714: with no pause, clicks and snapshots behave as before (no re-read)', async () => {
  const w = boot();
  await w.send('start', START);
  const r = await w.send('click', { n: 1, hosts: H });
  assert.equal(r.ok, true);
  assert.equal(r.result.reread, undefined);
  assert.equal(clicks(w), 1);
  const s = await w.send('snapshot', {});
  assert.equal(s.result.reread, undefined);
});

test('LF-100714 (Vitor) × LF-100715: type follows the same pause rules (animation pause, stale field number)', async () => {
  const w = boot({ driver: { typeInto: { ok: false, error: 'paused' } } });
  await w.send('start', SITE_START);
  const pending = w.send('type', { f: 1, text: 'abc', hosts: H });
  setTimeout(() => w.raw({ kind: 'driver-resume' }, RUN), 150);
  const r = await pending;
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.equal(r.result.reread, true, 'driver refused during the animation → the current page');

  const v = boot();
  await v.send('start', SITE_START);
  v.raw({ kind: 'driver-pause' }, RUN);
  await new Promise((res) => setTimeout(res, 20));
  v.tabs.get(10).url = `https://${RV}/Agentes/Outra.aspx`;
  const waiting = v.send('type', { f: 2, text: 'Real', hosts: H });
  setTimeout(() => v.raw({ kind: 'driver-resume' }, RUN), 150);
  const r2 = await waiting;
  assert.equal(r2.result.reread, true);
  assert.equal(r2.result.url, `https://${RV}/Agentes/Outra.aspx`);
  assert.deepEqual(v.calls.typed, [], 'the stale field number was never typed into');
});

// ------------------------------------------------------------- LF-100714 (Vitor's re-test of 3abe5cc74)

test('LF-100714 (Vitor re-test 2): a late «paused» reply after «Continuar» does not pause the task again', async () => {
  let w;
  // Pause and «Continuar» both happen during the cursor animation; the driver's refusal arrives after them.
  const drv = { click: { ok: false, error: 'paused' } };
  drv.onClick = () => { w.raw({ kind: 'driver-pause' }, RUN); w.raw({ kind: 'driver-resume' }, RUN); delete drv.onClick; };
  w = boot({ driver: drv });
  w.lib.LIMITS.pauseWaitMs = 400;
  await w.send('start', START);
  const r = await w.send('click', { n: 1, hosts: H });
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.equal(r.result.reread, true, 'the click was not made; Mida gets the current page');
  assert.equal(clicks(w), 1, 'one driver call, refused');
  drv.click = { ok: true, kind: 'href' }; // the person's next page; the driver acts normally again
  const t0 = Date.now();
  const next = await w.send('click', { n: 1, hosts: H });
  assert.equal(next.ok, true, JSON.stringify(next));
  assert.ok(Date.now() - t0 < 300, 'the next command did not wait on a pause: the task is not paused');
  assert.equal(next.result.reread, undefined, 'after the re-read the next click is a normal click');
  assert.equal(clicks(w), 2);
  const banner = w.calls.exec.filter((c) => c.func && c.func.includes('setPaused')).map((c) => c.args[0]);
  assert.equal(banner.at(-1), false, 'the banner ends showing Mida in control, not «em pausa»');
});

test('LF-100714 (Vitor 2nd re-test 1): the pause notice arrives 650 ms after the refusal: the worker waits for «Continuar» of THAT pause', async () => {
  let w;
  // Vitor's timing: the driver refuses (reply carries pause id p-1); the driver-pause notice lands 650 ms later.
  w = boot({ driver: { click: { ok: false, error: 'paused', pause: 'p-1' }, onClick: () => setTimeout(() => w.raw({ kind: 'driver-pause', pause: 'p-1' }, RUN), 650) } });
  await w.send('start', START);
  const pending = w.send('click', { n: 1, hosts: H });
  setTimeout(() => w.raw({ kind: 'driver-resume', pause: 'p-1' }, RUN), 900);
  const t0 = Date.now();
  const r = await pending;
  assert.equal(r.ok, true, JSON.stringify(r));
  assert.equal(r.result.reread, true);
  assert.ok(Date.now() - t0 >= 850, `the page came back only after «Continuar» (${Date.now() - t0} ms)`);
  // The late notice (650 ms) did not open a second pause: the next command does not wait.
  const t1 = Date.now();
  assert.equal((await w.send('snapshot', {})).ok, true);
  assert.ok(Date.now() - t1 < 150, 'no pause left open');
});

test('LF-100714 (Vitor 2nd re-test 1): a resolved pause is never reopened by its own late notice or reply', async () => {
  let w;
  const drv = { click: { ok: false, error: 'paused', pause: 'p-7' } };
  // Notice and «Continuar» of p-7 arrive before the refusal reply; then a duplicate late notice.
  drv.onClick = () => { w.raw({ kind: 'driver-pause', pause: 'p-7' }, RUN); w.raw({ kind: 'driver-resume', pause: 'p-7' }, RUN); delete drv.onClick; };
  w = boot({ driver: drv });
  w.lib.LIMITS.pauseWaitMs = 400;
  await w.send('start', START);
  const t0 = Date.now();
  const r = await w.send('click', { n: 1, hosts: H });
  assert.equal(r.result.reread, true);
  assert.ok(Date.now() - t0 < 300, 'p-7 was already resolved: no wait');
  w.raw({ kind: 'driver-pause', pause: 'p-7' }, RUN);
  await new Promise((res) => setTimeout(res, 30));
  const t1 = Date.now();
  assert.equal((await w.send('snapshot', {})).ok, true);
  assert.ok(Date.now() - t1 < 150, 'a duplicate notice of a resolved pause does not pause');
  // A NEW pause (another id) still pauses.
  w.raw({ kind: 'driver-pause', pause: 'p-8' }, RUN);
  await new Promise((res) => setTimeout(res, 30));
  assert.equal((await w.send('snapshot', {})).error, 'paused_by_user');
});
test('LF-100714 (Vitor re-test 3): with the action budget used up, the re-read after a pause still returns the page; the refused action is refunded', async () => {
  // Budget: start + 1 action.
  const w = boot();
  w.lib.LIMITS.runActions = 2;
  await w.send('start', START);
  w.raw({ kind: 'driver-pause' }, RUN);
  await new Promise((r) => setTimeout(r, 20));
  w.raw({ kind: 'driver-resume' }, RUN);
  await new Promise((r) => setTimeout(r, 20));
  const reread = await w.send('click', { n: 1, hosts: H });
  assert.equal(reread.ok, true, JSON.stringify(reread));
  assert.equal(reread.result.reread, true, 'a re-read, not run_limit');
  assert.equal((await w.send('click', { n: 1, hosts: H })).ok, true, 'the one remaining action is still available');
  assert.equal((await w.send('click', { n: 1, hosts: H })).error, 'run_limit', 'then the budget ends the task as before');

  let v;
  const drv = { click: { ok: false, error: 'paused' } };
  drv.onClick = () => { v.raw({ kind: 'driver-pause' }, RUN); v.raw({ kind: 'driver-resume' }, RUN); delete drv.onClick; };
  v = boot({ driver: drv });
  v.lib.LIMITS.runActions = 2;
  await v.send('start', START);
  assert.equal((await v.send('click', { n: 1, hosts: H })).result.reread, true, 'the driver refused during the animation');
  drv.click = { ok: true, kind: 'href' };
  const again = await v.send('click', { n: 1, hosts: H });
  assert.equal(again.ok, true, `the refused click was refunded: ${JSON.stringify(again)}`);
  assert.equal((await v.send('click', { n: 1, hosts: H })).error, 'run_limit');
});

// ------------------------------------------------------------- LF-100714 (Vitor's 2nd re-test: storage, restart, time)

test('LF-100714 (Vitor 2nd re-test 2): a cancelled postback leaves ONE stored action; a service-worker restart does not charge it again', async () => {
  let w;
  w = boot({ driver: { click: { ok: true, kind: 'postback', target: 'x', argument: '' }, onClick: () => w.raw({ kind: 'driver-pause', pause: 'p-1' }, RUN) } });
  await w.send('start', START);
  const pending = w.send('click', { n: 1, hosts: H, allowPostback: true });
  setTimeout(() => w.raw({ kind: 'driver-resume', pause: 'p-1' }, RUN), 200);
  assert.equal((await pending).result.reread, true);
  assert.equal(postbacks(w), 0);
  assert.equal(w.calls.stored.actions, 1, 'storage: only the start is charged');
  assert.equal(w.calls.stored.paused, false);
  // The service worker is restarted from storage: the budget continues from 1, not 2.
  const v = boot({ session: w.calls.stored });
  v.lib.LIMITS.runActions = 2;
  assert.equal((await v.send('click', { n: 1, hosts: H })).ok, true, 'one action left after the restart');
  assert.equal(v.calls.stored.actions, 2);
  assert.equal((await v.send('click', { n: 1, hosts: H })).error, 'run_limit');
});

test('LF-100714 (Vitor 2nd re-test 2): every refund is in storage (driver refusal, download, pause after the checks)', async () => {
  // Driver refusal (click).
  let a;
  a = boot({ driver: { click: { ok: false, error: 'paused', pause: 'p-1' }, onClick: () => { a.raw({ kind: 'driver-pause', pause: 'p-1' }, RUN); a.raw({ kind: 'driver-resume', pause: 'p-1' }, RUN); } } });
  await a.send('start', START);
  await a.send('click', { n: 1, hosts: H });
  assert.equal(a.calls.stored.actions, 1, 'click refused by the driver');
  // Download refused because a pause landed while it was being resolved.
  let b;
  b = boot({ driver: { resolveDownload: { ok: true, kind: 'href', href: `https://${RV}/doc.pdf` }, onResolve: () => { b.raw({ kind: 'driver-pause', pause: 'p-2' }, RUN); b.raw({ kind: 'driver-resume', pause: 'p-2' }, RUN); } } });
  await b.send('start', START);
  assert.equal((await b.send('fetch', { n: 1, hosts: H })).result.reread, true);
  assert.deepEqual(b.calls.downloads, []);
  assert.equal(b.calls.stored.actions, 1, 'download cancelled');
  // A restart after the refusal keeps the same count.
  const c = boot({ session: b.calls.stored });
  c.lib.LIMITS.runActions = 2;
  assert.equal((await c.send('click', { n: 1, hosts: H })).ok, true);
  assert.equal((await c.send('click', { n: 1, hosts: H })).error, 'run_limit');
});

test('LF-100714 (Vitor 2nd re-test 2): the pause itself survives a service-worker restart; «Continuar» of that id resolves it', async () => {
  const w = boot();
  await w.send('start', START);
  w.raw({ kind: 'driver-pause', pause: 'p-3' }, RUN);
  await new Promise((r) => setTimeout(r, 30));
  assert.equal(w.calls.stored.paused, true);
  assert.equal(w.calls.stored.pauseId, 'p-3');
  const v = boot({ session: w.calls.stored });
  v.lib.LIMITS.pauseWaitMs = 2000;
  const waiting = v.send('snapshot', {});
  setTimeout(() => v.raw({ kind: 'driver-resume', pause: 'p-3' }, RUN), 150);
  assert.equal((await waiting).ok, true);
  assert.deepEqual(v.calls.stored.resolved, ['p-3']);
});

test('LF-100714 (Vitor LOW): the 10 minutes run out during the pause → run_limit, not a re-read', async () => {
  let w;
  w = boot({ driver: { click: { ok: false, error: 'paused', pause: 'p-1' }, onClick: () => w.raw({ kind: 'driver-pause', pause: 'p-1' }, RUN) } });
  // Time left when the action starts (700 ms); it runs out while the person holds the pause (resume at 1000 ms).
  w.lib.LIMITS.runMs = 700;
  await w.send('start', START);
  const pending = w.send('click', { n: 1, hosts: H });
  setTimeout(() => w.raw({ kind: 'driver-resume', pause: 'p-1' }, RUN), 1000);
  assert.equal((await pending).error, 'run_limit');
  assert.equal(w.calls.stored.stopped, true, 'the run is stopped, in storage too');
});

test('LF-100714 (Vitor 2nd re-test 1): after a navigation during the pause, the new page\'s banner gets the same pause id', async () => {
  const w = boot();
  await w.send('start', START);
  w.raw({ kind: 'driver-pause', pause: 'p-9' }, RUN);
  await new Promise((r) => setTimeout(r, 20));
  const before = w.calls.exec.length;
  w.tabs.get(10).url = `https://${RV}/outra`;
  w.chrome.tabs.onUpdated.fire(10, { status: 'complete' }, {});
  const shown = await eventually(() => w.calls.exec.slice(before).some((c) => c.func && c.func.includes('setPaused') && c.args[0] === true && c.args[1] === 'p-9'), true);
  assert.equal(shown, true, 'setPaused(true, "p-9") on the new page');
});

// t41 review of #1176 @44904c5 (type late reply).
test('LF-100714 × LF-100715 (Vitor re-test 2/3 for type): a late «paused» reply re-reads, does not re-pause, and refunds', async () => {
  let w;
  // Adapted to pause ids (Vitor's 2nd re-test): the driver's notice, «Continuar» and reply all name p-1.
  const drv = { typeInto: { ok: false, error: 'paused', pause: 'p-1' } };
  drv.onType = true;
  w = boot({ driver: drv });
  const origExec = w.chrome.scripting.executeScript;
  w.chrome.scripting.executeScript = async (inj) => {
    const s = String(inj.func || '');
    if (s.includes('typeInto') && drv.onType) { drv.onType = false; w.raw({ kind: 'driver-pause', pause: 'p-1' }, RUN); w.raw({ kind: 'driver-resume', pause: 'p-1' }, RUN); }
    return origExec(inj);
  };
  w.lib.LIMITS.runActions = 2; w.lib.LIMITS.pauseWaitMs = 400;
  w.lib.LIMITS.typeSettleMs = 0; // time only the pause wait, not the list-redraw settle
  await w.send('start', SITE_START);
  const r = await w.send('type', { f: 1, text: 'abc', hosts: H });
  assert.equal(r.ok, true, JSON.stringify(r)); assert.equal(r.result.reread, true);
  drv.typeInto = { ok: true };
  const t0 = Date.now();
  const n = await w.send('type', { f: 1, text: 'abc', hosts: H });
  assert.ok(Date.now() - t0 < 300, 'not paused'); assert.equal(n.ok, true, `refunded: ${JSON.stringify(n)}`);
  assert.equal((await w.send('type', { f: 1, text: 'x', hosts: H })).error, 'run_limit');
});

test('LF-100714 × LF-100715 (Vitor 2nd re-test): type refused, pause notice 650 ms later: waits for «Continuar» of that pause; refund stored', async () => {
  let w;
  w = boot({ driver: { typeInto: { ok: false, error: 'paused', pause: 'p-1' }, onType: true } });
  const origExec = w.chrome.scripting.executeScript;
  w.chrome.scripting.executeScript = async (inj) => {
    if (String(inj.func || '').includes('typeInto')) setTimeout(() => w.raw({ kind: 'driver-pause', pause: 'p-1' }, RUN), 650);
    return origExec(inj);
  };
  await w.send('start', SITE_START);
  const pending = w.send('type', { f: 1, text: 'abc', hosts: H });
  setTimeout(() => w.raw({ kind: 'driver-resume', pause: 'p-1' }, RUN), 900);
  const t0 = Date.now();
  const r = await pending;
  assert.equal(r.result.reread, true);
  assert.ok(Date.now() - t0 >= 850, 'returned only after «Continuar»');
  assert.equal(w.calls.stored.actions, 1, 'the refused type is not charged, in storage');
  assert.equal(w.calls.typed.length, 1, 'one driver call (refused), no retry');
});
