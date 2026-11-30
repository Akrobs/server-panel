// Тема оформления. Подключается в начале страницы и срабатывает до её показа, чтобы не было вспышки светлого фона.
// Сервер уже поставил выбранную тему; скрипт нужен в двух случаях: «как в системе» и страница входа,
// где пользователь ещё неизвестен (берётся тема, с которой он работал в этом браузере в прошлый раз).
(function () {
  var root = document.documentElement;
  var pref = root.getAttribute('data-theme-pref');
  try {
    if (pref) localStorage.setItem('dsp-theme', pref);
    else pref = localStorage.getItem('dsp-theme');
  } catch (e) { /* хранилище браузера закрыто: остаётся тема, заданная сервером */ }
  if (pref !== 'dark' && pref !== 'auto') return;
  var system = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  function apply() {
    root.setAttribute('data-theme', pref === 'dark' || (system && system.matches) ? 'dark' : 'light');
  }
  apply();
  if (pref === 'auto' && system && system.addEventListener) system.addEventListener('change', apply);
})();
