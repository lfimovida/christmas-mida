'use strict';
(function () {
  var L = globalThis.MidaLib;
  var box = document.getElementById('hosts');
  var status = document.getElementById('status');

  function show(list) { box.value = list.join('\n'); }

  chrome.storage.local.get('builtInHosts').then(function (r) {
    show(Array.isArray(r.builtInHosts) ? L.normalizeHostList(r.builtInHosts) : L.DEFAULT_HOSTS);
  });

  document.getElementById('save').addEventListener('click', function () {
    var list = L.normalizeHostList(box.value.split(/\s+/));
    chrome.storage.local.set({ builtInHosts: list }).then(function () {
      show(list);
      status.textContent = 'Guardado (' + list.length + ').';
    });
  });

  // LF-100716 — «Permitir a web inteira»: off by default; Chrome is asked for
  // https://*/* at the moment it is turned on (a user gesture), and the
  // permission is given back when it is turned off.
  var web = document.getElementById('web');
  var webStatus = document.getElementById('webStatus');
  chrome.storage.local.get('webMode').then(function (r) {
    if (r.webMode !== true) { web.checked = false; return; }
    chrome.permissions.contains({ origins: L.WEB_ORIGINS }).then(function (has) { web.checked = has; });
  });
  web.addEventListener('change', function () {
    if (web.checked) {
      chrome.permissions.request({ origins: L.WEB_ORIGINS }).then(function (granted) {
        web.checked = granted;
        return chrome.storage.local.set({ webMode: granted }).then(function () {
          webStatus.textContent = granted ? 'Ligado.' : 'O Chrome não deu a autorização: fica desligado.';
        });
      }, function () {
        web.checked = false;
        webStatus.textContent = 'O Chrome não deu a autorização: fica desligado.';
      });
    } else {
      chrome.storage.local.set({ webMode: false }).then(function () {
        webStatus.textContent = 'Desligado.';
        return chrome.permissions.remove({ origins: L.WEB_ORIGINS });
      }).catch(function () {});
    }
  });

  document.getElementById('reset').addEventListener('click', function () {
    chrome.storage.local.set({ builtInHosts: L.DEFAULT_HOSTS.slice() }).then(function () {
      show(L.DEFAULT_HOSTS);
      status.textContent = 'Reposto.';
    });
  });
})();
