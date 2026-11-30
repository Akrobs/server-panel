// Раздел «Инструменты»: запуск проверок и показ результатов.
// Сами проверки выполняет сервер (?p=tool); здесь только интерфейс. Генераторы работают целиком в браузере.
(function () {
  'use strict';
  var meta = document.querySelector('meta[name=csrf]');
  var csrf = meta ? meta.content : '';
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var regions = window.Intl && Intl.DisplayNames ? new Intl.DisplayNames(['ru'], { type: 'region' }) : null;

  // Флаг и название страны по двухбуквенному коду
  function flag(cc) {
    if (!/^[A-Z]{2}$/.test(cc || '')) return '';
    return String.fromCodePoint(0x1F1E6 + cc.charCodeAt(0) - 65, 0x1F1E6 + cc.charCodeAt(1) - 65);
  }
  function country(cc) {
    try { return regions && /^[A-Z]{2}$/.test(cc || '') ? regions.of(cc) : (cc || ''); } catch (e) { return cc || ''; }
  }
  // Число «набегает» до значения: так результат читается как измерение, а не как надпись
  function countUp(node, to, digits, ms) {
    var from = parseFloat(node.dataset.v || '0') || 0, start = null;
    node.dataset.v = to;
    if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) { node.textContent = to.toFixed(digits); return; }
    function step(ts) {
      start = start || ts;
      var k = Math.min(1, (ts - start) / (ms || 900)), e = 1 - Math.pow(1 - k, 3);
      node.textContent = (from + (to - from) * e).toFixed(digits);
      if (k < 1) requestAnimationFrame(step);
    }
    requestAnimationFrame(step);
  }
  function post(tool, params) {
    var body = new FormData();
    body.append('t', tool);
    Object.keys(params || {}).forEach(function (k) { body.append(k, params[k]); });
    return fetch('?p=tool', { method: 'POST', headers: { 'X-CSRF': csrf }, body: body })
      .then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, error: 'Панель не ответила. Проверьте соединение и повторите.' }; });
  }
  function out(tool) { return $('[data-out="' + tool + '"]'); }
  function busy(tool, text) {
    out(tool).innerHTML = '<div class="tl-wait"><span class="tl-radar"></span><p>' + esc(text) + '</p></div>';
  }
  function fail(tool, text) {
    out(tool).innerHTML = '<p class="alert tl-pop">' + esc(text) + '</p>';
  }
  // Элементы появляются по очереди: задержка задаётся номером
  function stagger(html, i, cls) { return '<div class="tl-pop ' + (cls || '') + '" style="animation-delay:' + (i * 70) + 'ms">' + html + '</div>'; }
  function copyBtn(text) { return '<button type="button" class="btn small tl-copy" data-copy-text="' + esc(text) + '">Скопировать</button>'; }
  var badge = function (cls, text) { return '<span class="badge ' + cls + '">' + esc(text) + '</span>'; };

  /* ---------- Переключение инструментов ---------- */

  function open(id, focus) {
    if (!$('[data-stage="' + id + '"]')) id = 'ip';
    $$('[data-stage]').forEach(function (s) { s.hidden = s.dataset.stage !== id; });
    $$('[data-open]').forEach(function (b) { b.classList.toggle('on', b.dataset.open === id); b.setAttribute('aria-selected', b.dataset.open === id); });
    if (history.replaceState) history.replaceState(null, '', '#' + id);
    var input = $('[data-stage="' + id + '"] input[name=q]');
    if (focus && input) input.focus();
    if (id === 'speed') speedHistory();
    if (id === 'gen') genAll();
  }
  $$('[data-open]').forEach(function (b) { b.addEventListener('click', function () { open(b.dataset.open, true); $('[data-stage="' + b.dataset.open + '"]').scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }); });
  document.addEventListener('click', function (e) {
    var chip = e.target.closest('[data-fill]');
    if (chip) {
      var form = chip.closest('.tl-stage').querySelector('form');
      form.q.value = chip.dataset.fill;
      form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true }));
    }
    var c = e.target.closest('[data-copy-text]');
    if (c) copy(c.dataset.copyText, c);
  });
  function copy(text, btn) {
    var done = function () { var old = btn.textContent; btn.textContent = 'Скопировано'; btn.classList.add('ok'); setTimeout(function () { btn.textContent = old; btn.classList.remove('ok'); }, 1400); };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done); return; }
    var ta = document.createElement('textarea'); // панель по http без домена: буфер обмена доступен только так
    ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); done(); } catch (err) { /* не получилось: текст остаётся на экране */ }
    document.body.removeChild(ta);
  }

  /* ---------- Формы: общий запуск ---------- */

  var WAIT = { ip: 'Спрашиваю, чей это адрес…', trace: 'Прокладываю путь, это до полуминуты…', http: 'Открываю сайт и засекаю время…', mail: 'Читаю почтовые записи домена…', dns: 'Опрашиваю серверы имён…' };
  var RENDER = {};
  $$('.tl-form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var tool = form.dataset.tool, btn = form.querySelector('button[type=submit]');
      var params = { q: form.q.value };
      if (form.type) params.type = form.type.value;
      btn.disabled = true;
      busy(tool, WAIT[tool]);
      post(tool, params).then(function (r) {
        btn.disabled = false;
        if (!r.ok) return fail(tool, r.error);
        RENDER[tool](r.data, out(tool));
      });
    });
  });

  /* ---------- IP и домен ---------- */

  RENDER.ip = function (d, box) {
    var w = d.who, bl = Object.keys(d.bl || {});
    var listed = bl.filter(function (k) { return d.bl[k] === 'listed'; });
    var rows = [];
    if (!d.is_ip && d.a.length) rows.push(['Адреса IPv4', d.a.map(esc).join(', ')]);
    if (!d.is_ip && d.aaaa.length) rows.push(['Адреса IPv6', d.aaaa.map(esc).join(', ')]);
    rows.push(['Обратная запись', d.ptr ? esc(d.ptr) : '<span class="muted">нет</span>']);
    if (w) {
      rows.push(['Сеть', esc(w.prefix) + ' · AS' + esc(w.asn)]);
      if (w.allocated) rows.push(['Выделена', esc(w.allocated) + (w.registry ? ' · реестр ' + esc(w.registry.toUpperCase()) : '')]);
    }
    if (d.ns && d.ns.length) rows.push(['Серверы имён', d.ns.map(esc).join(', ')]);
    var h = '<div class="tl-hero tl-pop"><div class="tl-flag">' + (w ? flag(w.cc) : '') + '</div><div><div class="tl-big mono">' + esc(d.ip) + '</div>'
      + '<p>' + (w ? '<b>' + esc(w.name || 'сеть AS' + w.asn) + '</b> · ' + esc(country(w.cc)) : (d.public ? 'Владельца сети определить не удалось' : 'Это адрес локальной сети: в интернете его нет')) + '</p></div>' + copyBtn(d.ip) + '</div>';
    h += '<dl class="tl-rows">' + rows.map(function (r, i) { return stagger('<dt>' + r[0] + '</dt><dd>' + r[1] + '</dd>', i + 1, 'tl-row'); }).join('') + '</dl>';
    if (bl.length) {
      h += '<h3 class="tl-sub">Чёрные списки почты ' + (listed.length ? badge('bad', 'в списках: ' + listed.length) : badge('ok', 'чисто')) + '</h3><div class="tl-pills">'
        + bl.map(function (k, i) { var st = d.bl[k]; return stagger('<span class="tl-led ' + (st === 'listed' ? 'bad' : st === 'clean' ? 'ok' : 'none') + '"></span>' + esc(k) + (st === 'unknown' ? ' <small class="muted">нет ответа</small>' : ''), i + 4, 'tl-pill'); }).join('') + '</div>'
        + (listed.length ? '<p class="muted">Письма с этого адреса многие почтовые службы отклоняют. На сайте каждого списка есть форма для исключения.</p>' : '');
    }
    box.innerHTML = h;
  };

  /* ---------- DNS по миру ---------- */

  RENDER.dns = function (d, box) {
    var answered = d.rows.filter(function (r) { return r.answers.length; }).length;
    var h = '<p class="tl-verdict tl-pop">' + (answered === 0 ? badge('bad', 'Записи нет') + ' Ни один сервер не знает запись ' + esc(d.type) + ' для ' + esc(d.query) + '.'
      : d.variants > 1 ? badge('warn', 'Ответы расходятся') + ' Вариантов ответа: ' + d.variants + '. Так бывает, пока новая запись расходится по миру: обычно до нескольких часов.'
      : badge('ok', 'Везде одинаково') + ' Ответили серверов: ' + answered + ' из ' + d.rows.length + '.') + '</p><div class="tl-dns">';
    d.rows.forEach(function (r, i) {
      var st = !r.answers.length ? 'none' : (r.key === d.main ? 'ok' : 'warn');
      h += stagger('<div class="tl-dns-top"><span class="tl-led ' + st + '"></span><b>' + esc(r.name) + '</b><small class="muted">' + esc(r.where) + '</small></div><div class="mono tl-dns-ans">'
        + (r.answers.length ? r.answers.map(esc).join('<br>') : '<span class="muted">нет ответа</span>') + '</div>', i, 'tl-dns-card ' + st);
    });
    box.innerHTML = h + '</div>';
  };

  /* ---------- Почта домена ---------- */

  function ring(score) {
    var cls = score >= 80 ? 'ok' : score >= 50 ? 'warn' : 'bad';
    return '<div class="tl-ring ' + cls + '"><svg viewBox="0 0 120 120" aria-hidden="true"><circle class="track" cx="60" cy="60" r="50"/><circle class="fill" cx="60" cy="60" r="50" pathLength="100" style="--v:' + score + '"/></svg><b data-ring>0</b></div>';
  }
  RENDER.mail = function (d, box) {
    var word = d.score >= 80 ? 'Почта настроена хорошо' : d.score >= 50 ? 'Есть что улучшить' : 'Письма рискуют попадать в спам';
    var names = { ok: 'В порядке', warn: 'Улучшить', bad: 'Исправить', none: 'Не определено' };
    var h = '<div class="tl-hero tl-pop">' + ring(d.score) + '<div><div class="tl-big">' + esc(word) + '</div><p class="muted">' + esc(d.query) + ' · оценка из 100</p></div></div><ul class="tl-checks">';
    d.checks.forEach(function (c, i) {
      h += '<li class="tl-pop" style="animation-delay:' + (150 + i * 90) + 'ms"><div class="tl-check-top">' + badge(c[1], names[c[1]]) + '<b>' + esc(c[0]) + '</b></div><p class="mono tl-seen">' + esc(c[2]) + '</p>'
        + (c[3] ? '<p class="muted">' + esc(c[3]) + '</p>' : '') + (c[4] ? '<div class="tl-rec"><code>' + esc(c[4]) + '</code>' + copyBtn(c[4]) + '</div>' : '') + '</li>';
    });
    box.innerHTML = h + '</ul>';
    countUp($('[data-ring]', box), d.score, 0, 1100);
  };

  /* ---------- Проверка сайта ---------- */

  RENDER.http = function (d, box) {
    var f = d.final, h = '<div class="tl-chain tl-pop">';
    d.hops.forEach(function (hop, i) {
      var cls = hop.code === 0 ? 'bad' : hop.code < 300 ? 'ok' : hop.code < 400 ? 'info' : 'bad';
      h += (i ? '<span class="tl-arrow">→</span>' : '') + '<span class="tl-hop">' + badge(cls, hop.code || 'нет ответа') + '<span class="mono">' + esc(hop.url.replace(/^(https?:\/\/[^/]+).*$/, '$1')) + '</span><small class="muted">' + (hop.code ? hop.ms + ' мс' : '') + '</small></span>';
    });
    h += '</div>';
    if (!f || !f.code) {
      box.innerHTML = h + '<p class="alert tl-pop">' + esc(d.loop ? 'Переадресации не заканчиваются: сайт отправляет по кругу.' : (d.hops[d.hops.length - 1].error || 'Сайт не ответил.')) + '</p>';
      return;
    }
    var t = f.timing, parts = [['dns', 'DNS', t.dns], ['connect', 'Соединение', t.connect], ['tls', 'Шифрование', t.tls], ['wait', 'Ожидание ответа', t.wait], ['download', 'Загрузка', t.download]].filter(function (p) { return p[2] > 0; });
    var total = Math.max(1, t.total);
    h += '<div class="tl-hero tl-pop"><div class="tl-total"><b data-total>0</b><small>мс</small></div><div><div class="tl-big">' + esc(total < 400 ? 'Сайт отвечает быстро' : total < 1500 ? 'Отвечает, но не мгновенно' : 'Сайт отвечает медленно') + '</div>'
      + '<p class="muted">' + esc(f.host) + ' · ' + esc(f.ip) + (f.server ? ' · ' + esc(f.server) : '') + (f.http_version ? ' · HTTP/' + esc(f.http_version) : '') + (f.encoding ? ' · сжатие ' + esc(f.encoding) : ' · без сжатия') + '</p></div></div>';
    h += '<div class="tl-water">' + parts.map(function (p) { return '<i class="w-' + p[0] + '" style="--w:' + Math.max(2, p[2] / total * 100) + '%"></i>'; }).join('') + '</div><div class="tl-legend">'
      + parts.map(function (p) { return '<span><i class="w-' + p[0] + '"></i>' + p[1] + ' <b>' + p[2] + ' мс</b></span>'; }).join('') + '</div>';
    if (f.https) {
      var c = f.cert || {};
      h += '<h3 class="tl-sub">Сертификат</h3>' + (c.until ? '<p>' + badge(c.days < 0 ? 'bad' : c.days < 14 ? 'warn' : 'ok', c.days < 0 ? 'Истёк' : 'Действует ещё ' + c.days + ' дн.') + ' до ' + esc(c.until) + ' · выдан ' + esc(c.issuer) + ' · имён: ' + c.names
        + (c.match ? '' : ' ' + badge('bad', 'Не подходит этому домену')) + '</p>' : '<p class="muted">Сертификат прочитать не удалось.</p>');
    } else {
      h += '<p>' + badge('warn', 'Без шифрования') + ' Сайт открывается по HTTP: браузеры помечают такие сайты как небезопасные.</p>';
    }
    var okCount = f.security.filter(function (s) { return s[2]; }).length;
    h += '<h3 class="tl-sub">Заголовки защиты ' + badge(okCount >= 4 ? 'ok' : okCount >= 2 ? 'warn' : 'bad', okCount + ' из ' + f.security.length) + '</h3><div class="tl-pills">'
      + f.security.map(function (s, i) { return stagger('<span class="tl-led ' + (s[2] ? 'ok' : 'none') + '"></span>' + esc(s[0]) + ' <small class="muted mono">' + esc(s[1]) + '</small>', i + 2, 'tl-pill'); }).join('') + '</div>';
    box.innerHTML = h;
    countUp($('[data-total]', box), total, 0, 900);
  };

  /* ---------- Путь до адреса ---------- */

  RENDER.trace = function (d, box) {
    var max = Math.max.apply(null, d.hops.map(function (x) { return x.ms || 0; }).concat([1]));
    var last = d.hops[d.hops.length - 1];
    var h = '<p class="tl-verdict tl-pop">' + (d.reached ? badge('ok', 'Адрес достигнут') + ' Узлов по пути: ' + d.hops.length + ', задержка у цели ' + (last.ms == null ? '—' : last.ms + ' мс') + '.'
      : badge('warn', 'Цель не ответила') + ' Путь виден до узла ' + last.n + '. Многие серверы не отвечают на такие запросы, хотя сайт работает.') + '</p><ol class="tl-path">';
    var prev = 0;
    d.hops.forEach(function (x, i) {
      var jump = x.ms != null && x.ms - prev > 40 && i > 0;
      if (x.ms != null) prev = x.ms;
      h += '<li class="tl-pop' + (x.ip ? '' : ' silent') + (jump ? ' jump' : '') + '" style="animation-delay:' + (i * 110) + 'ms"><span class="tl-node">' + x.n + '</span><div class="tl-hop-main">'
        + (x.ip ? '<b class="mono">' + esc(x.ip) + '</b> ' + (x.local ? '<small class="muted">локальная сеть</small>' : '<span class="tl-cc">' + flag(x.cc) + '</span> <small class="muted">' + esc(x.net || (x.cc ? country(x.cc) : '')) + (x.asn ? ' · AS' + esc(x.asn) : '') + '</small>')
          + (x.ptr ? '<small class="muted mono tl-ptr">' + esc(x.ptr) + '</small>' : '') : '<span class="muted">не ответил</span>')
        + '</div><div class="tl-ms">' + (x.ms == null ? '' : '<i style="--w:' + Math.max(3, x.ms / max * 100) + '%"></i><b>' + x.ms + ' мс</b>') + '</div></li>';
    });
    box.innerHTML = h + '</ol><p class="muted">Оранжевым отмечен участок, где задержка выросла больше чем на 40 мс: обычно это переход между странами или перегруженный узел.</p>';
  };

  /* ---------- Вид снаружи ---------- */

  var outsideGo = $('[data-outside-go]');
  if (outsideGo) outsideGo.addEventListener('click', function () {
    outsideGo.disabled = true;
    busy('outside', 'dewiar.pro стучится в порты сервера…');
    post('outside').then(function (r) {
      outsideGo.disabled = false;
      if (!r.ok) return fail('outside', r.error);
      var d = r.data, bad = d.rows.filter(function (x) { return x.state === 'bad'; }), openN = d.rows.filter(function (x) { return x.open; }).length;
      var h = '<div class="tl-hero tl-pop"><div class="tl-shield ' + (bad.length ? 'bad' : 'ok') + '">' + (bad.length ? '!' : '✓') + '</div><div><div class="tl-big">' + (bad.length ? 'Наружу открыто лишнее' : 'Лишнего снаружи не видно') + '</div>'
        + '<p class="muted">Проверен адрес <span class="mono">' + esc(d.ip) + '</span> · открыто портов: ' + openN + ' из ' + d.rows.length + '</p></div></div>'
        + (d.via_proxy ? '<p class="alert">Панель связалась с dewiar.pro через прокси, поэтому проверен адрес прокси, а не сервера. Результат к вашему серверу не относится.</p>' : '') + '<div class="tl-ports">';
      d.rows.forEach(function (x, i) {
        h += stagger('<span class="tl-led big ' + (x.open ? x.state : 'off') + '"></span><b>' + x.port + '</b><small>' + esc(x.label) + '</small><em>' + (x.open ? 'открыт' : 'закрыт') + '</em>', i, 'tl-port ' + (x.open ? x.state : 'off'));
      });
      h += '</div>';
      var notes = d.rows.filter(function (x) { return x.note; });
      if (notes.length) h += '<ul class="tl-checks">' + notes.map(function (x, i) { return '<li class="tl-pop" style="animation-delay:' + (900 + i * 90) + 'ms"><div class="tl-check-top">' + badge(x.state, x.state === 'bad' ? 'Закрыть' : 'Обратить внимание') + '<b>' + x.port + ' · ' + esc(x.label) + '</b></div><p class="muted">' + esc(x.note) + '</p></li>'; }).join('') + '</ul>';
      out('outside').innerHTML = h;
    });
  });

  /* ---------- Скорость канала ---------- */

  var dial = $('[data-dial]'), num = $('[data-speed-num]'), label = $('[data-speed-label]'), go = $('[data-speed-go]');
  function setDial(mbit, mode) {
    // Шкала нелинейная: 10, 100 и 1000 Мбит/с занимают по трети дуги, иначе медленные каналы не видны
    var v = Math.min(100, Math.max(0, Math.log10(Math.max(1, mbit)) / 3.3 * 100));
    dial.style.setProperty('--v', v);
    dial.dataset.mode = mode || '';
  }
  function kpi(name, value, unit) { var n = $('[data-kpi="' + name + '"]'); n.innerHTML = value == null ? '<span class="muted">нет ответа</span>' : '<span>' + value + '</span> <small>' + unit + '</small>'; n.classList.add('tl-pop'); }
  function speedHistory(list) {
    var draw = function (h) {
      if (!h || !h.length) { out('speed').innerHTML = ''; return; }
      var max = Math.max.apply(null, h.map(function (x) { return x.down || 0; }).concat([1]));
      out('speed').innerHTML = '<h3 class="tl-sub">История замеров</h3><div class="tl-hist">' + h.slice(0, 12).reverse().map(function (x) {
        var dt = new Date(x.t * 1000);
        return '<div title="' + esc(dt.toLocaleString('ru')) + '"><i style="--h:' + Math.max(4, (x.down || 0) / max * 100) + '%"></i><b>' + (x.down == null ? '—' : Math.round(x.down)) + '</b><small>' + ('0' + dt.getDate()).slice(-2) + '.' + ('0' + (dt.getMonth() + 1)).slice(-2) + '</small></div>';
      }).join('') + '</div><p class="muted">Скачивание, Мбит/с. Последние замеры справа.</p>';
    };
    if (list) return draw(list);
    post('speed', { phase: 'history' }).then(function (r) { if (r.ok) draw(r.data.history); });
  }
  function phase(text, mode) { label.textContent = text; dial.dataset.mode = mode; }
  var pointsBox = $('[data-speed-points]');
  // Строка о точке замера: что она ответила. По ней видно, сеть виновата или сама точка.
  function pointLine(name, what, state) {
    if (!pointsBox) return;
    var li = document.createElement('li');
    li.className = 'tl-pop';
    li.innerHTML = '<span class="tl-led ' + state + '"></span><b>' + esc(name) + '</b> <span class="muted">' + esc(what) + '</span>';
    pointsBox.appendChild(li);
  }
  // Пробуем точки по очереди, пока одна не даст результат
  function measure(kind, list, i) {
    if (i >= list.length) return Promise.resolve(null);
    return post('speed', { phase: kind, point: list[i].id }).then(function (r) {
      var d = r.ok ? r.data : { mbit: null, name: list[i].name, reason: r.error };
      var title = kind === 'down' ? 'скачивание' : 'отдача';
      if (d.mbit != null) { pointLine(d.name, title + ' ' + d.mbit + ' Мбит/с, передано ' + d.mb + ' МБ', 'ok'); return d.mbit; }
      pointLine(d.name, title + ': ' + d.reason, 'bad');
      if (i + 1 < list.length) phase('Точка «' + list[i].name + '» не ответила, пробую следующую…', 'spin');
      return measure(kind, list, i + 1);
    });
  }
  if (go) go.addEventListener('click', function () {
    go.disabled = true;
    ['down', 'up', 'ms'].forEach(function (k) { $('[data-kpi="' + k + '"]').textContent = '—'; });
    if (pointsBox) pointsBox.innerHTML = '';
    var res = { down: null, up: null, ms: null }, pts = [];
    num.dataset.v = 0; num.textContent = '0'; setDial(0, 'spin'); phase('Измеряю задержку…', 'spin');
    post('speed', { phase: 'ping' }).then(function (r) {
      pts = r.ok ? r.data.points : [];
      var best = pts.filter(function (p) { return p.ms != null; }).sort(function (a, b) { return a.ms - b.ms; })[0];
      res.ms = best ? best.ms : null;
      kpi('ms', res.ms, 'мс');
      label.dataset.where = r.ok && r.data.ip ? flag(r.data.cc) + ' ' + r.data.ip + (r.data.node ? ' · узел ' + r.data.node : '') : '';
      phase('Скачивание…', 'spin');
      return measure('down', pts, 0);
    }).then(function (v) {
      res.down = v;
      kpi('down', res.down, 'Мбит/с');
      if (res.down != null) { setDial(res.down, 'down'); countUp(num, res.down, 1, 1200); }
      return new Promise(function (ok) { setTimeout(ok, 1300); });
    }).then(function () {
      phase('Отдача…', 'spin');
      return measure('up', pts.filter(function (p) { return p.up; }), 0);
    }).then(function (v) {
      res.up = v;
      kpi('up', res.up, 'Мбит/с');
      if (res.up != null) { setDial(res.up, 'up'); countUp(num, res.up, 1, 1200); }
      return new Promise(function (ok) { setTimeout(ok, 1500); });
    }).then(function () {
      if (res.down != null) { setDial(res.down, 'done'); countUp(num, res.down, 1, 700); }
      else setDial(0, '');
      phase(res.down == null ? 'Точки замера не дали результата. Причина по каждой точке указана ниже: это не обязательно значит, что у сервера нет интернета.'
        : 'Готово' + (label.dataset.where ? ' · ' + label.dataset.where : ''), res.down == null ? '' : 'done');
      go.disabled = false; go.textContent = 'Измерить ещё раз';
      if (res.down == null && res.up == null) return;
      var p = { phase: 'save' };
      ['down', 'up', 'ms'].forEach(function (k) { if (res[k] != null) p[k] = res[k]; });
      post('speed', p).then(function (r) { if (r.ok) speedHistory(r.data.history); });
    });
  });
  // Точки замера: показать и, если разрешено, заменить
  var edit = $('[data-points-edit]'), ptext = $('[data-points-text]'), psave = $('[data-points-save]'), pmsg = $('[data-points-msg]');
  if (edit) edit.addEventListener('toggle', function () {
    if (edit.open && !ptext.dataset.loaded) post('speed', { phase: 'points' }).then(function (r) { if (r.ok) { ptext.value = r.data.text; ptext.dataset.loaded = 1; } });
  });
  if (psave) psave.addEventListener('click', function () {
    psave.disabled = true;
    post('speed', { phase: 'points-save', text: ptext.value }).then(function (r) {
      psave.disabled = false;
      pmsg.textContent = r.ok ? (r.data.own ? 'Сохранено. Замер пойдёт по вашим точкам.' : 'Возвращены точки по умолчанию.') : r.error;
      if (r.ok) ptext.value = r.data.text;
    });
  });

  /* ---------- Генераторы: всё в браузере ---------- */

  function rnd(n) { var a = new Uint8Array(n); (window.crypto || window.msCrypto).getRandomValues(a); return a; }
  function password() {
    var len = +$('[data-gen="len"]').value, sym = $('[data-gen="sym"]').checked;
    var abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789' + (sym ? '!@#$%^&*-_=+?' : ''), res = '';
    while (res.length < len) { // отбрасываем лишние значения, чтобы все знаки выпадали одинаково часто
      var bytes = rnd(len * 2);
      for (var i = 0; i < bytes.length && res.length < len; i++) if (bytes[i] < 256 - 256 % abc.length) res += abc[bytes[i] % abc.length];
    }
    return res;
  }
  function token() {
    var kind = $('[data-gen="kind"]').value, b = rnd(32), hex = Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    if (kind === 'b64') return btoa(String.fromCharCode.apply(null, b));
    if (kind === 'uuid') { var u = rnd(16); u[6] = u[6] & 0x0f | 0x40; u[8] = u[8] & 0x3f | 0x80; var h = Array.prototype.map.call(u, function (x) { return ('0' + x.toString(16)).slice(-2); }).join(''); return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20); }
    return hex;
  }
  function show(name, value) { var o = $('[data-gen-out="' + name + '"]'); o.textContent = value; o.classList.remove('tl-flash'); void o.offsetWidth; o.classList.add('tl-flash'); }
  function genAll() { if (!$('[data-gen-out="pass"]')) return; show('pass', password()); show('token', token()); show('cron', $('[data-gen="cron"]').value + '  /usr/bin/php /путь/к/файлу.php >/dev/null 2>&1'); }
  $$('[data-gen-new]').forEach(function (b) { b.addEventListener('click', function () { show(b.dataset.genNew, b.dataset.genNew === 'pass' ? password() : token()); }); });
  $$('[data-gen]').forEach(function (i) { i.addEventListener('input', function () { if (i.dataset.gen === 'len') $('[data-gen-len]').textContent = i.value; genAll(); }); });
  $$('[data-copy]').forEach(function (b) { b.addEventListener('click', function () { copy($('[data-gen-out="' + b.dataset.copy + '"]').textContent, b); }); });

  open((location.hash || '#ip').slice(1), false);
})();
