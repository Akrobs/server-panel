/* ИИ-помощник: диалог, показ команд и их подтверждение */
(function () {
  'use strict';
  var prov = document.getElementById('ai-provider');
  if (prov) { // страница подключения: поле адреса только для своего сервера
    var box = document.getElementById('ai-custom');
    var sync = function () { box.hidden = prov.value.indexOf('custom') !== 0; };
    prov.addEventListener('change', sync);
    sync();
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-ai-provider]'), function (sel) { // форма запасного подключения: то же поле адреса
    var row = sel.form.querySelector('[data-ai-custom]');
    sel.addEventListener('change', function () { row.hidden = sel.value.indexOf('custom') !== 0; });
  });
  var setup = document.getElementById('ai-setup');
  if (setup) { // модель: либо из списка, либо вручную — последнее изменённое поле очищает другое, чтобы не было двух ответов сразу
    var mSel = setup.querySelector('select[name=model]'), mTxt = setup.querySelector('input[name=model_text]');
    if (mSel && mTxt) {
      mSel.addEventListener('change', function () { if (mSel.value) mTxt.value = ''; });
      mTxt.addEventListener('input', function () { if (mTxt.value.trim()) mSel.value = ''; });
    }
  }
  // Проверка подключения идёт несколько секунд: показываем это на кнопке и не даём отправить форму второй раз
  Array.prototype.forEach.call(document.querySelectorAll('#ai-setup, .ai-spare-add form'), function (f) {
    f.addEventListener('submit', function (ev) {
      var b = f.querySelector('button[type=submit]');
      if (ev.defaultPrevented || !b) return;
      if (b.dataset.busy) { ev.preventDefault(); return; }
      b.dataset.busy = '1';
      b.textContent = 'Проверяю подключение…';
      b.classList.add('busy');
    });
  });
  var dataEl = document.getElementById('ai-data');
  if (!dataEl) return;

  var meta = document.querySelector('meta[name=csrf]');
  var csrf = meta ? meta.content : '';
  var data = JSON.parse(dataEl.textContent);
  var chatId = data.chat ? data.chat.id : '';
  var log = document.getElementById('ai-log');
  var empty = document.getElementById('ai-empty');
  var form = document.getElementById('ai-form');
  var input = document.getElementById('ai-text');
  var sendBtn = document.getElementById('ai-send');
  var busy = false;
  var steps = 0;
  var thinking = null;

  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  /* Небольшой разбор разметки: блоки кода, списки, заголовки, жирный, код в строке */
  function md(src) {
    var out = [], list = null;
    var inline = function (t) {
      return esc(t).replace(/`([^`]+)`/g, '<code>$1</code>').replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
    };
    var closeList = function () { if (list) { out.push('</' + list + '>'); list = null; } };
    var parts = String(src).split(/```/);
    parts.forEach(function (part, i) {
      if (i % 2 === 1) { // блок кода
        closeList();
        out.push('<pre class="ai-code">' + esc(part.replace(/^[a-zA-Z0-9_-]*\n/, '').replace(/\n$/, '')) + '</pre>');
        return;
      }
      part.split('\n').forEach(function (line) {
        var m;
        if ((m = line.match(/^\s*(?:[-*•]|\d+[.)])\s+(.*)$/))) {
          var kind = /^\s*\d/.test(line) ? 'ol' : 'ul';
          if (list !== kind) { closeList(); out.push('<' + kind + '>'); list = kind; }
          out.push('<li>' + inline(m[1]) + '</li>');
        } else if ((m = line.match(/^#{1,4}\s+(.*)$/))) {
          closeList(); out.push('<h4>' + inline(m[1]) + '</h4>');
        } else if (line.trim() === '') {
          closeList();
        } else {
          closeList(); out.push('<p>' + inline(line) + '</p>');
        }
      });
    });
    closeList();
    return out.join('');
  }

  function add(cls, html) {
    empty.hidden = true;
    var el = document.createElement('div');
    el.className = 'ai-msg ' + cls;
    el.innerHTML = html;
    log.appendChild(el);
    el.scrollIntoView({ block: 'end', behavior: 'smooth' });
    return el;
  }
  function filesHtml(files) {
    return (files || []).map(function (f) {
      return f.kind === 'image'
        ? '<a class="ai-att img" href="?p=ai&amp;do=file&amp;id=' + esc(f.id) + '" target="_blank" rel="noopener"><img src="?p=ai&amp;do=file&amp;id=' + esc(f.id) + '" alt="' + esc(f.name) + '"></a>'
        : '<span class="ai-att doc">' + esc(f.name) + '</span>';
    }).join('');
  }
  function addUser(t, files) {
    add('me', (files && files.length ? '<div class="ai-atts">' + filesHtml(files) + '</div>' : '') + '<p>' + esc(t).replace(/\n/g, '<br>') + '</p>');
  }
  function addBot(t) { if (t) add('bot', md(t)); }
  function addNote(t, bad) { add('note' + (bad ? ' bad' : ''), '<p>' + esc(t).replace(/\n/g, '<br>') + '</p>'); } // ошибка связи бывает в несколько строк: причина и что проверить

  function termHead(label, cls) { return '<div class="ai-term-head"><span class="ai-dot"></span><span>' + label + '</span>' + (cls ? '<span class="ai-tag ' + cls + '">' + (cls === 'ok' ? 'выполнено' : cls === 'bad' ? 'ошибка' : cls) + '</span>' : '') + '</div>'; }
  function addRan(m) {
    var lines = String(m.output || m.content || '').split('\n');
    var long = lines.length > 14;
    add('term', termHead(m.auto ? 'Команда, без вопроса: режим «' + esc(m.auto) + '»' : m.remembered ? 'Команда, разрешена вами ранее в этом диалоге' : m.confirmed ? 'Команда, подтверждена вами' : 'Команда', m.rc === 0 ? 'ok' : 'bad')
      + '<pre class="ai-cmd">' + esc(m.cmd) + '</pre>'
      + (long ? '<details><summary>Вывод: ' + lines.length + ' строк</summary><pre class="ai-out">' + esc(lines.join('\n')) + '</pre></details>' : '<pre class="ai-out">' + esc(lines.join('\n')) + '</pre>')
      + (m.rc !== 0 ? '<div class="ai-rc">код завершения ' + m.rc + '</div>' : ''));
  }
  function addDenied(cmd) { add('term off', termHead('Команда отклонена', '') + '<pre class="ai-cmd">' + esc(cmd) + '</pre>'); }
  function addDisabled(cmd) {
    add('term off', termHead('Команда не выполнена', '') + '<pre class="ai-cmd">' + esc(cmd) + '</pre><div class="ai-why">Доступ к серверу выключен. <a href="?p=ai&amp;t=setup#exec">Включить</a></div>');
  }
  function addConfirm(p) {
    var danger = p.level === 'danger';
    var el = add('term ask' + (danger ? ' danger' : ''), termHead(danger ? 'Опасная команда: нужно ваше решение' : 'Нужно ваше подтверждение', '')
      + '<pre class="ai-cmd">' + esc(p.cmd) + '</pre><div class="ai-why">' + esc(p.why || '') + (p.mode_note ? '<br>' + esc(p.mode_note) : '') + '</div>'
      + '<div class="ai-actions"><button type="button" class="btn ' + (danger ? 'danger' : 'primary') + '" data-ok="1">Выполнить</button>'
      + (p.can_remember ? '<button type="button" class="btn" data-ok="1" data-rem="1" title="Именно эта команда, слово в слово, будет выполняться в этом диалоге без вопроса">Выполнить и больше не спрашивать о ней</button>' : '')
      + '<button type="button" class="btn" data-ok="0">Отклонить</button></div>');
    el.querySelectorAll('button').forEach(function (b) {
      b.addEventListener('click', function () {
        if (busy) return;
        el.remove();
        call('decide', { approve: b.dataset.ok === '1', remember: b.dataset.rem === '1' }, handle);
      });
    });
  }

  function setBusy(on) {
    busy = on;
    sendBtn.disabled = on;
    if (on && !thinking) {
      thinking = add('bot thinking', '<span class="ai-orb sm"><span></span></span><span class="ai-dots"><i></i><i></i><i></i></span>');
    } else if (!on && thinking) {
      thinking.remove();
      thinking = null;
    }
  }

  function call(what, body, cb) {
    setBusy(true);
    body = body || {};
    body.chat = chatId;
    fetch('?p=ai&do=' + what, { method: 'POST', headers: { 'X-CSRF': csrf, 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .catch(function () { return { error: 'Нет ответа от панели. Проверьте соединение и повторите.' }; })
      .then(function (res) {
        setBusy(false);
        if (res.chat && res.chat !== chatId) {
          chatId = res.chat;
          history.replaceState(null, '', '?p=ai&c=' + chatId);
        }
        cb(res);
      });
  }

  function next() {
    steps++;
    if (steps > 20) {
      steps = 0;
      var el = add('note', '<p>Помощник сделал 20 шагов подряд. <button type="button" class="btn">Продолжить</button></p>');
      el.querySelector('button').addEventListener('click', function () { el.remove(); call('step', {}, handle); });
      return;
    }
    call('step', {}, handle);
  }

  function handle(res) {
    if (res.error) { addNote(res.error, true); return; }
    if (res.notice) addNote(res.notice, false); // помощник перешёл на запасное подключение
    if (res.text) addBot(res.text);
    if (res.state === 'ran') addRan(res);
    else if (res.state === 'confirm') { addConfirm(res); return; }
    else if (res.state === 'denied') addDenied(res.cmd);
    else if (res.state === 'disabled') { addDisabled(res.cmd); return; }
    if (res.more) next();
    else input.focus();
  }

  /* ---------- Вложения ---------- */
  var pending = [];      // загруженные, но ещё не отправленные файлы
  var uploading = 0;
  var filesBox = document.getElementById('ai-files');
  var fileInput = document.getElementById('ai-file');

  function drawPending() {
    filesBox.hidden = !pending.length && !uploading;
    filesBox.innerHTML = pending.map(function (f, i) {
      return '<span class="ai-pend' + (f.kind === 'image' ? ' img' : '') + '">' + (f.kind === 'image' ? '<img src="?p=ai&amp;do=file&amp;id=' + esc(f.id) + '" alt="">' : '')
        + '<span>' + esc(f.name) + (f.kind === 'doc' ? ' · ' + Math.max(1, Math.round(f.chars / 1000)) + ' тыс. знаков' : '') + '</span>'
        + '<button type="button" data-i="' + i + '" aria-label="Убрать ' + esc(f.name) + '">×</button></span>';
    }).join('') + (uploading ? '<span class="ai-pend wait">Загружаю…</span>' : '');
    filesBox.querySelectorAll('button').forEach(function (b) {
      b.addEventListener('click', function () { pending.splice(+b.dataset.i, 1); drawPending(); });
    });
  }

  /* Большие фотографии уменьшаем до 1600 точек по длинной стороне: модели этого достаточно, а запрос легче */
  function shrink(file) {
    return new Promise(function (resolve) {
      if (!/^image\/(jpeg|png|webp)$/.test(file.type) || !window.createImageBitmap) return resolve(file);
      createImageBitmap(file).then(function (bmp) {
        var k = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
        if (k === 1 && file.size < 900000) return resolve(file);
        var c = document.createElement('canvas');
        c.width = Math.round(bmp.width * k);
        c.height = Math.round(bmp.height * k);
        var g = c.getContext('2d');
        g.fillStyle = '#fff';
        g.fillRect(0, 0, c.width, c.height);
        g.drawImage(bmp, 0, 0, c.width, c.height);
        c.toBlob(function (b) { resolve(b || file); }, 'image/jpeg', 0.88);
      }).catch(function () { resolve(file); });
    });
  }

  function upload(file) {
    if (pending.length + uploading >= 8) { addNote('К одному сообщению можно прикрепить до 8 файлов.', true); return; }
    var name = file.name || ('снимок-' + new Date().toISOString().slice(11, 19).replace(/:/g, '-') + '.png');
    uploading++;
    drawPending();
    shrink(file).then(function (body) {
      return fetch('?p=ai&do=upload&name=' + encodeURIComponent(name), { method: 'POST', headers: { 'X-CSRF': csrf, 'Content-Type': 'application/octet-stream' }, body: body });
    }).then(function (r) { return r.json(); })
      .catch(function () { return { error: 'Не удалось загрузить «' + name + '». Проверьте соединение.' }; })
      .then(function (res) {
        uploading--;
        if (res.file) pending.push(res.file);
        else addNote(res.error || 'Файл не принят.', true);
        drawPending();
      });
  }
  function uploadAll(list) { Array.prototype.forEach.call(list || [], upload); }

  document.getElementById('ai-attach').addEventListener('click', function () { fileInput.click(); });
  fileInput.addEventListener('change', function () { uploadAll(fileInput.files); fileInput.value = ''; });
  input.addEventListener('paste', function (ev) { // снимок экрана или файл из буфера обмена
    var files = (ev.clipboardData || {}).files;
    if (files && files.length) { ev.preventDefault(); uploadAll(files); }
  });
  var chatBox = document.getElementById('ai-chat');
  ['dragenter', 'dragover'].forEach(function (n) {
    chatBox.addEventListener(n, function (ev) { if (ev.dataTransfer && Array.prototype.indexOf.call(ev.dataTransfer.types, 'Files') !== -1) { ev.preventDefault(); form.classList.add('drop'); } });
  });
  ['dragleave', 'drop'].forEach(function (n) { chatBox.addEventListener(n, function () { form.classList.remove('drop'); }); });
  chatBox.addEventListener('drop', function (ev) { if (ev.dataTransfer && ev.dataTransfer.files.length) { ev.preventDefault(); uploadAll(ev.dataTransfer.files); } });

  function send(text) {
    text = text.trim();
    if (busy) return;
    if (uploading) { addNote('Подождите, файл ещё загружается.'); return; }
    if (!text && !pending.length) return;
    if (!text) text = 'Посмотри вложение.';
    var files = pending;
    pending = [];
    drawPending();
    log.querySelectorAll('.ai-msg.ask').forEach(function (el) { el.remove(); });
    addUser(text, files);
    input.value = '';
    input.style.height = '';
    steps = 0;
    call('send', { text: text, files: files.map(function (f) { return f.id; }) }, function (res) {
      if (res.error) { addNote(res.error, true); return; }
      next();
    });
  }

  form.addEventListener('submit', function (ev) { ev.preventDefault(); send(input.value); });
  input.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) { ev.preventDefault(); send(input.value); }
  });
  input.addEventListener('input', function () { input.style.height = ''; input.style.height = Math.min(input.scrollHeight, 180) + 'px'; });
  document.querySelectorAll('.ai-chip').forEach(function (b) { b.addEventListener('click', function () { send(b.textContent); }); });

  /* Показ сохранённого диалога */
  /* Вопрос, с которым пришли из другого раздела («Разобраться с ИИ»): подставляем в поле, отправляет человек сам */
  var ask = new URLSearchParams(location.search).get('ask');
  if (ask === '@') { // длинный вопрос (разбор происшествия с лентой и журналами) едет не в адресе, а через хранилище вкладки
    try { ask = (sessionStorage.getItem('dwr-ask') || '').slice(0, 6000); sessionStorage.removeItem('dwr-ask'); } catch (e) { ask = ''; }
  }
  if (ask && input) {
    input.value = ask;
    input.dispatchEvent(new Event('input'));
    input.focus();
    history.replaceState(null, '', '?p=ai');
  }

  if (data.chat) {
    data.chat.messages.forEach(function (m) {
      if (m.role === 'user') addUser(m.content, m.files);
      else if (m.role === 'note') addNote(m.content, false);
      else if (m.role === 'assistant') addBot(String(m.content).replace(/```run[ \t]*\r?\n[\s\S]*?```/g, '').trim());
      else if (m.state === 'ran') addRan(m);
      else if (m.state === 'denied') addDenied(m.cmd);
      else if (m.state === 'disabled') addDisabled(m.cmd);
    });
    if (data.chat.pending) addConfirm(data.chat.pending);
  }
  input.focus();
})();
