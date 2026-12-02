/*
 * Dewiar: образ помощника из точек. Один движок на двоих: его подключает и виджет на сайте, и предпросмотр в панели.
 *
 * Образ хранится строкой: по три знака на точку — x, y (0…63, алфавит base64url) и величина точки (0…3).
 * Картинку в точки превращает браузер администратора; сама картинка на сервер не передаётся.
 *
 * DewiarAvatar(canvas, code, color) возвращает управление: set('idle'|'listen'|'think'|'speak'), start(), stop().
 * Состояния: покой — точки слегка «дышат»; слушает — по образу бежит волна; думает — точки закручиваются в вихрь;
 * отвечает — образ собирается обратно с коротким всплеском. При настройке «меньше движения» образ неподвижен.
 */
function DewiarAvatar(canvas, code, color) {
  var ABC = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
  var pts = [];
  for (var i = 0; i + 2 < code.length; i += 3) {
    var x = ABC.indexOf(code.charAt(i)), y = ABC.indexOf(code.charAt(i + 1)), s = ABC.indexOf(code.charAt(i + 2));
    if (x < 0 || y < 0 || s < 0 || s > 3) { continue; }
    var n = pts.length;
    pts.push({ hx: x + 0.5, hy: y + 0.5, x: x + 0.5, y: y + 0.5, vx: 0, vy: 0, s: s,
      ph: (n * 2.399963) % 6.283185,          // фаза «дыхания»: золотой угол, чтобы соседи не двигались хором
      ring: 9 + ((n * 0.618034) % 1) * 19,    // радиус орбиты в вихре
      sp: 1.5 + ((n * 0.381966) % 1) * 1.4 }); // скорость на орбите
  }
  var ctx = canvas.getContext('2d');
  var calm = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var state = 'idle', since = 0, raf = 0, last = 0, t = 0, size = 0;

  function fit() {
    var css = canvas.clientWidth || canvas.width || 64;
    var dpr = Math.min(2, window.devicePixelRatio || 1);
    if (size !== css * dpr) {
      size = css * dpr;
      canvas.width = canvas.height = Math.round(size);
    }
  }

  function draw() {
    fit();
    var k = size / 64;
    ctx.clearRect(0, 0, size, size);
    ctx.fillStyle = color;
    for (var i = 0; i < pts.length; i++) {
      var p = pts[i];
      ctx.globalAlpha = 0.55 + p.s * 0.15;
      ctx.beginPath();
      ctx.arc(p.x * k, p.y * k, k * (0.3 + p.s * 0.085), 0, 6.283185);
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
        var a = p.ph + t * p.sp;
        var r = p.ring * (0.9 + 0.1 * Math.sin(t * 1.7 + p.ph));
        tx = 32 + Math.cos(a) * r;
        ty = 32 + Math.sin(a) * r * 0.92;
        pull = 16; damp = 0.9;
      } else if (state === 'listen') {
        tx = 32 + (p.hx - 32) * 0.95;
        ty = 32 + (p.hy - 32) * 0.95 + Math.sin(t * 5 - p.hx * 0.32) * 0.7;
      } else if (state === 'speak') {
        var burst = 1 + 0.16 * Math.exp(-age * 3.2) * Math.cos(age * 13);
        tx = 32 + (p.hx - 32) * burst;
        ty = 32 + (p.hy - 32) * burst;
      } else {
        tx = p.hx + Math.sin(t * 1.1 + p.ph) * 0.34;
        ty = p.hy + Math.cos(t * 0.9 + p.ph * 1.7) * 0.34;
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
