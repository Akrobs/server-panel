/*
 * «Экран» — живая картина запросов к сайтам. Опрашивает раздел ?p=screen (журналы разбирает помощник на сервере,
 * наружу ничего не уходит) и рисует карту стран, пульс по минутам, ленту событий и таблицу источников.
 * Элементы карты обновляются по ключу, а не перерисовываются: анимации не дёргаются при каждом опросе.
 * Фильтр, сортировка и поиск работают в браузере по последним полученным данным.
 */
(function () {
  'use strict';
  var root = document.getElementById('screen');
  if (!root) { return; }

  var NS = 'http://www.w3.org/2000/svg';
  var GEO = read('scr-geo', {});
  var CFG = read('scr-cfg', { poll: 5000 });
  var csrfMeta = document.querySelector('meta[name=csrf]');
  var CSRF = csrfMeta ? csrfMeta.content : '';
  // Цвет строки и ярлыка: красный — похоже на атаку, жёлтый — частые запросы (стоит посмотреть), остальное спокойное
  var LABEL_TONE = { flood: 'bad', brute: 'bad', scan: 'bad', heavy: 'warn', bot: 'ok', trust: 'trust', local: 'ok', ok: 'ok' };

  var last = null;            // последний разбор от сервера
  var lastOk = 0;             // когда сервер ответил в последний раз
  var view = 'bad';           // какие источники в таблице: подозрительные или все
  var busy = {};              // адреса, по которым идёт блокировка
  var site = '';              // выбранный сайт: пусто — все сайты
  var openIp = '';            // источник, у которого раскрыты подробности
  var details = {};           // подробности по источникам: { адрес: { t: когда получены, d: данные } }
  var confirming = '';        // адрес, для которого ждём подтверждения блокировки
  var confirmNet = false;     // подтверждаем блокировку всей подсети, а не одного адреса
  var feedSeen = null;        // ключи уже показанных событий ленты
  var kpiNow = {};            // текущие значения показателей (для плавного счёта)
  var dotNodes = {}, arcNodes = {};

  var $ = function (id) { return document.getElementById(id); };
  var elRows = $('scr-rows'), elEmpty = $('scr-empty'), elLoading = $('scr-loading');
  var elDots = $('scr-dots'), elArcs = $('scr-arcs'), elHome = $('scr-home'), elLabels = $('scr-labels');
  var elWrap = $('scr-map-wrap'), elTip = $('scr-tip');
  var qEl = $('scr-q'), typeEl = $('scr-type'), sortEl = $('scr-sort');

  function read(id, dflt) {
    var n = document.getElementById(id);
    if (!n) { return dflt; }
    try { return JSON.parse(n.textContent); } catch (e) { return dflt; }
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }
  function fmt(n) { return (Number(n) || 0).toLocaleString('ru-RU'); }
  function num(n) { n = Number(n) || 0; return n >= 10 ? fmt(Math.round(n)) : String(Math.round(n * 10) / 10).replace('.', ','); }
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function clock(sec) { var d = new Date(sec * 1000); return two(d.getHours()) + ':' + two(d.getMinutes()) + ':' + two(d.getSeconds()); }
  function ago(sec) {
    var d = Math.max(0, Math.floor(Date.now() / 1000) - sec);
    if (d < 60) { return d + ' с'; }
    if (d < 3600) { return Math.floor(d / 60) + ' мин'; }
    return Math.floor(d / 3600) + ' ч';
  }
  function plural(n, a, b, c) {
    var m = n % 100, k = n % 10;
    return m > 10 && m < 20 ? c : (k === 1 ? a : (k >= 2 && k <= 4 ? b : c));
  }
  function svg(tag, attrs) {
    var n = document.createElementNS(NS, tag);
    for (var k in attrs) { n.setAttribute(k, attrs[k]); }
    return n;
  }

  /* ---------- Опрос ---------- */

  // Один опрос за раз: новый не начинается, пока не ответил предыдущий, а зависший обрывается через 20 секунд.
  // Иначе при медленном сервере запросы копятся и занимают все рабочие процессы панели.
  var inFlight = false;
  function poll() {
    if (inFlight) { return; }
    inFlight = true;
    var asked = site;
    var ctl = window.AbortController ? new AbortController() : null;
    var timer = setTimeout(function () { if (ctl) { ctl.abort(); } }, 20000);
    fetch('?p=screen' + (site ? '&site=' + encodeURIComponent(site) : ''), { cache: 'no-store', signal: ctl ? ctl.signal : undefined })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (asked !== site) { return; } // пока шёл ответ, выбрали другой сайт: этот ответ уже не нужен
        if (d && d.busy) { return; }    // сервер ещё занят прошлым разбором: остаёмся на том, что есть
        if (d && d.error) { fail(d.error, d.detail); return; }
        elLoading.hidden = true;
        last = d;
        lastOk = Date.now();
        render();
      })
      .catch(function () { fail('Нет связи с сервером. Повторю через несколько секунд.'); })
      .then(function () {
        clearTimeout(timer);
        inFlight = false;
        if (asked !== site) { poll(); } // сайт сменили во время запроса — сразу спрашиваем заново
      });
  }
  // Сервер не отдал данные: говорим об этом в шапке и в таблице, а не висим на «Собираю данные».
  function fail(msg, detail) {
    if (last) { return; } // данные уже были: остаёмся на них, признак «Нет связи» зажжётся сам
    var lv = $('scr-level');
    lv.dataset.l = 'wait';
    lv.textContent = 'Нет данных';
    $('scr-live').classList.add('off');
    $('scr-live').lastChild.textContent = 'Нет связи';
    elLoading.hidden = false;
    elLoading.innerHTML = '<strong>' + esc(msg) + '</strong>' + (detail ? '<small>' + esc(detail) + '</small>' : '');
  }

  function render() {
    var t = last.totals || {};
    var rows = last.rows || [];
    kpi('scr-hits', t.hits);
    kpi('scr-ips', t.ips);
    kpi('scr-att', t.bad);
    kpi('scr-probe', t.probe);
    kpi('scr-blocked', t.blocked);
    $('scr-cdn').hidden = !last.cdn_hint;
    drawBlind();
    level(t, rows);
    drawSites();
    drawMap();
    drawPulse();
    drawFeed();
    drawTable();
  }

  // Показатель плавно «досчитывает» до нового значения.
  function kpi(id, value) {
    var el = $(id), to = Number(value) || 0, from = kpiNow[id];
    el.parentNode.classList.toggle('zero', to === 0); // ноль не красим тревожным цветом
    if (from === undefined || from === to) { el.textContent = fmt(to); kpiNow[id] = to; return; }
    var start = performance.now();
    kpiNow[id] = to;
    (function step(now) {
      var k = Math.min(1, (now - start) / 600);
      el.textContent = fmt(Math.round(from + (to - from) * (1 - Math.pow(1 - k, 3))));
      if (k < 1 && kpiNow[id] === to) { requestAnimationFrame(step); }
    })(start);
  }

  // Уровень: «атака» — есть шквал или пять и больше источников с признаками взлома; частые запросы сами по себе — только «внимание»
  function level(t, rows) {
    var flood = rows.some(function (r) { return r.label === 'flood' && !r.blocked; });
    var l = !t.bad ? 'ok' : (flood || t.attack >= 5 ? 'bad' : 'warn');
    var el = $('scr-level');
    el.dataset.l = l;
    el.textContent = l === 'ok' ? 'Спокойно' : (l === 'warn' ? 'Повышенное внимание' : 'Идёт атака');
    root.dataset.l = l;
  }

  /* ---------- Карта ---------- */

  function drawMap() {
    var off = !last.geo_ready;
    $('scr-map-off').hidden = !off;
    if (off) { elDots.textContent = elArcs.textContent = elHome.textContent = elLabels.textContent = ''; dotNodes = {}; arcNodes = {}; $('scr-map-empty').hidden = true; return; }

    var list = (last.countries || []).filter(function (c) { return GEO[c.cc]; });
    list.forEach(function (c) { c.tone = c.top === 2 ? 'bad' : (c.top === 1 ? 'warn' : 'ok'); });
    var max = list.reduce(function (m, c) { return Math.max(m, c.hits); }, 1);
    var home = last.home && GEO[last.home] ? GEO[last.home] : null;
    $('scr-map-empty').hidden = list.length > 0;
    $('scr-home-leg').hidden = !home;

    // точки стран
    var keep = {};
    list.sort(function (a, b) { return b.hits - a.hits; }).forEach(function (c) {
      var g = GEO[c.cc], n = dotNodes[c.cc];
      c.r = 2.4 + Math.sqrt(c.hits / max) * 8.6;
      if (!n) {
        n = dotNodes[c.cc] = svg('g', { 'class': 'c', transform: 'translate(' + g[0] + ' ' + g[1] + ')' });
        n.appendChild(svg('circle', { 'class': 'halo' }));
        n.appendChild(svg('circle', { 'class': 'halo h2' }));
        n.appendChild(svg('circle', { 'class': 'pt' }));
        elDots.appendChild(n);
      }
      n.setAttribute('class', 'c t-' + c.tone);
      n.childNodes[0].setAttribute('r', (c.r + 3).toFixed(1));
      n.childNodes[1].setAttribute('r', (c.r + 3).toFixed(1));
      n.childNodes[2].setAttribute('r', c.r.toFixed(1));
      n.__d = c;
      keep[c.cc] = 1;
    });
    Object.keys(dotNodes).forEach(function (cc) { if (!keep[cc]) { dotNodes[cc].remove(); delete dotNodes[cc]; } });

    // линии от источников атак к серверу
    var keepArc = {};
    if (home) {
      list.filter(function (c) { return c.tone !== 'ok' && c.cc !== last.home; })
        .sort(function (a, b) { return b.bad - a.bad; }).slice(0, 14).forEach(function (c, i) {
          var g = GEO[c.cc], n = arcNodes[c.cc];
          if (!n) {
            var dx = home[0] - g[0], dy = home[1] - g[1], dist = Math.sqrt(dx * dx + dy * dy);
            var d = 'M' + g[0] + ' ' + g[1] + 'Q' + ((g[0] + home[0]) / 2).toFixed(1) + ' ' + (Math.min(g[1], home[1]) - dist * 0.22 - 8).toFixed(1) + ' ' + home[0] + ' ' + home[1];
            n = arcNodes[c.cc] = svg('g', {});
            n.appendChild(svg('path', { 'class': 'base', d: d }));
            var fly = svg('path', { 'class': 'fly', d: d, pathLength: 100 });
            fly.style.animationDuration = (2.2 + dist / 260).toFixed(2) + 's';
            fly.style.animationDelay = (-(i * 0.47) % 3).toFixed(2) + 's';
            n.appendChild(fly);
            elArcs.appendChild(n);
          }
          n.setAttribute('class', 'arc t-' + c.tone);
          keepArc[c.cc] = 1;
        });
    }
    Object.keys(arcNodes).forEach(function (cc) { if (!keepArc[cc]) { arcNodes[cc].remove(); delete arcNodes[cc]; } });

    // «дом» — страна самого сервера
    if (home && !elHome.firstChild) {
      var h = svg('g', { 'class': 'home', transform: 'translate(' + home[0] + ' ' + home[1] + ')' });
      h.appendChild(svg('circle', { 'class': 'ring', r: 11 }));
      h.appendChild(svg('circle', { 'class': 'ring r2', r: 11 }));
      h.appendChild(svg('path', { 'class': 'core', d: 'M0 -6L6 0L0 6L-6 0Z' }));
      elHome.appendChild(h);
    } else if (!home) { elHome.textContent = ''; }

    // подписи у самых активных источников атак; соседние подписи не накладываем друг на друга
    var placed = [], html = '';
    list.filter(function (c) { return c.tone !== 'ok'; }).sort(function (a, b) { return b.bad - a.bad; }).slice(0, 6).forEach(function (c) {
      var g = GEO[c.cc];
      // подпись ставим справа от точки; если там стоит точка соседней страны или край карты — слева
      var crowded = list.some(function (o) { var p = GEO[o.cc]; return o !== c && Math.abs(p[1] - g[1]) < 12 && p[0] - g[0] > 0 && p[0] - g[0] < 95; });
      var left = g[0] > 860 || crowded, x = left ? g[0] - c.r - 5 : g[0] + c.r + 5, y = g[1] + 3;
      if (placed.some(function (p) { return Math.abs(p[1] - y) < 14 && Math.abs(p[0] - x) < 120; })) { return; }
      placed.push([x, y]);
      html += '<text class="lb t-' + c.tone + '" x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '"' + (left ? ' text-anchor="end"' : '') + '>' + esc(g[2]) + ' <tspan>' + fmt(c.bad) + '</tspan></text>';
    });
    elLabels.innerHTML = html;
  }

  // Подсказка над точкой страны.
  $('scr-map').addEventListener('pointermove', function (ev) {
    var g = ev.target.closest ? ev.target.closest('g.c') : null;
    if (!g || !g.__d) { elTip.hidden = true; return; }
    var c = g.__d, box = elWrap.getBoundingClientRect();
    elTip.innerHTML = '<b>' + esc(GEO[c.cc][2]) + '</b>' + fmt(c.hits) + ' ' + plural(c.hits, 'запрос', 'запроса', 'запросов')
      + ' · ' + c.ips + ' ' + plural(c.ips, 'адрес', 'адреса', 'адресов')
      + (c.bad ? '<i class="t-' + c.tone + '">' + fmt(c.bad) + (c.tone === 'bad' ? ' — похоже на атаку' : ' — от частых источников') + '</i>' : '<i>ничего подозрительного</i>');
    elTip.hidden = false;
    var x = ev.clientX - box.left + 14, y = ev.clientY - box.top + 14;
    elTip.style.left = Math.min(x, box.width - elTip.offsetWidth - 8) + 'px';
    elTip.style.top = Math.min(y, box.height - elTip.offsetHeight - 8) + 'px';
  });
  $('scr-map').addEventListener('pointerleave', function () { elTip.hidden = true; });

  /* ---------- Пульс по минутам ---------- */

  function smooth(pts) {
    var d = 'M' + pts[0][0].toFixed(1) + ' ' + pts[0][1].toFixed(1);
    for (var i = 1; i < pts.length; i++) {
      var mx = (pts[i - 1][0] + pts[i][0]) / 2;
      d += 'C' + mx.toFixed(1) + ' ' + pts[i - 1][1].toFixed(1) + ' ' + mx.toFixed(1) + ' ' + pts[i][1].toFixed(1) + ' ' + pts[i][0].toFixed(1) + ' ' + pts[i][1].toFixed(1);
    }
    return d;
  }

  function drawPulse() {
    var el = $('scr-pulse'), s = last.series || [];
    if (s.length < 2) { return; }
    var W = Math.max(200, el.clientWidth || 300), H = 84, top = 16, bot = 6;
    el.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
    var max = s.reduce(function (m, p) { return Math.max(m, p[0]); }, 1);
    var step = W / (s.length - 1);
    var Y = function (v) { return top + (H - top - bot) * (1 - v / max); };
    var all = s.map(function (p, i) { return [i * step, Y(p[0])]; });
    var bad = s.map(function (p, i) { return [i * step, Y(p[1])]; });
    var anyBad = s.some(function (p) { return p[1] > 0; });
    var area = function (pts) { return smooth(pts) + 'L' + W + ' ' + H + 'L0 ' + H + 'Z'; };
    var e = all[all.length - 1];
    var html = '<defs><linearGradient id="scr-g1" x1="0" y1="0" x2="0" y2="1"><stop class="g-a0" offset="0"/><stop class="g-a1" offset="1"/></linearGradient>'
      + '<linearGradient id="scr-g2" x1="0" y1="0" x2="0" y2="1"><stop class="g-b0" offset="0"/><stop class="g-b1" offset="1"/></linearGradient></defs>'
      + '<path class="grid" d="M0 ' + Y(max).toFixed(1) + 'H' + W + 'M0 ' + Y(max / 2).toFixed(1) + 'H' + W + '"/>'
      + '<text x="2" y="' + (Y(max) - 3).toFixed(1) + '">' + fmt(max) + ' в минуту</text>'
      + '<path fill="url(#scr-g1)" d="' + area(all) + '"/><path class="l-all" d="' + smooth(all) + '"/>'
      + (anyBad ? '<path fill="url(#scr-g2)" d="' + area(bad) + '"/><path class="l-bad" d="' + smooth(bad) + '"/>' : '') // проб нет — красную линию по нулю не рисуем
      + '<circle class="now-halo" cx="' + (e[0] - 3).toFixed(1) + '" cy="' + e[1].toFixed(1) + '" r="7"/><circle class="now" cx="' + (e[0] - 3).toFixed(1) + '" cy="' + e[1].toFixed(1) + '" r="3"/>';
    s.forEach(function (p, i) {
      html += '<rect class="hit" data-i="' + i + '" x="' + (i * step - step / 2).toFixed(1) + '" y="0" width="' + step.toFixed(1) + '" height="' + H + '"/>';
    });
    el.innerHTML = html;
    rate(-1);
  }
  function rate(i) {
    var s = last.series || [], el = $('scr-rate');
    if (i < 0) {
      var prev = s.length > 1 ? s[s.length - 2][0] : 0;
      el.textContent = '≈ ' + fmt(Math.max(prev, s.length ? s[s.length - 1][0] : 0)) + ' в минуту';
      return;
    }
    var d = new Date((Math.floor(last.now / 60) - (s.length - 1 - i)) * 60000);
    el.textContent = two(d.getHours()) + ':' + two(d.getMinutes()) + ' — ' + fmt(s[i][0]) + ' ' + plural(s[i][0], 'запрос', 'запроса', 'запросов') + ', проб: ' + fmt(s[i][1]);
  }
  $('scr-pulse').addEventListener('pointermove', function (ev) {
    if (last && ev.target.dataset && ev.target.dataset.i !== undefined) { rate(Number(ev.target.dataset.i)); }
  });
  $('scr-pulse').addEventListener('pointerleave', function () { if (last) { rate(-1); } });

  /* ---------- Лента событий ---------- */

  function drawFeed() {
    var f = (last.feed || []).slice().reverse().slice(0, 10);
    var first = feedSeen === null, seen = {};
    $('scr-feed-empty').hidden = f.length > 0;
    $('scr-feed').innerHTML = f.map(function (x, i) {
      var key = x.t + '|' + x.ip + '|' + x.url + '|' + x.st;
      var fresh = !first && !feedSeen[key];
      seen[key] = 1;
      return '<li class="' + (x.k === 'a' ? 'k-a' : 'k-p') + (fresh ? ' new' : '') + '">'
        + '<time>' + clock(x.t) + '</time><span class="cc">' + esc(x.cc || '··') + '</span>'
        + '<span class="rq"><b>' + esc(x.m) + '</b> ' + esc(x.url) + (x.site ? ' <em>' + esc(x.site) + '</em>' : '') + '</span>'
        + '<span class="ip">' + esc(x.ip) + '</span><span class="st s' + String(x.st).charAt(0) + '">' + x.st + '</span></li>';
    }).join('');
    feedSeen = seen;
  }

  /* ---------- Таблица ---------- */

  function drawTable() {
    var rows = last.rows || [];
    var q = qEl.value.trim().toLowerCase(), type = typeEl.value, sort = sortEl.value;
    var badN = (last.totals || {}).bad || 0;
    $('scr-n-bad').textContent = fmt(badN);
    $('scr-n-all').textContent = fmt((last.totals || {}).ips || 0);
    $('scr-n-blk').textContent = fmt((last.blocks || []).length);
    if (view === 'blocks') { drawBlocks(); return; }

    var list = rows.filter(function (r) {
      if (view === 'bad' && !r.rank) { return false; }
      if (type && r.label !== type) { return false; }
      if (!q) { return true; }
      var name = r.cc && GEO[r.cc] ? GEO[r.cc][2] : '';
      return (r.ip + ' ' + r.cc + ' ' + name + ' ' + (r.sites || []).join(' ')).toLowerCase().indexOf(q) >= 0;
    });
    list.sort(function (a, b) {
      if (sort === 'hits') { return b.hits - a.hits; }
      if (sort === 'rpm') { return b.rpm - a.rpm; }
      if (sort === 'last') { return b.last - a.last; }
      return b.rank - a.rank || b.score - a.score;
    });
    var maxRpm = list.reduce(function (m, r) { return Math.max(m, r.rpm); }, 1);

    elEmpty.hidden = list.length > 0;
    if (!list.length) {
      elEmpty.innerHTML = q || type ? 'Под эти условия никто не подходит.'
        : (view === 'bad' ? '<b>Подозрительных источников нет.</b> Сайты получают обычный трафик. Все источники — на вкладке «Все».' : 'Пока тихо: запросов за 15 минут не было.');
    }
    elRows.innerHTML = list.map(function (r) { return rowHtml(r, maxRpm) + (r.ip === openIp ? detailHtml(r.ip) : ''); }).join('');
  }

  function rowHtml(r, maxRpm) {
    var tn = LABEL_TONE[r.label] || 'ok';
    var sites = r.sites || [];
    var sitesHtml = sites.length
      ? esc(sites[0]) + (sites.length > 1 ? ' <span class="dim" title="' + esc(sites.join(', ')) + '">+' + (sites.length - 1) + '</span>' : '')
      : '<span class="dim">общий журнал</span>';
    var country = r.cc ? '<span class="cc">' + esc(r.cc) + '</span>' + esc(GEO[r.cc] ? GEO[r.cc][2] : '') : '<span class="dim">—</span>';
    var errs = [];
    if (r.e4) { errs.push(fmt(r.e4) + ' отказов'); }
    if (r.e5) { errs.push(fmt(r.e5) + ' сбоев'); }

    var act;
    if (r.me) {
      act = '<span class="scr-me">это вы</span>';
    } else if (r.label === 'local') {
      act = ''; // свою сеть не блокируют: это сам сервер и его соседи
    } else if (r.label === 'trust') {
      act = '<button type="button" class="scr-btn ghost" data-untrust="' + esc(r.ip) + '">снять отметку</button>';
    } else if (r.blocked) {
      act = '<span class="scr-done">заблокирован</span>'
        + (r.unblock ? '<button type="button" class="scr-btn ghost" data-unblock="' + esc(r.unblock) + '">разблокировать</button>' : '');
    } else if (busy[r.ip]) {
      act = '<span class="dim">блокирую…</span>';
    } else if (confirming === r.ip) {
      // Подтверждение прямо в строке. Если улик нет, говорим об этом: так труднее заблокировать нужного человека по ошибке.
      var ask = (r.rank < 2 ? 'Признаков взлома нет. ' : '') + (confirmNet ? 'Всю подсеть, 254 адреса, на 4 часа?' : 'Заблокировать на 4 часа?');
      act = '<span class="scr-confirm">' + ask + '<button type="button" class="scr-btn" data-yes="' + esc(r.ip) + '">Да</button><button type="button" class="scr-btn ghost" data-no="1">Нет</button></span>';
    } else {
      act = '<button type="button" class="scr-btn' + (r.rank < 2 ? ' soft' : '') + '" data-ip="' + esc(r.ip) + '">Заблокировать</button>'
        + (r.ip.indexOf(':') < 0 ? '<button type="button" class="scr-btn ghost" data-net="' + esc(r.ip) + '" title="Заблокировать всю подсеть /24 — 254 соседних адреса">/24</button>' : '')
        + (r.rank ? '<button type="button" class="scr-btn ghost own" data-trust="' + esc(r.ip) + '" title="Это мой адрес или известная мне служба: не считать подозрительным">свой</button>' : '');
    }

    return '<tr data-row="' + esc(r.ip) + '" title="Щёлкните, чтобы увидеть, что запрашивал этот источник" class="r-' + (tn === 'trust' ? 'ok' : tn) + (r.blocked ? ' is-blocked' : '') + (r.ip === openIp ? ' is-open' : '') + '">'
      + '<td class="mono">' + esc(r.ip) + '</td>'
      + '<td class="ctry">' + country + '</td>'
      + '<td class="sites">' + sitesHtml + '</td>'
      + '<td class="num">' + fmt(r.hits) + '</td>'
      + '<td class="rpm"><span>' + num(r.rpm) + '</span><i><u style="width:' + Math.max(3, Math.round(r.rpm / maxRpm * 100)) + '%"></u></i></td>'
      + '<td><span class="scr-chip c-' + tn + '">' + esc(r.label_text || r.label) + '</span>' + (errs.length ? '<span class="dim errs">' + errs.join(', ') + '</span>' : '') + '</td>'
      + '<td class="num dim">' + ago(r.last) + '</td>'
      + '<td class="scr-act">' + act + '</td></tr>';
  }

  /* ---------- Блокировка ---------- */

  // Блокировка всегда после подтверждения в строке и всегда временная; снять её можно на вкладке «Заблокированные».
  function block(ip, isNet) {
    var target = isNet ? ip.replace(/\.\d+$/, '.0') + '/24' : ip;
    busy[ip] = true;
    confirming = '';
    drawTable();
    fetch('?p=api', { method: 'POST', headers: { 'X-CSRF': CSRF }, body: new URLSearchParams({ action: 'screen_block', arg: target }) })
      .then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, log: 'Нет связи с сервером.' }; })
      .then(function (res) {
        delete busy[ip];
        if (res.ok) {
          var pref = isNet ? ip.replace(/\.\d+$/, '.') : null;
          (last.rows || []).forEach(function (r) { if (r.ip === ip || (pref && r.ip.indexOf(pref) === 0)) { r.blocked = true; r.unblock = target; } });
          poll(); // список блокировок и счётчик возьмём с сервера
        }
        toast(String(res.log || (res.ok ? 'Заблокировано.' : 'Не удалось заблокировать.')).trim(), !res.ok);
        drawTable();
      });
  }

  // Вкладка «Заблокированные»: то, что закрыто с экрана. Каждую блокировку можно снять сразу; иначе она истечёт сама.
  function drawBlocks() {
    var l = (last.blocks || []).slice().sort(function (a, b) { return a.until - b.until; });
    elEmpty.hidden = l.length > 0;
    if (!l.length) { elEmpty.innerHTML = 'С экрана сейчас никто не заблокирован. Блокировки CrowdSec и fail2ban — в разделе «Безопасность».'; }
    elRows.innerHTML = l.map(function (x) {
      var left = Math.max(0, x.until - Math.floor(Date.now() / 1000));
      var txt = left >= 3600 ? Math.floor(left / 3600) + ' ч ' + Math.floor(left % 3600 / 60) + ' мин' : Math.max(1, Math.floor(left / 60)) + ' мин';
      return '<tr class="r-ok"><td class="mono">' + esc(x.target) + '</td>'
        + '<td colspan="4" class="dim">' + (x.target.indexOf('/') > 0 ? 'подсеть' : 'адрес') + ' · ' + (x.via === 'crowdsec' ? 'через CrowdSec' : 'правило файрвола') + ' · с ' + clock(x.at).slice(0, 5) + '</td>'
        + '<td colspan="2">снимется сама через ' + txt + '</td>'
        + '<td class="scr-act"><button type="button" class="scr-btn ghost show" data-unblock="' + esc(x.target) + '">Разблокировать</button></td></tr>';
    }).join('');
  }
  function unblock(target) {
    fetch('?p=api', { method: 'POST', headers: { 'X-CSRF': CSRF }, body: new URLSearchParams({ action: 'screen_unblock', arg: target }) })
      .then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, log: 'Нет связи с сервером.' }; })
      .then(function (res) {
        toast(String(res.log || (res.ok ? 'Разблокировано.' : 'Не получилось.')).trim(), !res.ok);
        poll();
      });
  }

  /* ---------- Выбор сайта ---------- */

  // Список сайтов в шапке: сначала те, к кому идут запросы. Выбор сужает весь экран до одного сайта.
  function drawSites() {
    var sel = $('scr-site'), l = last.sites || [];
    if (document.activeElement === sel) { return; } // список открыт — не перерисовываем под рукой
    var html = '<option value="">ко всем сайтам</option>';
    l.forEach(function (x) {
      html += '<option value="' + esc(x.d) + '"' + (x.d === site ? ' selected' : '') + '>' + esc(x.d) + ' — '
        + (x.log ? 'нет данных' : (x.hits ? fmt(x.hits) + ' ' + plural(x.hits, 'запрос', 'запроса', 'запросов') + (x.bad ? ', подозрительных: ' + x.bad : '') : 'запросов нет')) + '</option>';
    });
    sel.innerHTML = html;
  }
  // Сайты, по которым данных нет. Ноль у такого сайта — не «посетителей нет»: говорим прямо, каких сайтов не видно и почему.
  function drawBlind() {
    var el = $('scr-blind'), l = last.blind || [], by = {}, order = [], all = {};
    if (!l.length) { el.hidden = true; return; }
    l.forEach(function (x) {
      all[x.d] = 1;
      if (!by[x.why]) { by[x.why] = { names: [], code: x.code }; order.push(x.why); }
      by[x.why].names.push(x.d);
    });
    var html = '<b>Нет данных по ' + (l.length === 1 ? 'сайту ' + esc(l[0].d) : l.length + ' ' + plural(l.length, 'сайту', 'сайтам', 'сайтам')) + '</b>'
      + 'Ноль у ' + (l.length === 1 ? 'него' : 'них') + ' — не «посетителей нет». Остальные сайты считаются как обычно.<ul>'
      + order.map(function (why) {
        var n = by[why].names, fix = '';
        if (by[why].code === 'off') { // выключенный журнал включается кнопкой; имя с www включается вместе с основным
          fix = '<span class="scr-blind-fix">' + n.filter(function (d) { return !(d.indexOf('www.') === 0 && all[d.slice(4)]); }).slice(0, 8).map(function (d) {
            return '<button type="button" class="scr-btn-link" data-action="site_log_on" data-arg="' + esc(d) + '" data-title="Включить журнал посещений ' + esc(d) + '"'
              + ' data-text="В настройках nginx этого сайта строка «access_log off» будет заменена на запись в файл журнала. nginx проверит настройки; если проверка не пройдёт, прежний файл вернётся. После этого экран и аналитика начнут показывать запросы к сайту. Журнал занимает место на диске: у посещаемого сайта он растёт быстро.">Включить журнал' + (n.length > 1 ? ': ' + esc(d) : '') + '</button>';
          }).join('') + '</span>';
        }
        return '<li>' + (l.length === 1 ? '' : '<i>' + esc(n.slice(0, 5).join(', ')) + (n.length > 5 ? ' и ещё ' + (n.length - 5) : '') + '</i> — ')
          + esc(l.length === 1 ? why.charAt(0).toUpperCase() + why.slice(1) : why) + '.' + fix + '</li>';
      }).join('') + '</ul>';
    if (el.dataset.h !== html) { el.innerHTML = html; el.dataset.h = html; } // без нужды не перерисовываем: текст можно выделить и скопировать
    el.hidden = false;
  }

  $('scr-site').addEventListener('change', function () {
    site = this.value;
    openIp = '';
    this.blur();
    poll();
  });

  /* ---------- Подробности об источнике ---------- */

  function toggleDetail(ip) {
    openIp = openIp === ip ? '' : ip;
    if (openIp && (!details[ip] || Date.now() - details[ip].t > 20000)) {
      details[ip] = { t: Date.now(), d: null };
      fetch('?p=screen&detail=' + encodeURIComponent(ip), { cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .catch(function () { return { error: 'Нет связи с сервером.' }; })
        .then(function (d) { details[ip] = { t: Date.now(), d: d }; if (last) { drawTable(); } });
    }
    if (last) { drawTable(); }
  }

  // Строка с фактами: сколько, как часто, что именно и чем запрашивал источник и что отвечал сервер.
  function detailHtml(ip) {
    var x = details[ip] && details[ip].d, body;
    if (!x) {
      body = '<span class="dim">Смотрю журналы…</span>';
    } else if (x.error) {
      body = '<span class="dim">' + esc(x.error) + '</span>';
    } else if (!x.hits) {
      body = '<span class="dim">За последний час запросов от этого адреса в журналах нет.</span>';
    } else {
      var c = x.codes || {}, parts = [];
      if (c['2']) { parts.push(fmt(c['2']) + ' успешных'); }
      if (c['3']) { parts.push(fmt(c['3']) + ' перенаправлений'); }
      if (c['4']) { parts.push('<b class="t-warn">' + fmt(c['4']) + ' отказов</b>'); }
      if (c['5']) { parts.push('<b class="t-bad">' + fmt(c['5']) + ' сбоев сервера</b>'); }
      var top = x.requests[0];
      body = '<p><b>' + fmt(x.hits) + ' ' + plural(x.hits, 'запрос', 'запроса', 'запросов') + ' за последний час</b>: с ' + clock(x.first).slice(0, 5) + ' по ' + clock(x.last).slice(0, 5)
        + ', активен ' + Math.max(1, x.minutes) + ' мин, в пике ' + fmt(x.peak) + ' в минуту (в ' + clock(x.peak_at).slice(0, 5) + '). '
        + 'Разных запросов: ' + fmt(x.kinds) + '. Ответы сервера: ' + parts.join(', ') + '.'
        + (top && top.n >= x.hits * 0.8 && x.hits >= 20 ? ' Почти все обращения — к одной странице.' : '') + '</p>'
        + '<div class="scr-dcols"><div><h4>Что запрашивал</h4><ul>' + x.requests.map(function (q) {
          return '<li><span class="n">' + fmt(q.n) + '×</span><code>' + esc(q.what) + '</code><span class="st s' + String(q.st).charAt(0) + '">' + q.st + '</span>' + (q.site ? '<em>' + esc(q.site) + '</em>' : '') + '</li>';
        }).join('') + '</ul></div><div><h4>Какой программой</h4><ul>' + x.ua.map(function (u) {
          return '<li><span class="n">' + fmt(u.n) + '×</span><code>' + esc(u.ua || 'не назвалась') + '</code></li>';
        }).join('') + '</ul></div></div>';
    }
    return '<tr class="scr-detail"><td colspan="8">' + body + '</td></tr>';
  }

  // «Свой адрес»: собственная служба, офис или известный клиент. В тревогу и в число подозрительных не попадает.
  function trust(ip, on) {
    fetch('?p=api', { method: 'POST', headers: { 'X-CSRF': CSRF }, body: new URLSearchParams({ action: on ? 'screen_trust' : 'screen_untrust', arg: ip }) })
      .then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, log: 'Нет связи с сервером.' }; })
      .then(function (res) {
        toast(String(res.log || (res.ok ? 'Готово.' : 'Не получилось.')).trim(), !res.ok);
        if (res.ok) { poll(); }
      });
  }

  function toast(msg, bad) {
    var t = document.createElement('div');
    t.className = 'scr-toast' + (bad ? ' bad' : '');
    t.textContent = msg;
    document.body.appendChild(t);
    requestAnimationFrame(function () { t.classList.add('show'); });
    setTimeout(function () { t.classList.remove('show'); setTimeout(function () { t.remove(); }, 300); }, bad ? 7000 : 4200);
  }

  /* ---------- События ---------- */

  root.addEventListener('click', function (ev) {
    var b = ev.target.closest('button');
    if (!b) {
      var tr = ev.target.closest('tr[data-row]');
      if (tr && !ev.target.closest('a, select, input')) { toggleDetail(tr.dataset.row); }
      return;
    }
    if (b.dataset.view) {
      view = b.dataset.view;
      root.dataset.view = view;
      [].forEach.call(root.querySelectorAll('.scr-seg button'), function (x) { x.classList.toggle('on', x === b); });
    } else if (b.dataset.ip) { confirming = b.dataset.ip; confirmNet = false; }
    else if (b.dataset.net) { confirming = b.dataset.net; confirmNet = true; }
    else if (b.dataset.yes) { block(b.dataset.yes, confirmNet); return; }
    else if (b.dataset.unblock) { unblock(b.dataset.unblock); return; }
    else if (b.dataset.trust) { trust(b.dataset.trust, true); return; }
    else if (b.dataset.untrust) { trust(b.dataset.untrust, false); return; }
    else if (b.dataset.no) { confirming = ''; }
    else { return; }
    if (last) { drawTable(); }
  });
  [qEl, typeEl, sortEl].forEach(function (el) {
    el.addEventListener('input', function () { if (last) { drawTable(); } });
  });
  window.addEventListener('resize', function () { if (last) { drawPulse(); } });

  // Часы и признак связи: если сервер молчит дольше трёх опросов, «В эфире» гаснет.
  setInterval(function () {
    $('scr-clock').textContent = clock(Date.now() / 1000);
    var live = $('scr-live'), stale = lastOk ? Date.now() - lastOk > (CFG.poll || 5000) * 3 + 2000 : live.classList.contains('off');
    live.classList.toggle('off', !!stale);
    live.lastChild.textContent = stale ? 'Нет связи' : 'В эфире';
  }, 1000);

  // Опрос: сразу и затем по таймеру; на скрытой вкладке сервер не дёргаем.
  poll();
  setInterval(function () { if (!document.hidden) { poll(); } }, CFG.poll || 5000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
})();
