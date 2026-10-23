using System.Text.RegularExpressions;

namespace LFImovida.Mobile.Core;

public static class PageScript
{
    /// <summary>
    /// The page side of <c>DownloadBridge</c> and of the push sign-in
    /// (<c>PushNotifications</c>), as one line. MAUI's
    /// EvaluateJavaScriptAsync runs a script inside eval('...') and escapes
    /// little more than the quotes, so the source must have no newline, no //
    /// comment and no backslash: /* */ comments, explicit semicolons, [*] not
    /// an escaped star. PageScriptTests holds it to that.
    /// </summary>
    private const string TokenPlaceholder = "__LF_TOKEN__";

    /// <summary>
    /// The script for one app session. The token goes back with every
    /// lfapp://download and lfapp://session signal: a frame of another site
    /// cannot read it, so it cannot fake the signal even where the platform
    /// presents its navigation as the page's own (Android, target=_top).
    /// </summary>
    public static string For(string token)
    {
        if (token.Length != 32 || !token.All(char.IsAsciiHexDigitLower))
            throw new ArgumentException("Token must be 32 lower-case hex digits.", nameof(token));
        return Source.Replace(TokenPlaceholder, token);
    }

    public static string NewToken() =>
        Convert.ToHexStringLower(System.Security.Cryptography.RandomNumberGenerator.GetBytes(16));

    internal static readonly string Source = Regex.Replace("""
        (function () {
          if (window.__lfApp) { return; }
          var store = {}, seq = 0, blobs = new Map(), MAX = 52428800, TOKEN = '__LF_TOKEN__';

          /* Keep a reference to each blob: apps revoke the URL right after the click. */
          var createUrl = URL.createObjectURL;
          URL.createObjectURL = function (obj) {
            var url = createUrl.apply(URL, arguments);
            if (obj instanceof Blob) {
              blobs.set(url, obj);
              if (blobs.size > 20) { blobs.delete(blobs.keys().next().value); }
            }
            return url;
          };

          function stash(blob, name) {
            if (blob.size > MAX) { alert('O ficheiro é demasiado grande para abrir na app.'); return; }
            var reader = new FileReader();
            reader.onload = function () {
              var s = String(reader.result), id = String(++seq);
              store[id] = { data: s.slice(s.indexOf(',') + 1), type: blob.type || '', name: name || '' };
              window.location.href = 'lfapp://download/' + id + '?t=' + TOKEN;
            };
            reader.readAsDataURL(blob);
          }

          function nameFrom(disposition) {
            var m = /filename[*]=UTF-8''([^;]+)/i.exec(disposition || '');
            if (m) { try { return decodeURIComponent(m[1]); } catch (e) { } }
            m = /filename="?([^";]+)"?/i.exec(disposition || '');
            return m ? m[1] : '';
          }

          function lastSegment(url) {
            try { return decodeURIComponent(new URL(url).pathname.split('/').pop()); } catch (e) { return ''; }
          }

          /* htmlInApp: a page (not a file) behind the link opens in the app instead. */
          function fetchUrl(url, name, htmlInApp) {
            var known = blobs.get(url);
            if (known) { stash(known, name); return; }
            fetch(url, { credentials: 'same-origin' }).then(function (r) {
              if (!r.ok) { throw new Error('HTTP ' + r.status); }
              var type = r.headers.get('Content-Type') || '';
              if (htmlInApp && type.indexOf('text/html') === 0) { window.location.assign(url); return; }
              var n = name || nameFrom(r.headers.get('Content-Disposition')) || lastSegment(url);
              return r.blob().then(function (b) { stash(b, n); });
            }).catch(function () { alert('Não foi possível descarregar o ficheiro.'); });
          }

          function parse(href) {
            try { return new URL(href, window.location.href); } catch (e) { return null; }
          }

          /* What the app takes over: blob: links, and same-origin links that
             download or open a new window. Other sites keep their normal path
             (the app opens them in the browser). */
          function kind(a) {
            var u = a && a.href ? parse(a.href) : null;
            if (!u) { return null; }
            if (u.protocol === 'blob:') { return 'file'; }
            if (u.origin !== window.location.origin) { return null; }
            if (a.hasAttribute('download')) { return 'file'; }
            if ((a.getAttribute('target') || '').toLowerCase() === '_blank') { return 'window'; }
            return null;
          }

          function take(a, k) { fetchUrl(a.href, a.getAttribute('download') || '', k === 'window'); }

          var click = HTMLAnchorElement.prototype.click;
          HTMLAnchorElement.prototype.click = function () {
            var k = kind(this);
            if (k) { take(this, k); return; }
            return click.apply(this, arguments);
          };

          var dispatch = EventTarget.prototype.dispatchEvent;
          HTMLAnchorElement.prototype.dispatchEvent = function (ev) {
            var k = ev && ev.type === 'click' ? kind(this) : null;
            if (k) { take(this, k); return false; }
            return dispatch.apply(this, arguments);
          };

          /* Bubble phase: the app's own handlers run first and may cancel. */
          document.addEventListener('click', function (ev) {
            if (ev.defaultPrevented || !ev.target || !ev.target.closest) { return; }
            var a = ev.target.closest('a[href]');
            var k = kind(a);
            if (k) { ev.preventDefault(); take(a, k); }
          });

          var open = window.open;
          window.open = function (url) {
            var u = url ? parse(String(url)) : null;
            if (u && u.protocol === 'blob:') { fetchUrl(u.href, '', false); return null; }
            if (u && u.origin === window.location.origin) { fetchUrl(u.href, '', true); return null; }
            return open.apply(window, arguments);
          };

          /* Who is signed in, for push notifications: the authUserId shared
             prop, never the auth prop (some pages replace it). '' = this page
             does not say (no shared props, e.g. the 404), '-' = guest. The
             first page is in data-page; Inertia visits announce the next ones
             (navigate, and success for a visit to the same URL). A change
             signals the app, which then reads user(). */
          function userFrom(props) {
            if (!props || typeof props !== 'object' || !('authUserId' in props)) { return null; }
            return props.authUserId == null ? '-' : String(props.authUserId);
          }

          function firstUser() {
            var u = userFrom(window.page && window.page.props);
            if (u !== null) { return u; }
            try { u = userFrom(JSON.parse(document.getElementById('app').getAttribute('data-page')).props); } catch (e) { u = null; }
            return u === null ? '' : u;
          }

          var user = firstUser();

          function seeUser(ev) {
            var u = userFrom(ev && ev.detail && ev.detail.page && ev.detail.page.props);
            if (u === null || u === user) { return; }
            user = u;
            window.location.href = 'lfapp://session?t=' + TOKEN;
          }

          document.addEventListener('inertia:navigate', seeUser);
          document.addEventListener('inertia:success', seeUser);

          window.__lfApp = {
            fetchUrl: fetchUrl,
            user: function () { return user; },
            meta: function (id) {
              var e = store[id];
              return e ? encodeURIComponent(e.type) + '|' + e.data.length + '|' + encodeURIComponent(e.name) : '';
            },
            chunk: function (id, from, len) { var e = store[id]; return e ? e.data.substr(from, len) : ''; },
            drop: function (id) { delete store[id]; }
          };
        })();
        """, @"\s*\n\s*", " ");
}
