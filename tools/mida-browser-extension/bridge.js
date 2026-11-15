/*
 * Content script on the platform origins (after lib.js). Relays window
 * messages from the platform page to the service worker and posts each
 * answer back with the id of the request it answers.
 */
(function () {
  'use strict';
  var L = globalThis.MidaLib;
  if (!L || window.top !== window) return;

  window.addEventListener('message', function (event) {
    var req = L.bridgeAccept(event, window);
    if (!req) return;
    var origin = location.origin;
    function reply(response) {
      window.postMessage(L.bridgeReply(req.id, response), origin);
    }
    try {
      chrome.runtime.sendMessage({ kind: 'platform-command', cmd: req }, function (response) {
        if (chrome.runtime.lastError) { reply({ ok: false, error: 'no_run_tab' }); return; }
        reply(response);
      });
    } catch (e) {
      reply({ ok: false, error: 'no_run_tab' }); // extension reloaded: context invalidated
    }
  });
})();
