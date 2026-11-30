(function () {
  'use strict';
  var meta = document.querySelector('meta[name=csrf]');
  var csrf = meta ? meta.content : '';
  var dlg = document.getElementById('dlg');
  var title = document.getElementById('dlg-title');
  var text = document.getElementById('dlg-text');
  var log = document.getElementById('dlg-log');
  var ok = document.getElementById('dlg-ok');
  var cancel = document.getElementById('dlg-cancel');
  var pending = null;
  var done = false;
  var success = false;

  /* Действия с подтверждением */
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-action]');
    if (!b) return;
    pending = { action: b.dataset.action, arg: b.dataset.arg, next: b.dataset.next || '' };
    done = false;
    success = false;
    title.textContent = b.dataset.title || 'Подтвердите действие';
    text.textContent = b.dataset.text || '';
    log.hidden = true;
    log.textContent = '';
    ok.hidden = false;
    ok.disabled = false;
    ok.textContent = 'Выполнить';
    cancel.disabled = false;
    cancel.textContent = 'Отмена';
    dlg.showModal();
  });

  if (cancel) {
    cancel.addEventListener('click', function () {
      dlg.close();
      if (!done) return;
      // Открываем страницу заново обычным переходом: location.reload() повторно отправил бы только что сохранённую форму.
      if (success && pending.next) location.href = pending.next;
      else location.replace(location.pathname + location.search);
    });
    ok.addEventListener('click', function () {
      if (!pending) return;
      ok.disabled = true;
      cancel.disabled = true;
      ok.textContent = 'Выполняется…';
      var body = new URLSearchParams({ action: pending.action, arg: pending.arg });
      fetch('?p=api', { method: 'POST', headers: { 'X-CSRF': csrf }, body: body })
        .then(function (r) { return r.json(); })
        .catch(function () { return { ok: false, log: 'Нет ответа от панели. Проверьте соединение и повторите.' }; })
        .then(function (res) {
          success = !!res.ok;
          if (res.ok && pending.action === 'panel_update') { // ждём, пока панель перезапустится с новой версией
            var was = document.body.dataset.version, tries = 0;
            text.textContent = 'Обновление идёт. Страница перезагрузится сама, обычно это занимает до минуты.';
            log.hidden = true;
            ok.hidden = true;
            cancel.hidden = true;
            var timer = setInterval(function () {
              tries++;
              fetch('?p=ping', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.version && (j.version !== was || tries > 12)) { clearInterval(timer); location.href = '?p=settings#update'; location.reload(); }
              }).catch(function () {});
              if (tries > 60) { clearInterval(timer); location.reload(); }
            }, 3000);
            return;
          }
          text.textContent = res.ok ? 'Готово.' : 'Не получилось. Подробности ниже.';
          log.textContent = res.log || '';
          log.hidden = !res.log;
          ok.hidden = true;
          cancel.disabled = false;
          cancel.textContent = 'Закрыть';
          done = true;
        });
    });
  }

  /* Кнопка «?» у заголовка: справка по разделу в окне, не уходя со страницы */
  var helpDlg = document.getElementById('help-dlg');
  document.addEventListener('click', function (ev) {
    var hb = ev.target.closest('.help-btn');
    if (!hb || !helpDlg) return;
    var body = document.getElementById('help-body');
    body.innerHTML = '<p class="muted">Загружаю…</p>';
    document.getElementById('help-more').href = '?p=help#' + hb.dataset.help;
    helpDlg.showModal();
    fetch('?p=help&part=' + encodeURIComponent(hb.dataset.help), { cache: 'force-cache' })
      .then(function (r) { return r.text(); })
      .then(function (t) { body.innerHTML = t; body.scrollTop = 0; })
      .catch(function () { body.innerHTML = '<p class="alert">Не удалось загрузить справку. Откройте её целиком: «Настройки» → «Справка».</p>'; });
  });
  if (helpDlg) {
    document.getElementById('help-close').addEventListener('click', function () { helpDlg.close(); });
    helpDlg.addEventListener('click', function (ev) { if (ev.target === helpDlg) helpDlg.close(); });
  }

  /* Формы, которые переспрашивают перед отправкой */
  document.addEventListener('submit', function (ev) {
    var q = ev.target && ev.target.dataset ? ev.target.dataset.confirm : '';
    if (q && !window.confirm(q)) ev.preventDefault();
  });

  /* Ответы разработчика на обращения: проверяем в фоне, страницу это не задерживает */
  var fbNew = document.getElementById('fb-new');
  if (fbNew) {
    var fbSync = document.getElementById('fb-sync'); // открыт список обращений: проверяем сразу и обновляем его
    fetch('?p=fbpoll' + (fbSync ? '&now=1' : ''), { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (j) {
      if (fbSync && j.changed > 0) { location.replace(location.pathname + location.search); return; }
      if (j.unread > 0) { fbNew.hidden = false; fbNew.textContent = 'Сообщение разработчика' + (j.unread > 1 ? ': ' + j.unread : ''); }
    }).catch(function () {});
  }

  /* Быстрый поиск: Ctrl+K или кнопка в меню */
  var sd = document.getElementById('search');
  if (sd) {
    var sIn = document.getElementById('search-input');
    var sList = document.getElementById('search-list');
    var sIdx = [];
    try { sIdx = JSON.parse(document.getElementById('search-index').textContent); } catch (e) {}
    var sSel = 0;
    var render = function () {
      var q = sIn.value.trim().toLowerCase();
      var words = q.split(/\s+/).filter(Boolean);
      var hits = sIdx.filter(function (it) {
        if (!words.length) return !it.d;
        var hay = (it.t + ' ' + it.s + ' ' + (it.k || '')).toLowerCase();
        return words.every(function (w) { return hay.indexOf(w) !== -1; });
      });
      hits.sort(function (a, b) { // совпадение в названии важнее совпадения в ключевых словах
        var at = a.t.toLowerCase().indexOf(q) !== -1 ? 0 : 1, bt = b.t.toLowerCase().indexOf(q) !== -1 ? 0 : 1;
        return at - bt;
      });
      hits = hits.slice(0, 12);
      sList.textContent = '';
      if (sSel >= hits.length) sSel = 0;
      hits.forEach(function (it, i) {
        var li = document.createElement('li');
        var a = document.createElement('a');
        a.href = it.u;
        var b = document.createElement('b');
        b.textContent = it.t;
        var sp = document.createElement('span');
        sp.textContent = it.s;
        a.appendChild(b);
        a.appendChild(sp);
        if (i === sSel) a.className = 'on';
        li.appendChild(a);
        sList.appendChild(li);
      });
      if (!hits.length) {
        var li = document.createElement('li');
        li.className = 'none';
        li.textContent = 'Ничего не найдено. Попробуйте другое слово.';
        sList.appendChild(li);
      }
    };
    var openSearch = function () { sIn.value = ''; sSel = 0; render(); sd.showModal(); sIn.focus(); };
    document.getElementById('search-open').addEventListener('click', openSearch);
    var hs = document.getElementById('home-search');
    if (hs) hs.addEventListener('click', openSearch);
    document.addEventListener('keydown', function (ev) {
      if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') { ev.preventDefault(); if (!sd.open) openSearch(); }
      else if (ev.key === '/' && !sd.open && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName)) { ev.preventDefault(); openSearch(); }
    });
    sIn.addEventListener('input', function () { sSel = 0; render(); });
    sIn.addEventListener('keydown', function (ev) {
      var n = sList.querySelectorAll('a').length;
      if (ev.key === 'ArrowDown') { ev.preventDefault(); sSel = n ? (sSel + 1) % n : 0; render(); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); sSel = n ? (sSel - 1 + n) % n : 0; render(); }
      else if (ev.key === 'Enter') { var a = sList.querySelectorAll('a')[sSel]; if (a) location.href = a.href; }
    });
    sd.addEventListener('click', function (ev) { if (ev.target === sd) sd.close(); });
  }

  /* Готовые варианты, подставляемые в поле ввода */
  document.querySelectorAll('select[data-fill]').forEach(function (sel) {
    sel.addEventListener('change', function () {
      var t = document.getElementById(sel.dataset.fill);
      if (t && sel.value) t.value = sel.value;
    });
  });

  /* Поиск по карточкам */
  var q = document.getElementById('q');
  if (q) {
    q.addEventListener('input', function () {
      var v = q.value.trim().toLowerCase();
      document.querySelectorAll('[data-names]').forEach(function (c) {
        c.hidden = v !== '' && c.dataset.names.indexOf(v) === -1;
      });
    });
  }

  /* Графики: вертикальная направляющая и подсказка со значениями */
  function fmtRate(b) {
    var u = ['Б/с', 'КБ/с', 'МБ/с', 'ГБ/с'], i = 0;
    while (b >= 1024 && i < 3) { b /= 1024; i++; }
    return (i > 0 && b < 10 ? b.toFixed(1) : Math.round(b)).toString().replace('.', ',') + ' ' + u[i];
  }
  function fmt(v, unit) {
    if (unit === 'pct') return Math.round(v) + '%';
    if (unit === 'rate') return fmtRate(v);
    if (unit === 'int') return Math.round(v).toLocaleString('ru-RU');
    return (v < 10 ? v.toFixed(2) : v.toFixed(1)).replace('.', ',');
  }
  function two(n) { return (n < 10 ? '0' : '') + n; }

  document.querySelectorAll('svg.plot').forEach(function (svg) {
    var pts = JSON.parse(svg.dataset.pts);
    var g = JSON.parse(svg.dataset.g);
    var labels = JSON.parse(svg.dataset.labels);
    var unit = svg.dataset.unit;
    var guide = svg.querySelector('.guide');
    var tip = svg.parentNode.querySelector('.tip');

    function hide() {
      guide.setAttribute('visibility', 'hidden');
      tip.hidden = true;
    }
    svg.addEventListener('mousemove', function (ev) {
      var r = svg.getBoundingClientRect();
      var x = (ev.clientX - r.left) / r.width * g.w;
      var t = g.from + (x - g.x0) / (g.x1 - g.x0) * (g.to - g.from);
      var best = null, bd = Infinity;
      for (var i = 0; i < pts.length; i++) {
        var d = Math.abs(pts[i][0] - t);
        if (d < bd) { bd = d; best = pts[i]; }
      }
      if (!best) return hide();
      var gx = g.x0 + (best[0] - g.from) / (g.to - g.from) * (g.x1 - g.x0);
      guide.setAttribute('x1', gx);
      guide.setAttribute('x2', gx);
      guide.setAttribute('visibility', 'visible');
      var dt = new Date(best[0] * 1000);
      var when = (g.long ? two(dt.getDate()) + '.' + two(dt.getMonth() + 1) + ' ' : '') + two(dt.getHours()) + ':' + two(dt.getMinutes());
      var lines = [when];
      for (var k = 1; k < best.length; k++) {
        lines.push((labels.length > 1 ? labels[k - 1] + ': ' : '') + fmt(best[k], unit));
      }
      tip.textContent = lines.join('\n');
      tip.hidden = false;
      var pct = gx / g.w * 100;
      tip.style.left = pct + '%';
      tip.style.transform = pct > 70 ? 'translateX(-105%)' : 'translateX(8px)';
    });
    svg.addEventListener('mouseleave', hide);
  });
})();

// «Что нового»: окно открывается само один раз после обновления; закрытие запоминается для этого пользователя.
(function () {
  var news = document.getElementById('news');
  if (!news || !news.showModal) return;
  var meta = document.querySelector('meta[name=csrf]');
  var close = document.getElementById('news-close');
  if (close) close.addEventListener('click', function () { news.close(); });
  news.addEventListener('close', function () {
    fetch('?p=news', { method: 'POST', headers: { 'X-CSRF': meta ? meta.content : '' } });
    if (news.dataset.manual && window.history && history.replaceState) history.replaceState(null, '', location.pathname + '?p=settings#update');
  });
  news.showModal();
})();
