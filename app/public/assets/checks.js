/* Сайты → Доступность → Свои проверки: форма показывает только поля выбранного вида и умеет заполняться из готовых вариантов. */
(function () {
  var form = document.querySelector('#own-form form');
  if (!form) { return; }
  var kind = document.getElementById('own-kind'), method = document.getElementById('own-method'), preset = document.getElementById('own-preset');
  var body = '{"model":"ИМЯ_МОДЕЛИ","messages":[{"role":"user","content":"ping"}],"max_tokens":5}';
  var PRESETS = [
    ['n8n', { kind: 'http', url: 'http://127.0.0.1:5678/healthz', codes: '200', text: '"status":"ok"' }],
    ['Qdrant', { kind: 'http', url: 'http://127.0.0.1:6333/readyz', codes: '200' }],
    ['Neo4j', { kind: 'http', url: 'http://127.0.0.1:7474/', codes: '200', text: 'neo4j_version' }],
    ['Ollama: служба и список моделей', { name: 'Ollama', kind: 'http', url: 'http://127.0.0.1:11434/api/tags', codes: '200', text: '"models"' }],
    ['vLLM или другой сервер с интерфейсом OpenAI', { name: 'Модель', kind: 'http', url: 'http://127.0.0.1:8000/v1/models', codes: '200', text: '"data"' }],
    ['Модель отвечает на вопрос', { name: 'Модель отвечает', kind: 'http', url: 'http://127.0.0.1:11434/v1/chat/completions', method: 'POST', body: body, codes: '200', text: '"choices"', timeout: '30' }],
    ['PostgreSQL', { kind: 'tcp', host: '127.0.0.1', port: '5432' }],
    ['MySQL или MariaDB', { name: 'База данных', kind: 'tcp', host: '127.0.0.1', port: '3306' }],
    ['Redis', { kind: 'tcp', host: '127.0.0.1', port: '6379' }]
  ];

  function show() {
    form.querySelectorAll('[data-own]').forEach(function (el) { el.hidden = el.getAttribute('data-own') !== kind.value; });
    var post = form.querySelector('[data-own-post]');
    if (post) { post.hidden = method.value !== 'POST'; }
  }
  kind.addEventListener('change', show);
  method.addEventListener('change', show);
  show();

  if (preset) {
    PRESETS.forEach(function (p, i) {
      var o = document.createElement('option');
      o.value = String(i);
      o.textContent = p[0];
      preset.appendChild(o);
    });
    preset.addEventListener('change', function () {
      var p = PRESETS[+preset.value];
      if (preset.value === '' || !p) { return; }
      var v = { name: p[0], method: 'GET', body: '', url: '', codes: '', text: '', host: '', port: '', timeout: '10' };
      Object.keys(p[1]).forEach(function (k) { v[k] = p[1][k]; });
      Object.keys(v).forEach(function (k) {
        var el = form.elements[k];
        if (el) { el.value = v[k]; }
      });
      show();
    });
  }
})();
