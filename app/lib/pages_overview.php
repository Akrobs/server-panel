<?php
declare(strict_types=1);

/**
 * Страницы: главная, первые шаги на чистом сервере, компоненты.
 */

/* ---------- Обзор ---------- */

/** «Первые шаги» на чистом сервере: чего не хватает для сайтов на PHP и баз данных, с кнопками установки. */
function stack_block(): string
{
    if (!can('admin')) {
        return '';
    }
    $st = helper_json_cached(['stack-state'], 86400)['data'] ?? null; // всё установлено: перепроверять раз в сутки достаточно
    if ($st && !($st['php'] && $st['db'])) {
        $st = helper_json_cached(['stack-state'], 300)['data'] ?? null;
    }
    if (!$st || ($st['php'] && $st['db'])) {
        return '';
    }
    $h = '<section class="panel" id="first-steps"><h2>Первые шаги</h2><p class="muted">На сервере пока нет части программ, которые нужны обычному сайту. Ставятся они из хранилища системы, одной кнопкой.</p>';
    if (!$st['php']) {
        $h .= '<div class="notice"><span><b>PHP для сайтов не установлен.</b> Без него можно создавать только простые сайты из файлов и сайты-прокси. WordPress и другим движкам нужен PHP.</span>'
            . ($st['apt'] ? action_btn('primary', 'sec_stack', 'php', 'Установить PHP', 'Установка PHP для сайтов', 'Будут установлены PHP-FPM и модули, нужные большинству сайтов: mysql, curl, gd, mbstring, xml, zip, intl. Занимает 1–2 минуты. Работающие сайты не затрагиваются.') : '') . '</div>';
    }
    if (!$st['db']) {
        $h .= '<div class="notice"><span><b>Базы данных нет.</b> MariaDB нужна сайтам на WordPress и большинству других движков.</span>'
            . ($st['apt'] ? action_btn('primary', 'sec_stack', 'db', 'Установить MariaDB', 'Установка MariaDB', 'Будет установлена база данных MariaDB из хранилища системы. Она принимает подключения только с самого сервера. Занимает 1–2 минуты.') : '') . '</div>';
    }
    return $h . '</section>';
}

/* ---------- Компоненты сервера ---------- */

function page_components(): void
{
    $res = helper_json(['components']);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Компоненты', 'components', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    if (!$d['apt']) {
        echo '<p class="alert">На этой системе нет apt: панель показывает, чего не хватает, но поставить сама не может. Установите недостающее средствами системы.</p>';
    }
    $missing = count(array_filter($d['items'], function ($c) {
        return !$c['on'];
    }));
    echo '<section class="panel"><table class="comp-table"><thead><tr><th>Компонент</th><th>Для чего нужен</th><th>Состояние</th><th></th></tr></thead><tbody>';
    usort($d['items'], function ($a, $b) {
        return $a['on'] <=> $b['on'];
    });
    foreach ($d['items'] as $c) {
        $btn = '';
        if (!$c['on']) {
            if ($c['install']) {
                $btn = action_btn('primary', 'sec_component', $c['id'], 'Установить', 'Установить: ' . $c['title'],
                    'Компонент «' . $c['title'] . '» будет установлен' . ($c['size'] !== '' ? ' (' . $c['size'] . ')' : '') . '. Работающие сайты не затрагиваются.');
            } elseif ($c['action'] !== '') {
                $btn = action_btn('primary', $c['action'], '', 'Установить', 'Установить: ' . $c['title'], 'Компонент «' . $c['title'] . '» будет установлен. Работающие сайты не затрагиваются.');
            } elseif ($c['link'] !== '') {
                $btn = '<a class="btn" href="' . e($c['link']) . '">Включить в разделе</a>';
            }
        }
        echo '<tr><td><b>' . e($c['title']) . '</b></td><td class="muted">' . e($c['why']) . '</td><td><span class="badge ' . ($c['on'] ? 'ok' : 'none') . '">' . ($c['on'] ? 'Установлен' : 'Нет') . '</span></td><td class="right">' . $btn . '</td></tr>';
    }
    echo '</tbody></table></section>';
    layout('Компоненты', 'components', (string) ob_get_clean(), $missing ? 'Программы, на которые опираются разделы панели. Недостающее ставится кнопкой, без терминала.' : 'Всё, на что опираются разделы панели, установлено.');
}

function page_overview(): void
{
    // «Экран» — командный центр в реальном времени. Отдельная вкладка той же главной, только для администратора.
    // Ветка стоит до тяжёлых запросов к помощнику ниже: в режиме экрана они не нужны, страница открывается мгновенно.
    if (($_GET['v'] ?? '') === 'map') { // «Карта»: живая схема сервера, см. pages_map.php
        if (($_GET['op'] ?? '') === 'data') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(map_data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        layout('Карта сервера', 'overview', (can('admin') ? screen_tabs('map') : '') . map_shell());
        return;
    }
    if (can('admin') && ($_GET['v'] ?? '') === 'screen') {
        layout('Экран', 'overview', screen_tabs(true) . screen_shell());
        return;
    }

    $ranges = ['1h' => [3600, '1 час'], '24h' => [86400, '24 часа'], '7d' => [604800, '7 дней']];
    $rk = isset($ranges[$_GET['r'] ?? '']) ? (string) $_GET['r'] : '24h';
    $range = $ranges[$rk][0];
    $s = sys_stats();
    $rows = metrics_load($range);
    $last = $rows ? end($rows) : null;
    $cpuNow = ($last && time() - $last[0] < 180) ? $last[1] / 100 : min(1, $s['load'][0] / $s['cpus']);
    $sites = helper_json(['sites']);
    $services = helper_json(['services']);

    $sec = helper_json_cached(['security'], 600);
    $certUrgent = 0;
    foreach ($sites['data'] ?? [] as $site) {
        $certUrgent += in_array(cert_state($site)[0], ['bad', 'warn'], true) ? 1 : 0;
    }
    [$secBad, $secWarn] = isset($sec['data']) ? security_counts($sec['data']) : [0, 0];
    $aud = helper_json_cached(['sec-audit'], 600);
    if (isset($aud['data'])) {
        foreach (sec_checks($aud['data'], $sec['data'] ?? [], helper_json_cached(['iso'], 600)['data'] ?? []) as $ch) {
            if (!in_array($ch[4] ?? '', ['vuln'], true)) { // уязвимости уже посчитаны выше
                $secBad += $ch[0] === 'bad' ? 1 : 0;
                $secWarn += $ch[0] === 'warn' ? 1 : 0;
            }
        }
    }
    $upd = count($sec['data']['updates']['web'] ?? []);
    $down = 0;
    foreach ($services['data'] ?? [] as $sv) {
        $down += svc_state($sv)[0] === 'bad' ? 1 : 0;
    }
    $h = (int) date('G');
    $hello = $h < 5 ? 'Доброй ночи' : ($h < 12 ? 'Доброе утро' : ($h < 18 ? 'Добрый день' : 'Добрый вечер'));
    $tiles = [
        ['?p=ai', 'ai', 'violet', 'ИИ-помощник', 'спросить или поручить', 0, ''],
        ['?p=domains', 'sites', 'blue', 'Сайты', 'всего: ' . count($sites['data'] ?? []), 0, ''],
        ['?p=ssl', 'lock', 'green', 'Сертификаты', 'SSL и продление', $certUrgent, 'требуют внимания'],
        ['?p=analytics', 'stats', 'teal', 'Аналитика', 'посещения сайтов', 0, ''],
        ['?p=databases', 'db', 'violet', 'Данные', 'базы и копии', 0, ''],
        ['?p=mail', 'mail', 'sky', 'Почта', 'очередь и ящики', 0, ''],
        ['?p=services', 'server', 'orange', 'Сервер', 'службы и процессы', $down, 'остановлено'],
        ['?p=tools', 'tools', 'amber', 'Инструменты', 'сеть, скорость, почта', 0, ''],
        ['?p=security', 'shield', 'rose', 'Безопасность', 'защита сервера', $secBad + $secWarn, 'требуют внимания'],
        ['?p=settings', 'settings', 'violet', 'Настройки', 'панель и оповещения', 0, ''],
    ];
    $allowed = [];
    foreach (nav_groups() as $grp) {
        foreach (array_keys($grp[3]) as $id) {
            $allowed[explode('-', (string) $id)[0]] = true;
        }
    }
    $tiles = array_values(array_filter($tiles, function ($t) use ($allowed) {
        return isset($allowed[substr($t[0], 3)]);
    }));

    ob_start();
    $pu = helper_json_cached(['panel-update-check'], 21600);
    if (!empty($pu['data']['latest']) && version_compare($pu['data']['latest'], DSP_VERSION, '>')) {
        echo '<p class="banner">Доступна новая версия панели: <b>' . e($pu['data']['latest']) . '</b>. <a href="?p=settings#update">Обновить в один клик</a></p>';
    }
    if (can('admin')) {
        echo screen_tabs(false);
    }
    echo stack_block();
    echo '<button type="button" class="home-search" id="home-search">' . icon('search', 'teal', 22) . '<span>Найти раздел, настройку или домен…</span><kbd>Ctrl K</kbd></button>';
    echo '<p class="today">' . e($s['host']) . ' · работает ' . e(fmt_uptime($s['uptime'])) . '</p>';
    echo '<div class="tiles">';
    foreach ($tiles as $i => $t) {
        $alert = $t[6] !== '' && $t[5] > 0;
        echo '<a class="tile" href="' . $t[0] . '"><span class="tile-ico">' . icon($t[1], $t[2], 52)
            . ($alert ? '<b class="tile-badge" title="' . e($t[6]) . '">' . (int) $t[5] . '</b>' : '') . '</span>'
            . '<span class="tile-name">' . e($t[3]) . '</span><span class="tile-sub">' . e($alert ? $t[5] . ' ' . $t[6] : $t[4]) . '</span></a>';
    }
    echo '</div>';

    $temp = cpu_temp();
    $gpus = gpu_stats();
    echo '<div class="stats gauges">';
    echo gauge('Процессор', (float) $cpuNow, 'нагрузка ' . number_format((float) $s['load'][0], 2, ',', '') . ' при ' . $s['cpus'] . ' ядрах', $temp !== null ? 'температура ' . $temp . ' °C' : '');
    echo gauge('Оперативная память', $s['mem_total'] ? $s['mem_used'] / $s['mem_total'] : 0, 'занято ' . fmt_bytes((float) $s['mem_used']) . ' из ' . fmt_bytes((float) $s['mem_total']));
    echo gauge('Диск (системный раздел)', $s['disk_total'] ? $s['disk_used'] / $s['disk_total'] : 0, 'занято ' . fmt_bytes($s['disk_used']) . ' из ' . fmt_bytes($s['disk_total']));
    foreach ($gpus as $i => $g) {
        echo gauge('Видеокарта' . (count($gpus) > 1 ? ' ' . ($i + 1) : '') . ': ' . $g['name'], $g['util'] / 100,
            'видеопамять ' . fmt_bytes($g['mem_used']) . ' из ' . fmt_bytes($g['mem_total']),
            trim(($g['temp'] !== null ? $g['temp'] . ' °C' : '') . ($g['power'] !== null ? ' · ' . round($g['power']) . ' Вт' : ''), ' ·'));
    }
    echo '</div>';

    echo '<div class="toolbar" id="charts"><h2 class="grow">Нагрузка за период</h2><div class="seg" role="group" aria-label="Период">';
    foreach ($ranges as $k => $r) {
        echo '<a href="?p=overview&amp;r=' . $k . '"' . ($k === $rk ? ' class="on" aria-current="true"' : '') . '>' . $r[1] . '</a>';
    }
    echo '</div></div><div class="charts">';
    echo chart_card('Процессор', $rows, [['col' => 1, 'label' => 'Процессор', 'color' => CHART_C1]], 'pct', $range);
    echo chart_card('Оперативная память', $rows, [['col' => 2, 'label' => 'Память', 'color' => CHART_C1]], 'pct', $range);
    echo chart_card('Средняя нагрузка', $rows, [['col' => 3, 'label' => 'Нагрузка', 'color' => CHART_C1]], 'num', $range);
    echo chart_card('Сеть', $rows, [['col' => 4, 'label' => 'Входящий', 'color' => CHART_C1], ['col' => 5, 'label' => 'Исходящий', 'color' => CHART_C2]], 'rate', $range);
    if ($last && isset($last[6]) && $last[6] >= 0) {
        $gr = array_values(array_filter($rows, function ($r) {
            return isset($r[6]) && $r[6] >= 0;
        }));
        echo chart_card('Видеокарта', $gr, [['col' => 6, 'label' => 'Загрузка', 'color' => CHART_C1], ['col' => 7, 'label' => 'Видеопамять', 'color' => CHART_C2]], 'pct', $range);
    }
    echo '</div><div class="two">';

    echo '<section class="panel"><h2>Сертификаты</h2>';
    if (isset($sites['error'])) {
        echo '<p class="alert">' . nl2br(e($sites['error'])) . '</p>';
    } else {
        $cnt = ['ok' => 0, 'warn' => 0, 'bad' => 0, 'none' => 0];
        $urgent = [];
        $seenCert = [];
        foreach ($sites['data'] as $site) {
            $st = cert_state($site);
            $g = (string) ($site['group'] ?? '');
            if ($g !== '' && isset($seenCert[$g])) {
                continue; // общий сертификат считаем один раз
            }
            $seenCert[$g] = true;
            $cnt[$st[0]]++;
            if ($st[0] === 'bad' || $st[0] === 'warn') {
                $urgent[] = [$g !== '' && !empty($site['shared']) ? cert_label($site) . ' · общий для ' . (count($site['shared']) + 1) . ' сайтов' : $site['domain'], $st];
            }
        }
        $total = max(1, count($sites['data']));
        $names = ['ok' => 'В порядке', 'warn' => 'Скоро истекают', 'bad' => 'Срочно', 'none' => 'Без SSL'];
        echo '<div class="dist" role="img" aria-label="Распределение сертификатов по состоянию">';
        foreach ($cnt as $k => $n) {
            if ($n > 0) {
                echo '<i class="' . $k . '" style="flex:' . $n . '" title="' . $names[$k] . ': ' . $n . '"></i>';
            }
        }
        echo '</div><div class="legend">';
        foreach ($cnt as $k => $n) {
            echo '<span><i class="sw ' . $k . '"></i>' . $names[$k] . ': <b>' . $n . '</b></span>';
        }
        echo '</div>';
        if ($urgent) {
            echo '<ul class="list">';
            foreach ($urgent as $u) {
                echo '<li><span>' . e($u[0]) . '</span><span class="badge ' . $u[1][0] . '">' . e($u[1][1]) . '</span></li>';
            }
            echo '</ul><p><a class="btn primary" href="?p=ssl">Перейти к продлению</a></p>';
        }
    }
    echo '</section>';

    echo '<section class="panel"><h2>Службы</h2>';
    if (isset($services['error'])) {
        echo '<p class="alert">' . nl2br(e($services['error'])) . '</p>';
    } else {
        echo '<ul class="list">';
        foreach ($services['data'] as $sv) {
            $ss = svc_state($sv);
            echo '<li><span>' . e(preg_replace('/\.service$/', '', $sv['unit'])) . '</span><span class="badge ' . $ss[0] . '">' . $ss[1] . '</span></li>';
        }
        echo '</ul>';
    }
    echo '</section></div>';
    layout($hello . ', ' . $_SESSION['user'], 'overview', (string) ob_get_clean());
}
