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

  document.getElementById('reset').addEventListener('click', function () {
    chrome.storage.local.set({ builtInHosts: L.DEFAULT_HOSTS.slice() }).then(function () {
      show(L.DEFAULT_HOSTS);
      status.textContent = 'Reposto.';
    });
  });
})();
