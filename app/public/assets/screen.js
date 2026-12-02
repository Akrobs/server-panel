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
  var LABEL_TONE = { flood: 'bad', brute: 'bad', scan: 'bad', bot: 'warn', ok: 'ok' };

  var last = null;            // последний разбор от сервера
  var lastOk = 0;             // когда сервер ответил в последний раз
  var view = 'bad';           // какие источники в таблице: подозрительные или все
  var busy = {};              // адреса, по которым идёт блокировка
  var confirming = '';        // адрес, для которого спрашиваем про подсеть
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

  function poll() {
    fetch('?p=screen', { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d && d.error) { fail(d.error, d.detail); return; }
        elLoading.hidden = true;
        last = d;
        lastOk = Date.now();
        render();
      })
      .catch(function () { fail('Нет связи с сервером. Повторю через несколько секунд.'); });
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
    level(t.bad || 0, rows);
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

  function level(bad, rows) {
    var flood = rows.some(function (r) { return r.label === 'flood' && !r.blocked; });
    var l = bad === 0 ? 'ok' : (flood || bad >= 5 ? 'bad' : 'warn');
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
    list.forEach(function (c) { c.tone = c.bad > 0 ? (c.top === 'bot' ? 'warn' : 'bad') : 'ok'; });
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
      + (c.bad ? '<i class="t-' + c.tone + '">' + fmt(c.bad) + ' — подозрительные</i>' : '<i>подозрительных нет</i>');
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
    var area = function (pts) { return smooth(pts) + 'L' + W + ' ' + H + 'L0 ' + H + 'Z'; };
    var e = all[all.length - 1];
    var html = '<defs><linearGradient id="scr-g1" x1="0" y1="0" x2="0" y2="1"><stop class="g-a0" offset="0"/><stop class="g-a1" offset="1"/></linearGradient>'
      + '<linearGradient id="scr-g2" x1="0" y1="0" x2="0" y2="1"><stop class="g-b0" offset="0"/><stop class="g-b1" offset="1"/></linearGradient></defs>'
      + '<path class="grid" d="M0 ' + Y(max).toFixed(1) + 'H' + W + 'M0 ' + Y(max / 2).toFixed(1) + 'H' + W + '"/>'
      + '<text x="2" y="' + (Y(max) - 3).toFixed(1) + '">' + fmt(max) + ' в минуту</text>'
      + '<path fill="url(#scr-g1)" d="' + area(all) + '"/><path class="l-all" d="' + smooth(all) + '"/>'
      + '<path fill="url(#scr-g2)" d="' + area(bad) + '"/><path class="l-bad" d="' + smooth(bad) + '"/>'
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

    var list = rows.filter(function (r) {
      if (view === 'bad' && r.label === 'ok') { return false; }
      if (type && r.label !== type) { return false; }
      if (!q) { return true; }
      var name = r.cc && GEO[r.cc] ? GEO[r.cc][2] : '';
      return (r.ip + ' ' + r.cc + ' ' + name + ' ' + (r.sites || []).join(' ')).toLowerCase().indexOf(q) >= 0;
    });
    list.sort(function (a, b) {
      if (sort === 'hits') { return b.hits - a.hits; }
      if (sort === 'rpm') { return b.rpm - a.rpm; }
      if (sort === 'last') { return b.last - a.last; }
      return (b.label !== 'ok') - (a.label !== 'ok') || b.score - a.score;
    });
    var maxRpm = list.reduce(function (m, r) { return Math.max(m, r.rpm); }, 1);

    elEmpty.hidden = list.length > 0;
    if (!list.length) {
      elEmpty.innerHTML = q || type ? 'Под эти условия никто не подходит.'
        : (view === 'bad' ? '<b>Подозрительных источников нет.</b> Сайты получают обычный трафик. Все источники — на вкладке «Все».' : 'Пока тихо: запросов за 15 минут не было.');
    }
    elRows.innerHTML = list.map(function (r) { return rowHtml(r, maxRpm); }).join('');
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
    } else if (r.blocked) {
      act = '<span class="scr-done">заблокирован</span>';
    } else if (busy[r.ip]) {
      act = '<span class="dim">блокирую…</span>';
    } else if (confirming === r.ip) {
      act = '<span class="scr-confirm">Вся подсеть, 254 адреса?<button type="button" class="scr-btn" data-yes="' + esc(r.ip) + '">Да</button><button type="button" class="scr-btn ghost" data-no="1">Нет</button></span>';
    } else {
      act = '<button type="button" class="scr-btn" data-ip="' + esc(r.ip) + '">Заблокировать</button>'
        + (r.ip.indexOf(':') < 0 ? '<button type="button" class="scr-btn ghost" data-net="' + esc(r.ip) + '" title="Заблокировать всю подсеть /24 — 254 соседних адреса">/24</button>' : '');
    }

    return '<tr class="r-' + tn + (r.blocked ? ' is-blocked' : '') + '">'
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

  // Один адрес блокируется сразу; подсеть — после подтверждения прямо в строке.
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
          (last.rows || []).forEach(function (r) { if (r.ip === ip || (pref && r.ip.indexOf(pref) === 0)) { r.blocked = true; } });
          last.totals.blocked = (Number(last.totals.blocked) || 0) + 1;
          kpi('scr-blocked', last.totals.blocked);
        }
        toast(String(res.log || (res.ok ? 'Заблокировано.' : 'Не удалось заблокировать.')).trim(), !res.ok);
        drawTable();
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
    if (!b) { return; }
    if (b.dataset.view) {
      view = b.dataset.view;
      [].forEach.call(root.querySelectorAll('.scr-seg button'), function (x) { x.classList.toggle('on', x === b); });
    } else if (b.dataset.ip) { block(b.dataset.ip, false); return; }
    else if (b.dataset.net) { confirming = b.dataset.net; }
    else if (b.dataset.yes) { block(b.dataset.yes, true); return; }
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
