# Mida browser extension (LF-1676 phase 1: LF-100714, LF-100715)

Chrome MV3 extension that lets Mida (the L&F platform assistant) drive **one** tab
on the Real Vida agent portal (`https://online.realvidaseguros.pt`) using the
person's own logged-in session, or on a public insurer site the platform
administration approved (`https://www.realvidaseguros.pt`, for a product's public
documents). The person sees everything and can stop it.

## Install (load unpacked)

1. Open `chrome://extensions`.
2. Turn on **Developer mode** (top right).
3. Click **Load unpacked** and select this folder (`tools/mida-browser-extension`).
4. Optional: **Details → Extension options** to edit the built-in host list
   (default `online.realvidaseguros.pt` and `www.realvidaseguros.pt`). A list saved
   there replaces the default: if you saved one before, add `www.realvidaseguros.pt`
   to it (or press «Repor» to go back to the default).

After editing files, press the reload icon on the extension card and reload the
platform tab (the old bridge loses its connection when the extension reloads).

## What it can do

- Open an allowlisted URL in a new active tab (the "run tab"), or reuse it.
- Read the page: title, visible text (max 6000 chars), visible links (max 150).
- Follow a link from the last snapshot: normal `href` links and WebForms
  `javascript:__doPostBack('x','y')` links.
- Download a document **to the person's computer** (Chrome's own download, with
  the person's cookies). The platform only learns `{filename (basename), size, state}`.
- Show that it is in control: 4px purple frame, banner
  «A Mida está a controlar este separador» with a «Parar» button, and a cursor dot
  that moves to the link ~600 ms before each click and highlights it.

- Keep the run tab in its own tab group «Mida» (only that tab; your other tabs and
  groups are never touched).
- Pause when **you** use the run tab (LF-100714): a real click or key on the page
  (`isTrusted`; Mida itself never fires events) switches the banner to «A Mida está em
  pausa» with «Continuar» and «Parar». A command waits up to 25 s for «Continuar»;
  without it the task ends (`paused_by_user`).
- Limit every task to 10 minutes and 30 actions (start, open, click, fetch; reading a
  page is free), whatever the platform asks (`run_limit`). «Parar» in the conversation
  answers at once, even while a command waits on a pause.
  A click, download or typing still in its cursor animation when «Parar» is pressed
  (banner or conversation) is cancelled: nothing is typed, no link followed. A page
  load already sent may still finish; the next command fails with `stopped_by_user`.
- Block POST navigations from the run tab for the WHOLE task, the policy portal
  included (declarativeNetRequest session rule, installed on a blank tab BEFORE the
  first URL loads). Only the extension's own `__doPostBack` on the policy portal
  lifts it, for that one navigation, and puts it back. If Chrome refuses the rules the
  site is not opened (`rules_failed`); if it refuses to put the block back, the task
  stops. The person's own form posts are blocked too while the task runs: «Parar»
  gives them the tab back.
- Check a field again right before typing (after the cursor animation): if the page
  turned it into a password/card field, disabled it, added a postback handler or
  swapped it, nothing is typed. If the person's click opens
  another page in the Mida tab, the banner comes back on that page, still paused.

- «Voltar» (`go_back`, #1176): Chrome skips a history entry the page left through a
  script navigation without a user gesture (how Mida follows a link), so the tab's
  own history has nothing to go back to. The run remembers the pages it left and
  reopens the last one (same host rules as any navigation); only when it remembers
  none does it use the tab's history.

## What it cannot do (by design)

- Type anything but a short search/filter term (`type_text`, LF-100715) into a
  field the last snapshot listed. Never into a password, card, one-time-code,
  login/user-name, e-mail or NIF field, nor a field whose inline handler posts
  back or submits (WebForms AutoPostBack). Typing fires one `input` event only:
  no `change` (it runs AutoPostBack), no key, no Enter. Outside the policy portal
  the server refuses personal data (NIF, phone, e-mail, IBAN) and a name taken
  from the request that the page does not show (a heuristic: common Portuguese
  names, or two such words).
- Focus inputs, submit forms, click `<button>`, `<input>`,
  `<select>`, `<textarea>`, `<label>` or anything other than an `<a href>`.
  An `<a>` inside the page's `<form>` is fine (WebForms wraps every page in one);
  an `<a>` nested inside a control is not.
- Run any other `javascript:` href (including `WebForm_DoPostBackWithOptions(...)`
  and `__doPostBack(...)` followed by extra code).
- Run an `<a>`'s `onclick` handler: href links are followed with `location.assign`,
  postbacks call the page's own `__doPostBack(target, argument)` with the two
  strings parsed from the href.
- Leave the allowlist: the run tab may only be on a host that is in **both** the
  extension's built-in list **and** the `hosts` array of the command. A redirect
  elsewhere ends the run (`host_not_allowed`). Downloads must be on the same host as
  the page the run tab shows.
- Read cookies (`chrome.cookies` is not requested), store credentials, or read any
  form value (snapshot text skips inputs, textareas, selects, buttons, scripts).
- Send document bytes to the platform.
- Log page text: the console only gets fixed status words (`[mida] click ok`).

Adding a host outside `*.realvidaseguros.pt` in the options page is not enough:
the manifest's `host_permissions` must also cover it.

On the platform side, the public sites are listed in Admin → Definições Gerais
(«Sites de seguradoras para a Mida», default `www.realvidaseguros.pt`); a site run
only works on a host that is on that list, in the extension's list and in the manifest.

## Protocol (platform page ↔ extension)

The bridge content script runs on `https://lf.outsmartis.dev`, `https://lfimovida.pt`
and `https://www.lfimovida.pt` (top frame only; no localhost or plain-http origin).

Request (platform page):

```js
window.postMessage({ source: 'mida-platform', id, type, payload }, location.origin);
```

Reply (bridge), always with the `id` of the request it answers:

```js
{ source: 'mida-extension', id, ok: true, result }   // or
{ source: 'mida-extension', id, ok: false, error }
```

The bridge only accepts messages with `event.source === window` from one of the three
origins; the worker only accepts them from the bridge in a platform tab (top frame,
not the run tab). Commands run one at a time in arrival order.

Page-side helper (match replies to the ids you sent):

```js
const pending = new Map();
window.addEventListener('message', (e) => {
  if (e.source !== window || e.origin !== location.origin) return;
  const d = e.data;
  if (!d || d.source !== 'mida-extension' || !pending.has(d.id)) return;
  pending.get(d.id)(d); pending.delete(d.id);
});
function mida(type, payload = {}) {
  const id = crypto.randomUUID();
  return new Promise((resolve) => { pending.set(id, resolve); window.postMessage({ source: 'mida-platform', id, type, payload }, location.origin); });
}
// No reply at all within ~1 s to 'hello' = extension not installed.
```

| type | payload | result |
|---|---|---|
| `hello` | – | `{version, hosts}` (built-in list) |
| `start` | `{url, hosts, allowPostback}` | snapshot. Clears "stopped", opens a new active tab (or reuses the run tab), waits for load (20 s). |
| `snapshot` | – | snapshot of the run tab (uses the `hosts` from `start`) |
| `click` | `{n, hosts, allowPostback}` | snapshot after the navigation finished (20 s), or after 4 s with no navigation starting (UpdatePanel / partial postbacks) |
| `open` | `{url, hosts}` | snapshot |
| `fetch` | `{n, hosts, allowPostback}` (a link from the last snapshot; a `url` field is `bad_request`) | `{download: {filename, size, state}, snapshot}` |
| `stop` | – | `{stopped: true}`; same as «Parar» |

`allowPostback` must be exactly `true` for a postback link to be clicked, on the
command AND on the `start` of the task (a command never widens its task).

Snapshot:

```js
{ url, title,
  text,                       // visible text, whitespace collapsed, ≤ 6000 chars
  links: [{ n, text /* ≤120 */, href /* absolute URL or 'postback' */, kind /* 'href' | 'postback' */,
            target /* postback only: control id, e.g. "ctl00$Main$grid$ctl02$lnkDocs", ≤200 */ }] } // ≤ 150, visible only
```

Each listed `<a>` is tagged `data-mida-n="<n>"`; `click`/`fetch` with `n` act on the
element from the **last** snapshot only (a new page means a new snapshot first,
otherwise `element_not_found`).

`fetch` details:
- Only `{n}` (a link from the last snapshot). There is no download by free-form URL.
- `href` link: must be on the run tab's own (allowlisted) host; `chrome.downloads.download({url})`.
- postback link: the link is clicked (same guard and cursor) and the browser's native
  download is picked up.
- The download must start within 15 s (`download_not_started`), and is followed until
  `complete` or `interrupted` (`download_interrupted`) for up to 60 s; after 60 s the
  result has `state: 'in_progress'` and the download keeps going in Chrome.
- Matching: only a download that started after the action, whose referrer or final URL is
  on an allowed host, and (href links) whose URL or final URL is exactly the link's href.
  No fallback: anything else gives `download_not_started`. Filename and size come from that item.

Error codes: `stopped_by_user`, `host_not_allowed`, `no_run_tab`, `element_not_found`,
`not_a_link`, `postback_not_allowed`, `load_timeout`, `fetch_failed`,
`download_not_started`, `download_interrupted`, `bad_request`, `download_host_not_allowed`,
`download_type_not_allowed` (LF-100716: whole-web download cancelled and deleted).

## Files

- `manifest.json`: permissions `tabs`, `scripting`, `storage`, `downloads`,
  `declarativeNetRequestWithHostAccess` (LF-100716: while a whole-web run is active, session rules
  on the run tab block page/frame/XHR requests to the denylist; removed when the run ends).
- `lib.js`: pure logic (host check, link classification, click guard, snapshot capping,
  download matching, bridge filters, status logger). Used by the extension and the tests.
- `background.js`: service worker (run tab, stopped state in `storage.session`, waits, downloads).
- `bridge.js`: content script on the platform origins.
- `driver.js`: injected into the run tab (snapshot, click guard + cursor, overlay).
- `options.html` / `options.js`: built-in host list (`chrome.storage.local`).

## Tests

From the repo root (Node 22 needs the glob form; a bare directory argument is not accepted):

```
node --test 'tools/mida-browser-extension/test/*.test.mjs'
```

- `lib.test.mjs`: every hard rule on the pure functions, with hand-made element objects.
- `background.test.mjs`: the service worker against a mocked `chrome.*`
  (stop/start, sender checks, redirect off-host, postback flag, downloads).
- `static.test.mjs`: source guards (manifest permissions, no cookies/password/`.value`,
  no focus/submit/synthetic events in the driver, console only via the status logger,
  overlay present, no bytes returned).

Not covered by automated tests: the real DOM driver (no jsdom in the repo) and
real Chrome behaviour; validate by loading the extension against the portal.
