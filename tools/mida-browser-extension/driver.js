/*
 * Injected (isolated world) into the run tab, after lib.js. Exposes
 * globalThis.__midaDriver, called by background.js through
 * chrome.scripting.executeScript. Never focuses or submits anything, never
 * reads form values. LF-100715: it types in ONE place, typeInto(), only into a
 * short non-sensitive field of the last snapshot, and never presses Enter.
 */
(function () {
  'use strict';
  if (globalThis.__midaDriver) return;

  var L = globalThis.MidaLib;
  var log = L.makeLogger(function (s) { console.log(s); });

  // n -> element, from the LAST snapshot only (kept in the isolated world, so
  // the page cannot swap the mapping; the attribute is re-checked too).
  var lastLinks = new Map();
  // LF-100715 — f -> field, from the last snapshot only (same rule as the links).
  var lastFields = new Map();
  var ui = null;
  var isPaused = false;
  // Vitor 17/11 — counts «Parar» (the banner's, or the platform's via stop()): an action whose
  // cursor animation saw one is never performed (nothing typed, no link followed).
  var stopEpoch = 0;

  // ---------------------------------------------------------------- overlay

  function buildOverlay() {
    if (ui && ui.host.isConnected) return ui;
    var host = document.createElement('div');
    host.setAttribute('data-mida-overlay', '');
    host.style.cssText = 'all:initial;position:fixed;inset:0;z-index:2147483647;pointer-events:none;';
    var shadow = host.attachShadow({ mode: 'closed' });
    shadow.innerHTML =
      '<style>' +
      '.frame{position:fixed;inset:0;border:4px solid #7c3aed;box-sizing:border-box;pointer-events:none}' +
      '.banner{position:fixed;top:8px;left:8px;right:8px;margin:0 auto;width:max-content;max-width:calc(100vw - 16px);box-sizing:border-box;display:flex;gap:12px;align-items:center;' +
      'background:#7c3aed;color:#fff;font:600 14px/1.2 system-ui,sans-serif;padding:8px 12px;border-radius:8px;' +
      'box-shadow:0 2px 10px rgba(0,0,0,.3);pointer-events:auto}' +
      '.banner button{all:unset;cursor:pointer;background:#fff;color:#7c3aed;padding:4px 10px;border-radius:6px;font-weight:700}' +
      // t42 review of #1168: `all:unset` also resets display, so the [hidden] UA rule stopped hiding «Continuar».
      '.banner button[hidden]{display:none}' +
      '.cursor{position:fixed;width:18px;height:18px;margin:-9px 0 0 -9px;border-radius:50%;background:#f59e0b;' +
      'border:2px solid #fff;box-shadow:0 0 0 2px #7c3aed;left:50%;top:50%;transition:left .6s ease,top .6s ease;pointer-events:none}' +
      '.hl{position:fixed;border:3px solid #f59e0b;border-radius:4px;background:rgba(245,158,11,.15);display:none;pointer-events:none}' +
      '</style>' +
      '<div class="frame"></div>' +
      '<div class="banner"><span class="msg">A Mida está a controlar este separador</span>' +
      '<button type="button" class="resume" hidden>Continuar</button><button type="button" class="stop">Parar</button></div>' +
      '<div class="hl"></div><div class="cursor"></div>';
    shadow.querySelector('.stop').addEventListener('click', function (e) {
      if (!e.isTrusted) return; // only a real click by the person
      stopEpoch += 1;
      try { chrome.runtime.sendMessage({ kind: 'driver-stop' }); } catch (err) { /* worker gone */ }
      removeOverlay();
    });
    shadow.querySelector('.resume').addEventListener('click', function (e) {
      if (!e.isTrusted) return;
      try { chrome.runtime.sendMessage({ kind: 'driver-resume', pause: pauseId }); } catch (err) { /* worker gone */ }
      setPaused(false);
    });
    (document.body || document.documentElement).appendChild(host);
    ui = {
      host: host,
      cursor: shadow.querySelector('.cursor'),
      hl: shadow.querySelector('.hl'),
      msg: shadow.querySelector('.msg'),
      resume: shadow.querySelector('.resume'),
    };
    watchPerson();
    log('overlay');
    return ui;
  }

  // LF-100714 — the person takes the tab back: a REAL click or key (isTrusted;
  // Mida never synthesises events, it follows links with location.assign) on
  // the page while Mida controls it pauses the task. The banner's own buttons
  // are not «the page».
  var watching = false;
  // LF-100715 — a form submit Mida did not see the person start (a page script
  // reacting to typed text, requestSubmit) is cancelled while Mida controls the
  // tab. The person's own Enter or click pauses Mida first, so theirs goes through.
  function onSubmit(e) {
    if (!ui || !ui.host.isConnected || isPaused) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    log('submit_refused');
  }
  function onPerson(e) {
    if (!e.isTrusted || !ui || !ui.host.isConnected) return;
    var path = typeof e.composedPath === 'function' ? e.composedPath() : [];
    if (path.indexOf(ui.host) !== -1) return;
    setPaused(true);
    try { chrome.runtime.sendMessage({ kind: 'driver-pause', pause: pauseId }); } catch (err) { /* worker gone */ }
  }
  // On WINDOW in the capture phase (t44 review of #1168): window is the first
  // node of every event path, so a page listener that calls stopPropagation()
  // on document or below can no longer hide the person's input from Mida.
  function watchPerson() {
    var target = typeof window !== 'undefined' && window && typeof window.addEventListener === 'function'
      ? window : (typeof document.addEventListener === 'function' ? document : null);
    if (watching || !target) return;
    watching = true;
    target.addEventListener('pointerdown', onPerson, true);
    target.addEventListener('keydown', onPerson, true);
    target.addEventListener('submit', onSubmit, true);
  }

  // LF-100714 (Vitor, #1168): isPaused is set in the same tick as the person's
  // input, so an action prepared before it is not performed (click, fetch, type).
  // pauseEpoch counts pauses: an action that saw ANY pause during its cursor
  // animation is cancelled, even if «Continuar» came before the animation ended.
  // Vitor (2nd re-test): each pause has an id; the pause/resume messages and a
  // refused action's reply carry it, so the worker matches «Continuar» to it.
  var pauseEpoch = 0;
  var pauseId = null;
  var instance = Math.random().toString(36).slice(2, 10);
  function setPaused(paused, id) {
    if (paused === true && !isPaused) {
      pauseEpoch += 1;
      pauseId = (typeof id === 'string' && id) ? id : instance + '-' + pauseEpoch;
    } else if (paused === true && typeof id === 'string' && id) {
      pauseId = id;
    }
    isPaused = paused === true;
    if (!ui) return;
    ui.msg.textContent = paused ? 'A Mida está em pausa porque mexeu neste separador' : 'A Mida está a controlar este separador';
    ui.resume.hidden = !paused;
  }

  function removeOverlay() {
    if (ui && ui.host.isConnected) ui.host.remove();
    ui = null;
  }

  /** «Parar» from the platform: cancels any action still in its animation, then removes the overlay. */
  function stop() {
    stopEpoch += 1;
    removeOverlay();
    return true;
  }

  /** The person (or the platform) acted during the animation: -> the refusal, or null to go ahead. */
  function interrupted(epoch, stops) {
    if (stopEpoch !== stops) { log('stopped'); return { ok: false, error: 'stopped_by_user' }; }
    if (isPaused || pauseEpoch !== epoch) { log('paused'); return { ok: false, error: 'paused', pause: pauseId }; }
    return null;
  }

  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  async function pointAt(el) {
    var o = buildOverlay();
    el.scrollIntoView({ block: 'center', inline: 'nearest' });
    await sleep(50);
    var r = el.getBoundingClientRect();
    o.hl.style.cssText = 'display:block;left:' + (r.left - 3) + 'px;top:' + (r.top - 3) + 'px;width:' +
      (r.width + 6) + 'px;height:' + (r.height + 6) + 'px';
    o.cursor.style.left = (r.left + r.width / 2) + 'px';
    o.cursor.style.top = (r.top + r.height / 2) + 'px';
    await sleep(L.LIMITS.cursorMs);
  }

  // ---------------------------------------------------------------- snapshot

  function visible(el) {
    if (typeof el.checkVisibility === 'function') {
      if (!el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true })) return false;
    }
    return el.getClientRects().length > 0;
  }

  // LF-100716 (TOConline): the document plus its OPEN shadow roots (L.openRoots; closed ones stay invisible).
  function roots() {
    return L.openRoots(document).roots;
  }

  function collectText(rootList) {
    var parts = [];
    var total = 0;
    if (!document.body) return parts;
    var seen = new WeakMap();
    for (var r = 0; r < rootList.length && total < L.LIMITS.textChars * 2; r++) {
    var walker = document.createTreeWalker(rootList[r] === document ? document.body : rootList[r], NodeFilter.SHOW_TEXT);
    for (var node = walker.nextNode(); node && total < L.LIMITS.textChars * 2; node = walker.nextNode()) {
      var t = node.nodeValue;
      if (!t || !t.trim()) continue;
      var parent = node.parentElement;
      if (!parent) continue;
      var okParent = seen.get(parent);
      if (okParent === undefined) {
        okParent = !L.isExcludedTextContainer(parent) && visible(parent);
        seen.set(parent, okParent);
      }
      if (!okParent) continue;
      parts.push(t);
      total += t.length;
    }
    }
    return parts;
  }

  // LF-100715 — what a field is, for the rules in lib.js. Never its value.
  function describeField(el) {
    var label = el.getAttribute('aria-label') || '';
    if (!label && el.labels && el.labels.length) label = el.labels[0].innerText || '';
    return {
      tag: String(el.tagName || '').toLowerCase(),
      type: el.getAttribute('type') || '',
      autocomplete: el.getAttribute('autocomplete') || '',
      name: el.getAttribute('name') || '',
      id: el.getAttribute('id') || '',
      label: label || el.getAttribute('placeholder') || el.getAttribute('title') || '',
      disabled: el.disabled === true || el.getAttribute('disabled') !== null,
      readOnly: el.readOnly === true || el.getAttribute('readonly') !== null,
      // #1176 t3z: inline handlers, so a field that posts back or submits on its own is refused.
      handlers: ['onchange', 'oninput', 'onkeyup', 'onkeydown', 'onkeypress', 'onblur', 'onfocusout']
        .map(function (a) { return el.getAttribute(a) || ''; }).join(' '),
    };
  }

  function snapshot() {
    var rootList = roots();
    rootList.forEach(function (r) {
      r.querySelectorAll('[data-mida-n]').forEach(function (el) { el.removeAttribute('data-mida-n'); });
      r.querySelectorAll('[data-mida-f]').forEach(function (el) { el.removeAttribute('data-mida-f'); });
    });
    lastLinks = new Map();
    var anchors = [];
    rootList.forEach(function (r) {
      Array.prototype.forEach.call(r.querySelectorAll('a[href]'), function (a) {
        if (!L.isExcludedTextContainer(L.parentOf(a)) && visible(a)) anchors.push(a);
      });
    });
    var candidates = anchors.map(function (a) {
      return { text: a.innerText || a.getAttribute('title') || a.getAttribute('aria-label') || '', rawHref: a.getAttribute('href') };
    });
    var res = L.assembleSnapshot({
      url: location.href,
      title: document.title,
      textParts: collectText(rootList),
      candidates: candidates,
    });
    res.tagged.forEach(function (t) {
      var a = anchors[t.index];
      a.setAttribute('data-mida-n', String(t.n));
      lastLinks.set(t.n, a);
    });
    // LF-100715 — fields Mida may type into (label and kind only) and whether the
    // page asks for a login (a visible password field): then Mida stops and asks.
    lastFields = new Map();
    var inputs = [];
    var login = false;
    rootList.forEach(function (r) {
      Array.prototype.forEach.call(r.querySelectorAll('input'), function (el) {
        if (L.isExcludedTextContainer(L.parentOf(el)) || !visible(el)) return;
        var d = describeField(el);
        if (d.type.toLowerCase() === 'password') login = true;
        inputs.push({ el: el, d: d });
      });
    });
    var fr = L.assembleFields(inputs.map(function (x) { return x.d; }));
    fr.tagged.forEach(function (t) {
      var el = inputs[t.index].el;
      el.setAttribute('data-mida-f', String(t.f));
      lastFields.set(t.f, el);
    });
    res.snapshot.fields = fr.fields;
    res.snapshot.login = login;
    buildOverlay();
    log('snapshot');
    return res.snapshot;
  }

  function linkFor(n) {
    var el = lastLinks.get(n);
    if (!el || !el.isConnected || el.getAttribute('data-mida-n') !== String(n)) return null;
    return el;
  }

  // ---------------------------------------------------------------- click

  /**
   * Validate and perform the click. href links navigate with location.assign
   * (the <a>'s onclick handlers never run); postback links are returned to the
   * worker, which calls __doPostBack in the page world.
   */
  async function click(n, cmd, ctx) {
    var el = linkFor(n);
    if (!el) return { ok: false, error: 'element_not_found' };
    var g = L.clickGuard(el, cmd, { pageUrl: location.href, builtIn: ctx.builtIn, hosts: ctx.hosts, web: ctx.web === true, allow: ctx.allow });
    if (!g.ok) { log(g.error); return g; }
    var epoch = pauseEpoch;
    var stops = stopEpoch;
    await pointAt(el);
    // The person used the tab (or pressed «Parar») during the cursor animation, even if they already resumed: no click.
    var why = interrupted(epoch, stops);
    if (why) return why;
    if (g.kind === 'href') {
      log('navigating');
      location.assign(g.href);
      return { ok: true, kind: 'href' };
    }
    return { ok: true, kind: 'postback', target: g.target, argument: g.argument };
  }

  // ---------------------------------------------------------------- type (LF-100715)

  function fieldFor(f) {
    var el = lastFields.get(f);
    if (!el || !el.isConnected || el.getAttribute('data-mida-f') !== String(f)) return null;
    return el;
  }

  /**
   * The ONLY place the driver writes to a page: the text goes into field f of
   * the last snapshot (re-checked now: the page may have turned it into a
   * password field since), followed by the input and change events a page
   * listens to. Never Enter, never a key, never a submit: a search that needs
   * Enter or a button stays for the person (phase 1, D2 a).
   */
  async function typeInto(f, text, ctx) {
    var el = fieldFor(f);
    if (!el) return { ok: false, error: 'field_not_found' };
    if (!L.fieldTypeable(describeField(el))) { log('field_not_allowed'); return { ok: false, error: 'field_not_allowed' }; }
    if (!L.typeTextValid(text)) return { ok: false, error: 'text_not_allowed' };
    if (!L.urlAllowed(location.href, { builtIn: ctx.builtIn, hosts: ctx.hosts, web: ctx.web === true, allow: ctx.allow })) {
      return { ok: false, error: 'host_not_allowed' };
    }
    var epoch = pauseEpoch;
    var stops = stopEpoch;
    await pointAt(el);
    // LF-100714 (Vitor): the person used the tab during the cursor animation (even if already resumed): nothing is typed.
    // Vitor 17/11: «Parar» during the animation: nothing is typed either.
    var why = interrupted(epoch, stops);
    if (why) return why;
    // Vitor 17/11: the page had 600 ms to swap the field, turn it into a password/card field,
    // disable it or move off the run's hosts: everything is checked again right before the write.
    if (fieldFor(f) !== el) return { ok: false, error: 'field_not_found' };
    if (!L.fieldTypeable(describeField(el))) { log('field_not_allowed'); return { ok: false, error: 'field_not_allowed' }; }
    if (!L.urlAllowed(location.href, { builtIn: ctx.builtIn, hosts: ctx.hosts, web: ctx.web === true, allow: ctx.allow })) {
      return { ok: false, error: 'host_not_allowed' };
    }
    el.value = text;
    // Only 'input' (#1176 t3z): a WebForms AutoPostBack field runs __doPostBack →
    // form.submit() on 'change', and form.submit() fires no submit event the
    // guard could cancel. Filter-as-you-type pages listen to 'input'.
    el.dispatchEvent(new Event('input', { bubbles: true }));
    log('typed');
    return { ok: true };
  }

  /** LF-100715 — scroll the page by most of a screen (lazy lists load more). */
  function scrollPage(direction) {
    var h = Math.round((window.innerHeight || 800) * 0.8);
    window.scrollBy(0, direction === 'up' ? -h : h);
    return true;
  }

  // ---------------------------------------------------------------- download

  /**
   * Resolve a download request on link n. Nothing is fetched here: an 'href'
   * link returns its URL (the worker hands it to chrome.downloads, which uses
   * the person's own cookies); a postback link goes through the same click
   * guard as click() and is returned for the worker to fire.
   */
  async function resolveDownload(n, cmd, ctx) {
    var el = linkFor(n);
    if (!el) return { ok: false, error: 'element_not_found' };
    var g = L.clickGuard(el, cmd, { pageUrl: location.href, builtIn: ctx.builtIn, hosts: ctx.hosts, web: ctx.web === true, allow: ctx.allow });
    if (!g.ok) { log(g.error); return g; }
    if (g.kind === 'href' && !L.fetchAllowed(g.href, location.href, ctx.builtIn, ctx.hosts, ctx.web === true, ctx.allow)) {
      return { ok: false, error: 'host_not_allowed' };
    }
    var epoch = pauseEpoch;
    var stops = stopEpoch;
    await pointAt(el);
    var why = interrupted(epoch, stops);
    if (why) return why;
    return g;
  }

  globalThis.__midaDriver = {
    snapshot: snapshot,
    click: click,
    resolveDownload: resolveDownload,
    typeInto: typeInto,
    scrollPage: scrollPage,
    showOverlay: function () { buildOverlay(); return true; },
    setPaused: function (paused, id) { buildOverlay(); setPaused(paused === true, id); return true; },
    removeOverlay: function () { removeOverlay(); return true; },
    stop: stop,
  };
  log('injected');
})();
