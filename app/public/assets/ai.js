/* ИИ-помощник: диалог, показ команд и их подтверждение */
(function () {
  'use strict';
  var prov = document.getElementById('ai-provider');
  if (prov) { // страница подключения: поле адреса только для своего сервера
    var box = document.getElementById('ai-custom');
    var sync = function () { box.hidden = prov.value !== 'custom'; };
    prov.addEventListener('change', sync);
    sync();
  }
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
  function addUser(t) { add('me', '<p>' + esc(t).replace(/\n/g, '<br>') + '</p>'); }
  function addBot(t) { if (t) add('bot', md(t)); }
  function addNote(t, bad) { add('note' + (bad ? ' bad' : ''), '<p>' + esc(t) + '</p>'); }

  function termHead(label, cls) { return '<div class="ai-term-head"><span class="ai-dot"></span><span>' + label + '</span>' + (cls ? '<span class="ai-tag ' + cls + '">' + (cls === 'ok' ? 'выполнено' : cls === 'bad' ? 'ошибка' : cls) + '</span>' : '') + '</div>'; }
  function addRan(m) {
    var lines = String(m.output || m.content || '').split('\n');
    var long = lines.length > 14;
    add('term', termHead(m.confirmed ? 'Команда, подтверждена вами' : 'Команда', m.rc === 0 ? 'ok' : 'bad')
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
      + '<pre class="ai-cmd">' + esc(p.cmd) + '</pre><div class="ai-why">' + esc(p.why || '') + '</div>'
      + '<div class="ai-actions"><button type="button" class="btn ' + (danger ? 'danger' : 'primary') + '" data-ok="1">Выполнить</button><button type="button" class="btn" data-ok="0">Отклонить</button></div>');
    el.querySelectorAll('button').forEach(function (b) {
      b.addEventListener('click', function () {
        if (busy) return;
        el.remove();
        call('decide', { approve: b.dataset.ok === '1' }, handle);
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
    if (res.text) addBot(res.text);
    if (res.state === 'ran') addRan(res);
    else if (res.state === 'confirm') { addConfirm(res); return; }
    else if (res.state === 'denied') addDenied(res.cmd);
    else if (res.state === 'disabled') { addDisabled(res.cmd); return; }
    if (res.more) next();
    else input.focus();
  }

  function send(text) {
    text = text.trim();
    if (!text || busy) return;
    log.querySelectorAll('.ai-msg.ask').forEach(function (el) { el.remove(); });
    addUser(text);
    input.value = '';
    input.style.height = '';
    steps = 0;
    call('send', { text: text }, function (res) {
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
  if (data.chat) {
    data.chat.messages.forEach(function (m) {
      if (m.role === 'user') addUser(m.content);
      else if (m.role === 'assistant') addBot(String(m.content).replace(/```run[ \t]*\r?\n[\s\S]*?```/g, '').trim());
      else if (m.state === 'ran') addRan(m);
      else if (m.state === 'denied') addDenied(m.cmd);
      else if (m.state === 'disabled') addDisabled(m.cmd);
    });
    if (data.chat.pending) addConfirm(data.chat.pending);
  }
  input.focus();
})();
