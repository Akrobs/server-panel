<?php
/**
 * Главная → Карта: живая схема сервера.
 *
 * Что на ней. Путь запроса слева направо: интернет → nginx → сайты → то, что их обслуживает (PHP, Apache, приложение,
 * файлы) → база данных. Ниже — цепочки своих проверок. Цвет узла — его состояние, бегущие точки — настоящие запросы
 * за последние 15 минут (чем больше запросов, тем гуще поток). Если что-то не работает, весь затронутый путь
 * подсвечивается, а первопричина пульсирует.
 *
 * Откуда данные. Ничего нового не измеряется: карта собирается из того же, что показывают «Сайты», «Службы»,
 * «Доступность» и «Экран». Связи nginx → сайт → обработчик берутся из настроек; связь с базой данных — предполагаемая
 * (панель не знает, какой сайт ходит в какую базу), поэтому она нарисована пунктиром.
 *
 * Рисует карту map.js по данным map_data(); здесь только сбор данных и каркас страницы.
 */

const MAP_SITES_MAX = 12;

/** Что обслуживает сайт: [ключ узла, название, пояснение, имя службы или '']. */
function map_backend(array $site, array $units): array
{
    $b = (string) ($site['backend'] ?? '');
    $ver = (string) ($site['php_ver'] ?? '');
    if ($ver === '' && preg_match('~php[-_]?(\d)\.?(\d)~i', $b, $m)) {
        $ver = $m[1] . '.' . $m[2];
    }
    if (($site['type'] ?? '') === 'php' || strpos($b, 'unix:') === 0 || preg_match('~^fastcgi~', $b)) {
        $unit = '';
        foreach ($units as $u) {
            if ($ver !== '' && preg_match('~php' . preg_quote($ver, '~') . '-fpm|php' . str_replace('.', '', $ver) . '-(php-)?fpm~', $u)) {
                $unit = $u;
            }
        }
        return ['php' . $ver, $ver !== '' ? 'PHP ' . $ver : 'PHP', 'выполняет код сайтов', $unit];
    }
    if (preg_match('~^https?://(127\.0\.0\.1|localhost|\[::1\]):(\d+)~', $b, $m)) {
        foreach ($units as $u) {
            if (preg_match('~^(apache2|httpd)$~', $u) && in_array((int) $m[2], [81, 8080, 8081], true)) {
                return ['apache', 'Apache', 'обслуживает сайты за nginx', $u];
            }
        }
        return ['app' . $m[2], 'Приложение :' . $m[2], 'своя программа на порту ' . $m[2], ''];
    }
    if ($b !== '') {
        return ['ext' . substr(md5($b), 0, 6), 'Внешний адрес', 'nginx передаёт запросы на другой узел', ''];
    }
    return ['files', 'Файлы', 'nginx сам отдаёт готовые файлы', ''];
}

function map_data(): array
{
    $services = [];
    foreach (helper_json_cached(['services'], 20)['data'] ?? [] as $sv) {
        $services[preg_replace('/\.service$/', '', (string) $sv['unit'])] = $sv;
    }
    $svState = function (string $unit) use ($services): array {
        $sv = $services[$unit] ?? null;
        if (!$sv) {
            return ['none', ''];
        }
        if ($sv['active'] === 'active') {
            return ['ok', 'Работает'];
        }
        return $sv['active'] === 'failed' || ($sv['enabled'] ?? '') === 'enabled' ? ['bad', $sv['active'] === 'failed' ? 'Остановилась с ошибкой' : 'Не запущена'] : ['off', 'Выключена'];
    };
    $checks = [];
    foreach (helper_json_cached(['sitecheck'], 20)['data'] ?? [] as $x) {
        $checks[$x['domain']] = $x;
    }
    $traffic = [];
    $window = 900;
    if (can('admin')) { // журналы посещений читает «Экран»; он доступен администратору
        $scr = helper_json_cached(['screen'], 30)['data'] ?? [];
        $window = (int) ($scr['window'] ?? 900);
        foreach ($scr['sites'] ?? [] as $s) {
            $traffic[(string) $s['d']] = [(int) $s['hits'], (int) $s['bad']];
        }
    }
    $nodes = [];
    $edges = [];
    $rank = ['bad' => 0, 'warn' => 1, 'ok' => 2, 'none' => 3];
    $sites = [];
    foreach (helper_json_cached(['sites'], 120)['data'] ?? [] as $s) {
        $d = (string) $s['domain'];
        if ($d === '' || $d[0] === '*') {
            continue;
        }
        $c = $checks[$d] ?? null;
        $sites[] = ['d' => $d, 'site' => $s, 'state' => $c['state'] ?? 'none', 'text' => $c['text'] ?? 'Ещё не проверялся', 'c' => $c, 'hits' => $traffic[$d][0] ?? 0, 'bad' => $traffic[$d][1] ?? 0];
    }
    usort($sites, function ($a, $b) use ($rank) {
        return [$rank[$a['state']], -$a['hits'], $a['d']] <=> [$rank[$b['state']], -$b['hits'], $b['d']];
    });
    $shown = array_slice($sites, 0, count($sites) > MAP_SITES_MAX ? MAP_SITES_MAX - 1 : MAP_SITES_MAX);
    $rest = array_slice($sites, count($shown));
    $total = array_sum(array_column($sites, 'hits'));

    [$ngSt, $ngText] = $svState('nginx');
    $nodes[] = ['id' => 'net', 'layer' => 0, 'kind' => 'net', 'label' => 'Интернет', 'sub' => $traffic ? number_format($total, 0, ',', ' ') . ' запр.' : 'посетители', 'state' => 'ok',
        'info' => [['Что это', 'Посетители и программы, которые обращаются к вашим сайтам.'], ['Запросов за ' . round($window / 60) . ' минут', $traffic ? number_format($total, 0, ',', ' ') : 'нет данных']],
        'href' => can('admin') ? '?p=overview&v=screen' : '', 'link' => 'Открыть «Экран»'];
    $nodes[] = ['id' => 'nginx', 'layer' => 1, 'kind' => 'service', 'label' => 'nginx', 'sub' => 'принимает запросы', 'state' => $ngSt === 'none' ? 'ok' : $ngSt,
        'info' => [['Что это', 'Веб-сервер: принимает каждый запрос и передаёт его нужному сайту.'], ['Состояние', $ngText ?: 'Работает'], ['Сайтов', (string) count($sites)]],
        'href' => '?p=services', 'link' => 'Открыть «Службы»', 'ask' => $ngSt === 'bad' ? 'Служба nginx не работает. Посмотри её состояние и журнал и скажи, в чём причина и что сделать.' : ''];
    $edges[] = ['from' => 'net', 'to' => 'nginx', 'kind' => 'flow', 'w' => $total, 'state' => $ngSt === 'bad' ? 'bad' : 'ok'];

    $back = [];
    $units = array_keys($services);
    $attach = function (string $from, array $site, int $hits, string $state) use (&$back, &$edges, $units): void {
        [$key, $label, $sub, $unit] = map_backend($site, $units);
        $back[$key] = ($back[$key] ?? ['label' => $label, 'sub' => $sub, 'unit' => $unit, 'sites' => 0, 'hits' => 0]);
        $back[$key]['sites']++;
        $back[$key]['hits'] += $hits;
        foreach ($edges as $i => $e) {
            if ($e['from'] === $from && $e['to'] === 'b:' . $key) {
                $edges[$i]['w'] += $hits;
                return;
            }
        }
        $edges[] = ['from' => $from, 'to' => 'b:' . $key, 'kind' => 'flow', 'w' => $hits, 'state' => 'ok'];
    };
    foreach ($shown as $s) {
        $c = $s['c'];
        $info = [['Состояние', $s['text']]];
        if ($c) {
            $info[] = ['Последний ответ', $c['code'] ? 'код ' . $c['code'] . ', ' . number_format((float) $c['ms'], 0, ',', ' ') . ' мс' : 'нет ответа'];
            $info[] = ['Работал за сутки', ($c['uptime'] >= 99.95 ? '100' : number_format((float) $c['uptime'], 1, ',', '')) . '%'];
        }
        if ($traffic) {
            $info[] = ['Запросов за ' . round($window / 60) . ' минут', number_format($s['hits'], 0, ',', ' ') . ($s['bad'] ? ', из них с ошибкой ' . number_format($s['bad'], 0, ',', ' ') : '')];
        }
        $info[] = ['Обслуживает', map_backend($s['site'], $units)[1]];
        $nodes[] = ['id' => 's:' . $s['d'], 'layer' => 2, 'kind' => 'site', 'label' => $s['d'], 'sub' => $s['state'] === 'ok' ? ($s['hits'] ? number_format($s['hits'], 0, ',', ' ') . ' запр.' : '') : $s['text'], 'state' => $s['state'],
            'info' => $info, 'href' => '?p=site&d=' . rawurlencode($s['d']), 'link' => 'Открыть сайт в панели',
            'ask' => $s['state'] === 'bad' || $s['state'] === 'warn' ? 'Сайт ' . $s['d'] . ': ' . mb_strtolower($s['text']) . '. Посмотри журналы ошибок этого сайта и состояние служб и скажи, в чём причина и что сделать.' : ''];
        $edges[] = ['from' => 'nginx', 'to' => 's:' . $s['d'], 'kind' => 'flow', 'w' => $s['hits'], 'state' => $s['state'] === 'bad' ? 'bad' : 'ok'];
        $attach('s:' . $s['d'], $s['site'], $s['hits'], $s['state']);
    }
    if ($rest) {
        $worst = 'ok';
        $hits = 0;
        foreach ($rest as $s) {
            $worst = $rank[$s['state']] < $rank[$worst] ? $s['state'] : $worst;
            $hits += $s['hits'];
        }
        $nodes[] = ['id' => 'more', 'layer' => 2, 'kind' => 'group', 'label' => 'ещё ' . count($rest) . ' ' . plural_ru(count($rest), 'сайт', 'сайта', 'сайтов'), 'sub' => $hits ? number_format($hits, 0, ',', ' ') . ' запр.' : 'без замечаний', 'state' => $worst === 'none' ? 'ok' : $worst,
            'info' => [['Что это', 'Сайты, которые не поместились на карту. Первыми показаны сайты с замечаниями и самые посещаемые.'], ['Сайты', implode(', ', array_slice(array_column($rest, 'd'), 0, 40)) . (count($rest) > 40 ? ' и другие' : '')]],
            'href' => '?p=checks', 'link' => 'Открыть «Доступность»'];
        $edges[] = ['from' => 'nginx', 'to' => 'more', 'kind' => 'flow', 'w' => $hits, 'state' => 'ok'];
        foreach ($rest as $s) {
            $attach('more', $s['site'], $s['hits'], $s['state']);
        }
    }
    $dbUnit = '';
    foreach (['mariadb', 'mysql', 'mysqld', 'postgresql'] as $u) {
        if (isset($services[$u]) && $svState($u)[0] !== 'off') {
            $dbUnit = $dbUnit ?: $u;
        }
    }
    foreach ($back as $key => $b) {
        [$st, $text] = $b['unit'] !== '' ? $svState($b['unit']) : ['ok', ''];
        $st = $st === 'none' || $st === 'off' ? 'ok' : $st;
        $nodes[] = ['id' => 'b:' . $key, 'layer' => 3, 'kind' => 'backend', 'label' => $b['label'], 'sub' => $b['sites'] . ' ' . plural_ru($b['sites'], 'сайт', 'сайта', 'сайтов'), 'state' => $st,
            'info' => array_values(array_filter([['Что это', mb_strtoupper(mb_substr($b['sub'], 0, 1)) . mb_substr($b['sub'], 1) . '.'], $b['unit'] !== '' ? ['Служба', $b['unit'] . ': ' . mb_strtolower($text)] : null, ['Сайтов через этот узел', (string) $b['sites']]])),
            'href' => $b['unit'] !== '' ? '?p=services' : '', 'link' => 'Открыть «Службы»',
            'ask' => $st === 'bad' ? 'Служба ' . $b['unit'] . ' не работает, из-за этого страдают сайты. Посмотри её состояние и журнал и скажи, в чём причина и что сделать.' : ''];
        if ($st === 'bad') { // обработчик не работает: весь путь к нему затронут
            foreach ($edges as $i => $e) {
                if ($e['to'] === 'b:' . $key) {
                    $edges[$i]['state'] = 'bad';
                    foreach ($edges as $j => $e2) {
                        $edges[$j]['state'] = $e2['to'] === $e['from'] ? 'bad' : $edges[$j]['state'];
                    }
                }
            }
        }
        if ($dbUnit !== '' && preg_match('/^(php|apache)/', (string) $key)) {
            $edges[] = ['from' => 'b:' . $key, 'to' => 'db', 'kind' => 'maybe', 'w' => 0, 'state' => 'ok'];
        }
    }
    if ($dbUnit !== '') {
        [$st, $text] = $svState($dbUnit);
        $nodes[] = ['id' => 'db', 'layer' => 4, 'kind' => 'db', 'label' => ['mariadb' => 'MariaDB', 'mysql' => 'MySQL', 'mysqld' => 'MySQL', 'postgresql' => 'PostgreSQL'][$dbUnit], 'sub' => 'база данных', 'state' => $st,
            'info' => [['Что это', 'Хранит данные сайтов. Связь с ней нарисована пунктиром: панель не знает, какой именно сайт к ней обращается.'], ['Состояние', $text]],
            'href' => '?p=databases', 'link' => 'Открыть «Базы данных»', 'ask' => $st === 'bad' ? 'База данных ' . $dbUnit . ' не работает. Посмотри её состояние и журнал и скажи, в чём причина и что сделать.' : ''];
        if ($st === 'bad') {
            foreach ($edges as $i => $e) {
                $edges[$i]['state'] = $e['to'] === 'db' ? 'bad' : $e['state'];
            }
        }
    }
    // Свои проверки: отдельная полоса, слева то, от чего зависят
    $own = array_values(array_filter(helper_json_cached(['own-list'], 20)['data']['checks'] ?? [], function ($c) {
        return $c['on'];
    }));
    $byName = [];
    foreach ($own as $c) {
        $byName[$c['id']] = $c;
    }
    foreach ($own as $c) {
        $st = ['ok' => 'ok', 'warn' => 'warn', 'bad' => 'bad', 'wait' => 'wait', 'new' => 'none'][$c['state']] ?? 'none';
        $nodes[] = ['id' => 'c:' . $c['id'], 'layer' => (int) $c['depth'], 'band' => 'checks', 'kind' => 'check', 'label' => $c['name'], 'sub' => $st === 'ok' ? ($c['ms'] . ' мс') : ($st === 'wait' ? 'ждёт' : ($st === 'bad' ? 'не проходит' : '')), 'state' => $st,
            'info' => array_values(array_filter([['Состояние', $c['state'] === 'wait' ? str_replace('Ждёт: ', 'Ждёт, пока не проходит ', $c['state_text']) : $c['state_text']], ['Что проверяется', $c['kind'] === 'tcp' ? 'порт принимает соединения' : 'адрес отвечает ожидаемым кодом' . ($c['text'] !== '' ? ' и текстом' : '')],
                $c['after_names'] ? ['Зависит от', implode(', ', $c['after_names'])] : null, $c['uptime'] !== null ? ['Проходила за сутки', ($c['uptime'] >= 99.95 ? '100' : number_format((float) $c['uptime'], 1, ',', '')) . '%'] : null])),
            'href' => '?p=checks#own', 'link' => 'Открыть «Свои проверки»',
            'ask' => $st === 'bad' ? 'Своя проверка «' . $c['name'] . '» не проходит: ' . mb_strtolower($c['state_text']) . '. Посмотри, запущена ли эта служба и что в её журнале, и скажи, что сделать.' : ''];
        foreach ($c['after'] as $p) {
            if (isset($byName[$p])) {
                $edges[] = ['from' => 'c:' . $p, 'to' => 'c:' . $c['id'], 'kind' => 'dep', 'w' => 0, 'state' => in_array($byName[$p]['state'], ['bad', 'wait'], true) ? 'bad' : 'ok'];
            }
        }
    }
    $bad = count(array_filter($nodes, function ($n) {
        return $n['state'] === 'bad';
    }));
    $roots = []; // первопричины: неработающие службы; сайты за ними — уже следствие
    foreach ($nodes as $n) {
        if ($n['state'] === 'bad' && in_array($n['kind'], ['service', 'backend', 'db'], true)) {
            $roots[] = $n['label'];
        }
    }
    return ['nodes' => $nodes, 'edges' => $edges, 'time' => time(), 'window' => $window, 'traffic' => (bool) $traffic, 'bad' => $bad, 'roots' => $roots,
        'ai' => can('admin') && function_exists('page_ai'), 'layers' => ['Интернет', 'Веб-сервер', 'Сайты', 'Обработка', 'Данные']];
}

function map_shell(): string
{
    return '<section class="panel map-wrap"><div class="map-head"><p class="map-lead">Путь запроса слева направо: интернет → nginx → сайты → то, что их обслуживает → база данных. '
        . 'Точки — настоящие запросы за последние 15 минут. Нажмите на любой узел, чтобы узнать подробности. <a href="?p=help#map">Как читать карту</a></p>'
        . '<p class="map-sum" id="map-sum" aria-live="polite"></p></div>'
        . '<div class="map-scroll"><svg class="map" id="map" role="img" aria-label="Карта сервера" data-url="?p=overview&amp;v=map&amp;op=data"></svg></div>'
        . '<ul class="map-legend"><li><i class="ok"></i>работает</li><li><i class="warn"></i>есть замечание</li><li><i class="bad"></i>не работает</li><li><i class="wait"></i>ждёт первопричину</li>'
        . '<li><i class="line"></i>связь из настроек</li><li><i class="line maybe"></i>предполагаемая связь</li></ul></section>'
        . '<aside class="panel map-info" id="map-info" hidden></aside>'
        . '<noscript><p class="alert">Карта рисуется скриптом: включите JavaScript.</p></noscript><script src="' . e(asset('map.js')) . '" defer></script>';
}
