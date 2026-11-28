<?php
// Dewiar Hub — кабинет владельца: обращения пользователей панели, ответы, выгрузка пакетов.
declare(strict_types=1);
require __DIR__ . '/lib/hub.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'");

$first = hub_init();
$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('dewiarhub');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$csrfOk = $post && hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));
$csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';

function page(string $title, string $body, bool $nav = true): void
{
    ?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?> — Dewiar Hub</title>
<link rel="icon" href="favicon.ico" sizes="any">
<link rel="stylesheet" href="style.css">
</head>
<body>
<header class="top">
  <a class="brand" href="index.php"><svg class="mark" viewBox="4 4 24 24" aria-hidden="true"><rect x="4" y="4" width="24" height="24" rx="5.5" fill="#141414"/><path fill="#fff" d="M8.500 8.500H14.800V12.500H12.500V19.700H19.700V12.500H17.500V8.500H23.500V23.500H8.500Z"/></svg> Dewiar Hub</a>
  <?php if ($nav): ?><nav><a href="index.php">Обращения</a><a href="index.php?v=settings">Настройки</a>
  <form method="post" action="index.php?v=logout"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button class="btn" type="submit">Выйти</button></form></nav><?php endif; ?>
</header>
<main>
<h1><?= h($title) ?></h1>
<?= $body ?>
</main>
</body>
</html><?php
    exit;
}

/* ---------- Первый запуск и вход ---------- */

if ($first) {
    page('Центр обращений создан', '<section class="panel"><p class="ok">Готово: центр обращений работает.</p>'
        . '<p>Пароль администратора создан автоматически и записан в файл на сервере:</p><p class="mono">data/ADMIN-PASSWORD.php</p>'
        . '<p>Откройте этот файл по FTP (в браузере он не показывается), запомните пароль и удалите файл. Затем <a href="index.php">войдите</a>.</p></section>', false);
}

$view = (string) ($_GET['v'] ?? '');
if ($view === 'logout' && $csrfOk) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}
if (empty($_SESSION['admin'])) {
    $err = '';
    if ($post) {
        if (!$csrfOk) {
            $err = 'Сессия устарела, обновите страницу.';
        } elseif (!rate_ok('login:' . client_addr(), 8)) {
            $err = 'Слишком много попыток. Повторите через час.';
        } elseif (password_verify((string) ($_POST['password'] ?? ''), (string) hub_cfg()['admin_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
            header('Location: index.php');
            exit;
        } else {
            sleep(1);
            $err = 'Неверный пароль.';
        }
    }
    page('Вход', ($err !== '' ? '<p class="alert">' . h($err) . '</p>' : '') . '<form class="panel form narrow" method="post" action="index.php" autocomplete="off">' . $csrf
        . '<label>Пароль администратора<input type="password" name="password" required autofocus></label><button class="btn primary" type="submit">Войти</button></form>'
        . (is_file(hub_dir() . '/ADMIN-PASSWORD.php') ? '<p class="muted">Первый пароль лежит на сервере в файле <span class="mono">data/ADMIN-PASSWORD.php</span>. Откройте его по FTP: в браузере он не показывается.</p>' : ''), false);
}

/* ---------- Выгрузка пакетов (чтобы приложить к разбору) ---------- */

function package(array $t): array
{
    unset($t['key'], $t['from'], $t['unread']);
    $t['created_text'] = date('Y-m-d H:i', (int) $t['created']);
    return $t;
}

if (isset($_GET['dl'])) {
    $dl = (string) $_GET['dl'];
    if ($dl === 'new') {
        $data = [];
        foreach (tickets_all() as $x) {
            if ($x['status'] === 'new') {
                $data[] = package((array) ticket_load($x['id']));
            }
        }
        $name = 'dewiar-hub-new-' . date('Ymd-Hi') . '.json';
    } else {
        $t = ticket_load($dl);
        if (!$t) {
            http_response_code(404);
            exit('Не найдено');
        }
        $data = package($t);
        $name = 'dewiar-' . $t['type'] . '-' . $t['id'] . '.json';
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Настройки ---------- */

if ($view === 'settings') {
    $msg = '';
    $c = hub_cfg();
    if ($csrfOk) {
        $tok = trim((string) ($_POST['tg_token'] ?? ''));
        $chat = trim((string) ($_POST['tg_chat'] ?? ''));
        $np = (string) ($_POST['new_password'] ?? '');
        if ($tok !== '' && !preg_match('/^\d{6,12}:[A-Za-z0-9_\-]{30,60}$/', $tok)) {
            $msg = '<p class="alert">Токен бота выглядит неверно.</p>';
        } elseif ($chat !== '' && !preg_match('/^-?\d{4,16}$/', $chat)) {
            $msg = '<p class="alert">Номер чата состоит только из цифр.</p>';
        } elseif ($np !== '' && strlen($np) < 10) {
            $msg = '<p class="alert">Новый пароль должен быть не короче 10 символов.</p>';
        } else {
            if ($tok !== '') {
                $c['tg_token'] = $tok;
            }
            $c['tg_chat'] = $chat;
            if ($np !== '') {
                $c['admin_hash'] = password_hash($np, PASSWORD_DEFAULT);
            }
            file_put_contents(hub_dir() . '/config.php', "<?php\nreturn " . var_export($c, true) . ";\n", LOCK_EX);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate(hub_dir() . '/config.php', true);
            }
            $msg = '<p class="ok">Сохранено.</p>';
            if (!empty($_POST['test']) && $c['tg_token'] !== '' && $c['tg_chat'] !== '') {
                $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 8, 'ignore_errors' => true, 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                    'content' => http_build_query(['chat_id' => $c['tg_chat'], 'text' => '✅ Dewiar Hub: уведомления о новых обращениях подключены.'])]]);
                $r = json_decode((string) @file_get_contents('https://api.telegram.org/bot' . $c['tg_token'] . '/sendMessage', false, $ctx), true);
                $msg .= !empty($r['ok']) ? '<p class="ok">Проверочное сообщение отправлено в Telegram.</p>' : '<p class="alert">Telegram не принял сообщение: ' . h($r['description'] ?? 'нет связи') . '</p>';
            }
        }
    }
    page('Настройки', $msg . '<form class="panel form narrow" method="post" action="index.php?v=settings" autocomplete="off">' . $csrf
        . '<h2>Уведомления в Telegram</h2><p class="muted">О каждом новом обращении и ответе пользователя придёт сообщение.</p>'
        . '<label>Токен бота<input name="tg_token" placeholder="' . ($c['tg_token'] !== '' ? 'сохранён, оставьте пустым' : '123456789:AAH…') . '"></label>'
        . '<label>Номер чата<input name="tg_chat" value="' . h($c['tg_chat']) . '" inputmode="numeric"></label>'
        . '<label class="check"><input type="checkbox" name="test" value="1"> Отправить проверочное сообщение</label>'
        . '<h2>Пароль</h2><label>Новый пароль<input type="password" name="new_password" minlength="10" autocomplete="new-password" placeholder="оставьте пустым, чтобы не менять"></label>'
        . '<button class="btn primary" type="submit">Сохранить</button></form>'
        . (is_file(hub_dir() . '/ADMIN-PASSWORD.php') ? '<p class="alert">Файл data/ADMIN-PASSWORD.php с первым паролем всё ещё лежит на сервере. Удалите его.</p>' : ''));
}

/* ---------- Одно обращение ---------- */

$typeName = ['bug' => 'Ошибка', 'idea' => 'Идея'];
$statusName = ['new' => ['warn', 'Ждёт ответа'], 'answered' => ['ok', 'Отвечено'], 'closed' => ['none', 'Закрыто']];

if (isset($_GET['id'])) {
    $t = ticket_load((string) $_GET['id']);
    if (!$t) {
        page('Не найдено', '<p class="alert">Такого обращения нет.</p><p><a class="btn" href="index.php">← К списку</a></p>');
    }
    if ($csrfOk) {
        $op = (string) ($_POST['op'] ?? '');
        if ($op === 'delete') {
            unlink((string) ticket_path($t['id']));
            header('Location: index.php');
            exit;
        }
        $text = clean_text($_POST['text'] ?? '', 6000);
        if ($text !== '') {
            $t['messages'][] = ['from' => 'dev', 'text' => $text, 'time' => time()];
            $t['status'] = 'answered';
        }
        if ($op === 'close') {
            $t['status'] = 'closed';
        } elseif ($op === 'reopen') {
            $t['status'] = 'new';
        }
        $t['unread'] = false;
        ticket_save($t);
        header('Location: index.php?id=' . $t['id']);
        exit;
    }
    if (!empty($t['unread'])) { // отмечаем прочитанным, не меняя порядок в списке
        $t['unread'] = false;
        data_write((string) ticket_path($t['id']), $t);
    }
    $st = $statusName[$t['status']] ?? $statusName['new'];
    $b = '<p><a class="btn" href="index.php">← К списку</a> <a class="btn" href="index.php?dl=' . h($t['id']) . '">Скачать пакет</a></p>';
    $b .= '<section class="panel"><div class="meta"><span class="badge ' . ($t['type'] === 'bug' ? 'bad' : 'info') . '">' . $typeName[$t['type']] . '</span><span class="badge ' . $st[0] . '">' . $st[1] . '</span>'
        . '<span class="muted">' . date('d.m.Y H:i', (int) $t['created']) . ' · панель ' . h($t['version'] ?: '?') . ($t['page'] !== '' ? ' · страница ' . h($t['page']) : '') . '</span></div>'
        . '<div class="msg user"><div class="text">' . nl2br(h($t['text'])) . '</div></div>'
        . ($t['contact'] !== '' ? '<p class="muted">Контакт для связи: ' . h($t['contact']) . '</p>' : '') . '</section>';
    foreach ($t['messages'] as $m) {
        $b .= '<div class="msg ' . ($m['from'] === 'dev' ? 'dev' : 'user') . '"><div class="who">' . ($m['from'] === 'dev' ? 'Вы' : 'Пользователь') . ' · ' . date('d.m.Y H:i', (int) $m['time']) . '</div><div class="text">' . nl2br(h($m['text'])) . '</div></div>';
    }
    $b .= '<form class="panel form" method="post" action="index.php?id=' . h($t['id']) . '">' . $csrf . '<label>Ответ пользователю<textarea name="text" rows="5" placeholder="Ответ появится у пользователя прямо в панели"></textarea></label><div class="row">'
        . '<button class="btn primary" type="submit" name="op" value="reply">Ответить</button>'
        . ($t['status'] === 'closed' ? '<button class="btn" type="submit" name="op" value="reopen">Открыть снова</button>' : '<button class="btn" type="submit" name="op" value="close">Ответить и закрыть</button>')
        . '<button class="btn danger" type="submit" name="op" value="delete" formnovalidate>Удалить обращение</button></div></form>';
    if (!empty($t['diag'])) {
        $b .= '<details class="panel"><summary><b>Диагностика с сервера пользователя</b> <span class="muted">' . number_format(strlen((string) json_encode($t['diag'])) / 1024, 0, ',', ' ') . ' КБ</span></summary><pre>'
            . h(json_encode($t['diag'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) . '</pre></details>';
    }
    page($typeName[$t['type']] . ' ' . $t['id'], $b);
}

/* ---------- Список ---------- */

$all = tickets_all();
$ft = (string) ($_GET['t'] ?? '');
$fs = (string) ($_GET['s'] ?? 'open');
$cnt = ['new' => 0, 'bug' => 0, 'idea' => 0];
foreach ($all as $x) {
    $cnt['new'] += $x['status'] === 'new' ? 1 : 0;
    $cnt[$x['type']] += $x['status'] !== 'closed' ? 1 : 0;
}
$list = array_filter($all, function ($x) use ($ft, $fs) {
    return ($ft === '' || $x['type'] === $ft) && ($fs === 'all' || ($fs === 'open' ? $x['status'] !== 'closed' : $x['status'] === $fs));
});
$link = function (string $t, string $s, string $label) use ($ft, $fs): string {
    return '<a href="index.php?t=' . $t . '&amp;s=' . $s . '"' . ($t === $ft && $s === $fs ? ' class="on"' : '') . '>' . $label . '</a>';
};
$b = '<div class="bar"><div class="seg">' . $link('', 'open', 'Открытые') . $link('bug', 'open', 'Ошибки: ' . $cnt['bug']) . $link('idea', 'open', 'Идеи: ' . $cnt['idea']) . $link('', 'new', 'Ждут ответа: ' . $cnt['new']) . $link('', 'all', 'Все') . '</div>'
    . ($cnt['new'] ? '<a class="btn" href="index.php?dl=new">Скачать все, ждущие ответа</a>' : '') . '</div>';
if (!$list) {
    $b .= '<section class="panel"><p class="muted">Обращений нет.</p></section>';
} else {
    $b .= '<section class="panel list">';
    foreach ($list as $x) {
        $st = $statusName[$x['status']] ?? $statusName['new'];
        $b .= '<a class="item' . (!empty($x['unread']) ? ' unread' : '') . '" href="index.php?id=' . h($x['id']) . '"><span class="badge ' . ($x['type'] === 'bug' ? 'bad' : 'info') . '">' . $typeName[$x['type']] . '</span>'
            . '<span class="title">' . h(mb_substr((string) preg_replace('/\s+/', ' ', $x['text']), 0, 110)) . '</span><span class="muted">' . h($x['version']) . ' · ' . date('d.m H:i', (int) $x['updated']) . '</span>'
            . '<span class="badge ' . $st[0] . '">' . $st[1] . '</span></a>';
    }
    $b .= '</section>';
}
page('Обращения', $b . '<p class="muted">«Скачать пакет» сохраняет обращение вместе с диагностикой одним файлом: его удобно приложить к разбору ошибки.</p>');
