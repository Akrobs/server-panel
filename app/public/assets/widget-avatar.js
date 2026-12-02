/*
 * Настройки ИИ-виджета: образ помощника. Превращает выбранную картинку в набор точек и показывает предпросмотр
 * тем же движком (DewiarAvatar), что работает на сайте. Картинка никуда не отправляется: в форму попадает только
 * строка с расположением точек: размер сетки и по три знака на точку (x, y, величина).
 */
(function () {
  'use strict';
  var box = document.getElementById('wa');
  if (!box || typeof window.DewiarAvatar !== 'function') { return; }

  var ABC = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
  var GRID = 44, MAX = 1200, PX = 128; // сетка 44×44: точки остаются точками и в окне виджета, а не сливаются в пятно
  var $ = function (id) { return document.getElementById(id); };
  var stage = $('wa-stage'), codeEl = $('wa-code'), info = $('wa-info'), file = $('wa-file');
  var colorEl = box.closest('form').querySelector('input[name=color]');
  var av = null;

  // Превращает картинку в точки. Что считать рисунком: у картинки с прозрачностью — непрозрачное;
  // у картинки на сплошном фоне — то, что заметно отличается от цвета углов.
  function convert(img) {
    var c = document.createElement('canvas');
    c.width = c.height = GRID;
    var g = c.getContext('2d', { willReadFrequently: true });
    var pad = 2, room = GRID - pad * 2;
    var k = Math.min(room / img.width, room / img.height);
    var w = Math.max(1, Math.round(img.width * k)), h = Math.max(1, Math.round(img.height * k));
    g.imageSmoothingQuality = 'high';
    g.drawImage(img, (GRID - w) / 2, (GRID - h) / 2, w, h);
    var d = g.getImageData(0, 0, GRID, GRID).data;

    // Прозрачность ищем только внутри самой картинки: поля вокруг неё на холсте прозрачны всегда
    var x0 = Math.round((GRID - w) / 2), y0 = Math.round((GRID - h) / 2);
    var clear = 0, xx, yy;
    for (yy = y0; yy < y0 + h; yy++) {
      for (xx = x0; xx < x0 + w; xx++) { if (d[(yy * GRID + xx) * 4 + 3] < 128) { clear++; } }
    }
    var alphaMode = clear > w * h * 0.04;

    var bg = [0, 0, 0], n = 0; // цвет фона: среднее по углам вписанной картинки
    if (!alphaMode) {
      [[x0, y0], [x0 + w - 3, y0], [x0, y0 + h - 3], [x0 + w - 3, y0 + h - 3]].forEach(function (p) {
        for (yy = 0; yy < 3; yy++) {
          for (xx = 0; xx < 3; xx++) {
            var o = ((p[1] + yy) * GRID + p[0] + xx) * 4;
            bg[0] += d[o]; bg[1] += d[o + 1]; bg[2] += d[o + 2]; n++;
          }
        }
      });
      bg = bg.map(function (v) { return v / n; });
    }

    var cells = [], lo = 255, hi = 0;
    for (var y = 0; y < GRID; y++) {
      for (var x = 0; x < GRID; x++) {
        var o = (y * GRID + x) * 4, a = d[o + 3];
        var lum = 0.299 * d[o] + 0.587 * d[o + 1] + 0.114 * d[o + 2];
        var v;
        if (alphaMode) {
          if (a < 128) { continue; }
          v = lum;
        } else {
          if (a < 128) { continue; }
          var dist = Math.sqrt(Math.pow(d[o] - bg[0], 2) + Math.pow(d[o + 1] - bg[1], 2) + Math.pow(d[o + 2] - bg[2], 2));
          if (dist < 46) { continue; }
          v = 255 - Math.min(255, dist * 0.75); // чем сильнее отличие от фона, тем «темнее», то есть крупнее точка
        }
        lo = Math.min(lo, v); hi = Math.max(hi, v);
        cells.push([x, y, v]);
      }
    }
    // Слишком плотный рисунок прореживаем в шахматном порядке, чтобы образ остался лёгким
    var stepped = cells;
    if (cells.length > MAX) { stepped = cells.filter(function (p) { return (p[0] + p[1]) % 2 === 0; }); }
    if (stepped.length > MAX) { stepped = stepped.filter(function (p) { return p[1] % 2 === 0; }); }
    stepped = stepped.slice(0, MAX);

    var span = hi - lo, out = ABC.charAt(GRID);
    stepped.forEach(function (p) {
      var tone = span < 24 ? 2 : Math.min(3, Math.floor((1 - (p[2] - lo) / span) * 3.99)); // тёмное — крупные точки
      out += ABC.charAt(p[0]) + ABC.charAt(p[1]) + ABC.charAt(tone);
    });
    return out;
  }

  function show() {
    var code = codeEl.value;
    var has = code.length >= 36;
    stage.style.background = colorEl ? colorEl.value : '';
    $('wa-none').hidden = has;
    $('wa-canvas').hidden = !has;
    $('wa-clear').hidden = !has;
    $('wa-states').hidden = !has;
    if (av) { av.stop(); av = null; }
    if (has) {
      av = window.DewiarAvatar($('wa-canvas'), code, '#fff', PX);
      av.start();
      setState('idle');
    }
  }
  function setState(s) {
    if (av) { av.set(s); }
    [].forEach.call(box.querySelectorAll('[data-wa]'), function (b) { b.classList.toggle('on', b.dataset.wa === s); });
  }

  $('wa-pick').addEventListener('click', function () { file.click(); });
  file.addEventListener('change', function () {
    var f = file.files && file.files[0];
    if (!f) { return; }
    if (f.size > 12 * 1024 * 1024) { info.textContent = 'Картинка больше 12 МБ. Возьмите файл поменьше.'; return; }
    var rd = new FileReader();
    rd.onload = function () {
      var img = new Image();
      img.onload = function () {
        var code = convert(img);
        if (code.length < 1 + 36 * 3) {
          info.textContent = 'На картинке не удалось выделить рисунок: она почти сливается с фоном. Попробуйте более контрастную или с прозрачным фоном.';
          return;
        }
        codeEl.value = code;
        info.textContent = 'Образ собран из ' + ((code.length - 1) / 3) + ' точек. Нажмите «Сохранить» внизу формы, чтобы он появился на сайте.';
        show();
      };
      img.onerror = function () { info.textContent = 'Этот файл не открывается как картинка. Подойдут PNG, JPG, WebP, SVG.'; };
      img.src = rd.result;
    };
    rd.readAsDataURL(f);
    file.value = '';
  });
  $('wa-clear').addEventListener('click', function () {
    codeEl.value = '';
    info.textContent = 'Образ убран. Нажмите «Сохранить» внизу формы, и виджет вернётся к обычному виду.';
    show();
  });
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-wa]');
    if (!b) { return; }
    setState(b.dataset.wa);
    if (b.dataset.wa === 'speak') { setTimeout(function () { setState('idle'); }, 1300); }
  });
  if (colorEl) { colorEl.addEventListener('input', function () { stage.style.background = colorEl.value; }); }
  show();
})();
