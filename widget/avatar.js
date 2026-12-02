/*
 * Dewiar: образ помощника из точек. Один движок на двоих: его подключает и виджет на сайте, и предпросмотр в панели.
 *
 * Образ хранится строкой: первый знак — размер сетки (обычно 44), дальше по три знака на точку: x, y и величина
 * точки (0…3). Все числа записаны одним знаком алфавита base64url.
 * Картинку в точки превращает браузер администратора; сама картинка на сервер не передаётся.
 *
 * DewiarAvatar(canvas, code, color, px) — px: сторона холста в пикселях страницы. Возвращает управление: set('idle'|'listen'|'think'|'speak'), start(), stop().
 * Состояния: покой — точки слегка «дышат»; слушает — по образу бежит волна; думает — точки закручиваются в вихрь;
 * отвечает — образ собирается обратно с коротким всплеском. При настройке «меньше движения» образ неподвижен.
 */
function DewiarAvatar(canvas, code, color, px) {
  var ABC = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
  var pts = [];
  var G = Math.max(16, ABC.indexOf(code.charAt(0))); // размер сетки, в клетках
  var C = G / 2;
  var rnd = function (n, salt) { var v = Math.sin(n * 12.9898 + salt) * 43758.5453; return v - Math.floor(v); };
  for (var i = 1; i + 2 < code.length; i += 3) {
    var x = ABC.indexOf(code.charAt(i)), y = ABC.indexOf(code.charAt(i + 1)), s = ABC.indexOf(code.charAt(i + 2));
    if (x < 0 || y < 0 || s < 0 || s > 3) { continue; }
    var n = pts.length;
    pts.push({ hx: x + 0.5, hy: y + 0.5, x: x + 0.5, y: y + 0.5, vx: 0, vy: 0, s: s,
      ph: (n * 2.399963) % 6.283185,          // фаза «дыхания»: золотой угол, чтобы соседи не двигались хором
      ring: G * (0.13 + rnd(n, 1.7) * 0.3),   // радиус орбиты в вихре
      a0: rnd(n, 4.1) * 6.283185,             // место на орбите
      sp: 1.1 + rnd(n, 9.3) * 1.5 });         // скорость на орбите: у каждой точки своя, поэтому вихрь объёмный
  }
  var ctx = canvas.getContext('2d');
  var calm = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var state = 'idle', since = 0, raf = 0, last = 0, t = 0, size = 0;

  function fit() {
    var css = px || 64; // размер задаёт вызывающий: у скрытого окна виджета ширину холста спросить не у кого
    var dpr = Math.min(2, window.devicePixelRatio || 1);
    if (size !== css * dpr) {
      size = css * dpr;
      canvas.width = canvas.height = Math.round(size);
    }
  }

  function draw() {
    fit();
    var k = size / G;
    ctx.clearRect(0, 0, size, size);
    ctx.fillStyle = color;
    for (var i = 0; i < pts.length; i++) {
      var p = pts[i];
      ctx.globalAlpha = 0.55 + p.s * 0.15;
      ctx.beginPath();
      ctx.arc(p.x * k, p.y * k, k * (0.32 + p.s * 0.075), 0, 6.283185);
      ctx.fill();
    }
    ctx.globalAlpha = 1;
  }

  function step(now) {
    raf = requestAnimationFrame(step);
    var dt = Math.min(0.05, (now - last) / 1000 || 0.016);
    last = now;
    t += dt;
    var age = t - since;
    if (state === 'speak' && age > 1.1) { state = 'idle'; since = t; }
    for (var i = 0; i < pts.length; i++) {
      var p = pts[i], tx, ty, pull = 34, damp = 0.86;
      if (state === 'think') {
        var a = p.a0 + t * p.sp * (1.25 - p.ring / G); // ближе к центру — быстрее, как в воронке
        var r = p.ring * (0.92 + 0.08 * Math.sin(t * 1.7 + p.ph));
        tx = C + Math.cos(a) * r;
        ty = C + Math.sin(a) * r;
        pull = 16; damp = 0.9;
      } else if (state === 'listen') {
        tx = C + (p.hx - C) * 0.95;
        ty = C + (p.hy - C) * 0.95 + Math.sin(t * 5 - p.hx * 0.45) * 0.5;
      } else if (state === 'speak') {
        var burst = 1 + 0.16 * Math.exp(-age * 3.2) * Math.cos(age * 13);
        tx = C + (p.hx - C) * burst;
        ty = C + (p.hy - C) * burst;
      } else {
        tx = p.hx + Math.sin(t * 1.1 + p.ph) * 0.24;
        ty = p.hy + Math.cos(t * 0.9 + p.ph * 1.7) * 0.24;
      }
      p.vx = (p.vx + (tx - p.x) * pull * dt) * damp;
      p.vy = (p.vy + (ty - p.y) * pull * dt) * damp;
      p.x += p.vx * dt * 6;
      p.y += p.vy * dt * 6;
    }
    draw();
  }

  var api = {
    count: pts.length,
    set: function (s) { if (s !== state) { state = s; since = t; } },
    start: function () {
      if (calm || !pts.length) { draw(); return; }
      if (!raf) { last = performance.now(); raf = requestAnimationFrame(step); }
    },
    stop: function () { if (raf) { cancelAnimationFrame(raf); raf = 0; } },
    draw: draw
  };
  draw();
  return api;
}
