/*
 * Mida browser extension: service worker.
 * Receives platform commands from bridge.js, drives ONE run tab on the
 * allowlisted insurer host, and answers each command once.
 */
'use strict';
importScripts('lib.js');

var L = self.MidaLib;
var log = L.makeLogger(function (s) { console.log(s); });

// ------------------------------------------------------------------ state
// Persisted in storage.session so a suspended worker still remembers "stopped".

var state = { stopped: false, runTabId: null, hosts: [], offHost: false };
var builtIn = L.DEFAULT_HOSTS.slice();

var ready = (async function () {
  try {
    var s = await chrome.storage.session.get('run');
    if (s && s.run) state = Object.assign(state, s.run);
  } catch (e) { /* first run */ }
  try {
    var l = await chrome.storage.local.get('builtInHosts');
    if (l && Array.isArray(l.builtInHosts)) builtIn = L.normalizeHostList(l.builtInHosts);
  } catch (e) { /* defaults */ }
})();

function save() {
  return chrome.storage.session.set({ run: state }).catch(function () {});
}

chrome.storage.onChanged.addListener(function (changes, area) {
  if (area === 'local' && changes.builtInHosts) {
    builtIn = L.normalizeHostList(changes.builtInHosts.newValue || L.DEFAULT_HOSTS);
  }
});

// ------------------------------------------------------------------ helpers

function fail(code) { return { ok: false, error: code }; }
function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

async function getTab(id) {
  if (id === null || id === undefined) return null;
  try { return await chrome.tabs.get(id); } catch (e) { return null; }
}

async function inject(tabId) {
  await chrome.scripting.executeScript({ target: { tabId: tabId }, files: ['lib.js', 'driver.js'] });
}

async function callDriver(tabId, fn, args, world) {
  var res = await chrome.scripting.executeScript({
    target: { tabId: tabId }, func: fn, args: args || [], world: world || 'ISOLATED',
  });
  return res && res[0] ? res[0].result : undefined;
}

/** Poll until the tab finished loading (used right after create/update). */
async function waitComplete(tabId, timeoutMs) {
  var deadline = Date.now() + timeoutMs;
  await sleep(300);
  while (Date.now() < deadline) {
    var t = await getTab(tabId);
    if (!t) return 'removed';
    if (t.status === 'complete' && t.url && t.url !== 'about:blank') return 'loaded';
    await sleep(200);
  }
  return 'timeout';
}

/**
 * Watch for a navigation the click may trigger. Resolves 'loaded' when a
 * started navigation completes, 'quiet' when nothing started within quietMs,
 * 'timeout' when a started load exceeds loadTimeoutMs.
 */
function watchNavigation(tabId) {
  var started = false;
  var done;
  var p = new Promise(function (resolve) { done = resolve; });
  var quietTimer = null;
  var loadTimer = null;
  function onUpdated(id, info) {
    if (id !== tabId) return;
    if (info.status === 'loading' && !started) {
      started = true;
      clearTimeout(quietTimer);
      loadTimer = setTimeout(function () { finish('timeout'); }, L.LIMITS.loadTimeoutMs);
      log('navigating');
    }
    if (info.status === 'complete' && started) finish('loaded');
  }
  function onRemoved(id) { if (id === tabId) finish('removed'); }
  function finish(v) {
    clearTimeout(quietTimer);
    clearTimeout(loadTimer);
    chrome.tabs.onUpdated.removeListener(onUpdated);
    chrome.tabs.onRemoved.removeListener(onRemoved);
    done(v);
  }
  chrome.tabs.onUpdated.addListener(onUpdated);
  chrome.tabs.onRemoved.addListener(onRemoved);
  return {
    promise: p,
    // Start the quiet window once the action really happened (after the cursor animation).
    arm: function () {
      if (!started && quietTimer === null) quietTimer = setTimeout(function () { if (!started) finish('quiet'); }, L.LIMITS.quietMs);
    },
    cancel: function () { finish('cancelled'); },
  };
}

/** The run tab, if it exists and is on an allowed host; else an error code. */
async function runTab(hosts) {
  if (state.offHost) return { error: 'host_not_allowed' };
  var t = await getTab(state.runTabId);
  if (!t) return { error: 'no_run_tab' };
  if (!L.hostAllowed(t.url, builtIn, state.hosts)) {
    await endRun(true); // the tab left the run's allowlist
    return { error: 'host_not_allowed' };
  }
  if (!L.hostAllowed(t.url, builtIn, hosts)) return { error: 'host_not_allowed' }; // this command's list is narrower
  return { tab: t };
}

async function endRun(offHost) {
  state.offHost = !!offHost;
  if (offHost) state.runTabId = null;
  await save();
  log('run_ended');
}

async function snapshotOf(tabId, hosts) {
  var t = await getTab(tabId);
  if (!t) return fail('no_run_tab');
  if (!L.hostAllowed(t.url, builtIn, state.hosts)) { await endRun(true); return fail('host_not_allowed'); }
  if (!L.hostAllowed(t.url, builtIn, hosts)) return fail('host_not_allowed');
  try {
    await inject(tabId);
    var snap = await callDriver(tabId, function () { return globalThis.__midaDriver.snapshot(); });
    if (!snap) return fail('no_run_tab');
    return { ok: true, result: snap };
  } catch (e) {
    return fail('no_run_tab');
  }
}

async function afterLoad(tabId, outcome, hosts) {
  if (state.stopped) return fail('stopped_by_user');
  if (outcome === 'removed') return fail('no_run_tab');
  if (outcome === 'timeout') return fail('load_timeout');
  return snapshotOf(tabId, hosts);
}

async function doStop() {
  state.stopped = true;
  await save();
  log('stopped');
  var t = await getTab(state.runTabId);
  if (t) {
    try { await callDriver(t.id, function () { return globalThis.__midaDriver && globalThis.__midaDriver.removeOverlay(); }); }
    catch (e) { /* tab off-host or gone */ }
  }
}

/** Run WebForms' own __doPostBack in the page world. -> true | false (no such function). */
async function firePostback(tabId, target, argument) {
  try {
    return await callDriver(tabId, function (t, a) {
      if (typeof window.__doPostBack !== 'function') return false;
      window.__doPostBack(t, a);
      return true;
    }, [target, argument], 'MAIN');
  } catch (e) {
    return true; // navigation started mid-call
  }
}

/**
 * Watch chrome.downloads for the download our action starts. Arm it BEFORE
 * the action. Takes the first 'strong' match (referrer/URL on an allowed
 * host, or the id handed to expectId); a 'weak' one (any new download) only
 * if no strong one appeared within downloadStartMs. Resolves with the final
 * DownloadItem, or {error:'download_not_started'}, or the in-progress item
 * when downloadDoneMs runs out.
 */
function watchDownload(hosts) {
  var chosen = null;
  var weak = null;
  var expected = null;
  var done;
  var p = new Promise(function (resolve) { done = resolve; });
  var startTimer = setTimeout(function () {
    if (chosen === null && weak !== null) choose(weak);
    else if (chosen === null) finish({ error: 'download_not_started' });
  }, L.LIMITS.downloadStartMs);
  var doneTimer = null;

  function choose(id) {
    if (chosen !== null) return;
    chosen = id;
    clearTimeout(startTimer);
    log('download_started');
    doneTimer = setTimeout(function () { lookup('timeout'); }, L.LIMITS.downloadDoneMs);
    lookup('check');
  }
  function lookup(why) {
    chrome.downloads.search({ id: chosen }).then(function (items) {
      var it = items && items[0];
      if (!it) return finish({ error: 'download_interrupted' });
      if (it.state === 'complete' || it.state === 'interrupted' || why === 'timeout') finish({ item: it });
    }, function () { finish({ error: 'download_interrupted' }); });
  }
  function onCreated(item) {
    if (chosen !== null) return;
    if (expected !== null ? item.id === expected : L.downloadMatch(item, builtIn, hosts) === 'strong') choose(item.id);
    else if (weak === null && expected === null) weak = item.id;
  }
  function onChanged(delta) {
    if (delta.id === chosen && delta.state && delta.state.current !== 'in_progress') lookup('changed');
  }
  function finish(v) {
    clearTimeout(startTimer);
    clearTimeout(doneTimer);
    chrome.downloads.onCreated.removeListener(onCreated);
    chrome.downloads.onChanged.removeListener(onChanged);
    done(v);
  }
  chrome.downloads.onCreated.addListener(onCreated);
  chrome.downloads.onChanged.addListener(onChanged);
  return {
    promise: p,
    expectId: function (id) { expected = id; if (chosen === null) choose(id); },
    cancel: function () { finish({ error: 'cancelled' }); },
  };
}

// ------------------------------------------------------------------ commands

async function handle(cmd) {
  await ready;
  var bad = L.validateCommand(cmd);
  if (bad) return fail(bad);
  var p = cmd.payload || {};
  log(cmd.type);

  if (cmd.type === 'hello') return { ok: true, result: { version: L.VERSION, hosts: builtIn.slice() } };
  if (cmd.type === 'stop') { await doStop(); return { ok: true, result: { stopped: true } }; }

  if (cmd.type === 'start') {
    if (!L.hostAllowed(p.url, builtIn, p.hosts)) return fail('host_not_allowed');
    state.stopped = false;
    state.offHost = false;
    state.hosts = L.normalizeHostList(p.hosts);
    var existing = await getTab(state.runTabId);
    var tab;
    if (existing) tab = await chrome.tabs.update(existing.id, { url: p.url, active: true });
    else tab = await chrome.tabs.create({ url: p.url, active: true });
    state.runTabId = tab.id;
    await save();
    return afterLoad(tab.id, await waitComplete(tab.id, L.LIMITS.loadTimeoutMs), state.hosts);
  }

  if (state.stopped) return fail('stopped_by_user');
  var hosts = p.hosts || state.hosts;
  var rt = await runTab(hosts);
  if (rt.error) return fail(rt.error);
  var tabId = rt.tab.id;

  if (cmd.type === 'snapshot') return snapshotOf(tabId, hosts);

  if (cmd.type === 'open') {
    if (!L.hostAllowed(p.url, builtIn, hosts)) return fail('host_not_allowed');
    await chrome.tabs.update(tabId, { url: p.url });
    return afterLoad(tabId, await waitComplete(tabId, L.LIMITS.loadTimeoutMs), hosts);
  }

  if (cmd.type === 'click') {
    try { await inject(tabId); } catch (e) { return fail('no_run_tab'); }
    var watch = watchNavigation(tabId);
    var r;
    try {
      r = await callDriver(tabId, function (n, c, ctx) { return globalThis.__midaDriver.click(n, c, ctx); },
        [p.n, { allowPostback: p.allowPostback === true }, { builtIn: builtIn, hosts: hosts }]);
    } catch (e) {
      // The page navigated away while the call was in flight: that is the click working.
      r = { ok: true, kind: 'href' };
    }
    if (!r || !r.ok) { watch.cancel(); return fail((r && r.error) || 'element_not_found'); }
    if (state.stopped) { watch.cancel(); return fail('stopped_by_user'); }
    if (r.kind === 'postback') {
      if (p.allowPostback !== true) { watch.cancel(); return fail('postback_not_allowed'); }
      if (!(await firePostback(tabId, r.target, r.argument))) { watch.cancel(); return fail('not_a_link'); }
    }
    watch.arm();
    return afterLoad(tabId, await watch.promise, hosts);
  }

  if (cmd.type === 'fetch') {
    // Downloads to the person's computer; the platform gets {filename, size, state}, never bytes.
    var target;
    if (typeof p.n === 'number') {
      try { await inject(tabId); } catch (e) { return fail('no_run_tab'); }
      target = await callDriver(tabId, function (n, c, ctx) { return globalThis.__midaDriver.resolveDownload(n, c, ctx); },
        [p.n, { allowPostback: p.allowPostback === true }, { builtIn: builtIn, hosts: hosts }]);
      if (!target || !target.ok) return fail((target && target.error) || 'element_not_found');
    } else {
      var c = L.classifyHref(p.url, rt.tab.url);
      if (c.kind === 'postback') {
        return fail('bad_request'); // a postback download needs the link itself (use n)
      }
      if (c.kind !== 'href') return fail('bad_request');
      target = { ok: true, kind: 'href', href: c.href };
    }
    if (state.stopped) return fail('stopped_by_user');

    var dl = watchDownload(hosts);
    var nav = null;
    if (target.kind === 'href') {
      if (!L.fetchAllowed(target.href, rt.tab.url, builtIn, hosts)) { dl.cancel(); return fail('host_not_allowed'); }
      try {
        dl.expectId(await chrome.downloads.download({ url: target.href }));
      } catch (e) {
        dl.cancel();
        return fail('fetch_failed');
      }
    } else {
      if (p.allowPostback !== true) { dl.cancel(); return fail('postback_not_allowed'); }
      nav = watchNavigation(tabId);
      if (!(await firePostback(tabId, target.target, target.argument))) {
        dl.cancel(); nav.cancel(); return fail('not_a_link');
      }
      nav.arm();
    }
    var out = await dl.promise;
    var navOutcome = nav ? await nav.promise : 'quiet';
    if (out.error) return fail(out.error === 'cancelled' ? 'download_not_started' : out.error);
    if (out.item.state === 'interrupted') return fail('download_interrupted');
    log('download_complete');
    var snap = await afterLoad(tabId, navOutcome, hosts);
    if (!snap.ok) return snap;
    return { ok: true, result: { download: L.downloadResult(out.item), snapshot: snap.result } };
  }

  return fail('bad_request');
}

// One command at a time, in arrival order.
var chain = Promise.resolve();
function enqueue(fn) {
  var p = chain.then(fn, fn);
  chain = p.catch(function () {});
  return p;
}

function fromPlatform(sender) {
  if (!sender || sender.id !== chrome.runtime.id || !sender.tab || sender.frameId !== 0) return false;
  var origin = sender.origin;
  if (!origin && sender.url) { try { origin = new URL(sender.url).origin; } catch (e) { return false; } }
  return L.isPlatformOrigin(origin) && sender.tab.id !== state.runTabId;
}

chrome.runtime.onMessage.addListener(function (msg, sender, sendResponse) {
  if (!msg || typeof msg !== 'object') return false;
  if (msg.kind === 'driver-stop') {
    ready.then(function () {
      if (sender.tab && sender.tab.id === state.runTabId) return doStop();
    });
    return false;
  }
  if (msg.kind === 'platform-command' && fromPlatform(sender)) {
    enqueue(function () { return handle(msg.cmd); })
      .then(sendResponse, function () { sendResponse(fail('fetch_failed')); });
    return true;
  }
  return false;
});

// A redirect off the allowlist ends the run immediately.
chrome.tabs.onUpdated.addListener(function (tabId, info) {
  if (!info.url || tabId !== state.runTabId) return;
  ready.then(function () {
    if (tabId === state.runTabId && !L.hostAllowed(info.url, builtIn, state.hosts)) {
      log('host_not_allowed');
      endRun(true);
    }
  });
});

chrome.tabs.onRemoved.addListener(function (tabId) {
  if (tabId === state.runTabId) { state.runTabId = null; save(); }
});
