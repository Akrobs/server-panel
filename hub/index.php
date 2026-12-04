<?php
// Dewiar Hub — кабинет владельца: обращения пользователей панели, ответы, выгрузка пакетов.
declare(strict_types=1);
require __DIR__ . '/lib/hub.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'");

// Если рядом лежит site-auth.php, вход в центр идёт через вход самого сайта и отдельный пароль не нужен.
// Файл подключается здесь, а не внутри функции: вход сайта рассчитывает на глобальные переменные.
$siteAuth = is_file(__DIR__ . '/site-auth.php') ? (bool) require __DIR__ . '/site-auth.php' : null;
$first = hub_init();

// Страховка от потери данных: после ответа, не задерживая его, центр при необходимости отправляет копию данных в Telegram.
register_shutdown_function(function () {
    if (function_exists('session_write_close')) {
        @session_write_close();
    }
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    hub_backup_auto();
});
if ($siteAuth === null) {
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('dewiarhub');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
    session_start();
} else {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    @unlink(hub_dir() . '/ADMIN-PASSWORD.php'); // отдельный пароль в этом режиме не используется
}
define('HUB_SITE_AUTH', $siteAuth !== null);
// Кому выдана форма: в режиме входа через сайт — пользователю сайта, иначе — сессии кабинета.
$who = HUB_SITE_AUTH ? 'site:' . (function_exists('getCurrentUser') ? (string) (getCurrentUser()['id'] ?? '') : '') : 'own:' . (empty($_SESSION['hub_admin']) ? 'guest' : session_id());
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$csrfOk = $post && hub_csrf_ok($who, (string) ($_POST['csrf'] ?? ''));
define('HUB_CSRF', hub_csrf_token($who));
define('HUB_FORM_REJECTED', $post && !$csrfOk);
$csrf = '<input type="hidden" name="csrf" value="' . HUB_CSRF . '">';

function hub_page(string $title, string $body, bool $nav = true): void
{
    ?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<?php $hubWait = $nav ? hub_counts()['wait'] : 0; ?><title><?= ($hubWait ? '(' . $hubWait . ') ' : '') . hub_h($title) ?> — Dewiar Hub</title>
<link rel="icon" href="favicon.ico" sizes="any">
<link rel="stylesheet" href="style.css?v=<?= (int) @filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>
<header class="top">
  <a class="brand" href="index.php"><svg class="mark" viewBox="4 4 24 24" aria-hidden="true"><rect x="4" y="4" width="24" height="24" rx="5.5" fill="#141414"/><path fill="#fff" d="M8.500 8.500H14.800V12.500H12.500V19.700H19.700V12.500H17.500V8.500H23.500V23.500H8.500Z"/></svg> Dewiar Hub</a>
  <?php if ($nav): $cur = (string) ($_GET['v'] ?? ''); $cur = $cur === 'write' ? 'devices' : (in_array($cur, ['devices', 'licenses', 'settings'], true) ? $cur : ''); ?><nav>
  <?php foreach (['' => 'Обращения', 'devices' => 'Устройства', 'licenses' => 'Лицензии', 'storage' => 'Данные', 'settings' => 'Настройки'] as $k => $name): ?><a href="index.php<?= $k !== '' ? '?v=' . $k : '' ?>"<?= $k === $cur ? ' class="on" aria-current="page"' : '' ?>><?= $name ?><?= $k === '' && $hubWait ? ' <i class="count" title="Ждут вашего ответа">' . $hubWait . '</i>' : '' ?></a><?php endforeach; ?>
  <?php if (HUB_SITE_AUTH): ?><a class="btn" href="/dashboard">← На сайт</a><?php else: ?>
  <form method="post" action="index.php?v=logout"><input type="hidden" name="csrf" value="<?= HUB_CSRF ?>"><button class="btn" type="submit">Выйти</button></form><?php endif; ?></nav><?php endif; ?>
</header>
<main>
<h1><?= hub_h($title) ?></h1>
<?php if (HUB_FORM_REJECTED && $nav): ?><p class="alert">Форма не принята: страница устарела. Обновите страницу и повторите.</p><?php endif; ?>
<?= $body ?>
</main>
</body>
</html><?php
    exit;
}

/* ---------- Первый запуск и вход ---------- */

if ($siteAuth === false) {
    http_response_code(403);
    hub_page('Нет доступа', '<p class="alert">Центр обращений доступен только суперадминистратору сайта.</p><p><a class="btn" href="/dashboard">← На сайт</a></p>', false);
}
if ($first && !HUB_SITE_AUTH) {
    hub_page('Центр обращений создан', '<section class="panel"><p class="ok">Готово: центр обращений работает.</p>'
        . '<p>Пароль администратора создан автоматически и записан в файл на сервере:</p><p class="mono">data/ADMIN-PASSWORD.php</p>'
        . '<p>Откройте этот файл по FTP (в браузере он не показывается), запомните пароль и удалите файл. Затем <a href="index.php">войдите</a>.</p></section>', false);
}

$view = (string) ($_GET['v'] ?? '');
if ($view === 'logout' && $csrfOk && !HUB_SITE_AUTH) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}
if (!HUB_SITE_AUTH && empty($_SESSION['hub_admin'])) {
    $err = '';
    if ($post) {
        if (!$csrfOk) {
            $err = 'Сессия устарела, обновите страницу.';
        } elseif (!hub_rate_ok('login:' . hub_client_addr(), 8)) {
            $err = 'Слишком много попыток. Повторите через час.';
        } elseif (password_verify((string) ($_POST['password'] ?? ''), (string) hub_cfg()['admin_hash'])) {
            session_regenerate_id(true);
            $_SESSION['hub_admin'] = true;
            header('Location: index.php');
            exit;
        } else {
            sleep(1);
            $err = 'Неверный пароль.';
        }
    }
    hub_page('Вход', ($err !== '' ? '<p class="alert">' . hub_h($err) . '</p>' : '') . '<form class="panel form narrow" method="post" action="index.php" autocomplete="off">' . $csrf
        . '<label>Пароль администратора<input type="password" name="password" required autofocus></label><button class="btn primary" type="submit">Войти</button></form>'
        . (is_file(hub_dir() . '/ADMIN-PASSWORD.php') ? '<p class="muted">Первый пароль лежит на сервере в файле <span class="mono">data/ADMIN-PASSWORD.php</span>. Откройте его по FTP: в браузере он не показывается.</p>' : ''), false);
}

hub_autoclose(); // исправленное в новой версии закрывается само, когда пользователь обновился

/* ---------- Выгрузка пакетов (чтобы приложить к разбору) ---------- */

function hub_package(array $t): array
{
    unset($t['key'], $t['from'], $t['unread']);
    $t['created_text'] = date('Y-m-d H:i', (int) $t['created']);
    return $t;
}

if (isset($_GET['shot'])) { // снимок страницы, приложенный к обращению
    $bin = hub_shot_load((string) $_GET['shot']);
    if ($bin === null) {
        http_response_code(404);
        exit('Не найдено');
    }
    header('Content-Type: image/jpeg');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    header('Content-Disposition: ' . (isset($_GET['save']) ? 'attachment' : 'inline') . '; filename="dewiar-snimok-' . preg_replace('/[^a-f0-9]/', '', (string) $_GET['shot']) . '.jpg"');
    echo $bin;
    exit;
}

if (isset($_GET['dl'])) {
    $dl = (string) $_GET['dl'];
    if ($dl === 'new' || $dl === 'open') {
        $data = [];
        foreach (hub_tickets_all() as $x) {
            if ($x['status'] === 'new' || ($dl === 'open' && $x['status'] === 'answered' && $x['type'] !== 'msg')) {
                $data[] = hub_package((array) hub_ticket_load($x['id']));
            }
        }
        $name = 'dewiar-na-razbor-' . date('Ymd-Hi') . '.json';
    } else {
        $t = hub_ticket_load($dl);
        if (!$t) {
            http_response_code(404);
            exit('Не найдено');
        }
        $data = hub_package($t);
        $name = 'dewiar-' . $t['type'] . '-' . $t['id'] . '.json';
    }
    // Если к обращениям приложены снимки, отдаём один архив: файл обращений и папка со снимками.
    $shots = [];
    $one = isset($data['id']); // одно обращение или список
    $list = $one ? [$data] : $data;
    foreach ($list as $k => $x) {
        if (!empty($x['shot']) && ($bin = hub_shot_load((string) $x['id'])) !== null) {
            $list[$k]['shot'] = 'shots/' . $x['id'] . '.jpg';
            $shots[$list[$k]['shot']] = $bin;
        } else {
            unset($list[$k]['shot']);
        }
    }
    $data = $one ? $list[0] : $list;
    $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($shots) {
        $zip = hub_zip([$name => $json] + $shots);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . substr($name, 0, -5) . '.zip"');
        header('Content-Length: ' . strlen($zip));
        echo $zip;
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    echo $json;
    exit;
}

/* ---------- Написать владельцу устройства ---------- */

if ($view === 'write' && ($_GET['to'] ?? '') === 'all') { // одно письмо сразу многим устройствам
    $below = preg_match('/^\d+(\.\d+){1,2}$/', (string) ($_POST['below'] ?? ($_GET['below'] ?? ''))) ? (string) ($_POST['below'] ?? $_GET['below']) : '';
    $devs = hub_devices_pick($below);
    $text = hub_clean_text($_POST['text'] ?? '', 6000);
    $err = '';
    if ($csrfOk && mb_strlen($text) < 2) {
        $err = '<p class="alert">Напишите сообщение.</p>';
    } elseif ($csrfOk && !$devs) {
        $err = '<p class="alert">Под это условие не подходит ни одно устройство.</p>';
    } elseif ($csrfOk && empty($_POST['sure'])) { // сначала показываем, кому уйдёт
        hub_page('Отправить всем?', '<div class="confirm"><p>Письмо получат устройства: <b>' . count($devs) . '</b>' . ($below !== '' ? ' (панель ниже версии ' . hub_h($below) . ')' : ' (все)') . '.</p>'
            . '<div class="msg dev"><div class="text">' . nl2br(hub_h($text)) . '</div></div>'
            . '<form method="post" action="index.php?v=write&amp;to=all" class="row">' . $csrf . '<input type="hidden" name="sure" value="1"><input type="hidden" name="below" value="' . hub_h($below) . '">'
            . '<textarea name="text" hidden>' . hub_h($text) . '</textarea><button class="btn primary" type="submit">Да, отправить</button><a class="btn" href="index.php?v=devices">Отмена</a></form></div>');
    } elseif ($csrfOk) {
        $bulk = bin2hex(random_bytes(5));
        foreach ($devs as $d) {
            hub_msg_create($d, $text, $bulk);
        }
        header('Location: index.php?bulk=' . $bulk);
        exit;
    }
    hub_page('Написать всем', $err . '<p><a class="btn" href="index.php?v=devices">← К устройствам</a></p>'
        . '<form class="panel form" method="post" action="index.php?v=write&amp;to=all">' . $csrf
        . '<label>Кому<select name="below"><option value="">Всем устройствам (' . count(hub_devices_pick()) . ')</option>'
        . implode('', array_map(function ($v) use ($below) {
            return '<option value="' . hub_h($v) . '"' . ($v === $below ? ' selected' : '') . '>Только с панелью ниже версии ' . hub_h($v) . ' (' . count(hub_devices_pick($v)) . ')</option>';
        }, array_values(array_unique(array_filter(array_map(function ($d) {
            return (string) $d['version'];
        }, hub_devices_pick()))))))
        . '</select></label>'
        . '<label>Сообщение<textarea name="text" rows="6" required placeholder="Например: вышла версия 0.27.0, в ней исправлен выпуск сертификата на серверах с IPv6. Обновите панель кнопкой в «Настройках».">' . hub_h($text) . '</textarea></label>'
        . '<div class="row"><button class="btn primary" type="submit">Дальше</button><span class="muted">Каждый получит письмо в своей панели и сможет ответить. Ответы придут в «Обращения» по отдельности. Панели ниже версии 0.21.0 писем не принимают: у них письмо останется «в пути».</span></div></form>');
}

if ($view === 'write') {
    $to = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($_GET['to'] ?? '')), 0, 16);
    $d = hub_device_find($to);
    if (!$d) {
        hub_page('Не найдено', '<p class="alert">Такого устройства нет.</p><p><a class="btn" href="index.php?v=devices">← К устройствам</a></p>');
    }
    $err = '';
    if ($csrfOk) {
        $text = hub_clean_text($_POST['text'] ?? '', 6000);
        if (mb_strlen($text) < 2) {
            $err = '<p class="alert">Напишите сообщение.</p>';
        } else {
            $t = hub_msg_create($d, $text);
            header('Location: index.php?id=' . $t['id']);
            exit;
        }
    }
    $old = version_compare((string) ($d['version'] ?: '0'), '0.21.0', '<');
    $threads = '';
    foreach (hub_tickets_all() as $x) {
        if (($x['install'] ?? '') === $to) {
            $threads .= '<a class="item" href="index.php?id=' . hub_h($x['id']) . '"><span class="badge ' . ($x['type'] === 'bug' ? 'bad' : 'info') . '">' . ['bug' => 'Ошибка', 'idea' => 'Идея', 'msg' => 'Сообщение'][$x['type']] . '</span>'
                . '<span class="title">' . hub_h(mb_substr((string) preg_replace('/\s+/', ' ', $x['text']), 0, 110)) . '</span><span class="muted">' . date('d.m H:i', (int) $x['updated']) . '</span><span></span></a>';
        }
    }
    hub_page('Написать владельцу', $err . '<p><a class="btn" href="index.php?v=devices">← К устройствам</a></p>'
        . '<form class="panel form" method="post" action="index.php?v=write&amp;to=' . hub_h($to) . '">' . $csrf
        . '<div class="meta"><b>' . hub_h($d['owner'] !== '' ? $d['owner'] : 'Владелец не представился') . '</b><span class="muted">' . hub_h(hub_device_label($d, false)) . ' · установка <span class="mono">' . hub_h(substr($to, 0, 8)) . '</span></span></div>'
        . ($old ? '<p class="alert">На этом сервере панель ' . hub_h($d['version'] ?: '?') . '. Сообщения от автора умеет забирать панель 0.21.0 и новее: человек увидит письмо после обновления.</p>' : '')
        . '<label>Сообщение<textarea name="text" rows="6" required autofocus placeholder="Появится у человека в панели: метка в меню и раздел «Обращения». Он сможет ответить.">' . hub_h((string) ($_POST['text'] ?? '')) . '</textarea></label>'
        . '<div class="row"><button class="btn primary" type="submit">Отправить</button><span class="muted">Панель забирает сообщения, когда её открывают в браузере. Вы увидите, когда письмо забрали и когда открыли.</span></div></form>'
        . ($threads !== '' ? '<h2>Переписка с этим устройством</h2><section class="panel list">' . $threads . '</section>' : ''));
}

/* ---------- Устройства: карта и сводка по установкам панели ---------- */

if ($view === 'devices') {
    $dev = hub_devices();
    $now = time();
    $active = function (array $d) use ($now): bool {
        return $now - (int) $d['time'] < 3 * 86400; // панель отмечается раз в сутки
    };
    $cnt = ['all' => count($dev), 'active' => 0, 'new' => 0, 'ai' => 0, 'tg' => 0, 'sites' => 0];
    $byCountry = $byVersion = $byOs = $byPartner = $points = [];
    foreach ($dev as $d) {
        $on = $active($d);
        $cnt['active'] += $on ? 1 : 0;
        $cnt['new'] += $now - (int) $d['first'] < 30 * 86400 ? 1 : 0;
        $cnt['ai'] += $on && $d['ai'] ? 1 : 0;
        $cnt['tg'] += $on && $d['tg'] ? 1 : 0;
        $cnt['sites'] += $on ? (int) $d['sites'] : 0;
        $place = hub_tz_place((string) $d['tz']);
        $country = $place ? hub_country($place[0]) : 'Не определено';
        $byCountry[$country] = ($byCountry[$country] ?? 0) + 1;
        $byVersion[$d['version'] ?: '?'] = ($byVersion[$d['version'] ?: '?'] ?? 0) + 1;
        $os = trim((string) preg_replace('~\s*\(.*$|\s+LTS$|GNU/Linux\s*~', '', (string) $d['os'])) ?: '?';
        $byOs[$os] = ($byOs[$os] ?? 0) + 1;
        if (($d['partner'] ?? '') !== '') { // установки, пришедшие через хостинги-партнёры
            $byPartner[$d['partner']] = ($byPartner[$d['partner']] ?? 0) + 1;
        }
        if ($place) {
            $k = $d['tz'];
            $points[$k] = $points[$k] ?? ['lat' => $place[1], 'lon' => $place[2], 'n' => 0, 'on' => 0, 'name' => str_replace('_', ' ', substr((string) strrchr('/' . $k, '/'), 1)) . ', ' . $country];
            $points[$k]['n']++;
            $points[$k]['on'] += $on ? 1 : 0;
        }
    }
    arsort($byCountry);
    uksort($byVersion, 'version_compare');
    $byVersion = array_reverse($byVersion, true);
    arsort($byOs);
    arsort($byPartner);
    $tile = function (string $label, $value, string $sub = ''): string {
        return '<div class="stat"><b>' . hub_h((string) $value) . '</b><span>' . hub_h($label) . '</span>' . ($sub !== '' ? '<small>' . hub_h($sub) . '</small>' : '') . '</div>';
    };
    $b = '<div class="stats">' . $tile('установок всего', $cnt['all']) . $tile('на связи', $cnt['active'], 'отмечались за 3 дня') . $tile('новых за 30 дней', $cnt['new'])
        . $tile('сайтов под управлением', $cnt['sites'], 'на серверах на связи') . $tile('с ИИ-помощником', $cnt['ai']) . $tile('с оповещениями', $cnt['tg']) . '</div>';

    $map = require __DIR__ . '/lib/worldmap.php';
    $svg = '<svg class="world" viewBox="0 ' . $map['top'] . ' ' . $map['w'] . ' ' . $map['h'] . '" role="img" aria-label="Карта установок панели"><path class="land" d="' . $map['d'] . '"/>';
    uasort($points, function ($a, $b) {
        return $b['n'] <=> $a['n'];
    });
    foreach ($points as $pt) {
        $x = round(($pt['lon'] + 180) / 360 * $map['w'], 1);
        $y = round((90 - $pt['lat']) / 180 * $map['full'], 1);
        $r = round(min(22, 4 + 3 * sqrt($pt['n'])), 1);
        // Точка рисуется вокруг своего начала координат и ставится на место сдвигом: при приближении hub.js уменьшает её
        // во столько же раз, во сколько выросла карта, поэтому размер точки на экране не меняется и соседние расходятся.
        $svg .= '<g class="pt' . ($pt['on'] ? '' : ' off') . '" data-x="' . $x . '" data-y="' . $y . '" transform="translate(' . $x . ' ' . $y . ')"><circle class="halo" r="' . ($r + 5) . '"/><circle r="' . $r . '"/>'
            . ($pt['n'] > 1 ? '<text y="3.5">' . $pt['n'] . '</text>' : '') . '<text class="lbl" x="' . ($r + 5) . '" y="3.5">' . hub_h((string) strtok($pt['name'], ',')) . '</text>'
            . '<title>' . hub_h($pt['name'] . ': установок ' . $pt['n'] . ', на связи ' . $pt['on']) . '</title></g>';
    }
    $b .= '<section class="panel map-panel"><div class="world-wrap">' . $svg . '</svg><div class="map-zoom"><button type="button" data-z="in" aria-label="Приблизить" title="Приблизить">+</button>'
        . '<button type="button" data-z="out" aria-label="Отдалить" title="Отдалить">−</button><button type="button" data-z="reset" aria-label="Показать всю карту" title="Вся карта" hidden>'
        . '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 6V2h4M14 6V2h-4M2 10v4h4M14 10v4h-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button></div></div>'
        . '<p class="muted">Точка стоит в городе часового пояса сервера, а не по его адресу: адреса серверов центр не хранит. Яркие точки на связи, серые давно не отмечались. '
        . 'Карту можно приблизить: кнопки в углу, двойной щелчок или колесо мыши с Ctrl. Приближенная карта двигается мышью или пальцем, при сильном приближении у точек появляются названия.</p></section>'
        . '<script src="hub.js?v=' . (int) @filemtime(__DIR__ . '/hub.js') . '"></script>';

    $bars = function (string $title, array $rows) use ($cnt): string {
        $h = '<section class="panel"><h2>' . $title . '</h2>';
        foreach (array_slice($rows, 0, 8, true) as $name => $n) {
            $h .= '<div class="bar-row"><span>' . hub_h((string) $name) . '</span><i><b style="width:' . round(100 * $n / max(1, $cnt['all'])) . '%"></b></i><em>' . $n . '</em></div>';
        }
        return $h . ($rows ? '' : '<p class="muted">Пока нет данных.</p>') . '</section>';
    };
    $b .= '<div class="cols">' . $bars('Страны', $byCountry) . $bars('Версии панели', $byVersion) . $bars('Системы', $byOs) . ($byPartner ? $bars('Через партнёров', $byPartner) : '') . '</div>';

    $names = ['active' => ['ok', 'Действует'], 'revoked' => ['bad', 'Заблокирована'], 'expired' => ['warn', 'Истекла'], 'paused' => ['warn', 'Приостановлена'], 'pending' => ['info', 'Ждёт одобрения']];

    // Список: поиск, отбор, порядок и листание. Сводка и карта выше всегда считаются по всем устройствам.
    $q = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
    $f = (string) ($_GET['f'] ?? '');
    $o = (string) ($_GET['o'] ?? '');
    $latest = $byVersion ? (string) array_key_first($byVersion) : '';
    $osName = function (array $d): string {
        return trim((string) preg_replace('~\s*\(.*$|\s+LTS$|GNU/Linux\s*~', '', (string) $d['os'])) ?: '?';
    };
    $filters = ['' => ['Все', null], 'on' => ['На связи', function ($d) use ($active) {
        return $active($d);
    }], 'off' => ['Пропали', function ($d) use ($active) {
        return !$active($d);
    }], 'old' => ['Старая версия', function ($d) use ($latest) {
        return $latest !== '' && version_compare((string) ($d['version'] ?: '0'), $latest, '<');
    }], 'ai' => ['С ИИ', function ($d) {
        return (bool) $d['ai'];
    }], 'tg' => ['С Telegram', function ($d) {
        return (bool) $d['tg'];
    }], 'named' => ['Представились', function ($d) {
        return $d['owner'] !== '';
    }], 'partner' => ['Через партнёров', function ($d) {
        return $d['partner'] !== '';
    }]];
    $f = isset($filters[$f]) ? $f : '';
    $rows = [];
    $fcount = array_fill_keys(array_keys($filters), 0);
    foreach ($dev as $d) {
        $place = hub_tz_place((string) $d['tz']);
        $d['_country'] = $place ? hub_country($place[0]) : '';
        if ($q !== '' && mb_strpos(mb_strtolower(implode(' ', [$d['owner'], $d['contact'], $d['install'], $d['_country'], $d['tz'], $d['version'], $osName($d), 'php ' . $d['php'], $d['partner']])), $q) === false) {
            continue;
        }
        foreach ($filters as $k => $flt) {
            $fcount[$k] += $flt[1] === null || $flt[1]($d) ? 1 : 0;
        }
        if ($filters[$f][1] === null || $filters[$f][1]($d)) {
            $rows[] = $d;
        }
    }
    $orders = ['seen' => ['На связи', function ($a, $b) {
        return $b['time'] <=> $a['time'];
    }], 'first' => ['Первый запуск', function ($a, $b) {
        return $b['first'] <=> $a['first'];
    }], 'sites' => ['Сайтов', function ($a, $b) {
        return [(int) $b['sites'], $b['time']] <=> [(int) $a['sites'], $a['time']];
    }], 'ver' => ['Панель', function ($a, $b) {
        return version_compare((string) ($b['version'] ?: '0'), (string) ($a['version'] ?: '0')) ?: $b['time'] <=> $a['time'];
    }], 'owner' => ['Владелец', function ($a, $b) {
        return [$a['owner'] === '', mb_strtolower($a['owner']), -$a['time']] <=> [$b['owner'] === '', mb_strtolower($b['owner']), -$b['time']];
    }]];
    $o = isset($orders[$o]) ? $o : 'seen';
    usort($rows, $orders[$o][1]);
    $url = function (array $over = []) use ($q, $f, $o): string {
        $p = array_filter($over + ['q' => $q, 'f' => $f, 'o' => $o === 'seen' ? '' : $o], function ($v) {
            return $v !== '';
        });
        return 'index.php?v=devices' . ($p ? '&amp;' . hub_h(http_build_query($p)) : '');
    };
    $per = 20;
    $pages = max(1, (int) ceil(count($rows) / $per));
    $pg = max(1, min($pages, (int) ($_GET['pg'] ?? 1)));
    $head = function (string $key, string $label) use ($o, $url): string {
        return '<a href="' . $url(['o' => $key === 'seen' ? '' : $key]) . '#list" class="sort' . ($o === $key ? ' on' : '') . '" title="Упорядочить по этому столбцу">' . $label . ($o === $key ? ' ↓' : '') . '</a>';
    };

    $b .= '<section class="panel" id="list"><div class="bar" style="margin-bottom:14px"><h2 style="margin:0">Устройства</h2><a class="btn small" href="index.php?v=write&amp;to=all">Написать всем</a></div>';
    if (!$dev) {
        $b .= '<p class="muted">Установок пока нет. Панель появляется здесь при первом запуске.</p>';
    } else {
        $b .= '<form class="search" method="get" action="index.php#list"><input type="hidden" name="v" value="devices">' . ($f !== '' ? '<input type="hidden" name="f" value="' . hub_h($f) . '">' : '')
            . ($o !== 'seen' ? '<input type="hidden" name="o" value="' . hub_h($o) . '">' : '')
            . '<input type="search" name="q" value="' . hub_h((string) ($_GET['q'] ?? '')) . '" placeholder="Поиск: владелец, контакт, номер установки, страна, версия, система, партнёр"><button class="btn" type="submit">Найти</button>'
            . ($q !== '' ? '<a class="btn" href="' . $url(['q' => '']) . '#list">Сбросить</a>' : '') . '</form><div class="seg" style="margin-bottom:16px">';
        foreach ($filters as $k => $flt) {
            $b .= '<a href="' . $url(['f' => $k]) . '#list"' . ($f === $k ? ' class="on"' : '') . '>' . $flt[0] . ': ' . $fcount[$k] . '</a>';
        }
        $b .= '</div>';
        if (!$rows) {
            $b .= '<p class="muted">По этому запросу устройств нет. <a href="index.php?v=devices#list">Показать все</a></p>';
        } else {
            $b .= '<div class="scroll"><table class="dev"><thead><tr><th>' . $head('owner', 'Владелец') . '</th><th>Где</th><th>' . $head('ver', 'Панель') . '</th><th>Система</th><th>' . $head('sites', 'Сайтов') . '</th><th>Включено</th><th>'
                . $head('seen', 'На связи') . '<small>' . $head('first', 'первый запуск') . '</small></th><th>Лицензия</th><th></th></tr></thead><tbody>';
            foreach (array_slice($rows, ($pg - 1) * $per, $per) as $d) {
                $st = $names[$d['status']];
                $old = $latest !== '' && version_compare((string) ($d['version'] ?: '0'), $latest, '<');
                $b .= '<tr' . ($active($d) ? '' : ' class="off"') . '><td><a href="index.php?v=licenses&amp;k=' . substr(md5($d['key']), 0, 8) . '"><b>' . hub_h($d['owner'] !== '' ? $d['owner'] : 'не представился') . '</b></a>'
                    . ($d['contact'] !== '' ? '<small>' . hub_h($d['contact']) . '</small>' : '') . '<small class="mono">' . hub_h(substr($d['install'], 0, 8)) . '</small>'
                    . ($d['partner'] !== '' ? '<small>через ' . hub_h($d['partner']) . '</small>' : '') . '</td>'
                    . '<td>' . ($d['_country'] !== '' ? hub_h($d['_country']) . '<small>' . hub_h((string) $d['tz']) . '</small>' : '<span class="muted">—</span>') . '</td>'
                    . '<td>' . hub_h($d['version'] ?: '?') . ($old ? '<small>не последняя</small>' : '') . '</td><td>' . hub_h($osName($d)) . ($d['php'] !== '' ? '<small>PHP ' . hub_h($d['php']) . '</small>' : '') . '</td><td>' . (int) $d['sites'] . '</td>'
                    . '<td>' . ($d['ai'] ? '<span class="badge info">ИИ</span> ' : '') . ($d['tg'] ? '<span class="badge info">Telegram</span>' : '') . (!$d['ai'] && !$d['tg'] ? '<span class="muted">—</span>' : '') . '</td>'
                    . '<td>' . ($active($d) ? date('d.m H:i', (int) $d['time']) : '<span class="muted">' . date('d.m.Y', (int) $d['time']) . '</span>') . '<small>с ' . date('d.m.Y', (int) $d['first']) . '</small></td>'
                    . '<td><span class="badge ' . $st[0] . '">' . $st[1] . '</span></td><td class="go"><a class="btn small" href="index.php?v=write&amp;to=' . hub_h($d['install']) . '">Написать</a></td></tr>';
            }
            $b .= '</tbody></table></div>' . hub_pager(count($rows), $pg, $per, $url(), '#list');
        }
    }
    hub_page('Устройства', $b . '</section><p class="muted">Панель сообщает о себе раз в сутки: версия, система, версия PHP, часовой пояс, число сайтов и включены ли ИИ-помощник и оповещения. Имена сайтов, адреса и содержимое серверов не передаются. Управление лицензией устройства — по ссылке в столбце «Владелец». «Написать» отправляет владельцу сообщение прямо в его панель.</p>');
}

/* ---------- Лицензии: выдать, отозвать, вернуть ---------- */

if ($view === 'licenses') {
    $all = hub_licenses();
    $msg = '';
    if ($csrfOk) {
        $op = (string) ($_POST['op'] ?? '');
        $key = (string) ($_POST['key'] ?? '');
        if ($op === 'create') {
            $owner = hub_clean_text($_POST['owner'] ?? '', 120);
            $exp = trim((string) ($_POST['expires'] ?? ''));
            if ($owner === '') {
                $msg = '<p class="alert">Укажите, кому выдаётся лицензия.</p>';
            } elseif ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
                $msg = '<p class="alert">Срок действия укажите датой или оставьте пустым.</p>';
            } else {
                $key = hub_license_new_key();
                $all = [$key => ['owner' => $owner, 'contact' => '', 'purpose' => '', 'note' => hub_clean_text($_POST['note'] ?? '', 300), 'expires' => $exp, 'revoked' => false, 'paused' => false, 'pending' => false, 'source' => 'manual', 'created' => time(), 'seen' => []]] + $all;
                $msg = '<p class="ok">Лицензия выдана. Ключ: <b class="mono">' . $key . '</b> — передайте его владельцу, он вводит ключ в панели: «Настройки» → «Лицензия».</p>';
            }
        } elseif ($op === 'auto_on' || $op === 'auto_off') {
            $c = hub_cfg();
            $c['lic_auto'] = $op === 'auto_on';
            hub_cfg_save($c);
            $msg = '<p class="ok">' . ($op === 'auto_on' ? 'Заявки из панелей одобряются сразу.' : 'Заявки из панелей ждут вашего одобрения.') . '</p>';
        } elseif (isset($all[$key]) && $op === 'delete' && empty($_POST['sure'])) { // сначала переспрашиваем
            $msg = '<div class="confirm"><p><b>Удалить лицензию?</b></p><p>' . hub_h($all[$key]['owner'] !== '' ? $all[$key]['owner'] : 'Владелец не представился') . ' · <span class="mono">' . hub_h($key) . '</span></p>'
                . '<p class="muted">Запись исчезнет из списков и с карты. Панель с этим ключом увидит, что его больше нет, и закроет ИИ-помощника и оповещения. Вернуть удалённую лицензию нельзя; чтобы выключить на время, используйте «Приостановить».</p>'
                . '<form method="post" action="index.php?v=licenses" class="row">' . $csrf . '<input type="hidden" name="key" value="' . hub_h($key) . '"><input type="hidden" name="sure" value="1">'
                . '<button class="btn danger" type="submit" name="op" value="delete" style="margin-left:0">Да, удалить</button><a class="btn" href="index.php?v=licenses">Отмена</a></form></div>';
        } elseif (isset($all[$key]) && in_array($op, ['approve', 'pause', 'resume', 'revoke', 'restore', 'delete'], true)) {
            if ($op === 'delete') {
                unset($all[$key]);
            } elseif ($op === 'approve') {
                $all[$key]['pending'] = false;
            } elseif ($op === 'pause' || $op === 'resume') {
                $all[$key]['paused'] = $op === 'pause';
            } else {
                $all[$key]['revoked'] = $op === 'revoke';
            }
            $msg = '<p class="ok">' . ['approve' => 'Заявка одобрена, лицензия действует.', 'pause' => 'Лицензия приостановлена. Панель узнает об этом в течение суток.', 'resume' => 'Лицензия снова действует.',
                'revoke' => 'Лицензия заблокирована. Панель узнает об этом в течение суток.', 'restore' => 'Блокировка снята.', 'delete' => 'Лицензия удалена.'][$op] . '</p>';
        }
        hub_licenses_save($all);
    }
    $auto = !empty(hub_cfg()['lic_auto']);
    $names = ['active' => ['ok', 'Действует'], 'revoked' => ['bad', 'Заблокирована'], 'expired' => ['warn', 'Истекла'], 'paused' => ['warn', 'Приостановлена'], 'pending' => ['info', 'Ждёт одобрения']];
    $b = $msg . '<section class="panel"><div class="lic-row" style="padding:0"><div><b>Заявки из панелей</b> <span class="badge ' . ($auto ? 'ok' : 'warn') . '">' . ($auto ? 'одобряются сразу' : 'ждут одобрения') . '</span>'
        . '<div class="muted">Пользователь запрашивает лицензию прямо в панели. ' . ($auto ? 'Ключ выдаётся сразу; вы получаете уведомление и можете приостановить или заблокировать лицензию.' : 'Ключ начнёт действовать после вашего одобрения.') . '</div></div>'
        . '<form method="post" action="index.php?v=licenses">' . $csrf . '<button class="btn" type="submit" name="op" value="' . ($auto ? 'auto_off' : 'auto_on') . '">' . ($auto ? 'Одобрять вручную' : 'Одобрять сразу') . '</button></form></div></section>'
        . '<form class="panel form" method="post" action="index.php?v=licenses" autocomplete="off">' . $csrf . '<input type="hidden" name="op" value="create"><h2>Выдать лицензию</h2><div class="row">'
        . '<label style="flex:2;min-width:220px">Кому<input name="owner" required placeholder="ООО «Ромашка», Иван Петров"></label>'
        . '<label style="flex:1;min-width:160px">Действует до <span class="muted">пусто — бессрочно</span><input type="date" name="expires"></label></div>'
        . '<label>Заметка для себя<input name="note" placeholder="хостинг на 40 сайтов, оплачено до…"></label><div><button class="btn primary" type="submit">Выдать ключ</button></div></form>';
    // Список: поиск, одна лицензия по ссылке из «Устройств» (k) и листание. Заявки, ждущие одобрения, всегда сверху.
    $lq = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
    $lk = preg_match('/^[a-f0-9]{8}$/', (string) ($_GET['k'] ?? '')) ? (string) $_GET['k'] : '';
    $list = [];
    foreach ($all as $key => $lic) {
        if ($lk !== '' && substr(md5((string) $key), 0, 8) !== $lk) {
            continue;
        }
        if ($lq !== '' && mb_strpos(mb_strtolower(implode(' ', [$lic['owner'], (string) ($lic['contact'] ?? ''), (string) ($lic['note'] ?? ''), (string) $key, implode(' ', array_keys((array) ($lic['seen'] ?? [])))])), $lq) === false) {
            continue;
        }
        $list[$key] = $lic;
    }
    uasort($list, function ($x, $y) {
        return [hub_license_status($y) === 'pending', (int) ($y['created'] ?? 0)] <=> [hub_license_status($x) === 'pending', (int) ($x['created'] ?? 0)];
    });
    $self = 'index.php?v=licenses' . ($lk !== '' ? '&amp;k=' . $lk : '') . ($lq !== '' ? '&amp;q=' . hub_h(rawurlencode($lq)) : '');
    $per = 20;
    $pg = max(1, min(max(1, (int) ceil(count($list) / $per)), (int) ($_GET['pg'] ?? 1)));
    $here = $self . ($pg > 1 ? '&amp;pg=' . $pg : '');
    if (!$all) {
        $b .= '<section class="panel"><p class="muted">Лицензий пока нет.</p></section>';
    } else {
        $b .= '<form class="search" method="get" action="index.php" id="list"><input type="hidden" name="v" value="licenses">'
            . '<input type="search" name="q" value="' . hub_h((string) ($_GET['q'] ?? '')) . '" placeholder="Поиск: владелец, контакт, заметка, ключ, номер установки"><button class="btn" type="submit">Найти</button>'
            . ($lq !== '' || $lk !== '' ? '<a class="btn" href="index.php?v=licenses#list">Показать все: ' . count($all) . '</a>' : '') . '</form>'
            . ($lk !== '' && $list ? '<p class="muted">Показана лицензия выбранного устройства.</p>' : '');
        $b .= '<section class="panel lic">' . ($list ? '' : '<p class="muted">По этому запросу лицензий нет.</p>');
        foreach (array_slice($list, ($pg - 1) * $per, $per, true) as $key => $lic) {
            $state = hub_license_status($lic);
            $st = $names[$state];
            $seen = (array) ($lic['seen'] ?? []);
            $last = $seen ? max(array_column($seen, 'time')) : 0;
            $btn = function (string $op, string $label, string $cls = '') use ($csrf, $key, $here): string {
                return '<form method="post" action="' . $here . '">' . $csrf . '<input type="hidden" name="key" value="' . hub_h($key) . '"><button class="btn ' . $cls . '" type="submit" name="op" value="' . $op . '">' . $label . '</button></form>';
            };
            $b .= '<div class="lic-row" id="k' . substr(md5($key), 0, 8) . '"><div><b>' . hub_h($lic['owner'] !== '' ? $lic['owner'] : 'Владелец не представился') . '</b> <span class="badge ' . $st[0] . '">' . $st[1] . '</span><div class="mono">' . hub_h($key) . '</div><div class="muted">'
                . 'выдана ' . date('d.m.Y', (int) $lic['created']) . ' · ' . ($lic['expires'] !== '' ? 'до ' . date('d.m.Y', (int) strtotime($lic['expires'])) : 'бессрочно')
                . ' · серверов: ' . count($seen) . ($last ? ' · последняя проверка ' . date('d.m.Y H:i', $last) : ' · панель ещё не обращалась')
                . (($lic['source'] ?? '') === 'request' ? '<br>Заявка из панели · ' . (($lic['purpose'] ?? '') === 'clients' ? 'услуги клиентам' : 'свои сайты') . ' · связь: ' . hub_h($lic['contact'] ?? '') : '')
                . ($lic['note'] !== '' ? '<br>' . hub_h($lic['note']) : '') . '</div></div><div class="row">'
                . ($seen ? '<a class="btn" href="index.php?v=write&amp;to=' . hub_h((string) array_key_first($seen)) . '">Написать</a>' : '')
                . ($state === 'pending' ? $btn('approve', 'Одобрить', 'primary') : '')
                . (empty($lic['revoked']) && $state !== 'pending' ? (empty($lic['paused']) ? $btn('pause', 'Приостановить') : $btn('resume', 'Возобновить')) : '')
                . (empty($lic['revoked']) ? $btn('revoke', 'Заблокировать') : $btn('restore', 'Снять блокировку')) . $btn('delete', 'Удалить', 'danger') . '</div></div>';
        }
        $b .= '</section>' . hub_pager(count($list), $pg, $per, $self, '#list');
    }
    hub_page('Лицензии', $b . '<p class="muted">Ключ не блокирует панель: без ключа или после отзыва сайты и управление ими продолжают работать. Ключ открывает то, что вы отнесли к лицензии, и подтверждает право на коммерческое использование.</p>');
}

/* ---------- Данные: где лежат, переживут ли пересоздание сайта, копия и восстановление ---------- */

if ($view === 'storage' && ($_GET['backup'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="dewiar-hub-backup-' . date('Ymd-Hi') . '.json"');
    echo hub_backup_make();
    exit;
}
if ($view === 'storage') {
    $msg = '';
    $op = $csrfOk ? (string) ($_POST['op'] ?? '') : '';
    $env = (bool) getenv('DEWIAR_HUB_DATA');
    if ($op === 'ack') {
        hub_rollback_ack();
        $msg = '<p class="ok">Принято: центр продолжает работать с текущими данными.</p>';
    } elseif ($op === 'restore') {
        $raw = isset($_FILES['file']) && is_uploaded_file((string) $_FILES['file']['tmp_name']) ? (string) file_get_contents((string) $_FILES['file']['tmp_name']) : '';
        [$ok, $text] = $raw !== '' ? hub_backup_restore($raw) : [false, 'Выберите файл копии.'];
        $msg = '<p class="' . ($ok ? 'ok' : 'alert') . '">' . hub_h($text) . '</p>';
    } elseif ($op === 'tg') {
        [$ok, $why] = hub_backup_auto(true);
        $msg = $ok ? '<p class="ok">Копия отправлена вам в Telegram.</p>' : '<p class="alert">Отправить не удалось: ' . hub_h($why) . '</p>';
    } elseif ($op === 'move' && !$env) { // перенос: рядом с папкой центра или на выбранный постоянный том
        $to = (string) ($_POST['to'] ?? '');
        $target = $to === '' ? hub_dir_safe() : (in_array($to, hub_volumes(), true) ? $to . '/.dewiar-hub-data-' . bin2hex(random_bytes(8)) : '');
        $from = hub_dir();
        if ($target === '' || $from === $target) {
            $msg = '<p class="alert">Переносить некуда или данные уже там.</p>';
        } elseif (file_exists($target) && count((array) @scandir($target)) > 2) {
            $msg = '<p class="alert">Папка ' . hub_h($target) . ' уже существует и не пуста. Центр её не трогает.</p>';
        } else {
            @rmdir($target);
            $json = hub_backup_make(); // переносим копированием: переименование между разными дисками не работает
            if (@mkdir($target, 0750, true) && @file_put_contents("$target/.htaccess", "Require all denied\nDeny from all\n") !== false) {
                $old = $from;
                putenv('DEWIAR_HUB_DATA=' . $target); // на время восстановления пишем в новое место
                [$ok, $text] = hub_backup_restore($json);
                putenv('DEWIAR_HUB_DATA');
                if ($ok) {
                    @rename($old, $old . '-moved-' . date('Ymd-His')); // старую папку не удаляем, а откладываем
                    $msg = '<p class="ok">Данные перенесены в ' . hub_h($target) . '. ' . hub_h($text) . '</p>';
                } else {
                    $msg = '<p class="alert">Перенос не удался: ' . hub_h($text) . ' Данные остались на прежнем месте.</p>';
                }
            } else {
                $msg = '<p class="alert">Перенести не удалось: веб-серверу не разрешено создавать папку ' . hub_h($target) . '.</p>';
            }
        }
    }
    clearstatcache();
    $dir = hub_dir();
    $kind = $env ? hub_disk_kind($dir) : hub_disk_kind($dir);
    $files = glob($dir . '/tickets/*.php') ?: [];
    $last = $files ? max(array_map('filemtime', $files)) : 0;
    $git = '';
    for ($p = dirname($dir), $i = 0; $i < 7 && $p !== dirname($p); $p = dirname($p), $i++) {
        if (file_exists($p . '/.git')) {
            $git = $p;
            break;
        }
    }
    $rb = hub_rollback();
    $c = hub_cfg(true);
    $tg = $c['tg_token'] !== '' && $c['tg_chat'] !== '';
    $sent = hub_data_read($dir . '/backup-sent.php') ?? [0, 0, ''];
    $kinds = [
        'ephemeral' => ['bad', 'Временный диск контейнера', 'Сайт работает в контейнере, и эта папка лежит на его временном слое. При пересборке или новой выкладке сайта контейнер создаётся заново, и всё записанное после сборки пропадает: центр возвращается к тем данным, что были в образе. Именно так терялись ответы и установки.'],
        'volume' => ['ok', 'Постоянный том', 'Папка лежит на отдельно подключённом томе: пересоздание контейнера её не затрагивает.'],
        'disk' => ['ok', 'Обычный диск сервера', 'Сайт работает не в контейнере: данные лежат на диске сервера и сами не пропадают. Потерять их можно, только заменив папку вручную или выкладкой сайта поверх.'],
        'unknown' => ['none', 'Тип диска не определён', 'Сервер не сообщает, на каком диске лежит папка. Держите включённой копию в Telegram.'],
    ][$kind];
    $b = $msg . '<p><a class="btn" href="index.php">← К списку</a></p>'
        . ($rb ? '<section class="panel"><p class="alert"><b>Данные центра вернулись к более раннему состоянию.</b> Последняя запись была ' . date('d.m.Y H:i', $rb[1]) . ', потеряно записей: ' . $rb[0] . '.</p>'
            . '<p>Восстановите данные из последней копии (ниже) или продолжайте с текущими.</p><form method="post" action="index.php?v=storage" class="row">' . $csrf
            . '<input type="hidden" name="op" value="ack"><button class="btn" type="submit">Продолжить с текущими данными</button></form></section>' : '')
        . '<section class="panel"><h2>Где лежат данные</h2><p class="mono">' . hub_h($dir) . '</p><p><span class="badge ' . $kinds[0] . '">' . $kinds[1] . '</span> ' . $kinds[2] . '</p>'
        . ($git !== '' ? '<p><span class="badge warn">Репозиторий Git</span> Папка сайта ' . hub_h($git) . ' под управлением Git: если данные центра попали в репозиторий, выкладка сайта возвращает их к сохранённому состоянию. Добавьте папку данных в .gitignore.</p>' : '')
        . '<p class="muted">Обращений: ' . count($files) . ($last ? ' · последнее изменение ' . date('d.m.Y H:i', $last) : '') . ' · записей с начала учёта: ' . hub_seq()[0] . '</p>';
    if (!$env && $kind === 'ephemeral') {
        $vols = hub_volumes();
        if ($vols) {
            $b .= '<p><b>На сервере есть постоянные тома.</b> Перенесите данные на один из них: после пересоздания сайта центр найдёт их там сам.</p>';
            foreach (array_slice($vols, 0, 6) as $v) {
                $b .= '<form method="post" action="index.php?v=storage" class="row">' . $csrf . '<input type="hidden" name="op" value="move"><input type="hidden" name="to" value="' . hub_h($v) . '">'
                    . '<button class="btn primary" type="submit">Перенести на том ' . hub_h($v) . '</button></form>';
            }
        } else {
            $b .= '<p><b>Постоянных томов у контейнера нет</b>, перенести данные некуда. Надёжных решений два: подключить том (в docker-compose добавить строку <code>- ./' . hub_h(basename(hub_dir_safe())) . ':' . hub_h(hub_dir_safe())
                . '</code> в раздел volumes сервиса сайта) либо после каждой выкладки сайта восстанавливать данные из копии. До тех пор включите копию в Telegram: она делается сама.</p>';
        }
    } elseif (!$env && $dir === hub_dir_inside()) {
        $b .= '<form method="post" action="index.php?v=storage" class="row">' . $csrf . '<input type="hidden" name="op" value="move"><button class="btn primary" type="submit">Вынести данные из папки центра</button>'
            . '<span class="muted">Папка переедет в ' . hub_h(hub_dir_safe()) . ': замена файлов центра перестанет её затрагивать.</span></form>';
    }
    $b .= '</section><section class="panel"><h2>Копия данных</h2><p>Все обращения, лицензии и настройки одним файлом. В файле есть ключи лицензий и токен бота: храните его как пароль.</p>'
        . '<p>' . ($tg ? '<span class="badge ok">Копия в Telegram включена</span> Центр сам присылает вам свежую копию: в течение часа после нового обращения, ответа или изменения лицензий, и раз в сутки, если панели только отмечались.'
            . ((int) $sent[1] ? ' Последняя отправка: ' . date('d.m.Y H:i', (int) $sent[1]) . ((string) ($sent[2] ?? '') !== '' ? ', не удалась: ' . hub_h((string) $sent[2]) : '') . '.' : '')
            : '<span class="badge warn">Копия в Telegram выключена</span> Подключите Telegram в «Настройках»: тогда свежая копия будет приходить вам сама, и потерять данные станет невозможно.') . '</p>'
        . '<div class="row"><a class="btn primary" href="index.php?v=storage&amp;backup=1">Скачать копию сейчас</a>'
        . ($tg ? '<form method="post" action="index.php?v=storage">' . $csrf . '<input type="hidden" name="op" value="tg"><button class="btn" type="submit">Отправить копию в Telegram</button></form>' : '') . '</div>'
        . '<h3 style="margin-top:22px">Восстановить из копии</h3><form method="post" action="index.php?v=storage" enctype="multipart/form-data" class="row">' . $csrf . '<input type="hidden" name="op" value="restore">'
        . '<input type="file" name="file" accept=".json,.gz" required><button class="btn" type="submit">Восстановить</button></form>'
        . '<p class="muted">Файлы из копии заменят текущие с теми же именами; обращения, которых в копии нет, останутся. Подходит файл, скачанный здесь или присланный в Telegram.</p></section>';
    hub_page('Данные центра', $b);
}

/* ---------- Настройки ---------- */

if ($view === 'settings') {
    $msg = '';
    $c = hub_cfg();
    $save = 'hub_cfg_save';
    if ($csrfOk && ($_POST['op'] ?? '') === 'off') {
        $c['tg_token'] = $c['tg_chat'] = $c['tg_bot'] = '';
        $save($c);
        @unlink(hub_dir() . '/notify.php');
        $msg = '<p class="ok">Уведомления в Telegram отключены.</p>';
    } elseif ($csrfOk) {
        $tok = trim((string) ($_POST['tg_token'] ?? ''));
        $chat = trim((string) ($_POST['tg_chat'] ?? ''));
        $np = (string) ($_POST['new_password'] ?? '');
        $steps = [];
        if ($tok !== '' && !preg_match('/^\d{6,12}:[A-Za-z0-9_\-]{30,60}$/', $tok)) {
            $msg = '<p class="alert">Токен бота выглядит неверно. Он состоит из цифр, двоеточия и длинной строки букв: 123456789:AAH… Скопируйте его целиком из сообщения @BotFather.</p>';
        } elseif ($chat !== '' && !preg_match('/^-?\d{4,16}$/', $chat)) {
            $msg = '<p class="alert">Номер чата состоит только из цифр. Можно оставить поле пустым: центр найдёт чат сам.</p>';
        } elseif (!HUB_SITE_AUTH && $np !== '' && strlen($np) < 10) {
            $msg = '<p class="alert">Новый пароль должен быть не короче 10 символов.</p>';
        } else {
            if ($np !== '' && !HUB_SITE_AUTH) {
                $c['admin_hash'] = password_hash($np, PASSWORD_DEFAULT);
                $steps[] = ['ok', 'Пароль изменён.'];
            }
            $token = $tok !== '' ? $tok : (string) $c['tg_token'];
            if ($token !== '') { // проверяем по шагам и говорим, на каком остановились
                [$ok, $me] = hub_tg_call($token, 'getMe', []);
                if (!$ok) {
                    $steps[] = ['alert', 'Шаг 1, проверка токена: ' . $me];
                } else {
                    $bot = (string) ($me['username'] ?? '');
                    if ($tok !== '' && $tok !== $c['tg_token'] && $chat === '') {
                        $c['tg_chat'] = ''; // новый бот: чат ищем заново
                    }
                    $c['tg_token'] = $token;
                    $c['tg_bot'] = $bot;
                    $steps[] = ['ok', 'Шаг 1: токен верный, бот @' . $bot . '.'];
                    if ($chat !== '') {
                        $c['tg_chat'] = $chat;
                    }
                    if ($c['tg_chat'] === '') {
                        [$found, $name] = hub_tg_find_chat($token);
                        if ($found !== '') {
                            $c['tg_chat'] = $found;
                            $steps[] = ['ok', 'Шаг 2: чат найден — ' . ($name !== '' ? $name . ', ' : '') . $found . '.'];
                        } else {
                            $steps[] = ['alert', 'Шаг 2: ' . ($name !== '' ? $name : 'бот @' . $bot . ' пока не получил ни одного сообщения. Откройте его в Telegram (t.me/' . $bot . '), нажмите «Запустить» и нажмите здесь «Подключить» ещё раз.')];
                        }
                    }
                    if ($c['tg_chat'] !== '') {
                        [$ok, $err] = hub_tg($token, (string) $c['tg_chat'], '✅ Dewiar Hub: уведомления о новых обращениях подключены.');
                        $steps[] = $ok ? ['ok', 'Шаг 3: проверочное сообщение отправлено. Посмотрите чат с @' . $bot . '.'] : ['alert', 'Шаг 3, отправка в чат ' . $c['tg_chat'] . ': ' . $err];
                        if ($ok) {
                            @unlink(hub_dir() . '/notify.php');
                        }
                    }
                }
            } elseif ($np === '') {
                $steps[] = ['alert', 'Вставьте токен бота.'];
            }
            $save($c);
            foreach ($steps as $st) {
                $msg .= '<p class="' . $st[0] . '">' . hub_h($st[1]) . '</p>';
            }
        }
    }
    $ne = hub_data_read(hub_dir() . '/notify.php');
    if ($ne && $msg === '') {
        $msg = '<p class="alert">Последнее уведомление (' . date('d.m H:i', (int) $ne['time']) . ') не доставлено. ' . hub_h($ne['error']) . '</p>';
    }
    $on = $c['tg_token'] !== '' && $c['tg_chat'] !== '';
    hub_page('Настройки', $msg . '<form class="panel form narrow" method="post" action="index.php?v=settings" autocomplete="off">' . $csrf
        . '<h2>Уведомления в Telegram</h2>'
        . ($on ? '<p><span class="badge ok">Подключено</span> ' . ($c['tg_bot'] !== '' ? 'бот @' . hub_h($c['tg_bot']) . ', ' : '') . 'чат ' . hub_h($c['tg_chat']) . '</p>'
            : '<ol class="steps"><li>В Telegram у <b>@BotFather</b> создайте бота командой /newbot и скопируйте токен.</li><li>Откройте созданного бота и нажмите <b>«Запустить»</b>.</li><li>Вставьте токен сюда и нажмите «Подключить».</li></ol>')
        . '<label>Токен бота<input name="tg_token" placeholder="' . ($c['tg_token'] !== '' ? 'сохранён, оставьте пустым' : '123456789:AAH…') . '"></label>'
        . '<label>Номер чата <span class="muted">необязательно: центр найдёт его сам</span><input name="tg_chat" value="' . hub_h($c['tg_chat']) . '" inputmode="numeric"></label>'
        . (HUB_SITE_AUTH ? '' : '<h2>Пароль</h2><label>Новый пароль<input type="password" name="new_password" minlength="10" autocomplete="new-password" placeholder="оставьте пустым, чтобы не менять"></label>')
        . '<div class="row"><button class="btn primary" type="submit">' . ($on ? 'Проверить и сохранить' : 'Подключить') . '</button>'
        . ($on ? '<button class="btn" type="submit" name="op" value="off">Отключить</button>' : '') . '</div>'
        . (HUB_SITE_AUTH ? '<p class="muted">Вход в центр идёт через вход сайта: сюда попадает только суперадминистратор.</p>' : '') . '</form>'
        . (!HUB_SITE_AUTH && is_file(hub_dir() . '/ADMIN-PASSWORD.php') ? '<p class="alert">Файл data/ADMIN-PASSWORD.php с первым паролем всё ещё лежит на сервере. Удалите его.</p>' : ''));
}

/* ---------- Готовые ответы из файла: сразу во много обращений ---------- */

if ($view === 'answers') {
    $json = '';
    if ($csrfOk) {
        $json = isset($_FILES['file']) && is_uploaded_file((string) $_FILES['file']['tmp_name']) && $_FILES['file']['size'] <= 400000
            ? (string) file_get_contents((string) $_FILES['file']['tmp_name']) : (string) ($_POST['json'] ?? '');
    }
    $p = $json !== '' ? hub_answers_parse($json) : null;
    $form = '<form class="panel form" method="post" action="index.php?v=answers" enctype="multipart/form-data">' . $csrf
        . '<label>Файл ответов (.json)<input type="file" name="file" accept=".json,application/json"></label>'
        . '<label>или вставьте его содержимое<textarea name="json" rows="5" placeholder="{&quot;answers&quot;:[{&quot;id&quot;:&quot;…&quot;,&quot;text&quot;:&quot;…&quot;}]}"></textarea></label>'
        . '<div class="row"><button class="btn primary" type="submit">Показать, что будет отправлено</button></div></form>'
        . '<p class="muted">Это шаг 2: сюда загружается файл ответов, который вернул помощник после разбора. Сам файл обращений для разбора скачивается на странице «Обращения» (шаг 1). Перед отправкой вы увидите каждый ответ. '
        . 'В файле могут быть ответы по номерам обращений и одна рассылка всем устройствам.</p>'
        . '<details class="panel"><summary><b>Как устроен файл ответов</b></summary><pre class="mono">' . hub_h("{\n  \"answers\": [\n    {\"id\": \"номер обращения\", \"text\": \"Текст ответа\", \"fixed_in\": \"0.27.0\"},\n    {\"id\": \"номер другого обращения\", \"text\": \"Текст ответа\", \"open\": true}\n  ],\n"
            . "  \"broadcast\": {\"text\": \"Письмо всем устройствам\", \"below\": \"0.27.0\"}\n}") . '</pre>'
        . '<p class="muted">Номер обращения виден в скачанном файле (поле id) и в адресе страницы обращения. После отправки ответа обращение закрывается само; если человек напишет снова, оно вернётся в «Нужен ваш ответ». «open»: true оставляет обращение открытым как напоминание. «fixed_in» — версия панели с исправлением: для обращения, оставленного открытым, это значит «закрыть, когда пользователь обновится». Раздел broadcast необязателен; «below» ограничивает рассылку панелями ниже указанной версии.</p></details>';
    if ($p === null || $p['error'] !== '') {
        hub_page('Загрузить готовые ответы', ($p ? '<p class="alert">' . hub_h($p['error']) . '</p>' : (HUB_FORM_REJECTED ? '' : '')) . '<p><a class="btn" href="index.php">← К списку</a></p>' . $form);
    }
    $good = array_values(array_filter($p['answers'], function ($a) {
        return $a[0] !== null;
    }));
    if (!empty($_POST['sure'])) {
        foreach ($good as $a) {
            hub_reply($a[0], $a[2], $a[3], $a[4]);
        }
        $sent = 0;
        if ($p['broadcast'] && !empty($_POST['with_broadcast'])) {
            $bulk = bin2hex(random_bytes(5));
            foreach ($p['broadcast'][2] as $d) {
                hub_msg_create($d, $p['broadcast'][0], $bulk);
                $sent++;
            }
        }
        hub_page('Готово', '<p class="ok">Ответов отправлено: ' . count($good) . ($sent ? ', писем в рассылке: ' . $sent : '') . '.</p><p><a class="btn" href="index.php">К списку обращений</a></p>');
    }
    $b = '<p><a class="btn" href="index.php?v=answers">← Другой файл</a></p>';
    foreach ($p['answers'] as $a) {
        $b .= '<section class="panel">' . ($a[0]
            ? '<div class="meta"><span class="badge ' . ($a[0]['type'] === 'bug' ? 'bad' : 'info') . '">' . ['bug' => 'Ошибка', 'idea' => 'Идея', 'msg' => 'Сообщение'][$a[0]['type']] . '</span>'
                . ($a[3] ? '<span class="badge ok">закроется само</span>' : '<span class="badge warn">останется открытым</span>') . ($a[4] !== '' ? '<span class="badge info">закроется после обновления до ' . hub_h($a[4]) . '</span>' : '') . '<span class="muted">' . hub_h($a[1]) . ' · панель ' . hub_h($a[0]['version'] ?: '?') . '</span></div>'
                . '<p class="muted">' . hub_h(mb_substr((string) preg_replace('/\s+/', ' ', $a[0]['text']), 0, 260)) . '…</p>'
            : '<p class="alert">Обращения ' . hub_h($a[1]) . ' нет (удалено?). Этот ответ отправлен не будет.</p>')
            . '<div class="msg dev"><div class="text">' . nl2br(hub_h($a[2])) . '</div></div></section>';
    }
    if ($p['broadcast']) {
        $b .= '<section class="panel"><div class="meta"><span class="badge ok">Рассылка</span><span class="muted">устройств: ' . count($p['broadcast'][2])
            . ($p['broadcast'][1] !== '' ? ' · только панель ниже версии ' . hub_h($p['broadcast'][1]) : ' · всем') . '</span></div><div class="msg dev"><div class="text">' . nl2br(hub_h($p['broadcast'][0])) . '</div></div></section>';
    }
    $b .= '<form method="post" action="index.php?v=answers" class="panel row">' . $csrf . '<input type="hidden" name="sure" value="1"><textarea name="json" hidden>' . hub_h($json) . '</textarea>'
        . ($p['broadcast'] ? '<label class="check"><input type="checkbox" name="with_broadcast" value="1" checked> отправить и рассылку (' . count($p['broadcast'][2]) . ')</label>' : '')
        . '<button class="btn primary" type="submit">Отправить ответов: ' . count($good) . '</button><a class="btn" href="index.php">Отмена</a></form>';
    hub_page('Проверьте ответы', $b);
}

/* ---------- Одна рассылка: кому ушла и что с ней ---------- */

if (isset($_GET['bulk'])) {
    $bulk = substr((string) preg_replace('/[^a-f0-9]/', '', (string) $_GET['bulk']), 0, 10);
    $rows = array_values(array_filter(hub_tickets_all(), function ($x) use ($bulk) {
        return $bulk !== '' && ($x['bulk'] ?? '') === $bulk;
    }));
    if (!$rows) {
        hub_page('Не найдено', '<p class="alert">Такой рассылки нет.</p><p><a class="btn" href="index.php">← К списку</a></p>');
    }
    $n = ['read' => 0, 'got' => 0, 'reply' => 0];
    $list = '';
    foreach ($rows as $x) {
        $ld = hub_last_dev_time($x);
        $replied = (bool) array_filter((array) $x['messages'], function ($m) {
            return ($m['from'] ?? '') === 'user';
        });
        $read = (int) ($x['read'] ?? 0) >= $ld;
        $got = (int) ($x['delivered'] ?? 0) >= $ld;
        $n['reply'] += $replied ? 1 : 0;
        $n['read'] += $read ? 1 : 0;
        $n['got'] += $got ? 1 : 0;
        $d = hub_device_find((string) $x['install']);
        $st = $replied ? ['warn', 'Ответил'] : ($read ? ['ok', 'Прочитано'] : ($got ? ['info', 'Доставлено'] : ['none', 'В пути']));
        $list .= '<a class="item" href="index.php?id=' . hub_h($x['id']) . '"><span class="badge ' . $st[0] . '">' . $st[1] . '</span><span class="title">' . hub_h($d ? hub_device_label($d) : 'устройство ' . substr((string) $x['install'], 0, 8))
            . '</span><span class="muted">' . hub_h($x['version']) . '</span><span></span></a>';
    }
    hub_page('Рассылка', '<p><a class="btn" href="index.php">← К списку</a></p><section class="panel"><div class="meta"><span class="badge ok">Рассылка</span><span class="muted">' . date('d.m.Y H:i', (int) $rows[0]['created'])
        . ' · устройств: ' . count($rows) . ' · доставлено: ' . $n['got'] . ' · прочитано: ' . $n['read'] . ' · ответили: ' . $n['reply'] . '</span></div>'
        . '<div class="msg dev"><div class="text">' . nl2br(hub_h($rows[0]['text'])) . '</div></div></section><section class="panel list">' . $list . '</section>');
}

/* ---------- Одно обращение ---------- */

$typeName = ['bug' => 'Ошибка', 'idea' => 'Идея', 'msg' => 'Сообщение'];
$typeBadge = ['bug' => 'bad', 'idea' => 'info', 'msg' => 'ok'];
$statusName = ['new' => ['warn', 'Нужен ответ'], 'answered' => ['ok', 'Отвечено'], 'closed' => ['none', 'Закрыто']];

if (isset($_GET['id'])) {
    $t = hub_ticket_load((string) $_GET['id']);
    if (!$t) {
        hub_page('Не найдено', '<p class="alert">Такого обращения нет.</p><p><a class="btn" href="index.php">← К списку</a></p>');
    }
    if ($csrfOk) {
        $op = (string) ($_POST['op'] ?? '');
        if ($op === 'delete' && empty($_POST['sure'])) { // сначала переспрашиваем
            hub_page('Удалить обращение?', '<div class="confirm"><p>' . hub_h(mb_substr((string) preg_replace('/\s+/', ' ', $t['text']), 0, 200)) . '</p>'
                . '<p class="muted">Обращение, переписка и диагностика будут удалены без возможности вернуть. У пользователя в панели останется его копия, но новые сообщения по ней приходить перестанут.</p>'
                . '<form method="post" action="index.php?id=' . hub_h($t['id']) . '" class="row">' . $csrf . '<input type="hidden" name="sure" value="1">'
                . '<button class="btn danger" type="submit" name="op" value="delete" style="margin-left:0">Да, удалить</button><a class="btn" href="index.php?id=' . hub_h($t['id']) . '">Отмена</a></form></div>');
        }
        if ($op === 'delete') {
            unlink((string) hub_ticket_path($t['id']));
            @unlink((string) hub_shot_path($t['id']));
            header('Location: index.php');
            exit;
        }
        if ($op === 'reopen') { // возвращаем туда, где обращение было: ждёт ответа или отвечено
            $last = $t['messages'] ? end($t['messages']) : null;
            $t['status'] = ($last ? $last['from'] === 'dev' : $t['type'] === 'msg') ? 'answered' : 'new';
            unset($t['closed_auto']);
        }
        if ($op === 'unfix') {
            unset($t['fixed_in']);
        }
        hub_reply($t, hub_clean_text($_POST['text'] ?? '', 6000), $op === 'close', $op === 'fixed' ? hub_version_clean($_POST['fixed_in'] ?? '') : '');
        header('Location: index.php?id=' . $t['id']);
        exit;
    }
    if (!empty($t['unread'])) { // отмечаем прочитанным, не меняя порядок в списке
        $t['unread'] = false;
        hub_data_write((string) hub_ticket_path($t['id']), $t);
    }
    $st = $statusName[$t['status']] ?? $statusName['new'];
    $mine = $t['type'] === 'msg'; // переписку начали вы
    if ($mine && $t['status'] === 'answered') {
        $st = ['info', 'Отправлено'];
    } elseif ($t['status'] === 'answered' && !empty($t['fixed_in'])) {
        $st = ['info', 'Ждёт обновления до ' . $t['fixed_in']];
    }
    // Что делать с обращением дальше: одна строка, чтобы не гадать
    $nextStep = $mine ? '' : ($t['status'] === 'new' ? 'Пользователь ждёт вашего ответа.'
        : ($t['status'] === 'closed' ? (!empty($t['closed_auto']) ? 'Закрыто само: панель пользователя обновилась до ' . hub_h($t['closed_auto']) . '.' : 'Закрыто.') . ' Если пользователь напишет снова, обращение вернётся в «Нужен ваш ответ».'
        : (!empty($t['fixed_in']) ? 'Делать ничего не нужно: обращение закроется само, когда пользователь обновит панель до ' . hub_h($t['fixed_in']) . '.'
            : 'Вы ответили, но обращение открыто. Если вопрос решён — закройте. Если исправление вышло в новой версии — укажите её, и обращение закроется само после обновления. Если обещали сделать позже — оставьте открытым как напоминание.')));
    $dev = hub_device_find((string) ($t['install'] ?? ''));
    $b = '<form class="row actions" method="post" action="index.php?id=' . hub_h($t['id']) . '">' . $csrf . '<a class="btn" href="index.php">← К списку</a>'
        . '<a class="btn" href="index.php?dl=' . hub_h($t['id']) . '" title="Обращение с диагностикой одним файлом: его можно передать на разбор">Скачать для разбора</a>'
        . ($dev ? '<a class="btn" href="index.php?v=write&amp;to=' . hub_h($dev['install']) . '">Новое сообщение этому устройству</a>' : '')
        . ($mine ? '' : ($t['status'] === 'closed' ? '<button class="btn push" type="submit" name="op" value="reopen">Открыть снова</button>'
            : '<button class="btn primary push" type="submit" name="op" value="close">Закрыть: вопрос решён</button>')) . '</form>';
    $b .= '<section class="panel"><div class="meta"><span class="badge ' . $typeBadge[$t['type']] . '">' . $typeName[$t['type']] . '</span><span class="badge ' . $st[0] . '">' . $st[1] . '</span>'
        . '<span class="muted">' . date('d.m.Y H:i', (int) $t['created']) . ' · панель ' . hub_h($t['version'] ?: '?') . ($t['page'] !== '' ? ' · страница ' . hub_h($t['page']) : '') . '</span></div>'
        . '<p class="muted">' . ($mine ? 'Кому: ' : 'От кого: ') . ($dev ? '<a href="index.php?v=licenses#k' . substr(md5($dev['key']), 0, 8) . '"><b>' . hub_h($dev['owner'] !== '' ? $dev['owner'] : 'владелец не представился') . '</b></a> · ' . hub_h(hub_device_label($dev, false))
            : 'устройства нет в списке (лицензия удалена или панель без лицензии)') . '</p>'
        . '<div class="msg ' . ($mine ? 'dev' : 'user') . '">' . ($mine ? '<div class="who">Вы · ' . date('d.m.Y H:i', (int) $t['created']) . '</div>' : '') . '<div class="text">' . nl2br(hub_h($t['text'])) . '</div></div>'
        . ($t['contact'] !== '' ? '<p class="muted">Контакт для связи: ' . hub_h($t['contact']) . '</p>' : '') . '</section>'
        . ($nextStep !== '' ? '<p class="next"><b>Что дальше.</b> ' . $nextStep . '</p>' : '');
    foreach ($t['messages'] as $m) {
        $b .= '<div class="msg ' . ($m['from'] === 'dev' ? 'dev' : 'user') . '"><div class="who">' . ($m['from'] === 'dev' ? 'Вы' : 'Пользователь') . ' · ' . date('d.m.Y H:i', (int) $m['time']) . '</div><div class="text">' . nl2br(hub_h($m['text'])) . '</div></div>';
    }
    $lastDev = hub_last_dev_time($t);
    $end = $t['messages'] ? end($t['messages']) : null;
    if ($lastDev > 0 && (!$end || $end['from'] === 'dev')) { // судьба вашего последнего сообщения
        $read = (int) ($t['read'] ?? 0) >= $lastDev;
        $got = (int) ($t['delivered'] ?? 0) >= $lastDev;
        $b .= '<p class="receipt"><span class="badge ' . ($read ? 'ok' : ($got ? 'info' : 'none')) . '">' . ($read ? 'Прочитано' : ($got ? 'Доставлено' : 'В пути')) . '</span> <span class="muted">'
            . ($read ? 'Человек открыл переписку ' . date('d.m.Y H:i', (int) $t['read']) . '.' : ($got ? 'Панель забрала сообщение ' . date('d.m.Y H:i', (int) $t['delivered']) . ', человек его ещё не открывал.'
                : 'Панель заберёт сообщение, когда её откроют в браузере.' . ($mine && version_compare((string) ($t['version'] ?: '0'), '0.21.0', '<') ? ' На сервере панель ' . hub_h($t['version'] ?: '?') . ': письмо дойдёт после обновления до 0.21.0.' : ''))) . '</span></p>';
    }
    $b .= '<form class="panel form" method="post" action="index.php?id=' . hub_h($t['id']) . '">' . $csrf . '<label>' . ($mine ? 'Ещё сообщение' : 'Ответ пользователю') . '<textarea name="text" rows="5" placeholder="Появится у пользователя прямо в панели"></textarea></label><div class="row">'
        . '<button class="btn primary" type="submit" name="op" value="reply">' . ($mine ? 'Отправить' : 'Ответить') . '</button>'
        . ($t['status'] === 'closed' ? '<button class="btn" type="submit" name="op" value="reopen">Открыть снова</button>' : '<button class="btn" type="submit" name="op" value="close">' . ($mine ? 'Закрыть переписку' : 'Закрыть: вопрос решён') . '</button>')
        . '<button class="btn danger" type="submit" name="op" value="delete" formnovalidate>Удалить обращение</button></div>'
        . (!$mine && $t['status'] !== 'closed' ? '<div class="row fixrow"><span>Сделано или исправлено в версии</span><input type="text" name="fixed_in" value="' . hub_h((string) ($t['fixed_in'] ?? '')) . '" placeholder="0.27.0" inputmode="decimal">'
            . '<button class="btn" type="submit" name="op" value="fixed">Закрыть после обновления</button>' . (!empty($t['fixed_in']) ? '<button class="btn" type="submit" name="op" value="unfix">Убрать отметку</button>' : '')
            . '<span class="muted">Обращение закроется само, когда пользователь обновит панель. Если вы ему ещё не отвечали и поле ответа пустое, уйдёт короткое «Исправлено в версии…» (на идею — «Сделано в версии…»).</span></div>' : '')
        . '</form>';
    if (!empty($t['shot']) && is_file((string) hub_shot_path($t['id']))) {
        $src = 'index.php?shot=' . hub_h($t['id']);
        $b .= '<div class="panel shot"><div class="row"><b>Снимок страницы</b><span class="muted">то, что было на экране пользователя, когда он нажал на жучка</span>'
            . '<a class="btn" href="' . $src . '&amp;save=1">Скачать</a></div><a href="' . $src . '" target="_blank" rel="noopener"><img src="' . $src . '" alt="Снимок страницы панели" loading="lazy"></a></div>';
    }
    if (!empty($t['diag'])) {
        $b .= '<details class="panel"><summary><b>Диагностика с сервера пользователя</b> <span class="muted">' . number_format(strlen((string) json_encode($t['diag'])) / 1024, 0, ',', ' ') . ' КБ</span></summary><pre>'
            . hub_h(json_encode($t['diag'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) . '</pre></details>';
    }
    hub_page($typeName[$t['type']] . ' ' . $t['id'], $b);
}

/* ---------- Список ---------- */

$all = hub_tickets_all();
$ft = (string) ($_GET['t'] ?? '');
$fs = (string) ($_GET['s'] ?? 'open');
$cnt = hub_counts($all);
$owners = [];
foreach (hub_devices() as $d) {
    $owners[$d['install']] = $d['owner'];
}
// Порядок в списке: сначала то, что ждёт ответа, затем отвеченное, но не решённое, затем письма автора, затем закрытое
$rank = function (array $x): int {
    return $x['status'] === 'new' ? 0 : ($x['status'] === 'closed' ? 3 : ($x['type'] === 'msg' ? 2 : 1));
};
$list = array_filter($all, function ($x) use ($ft, $fs, $rank) {
    $ok = $fs === 'all' || ($fs === 'open' && $x['status'] !== 'closed') || ($fs === 'work' && $rank($x) === 1) || $x['status'] === $fs;
    return $ok && ($ft === '' || $x['type'] === $ft);
});
usort($list, function ($a, $b) use ($rank) {
    return $rank($a) <=> $rank($b) ?: $b['updated'] <=> $a['updated'];
});
$link = function (string $t, string $s, string $label) use ($ft, $fs): string {
    return '<a href="index.php?t=' . $t . '&amp;s=' . $s . '"' . ($t === $ft && $s === $fs ? ' class="on"' : '') . '>' . $label . '</a>';
};
$tile = function (string $s, int $n, string $label, string $hint, string $cls) use ($ft, $fs): string {
    return '<a class="stat tile ' . $cls . ($fs === $s && $ft === '' ? ' on' : '') . '" href="index.php?s=' . $s . '"><b>' . $n . '</b><span>' . $label . '</span><small>' . $hint . '</small></a>';
};
$parts = function (array $p): string {
    $out = [];
    foreach ($p as $label => $n) {
        if ($n) {
            $out[] = $label . ': ' . $n;
        }
    }
    return implode(' · ', $out);
};
$tiles = '<div class="stats">'
    . $tile('new', $cnt['wait'], 'Нужен ваш ответ', $cnt['wait'] ? $parts(['ошибки' => $cnt['wait_bug'], 'идеи' => $cnt['wait_idea'], 'ответы на письма' => $cnt['wait_msg']]) : 'всем ответили', $cnt['wait'] ? 'warn' : 'calm')
    . $tile('work', $cnt['work'], 'Отвечено, не закрыто', $cnt['work'] ? ($parts(['закроются сами после обновления' => $cnt['upd'], 'на ваше решение' => $cnt['work'] - $cnt['upd']])) : 'открытых нет', $cnt['work'] - $cnt['upd'] ? 'info' : 'calm')
    . $tile('closed', $cnt['done'], 'Закрыто', 'архив', 'calm') . '</div>';
$q = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
if ($q !== '') {
    $list = array_filter($list, function ($x) use ($q, $owners) {
        return mb_strpos(mb_strtolower($x['text'] . ' ' . $x['id'] . ' ' . ($x['contact'] ?? '') . ' ' . ($x['version'] ?? '') . ' ' . ($owners[$x['install'] ?? ''] ?? '')), $q) !== false;
    });
}

// Действия со списком: закрыть одно, закрыть отмеченные, отметить версию с исправлением, ответить отмеченным
if ($csrfOk && ($_POST['op'] ?? '') === 'batch') {
    $do = (string) ($_POST['do'] ?? 'reply');
    $one = (string) ($_POST['closeone'] ?? '');
    $ids = $one !== '' ? [$one] : array_slice(array_unique(array_filter(array_map('strval', (array) ($_POST['ids'] ?? [])))), 0, 300);
    $do = $one !== '' ? 'close' : $do;
    $text = $do === 'reply' ? hub_clean_text($_POST['text'] ?? '', 6000) : '';
    $close = $do === 'close' || ($do === 'reply' && !empty($_POST['close']));
    $fixed = $do === 'fixed' ? hub_version_clean($_POST['fixed_in'] ?? '') : '';
    $picked = array_values(array_filter(array_map('hub_ticket_load', $ids)));
    $back = 'index.php?' . ($ft !== '' ? 't=' . $ft . '&' : '') . 's=' . rawurlencode($fs);
    if (!$picked) {
        $batchErr = 'Сначала отметьте обращения галочками.';
    } elseif ($do === 'reply' && $text === '') {
        $batchErr = 'Напишите текст ответа.';
    } elseif ($do === 'fixed' && $fixed === '') {
        $batchErr = 'Укажите версию панели, в которой вышло исправление, например 0.27.0.';
    } elseif ($do === 'reply' && empty($_POST['sure'])) { // текст уходит людям: сначала показываем, куда
        $rows = '';
        foreach ($picked as $t) {
            $rows .= '<li><span class="badge ' . $typeBadge[$t['type']] . '">' . $typeName[$t['type']] . '</span> ' . hub_h(mb_substr((string) preg_replace('/\s+/', ' ', $t['text']), 0, 120)) . '<input type="hidden" name="ids[]" value="' . hub_h($t['id']) . '"></li>';
        }
        hub_page('Отправить ответ?', '<form method="post" action="' . hub_h($back) . '" class="confirm">' . $csrf . '<input type="hidden" name="op" value="batch"><input type="hidden" name="do" value="reply"><input type="hidden" name="sure" value="1">'
            . ($close ? '<input type="hidden" name="close" value="1">' : '')
            . '<p>Ответ уйдёт в обращения: <b>' . count($picked) . '</b>' . ($close ? ', после ответа они будут закрыты' : '') . '.</p><ul class="picked">' . $rows . '</ul>'
            . '<div class="msg dev"><div class="text">' . nl2br(hub_h($text)) . '</div></div><textarea name="text" hidden>' . hub_h($text) . '</textarea>'
            . '<div class="row"><button class="btn primary" type="submit">Да, отправить</button><a class="btn" href="' . hub_h($back) . '">Отмена</a></div></form>');
    } else {
        foreach ($picked as $t) {
            hub_reply($t, $text, $close, $fixed);
        }
        header('Location: ' . $back . '&done=' . count($picked) . '&what=' . ($fixed !== '' ? 'fixed' : ($text !== '' ? 'reply' : 'close')));
        exit;
    }
}
$doneMsg = '';
if (isset($_GET['done'])) {
    $doneMsg = ['fixed' => 'Отмечено исправленными: %d. Они закроются сами, когда пользователи обновят панель.', 'close' => 'Закрыто обращений: %d.', 'reply' => 'Ответ отправлен в обращения: %d.'][(string) ($_GET['what'] ?? 'reply')] ?? 'Готово: %d.';
    $doneMsg = '<p class="ok">' . sprintf($doneMsg, (int) $_GET['done']) . '</p>';
}

$ne = hub_data_read(hub_dir() . '/notify.php');
$qs = ($ft !== '' ? '&amp;t=' . $ft : '') . '&amp;s=' . hub_h($fs);
$b = ($ne ? '<p class="alert">Уведомление в Telegram (' . date('d.m H:i', (int) $ne['time']) . ') не доставлено. ' . hub_h($ne['error']) . ' <a href="index.php?v=settings">Настройки</a></p>' : '')
    . (hub_rollback() ? '<p class="alert"><b>Данные центра вернулись к более раннему состоянию:</b> часть ответов и обращений потеряна. <a href="index.php?v=storage">Что случилось и что делать</a></p>'
        : (hub_disk_kind(hub_dir()) === 'ephemeral' ? '<p class="alert"><b>Данные центра лежат на временном диске контейнера</b> и пропадут при следующей выкладке сайта. <a href="index.php?v=storage">Что с этим сделать</a></p>'
            : (hub_dir() === hub_dir_inside() && !getenv('DEWIAR_HUB_DATA') ? '<p class="notice">Данные центра лежат внутри папки с его файлами и могут пропасть при обновлении. <a href="index.php?v=storage">Вынести их оттуда</a></p>' : '')))
    . (!empty($batchErr) ? '<p class="alert">' . hub_h($batchErr) . '</p>' : '') . $doneMsg
    . $tiles
    . '<div class="bar"><div class="seg">' . $link('', 'open', 'Все открытые') . $link('bug', 'open', 'Ошибки: ' . $cnt['bug']) . $link('idea', 'open', 'Идеи: ' . $cnt['idea']) . $link('msg', 'open', 'Мои письма: ' . $cnt['mine']) . $link('', 'all', 'Все, с закрытыми') . '</div>'
    . '</div>'
    . '<section class="panel flow"><div class="step"><i>1</i><div><b>Скачать обращения для разбора</b><p class="muted">Файл с текстами и диагностикой. Его вы передаёте помощнику, чтобы он разобрал ошибки и подготовил ответы. Пользователям ничего не отправляется.</p>'
    . '<div class="row">' . ($cnt['wait'] ? '<a class="btn" href="index.php?dl=new">Скачать ждущие ответа: ' . $cnt['wait'] . '</a>' : '<span class="btn off">Ждущих ответа нет</span>')
    . ($cnt['work'] ? '<a class="btn" href="index.php?dl=open">Скачать все открытые: ' . ($cnt['wait'] + $cnt['work']) . '</a>' : '') . '</div></div></div>'
    . '<div class="step"><i>2</i><div><b>Загрузить готовые ответы</b><p class="muted">Файл ответов, который вернул помощник. Вы увидите каждый ответ рядом с обращением; пользователям он уйдёт только после вашего подтверждения. Отвеченные обращения закроются сами.</p>'
    . '<div class="row"><a class="btn" href="index.php?v=answers">Загрузить файл ответов</a></div></div></div></section>'
    . '<form class="search" method="get" action="index.php"><input type="hidden" name="t" value="' . hub_h($ft) . '"><input type="hidden" name="s" value="' . hub_h($fs) . '">'
    . '<input type="search" name="q" value="' . hub_h((string) ($_GET['q'] ?? '')) . '" placeholder="Поиск по тексту, владельцу, версии, номеру обращения"><button class="btn" type="submit">Найти</button>'
    . ($q !== '' ? '<a class="btn" href="index.php?' . ltrim($qs, '&amp;') . '">Сбросить</a>' : '') . '</form>';
if (!$list) {
    $b .= '<section class="panel"><p class="muted">Обращений нет.</p></section>';
} else {
    $b .= '<form method="post" action="index.php?' . ltrim($qs, '&amp;') . '" id="batch">' . $csrf . '<input type="hidden" name="op" value="batch"><section class="panel list">';
    $bulkSeen = [];
    $groupName = ['Нужен ваш ответ', 'Отвечено, не закрыто', 'Мои письма пользователям', 'Закрыто'];
    $groupSize = array_count_values(array_map($rank, $list));
    $prev = -1;
    foreach ($list as $x) {
        if (($r = $rank($x)) !== $prev && count($groupSize) > 1) {
            $b .= '<div class="group g' . $r . '">' . $groupName[$r] . ($r !== 2 ? ' <span>' . $groupSize[$r] . '</span>' : '') . '</div>';
        }
        $prev = $r;
        $userWrote = (bool) array_filter((array) ($x['messages'] ?? []), function ($m) {
            return ($m['from'] ?? '') === 'user';
        });
        if (!empty($x['bulk']) && !$userWrote) { // рассылка: одна строка на все письма, пока на них не ответили
            if (isset($bulkSeen[$x['bulk']])) {
                continue;
            }
            $bulkSeen[$x['bulk']] = true;
            $same = array_filter($all, function ($y) use ($x) {
                return ($y['bulk'] ?? '') === $x['bulk'];
            });
            $readN = count(array_filter($same, function ($y) {
                return (int) ($y['read'] ?? 0) >= hub_last_dev_time($y);
            }));
            $b .= '<div class="pick"><span></span><a class="item" href="index.php?bulk=' . hub_h($x['bulk']) . '"><span class="badge ok">Рассылка</span><span class="title">' . hub_h(mb_substr((string) preg_replace('/\s+/', ' ', $x['text']), 0, 110))
                . '</span><span class="muted">устройств: ' . count($same) . ' · ' . date('d.m H:i', (int) $x['created']) . '</span><span class="badge ' . ($readN ? 'ok' : 'none') . '">прочитали: ' . $readN . '</span></a></div>';
            continue;
        }
        $st = $statusName[$x['status']] ?? $statusName['new'];
        if ($x['type'] === 'msg' && $x['status'] === 'answered') {
            $ld = hub_last_dev_time($x);
            $st = (int) ($x['read'] ?? 0) >= $ld ? ['ok', 'Прочитано'] : ((int) ($x['delivered'] ?? 0) >= $ld ? ['info', 'Доставлено'] : ['none', 'В пути']);
        }
        if ($r === 1 && !empty($x['fixed_in'])) {
            $st = ['info', 'Ждёт обновления до ' . hub_h($x['fixed_in'])];
        } elseif ($r === 3 && !empty($x['closed_auto'])) {
            $st = ['none', 'Закрыто после обновления'];
        }
        $who = (string) ($owners[$x['install'] ?? ''] ?? '');
        $b .= '<div class="pick"><input type="checkbox" name="ids[]" value="' . hub_h($x['id']) . '" aria-label="Выбрать обращение">'
            . '<a class="item' . (!empty($x['unread']) ? ' unread' : '') . '" href="index.php?id=' . hub_h($x['id']) . '"><span class="badge ' . $typeBadge[$x['type']] . '">' . $typeName[$x['type']] . '</span>'
            . '<span class="title">' . ($who !== '' ? '<b>' . hub_h($who) . ':</b> ' : '') . hub_h(mb_substr((string) preg_replace('/\s+/', ' ', $x['text']), 0, 110)) . '</span><span class="muted">' . hub_h($x['version']) . ' · ' . date('d.m H:i', (int) $x['updated']) . '</span>'
            . '<span class="badge ' . $st[0] . '">' . $st[1] . '</span></a>'
            . ($r === 1 ? '<button class="btn small" type="submit" name="closeone" value="' . hub_h($x['id']) . '" title="Вопрос решён, убрать из открытых">Закрыть</button>' : '<span></span>') . '</div>';
    }
    $b .= '</section><p class="muted" id="pick-hint">Отметьте обращения галочками, чтобы закрыть несколько сразу или ответить всем одним сообщением.</p>'
        . '<section class="panel form batch" id="pick-panel"><b>Что сделать с отмеченными<span id="pick-n"></span></b>'
        . '<div class="act"><button class="btn" type="submit" name="do" value="close">Закрыть: вопрос решён</button><span class="muted">Уйдут в «Закрыто». Если человек напишет снова, обращение вернётся.</span></div>'
        . '<div class="act"><span class="row"><input type="text" name="fixed_in" placeholder="0.27.0" inputmode="decimal" aria-label="Версия панели с исправлением">'
        . '<button class="btn" type="submit" name="do" value="fixed">Сделано в этой версии</button></span><span class="muted">Закроются сами, когда пользователь обновит панель до этой версии. Тем, кому вы ещё не ответили, уйдёт короткое сообщение: «Исправлено в версии…» на ошибку, «Сделано в версии…» на идею.</span></div>'
        . '<div class="act wide"><textarea name="text" rows="3" placeholder="Один ответ всем отмеченным. Каждый увидит его в своей панели, в своём обращении.">' . hub_h((string) ($_POST['text'] ?? '')) . '</textarea>'
        . '<span class="row"><button class="btn primary" type="submit" name="do" value="reply">Ответить отмеченным</button><label class="check"><input type="checkbox" name="close" value="1" checked> и сразу закрыть</label>'
        . '<button class="btn" type="button" id="pick-all">Отметить все в списке</button></span></div></section></form><script src="hub.js?v=' . (int) @filemtime(__DIR__ . '/hub.js') . '"></script>';
}
hub_page('Обращения', $b . '<details class="panel how"><summary><b>Как здесь всё устроено</b></summary>'
    . '<p><b>Нужен ваш ответ</b> — человек написал и ждёт. Ответьте: по одному, нескольким сразу или файлом готовых ответов.</p>'
    . '<p><b>Отвечено, не закрыто</b> — вы ответили. Дальше одно из трёх: вопрос решён — «Закрыть»; исправление вышло в новой версии — укажите версию, и обращение закроется само, когда человек обновит панель; '
    . 'обещали сделать позже — оставьте открытым, оно будет напоминать о себе в этом счётчике.</p>'
    . '<p><b>Закрыто</b> — архив. Если человек напишет в закрытое обращение, оно вернётся в «Нужен ваш ответ».</p>'
    . '<p class="muted">Написать первым можно из раздела «Устройства»: «Написать» в строке устройства или «Написать всем».</p></details>');
