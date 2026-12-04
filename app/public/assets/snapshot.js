// Dewiar Server Panel — «Слепок сервера»: список слепков, снятие, загрузка частями, план и разворачивание.
// Долгая работа идёт на сервере в фоне; страница опрашивает её состояние и показывает журнал.
(function () {
  var app = document.getElementById('snap-app');
  if (!app) return;
  var meta = document.querySelector('meta[name=csrf]');
  var csrf = meta ? meta.content : '';
  var CHUNK = Math.min(parseInt(app.dataset.max, 10) || 4194304, 8388608);
  var $ = function (id) { return document.getElementById(id); };
  var state = null, chosen = '', timer = 0, lastJob = '';

  function setNames(list) { // какие настройки лежат в слепке, словами
    var a = [];
    if (list.indexOf('alerts.json') >= 0 || list.indexOf('ai.json') >= 0) { a.push('настройки оповещений и ИИ'); }
    if (list.indexOf('checks.json') >= 0) { a.push('свои проверки'); }
    return a.join(', ');
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function plural(n, a, b, c) { var x = n % 100, y = n % 10; return (x > 10 && x < 20) ? c : (y === 1 ? a : (y >= 2 && y <= 4 ? b : c)); }
  function size(b) { return b >= 1073741824 ? (b / 1073741824).toFixed(1).replace('.', ',') + ' ГБ' : Math.max(0.1, b / 1048576).toFixed(1).replace('.', ',') + ' МБ'; }
  function when(t) {
    var d = new Date(t * 1000), p = function (n) { return (n < 10 ? '0' : '') + n; };
    return p(d.getDate()) + '.' + p(d.getMonth() + 1) + '.' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  function post(op, data) {
    var body = new FormData();
    Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
    return fetch('?p=snapshot&op=' + op, { method: 'POST', headers: { 'X-CSRF': csrf }, body: body })
      .then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, log: 'Нет связи с панелью. Проверьте соединение и повторите.' }; });
  }
  function msg(id, text, bad) { var el = $(id); el.textContent = text || ''; el.classList.toggle('bad', !!bad); }

  // ---------- состояние и список ----------
  function load() {
    return fetch('?p=snapshot&op=status', { headers: { 'X-CSRF': csrf } }).then(function (r) { return r.json(); }).then(function (s) {
      if (s.error) { $('snap-list').innerHTML = '<p class="alert">' + esc(s.error) + '</p>'; return; }
      state = s;
      drawHere();
      drawList();
      drawJob();
    }).catch(function () {});
  }
  function drawHere() {
    var h = state.here, n = h.sites.length;
    var t = n ? 'В слепок войдут ' + n + ' ' + plural(n, 'сайт', 'сайта', 'сайтов') + ' (' + esc(h.sites.slice(0, 6).join(', ')) + (n > 6 ? ' и ещё ' + (n - 6) : '') + ')'
      : 'Сайтов, созданных в панели, на этом сервере нет';
    t += h.dbs.length ? ', ' + h.dbs.length + ' ' + plural(h.dbs.length, 'база', 'базы', 'баз') + ' данных' : '';
    t += '. ';
    if (h.skipped.length) {
      t += '<b>Не войдут ' + h.skipped.length + ' ' + plural(h.skipped.length, 'сайт', 'сайта', 'сайтов') + ', созданных не в панели</b>: '
        + esc(h.skipped.slice(0, 5).map(function (x) { return x.domain; }).join(', ')) + (h.skipped.length > 5 ? ' и другие' : '') + '. ';
    }
    if (!h.tools) t += '<b>На сервере нет openssl, tar или gzip: слепок снять нельзя.</b>';
    $('snap-here').innerHTML = t;
    $('snap-make-btn').disabled = !h.tools || busy();
  }
  function busy() { return !!(state && state.job && state.job.state === 'running'); }
  function drawList() {
    var l = state.list, el = $('snap-list');
    if (!l.length) { el.innerHTML = '<p class="muted">Слепков пока нет. Снимите слепок этого сервера или загрузите файл, снятый на другом.</p>'; return; }
    el.innerHTML = l.map(function (x) {
      var c = x.card, what = c
        ? c.sites.length + ' ' + plural(c.sites.length, 'сайт', 'сайта', 'сайтов') + ', ' + c.dbs.length + ' ' + plural(c.dbs.length, 'база', 'базы', 'баз') + (c.host ? ' · сервер ' + esc(c.host) : '')
        : 'загружен с другого сервера: содержимое покажет проверка';
      return '<div class="rm-item' + (x.file === chosen ? ' snap-on' : '') + '"><div class="rm-who"><b>' + esc(x.file) + '</b><span class="muted">' + what + (c && c.auto ? ' · <span class="badge">по расписанию</span>' : '') + '</span></div>'
        + '<div class="rm-meta"><span>' + when(x.time) + '</span><span>' + size(x.bytes) + '</span></div><div class="rm-acts">'
        + '<a class="btn" href="?p=snapshot&amp;op=get&amp;f=' + encodeURIComponent(x.file) + '">Скачать</a>'
        + '<button type="button" class="btn primary" data-deploy="' + esc(x.file) + '">Развернуть</button>'
        + '<button type="button" class="btn danger" data-del="' + esc(x.file) + '">Удалить</button></div></div>';
    }).join('');
  }

  // ---------- ход работы ----------
  function drawJob() {
    var j = state.job, box = $('snap-job');
    if (!j || !j.id) { box.hidden = true; return; }
    var make = j.kind === 'make', run = j.state === 'running';
    box.hidden = false;
    box.className = 'panel snap-job ' + j.state;
    $('snap-job-title').textContent = run ? (make ? 'Снимается слепок…' : 'Слепок разворачивается…')
      : j.state === 'done' ? (make ? 'Слепок снят' : 'Слепок развёрнут') : (make ? 'Слепок не снят' : 'Слепок не развёрнут');
    $('snap-log').textContent = (state.log || '').split('\n').map(function (l) { // время приходит числом: показываем по часам человека
      var m = /^(\d{9,11})\t(.*)$/.exec(l);
      return m ? when(+m[1]).slice(11) + '  ' + m[2] : l;
    }).join('\n');
    var key = j.id + j.state;
    if (key !== lastJob) { lastJob = key; $('snap-report').innerHTML = run ? '' : report(j); }
    clearTimeout(timer);
    if (run) timer = setTimeout(load, 1500);
  }
  function report(j) {
    if (j.state === 'failed') return '<p class="alert">' + esc(j.error || 'Работа не завершена.').replace(/\n/g, '<br>') + '</p>';
    var r = j.report || {};
    if (j.kind === 'make') {
      return '<p class="snap-ok">Файл ' + esc(r.file) + ', ' + size(r.bytes || 0) + ': ' + (r.sites || 0) + ' ' + plural(r.sites || 0, 'сайт', 'сайта', 'сайтов') + ', ' + (r.dbs || 0) + ' '
        + plural(r.dbs || 0, 'база', 'базы', 'баз') + '. ' + (r.auto ? (r.auto.uploaded ? 'Снят по расписанию и выгружен в хранилище.' : r.auto.upload_error ? 'Снят по расписанию. В хранилище не выгружен: ' + esc(r.auto.upload_error) + '.' : 'Снят по расписанию, лежит на этом сервере.')
        : 'Скачайте его из списка ниже и сохраните вместе с паролем.') + '</p>';
    }
    var h = '', okN = (r.sites || []).filter(function (s) { return s.ok; }).length;
    h += '<p class="snap-ok">Сайтов развёрнуто: ' + okN + ' из ' + (r.sites || []).length + '. Баз загружено: ' + (r.dbs || []).filter(function (d) { return d.ok; }).length + ' из ' + (r.dbs || []).length + '.</p>';
    if ((r.sites || []).length) {
      h += '<ul class="snap-rows">' + r.sites.map(function (s) {
        var good = s.ok && (!s.check || s.check.indexOf('не прошёл') !== 0);
        return '<li class="' + (good ? 'ok' : 'bad') + '"><b>' + esc(s.domain) + '</b><span>' + esc(s.ok ? (s.check || 'развёрнут') : 'не развёрнут') + (s.note ? '. ' + esc(s.note) : '') + '</span></li>';
      }).join('') + '</ul>';
    }
    var bad = (r.dbs || []).filter(function (d) { return !d.ok; });
    if (bad.length) h += '<ul class="snap-rows">' + bad.map(function (d) { return '<li class="bad"><b>база ' + esc(d.name) + '</b><span>' + esc(d.note) + '</span></li>'; }).join('') + '</ul>';
    var e = r.extra || {}, also = [];
    if (e.db_users) also.push('пользователей баз: ' + e.db_users);
    if (e.ftp) also.push('FTP-учётных записей: ' + e.ftp);
    if (e.cron) also.push('заданий планировщика: ' + e.cron);
    if (e.panel_users) also.push('пользователей панели: ' + e.panel_users);
    if (setNames(e.settings || [])) also.push(setNames(e.settings || []));
    if (also.length) h += '<p>Также перенесено: ' + esc(also.join(', ')) + '.</p>';
    if ((r.skipped || []).length) h += '<details><summary>Пропущено, потому что уже есть на сервере: ' + r.skipped.length + '</summary><ul>' + r.skipped.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></details>';
    if ((r.notes || []).length) h += '<ul class="snap-notes">' + r.notes.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>';
    return h;
  }

  // ---------- расписание: день недели нужен только для «раз в неделю» ----------
  (function () {
    var every = document.querySelector('#snap-auto select[name=every]'), day = $('snap-auto-day');
    if (!every || !day) return;
    function sync() { day.hidden = every.value !== 'week'; }
    every.addEventListener('change', sync); sync();
  })();

  // ---------- снять слепок ----------
  $('snap-make-btn').addEventListener('click', function () {
    var p = $('snap-pass').value, p2 = $('snap-pass2').value;
    if (p.length < 10) { msg('snap-make-msg', 'Пароль должен быть не короче 10 знаков.', true); return; }
    if (p !== p2) { msg('snap-make-msg', 'Пароли не совпадают.', true); return; }
    msg('snap-make-msg', '');
    this.disabled = true;
    post('make', { pass: p }).then(function (r) {
      if (!r.ok) { msg('snap-make-msg', r.log, true); $('snap-make-btn').disabled = false; return; }
      $('snap-pass').value = $('snap-pass2').value = '';
      load().then(function () { $('snap-job').scrollIntoView({ behavior: 'smooth', block: 'start' }); });
    });
  });

  // ---------- список: развернуть, удалить ----------
  $('snap-list').addEventListener('click', function (ev) {
    var b = ev.target.closest('button');
    if (!b) return;
    if (b.dataset.deploy) { choose(b.dataset.deploy); return; }
    if (b.dataset.del) {
      if (b.dataset.sure !== '1') { // второе нажатие подтверждает: окна с вопросом не всплывают
        b.dataset.sure = '1'; b.textContent = 'Точно удалить?';
        setTimeout(function () { b.dataset.sure = ''; b.textContent = 'Удалить'; }, 4000);
        return;
      }
      post('delete', { file: b.dataset.del }).then(function () { if (chosen === b.dataset.del) { chosen = ''; $('snap-deploy').hidden = true; } load(); });
    }
  });
  function choose(file) {
    chosen = file;
    $('snap-deploy').hidden = false;
    $('snap-deploy-file').textContent = 'Файл: ' + file;
    $('snap-plan').innerHTML = '';
    msg('snap-deploy-msg', '');
    drawList();
    $('snap-deploy').scrollIntoView({ behavior: 'smooth', block: 'start' });
    $('snap-dpass').focus();
  }

  // ---------- загрузка файла частями ----------
  $('snap-file').addEventListener('change', function () {
    var f = this.files[0], input = this;
    if (!f) return;
    var id = '', a = new Uint8Array(8), bar = $('snap-up-bar'), fill = bar.firstElementChild;
    (window.crypto || window.msCrypto).getRandomValues(a);
    for (var i = 0; i < 8; i++) id += (a[i] < 16 ? '0' : '') + a[i].toString(16);
    bar.hidden = false;
    fill.style.width = '0';
    function step(off) {
      if (off >= f.size) {
        post('put-done', { id: id, name: f.name }).then(function (r) {
          bar.hidden = true; input.value = '';
          if (!r.ok) { msg('snap-up-msg', r.log, true); return; }
          msg('snap-up-msg', 'Файл загружен.');
          load().then(function () { choose(r.data.file); });
        });
        return;
      }
      msg('snap-up-msg', 'Загрузка: ' + Math.round(off / f.size * 100) + '% из ' + size(f.size));
      post('put', { id: id, offset: off, chunk: f.slice(off, off + CHUNK) }).then(function (r) {
        if (!r.ok) { bar.hidden = true; input.value = ''; msg('snap-up-msg', r.log || 'Загрузка прервалась.', true); return; }
        fill.style.width = Math.round(Math.min(f.size, off + CHUNK) / f.size * 100) + '%';
        step(off + CHUNK);
      });
    }
    step(0);
  });

  // ---------- проверка и план ----------
  $('snap-inspect-btn').addEventListener('click', function () {
    var p = $('snap-dpass').value, btn = this;
    if (!p) { msg('snap-deploy-msg', 'Введите пароль слепка.', true); return; }
    btn.disabled = true;
    msg('snap-deploy-msg', 'Читаю слепок…');
    post('inspect', { file: chosen, pass: p }).then(function (r) {
      btn.disabled = false;
      if (!r.ok) { msg('snap-deploy-msg', r.log, true); $('snap-plan').innerHTML = ''; return; }
      msg('snap-deploy-msg', '');
      drawPlan(r.data);
    });
  });
  function drawPlan(d) {
    var m = d.manifest, p = d.plan, h = '';
    h += '<p class="muted">Снят ' + when(m.made) + ' на сервере ' + esc(m.host) + (m.os ? ' (' + esc(m.os) + ')' : '') + ', панель ' + esc(m.panel || '?') + '.</p>';
    if (p.blockers.length) h += '<div class="alert"><b>Развернуть пока нельзя</b><ul>' + p.blockers.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></div>';
    var rows = p.sites.map(function (s) { return '<li class="' + (s.do ? 'ok' : 'skip') + '"><b>' + esc(s.domain) + '</b><span>' + (s.do ? 'будет создан' : 'пропуск: ' + esc(s.why)) + '</span></li>'; })
      .concat(p.dbs.map(function (s) { return '<li class="' + (s.do ? 'ok' : 'skip') + '"><b>база ' + esc(s.name) + '</b><span>' + (s.do ? 'будет загружена' : 'пропуск: ' + esc(s.why)) + '</span></li>'; }));
    h += rows.length ? '<ul class="snap-rows">' + rows.join('') + '</ul>' : '<p class="muted">В слепке нет сайтов и баз.</p>';
    var also = [];
    if (m.certs.length) also.push('сертификатов: ' + m.certs.length);
    if (m.ftp) also.push('FTP-учётных записей: ' + m.ftp);
    if (m.cron) also.push('заданий планировщика: ' + m.cron);
    if (m.panel_users) also.push('пользователей панели: ' + m.panel_users);
    if (setNames(m.settings)) also.push(setNames(m.settings));
    if (also.length) h += '<p>Вместе с ними: ' + esc(also.join(', ')) + '. То, что на этом сервере уже есть, останется как есть.</p>';
    if ((m.skipped || []).length) h += '<p class="muted">В слепок не вошли сайты, созданные не в панели: ' + esc(m.skipped.map(function (x) { return x.domain; }).join(', ')) + '.</p>';
    if (p.notes.length) h += '<ul class="snap-notes">' + p.notes.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>';
    var todo = p.counts.sites + p.counts.dbs;
    h += '<div class="inline"><button type="button" class="btn primary" id="snap-apply-btn"' + (p.blockers.length || !todo ? ' disabled' : '') + '>Развернуть: '
      + p.counts.sites + ' ' + plural(p.counts.sites, 'сайт', 'сайта', 'сайтов') + ', ' + p.counts.dbs + ' ' + plural(p.counts.dbs, 'база', 'базы', 'баз') + '</button>'
      + (!todo && !p.blockers.length ? '<span class="snap-msg">Всё из этого слепка на сервере уже есть.</span>' : '') + '</div>';
    $('snap-plan').innerHTML = h;
    var b = $('snap-apply-btn');
    if (b) b.addEventListener('click', function () {
      b.disabled = true;
      post('apply', { file: chosen, pass: $('snap-dpass').value }).then(function (r) {
        if (!r.ok) { msg('snap-deploy-msg', r.log, true); b.disabled = false; return; }
        $('snap-dpass').value = '';
        $('snap-deploy').hidden = true;
        load().then(function () { $('snap-job').scrollIntoView({ behavior: 'smooth', block: 'start' }); });
      });
    });
  }

  load();
})();
