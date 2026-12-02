// Dewiar Hub: выбор обращений для общего действия
(function () {
  var form = document.getElementById('batch');
  if (!form) return;
  var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="ids[]"]'));
  var n = document.getElementById('pick-n');
  var all = document.getElementById('pick-all');
  var panel = document.getElementById('pick-panel');
  var hint = document.getElementById('pick-hint');
  function count() {
    var c = boxes.filter(function (b) { return b.checked; }).length;
    if (n) n.textContent = c ? ': ' + c : '';
    if (all) all.textContent = c === boxes.length && c ? 'Снять отметки' : 'Отметить все в списке';
    if (panel) panel.hidden = !c; // панель действий появляется, когда что-то отмечено
    if (hint) hint.hidden = !!c;
  }
  boxes.forEach(function (b) { b.addEventListener('change', count); });
  if (all) all.addEventListener('click', function () {
    var on = boxes.some(function (b) { return !b.checked; });
    boxes.forEach(function (b) { b.checked = on; });
    count();
  });
  count();
})();

// Dewiar Hub: карта устройств — приближение и перетаскивание.
// Карта увеличивается сменой viewBox, а точки при этом уменьшаются во столько же раз: на экране они прежнего размера,
// поэтому слипшиеся соседние города расходятся.
(function () {
  var svg = document.querySelector('svg.world');
  if (!svg) return;
  var wrap = svg.parentNode;
  var base = svg.getAttribute('viewBox').split(/[\s,]+/).map(Number); // x, y, ширина, высота всей карты
  var pts = Array.prototype.slice.call(svg.querySelectorAll('g.pt'));
  var btn = { in: wrap.querySelector('[data-z="in"]'), out: wrap.querySelector('[data-z="out"]'), reset: wrap.querySelector('[data-z="reset"]') };
  var MAX = 16, v = { k: 1, x: base[0], y: base[1] }, anim = 0;

  function apply() {
    var w = base[2] / v.k, h = base[3] / v.k;
    v.x = Math.min(Math.max(v.x, base[0]), base[0] + base[2] - w); // за край карты не уезжаем
    v.y = Math.min(Math.max(v.y, base[1]), base[1] + base[3] - h);
    svg.setAttribute('viewBox', v.x.toFixed(2) + ' ' + v.y.toFixed(2) + ' ' + w.toFixed(2) + ' ' + h.toFixed(2));
    svg.style.setProperty('--k', v.k.toFixed(3));
    // Размер точки на экране при приближении не растёт: во сколько раз выросла карта, во столько уменьшаем точку.
    // На узком экране вся карта мелкая и точки тоже, поэтому там при приближении понемногу подращиваем их до читаемых.
    var u0 = (svg.getBoundingClientRect().width || base[2]) / base[2]; // пикселей экрана на единицу карты без приближения
    var u = u0 + (Math.max(u0, 0.75) - u0) * Math.min(1, (v.k - 1) / 7);
    var s = (u / (u0 * v.k)).toFixed(4);
    pts.forEach(function (g) { g.setAttribute('transform', 'translate(' + g.dataset.x + ' ' + g.dataset.y + ') scale(' + s + ')'); });
    svg.classList.toggle('zoomed', v.k > 1.01);
    svg.classList.toggle('labels', v.k >= 3 && u0 * v.k >= 1.6); // названия — когда между точками уже есть место
    if (btn.reset) btn.reset.hidden = v.k <= 1.01;
    if (btn.out) btn.out.disabled = v.k <= 1.01;
    if (btn.in) btn.in.disabled = v.k >= MAX - 0.01;
  }
  // Точка карты под указателем: в координатах самой карты
  function at(ev) {
    var r = svg.getBoundingClientRect();
    return [v.x + (ev.clientX - r.left) / r.width * base[2] / v.k, v.y + (ev.clientY - r.top) / r.height * base[3] / v.k];
  }
  function centre() { return [v.x + base[2] / v.k / 2, v.y + base[3] / v.k / 2]; }
  // Где точек больше всего: туда ведёт первое нажатие «+», потому что приближают как раз затем, чтобы разглядеть слипшиеся точки
  function crowd() {
    var best = null, bestN = 0;
    pts.forEach(function (a) {
      var n = 0, sx = 0, sy = 0;
      pts.forEach(function (b) {
        var dx = b.dataset.x - a.dataset.x, dy = b.dataset.y - a.dataset.y;
        if (dx * dx + dy * dy < 70 * 70) { n++; sx += +b.dataset.x; sy += +b.dataset.y; }
      });
      if (n > bestN) { bestN = n; best = [sx / n, sy / n]; }
    });
    return best || centre();
  }
  // Приблизить так, чтобы точка p осталась на том же месте экрана
  function zoomTo(k, p) {
    k = Math.min(MAX, Math.max(1, k));
    var fx = (p[0] - v.x) / (base[2] / v.k), fy = (p[1] - v.y) / (base[3] / v.k);
    v.k = k;
    v.x = p[0] - fx * base[2] / k;
    v.y = p[1] - fy * base[3] / k;
    apply();
  }
  // Плавно, для кнопок и двойного щелчка. mid = true: точка p не остаётся на месте, а выезжает в середину карты.
  function glide(k, p, mid) {
    var from = v.k, c0 = centre(), t0 = null, id = ++anim;
    k = Math.min(MAX, Math.max(1, k));
    function at(e) {
      if (!mid) { zoomTo(from * Math.pow(k / from, e), p); return; }
      v.k = from * Math.pow(k / from, e);
      v.x = c0[0] + (p[0] - c0[0]) * e - base[2] / v.k / 2;
      v.y = c0[1] + (p[1] - c0[1]) * e - base[3] / v.k / 2;
      apply();
    }
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { at(1); return; }
    requestAnimationFrame(function step(t) {
      if (id !== anim) return;
      t0 = t0 || t;
      var q = Math.min(1, (t - t0) / 220);
      at(1 - Math.pow(1 - q, 3));
      if (q < 1) requestAnimationFrame(step);
    });
  }

  // «+» с полной карты ведёт к скоплению точек и держит его в середине, пока человек сам не сдвинул карту
  var focus = null;
  if (btn.in) btn.in.addEventListener('click', function () {
    if (v.k <= 1.01) focus = crowd();
    focus ? glide(v.k * 2, focus, true) : glide(v.k * 2, centre());
  });
  if (btn.out) btn.out.addEventListener('click', function () { glide(v.k / 2, centre()); });
  if (btn.reset) btn.reset.addEventListener('click', function () { focus = null; glide(1, centre()); });
  svg.addEventListener('dblclick', function (ev) { ev.preventDefault(); focus = null; glide(ev.shiftKey ? v.k / 2 : v.k * 2, at(ev)); });
  // Колесо: на неприближенной карте листает страницу, как обычно; приближает с Ctrl, а дальше уже без него
  svg.addEventListener('wheel', function (ev) {
    if (!(ev.ctrlKey || ev.metaKey) && v.k <= 1.01) return;
    if (v.k <= 1.01 && ev.deltaY > 0) return;
    ev.preventDefault();
    anim++;
    focus = null;
    zoomTo(v.k * Math.exp(-ev.deltaY * (ev.deltaMode === 1 ? 0.05 : 0.0018)), at(ev));
  }, { passive: false });

  // Перетаскивание и щипок двумя пальцами
  var held = {}, last = null, pinch = 0;
  function list() { return Object.keys(held).map(function (id) { return held[id]; }); }
  svg.addEventListener('pointerdown', function (ev) {
    if (ev.pointerType === 'mouse' && ev.button !== 0) return;
    held[ev.pointerId] = ev;
    var l = list();
    if (l.length === 2) pinch = Math.hypot(l[0].clientX - l[1].clientX, l[0].clientY - l[1].clientY);
    if (l.length === 1 && v.k <= 1.01) return; // вся карта на виду: двигать нечего, страница листается как обычно
    anim++;
    last = [ev.clientX, ev.clientY];
    try { svg.setPointerCapture(ev.pointerId); } catch (e) {}
  });
  svg.addEventListener('pointermove', function (ev) {
    if (!held[ev.pointerId]) return;
    held[ev.pointerId] = ev;
    var l = list(), r = svg.getBoundingClientRect();
    if (l.length === 2) {
      var d = Math.hypot(l[0].clientX - l[1].clientX, l[0].clientY - l[1].clientY);
      if (pinch > 0 && d > 0) {
        focus = null;
        zoomTo(v.k * d / pinch, at({ clientX: (l[0].clientX + l[1].clientX) / 2, clientY: (l[0].clientY + l[1].clientY) / 2 }));
      }
      pinch = d;
      last = null;
      return;
    }
    if (!last || v.k <= 1.01) return;
    svg.classList.add('drag');
    focus = null;
    v.x -= (ev.clientX - last[0]) / r.width * base[2] / v.k;
    v.y -= (ev.clientY - last[1]) / r.height * base[3] / v.k;
    last = [ev.clientX, ev.clientY];
    apply();
  });
  function up(ev) {
    delete held[ev.pointerId];
    var l = list();
    last = l.length === 1 ? [l[0].clientX, l[0].clientY] : null;
    pinch = 0;
    if (!l.length) svg.classList.remove('drag');
  }
  window.addEventListener('resize', apply);
  svg.addEventListener('pointerup', up);
  svg.addEventListener('pointercancel', up);
  apply();
})();
