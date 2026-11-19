/*
 * Mida browser extension: pure logic shared by the service worker, the
 * injected driver, the options page and the Node unit tests.
 *
 * No chrome.* and no DOM globals in here: every function takes plain values
 * or element-like objects ({tagName, getAttribute, parentElement}).
 */
(function (root) {
  'use strict';

  var VERSION = '0.4.0';

  var PLATFORM_ORIGINS = [
    'https://lf.outsmartis.dev',
    'https://lfimovida.pt',
    'https://www.lfimovida.pt',
  ];

  // LF-1676: the agent portal (policy runs) and the public site (product documents).
  var DEFAULT_HOSTS = ['online.realvidaseguros.pt', 'www.realvidaseguros.pt'];

  // LF-100716 — «Permitir a web inteira» (options): the optional host permission it asks for.
  var WEB_ORIGINS = ['https://*/*'];

  // LF-100716 — the denylist of the whole-web mode. A host is refused when it IS
  // one of these domains or a subdomain of one. The SAME list is
  // MidaBrowser::DENIED_DOMAINS on the server; a test compares the two.
  var DENIED_DOMAINS = [
    // The platform.
    'lfimovida.pt', 'outsmartis.dev',
    // Webmail.
    'gmail.com', 'mail.google.com', 'outlook.com', 'outlook.live.com', 'outlook.office.com', 'outlook.office365.com',
    'outlook.cloud.microsoft', 'hotmail.com', 'live.com', 'mail.yahoo.com', 'mail.proton.me', 'proton.me', 'app.tuta.com',
    'icloud.com', 'mail.sapo.pt', 'webmail.meo.pt',
    // Local and private names (suffixes).
    'localhost', 'local', 'internal', 'lan', 'intranet', 'home', 'box', 'ip', 'home.arpa', 'arpa', 'ts.net',
    // Public names that resolve to private IPs (or to whatever the asker wants).
    'nip.io', 'sslip.io', 'xip.io', 'localtest.me', 'lvh.me', 'localho.st', 'traefik.me', 'vcap.me', '1u.ms', 'rbndr.us',
  ];

  // LF-100716 — logged-in / personal-account sites, blocked by default (decision
  // 13/11 via the chief of staff: the run uses the person's own cookies). The ONE
  // list to edit to loosen it; the SAME list is MidaBrowser::LOGGED_IN_DOMAINS
  // on the server, and a test compares the two.
  var LOGGED_IN_DOMAINS = [
    // L&F's own mail host (config/process_email.php).
    'mail.lfimovida.pt',
    // Google (Drive, Docs, Calendar, Photos, accounts), Microsoft 365, Dropbox.
    'drive.google.com', 'docs.google.com', 'accounts.google.com', 'calendar.google.com', 'myaccount.google.com', 'photos.google.com',
    'sharepoint.com', 'onedrive.live.com', 'onedrive.com', 'teams.microsoft.com', 'office.com', 'microsoft365.com', 'dropbox.com',
    // Messaging and social networks.
    'web.whatsapp.com', 'linkedin.com', 'facebook.com', 'instagram.com', 'x.com', 'twitter.com',
    // State (Finanças, Segurança Social Direta).
    'portaldasfinancas.gov.pt', 'seg-social.pt',
    // Homebanking and payments (the whole domain, public pages too).
    'cgd.pt', 'millenniumbcp.pt', 'novobanco.pt', 'santander.pt', 'bancobpi.pt', 'bancoctt.pt', 'montepio.pt',
    'creditoagricola.pt', 'activobank.pt', 'bankinter.pt', 'revolut.com', 'paypal.com',
  ];

  // LF-100716 (t44 MED-1) — the policy portal (MidaBrowser::hosts() default):
  // never on a whole-web run, only through the policy tool and its checks.
  var POLICY_HOSTS = ['online.realvidaseguros.pt'];

  // LF-100716 (t44 LOW-2) — whole-web downloads: document types only
  // (MidaBrowser::DOCUMENT_EXTENSIONS).
  var DOCUMENT_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'odt', 'ods', 'jpg', 'jpeg', 'png', 'xml'];

  // First host label that means mail or a hosting panel (MidaBrowser::DENIED_LABELS).
  var DENIED_LABELS = [
    'mail', 'webmail', 'email', 'correio', 'owa', 'imap', 'smtp', 'pop', 'pop3', 'roundcube', 'cpanel', 'webdisk', 'autodiscover',
  ];

  var LIMITS = {
    textChars: 6000,
    linkText: 120,
    postbackTarget: 200,
    links: 150,
    downloadStartMs: 15000,
    downloadDoneMs: 60000,
    loadTimeoutMs: 20000,
    quietMs: 4000,
    cursorMs: 600,
    // LF-100714 — per task, enforced here whatever the server asks: 10 minutes and 30 actions
    // (start, open, click, fetch; a snapshot only reads). A real click or key of the person in
    // the run tab pauses the task; a command waits this long for «Continuar» (under the
    // platform's 30 s per command), then answers paused_by_user.
    runMs: 600000,
    runActions: 30,
    pauseWaitMs: 25000,
    // LF-100716 (TOConline): open shadow roots read by a snapshot (Polymer / web-component apps).
    shadowRoots: 200,
    shadowDepth: 8,
    shadowElements: 20000,
    // LF-100715 — fields a snapshot lists (never their values) and the longest text Mida may type.
    fields: 30,
    fieldLabel: 80,
    typeChars: 200,
    typeSettleMs: 400,
  };

  var ERRORS = [
    'stopped_by_user', 'host_not_allowed', 'no_run_tab', 'element_not_found',
    'not_a_link', 'postback_not_allowed', 'load_timeout', 'fetch_failed',
    'download_not_started', 'download_interrupted', 'bad_request',
    'download_host_not_allowed', 'download_type_not_allowed',
    // LF-100715 — typing: the field is gone, sensitive, or the text is not allowed.
    'field_not_found', 'field_not_allowed', 'text_not_allowed', 'no_history',
    // Vitor 17/11 — Chrome refused the run tab's block rules (the site is not opened / the run stops).
    'rules_failed',
  ];

  var COMMAND_TYPES = ['hello', 'start', 'snapshot', 'click', 'open', 'fetch', 'stop', 'type', 'scroll', 'back'];

  // ---------------------------------------------------------------- hosts

  var HOSTNAME_RE = /^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/;

  function normalizeHost(h) {
    if (typeof h !== 'string') return null;
    var v = h.trim().toLowerCase().replace(/\.+$/, '');
    return HOSTNAME_RE.test(v) ? v : null;
  }

  /** Clean a user/platform supplied host list: valid hostnames only, no wildcards, deduped. */
  function normalizeHostList(list) {
    if (!Array.isArray(list)) return [];
    var out = [];
    for (var i = 0; i < list.length; i++) {
      var h = normalizeHost(list[i]);
      if (h && out.indexOf(h) === -1) out.push(h);
    }
    return out;
  }

  /** Hosts allowed for this command: in BOTH the built-in list and the platform's list. */
  function effectiveHosts(builtIn, platformHosts) {
    var a = normalizeHostList(builtIn);
    var b = normalizeHostList(platformHosts);
    return a.filter(function (h) { return b.indexOf(h) !== -1; });
  }

  function parseUrl(url, base) {
    try {
      return base === undefined ? new URL(url) : new URL(url, base);
    } catch (e) {
      return null;
    }
  }

  /**
   * LF-100716 — denied host: a denied domain or subdomain, a mail label, the
   * platform itself, an IP (v4, v6, or the numeric/hex forms a browser reads as
   * one) or a name without a dot.
   */
  function inDomains(h, list) {
    for (var i = 0; i < list.length; i++) {
      if (h === list[i] || h.slice(-(list[i].length + 1)) === '.' + list[i]) return true;
    }
    return false;
  }

  function cleanHost(host) {
    return typeof host === 'string' ? host.trim().toLowerCase().replace(/\.+$/, '') : '';
  }

  /**
   * LF-100716 (TOConline, 13/11) — the FIXED part of the denylist (platform,
   * webmail, mail labels, IPs, private names, no dot). Nothing unlocks it, not
   * even the server's explicit allow list (MidaBrowser::hostFixedDenied).
   */
  function hostFixedDenied(host) {
    var h = cleanHost(host);
    // Anything but [a-z0-9.-] (IPv6 brackets, %-escapes, non-ASCII not yet punycoded) is refused.
    if (h === '' || h.indexOf('.') === -1 || !/^[a-z0-9.-]+$/.test(h)) return true;
    var labels = h.split('.');
    if (/^(\d+|0x[0-9a-f]*)$/.test(labels[labels.length - 1]) || DENIED_LABELS.indexOf(labels[0]) !== -1) return true;
    var platform = PLATFORM_ORIGINS.map(function (o) { return o.replace(/^https:\/\//, ''); });
    return inDomains(h, DENIED_DOMAINS.concat(platform));
  }

  function hostDenied(host) {
    return hostFixedDenied(host) || inDomains(cleanHost(host), LOGGED_IN_DOMAINS);
  }

  /**
   * LF-100716 (TOConline) — the run's explicit allow list from the server
   * (MIDA_BROWSER_WEB_ALLOW, for the person's roles): valid hostnames only,
   * never a host of the fixed denylist and never a policy-portal host. Exact host
   * only (no subdomains): see webAllowed and DNR rule 6.
   */
  function allowList(list) {
    return normalizeHostList(list).filter(function (h) { return !hostFixedDenied(h) && POLICY_HOSTS.indexOf(h) === -1; });
  }

  /** No credentials in the URL. */
  function hostAllowedShape(u) {
    if (u.username || u.password) return false;
    return true;
  }

  /** https only, exact hostname match against the intersection, no credentials in the URL, never a denied host. */
  function hostAllowed(url, builtIn, platformHosts) {
    var u = parseUrl(url);
    if (!u || u.protocol !== 'https:') return false;
    if (!hostAllowedShape(u)) return false;
    var host = u.hostname.toLowerCase().replace(/\.$/, '');
    if (hostDenied(host)) return false;
    return effectiveHosts(builtIn, platformHosts).indexOf(host) !== -1;
  }

  /**
   * LF-100716 — whole-web mode: https, default port, no credentials, not a denied host.
   * `allow` (the server's explicit list for this run) beats only the logged-in
   * and policy-portal lists, never the fixed denylist.
   */
  function webAllowed(url, allow) {
    var u = parseUrl(url);
    if (!u || u.protocol !== 'https:') return false;
    if (u.port !== '') return false;
    var host = u.hostname.toLowerCase().replace(/\.+$/, '');
    if (!hostAllowedShape(u) || hostFixedDenied(host)) return false;
    if (allowList(allow).indexOf(host) !== -1) return true;
    return !inDomains(host, LOGGED_IN_DOMAINS) && !inDomains(host, POLICY_HOSTS);
  }

  /** A downloaded file name with a non-document extension (none = decided by the name Chrome gives it). */
  function documentTypeDenied(name) {
    var base = downloadBasename(name);
    var dot = base.lastIndexOf('.');
    var ext = dot === -1 ? '' : base.slice(dot + 1).toLowerCase();
    return ext !== '' && DOCUMENT_EXTENSIONS.indexOf(ext) === -1;
  }

  // declarativeNetRequest session rule ids of the run tab (one run tab at a time).
  var DNR_RULE_IDS = [1, 2, 3, 4, 5, 6];

  /**
   * LF-100716 — whole-web runs: session rules (only for the run tab) that block
   * page, frame and XHR requests to the denylist before they leave the browser,
   * so a redirect never reaches a denied host while the run is still stopping.
   */
  function dnrRules(tabId, allow) {
    var condition = function (extra) {
      var c = { tabIds: [tabId], resourceTypes: ['main_frame', 'sub_frame', 'xmlhttprequest'] };
      for (var k in extra) c[k] = extra[k];
      return c;
    };
    var platform = PLATFORM_ORIGINS.map(function (o) { return o.replace(/^https:\/\//, ''); });
    var block = { type: 'block' };
    return [
      { id: 1, priority: 1, action: block, condition: condition({ requestDomains: DENIED_DOMAINS.concat(platform) }) },
      { id: 2, priority: 1, action: block, condition: condition({ regexFilter: '^[a-z]+://(' + DENIED_LABELS.join('|') + ')\\.' }) },
      // IP literals: [v6], all-numeric, or a numeric/hex last label.
      { id: 3, priority: 1, action: block, condition: condition({ regexFilter: '^[a-z]+://(\\[|[^/?#:]*\\.(?:[0-9]+|0x[0-9a-f]*)(?:[:/?#]|$)|[0-9]+(?:[:/?#]|$))' }) },
      // A name without a dot (intranet, router).
      { id: 4, priority: 1, action: block, condition: condition({ regexFilter: '^[a-z]+://[^/?#:.]+(?:[:/?#]|$)' }) },
      // Logged-in sites and the policy portal (no exclusions: excludedRequestDomains would also match subdomains).
      { id: 5, priority: 1, action: block, condition: condition({ requestDomains: LOGGED_IN_DOMAINS.concat(POLICY_HOSTS) }) },
    ].concat(allowList(allow).length ? [
      // The run's explicit allow list: an allow rule of higher priority anchored on the EXACT host
      // (regexFilter; requestDomains/excludedRequestDomains match subdomains). allowList() never
      // holds a fixed-denied or policy host, so rules 1-4 never need to lose to it.
      { id: 6, priority: 2, action: { type: 'allow' }, condition: condition({
        regexFilter: '^https://(' + allowList(allow).map(function (h) { return h.replace(/[.]/g, '\\.'); }).join('|') + ')(?::443)?(?:[/?#]|$)' }) },
    ] : []);
  }

  /**
   * LF-100715 (D2 a, phase 1 read-only) — no form POST from the run tab: a
   * POST navigation (main frame or frame) is blocked for as long as the run
   * lasts. The policy portal's own __doPostBack links are the one exception
   * (André 11/11 R1 a), so the rule is only added when the run does not allow
   * postbacks. A second layer: Mida never presses buttons or Enter, and the
   * driver cancels a form submit it did not see the person start.
   */
  var POST_RULE_ID = 7;
  function postRule(tabId) {
    return { id: POST_RULE_ID, priority: 3, action: { type: 'block' },
      condition: { tabIds: [tabId], resourceTypes: ['main_frame', 'sub_frame'], requestMethods: ['post'] } };
  }

  // ---------------------------------------------------------------- fields (LF-100715)

  // Only short single-line fields (search, filter, a number); never email, phone,
  // password, file, hidden or a textarea (phase 1: find things, not fill forms).
  var TYPEABLE_TYPES = ['', 'text', 'search', 'number'];
  var SENSITIVE_AUTOCOMPLETE = /^(cc-|one-time-code$|current-password$|new-password$)/;
  var SENSITIVE_WORDS = /(pass|senha|palavra[- ]?chave|pwd|\bpin\b|cvv|cvc|cart[aã]o|\bcard|iban|\botp\b|c[oó]digo (de )?(acesso|verifica|seguran)|token|\blogin|\buser(name)?\b|utilizador|e-?mail|\bnif\b|contribuinte)/i;
  // #1176 t3z: an inline handler that posts the form back or submits it.
  var SUBMITTING_HANDLER = /__doPostBack|submit/i;

  /**
   * Is a field Mida must never type into nor read? f = {tag, type, autocomplete,
   * name, id, label}. Sensitive = password, card, cc-<x> or one-time-code by type,
   * autocomplete token or by its name, id or label.
   */
  function fieldSensitive(f) {
    var type = String(f.type || '').toLowerCase();
    if (type === 'password') return true;
    var tokens = String(f.autocomplete || '').toLowerCase().split(/\s+/);
    for (var i = 0; i < tokens.length; i++) if (SENSITIVE_AUTOCOMPLETE.test(tokens[i])) return true;
    return SENSITIVE_WORDS.test([f.name, f.id, f.label].map(function (x) { return String(x || ''); }).join(' '));
  }

  /** A field Mida may type into: a short single-line input that is not sensitive, disabled or read-only. */
  function fieldTypeable(f) {
    if (String(f.tag || '').toLowerCase() !== 'input') return false;
    if (TYPEABLE_TYPES.indexOf(String(f.type || '').toLowerCase()) === -1) return false;
    if (f.disabled || f.readOnly) return false;
    if (SUBMITTING_HANDLER.test(String(f.handlers || ''))) return false;
    return !fieldSensitive(f);
  }

  /** Numbered fields for a snapshot: {f, label, type}. Never a value. */
  function assembleFields(cands) {
    var fields = [];
    var tagged = [];
    for (var i = 0; i < (cands || []).length && fields.length < LIMITS.fields; i++) {
      if (!fieldTypeable(cands[i])) continue;
      var f = fields.length + 1;
      fields.push({ f: f, label: collapseText(cands[i].label || cands[i].name || '', LIMITS.fieldLabel), type: String(cands[i].type || 'text').toLowerCase() || 'text' });
      tagged.push({ index: i, f: f });
    }
    return { fields: fields, tagged: tagged };
  }

  /** Text Mida may type: 1-200 characters, one line, no control characters. */
  function typeTextValid(text) {
    return typeof text === 'string' && text.length > 0 && text.length <= LIMITS.typeChars && !/[\u0000-\u001f\u007f]/.test(text);
  }

  /** The rule of a run: ctx.web === true -> denylist only; otherwise the host lists. */
  function urlAllowed(url, ctx) {
    var c = ctx || {};
    return c.web === true ? webAllowed(url, c.allow) : hostAllowed(url, c.builtIn, c.hosts);
  }

  /** Download (fetch) targets: allowed AND on the same host as the page the run tab shows. */
  function fetchAllowed(url, pageUrl, builtIn, platformHosts, web, allow) {
    var u = parseUrl(url);
    var p = parseUrl(pageUrl);
    if (!u || !p) return false;
    if (u.hostname.toLowerCase() !== p.hostname.toLowerCase()) return false;
    var ctx = { builtIn: builtIn, hosts: platformHosts, web: web === true, allow: allow };
    return urlAllowed(url, ctx) && urlAllowed(pageUrl, ctx);
  }

  function isPlatformOrigin(origin) {
    return PLATFORM_ORIGINS.indexOf(origin) !== -1;
  }

  // ---------------------------------------------------------------- links

  // WebForms: javascript:__doPostBack('ctl00$Main$lnkDocs','') (optional trailing ;)
  var POSTBACK_RE = /^javascript:\s*__doPostBack\(\s*'([^'\\]*)'\s*,\s*'([^'\\]*)'\s*\)\s*;?\s*$/i;

  // LF-100716 (TOConline) — a hash ROUTE of a single-page app («#/faturas», «#!/x»).
  // A bare «#» or an in-page anchor («#top») is not one.
  var HASH_ROUTE_RE = /^#!?\//;

  /**
   * Classify an <a>'s raw href attribute.
   * A hash route («#/faturas», or an absolute URL whose fragment is one) keeps
   * its fragment and resolves to the absolute same-document URL; any other
   * fragment is dropped (and a bare «#…» is not a link).
   * -> {kind:'href', href:<absolute>} | {kind:'postback', target, argument} | {kind:null, reason}
   */
  function classifyHref(rawHref, baseUrl) {
    if (typeof rawHref !== 'string') return { kind: null, reason: 'no_href' };
    var raw = rawHref.trim();
    if (raw === '' || (raw.charAt(0) === '#' && !HASH_ROUTE_RE.test(raw))) return { kind: null, reason: 'no_href' };
    // Strip whitespace/control chars browsers ignore inside a scheme ("java\tscript:").
    var squashed = raw.replace(/[\u0000-\u0020]/g, '');
    if (/^javascript:/i.test(squashed)) {
      var m = POSTBACK_RE.exec(raw);
      if (m) return { kind: 'postback', target: m[1], argument: m[2] };
      return { kind: null, reason: 'javascript' };
    }
    var u = parseUrl(raw, baseUrl);
    if (!u) return { kind: null, reason: 'bad_url' };
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return { kind: null, reason: 'scheme' };
    if (!HASH_ROUTE_RE.test(u.hash)) u.hash = '';
    return { kind: 'href', href: u.href };
  }

  var FORBIDDEN_CLICK_TAGS = ['BUTTON', 'INPUT', 'SELECT', 'TEXTAREA', 'OPTION', 'LABEL'];

  function tagOf(el) {
    return el && typeof el.tagName === 'string' ? el.tagName.toUpperCase() : '';
  }

  /**
   * The click guard. el is element-like; cmd is the platform command;
   * ctx = {pageUrl, builtIn, hosts}.
   * Only <a href> is clickable; an <a> inside a <form> is fine (WebForms wraps
   * the whole page in one), an <a> nested in a control is not.
   * -> {ok:true, kind, href?|target,argument} | {ok:false, error}
   */
  function clickGuard(el, cmd, ctx) {
    if (!el) return { ok: false, error: 'element_not_found' };
    if (tagOf(el) !== 'A') return { ok: false, error: 'not_a_link' };
    for (var p = parentOf(el); p; p = parentOf(p)) {
      if (FORBIDDEN_CLICK_TAGS.indexOf(tagOf(p)) !== -1) return { ok: false, error: 'not_a_link' };
    }
    var raw = typeof el.getAttribute === 'function' ? el.getAttribute('href') : null;
    var c = classifyHref(raw, ctx && ctx.pageUrl);
    if (c.kind === 'postback') {
      if (!cmd || cmd.allowPostback !== true) return { ok: false, error: 'postback_not_allowed' };
      return { ok: true, kind: 'postback', target: c.target, argument: c.argument };
    }
    if (c.kind === 'href') {
      if (!urlAllowed(c.href, ctx)) return { ok: false, error: 'host_not_allowed' };
      return { ok: true, kind: 'href', href: c.href };
    }
    return { ok: false, error: 'not_a_link' };
  }

  // ---------------------------------------------------------------- text

  // Text inside these is never put in a snapshot (form values, scripts, our own overlay).
  var TEXT_SKIP_TAGS = ['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE', 'INPUT', 'TEXTAREA', 'SELECT', 'OPTION', 'BUTTON'];

  /**
   * LF-100716 (TOConline) — the parent element, crossing a shadow root to its
   * host, so a link or text inside a web component still sees the controls
   * (BUTTON, SELECT…) and our overlay around it.
   */
  function parentOf(el) {
    if (!el) return null;
    if (el.parentElement) return el.parentElement;
    var n = el.parentNode;
    return n && n.host && typeof n.host === 'object' ? n.host : null;
  }

  /**
   * LF-100716 (TOConline) — the roots a snapshot reads: the document and every
   * OPEN shadow root under it, recursively (el.shadowRoot; a CLOSED root is
   * null there and stays invisible). Capped: at most LIMITS.shadowRoots roots,
   * LIMITS.shadowDepth levels and LIMITS.shadowElements elements scanned, so a
   * huge app cannot make the snapshot run away. Read-only: nothing is touched.
   * root needs querySelectorAll('*'). -> {roots, capped}
   */
  function openRoots(root) {
    var roots = [root];
    var capped = false;
    var scanned = 0;
    var queue = [{ node: root, depth: 0 }];
    while (queue.length) {
      var cur = queue.shift();
      var els = cur.node && typeof cur.node.querySelectorAll === 'function' ? cur.node.querySelectorAll('*') : [];
      for (var i = 0; i < els.length; i++) {
        if (++scanned > LIMITS.shadowElements) return { roots: roots, capped: true };
        var sr = els[i].shadowRoot;
        if (!sr || typeof sr !== 'object') continue;
        if (cur.depth + 1 > LIMITS.shadowDepth || roots.length >= LIMITS.shadowRoots) { capped = true; continue; }
        roots.push(sr);
        queue.push({ node: sr, depth: cur.depth + 1 });
      }
    }
    return { roots: roots, capped: capped };
  }

  function isExcludedTextContainer(el) {
    for (var p = el; p; p = parentOf(p)) {
      if (TEXT_SKIP_TAGS.indexOf(tagOf(p)) !== -1) return true;
      if (typeof p.getAttribute === 'function' && p.getAttribute('data-mida-overlay') !== null) return true;
    }
    return false;
  }

  function collapseText(s, cap) {
    if (typeof s !== 'string') return '';
    var t = s.replace(/\s+/g, ' ').trim();
    var max = typeof cap === 'number' ? cap : LIMITS.textChars;
    return t.length > max ? t.slice(0, max) : t;
  }

  /**
   * Assemble a snapshot from collected parts. candidates = [{text, rawHref}] in
   * document order; refused links (plain javascript:, mailto:, #) are dropped.
   * Returns {snapshot, tagged:[{index, n}]} so the caller can tag elements.
   */
  function assembleSnapshot(input) {
    var links = [];
    var tagged = [];
    var cands = input.candidates || [];
    for (var i = 0; i < cands.length && links.length < LIMITS.links; i++) {
      var c = classifyHref(cands[i].rawHref, input.url);
      if (!c.kind) continue;
      var n = links.length + 1;
      var link = {
        n: n,
        text: collapseText(cands[i].text || '', LIMITS.linkText),
        href: c.kind === 'href' ? c.href : 'postback',
        kind: c.kind,
      };
      // The control id lets the server refuse action-looking postbacks (delete, submit...).
      if (c.kind === 'postback') link.target = c.target.slice(0, LIMITS.postbackTarget);
      links.push(link);
      tagged.push({ index: i, n: n });
    }
    return {
      snapshot: {
        url: input.url,
        title: collapseText(input.title || '', 300),
        text: collapseText((input.textParts || []).join(' '), LIMITS.textChars),
        links: links,
      },
      tagged: tagged,
    };
  }

  // ---------------------------------------------------------------- downloads

  /** Basename only: the platform never learns the person's download folder. */
  function downloadBasename(path) {
    if (typeof path !== 'string') return '';
    return path.split(/[\\/]/).pop();
  }

  /**
   * Does a chrome.downloads item belong to the action Mida just performed?
   * opts = {builtIn, hosts, web?, since (ms epoch when the action started), href?}.
   * Must have started at/after `since`, its referrer or final URL must be on an
   * allowed host, and for an 'href' download its URL must be exactly that href.
   * No fallback: anything else is not ours.
   */
  function downloadMatches(item, opts) {
    if (!item || !opts) return false;
    var started = Date.parse(item.startTime);
    // 2 s slack: Chrome may round startTime down; host + URL checks still apply.
    if (!(started >= opts.since - 2000)) return false;
    var finalUrl = item.finalUrl || item.url;
    if (!urlAllowed(item.referrer, opts) && !urlAllowed(finalUrl, opts)) return false;
    if (typeof opts.href === 'string' && item.url !== opts.href && item.finalUrl !== opts.href) return false;
    return true;
  }

  /** What the platform receives about a download: no bytes, no path. */
  function downloadResult(item) {
    var size = typeof item.fileSize === 'number' && item.fileSize >= 0 ? item.fileSize
      : (typeof item.bytesReceived === 'number' ? item.bytesReceived : 0);
    return { filename: downloadBasename(item.filename), size: size, state: item.state };
  }

  // ---------------------------------------------------------------- protocol

  function isStringArray(a) {
    return Array.isArray(a) && a.every(function (x) { return typeof x === 'string'; });
  }

  function isPositiveInt(n) {
    return typeof n === 'number' && Number.isInteger(n) && n > 0;
  }

  /** Shape check of a platform command; -> null when fine, else 'bad_request'. */
  function validateCommand(msg) {
    if (!msg || typeof msg !== 'object') return 'bad_request';
    if (typeof msg.id !== 'string' && typeof msg.id !== 'number') return 'bad_request';
    if (COMMAND_TYPES.indexOf(msg.type) === -1) return 'bad_request';
    var p = msg.payload || {};
    if (typeof p !== 'object') return 'bad_request';
    if (p.web !== undefined && typeof p.web !== 'boolean') return 'bad_request';
    if (p.allow !== undefined && !isStringArray(p.allow)) return 'bad_request';
    switch (msg.type) {
      case 'start':
      case 'open':
        if (typeof p.url !== 'string' || !isStringArray(p.hosts)) return 'bad_request';
        break;
      case 'click':
        if (!isPositiveInt(p.n) || !isStringArray(p.hosts)) return 'bad_request';
        break;
      case 'fetch':
        // Only a link from the last snapshot; no free-form URL downloads.
        if (!isPositiveInt(p.n) || !isStringArray(p.hosts) || p.url !== undefined) return 'bad_request';
        break;
      case 'type':
        // LF-100715 — only a field of the last snapshot, never a selector or a submit flag.
        if (!isPositiveInt(p.f) || !isStringArray(p.hosts) || !typeTextValid(p.text) || p.submit !== undefined) return 'bad_request';
        break;
      case 'scroll':
        if ((p.direction !== 'down' && p.direction !== 'up') || !isStringArray(p.hosts)) return 'bad_request';
        break;
      case 'back':
        if (!isStringArray(p.hosts) || p.url !== undefined) return 'bad_request';
        break;
    }
    return null;
  }

  /**
   * Bridge-side filter of a window 'message' event. Returns the request
   * {id, type, payload} or null. Only same-window posts from a platform origin
   * whose data says source:'mida-platform'.
   */
  function bridgeAccept(event, win) {
    if (!event || event.source !== win) return null;
    if (!isPlatformOrigin(event.origin)) return null;
    var d = event.data;
    if (!d || typeof d !== 'object' || d.source !== 'mida-platform') return null;
    if (typeof d.id !== 'string' && typeof d.id !== 'number') return null;
    return { id: d.id, type: d.type, payload: d.payload };
  }

  /** The reply the bridge posts back: always carries the id of the request it answers. */
  function bridgeReply(id, response) {
    var r = response && typeof response === 'object' ? response : { ok: false, error: 'fetch_failed' };
    var out = { source: 'mida-extension', id: id, ok: r.ok === true };
    if (out.ok) out.result = r.result;
    else out.error = ERRORS.indexOf(r.error) !== -1 ? r.error : 'bad_request';
    return out;
  }

  /**
   * Page-side helper (for the platform): resolves only replies to ids it sent.
   * pending = Map id -> resolver. Returns true if the reply was consumed.
   */
  function acceptReply(pending, data) {
    if (!data || data.source !== 'mida-extension') return false;
    if (!pending.has(data.id)) return false;
    var resolve = pending.get(data.id);
    pending.delete(data.id);
    resolve(data);
    return true;
  }

  // ---------------------------------------------------------------- logging

  var LOG_WORDS = COMMAND_TYPES.concat(ERRORS, [
    'ok', 'injected', 'loaded', 'navigating', 'quiet', 'stopped', 'run_ended', 'overlay',
    'download_started', 'download_complete', 'download_refused',
  ]);

  /** Console logging restricted to fixed status words: page text can never reach the console. */
  function statusWord(w) {
    return LOG_WORDS.indexOf(w) !== -1 ? w : 'other';
  }

  function makeLogger(sink) {
    return function () {
      var words = [];
      for (var i = 0; i < arguments.length; i++) words.push(statusWord(arguments[i]));
      sink('[mida] ' + words.join(' '));
    };
  }

  var api = {
    VERSION: VERSION,
    PLATFORM_ORIGINS: PLATFORM_ORIGINS,
    DEFAULT_HOSTS: DEFAULT_HOSTS,
    WEB_ORIGINS: WEB_ORIGINS,
    DENIED_DOMAINS: DENIED_DOMAINS,
    DENIED_LABELS: DENIED_LABELS,
    LOGGED_IN_DOMAINS: LOGGED_IN_DOMAINS,
    POLICY_HOSTS: POLICY_HOSTS,
    DOCUMENT_EXTENSIONS: DOCUMENT_EXTENSIONS,
    DNR_RULE_IDS: DNR_RULE_IDS,
    dnrRules: dnrRules,
    POST_RULE_ID: POST_RULE_ID,
    postRule: postRule,
    fieldSensitive: fieldSensitive,
    fieldTypeable: fieldTypeable,
    assembleFields: assembleFields,
    typeTextValid: typeTextValid,
    documentTypeDenied: documentTypeDenied,
    hostDenied: hostDenied,
    hostFixedDenied: hostFixedDenied,
    allowList: allowList,
    webAllowed: webAllowed,
    urlAllowed: urlAllowed,
    LIMITS: LIMITS,
    ERRORS: ERRORS,
    COMMAND_TYPES: COMMAND_TYPES,
    normalizeHost: normalizeHost,
    normalizeHostList: normalizeHostList,
    effectiveHosts: effectiveHosts,
    hostAllowed: hostAllowed,
    fetchAllowed: fetchAllowed,
    isPlatformOrigin: isPlatformOrigin,
    classifyHref: classifyHref,
    clickGuard: clickGuard,
    parentOf: parentOf,
    openRoots: openRoots,
    isExcludedTextContainer: isExcludedTextContainer,
    collapseText: collapseText,
    assembleSnapshot: assembleSnapshot,
    downloadBasename: downloadBasename,
    downloadMatches: downloadMatches,
    downloadResult: downloadResult,
    validateCommand: validateCommand,
    bridgeAccept: bridgeAccept,
    bridgeReply: bridgeReply,
    acceptReply: acceptReply,
    statusWord: statusWord,
    makeLogger: makeLogger,
  };

  if (typeof module === 'object' && module.exports) module.exports = api;
  root.MidaLib = api;
})(typeof globalThis !== 'undefined' ? globalThis : this);
