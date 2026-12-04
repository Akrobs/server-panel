/* Сервер → Мои серверы: раз в 30 секунд подменяем карточки свежей разметкой. Вкладка в фоне не опрашивается. */
(function () {
  var box = document.getElementById('nodes');
  if (!box) { return; }
  function refresh() {
    if (document.hidden) { return; }
    fetch(box.getAttribute('data-url'), { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.ok ? r.text() : ''; })
      .then(function (html) {
        if (html && html.indexOf('<article') === 0) { box.innerHTML = html; }
      })
      .catch(function () {});
  }
  setInterval(refresh, 30000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
})();
