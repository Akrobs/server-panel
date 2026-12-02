/* Dewiar: ИИ-виджет сайта. Переменная CFG подставляется службой виджета. */
if (window.__dewiarWidget) return;
window.__dewiarWidget = true;

var host = document.createElement('div');
host.style.cssText = 'position:fixed;z-index:2147483000;bottom:0;' + CFG.side + ':0;width:0;height:0';
var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
var css = ''
  + ':host{all:initial}'
  + '*{box-sizing:border-box;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}'
  + '.btn{position:fixed;bottom:22px;' + CFG.side + ':22px;width:58px;height:58px;border-radius:50%;border:0;cursor:pointer;background:' + CFG.color + ';color:#fff;'
  + 'box-shadow:0 8px 24px rgba(20,30,50,.28);display:grid;place-items:center;transition:transform .15s ease}'
  + '.btn:hover{transform:translateY(-2px)}.btn:focus-visible,.send:focus-visible,.x:focus-visible,textarea:focus-visible{outline:3px solid rgba(0,0,0,.35);outline-offset:2px}'
  + '.btn svg{width:28px;height:28px}'
  + '.box{position:fixed;bottom:92px;' + CFG.side + ':22px;width:370px;max-width:calc(100vw - 24px);height:540px;max-height:calc(100vh - 110px);background:#fff;color:#1f2a3a;'
  + 'border-radius:18px;box-shadow:0 18px 50px rgba(20,30,50,.3);display:flex;flex-direction:column;overflow:hidden;font-size:15px;line-height:1.45}'
  + '.box[hidden]{display:none}'
  + '.head{background:' + CFG.color + ';color:#fff;padding:14px 16px;display:flex;align-items:center;gap:10px;font-weight:600}'
  + '.head span{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
  + '.x{background:transparent;border:0;color:#fff;cursor:pointer;font-size:22px;line-height:1;padding:2px 6px;border-radius:8px}'
  + '.log{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:10px;background:#f4f6f9}'
  + '.m{max-width:86%;padding:10px 13px;border-radius:14px;white-space:pre-wrap;overflow-wrap:anywhere}'
  + '.m.a{background:#fff;align-self:flex-start;border-bottom-left-radius:4px;box-shadow:0 1px 3px rgba(20,30,50,.1)}'
  + '.m.u{background:' + CFG.color + ';color:#fff;align-self:flex-end;border-bottom-right-radius:4px}'
  + '.m.e{background:#fbe4e1;color:#8f2218;align-self:flex-start}'
  + '.src{margin-top:8px;padding-top:8px;border-top:1px solid #e3e7ee;font-size:13px;display:flex;flex-direction:column;gap:3px}'
  + '.src a{color:' + CFG.color + ';text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.src a:hover{text-decoration:underline}'
  + '.dots i{display:inline-block;width:6px;height:6px;margin:0 2px;border-radius:50%;background:#9aa6b6;animation:b 1s infinite}'
  + '.dots i:nth-child(2){animation-delay:.15s}.dots i:nth-child(3){animation-delay:.3s}@keyframes b{0%,60%,100%{opacity:.3}30%{opacity:1}}'
  + 'form{display:flex;gap:8px;padding:10px;border-top:1px solid #e3e7ee;background:#fff}'
  + 'textarea{flex:1;resize:none;border:1px solid #d5dbe5;border-radius:12px;padding:9px 12px;font-size:15px;line-height:1.35;height:42px;max-height:110px;color:#1f2a3a;background:#fff}'
  + '.send{border:0;border-radius:12px;background:' + CFG.color + ';color:#fff;padding:0 14px;cursor:pointer;font-weight:600;font-size:15px}.send:disabled{opacity:.5;cursor:default}'
  + '.note{font-size:11.5px;color:#7a8597;text-align:center;padding:0 10px 8px;background:#fff}'
  + '.btn.av{width:64px;height:64px}.btn canvas{width:46px;height:46px;display:block}'
  + '.head.av{padding:14px 14px 14px 16px;gap:14px;align-items:center;background:' + CFG.color + ';background:linear-gradient(135deg,' + CFG.color + ',color-mix(in srgb,' + CFG.color + ' 72%,#000))}'
  + '.face{flex:none;width:88px;height:88px;border-radius:50%;background:rgba(255,255,255,.12);box-shadow:inset 0 0 0 1px rgba(255,255,255,.28),0 6px 18px rgba(0,0,0,.18);display:grid;place-items:center;transition:box-shadow .4s}'
  + '.head.busy .face{box-shadow:inset 0 0 0 1px rgba(255,255,255,.55),0 0 0 6px rgba(255,255,255,.1),0 6px 18px rgba(0,0,0,.18)}'
  + '.who small{display:flex;align-items:center;gap:7px}.who small:before{content:"";width:7px;height:7px;border-radius:50%;background:#7dffb0;box-shadow:0 0 0 3px rgba(125,255,176,.22)}'
  + '.head.busy .who small:before{background:#fff;animation:b 1s infinite}'
  + '.face canvas{width:80px;height:80px;display:block}.head.av .x{align-self:flex-start}.who{flex:1;min-width:0;display:flex;flex-direction:column;gap:1px}'
  + '.who b{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600;font-size:16px}.who small{font-weight:400;font-size:13px;opacity:.9}'
  + '@media (max-width:480px){.box{' + CFG.side + ':8px;bottom:84px;width:calc(100vw - 16px);height:calc(100vh - 100px)}.btn{bottom:16px;' + CFG.side + ':16px}}'
  + '@media (prefers-reduced-motion:reduce){.btn{transition:none}.dots i{animation:none}}';
var style = document.createElement('style');
style.textContent = css;
root.appendChild(style);

function el(tag, cls, text) {
  var e = document.createElement(tag);
  if (cls) e.className = cls;
  if (text != null) e.textContent = text;
  return e;
}

var btn = el('button', 'btn');
btn.type = 'button';
btn.setAttribute('aria-label', CFG.title);
var AV = CFG.avatar && typeof DewiarAvatar === 'function' ? CFG.avatar : ''; // образ помощника из точек: есть не у всех сайтов
var face = null; // образ в шапке окна: он и показывает, чем помощник занят
if (!AV) btn.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.3 8.7 8.7 0 0 1-3.6-.8L3 20l1.3-4.6A8.1 8.1 0 0 1 4 11.5 8.4 8.4 0 0 1 12.5 3 8.4 8.4 0 0 1 21 11.5z"/></svg>';
var box = el('div', 'box');
box.hidden = true;
box.setAttribute('role', 'dialog');
box.setAttribute('aria-label', CFG.title);
var head = el('div', 'head');
var status = null;
var STATUS = { idle: 'На связи', listen: 'Слушаю…', think: 'Ищу ответ…', speak: 'Отвечаю' };
if (AV) {
  var bc = el('canvas');
  btn.className = 'btn av';
  btn.appendChild(bc);
  DewiarAvatar(bc, AV, '#fff', 46); // на кнопке образ неподвижен: страницу посетителя лишней анимацией не грузим
  var fc = el('canvas');
  var fw = el('div', 'face');
  fw.appendChild(fc);
  face = DewiarAvatar(fc, AV, '#fff', 80);
  var who = el('div', 'who');
  who.appendChild(el('b', '', CFG.title));
  status = el('small', '', STATUS.idle);
  who.appendChild(status);
  head.className = 'head av';
  head.appendChild(fw);
  head.appendChild(who);
} else {
  head.appendChild(el('span', '', CFG.title));
}
// Состояние образа: покой, слушает (посетитель печатает), думает (ждём ответ), отвечает.
var calmTimer = 0;
function mood(s) {
  if (!face) return;
  clearTimeout(calmTimer);
  face.set(s);
  status.textContent = STATUS[s];
  head.className = 'head av' + (s === 'think' ? ' busy' : '');
  if (s === 'speak') calmTimer = setTimeout(function () { status.textContent = STATUS.idle; }, 1300);
  if (s === 'listen') calmTimer = setTimeout(function () { if (!busy) mood('idle'); }, 1800);
}
var close = el('button', 'x', '×');
close.type = 'button';
close.setAttribute('aria-label', 'Закрыть');
head.appendChild(close);
var log = el('div', 'log');
log.setAttribute('aria-live', 'polite');
var form = el('form');
var input = el('textarea');
input.rows = 1;
input.maxLength = 500;
input.placeholder = 'Ваш вопрос';
input.setAttribute('aria-label', 'Ваш вопрос');
var send = el('button', 'send', 'Спросить');
send.type = 'submit';
form.appendChild(input);
form.appendChild(send);
box.appendChild(head);
box.appendChild(log);
box.appendChild(form);
box.appendChild(el('div', 'note', 'Отвечает ИИ по материалам сайта. В ответах возможны ошибки.'));
root.appendChild(box);
root.appendChild(btn);

var turns = [];
var busy = false;

function add(kind, text, src) {
  var m = el('div', 'm ' + kind, text);
  if (src && src.length) {
    var s = el('div', 'src');
    src.forEach(function (x) {
      if (!/^https?:\/\//i.test(x.u)) return;
      var a = el('a', '', x.t);
      a.href = x.u;
      s.appendChild(a);
    });
    if (s.childNodes.length) m.appendChild(s);
  }
  log.appendChild(m);
  log.scrollTop = log.scrollHeight;
  return m;
}

function toggle(open) {
  box.hidden = !open;
  if (face) { if (open) face.start(); else face.stop(); }
  if (open) {
    if (!log.childNodes.length) add('a', CFG.greeting);
    input.focus();
  }
}
btn.addEventListener('click', function () { toggle(box.hidden); });
close.addEventListener('click', function () { toggle(false); btn.focus(); });
box.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { toggle(false); btn.focus(); } });
input.addEventListener('keydown', function (ev) {
  if (ev.key === 'Enter' && !ev.shiftKey) { ev.preventDefault(); form.requestSubmit ? form.requestSubmit() : send.click(); }
});
input.addEventListener('input', function () {
  if (!busy) mood(input.value.trim() ? 'listen' : 'idle');
  input.style.height = '42px';
  input.style.height = Math.min(110, input.scrollHeight + 2) + 'px';
});

form.addEventListener('submit', function (ev) {
  ev.preventDefault();
  var q = input.value.trim();
  if (busy || q.length < 2) return;
  busy = true;
  send.disabled = true;
  input.value = '';
  input.style.height = '42px';
  add('u', q);
  mood('think');
  var wait = add('a', '');
  wait.innerHTML = '<span class="dots"><i></i><i></i><i></i></span>';
  var done = function (kind, text, src) {
    wait.remove();
    add(kind, text, src);
    mood(kind === 'a' ? 'speak' : 'idle');
    busy = false;
    send.disabled = false;
    input.focus();
  };
  fetch('/dewiar-ai/chat', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ q: q, h: turns.slice(-6) }) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (j && j.ok) {
        turns.push({ r: 'u', t: q }, { r: 'a', t: j.a });
        done('a', j.a, j.src);
      } else {
        done('e', (j && j.error) || 'Сейчас не получается ответить. Попробуйте чуть позже.');
      }
    })
    .catch(function () { done('e', 'Нет связи с сайтом. Проверьте интернет и попробуйте ещё раз.'); });
});

document.addEventListener('visibilitychange', function () { // вкладка в фоне — анимацию не крутим
  if (face && !box.hidden) { if (document.hidden) face.stop(); else face.start(); }
});
(document.body || document.documentElement).appendChild(host);
