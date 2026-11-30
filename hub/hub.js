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
