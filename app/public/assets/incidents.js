/* Сайты → Происшествия: кнопка «Разобрать с ИИ-помощником» передаёт вопрос на страницу помощника.
   Вопрос длинный (лента и строки журналов), поэтому едет не в адресе, а через хранилище вкладки. */
(function () {
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-ask]') : null;
    if (!b) { return; }
    try { sessionStorage.setItem('dwr-ask', b.getAttribute('data-ask')); } catch (err) {}
    location.href = '?p=ai&ask=@';
  });
})();
