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

var state = { stopped: false, runTabId: null, hosts: [], offHost: false, web: false, allow: [],
  // LF-100714 — when the task started, how many actions it took, paused by the person, its tab group.
  startedAt: 0, actions: 0, paused: false, groupId: null,
  // LF-100715 — the policy portal's __doPostBack links are the only POSTs a run may send.
  allowPostback: false,
  // LF-100714 (Vitor, #1168) — pauses so far, and how many there had been when the platform last saw the page.
  pauses: 0, pausesSeen: 0,
  // Vitor (2nd re-test): the open pause's id (from the driver) and the ids already resolved by «Continuar».
  pauseId: null, resolved: [],
  // #1176 (Vitor 17/11): the pages this run left, most recent last («Voltar» goes back to them).
  trail: [] };
var builtIn = L.DEFAULT_HOSTS.slice();
// LF-100716 — «Permitir a web inteira» (options, off by default).
var webSwitch = false;

var ready = (async function () {
  try {
    var s = await chrome.storage.session.get('run');
    if (s && s.run) state = Object.assign(state, s.run);
  } catch (e) { /* first run */ }
  try {
    var l = await chrome.storage.local.get('builtInHosts');
    if (l && Array.isArray(l.builtInHosts)) builtIn = L.normalizeHostList(l.builtInHosts);
  } catch (e) { /* defaults */ }
  try {
    var w = await chrome.storage.local.get('webMode');
    webSwitch = !!(w && w.webMode === true);
  } catch (e) { /* off */ }
})();

function save() {
  return chrome.storage.session.set({ run: state }).catch(function () {});
}

chrome.storage.onChanged.addListener(function (changes, area) {
  if (area === 'local' && changes.builtInHosts) {
    builtIn = L.normalizeHostList(changes.builtInHosts.newValue || L.DEFAULT_HOSTS);
  }
  if (area === 'local' && changes.webMode) webSwitch = changes.webMode.newValue === true;
});

/** The switch is on AND Chrome granted the optional https://*\/* permission. */
async function webGranted() {
  if (!webSwitch) return false;
  try { return await chrome.permissions.contains({ origins: L.WEB_ORIGINS }); } catch (e) { return false; }
}

/** The rule of the run (the switch is read again at every check: turning it off narrows a running run). */
function runCtx() {
  return { builtIn: builtIn, hosts: state.hosts, web: state.web === true && webSwitch, allow: state.allow || [] };
}

/** The rule of one command: never wider than the run's (its allow list is a subset of the run's). */
function cmdCtx(hosts, web, allow) {
  var runAllow = state.allow || [];
  return { builtIn: builtIn, hosts: hosts, web: web === true && runCtx().web,
    allow: L.allowList(allow).filter(function (h) { return runAllow.indexOf(h) !== -1; }) };
}

// ------------------------------------------------------------------ helpers

function fail(code) { return { ok: false, error: code }; }

/**
 * LF-100716 — whole-web runs: block requests from the run tab to the denylist
 * (declarativeNetRequest session rules, tabIds = the run tab) for as long as
 * the run lasts. LF-100715 (Vitor 17/11) — EVERY run also blocks POST
 * navigations from the run tab (L.postRule), the policy portal included: only
 * the worker's own __doPostBack lifts it, for that one navigation
 * (withPostback). tabId null removes them.
 */
function runRules(tabId) {
  if (tabId === null) return [];
  return (state.web === true ? L.dnrRules(tabId, state.allow) : []).concat([L.postRule(tabId)]);
}

/** -> true when Chrome took the rules. Fails closed: no declarativeNetRequest = false (except a removal). */
async function updateRules(u) {
  if (!chrome.declarativeNetRequest) return u.addRules.length === 0;
  try {
    await chrome.declarativeNetRequest.updateSessionRules(u);
    return true;
  } catch (e) {
    log('rules_failed');
    return false;
  }
}

async function setRunRules(tabId) {
  return updateRules({ removeRuleIds: L.DNR_RULE_IDS.concat([L.POST_RULE_ID]), addRules: runRules(tabId) });
}

/**
 * LF-100715 (Vitor 17/11) — a postback of the policy portal: the POST block is
 * lifted, the postback fired, and the block put back once that navigation (and
 * download) ended. Nothing is fired if lifting fails; if putting it back fails
 * the run stops (fail closed). A run that stopped or lost its tab meanwhile
 * keeps its rules removed. -> {fired, outcome} | {error}
 */
async function withPostback(tabId, target, argument, settle) {
  if (state.allowPostback !== true) return { error: 'postback_not_allowed' };
  if (!(await updateRules({ removeRuleIds: [L.POST_RULE_ID], addRules: [] }))) return { error: 'rules_failed' };
  var fired = false;
  var outcome;
  try {
    fired = await firePostback(tabId, target, argument);
    outcome = fired ? await settle() : null;
  } finally {
    if (!state.stopped && state.runTabId === tabId
      && !(await updateRules({ removeRuleIds: [L.POST_RULE_ID], addRules: [L.postRule(tabId)] }))) {
      await doStop();
      return { error: 'rules_failed' };
    }
  }
  return fired ? { fired: true, outcome: outcome } : { error: 'not_a_link' };
}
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
async function runTab(ctx) {
  if (state.offHost) return { error: 'host_not_allowed' };
  var t = await getTab(state.runTabId);
  if (!t) return { error: 'no_run_tab' };
  if (!L.urlAllowed(t.url, runCtx())) {
    await endRun(true); // the tab left the run's allowlist (or reached a denied host)
    return { error: 'host_not_allowed' };
  }
  if (!L.urlAllowed(t.url, ctx)) return { error: 'host_not_allowed' }; // this command's rule is narrower
  return { tab: t };
}

async function endRun(offHost) {
  state.offHost = !!offHost;
  if (offHost) state.runTabId = null;
  await save();
  if (offHost) await setRunRules(null);
  log('run_ended');
}

/**
 * #1176 (Vitor 17/11) — Chrome skips a history entry the page left through a
 * script navigation without a user gesture (the driver's location.assign), so
 * chrome.tabs.goBack finds nothing («no_history»). The run remembers the pages
 * it left itself and «Voltar» opens the last one again.
 */
async function rememberLeft(from, res) {
  var to = res && res.ok && res.result ? res.result.url : null;
  if (typeof from !== 'string' || typeof to !== 'string' || from === to) return res;
  if (!Array.isArray(state.trail)) state.trail = [];
  state.trail.push(from);
  if (state.trail.length > L.LIMITS.runActions) state.trail.shift();
  await save();
  return res;
}

async function snapshotOf(tabId, ctx) {
  var t = await getTab(tabId);
  if (!t) return fail('no_run_tab');
  if (!L.urlAllowed(t.url, runCtx())) { await endRun(true); return fail('host_not_allowed'); }
  if (!L.urlAllowed(t.url, ctx)) return fail('host_not_allowed');
  try {
    await inject(tabId);
    var snap = await callDriver(tabId, function () { return globalThis.__midaDriver.snapshot(); });
    if (!snap) return fail('no_run_tab');
    // LF-100716: the server applies the list rules unless the extension says it ran on the whole web.
    snap.web = ctx.web === true;
    state.pausesSeen = state.pauses;
    await save();
    return { ok: true, result: snap };
  } catch (e) {
    return fail('no_run_tab');
  }
}

async function afterLoad(tabId, outcome, ctx) {
  if (state.stopped) return fail('stopped_by_user');
  if (outcome === 'removed') return fail('no_run_tab');
  if (outcome === 'timeout') return fail('load_timeout');
  return snapshotOf(tabId, ctx);
}

async function doStop() {
  state.stopped = true;
  await save();
  await setRunRules(null);
  log('stopped');
  var t = await getTab(state.runTabId);
  if (t) {
    // Vitor 17/11: stop() also cancels an action still in its cursor animation (nothing is typed or followed).
    try { await callDriver(t.id, function () { return globalThis.__midaDriver && (globalThis.__midaDriver.stop ? globalThis.__midaDriver.stop() : globalThis.__midaDriver.removeOverlay()); }); }
    catch (e) { /* tab off-host or gone */ }
  }
}

/**
 * LF-100714 — the run tab sits in its own «Mida» tab group. Only the run tab is
 * ever grouped: the person's other tabs and groups are never touched.
 */
async function groupRunTab(tabId) {
  if (!chrome.tabs.group || !chrome.tabGroups) return;
  try {
    var t = await getTab(tabId);
    if (t && state.groupId !== null && t.groupId === state.groupId) return;
    var gid = await chrome.tabs.group({ tabIds: [tabId] });
    state.groupId = gid;
    await chrome.tabGroups.update(gid, { title: 'Mida', color: 'purple' });
  } catch (e) { /* grouping is a courtesy: the frame and banner still show control */ }
}

async function showPaused(paused) {
  var t = await getTab(state.runTabId);
  if (!t) return;
  // The pause id goes with it: «Continuar» on a new page resolves the same pause.
  try { await callDriver(t.id, function (p, id) { return globalThis.__midaDriver && globalThis.__midaDriver.setPaused(p, id); }, [paused, state.pauseId]); }
  catch (e) { /* tab navigating: the next command shows it */ }
}

/** LF-100714 — the task's own limits (time, actions), checked before every action. -> error code | null */
async function overLimit(countsAsAction) {
  if (!state.startedAt) return null; // no task yet: the run-tab check answers no_run_tab
  if (Date.now() - state.startedAt > L.LIMITS.runMs) return 'run_limit';
  if (countsAsAction) {
    state.actions += 1;
    await save();
    if (state.actions > L.LIMITS.runActions) return 'run_limit';
  }
  return null;
}

/** LF-100714 — the person paused (driver message, or the driver refusing an action in the same tick). */
/**
 * Vitor re-test 2: the driver refused an action because the person paused. The
 * pause itself is known ONLY from the driver's own driver-pause message (never
 * from this late reply, which could re-pause a task the person already resumed).
 * If that message is still in flight, give it a moment; the action is refunded.
 */
async function refusedByPause(reply) {
  await refund();
  // The reply names its pause. Not resolved yet (its notice may still be on the way, e.g. 650 ms
  // later): open it now and wait for «Continuar» of THAT pause. Resolved already: never reopen it.
  if (reply && typeof reply.pause === 'string' && reply.pause) await openPause(reply.pause);
}

/** An action counted before the run knew it would not be performed is given back, in storage too. */
async function refund() {
  state.actions = Math.max(1, state.actions - 1);
  await save();
}

/** A pause by the person (id from the driver; none from an old driver). Resolved ids never reopen. */
async function openPause(id) {
  if (id && state.resolved.indexOf(id) !== -1) return;
  if (state.paused && (!id || state.pauseId === id)) return;
  if (!state.paused) state.pauses += 1;
  state.paused = true;
  state.pauseId = id || null;
  await save();
  log('paused');
}

/** «Continuar» for pause id (or any pause, from an old driver). */
async function resolvePause(id) {
  if (id && state.resolved.indexOf(id) === -1) {
    state.resolved.push(id);
    if (state.resolved.length > 20) state.resolved.shift();
  }
  if (state.paused && (!id || !state.pauseId || state.pauseId === id)) {
    state.paused = false;
    state.pauseId = null;
    log('resumed');
  }
  await save();
}

/** LF-100714 — while paused, wait for «Continuar» (or «Parar»), at most pauseWaitMs. */
async function waitWhilePaused() {
  var end = Date.now() + L.LIMITS.pauseWaitMs;
  while (state.paused && !state.stopped && Date.now() < end) await sleep(200);
  if (state.stopped) return 'stopped_by_user';
  return state.paused ? 'paused_by_user' : null;
}

/**
 * LF-100714 (Vitor, #1168) — a click or download prepared on a page the person
 * has since taken over is never performed: wait for «Continuar», then give the
 * platform the CURRENT page (its link numbers are the ones that now exist).
 */
function pausedSinceSnapshot() { return state.paused || state.pauses !== state.pausesSeen; }

async function rereadAfterPause(tabId, ctx) {
  // The time limit still ends the task; the action budget is not touched by a re-read.
  if (Date.now() - state.startedAt > L.LIMITS.runMs) { await doStop(); return fail('run_limit'); }
  var w = await waitWhilePaused();
  if (w) return fail(w);
  // The 10 minutes may have run out while the person had the tab (Vitor LOW).
  if (Date.now() - state.startedAt > L.LIMITS.runMs) { await doStop(); return fail('run_limit'); }
  log('reread');
  var snap = await snapshotOf(tabId, ctx);
  if (snap.ok) snap.result.reread = true;
  return snap;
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
 * the action; `since` is that moment. Only an item matching
 * L.downloadMatches (started after `since`, allowlisted referrer/final URL,
 * exact href for 'href' downloads) is taken; no fallback. Resolves with that
 * exact DownloadItem, {error:'download_not_started'} after downloadStartMs, or
 * the in-progress item when downloadDoneMs runs out.
 */
function watchDownload(ctx, href) {
  var opts = { builtIn: ctx.builtIn, hosts: ctx.hosts, web: ctx.web === true, allow: ctx.allow, since: Date.now(), href: href };
  var chosen = null;
  var discarding = false;
  var done;
  var p = new Promise(function (resolve) { done = resolve; });
  var startTimer = setTimeout(function () {
    if (chosen === null) finish({ error: 'download_not_started' });
  }, L.LIMITS.downloadStartMs);
  var doneTimer = null;

  function choose(id) {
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
      // LF-100716: on the whole web a download that ended on a denied host, or is not a document, is cancelled and deleted.
      var refused = opts.web !== true ? null : downloadRefusal(it);
      if (refused) {
        if (discarding) return;
        discarding = true;
        return discard(it).then(function () { finish({ error: refused }); });
      }
      if (it.state === 'complete' || it.state === 'interrupted' || why === 'timeout') finish({ item: it });
    }, function () { finish({ error: 'download_interrupted' }); });
  }
  function discard(it) { return discardDownload(it.id); }
  function onCreated(item) {
    if (chosen === null && L.downloadMatches(item, opts)) choose(item.id);
  }
  function onChanged(delta) {
    if (delta.id !== chosen) return;
    if ((delta.state && delta.state.current !== 'in_progress') || delta.finalUrl || delta.filename) lookup('changed');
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
  return { promise: p, cancel: function () { finish({ error: 'cancelled' }); } };
}

// ------------------------------------------------------------------ downloads of a whole-web run

var discarded = new Set();

/** Cancel a download and delete its file (once per id). */
async function discardDownload(id) {
  if (discarded.has(id)) return;
  discarded.add(id);
  try { await chrome.downloads.cancel(id); } catch (e) { /* already complete */ }
  try { await chrome.downloads.removeFile(id); } catch (e) { /* cancel removed the partial file */ }
  try { await chrome.downloads.erase({ id: id }); } catch (e) { /* gone */ }
}

/** Why a whole-web download is refused (denied final host, not a document), or null. */
function downloadRefusal(it) {
  if (!L.webAllowed(it.finalUrl || it.url, state.allow)) return 'download_host_not_allowed';
  if (L.documentTypeDenied(it.filename)) return 'download_type_not_allowed';
  return null;
}

/**
 * LF-100716 — downloads a page starts by itself during a whole-web run (not
 * through fetch_document) get the same checks. A download item has no tab id:
 * it belongs to the run when its referrer is on the run tab's current host.
 * Checked when created and again when Chrome knows its file name / final URL.
 */
var runDownloads = new Set();

async function runTabHost() {
  if (state.stopped || state.web !== true || !webSwitch) return null;
  var t = await getTab(state.runTabId);
  var u = t && t.url ? (function () { try { return new URL(t.url); } catch (e) { return null; } })() : null;
  return u ? u.hostname.toLowerCase() : null;
}

async function checkRunDownload(id) {
  var items;
  try { items = await chrome.downloads.search({ id: id }); } catch (e) { return; }
  var it = items && items[0];
  if (it && downloadRefusal(it)) { log('download_refused'); await discardDownload(id); }
}

chrome.downloads.onCreated.addListener(function (item) {
  ready.then(async function () {
    var host = await runTabHost();
    var ref = item.referrer ? (function () { try { return new URL(item.referrer).hostname.toLowerCase(); } catch (e) { return null; } })() : null;
    if (!host || ref !== host) return;
    runDownloads.add(item.id);
    await checkRunDownload(item.id);
  });
});

chrome.downloads.onChanged.addListener(function (delta) {
  if (!runDownloads.has(delta.id) || !(delta.filename || delta.finalUrl || delta.state)) return;
  if (delta.state && delta.state.current !== 'in_progress') runDownloads.delete(delta.id);
  checkRunDownload(delta.id);
});

// ------------------------------------------------------------------ commands

async function handle(cmd) {
  await ready;
  var bad = L.validateCommand(cmd);
  if (bad) return fail(bad);
  var p = cmd.payload || {};
  log(cmd.type);

  if (cmd.type === 'hello') return { ok: true, result: { version: L.VERSION, hosts: builtIn.slice(), web: await webGranted() } };
  if (cmd.type === 'stop') { await doStop(); return { ok: true, result: { stopped: true } }; }

  if (cmd.type === 'start') {
    // LF-100716: the whole web only when the platform asks for it AND the switch (with Chrome's permission) is on.
    var web = p.web === true && await webGranted();
    if (!L.urlAllowed(p.url, { builtIn: builtIn, hosts: p.hosts, web: web, allow: web ? L.allowList(p.allow) : [] })) return fail('host_not_allowed');
    state.stopped = false;
    state.offHost = false;
    state.paused = false;
    state.pauses = 0;
    state.pausesSeen = 0;
    state.pauseId = null;
    state.resolved = [];
    state.trail = [];
    state.startedAt = Date.now();
    state.actions = 1; // the start itself
    state.web = web;
    state.allowPostback = p.allowPostback === true;
    state.hosts = L.normalizeHostList(p.hosts);
    // LF-100716 (TOConline): the server's explicit allow list, only on the whole web and never over the fixed denylist.
    state.allow = web ? L.allowList(p.allow) : [];
    var existing = await getTab(state.runTabId);
    // The rules (POST block; denylist on the whole web) are on the tab BEFORE it loads the first
    // URL, in every mode (Vitor 17/11: a redirect or page script may POST at once). If Chrome
    // refuses them the site is never opened (fail closed).
    var tab = existing || await chrome.tabs.create({ url: 'about:blank', active: true });
    if (!(await setRunRules(tab.id))) {
      state.stopped = true;
      await save();
      await setRunRules(null);
      if (!existing) { try { await chrome.tabs.remove(tab.id); } catch (e) { /* already closed */ } }
      return fail('rules_failed');
    }
    tab = await chrome.tabs.update(tab.id, { url: p.url, active: true });
    state.runTabId = tab.id;
    await save();
    await groupRunTab(tab.id);
    return afterLoad(tab.id, await waitComplete(tab.id, L.LIMITS.loadTimeoutMs), runCtx());
  }

  if (state.stopped) return fail('stopped_by_user');
  // A click/fetch/type names a link or field of the page the platform last saw; after a pause that page may be gone.
  var stale = (cmd.type === 'click' || cmd.type === 'fetch' || cmd.type === 'type') && pausedSinceSnapshot();
  var paused = await waitWhilePaused();
  if (paused) return fail(paused);
  var pausesAtStart = state.pauses;
  // Vitor re-test 3: a re-read is not an action: it neither uses nor checks the action budget (time still applies).
  var limit = await overLimit(cmd.type !== 'snapshot' && !stale);
  if (limit) { await doStop(); return fail(limit); }
  var hosts = p.hosts || state.hosts;
  // A snapshot has no payload: the run's rule. Other commands carry their own (never wider).
  var ctx = cmd.type === 'snapshot' ? runCtx() : cmdCtx(hosts, p.web, p.allow);
  var rt = await runTab(ctx);
  if (rt.error) return fail(rt.error);
  var tabId = rt.tab.id;

  if (cmd.type === 'snapshot') return snapshotOf(tabId, ctx);
  if (stale) return rereadAfterPause(tabId, ctx);

  if (cmd.type === 'open') {
    if (!L.urlAllowed(p.url, ctx)) return fail('host_not_allowed');
    await chrome.tabs.update(tabId, { url: p.url });
    return rememberLeft(rt.tab.url, await afterLoad(tabId, await waitComplete(tabId, L.LIMITS.loadTimeoutMs), ctx));
  }

  // A pause that landed after the checks above, before the driver was called: same rule.
  if ((cmd.type === 'click' || cmd.type === 'fetch' || cmd.type === 'type') && state.pauses !== pausesAtStart) {
    await refund();
    return rereadAfterPause(tabId, ctx);
  }

  if (cmd.type === 'click') {
    try { await inject(tabId); } catch (e) { return fail('no_run_tab'); }
    var watch = watchNavigation(tabId);
    var r;
    try {
      r = await callDriver(tabId, function (n, c, ctx) { return globalThis.__midaDriver.click(n, c, ctx); },
        [p.n, { allowPostback: p.allowPostback === true }, ctx]);
    } catch (e) {
      // The page navigated away while the call was in flight: that is the click working.
      r = { ok: true, kind: 'href' };
    }
    if (r && r.error === 'paused') { watch.cancel(); await refusedByPause(r); return rereadAfterPause(tabId, ctx); }
    if (!r || !r.ok) { watch.cancel(); return fail((r && r.error) || 'element_not_found'); }
    if (state.stopped) { watch.cancel(); return fail('stopped_by_user'); }
    if (r.kind === 'postback' && pausedSinceSnapshot()) { watch.cancel(); await refund(); return rereadAfterPause(tabId, ctx); }
    if (r.kind === 'postback') {
      if (p.allowPostback !== true) { watch.cancel(); return fail('postback_not_allowed'); }
      var pb = await withPostback(tabId, r.target, r.argument, function () { watch.arm(); return watch.promise; });
      if (pb.error) { watch.cancel(); return fail(pb.error); }
      return rememberLeft(rt.tab.url, await afterLoad(tabId, pb.outcome, ctx));
    }
    watch.arm();
    return rememberLeft(rt.tab.url, await afterLoad(tabId, await watch.promise, ctx));
  }

  if (cmd.type === 'fetch') {
    // Downloads to the person's computer; the platform gets {filename, size, state}, never bytes.
    try { await inject(tabId); } catch (e) { return fail('no_run_tab'); }
    var target = await callDriver(tabId, function (n, c, ctx) { return globalThis.__midaDriver.resolveDownload(n, c, ctx); },
      [p.n, { allowPostback: p.allowPostback === true }, ctx]);
    if (target && target.error === 'paused') { await refusedByPause(target); return rereadAfterPause(tabId, ctx); }
    if (!target || !target.ok) return fail((target && target.error) || 'element_not_found');
    if (state.stopped) return fail('stopped_by_user');
    if (pausedSinceSnapshot()) { await refund(); return rereadAfterPause(tabId, ctx); }

    var navOutcome = 'quiet';
    var out;
    if (target.kind === 'href' && !L.fetchAllowed(target.href, rt.tab.url, ctx.builtIn, ctx.hosts, ctx.web, ctx.allow)) return fail('host_not_allowed');
    var dl = watchDownload(ctx, target.kind === 'href' ? target.href : undefined);
    if (target.kind === 'href') {
      try {
        await chrome.downloads.download({ url: target.href });
      } catch (e) {
        dl.cancel();
        return fail('fetch_failed');
      }
      out = await dl.promise;
    } else {
      if (p.allowPostback !== true) { dl.cancel(); return fail('postback_not_allowed'); }
      var nav = watchNavigation(tabId);
      var fpb = await withPostback(tabId, target.target, target.argument, async function () {
        nav.arm();
        var got = await dl.promise;
        return { download: got, nav: await nav.promise };
      });
      if (fpb.error) { dl.cancel(); nav.cancel(); return fail(fpb.error); }
      out = fpb.outcome.download;
      navOutcome = fpb.outcome.nav;
    }
    if (out.error) return fail(out.error === 'cancelled' ? 'download_not_started' : out.error);
    if (out.item.state === 'interrupted') return fail('download_interrupted');
    log('download_complete');
    var snap = await afterLoad(tabId, navOutcome, ctx);
    if (!snap.ok) return snap;
    return { ok: true, result: { download: L.downloadResult(out.item), snapshot: snap.result } };
  }

  // LF-100715 — type into a field of the last snapshot (never Enter, never submit).
  if (cmd.type === 'type') {
    try { await inject(tabId); } catch (e) { return fail('no_run_tab'); }
    var typed = await callDriver(tabId, function (f, text, ctx) { return globalThis.__midaDriver.typeInto(f, text, ctx); }, [p.f, p.text, ctx]);
    if (typed && typed.error === 'paused') { await refusedByPause(typed); return rereadAfterPause(tabId, ctx); }
    if (!typed || !typed.ok) return fail((typed && typed.error) || 'field_not_found');
    if (state.stopped) return fail('stopped_by_user');
    await sleep(L.LIMITS.typeSettleMs); // a filter-as-you-type list redraws
    return snapshotOf(tabId, ctx);
  }

  if (cmd.type === 'scroll') {
    try { await inject(tabId); } catch (e) { return fail('no_run_tab'); }
    await callDriver(tabId, function (d) { return globalThis.__midaDriver.scrollPage(d); }, [p.direction]);
    await sleep(L.LIMITS.typeSettleMs);
    return snapshotOf(tabId, ctx);
  }

  if (cmd.type === 'back') {
    var trail = Array.isArray(state.trail) ? state.trail : [];
    var prev = null;
    while (trail.length && prev === null) { var u = trail.pop(); if (u !== rt.tab.url) prev = u; }
    if (prev !== null) {
      await save();
      // Same rule as any navigation of this command: never back onto a host it does not allow.
      if (!L.urlAllowed(prev, ctx)) return fail('host_not_allowed');
      await chrome.tabs.update(tabId, { url: prev });
      return afterLoad(tabId, await waitComplete(tabId, L.LIMITS.loadTimeoutMs), ctx);
    }
    // Nothing the run left (e.g. the person browsed during a pause): the tab's own history.
    var back = watchNavigation(tabId);
    try { await chrome.tabs.goBack(tabId); } catch (e) { back.cancel(); return fail('no_history'); }
    back.arm();
    return afterLoad(tabId, await back.promise, ctx);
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
  if (msg.kind === 'driver-pause' || msg.kind === 'driver-resume') {
    ready.then(async function () {
      if (!sender.tab || sender.tab.id !== state.runTabId || state.stopped) return;
      var id = typeof msg.pause === 'string' ? msg.pause : null;
      if (msg.kind === 'driver-pause') await openPause(id);
      else await resolvePause(id);
      await showPaused(state.paused);
    });
    return false;
  }
  if (msg.kind === 'platform-command' && fromPlatform(sender)) {
    // LF-100714 — «Parar» from the conversation never waits behind a paused command.
    if (msg.cmd && msg.cmd.type === 'stop') {
      handle(msg.cmd).then(sendResponse, function () { sendResponse(fail('fetch_failed')); });
      return true;
    }
    enqueue(function () { return handle(msg.cmd); })
      .then(sendResponse, function () { sendResponse(fail('fetch_failed')); });
    return true;
  }
  return false;
});

// A redirect off the allowlist (or onto a denied host, in whole-web mode) ends the run immediately.
chrome.tabs.onUpdated.addListener(function (tabId, info) {
  if (tabId !== state.runTabId) return;
  // LF-100714 (t3z review of #1168): the person's click on a link both pauses
  // and navigates. The new page has no driver, so without this there is no
  // banner and «Continuar» cannot be reached. Re-inject and show the pause.
  if (info.status === 'complete') {
    ready.then(async function () {
      if (tabId !== state.runTabId || !state.paused || state.stopped) return;
      var t = await getTab(tabId);
      if (!t || !t.url || !L.urlAllowed(t.url, runCtx())) return;
      try { await inject(tabId); } catch (e) { return; /* not scriptable: the run ends on its limits */ }
      await showPaused(true);
    });
  }
  if (!info.url) return;
  ready.then(function () {
    if (tabId === state.runTabId && !L.urlAllowed(info.url, runCtx())) {
      log('host_not_allowed');
      endRun(true);
    }
  });
});

chrome.tabs.onRemoved.addListener(function (tabId) {
  if (tabId === state.runTabId) { state.runTabId = null; save(); setRunRules(null); }
});
