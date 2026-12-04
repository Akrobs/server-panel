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
          var ex = document.getElementById('dlg-explain');
          if (ex) {
            ex.hidden = res.ok || !res.log;
            document.getElementById('dlg-ask').setAttribute('data-ask', 'Действие «' + (title.textContent || pending.action) + '» в панели Dewiar Server Panel не выполнилось. Вот что ответил сервер:\n\n' + String(res.log || '').slice(-1800) + '\n\nОбъясни простыми словами, что это значит и что мне сделать.');
          }
          ok.hidden = true;
          cancel.disabled = false;
          cancel.textContent = 'Закрыть';
          done = true;
        });
    });
  }

  /* «Объяснить с ИИ»: длинный вопрос (вывод действия, строки журнала, лента происшествия) едет к помощнику
     через хранилище вкладки, а не в адресе. Там он подставляется в поле; отправляет его человек сам. */
  document.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-ask]');
    if (!a) { return; }
    try { sessionStorage.setItem('dwr-ask', a.getAttribute('data-ask')); } catch (e) {}
    location.href = '?p=ai&c=new&ask=@';
  });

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

/* ---------- Снимок страницы для сообщения об ошибке ----------
   По нажатию на жучка страница рисуется в картинку прямо в браузере: её копия вместе со стилями вкладывается
   в SVG и переносится на холст. Наружу ничего не уходит, пока человек не отправит обращение сам;
   перед отправкой он видит снимок и может его убрать. Пароли в полях и показанные панелью ключи в копии стираются. */
(function () {
  var KEY = 'dsp-shot';

  function snap() {
    return new Promise(function (done) {
      var timer = setTimeout(function () { done(null); }, 3500);
      function finish(v) { clearTimeout(timer); done(v); }
      try {
        var root = document.documentElement, w = Math.min(root.clientWidth, 1920), h = Math.min(window.innerHeight, 1400);
        var src = document.body.querySelectorAll('*'), copy = document.body.cloneNode(true), dst = copy.querySelectorAll('*'), drop = [];
        if (src.length !== dst.length) return finish(null);
        var twin = new Map();
        for (var i = 0; i < src.length; i++) {
          var o = src[i], c = dst[i], tag = o.tagName;
          twin.set(o, c);
          if (/^(SCRIPT|NOSCRIPT|IFRAME|VIDEO|AUDIO|OBJECT|EMBED)$/.test(tag) || (tag === 'DIALOG' && !o.open)) { drop.push(c); continue; }
          if (tag === 'INPUT') {
            if (o.type === 'password' || o.classList.contains('masked') || o.type === 'hidden' || o.type === 'file') c.setAttribute('value', '');
            else if (o.type === 'checkbox' || o.type === 'radio') { o.checked ? c.setAttribute('checked', '') : c.removeAttribute('checked'); }
            else c.setAttribute('value', o.value);
          } else if (tag === 'TEXTAREA') { c.textContent = o.value; }
          else if (tag === 'OPTION') { o.selected ? c.setAttribute('selected', '') : c.removeAttribute('selected'); }
          else if (tag === 'IMG') { // картинку внутри SVG браузер по адресу не загрузит: вкладываем её целиком
            var data = '';
            try {
              if (o.complete && o.naturalWidth) {
                var cv = document.createElement('canvas');
                cv.width = Math.min(o.naturalWidth, 600); cv.height = Math.round(o.naturalHeight * cv.width / o.naturalWidth);
                cv.getContext('2d').drawImage(o, 0, 0, cv.width, cv.height);
                data = cv.toDataURL('image/jpeg', 0.7);
              }
            } catch (e) { data = ''; }
            c.removeAttribute('srcset'); c.removeAttribute('loading');
            data ? c.setAttribute('src', data) : c.removeAttribute('src');
          } else if (o.classList.contains('secret')) { c.textContent = '••••••••'; }
          if (i < 5000 && tag !== 'OPTION' && getComputedStyle(o).position === 'sticky') {
            // «Липкий» блок в картинке не прилипает: ставим его туда, где он был на экране
            var was = o.style.position, at = o.getBoundingClientRect().top;
            o.style.position = 'static';
            var dy = at - o.getBoundingClientRect().top;
            o.style.position = was;
            c.style.position = 'relative'; c.style.top = dy + 'px'; c.style.bottom = 'auto';
          }
        }
        // В картинке анимации стоят на первом кадре, а он часто прозрачный. Отключаем их,
        // а то, до чего анимация довела блок на экране, переносим в копию готовыми значениями.
        (document.getAnimations ? document.getAnimations() : []).forEach(function (an) {
          var ef = an.effect, el = ef && ef.target, cl = el && twin.get(el);
          if (!cl || ef.pseudoElement || !ef.getKeyframes) return;
          var now = getComputedStyle(el);
          ef.getKeyframes().forEach(function (kf) {
            Object.keys(kf).forEach(function (prop) {
              if (/^(offset|computedOffset|easing|composite)$/.test(prop)) return;
              var name = prop === 'cssFloat' ? 'float' : prop.replace(/[A-Z]/g, function (ch) { return '-' + ch.toLowerCase(); });
              cl.style.setProperty(name, now.getPropertyValue(name));
            });
          });
        });
        drop.forEach(function (n) { if (n.parentNode) n.parentNode.removeChild(n); });
        copy.style.margin = (-window.scrollY) + 'px 0 0 ' + (-window.scrollX) + 'px';
        copy.style.width = root.scrollWidth + 'px';

        var css = '';
        for (var s = 0; s < document.styleSheets.length; s++) {
          try { var rules = document.styleSheets[s].cssRules; for (var r = 0; r < rules.length; r++) css += rules[r].cssText + '\n'; } catch (e) {}
        }
        css += ':root{font-size:' + getComputedStyle(root).fontSize + '} *, *::before, *::after{animation:none !important;transition:none !important}';
        var attrs = '';
        for (var a = 0; a < root.attributes.length; a++) {
          var at2 = root.attributes[a];
          if (/^(class|data-[a-z-]+)$/.test(at2.name)) attrs += ' ' + at2.name + '="' + at2.value.replace(/[&"<>]/g, '') + '"';
        }
        var html = new XMLSerializer().serializeToString(copy)
          .replace(/&#(x[0-9a-f]+|\d+);/gi, function (m, n) { var code = n[0] === 'x' || n[0] === 'X' ? parseInt(n.slice(1), 16) : parseInt(n, 10); return code < 32 && code !== 9 && code !== 10 && code !== 13 ? '' : m; })
          .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F￾￿]/g, '');
        var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '"' + attrs + '><style><![CDATA[' + css.replace(/\]\]>/g, '') + ']]></style>'
          + '<foreignObject x="0" y="0" width="' + w + '" height="' + h + '">' + html + '</foreignObject></svg>';
        if (svg.length > 4000000) return finish(null);

        var img = new Image();
        img.onerror = function () { finish(null); };
        img.onload = function () {
          try {
            var k = Math.min(window.devicePixelRatio || 1, 1.5, 1600 / w), cv = document.createElement('canvas'), ctx;
            cv.width = Math.round(w * k); cv.height = Math.round(h * k);
            ctx = cv.getContext('2d');
            ctx.fillStyle = getComputedStyle(document.body).backgroundColor || '#fff';
            ctx.fillRect(0, 0, cv.width, cv.height);
            ctx.drawImage(img, 0, 0, cv.width, cv.height);
            var out = '', q = [0.82, 0.68, 0.52, 0.38];
            for (var j = 0; j < q.length; j++) { out = cv.toDataURL('image/jpeg', q[j]); if (out.length <= 470000) break; }
            finish(out.length <= 640000 && out.indexOf('data:image/jpeg') === 0 ? out : null);
          } catch (e) { finish(null); } // браузер не разрешил прочитать холст: обращение уйдёт без снимка
        };
        img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
      } catch (e) { finish(null); }
    });
  }

  // Жучок в меню: сначала снимок, потом переход к форме
  document.addEventListener('click', function (ev) {
    var a = ev.target.closest ? ev.target.closest('a[href*="new=bug"][href*="from="]') : null;
    if (!a || ev.defaultPrevented || ev.button || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    ev.preventDefault();
    if (a.dataset.busy) return;
    a.dataset.busy = '1';
    var from = (a.getAttribute('href').match(/[?&]from=([^&]*)/) || [])[1] || '';
    snap().then(function (pic) {
      try { pic ? sessionStorage.setItem(KEY, JSON.stringify({ pic: pic, from: decodeURIComponent(from), t: Date.now() })) : sessionStorage.removeItem(KEY); } catch (e) {}
      location.href = a.href;
    });
  });

  // Форма нового обращения: показываем снимок и кладём его в поле формы
  var box = document.querySelector('[data-fb-shot]');
  if (box) {
    var saved = null;
    try { saved = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (e) {}
    var fromField = box.form ? box.form.querySelector('input[name="from"]') : null;
    if (saved && saved.pic && Date.now() - saved.t < 900000 && fromField && fromField.value !== '' && fromField.value === saved.from) {
      var on = box.querySelector('[data-shot-on]'), pic = box.querySelector('[data-shot-img]'), field = box.querySelector('input[name="shot"]');
      pic.src = saved.pic; field.value = saved.pic; box.hidden = false;
      on.addEventListener('change', function () { field.value = on.checked ? saved.pic : ''; pic.classList.toggle('off', !on.checked); });
      pic.addEventListener('click', function () { pic.classList.toggle('big'); });
    }
  }
  if (document.querySelector('[data-fb-draft]')) { try { sessionStorage.removeItem(KEY); } catch (e) {} } // снимок уже в черновике
})();

/* ---------- Счётчик знаков в полях с пределом длины ----------
   Поле не обрезает ввод само: человек видит, сколько набрано и на сколько больше предела. */
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('textarea[data-max]'), function (ta) {
    var max = parseInt(ta.dataset.max, 10), note = document.createElement('span');
    note.className = 'char-count muted';
    ta.insertAdjacentElement('afterend', note);
    function show() {
      var n = ta.value.replace(/\r\n?/g, '\n').trim().length, over = n > max;
      note.hidden = n < max * 0.8;
      note.classList.toggle('over', over);
      note.textContent = over ? n + ' из ' + max + ' знаков: лишних ' + (n - max) + '. Сократите текст или отправьте продолжение отдельным сообщением.' : n + ' из ' + max + ' знаков';
    }
    ta.addEventListener('input', show);
    show();
  });
})();

/* ---------- Пользователи: сайты показываются только для роли «Владелец сайта»; пароль можно придумать ---------- */
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('form[data-user-form]'), function (form) {
    function sync() {
      var el = form.querySelector('[name="role"]:checked') || form.querySelector('select[name="role"]');
      var site = !!el && el.value === 'site', last = form.querySelector('[data-step-last]');
      Array.prototype.forEach.call(form.querySelectorAll('[data-role-sites]'), function (box) { box.hidden = !site; });
      if (last) last.textContent = site ? '3' : '2';
    }
    form.addEventListener('change', function (ev) { if (ev.target.name === 'role') sync(); });
    sync();
  });
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest ? ev.target.closest('[data-gen-pass]') : null;
    if (!btn) return;
    var input = btn.parentNode.querySelector('input[name="password"]'), abc = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789', out = '';
    var rnd = new Uint32Array(16);
    crypto.getRandomValues(rnd);
    for (var i = 0; i < 16; i++) out += abc[rnd[i] % abc.length] + (i % 4 === 3 && i < 15 ? '-' : '');
    input.type = 'text'; input.value = out; input.focus(); input.select(); // пароль виден: его нужно записать и передать человеку
  });
})();
