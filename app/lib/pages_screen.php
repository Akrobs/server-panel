<?php

/*
 * «Экран» — командный центр в реальном времени. Вкладка главной страницы (только администратор): карта мира с
 * точками по странам, откуда идут запросы к сайтам, и живая таблица источников с эвристикой и быстрой блокировкой.
 *
 * Где что считается. Помощник (helper_screen.php) читает журналы nginx за последние 15 минут, определяет страну по
 * IP своей офлайн-базой и классифицирует поведение (шквал, подбор, сканирование, бот, обычный). Панель только
 * показывает готовый разбор: ничего наружу не уходит, логи остаются на сервере. Данные тянет screen.js опросом
 * раздела ?p=screen раз в несколько секунд.
 *
 * Гео-база «IP → страна» встроена в панель и приходит с обновлениями. Если её файла вдруг нет, таблица и лента
 * работают без стран, а на карте об этом прямо сказано.
 */

/** Вкладки «Обзор / Экран» над главной. $onScreen — активна ли сейчас вкладка экрана. */
function screen_tabs($on): string
{
    $m = $on === true ? 'screen' : ($on === false ? 'overview' : (string) $on); // true и false остались от времени, когда вкладок было две
    $a = function (string $key, string $href, string $label) use ($m): string {
        return '<a class="' . ($m === $key ? 'on' : '') . '" href="' . $href . '"' . ($m === $key ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    };
    return '<div class="seg scr-tabs" role="group" aria-label="Режим главной">' . $a('overview', '?p=overview', 'Обзор')
        . $a('map', '?p=overview&amp;v=map', icon('route', 'violet', 18) . 'Карта сервера')
        . $a('screen', '?p=overview&amp;v=screen', icon('radar', 'teal', 18) . 'Экран · реальное время') . '</div>';
}

/** Проекция центров стран на карту: код страны → [x, y, название]. За пределами видимой полосы точки отбрасываем. */
function screen_geo_points(array $map): array
{
    $w = (float) $map['w'];
    $full = (float) $map['full'];
    $top = (float) $map['top'];
    $h = (float) $map['h'];
    $pts = [];
    foreach (GEO_COUNTRY as $cc => $v) {
        $x = ($v[1] + 180) / 360 * $w;
        $y = (90 - $v[0]) / 180 * $full;
        if ($y < $top || $y > $top + $h) {
            continue; // полюса за кадром
        }
        $pts[$cc] = [round($x, 1), round($y, 1), $v[2]];
    }
    return $pts;
}

/** Сетка параллелей и меридианов через 30° — тонкий фон карты. */
function screen_graticule(array $map): string
{
    $d = '';
    for ($lon = -150; $lon <= 150; $lon += 30) {
        $x = round(($lon + 180) / 360 * $map['w'], 1);
        $d .= 'M' . $x . ' ' . $map['top'] . 'V' . ($map['top'] + $map['h']);
    }
    for ($lat = 60; $lat >= -60; $lat -= 30) {
        $y = round((90 - $lat) / 180 * $map['full'], 1);
        $d .= 'M0 ' . $y . 'H' . $map['w'];
    }
    return $d;
}

/** Каркас экрана: шапка, показатели, карта с боковой колонкой и таблица. Содержимое наполняет screen.js по опросу. */
function screen_shell(): string
{
    $map = worldmap();
    $pts = screen_geo_points($map);
    $viewBox = '0 ' . $map['top'] . ' ' . $map['w'] . ' ' . $map['h'];
    $cfg = ['poll' => 5000]; // как часто опрашивать сервер, мс

    $h = '<section class="screen" id="screen">';

    // Шапка: признак живого эфира, уровень угрозы и часы.
    $h .= '<header class="scr-head">'
        . '<span class="scr-live" id="scr-live"><i></i>В эфире</span>'
        . '<span class="scr-head-t">Запросы за 15 минут <select id="scr-site" class="scr-site" aria-label="Сайт"><option value="">ко всем сайтам</option></select></span>'
        . '<span class="scr-level" id="scr-level" data-l="wait">Собираю данные</span>'
        . '<span class="scr-clock" id="scr-clock" aria-hidden="true">--:--:--</span>'
        . '</header>';

    $h .= '<div class="scr-kpis">'
        . screen_kpi('scr-hits', 'Запросов', 'за 15 минут')
        . screen_kpi('scr-ips', 'Источников', 'разных адресов')
        . screen_kpi('scr-att', 'Подозрительных', 'стоит посмотреть', 'bad')
        . screen_kpi('scr-probe', 'Проб', 'входа и уязвимостей', 'warn')
        . screen_kpi('scr-blocked', 'Заблокировано', 'адресов и подсетей', 'ok')
        . '</div>';

    // Карта рисуется всегда; готовность гео-базы сообщает помощник в каждом опросе, и скрипт по нему либо зажигает
    // точки, либо показывает подсказку, что делать. Так панель не лезет во внутренности помощника.
    $h .= '<div class="scr-main"><div class="scr-map-wrap" id="scr-map-wrap">'
        . '<svg class="scr-map" id="scr-map" viewBox="' . e($viewBox) . '" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Карта запросов по странам">'
        . '<defs><pattern id="scr-pat" width="4.6" height="4.6" patternUnits="userSpaceOnUse"><circle class="scr-patdot" cx="2.3" cy="2.3" r="1"/></pattern></defs>'
        . '<path class="scr-grat" d="' . screen_graticule($map) . '"/>'
        . '<path class="scr-land" fill="url(#scr-pat)" d="' . $map['d'] . '"/>'
        . '<g id="scr-arcs"></g><g id="scr-dots"></g><g id="scr-home"></g><g id="scr-labels"></g></svg>'
        . '<i class="scr-sweep" aria-hidden="true"></i>'
        . '<b class="scr-corner c1"></b><b class="scr-corner c2"></b><b class="scr-corner c3"></b><b class="scr-corner c4"></b>'
        . '<div class="scr-tip" id="scr-tip" hidden></div>'
        . '<div class="scr-map-legend"><span><i class="dot d-bad"></i>атака</span><span><i class="dot d-warn"></i>частые запросы</span>'
        . '<span><i class="dot d-ok"></i>обычный трафик</span><span id="scr-home-leg" hidden><i class="dot d-home"></i>ваш сервер</span></div>'
        . '<div class="scr-map-empty" id="scr-map-empty" hidden>Запросов с определяемых стран за 15 минут нет</div>'
        . '<div class="scr-map-off" id="scr-map-off" hidden>' . icon('globe', 'sky', 44)
        . '<p><b>Карта не может определить страны.</b> Гео-база входит в состав панели, но её файл не найден. '
        . 'Обновите панель: <a href="?p=settings#update">«Настройки» → «Обновление панели»</a>. Таблица источников и лента событий работают и без карты.</p></div>'
        . '</div>';

    // Справа от карты — лента последних проб; под ними во всю ширину — пульс запросов по минутам.
    $h .= '<aside class="scr-side">'
        . '<div class="scr-card scr-feed-card"><h3>Лента событий<span>входы и уязвимости</span></h3>'
        . '<ul class="scr-feed" id="scr-feed"></ul>'
        . '<div class="scr-feed-empty" id="scr-feed-empty">Проб входа и поиска уязвимостей пока нет</div></div>'
        . '</aside></div>';
    $h .= ''
        . '<div class="scr-card scr-pulse-card"><h3>Пульс запросов<span id="scr-rate"></span></h3>'
        . '<svg class="scr-pulse" id="scr-pulse" viewBox="0 0 300 84" preserveAspectRatio="none" role="img" aria-label="Запросы по минутам за 15 минут"></svg>'
        . '<div class="scr-pulse-leg"><span><i class="ln l-all"></i>все запросы</span><span><i class="ln l-bad"></i>пробы входа и уязвимостей</span><span class="scr-pulse-x">−15 мин … сейчас</span></div></div>';

    $h .= '<p class="scr-note">Страна определяется приблизительно, по базе адресов: VPN, Tor и прокси показывают страну сервера, а не человека. '
        . 'Ярлык поведения — оценка за 15 минут, а не приговор: перед блокировкой посмотрите, к каким сайтам и как часто идёт обращение. Если источник вам знаком — ваша служба, офис, проверенный клиент — отметьте его кнопкой «свой», и экран перестанет на него реагировать.</p>';
    $h .= '<div class="scr-blind" id="scr-blind" hidden></div>'; // сайты, по которым данных нет: заполняет screen.js
    $h .= '<p class="scr-note scr-warn" id="scr-cdn" hidden>Похоже, перед сайтами стоит CDN или обратный прокси: почти весь трафик идёт с одного адреса. '
        . 'Тогда в журнале виден адрес CDN, а не посетителя, и блокировать его нельзя. Настройте передачу настоящего адреса клиента (real_ip), чтобы экран показывал источники верно.</p>';

    // Выгрузка сводки: по ней разработчик подстраивает правила оценки под настоящий трафик.
    $h .= '<details class="scr-export"><summary>Экран ошибается? Выгрузите сводку для разбора</summary>'
        . '<p>Файл помогает разработчику подстроить оценку под ваш трафик. Это не журнал: в нём счётчики по источникам за 15 минут, самые частые программы-клиенты '
        . 'и адреса страниц. У адресов посетителей скрыто последнее число, параметры запросов (всё после «?») отброшены. Пароли и содержимое запросов в журналы сервера '
        . 'не попадают, поэтому в файле их нет. Файл скачивается на ваш компьютер и никуда не отправляется: передавать его или нет, решаете вы.</p>'
        . '<a class="scr-btn-link" href="?p=screen&amp;export=1" download>Скачать сводку</a></details>';

    // Управление таблицей.
    $h .= '<div class="scr-controls">'
        . '<div class="scr-seg" role="group" aria-label="Какие источники показывать">'
        . '<button type="button" class="on" data-view="bad">Подозрительные <b id="scr-n-bad">0</b></button>'
        . '<button type="button" data-view="all">Все <b id="scr-n-all">0</b></button>'
        . '<button type="button" data-view="blocks">Заблокированные <b id="scr-n-blk">0</b></button></div>'
        . '<input type="search" id="scr-q" class="scr-q" placeholder="Поиск по адресу, стране или сайту" autocomplete="off">'
        . '<select id="scr-type" class="scr-sel" aria-label="Поведение">'
        . '<option value="">Любое поведение</option><option value="flood">Шквал запросов</option><option value="brute">Подбор пароля</option>'
        . '<option value="scan">Поиск уязвимостей</option><option value="heavy">Частые запросы</option><option value="bot">Программы-клиенты</option><option value="trust">Свои адреса</option></select>'
        . '<select id="scr-sort" class="scr-sel" aria-label="Сортировка">'
        . '<option value="score">Сначала опаснее</option><option value="hits">Больше запросов</option>'
        . '<option value="rpm">Выше частота</option><option value="last">Самые свежие</option></select>'
        . '</div>';

    $h .= '<div class="scr-table-wrap"><table class="scr-table">'
        . '<thead><tr><th>Источник</th><th>Страна</th><th>Сайты</th><th class="num">Запросов</th><th>В минуту</th>'
        . '<th>Поведение</th><th class="num">Замечен</th><th></th></tr></thead><tbody id="scr-rows"></tbody></table>'
        . '<div class="scr-empty" id="scr-empty" hidden></div>'
        . '<div class="scr-empty" id="scr-loading">Собираю данные с сервера…</div>'
        . '</div>';

    $h .= '</section>';

    $h .= '<script type="application/json" id="scr-geo">' . json_encode($pts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    $h .= '<script type="application/json" id="scr-cfg">' . json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    $h .= '<script src="' . e(asset('screen.js')) . '"></script>';
    return $h;
}

/** Одна плитка показателя. */
function screen_kpi(string $id, string $label, string $sub, string $tone = ''): string
{
    return '<div class="scr-kpi zero' . ($tone ? ' t-' . $tone : '') . '">' // до первых данных плитка спокойная, без цветного акцента
        . '<b id="' . e($id) . '">—</b>'
        . '<span class="scr-kpi-l">' . e($label) . '</span>'
        . '<span class="scr-kpi-s">' . e($sub) . '</span></div>';
}

/** Опрос экрана: отдаёт разбор помощника и помечает в нём адрес самого администратора. Доступ — только администратор (см. PAGE_ROLE). */
function route_screen(): void
{
    header('Content-Type: application/json; charset=utf-8');
    if (!can('admin')) {
        http_response_code(403);
        echo json_encode(['error' => 'Недостаточно прав.'], JSON_UNESCAPED_UNICODE);
        return;
    }
    if (isset($_GET['export'])) { // сводка для разбора: файл, который владелец сам решает, кому передать
        [$rc, $out] = helper(['screen-export']);
        if ($rc !== 0 || json_decode($out) === null) {
            echo json_encode(['error' => 'Не удалось собрать сводку.', 'detail' => mb_substr(trim($out), 0, 200)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        header('Content-Disposition: attachment; filename="dewiar-ekran-' . date('Ymd-Hi') . '.json"');
        echo $out;
        return;
    }
    if (isset($_GET['detail'])) { // подробности об одном источнике: что он запрашивал
        [$rc, $out] = helper(['screen-detail', (string) $_GET['detail']]);
        echo $rc === 0 && json_decode($out) !== null ? $out : json_encode(['error' => mb_substr(trim($out), 0, 200) ?: 'Не удалось получить подробности.'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return;
    }
    $site = strtolower((string) ($_GET['site'] ?? ''));
    [$rc, $out] = helper(preg_match('/^[a-z0-9.-]{1,253}$/', $site) ? ['screen', $site] : ['screen']);
    $d = $rc === 0 ? json_decode($out, true) : null;
    if (!is_array($d)) {
        // Сырой текст ошибки человеку ничего не скажет: объясняем, что случилось и что нажать; подробность — отдельной строкой
        echo json_encode(['error' => 'Помощник панели не ответил, поэтому данных пока нет. Если панель только что обновлялась, установите обновление ещё раз: «Настройки» → «Обновление панели». Если кнопка не срабатывает, выполните на сервере команду: sudo dewiar-panel update',
            'detail' => mb_substr(trim((string) strtok(strip_tags($out), "\n")), 0, 200)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return;
    }
    $me = client_ip(); // свой адрес в таблице помечаем: заблокировать его нельзя, и это должно быть видно сразу
    foreach ($d['rows'] ?? [] as $i => $r) {
        if (($r['ip'] ?? '') === $me) {
            $d['rows'][$i]['me'] = true;
        }
    }
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}
