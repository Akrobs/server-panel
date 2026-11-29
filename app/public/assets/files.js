/* Файловый менеджер: загрузка файлов, диалог с одним полем, действия над отмеченным */
(function () {
  'use strict';
  var box = document.querySelector('.fm');
  if (!box) return;
  var form = document.getElementById('fm-form');
  var opIn = document.getElementById('fm-op'), targetIn = document.getElementById('fm-target'), valueIn = document.getElementById('fm-value');
  var dlg = document.getElementById('fm-dlg'), dlgInput = document.getElementById('fm-dlg-input');
  var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';

  function submit(op, target, value) {
    opIn.value = op; targetIn.value = target || ''; valueIn.value = value || '';
    form.submit();
  }

  /* Кнопки действий */
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-fm]');
    if (!b) return;
    var op = b.dataset.fm, target = b.dataset.target || '';
    if (b.dataset.confirm) {
      if (window.confirm(b.dataset.confirm)) submit(op, target, '');
      return;
    }
    if (op === 'pack') { submit(op, '', ''); return; }
    document.getElementById('fm-dlg-title').textContent = b.dataset.title || '';
    document.getElementById('fm-dlg-label').textContent = b.dataset.label || '';
    dlgInput.value = b.dataset.value || '';
    dlg.returnValue = '';
    dlg.onclose = function () {
      if (dlg.returnValue === 'ok' && dlgInput.value.trim() !== '') submit(op, target, dlgInput.value.trim());
    };
    dlg.showModal();
    dlgInput.focus();
    var dot = dlgInput.value.lastIndexOf('.');
    dlgInput.setSelectionRange(0, op === 'rename' && dot > 0 ? dot : dlgInput.value.length);
  });

  /* Отметки */
  var bulk = document.getElementById('fm-bulk'), all = document.getElementById('fm-all');
  function boxes() { return Array.prototype.slice.call(form.querySelectorAll('input[name="sel[]"]')); }
  function refresh() {
    if (!bulk) return;
    var n = boxes().filter(function (c) { return c.checked; }).length;
    bulk.hidden = n === 0;
    document.getElementById('fm-count').textContent = 'Отмечено: ' + n;
  }
  form.addEventListener('change', function (ev) {
    if (ev.target === all) boxes().forEach(function (c) { c.checked = all.checked; });
    refresh();
  });

  /* Загрузка: по одному файлу, тело запроса — сам файл */
  var input = document.getElementById('fm-file'), progress = document.getElementById('fm-progress');
  function upload(files) {
    files = Array.prototype.slice.call(files || []);
    if (!files.length || !input) return;
    var i = 0, failed = [];
    progress.hidden = false;
    (function next() {
      if (i >= files.length) {
        if (failed.length) { progress.className = 'fm-progress alert'; progress.textContent = 'Не загружено: ' + failed.join('; '); return; }
        location.replace(location.pathname + location.search);
        return;
      }
      var f = files[i++];
      progress.textContent = 'Загружается ' + i + ' из ' + files.length + ': ' + f.name;
      if (f.size > 30 * 1024 * 1024) { failed.push(f.name + ' — больше 30 МБ, загрузите по FTP'); next(); return; }
      fetch(box.dataset.upload + '&name=' + encodeURIComponent(f.name), { method: 'POST', headers: { 'X-CSRF': csrf, 'Content-Type': 'application/octet-stream' }, body: f })
        .then(function (r) { return r.json(); })
        .then(function (j) { if (!j.ok) failed.push(f.name + ' — ' + (j.error || 'ошибка')); next(); })
        .catch(function () { failed.push(f.name + ' — нет связи с панелью'); next(); });
    })();
  }
  if (input) {
    input.addEventListener('change', function () { upload(input.files); });
    ['dragenter', 'dragover'].forEach(function (t) { box.addEventListener(t, function (ev) { ev.preventDefault(); box.classList.add('drop'); }); });
    ['dragleave', 'drop'].forEach(function (t) { box.addEventListener(t, function (ev) { ev.preventDefault(); box.classList.remove('drop'); }); });
    box.addEventListener('drop', function (ev) { upload(ev.dataTransfer && ev.dataTransfer.files); });
  }
})();
