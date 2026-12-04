/* Главная → Карта: рисует схему сервера по данным ?p=overview&v=map&op=data, пускает по связям точки-запросы
   и показывает подробности узла. Цвета задаёт style.css через классы; здесь только геометрия и движение. */
(function () {
  var svg = document.getElementById('map');
  if (!svg) { return; }
  var NS = 'http://www.w3.org/2000/svg';
  var info = document.getElementById('map-info'), sum = document.getElementById('map-sum');
  var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var data = null, pos = {}, flows = [], selected = '', raf = 0, last = 0;
  var W = 1180, COLS = [78, 300, 590, 880, 1090], ROW = 52, TOP = 54;
  var tall = false; // узкий экран: слои идут сверху вниз, а не слева направо
  var SIZE = { net: [128, 54], service: [140, 54], site: [236, 40], group: [236, 40], backend: [170, 46], db: [140, 54], check: [190, 44] };

  function el(tag, attrs, text) {
    var e = document.createElementNS(NS, tag);
    for (var k in attrs) { e.setAttribute(k, attrs[k]); }
    if (text != null) { e.textContent = text; }
    return e;
  }
  function cut(s, n) { return s.length > n ? s.slice(0, n - 1) + '…' : s; }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  /* Раскладка: основная полоса по слоям слева направо, ниже полоса своих проверок по глубине зависимости. */
  /* Узкий экран: каждый слой — полоса во всю ширину, узлы в ней в один или два столбца; связи идут сверху вниз. */
  function layoutTall() {
    pos = {};
    var VW = 400, y = 34, marks = [], main = {}, checks = {};
    data.nodes.forEach(function (n) { var g = n.band === 'checks' ? checks : main; (g[n.layer] = g[n.layer] || []).push(n); });
    function band(list, title) {
      marks.push({ y: y, text: title });
      y += 14;
      var per = list.length > 1 ? 2 : 1, w = per === 2 ? 184 : 220;
      list.forEach(function (n, i) {
        var col = i % per, row = Math.floor(i / per);
        pos[n.id] = { x: per === 2 ? (col === 0 ? 8 + w / 2 : VW - 8 - w / 2) : VW / 2, y: y + row * 50 + 22, w: w, h: 40 };
      });
      y += Math.ceil(list.length / per) * 50 + 44;
    }
    Object.keys(main).sort().forEach(function (l) { band(main[l], data.layers[l] || ''); });
    var first = true;
    Object.keys(checks).sort().forEach(function (l) { band(checks[l], first ? 'Свои проверки: сверху то, от чего зависят остальные' : ''); first = false; });
    return { h: y - 20, w: VW, marks: marks };
  }

  function layout() {
    if (tall) { return layoutTall(); }
    pos = {};
    var main = {}, checks = {}, maxMain = 1, maxChecks = 0;
    data.nodes.forEach(function (n) {
      var g = n.band === 'checks' ? checks : main;
      (g[n.layer] = g[n.layer] || []).push(n);
    });
    Object.keys(main).forEach(function (l) { maxMain = Math.max(maxMain, main[l].length); });
    Object.keys(checks).forEach(function (l) { maxChecks = Math.max(maxChecks, checks[l].length); });
    var hMain = maxMain * ROW;
    Object.keys(main).forEach(function (l) {
      var list = main[l], off = TOP + (hMain - list.length * ROW) / 2 + ROW / 2;
      list.forEach(function (n, i) { var s = SIZE[n.kind]; pos[n.id] = { x: COLS[l], y: off + i * ROW, w: s[0], h: s[1] }; });
    });
    var y0 = TOP + hMain + 62, h = TOP + hMain + 14;
    if (maxChecks) {
      var depths = Object.keys(checks).length, step = Math.min(250, (W - 230) / Math.max(1, depths - 1));
      Object.keys(checks).forEach(function (l) {
        var list = checks[l], off = y0 + (maxChecks - list.length) * ROW / 2 + ROW / 2;
        list.forEach(function (n, i) { var s = SIZE.check; pos[n.id] = { x: 115 + l * step, y: off + i * ROW, w: s[0], h: s[1] }; });
      });
      h = y0 + maxChecks * ROW + 14;
    }
    return { h: h, checksY: maxChecks ? y0 - 22 : 0 };
  }

  function curve(a, b) {
    if (tall) { // сверху вниз: от нижнего края верхнего узла к верхнему краю нижнего
      var ya = a.y + a.h / 2, yb = b.y - b.h / 2, dy = Math.max(18, (yb - ya) / 2);
      return 'M' + a.x + ',' + ya + ' C' + a.x + ',' + (ya + dy) + ' ' + b.x + ',' + (yb - dy) + ' ' + b.x + ',' + yb;
    }
    var x1 = a.x + a.w / 2, x2 = b.x - b.w / 2, dx = Math.max(40, (x2 - x1) / 2);
    return 'M' + x1 + ',' + a.y + ' C' + (x1 + dx) + ',' + a.y + ' ' + (x2 - dx) + ',' + b.y + ' ' + x2 + ',' + b.y;
  }

  function draw() {
    var L = layout();
    while (svg.firstChild) { svg.removeChild(svg.firstChild); }
    var vw = tall ? L.w : W;
    svg.setAttribute('viewBox', '0 0 ' + vw + ' ' + L.h);
    svg.style.aspectRatio = vw + ' / ' + L.h;
    svg.classList.toggle('tall', tall);
    if (tall) {
      L.marks.forEach(function (m) { if (m.text) { svg.appendChild(el('text', { x: 8, y: m.y, 'class': 'map-col left' }, m.text)); } });
    } else {
      data.layers.forEach(function (t, i) { svg.appendChild(el('text', { x: COLS[i], y: 22, 'class': 'map-col' }, t)); });
    }
    if (!tall && L.checksY) {
      svg.appendChild(el('line', { x1: 20, x2: W - 20, y1: L.checksY - 20, y2: L.checksY - 20, 'class': 'map-sep' }));
      svg.appendChild(el('text', { x: 20, y: L.checksY, 'class': 'map-col left' }, 'Свои проверки: слева то, от чего зависят остальные'));
    }
    var gE = svg.appendChild(el('g', { 'class': 'map-edges' })), gP = svg.appendChild(el('g', { 'class': 'map-dots' })), gN = svg.appendChild(el('g', { 'class': 'map-nodes' }));
    var maxW = 1;
    data.edges.forEach(function (e) { maxW = Math.max(maxW, e.w || 0); });
    flows = [];
    data.edges.forEach(function (e) {
      var a = pos[e.from], b = pos[e.to];
      if (!a || !b) { return; }
      var p = gE.appendChild(el('path', { d: curve(a, b), 'class': 'map-edge ' + e.kind + ' ' + e.state, 'data-from': e.from, 'data-to': e.to }));
      if (e.kind === 'flow' && e.w > 0) {
        p.style.strokeWidth = (1.2 + 3.2 * Math.sqrt(e.w / maxW)).toFixed(1) + 'px';
        var n = calm ? 0 : Math.max(1, Math.min(6, Math.round(1 + 5 * Math.log(1 + e.w) / Math.log(1 + maxW))));
        var len = p.getTotalLength();
        for (var i = 0; i < n; i++) {
          flows.push({ path: p, len: len, t: i / n, speed: 95 / len, bad: e.state === 'bad', dot: gP.appendChild(el('circle', { r: 3.1, 'class': 'map-dot ' + e.state })) });
        }
      }
    });
    data.nodes.forEach(function (n) {
      var p = pos[n.id], g = gN.appendChild(el('g', { 'class': 'map-node ' + n.kind + ' ' + n.state + (n.id === selected ? ' sel' : ''), tabindex: 0, role: 'button', 'data-id': n.id, 'aria-label': n.label + ': ' + (n.sub || '') }));
      if (n.state === 'bad') { g.appendChild(el('rect', { x: p.x - p.w / 2, y: p.y - p.h / 2, width: p.w, height: p.h, rx: p.h / 2, 'class': 'map-halo' })); }
      g.appendChild(el('rect', { x: p.x - p.w / 2, y: p.y - p.h / 2, width: p.w, height: p.h, rx: n.kind === 'site' || n.kind === 'group' || n.kind === 'check' ? 12 : p.h / 2, 'class': 'map-box' }));
      g.appendChild(el('circle', { cx: p.x - p.w / 2 + 16, cy: p.y, r: 5, 'class': 'map-lamp' }));
      var chars = Math.floor((p.w - 40) / 7.3), two = !!n.sub;
      g.appendChild(el('text', { x: p.x - p.w / 2 + 30, y: p.y + (two ? -3 : 4.5), 'class': 'map-label' }, cut(n.label, chars)));
      if (two) { g.appendChild(el('text', { x: p.x - p.w / 2 + 30, y: p.y + 12, 'class': 'map-sub' }, cut(n.sub, chars + 6))); }
    });
    mark();
    var word = data.bad ? 'Не работает узлов: ' + data.bad + '. ' + (data.roots && data.roots.length ? 'Первопричина: ' + data.roots.join(', ') + '. ' : '') + 'Затронутый путь выделен красным.' : 'Все узлы работают.';
    sum.textContent = word + (data.traffic ? '' : ' Потока запросов нет: его видит администратор, когда включены журналы посещений.');
    sum.className = 'map-sum' + (data.bad ? ' bad' : '');
    if (data.bad) { var a = document.createElement('a'); a.href = '?p=incidents'; a.textContent = ' Разбор происшествия'; sum.appendChild(a); }
  }

  /* Выделение: выбранный узел и его связи ярче, остальное приглушено. */
  function mark() {
    svg.classList.toggle('has-sel', !!selected);
    Array.prototype.forEach.call(svg.querySelectorAll('.map-node'), function (g) { g.classList.toggle('sel', g.getAttribute('data-id') === selected); });
    var near = {};
    Array.prototype.forEach.call(svg.querySelectorAll('.map-edge'), function (p) {
      var on = p.getAttribute('data-from') === selected || p.getAttribute('data-to') === selected;
      p.classList.toggle('on', on);
      if (on) { near[p.getAttribute('data-from')] = near[p.getAttribute('data-to')] = 1; }
    });
    Array.prototype.forEach.call(svg.querySelectorAll('.map-node'), function (g) { g.classList.toggle('near', !!near[g.getAttribute('data-id')]); });
  }

  function show(id) {
    var n = null;
    data.nodes.forEach(function (x) { if (x.id === id) { n = x; } });
    selected = n ? id : '';
    mark();
    if (!n) { info.hidden = true; return; }
    var word = { ok: ['ok', 'Работает'], warn: ['warn', 'Есть замечание'], bad: ['bad', 'Не работает'], wait: ['none', 'Ждёт'], off: ['none', 'Выключено'], none: ['none', 'Нет данных'] }[n.state] || ['none', ''];
    var h = '<header><h2>' + esc(n.label) + '</h2><span class="badge ' + word[0] + '">' + word[1] + '</span><button type="button" class="btn map-close" aria-label="Закрыть">×</button></header><dl>';
    (n.info || []).forEach(function (r) { h += '<dt>' + esc(r[0]) + '</dt><dd>' + esc(r[1]) + '</dd>'; });
    h += '</dl><p class="rm-acts">';
    if (n.href) { h += '<a class="btn" href="' + esc(n.href) + '">' + esc(n.link || 'Открыть') + '</a>'; }
    if (n.ask && data.ai) { h += '<a class="btn primary" href="?p=ai&amp;c=new&amp;ask=' + encodeURIComponent(n.ask) + '">Спросить ИИ-помощника, в чём причина</a>'; }
    info.innerHTML = h + '</p>';
    info.hidden = false;
    info.querySelector('.map-close').addEventListener('click', function () { show(''); });
  }

  /* Движение: точка идёт по связи; на оборванном пути гаснет, не дойдя до узла. */
  function tick(now) {
    var dt = Math.min(0.1, (now - last) / 1000);
    last = now;
    for (var i = 0; i < flows.length; i++) {
      var f = flows[i];
      f.t += f.speed * dt;
      if (f.t >= 1) { f.t -= 1; }
      var p = f.path.getPointAtLength(f.t * f.len);
      f.dot.setAttribute('cx', p.x.toFixed(1));
      f.dot.setAttribute('cy', p.y.toFixed(1));
      f.dot.style.opacity = f.bad ? Math.max(0, 1 - f.t / 0.62).toFixed(2) : (f.t < 0.08 ? f.t / 0.08 : f.t > 0.92 ? (1 - f.t) / 0.08 : 1).toFixed(2);
    }
    raf = document.hidden || !flows.length ? 0 : requestAnimationFrame(tick);
  }
  function run() {
    if (!raf && flows.length && !document.hidden) { last = performance.now(); raf = requestAnimationFrame(tick); }
  }

  function fit() { // раскладку выбираем по ширине места под карту
    var was = tall;
    tall = svg.parentNode.clientWidth < 640;
    return was !== tall;
  }
  var resizeTimer = 0;
  window.addEventListener('resize', function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () {
      if (fit() && data) { if (raf) { cancelAnimationFrame(raf); raf = 0; } draw(); run(); }
    }, 200);
  });

  function load() {
    if (document.hidden) { return; }
    fetch(svg.getAttribute('data-url'), { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.nodes) { return; }
        data = d;
        fit();
        if (raf) { cancelAnimationFrame(raf); raf = 0; }
        draw();
        if (selected) { show(selected); }
        run();
      })
      .catch(function () { if (!data) { sum.textContent = 'Не удалось получить данные карты. Обновите страницу.'; } });
  }

  svg.addEventListener('click', function (e) {
    var g = e.target.closest ? e.target.closest('.map-node') : null;
    show(g ? (g.getAttribute('data-id') === selected ? '' : g.getAttribute('data-id')) : '');
  });
  svg.addEventListener('keydown', function (e) {
    var g = e.target.closest ? e.target.closest('.map-node') : null;
    if (g && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); show(g.getAttribute('data-id')); }
    if (e.key === 'Escape') { show(''); }
  });
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { load(); } });
  setInterval(load, 20000);
  load();
})();
