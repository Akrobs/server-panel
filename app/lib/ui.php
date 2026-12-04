<?php
declare(strict_types=1);

/**
 * Общие части страниц: вход, меню, рамка страницы, формы, поиск по панели.
 */

function render_login(?string $error): void
{
    ?><!doctype html>
<html <?= html_attrs(null) ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Вход — Dewiar Server Panel</title>
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="stylesheet" href="<?= asset('style.css') ?>">
<script src="<?= asset('theme.js') ?>"></script>
</head>
<body class="login-body">
<form class="login" method="post" action="?p=login" autocomplete="off">
  <div class="brand"><?= brand_logo() ?> Dewiar Server Panel</div>
  <?php if ($error): ?><p class="alert"><?= e($error) ?></p><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
  <label>Логин<input name="login" required autofocus></label>
  <label>Пароль<input name="password" type="password" required></label>
  <?php $anyTotp = (bool) array_filter(array_column(users_all(), 'totp')); if ($anyTotp): ?><label>Код из приложения<input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" autocomplete="one-time-code" placeholder="6 цифр, если включён двухфакторный вход"></label><?php endif; ?>
  <button class="btn primary" type="submit">Войти</button>
  <a class="login-forgot" href="?p=forgot">Забыли пароль?</a>
</form>
</body>
</html><?php
}

/**
 * «Забыли пароль?»: страница открыта без входа. Способ, который есть всегда, — команда на сервере.
 * Если владелец заранее разрешил, второй способ — одноразовый код в личный чат Telegram.
 */
function route_forgot(string $method): void
{
    $msg = null;       // [успех?, текст]
    $step = 'start';   // start — выбор способа, code — ввод кода и нового пароля, done — пароль сменён
    $op = $method === 'POST' ? (string) ($_POST['op'] ?? '') : '';
    if ($op !== '' && !csrf_ok()) {
        $msg = [false, 'Страница устарела, обновите её и повторите.'];
    } elseif ($op === 'send') {
        [$rc, $out] = helper(['recover-send', client_ip()]);
        $msg = [$rc === 0, trim($out)];
        $step = $rc === 0 ? 'code' : 'start';
        audit('Восстановление пароля', 'запрошен код в Telegram', $rc === 0);
    } elseif ($op === 'apply') {
        $step = 'code';
        $owner = current(array_filter(users_all(), function ($u) {
            return !empty($u['owner']);
        })) ?: [];
        $p1 = (string) ($_POST['password'] ?? '');
        if (($wait = throttle_wait()) > 0) {
            $msg = [false, 'Слишком много попыток. Повторите через ' . (int) ceil($wait / 60) . ' мин.'];
        } elseif ($p1 !== (string) ($_POST['password2'] ?? '')) {
            $msg = [false, 'Пароли не совпали. Введите новый пароль дважды одинаково.'];
        } elseif (strlen($p1) < 10) {
            $msg = [false, 'Пароль должен быть не короче 10 символов.'];
        } elseif (($owner['totp'] ?? '') !== '' && !totp_verify((string) $owner['totp'], (string) preg_replace('/\D/', '', (string) ($_POST['totp'] ?? '')))) {
            // двухфакторный вход кодом из Telegram не обходится
            throttle_fail();
            sleep(1);
            $msg = [false, 'Неверный код из приложения. У владельца включён двухфакторный вход: без этого кода пароль не сменить. Потеряли телефон — выполните на сервере sudo dewiar-panel 2fa-off'];
            audit('Восстановление пароля', 'неверный код из приложения', false);
        } else {
            [$rc, $out] = helper(['recover-apply'], (string) json_encode(['code' => (string) ($_POST['code'] ?? ''), 'password' => $p1]));
            $msg = [$rc === 0, trim($out)];
            if ($rc === 0) {
                $step = 'done';
            } else {
                throttle_fail();
            }
            audit('Восстановление пароля', $rc === 0 ? 'пароль сменён по коду из Telegram' : 'код не подошёл', $rc === 0);
        }
    }
    $tg = $step === 'start' && trim(helper(['recover-state'])[1]) === 'on';
    $totp = (bool) array_filter(array_column(array_filter(users_all(), function ($u) {
        return !empty($u['owner']);
    }), 'totp'));
    ?><!doctype html>
<html <?= html_attrs(null) ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Забыли пароль — Dewiar Server Panel</title>
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="stylesheet" href="<?= asset('style.css') ?>">
<script src="<?= asset('theme.js') ?>"></script>
</head>
<body class="login-body">
<div class="login forgot">
  <div class="brand"><?= brand_logo() ?> Забыли пароль?</div>
  <?php if ($msg): ?><p class="<?= $msg[0] ? 'ok-msg' : 'alert' ?>"><?= nl2br(e($msg[1])) ?></p><?php endif; ?>
  <?php if ($step === 'done'): ?>
    <a class="btn primary" href="?p=login">Войти с новым паролем</a>
  <?php elseif ($step === 'code'): ?>
    <form method="post" action="?p=forgot" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="op" value="apply">
      <label>Код из Telegram<input name="code" inputmode="numeric" pattern="[0-9 ]{8,9}" autocomplete="one-time-code" placeholder="8 цифр" required autofocus value="<?= e((string) ($_POST['code'] ?? '')) ?>"></label>
      <label>Новый пароль<input name="password" type="password" minlength="10" autocomplete="new-password" placeholder="не короче 10 символов" required></label>
      <label>Новый пароль ещё раз<input name="password2" type="password" minlength="10" autocomplete="new-password" required></label>
      <?php if ($totp): ?><label>Код из приложения<input name="totp" inputmode="numeric" pattern="[0-9 ]{6,7}" placeholder="6 цифр: у владельца включён двухфакторный вход" required></label><?php endif; ?>
      <button class="btn primary" type="submit">Сменить пароль</button>
    </form>
    <a class="login-forgot" href="?p=forgot">Начать заново</a>
  <?php else: ?>
    <h3>На сервере</h3>
    <p>Подключитесь к серверу по SSH и выполните команду. Она спросит новый пароль или придумает его сама:</p>
    <pre class="code">sudo dewiar-panel password</pre>
    <p class="muted">Потеряли телефон с кодами двухфакторного входа: <span class="mono">sudo dewiar-panel 2fa-off</span></p>
    <h3>Через Telegram</h3>
    <?php if ($tg): ?>
      <p>Панель пришлёт одноразовый код в чат Telegram, куда приходят её оповещения. Способ работает для владельца панели.</p>
      <form method="post" action="?p=forgot"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="op" value="send">
        <button class="btn primary" type="submit">Прислать код в Telegram</button></form>
    <?php else: ?>
      <p class="muted">Этот способ на сервере не включён. Владелец может включить его заранее, после входа: «Настройки» → «Оповещения» → «Восстановление пароля».</p>
    <?php endif; ?>
    <p class="muted">Если вы не владелец панели, пароль вам сменит администратор: «Настройки» → «Пользователи».</p>
    <a class="login-forgot" href="?p=login">← Вернуться ко входу</a>
  <?php endif; ?>
</div>
</body>
</html><?php
}

/** Разделы меню и вкладки внутри них. Показываются только доступные текущей роли. */
function nav_groups(): array
{
    $g = [
        'overview' => ['Главная', 'home', 'teal', ['overview' => 'Главная']],
        'ai' => ['ИИ-помощник', 'ai', 'violet', ['ai' => 'Диалог', 'widget' => 'ИИ-виджет для сайтов', 'ai-setup' => 'Подключение']],
        'domains' => ['Сайты', 'sites', 'blue', ['domains' => 'Сайты', 'ssl' => 'SSL', 'apps' => 'Приложения', 'git' => 'Git', 'analytics' => 'Аналитика', 'checks' => 'Доступность', 'incidents' => 'Происшествия', 'dns' => 'DNS', 'ftp' => 'FTP']],
        'databases' => ['Данные', 'db', 'violet', ['databases' => 'Базы данных', 'backups' => 'Резервные копии']],
        'mail' => ['Почта', 'mail', 'sky', ['mail' => 'Почта']],
        'services' => ['Сервер', 'server', 'orange', ['services' => 'Службы', 'processes' => 'Процессы', 'cron' => 'Планировщик', 'docker' => 'Docker', 'components' => 'Компоненты', 'snapshot' => 'Слепок сервера', 'servers' => 'Мои серверы']],
        'tools' => ['Инструменты', 'tools', 'amber', ['tools' => 'Инструменты']],
        'security' => ['Безопасность', 'shield', 'rose', ['security' => 'Проверка защиты', 'security-vuln' => 'Уязвимости', 'security-fw' => 'Файрвол', 'security-bans' => 'Блокировки', 'security-iso' => 'Изоляция сайтов', 'scan' => 'Проверка файлов']],
        'settings' => ['Настройки', 'settings', 'violet', ['settings' => 'Панель', 'alerts' => 'Оповещения', 'users' => 'Пользователи', 'apikeys' => 'API', 'feedback' => 'Обращения', 'help' => 'Справка']],
    ];
    foreach ($g as $k => $grp) {
        $g[$k][3] = array_filter($grp[3], function ($id) {
            return can(PAGE_ROLE[explode('-', $id)[0]] ?? 'viewer');
        }, ARRAY_FILTER_USE_KEY);
        if (!$g[$k][3]) {
            unset($g[$k]);
        }
    }
    return $g;
}

function tab_url(string $id): string
{
    $p = explode('-', $id, 2);
    return '?p=' . $p[0] . (isset($p[1]) ? '&amp;t=' . $p[1] : '');
}

function layout(string $title, string $active, string $body, string $intro = ''): void
{
    $groups = nav_groups();
    $tabs = [];
    $activeGroup = '';
    foreach ($groups as $k => $grp) {
        if (isset($grp[3][$active])) {
            $activeGroup = $k;
            $tabs = $grp[3];
        }
    }
    ?><!doctype html>
<html <?= html_attrs(ui_theme()) ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e($_SESSION['csrf']) ?>">
<title><?= e($title) ?> — Dewiar Server Panel</title>
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="stylesheet" href="<?= asset('style.css') ?>">
<script src="<?= asset('theme.js') ?>"></script>
</head>
<body data-version="<?= e(DSP_VERSION) ?>">
<?= icon_defs() ?>
<aside class="side">
  <div class="brand"><?= brand_logo() ?><span>Dewiar Panel<small><a href="?p=settings#update" title="Обновление панели">версия <?= DSP_VERSION ?></a><?= license_ok() ? ' · <a href="?p=settings#license" title="Лицензия действует">лицензия</a>' : '' ?></small></span></div>
  <button class="search-open" type="button" id="search-open"><?= icon('search', 'teal', 18) ?><span>Поиск</span><kbd>Ctrl K</kbd></button>
  <nav>
    <?php foreach ($groups as $k => $grp): ?>
      <a href="<?= tab_url((string) array_key_first($grp[3])) ?>"<?= $k === $activeGroup ? ' class="on" aria-current="page"' : '' ?>><?= icon($grp[1], $grp[2], 22) ?><?= e($grp[0]) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php $fbFrom = e(rawurlencode(substr((string) preg_replace('/[^a-z0-9_]/i', '', (string) ($_GET['p'] ?? 'overview')), 0, 30))); $fbNew = fb_unread(); ?>
  <div class="side-tools">
    <form method="post" action="?p=theme" class="side-theme">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="back" value="<?= e('?' . (string) ($_SERVER['QUERY_STRING'] ?? '')) ?>">
      <?php $dark = ui_theme() === 'dark'; ?>
      <button class="btn icon-btn" type="submit" name="theme" value="<?= $dark ? 'light' : 'dark' ?>" title="<?= $dark ? 'Светлая тема' : 'Тёмная тема' ?>" aria-label="<?= $dark ? 'Включить светлую тему' : 'Включить тёмную тему' ?>"><?= icon($dark ? 'sun' : 'moon', $dark ? 'amber' : 'violet', 22) ?></button>
    </form>
    <?php if (can('viewer')): ?>
    <a class="btn icon-btn" href="?p=feedback&amp;new=bug&amp;from=<?= $fbFrom ?>" title="Сообщить об ошибке" aria-label="Сообщить об ошибке"><?= icon('bug', 'rose', 22) ?></a>
    <a class="btn icon-btn" href="?p=feedback&amp;new=idea&amp;from=<?= $fbFrom ?>" title="Предложить идею" aria-label="Предложить идею"><?= icon('bulb', 'amber', 22) ?></a>
    <a class="fb-new" id="fb-new" href="?p=feedback"<?= $fbNew ? '' : ' hidden' ?>>Сообщение разработчика<?= $fbNew > 1 ? ': ' . $fbNew : '' ?></a>
    <?php endif; ?>
  </div>
  <form method="post" action="?p=logout" class="user">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $_SESSION['user'], 0, 1))) ?></span>
    <span class="user-name"><?= e($_SESSION['user']) ?><small><?= e(ROLE_NAMES[current_user()['role']] ?? '') ?></small></span>
    <button class="btn icon-btn" type="submit" title="Выйти" aria-label="Выйти"><?= icon('exit', 'rose', 20) ?></button>
  </form>
</aside>
<main>
  <?php $helpId = ($_GET['p'] ?? '') === 'site' ? 'sitepage' : (($_GET['p'] ?? '') === 'files' ? 'files' : PAGE_HELP[$active] ?? (PAGE_HELP[(string) ($_GET['p'] ?? '')] ?? '')); ?>
  <h1><?= e($title) ?><?php if ($helpId !== ''): ?> <button type="button" class="help-btn" data-help="<?= e($helpId) ?>" title="Как пользоваться этим разделом" aria-label="Как пользоваться этим разделом">?</button><?php endif; ?></h1>
  <?php if (count($tabs) > 1): ?><div class="tabs" role="tablist">
    <?php foreach ($tabs as $id => $label): ?><a role="tab" href="<?= tab_url((string) $id) ?>"<?= $id === $active ? ' class="on" aria-selected="true"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
  </div><?php endif; ?>
  <?php if ($intro !== ''): ?><p class="intro"><?= $intro ?></p><?php endif; ?>
  <?= $body ?>
</main>
<dialog id="search" aria-label="Быстрый поиск">
  <input id="search-input" type="search" placeholder="Раздел, настройка, домен или вопрос…" aria-label="Что найти" autocomplete="off">
  <ul id="search-list"></ul>
  <p class="muted search-hint">↑ ↓ выбрать · Enter перейти · Esc закрыть</p>
</dialog>
<script type="application/json" id="search-index"><?= json_encode(search_index(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<dialog id="help-dlg" aria-label="Справка по разделу">
  <div id="help-body"></div>
  <div class="dlg-actions"><a class="btn" id="help-more" href="?p=help">Вся справка</a><button class="btn primary" id="help-close" type="button">Понятно</button></div>
</dialog>
<?= news_dialog(isset($_GET['news'])) ?>
<dialog id="dlg">
  <h2 id="dlg-title"></h2>
  <p id="dlg-text"></p>
  <pre id="dlg-log" hidden></pre>
  <?php if (can('admin')): ?><p id="dlg-explain" hidden><button type="button" class="btn ai-ask" id="dlg-ask">Объяснить с ИИ</button></p><?php endif; ?>
  <div class="dlg-actions">
    <button class="btn" id="dlg-cancel" type="button">Отмена</button>
    <button class="btn primary" id="dlg-ok" type="button">Выполнить</button>
  </div>
</dialog>
<script src="<?= asset('app.js') ?>"></script>
</body>
</html><?php
}

function action_btn(string $cls, string $action, string $arg, string $label, string $title, string $text, string $next = ''): string
{
    return '<button class="btn ' . $cls . '" data-action="' . e($action) . '" data-arg="' . e($arg) . '" data-title="' . e($title)
        . '" data-text="' . e($text) . '"' . ($next !== '' ? ' data-next="' . e($next) . '"' : '') . '>' . e($label) . '</button>';
}

/* ---------- Общая обработка форм ---------- */

function form_result(?array $result): string
{
    if (!$result) {
        return '';
    }
    cache_clear();
    return '<section class="panel"><p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . ($result[0] === 0 ? 'Выполнено.' : 'Не выполнено.') . '</p><pre class="code">' . e($result[1]) . '</pre>'
        . ($result[0] !== 0 && trim((string) $result[1]) !== '' ? '<p class="explain">' . ai_explain_btn("Действие в панели Dewiar Server Panel не выполнилось (раздел «" . (string) ($_GET['p'] ?? '') . "»). Вот что ответил сервер:\n\n" . mb_substr(trim((string) $result[1]), -1800) . "\n\nОбъясни простыми словами, что это значит и что мне сделать.") . '</p>' : '') . '</section>';
}

function form_post(): ?string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return null;
    }
    if (!csrf_ok()) {
        return '!csrf';
    }
    audit((string) ($_GET['p'] ?? '') . ': ' . (string) ($_POST['op'] ?? ''), (string) ($_POST['domain'] ?? ($_POST['login'] ?? ($_POST['schedule'] ?? ''))));
    return (string) ($_POST['op'] ?? '');
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

/* ---------- Аналитика посещений ---------- */

function bar_table(string $title, array $rows, string $empty, bool $mono = true): string
{
    $h = '<section class="panel"><h2>' . e($title) . '</h2>';
    if (!$rows) {
        return $h . '<p class="muted">' . e($empty) . '</p></section>';
    }
    $max = max(1, max(array_column($rows, 1)));
    $h .= '<table class="bars"><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr><td class="' . ($mono ? 'mono' : '') . '">' . e($r[0]) . '</td><td class="num">' . number_format((float) $r[1], 0, ',', ' ')
            . '</td><td class="barcell"><div class="sizebar wide"><i style="width:' . max(2, (int) round($r[1] / $max * 100)) . '%"></i></div></td></tr>';
    }
    return $h . '</tbody></table></section>';
}

/* ---------- Доступность сайтов ---------- */

function spark(array $pts): string
{
    if (count($pts) < 2) {
        return '';
    }
    $max = max(1, max(array_column($pts, 0)));
    $w = 120;
    $h = 26;
    $n = count($pts);
    $d = '';
    $fails = '';
    foreach ($pts as $i => $p) {
        $x = round($i / ($n - 1) * $w, 1);
        $y = round($h - 2 - min(1, $p[0] / $max) * ($h - 6), 1);
        if (!$p[1]) { // неудачная проверка: красная отметка, в линию времени ответа не входит
            $fails .= '<line x1="' . $x . '" x2="' . $x . '" y1="3" y2="' . ($h - 1) . '" style="stroke:var(--bad-solid)" stroke-width="2" stroke-linecap="round"/>';
            continue;
        }
        $d .= ($d === '' ? 'M' : 'L') . $x . ' ' . $y;
    }
    return '<svg class="spark" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" aria-hidden="true">' . $fails
        . ($d === '' ? '' : '<path d="' . $d . '" fill="none" style="stroke:' . CHART_C1 . '" stroke-width="1.6" stroke-linejoin="round"/>') . '</svg>';
}

/* ---------- Быстрый поиск ---------- */

function search_index(): array
{
    // [название, где находится, адрес, страница для проверки прав, слова для поиска]
    $entries = [
        ['Экран · атаки в реальном времени', 'Обзор', '?p=overview&v=screen', 'screen', 'экран реальное время карта мира атаки запросы страны откуда идут источники блокировка подсеть флуд подбор сканирование боты монитор командный центр'],
        ['Сайты', 'Сайты', '?p=domains', 'domains', 'домены витрина список сайтов снимки превью страница сайта'],
        ['SSL-сертификаты', 'Сайты', '?p=ssl', 'ssl', 'сертификаты продлить выпустить https ssl letsencrypt срок истекает'],
        ['Новый сайт', 'Сайты', '?p=newsite', 'newsite', 'создать добавить домен php статический прокси'],
        ['Как дать человеку доступ к его сайту', 'По шагам', '?p=users', 'users', 'как сделать доступ знакомому другу клиенту владелец сайта пользователь роль отдельный вход'],
        ['Как добавить сайт и включить HTTPS', 'По шагам', '?p=help#howto-newsite', 'newsite', 'как сделать новый сайт домен ssl https сертификат'],
        ['Как настроить резервные копии', 'По шагам', '?p=help#howto-backup', 'backups', 'как сделать бэкап копия расписание'],
        ['Как вернуть базу из копии', 'По шагам', '?p=help#howto-restoredb', 'backups', 'как восстановить базу данных из копии дамп'],
        ['Как получать оповещения в Telegram', 'По шагам', '?p=help#howto-telegram', 'alerts', 'как подключить телеграм бот оповещения'],
        ['Как подключить ИИ-помощника', 'По шагам', '?p=help#howto-ai', 'ai', 'как подключить ии ключ api помощник'],
        ['Как дать доступ по FTP', 'По шагам', '?p=help#howto-ftp', 'ftp', 'как сделать ftp аккаунт доступ к файлам'],
        ['Как обновить панель', 'По шагам', '?p=help#howto-update', 'settings', 'как обновить панель новая версия'],
        ['Как войти, если забыли пароль', 'По шагам', '?p=help#howto-forgot', 'help', 'забыл пароль восстановить вход'],
        ['Как сообщить об ошибке', 'По шагам', '?p=help#howto-report', 'feedback', 'как сообщить ошибка жучок снимок разработчику'],
        ['Wildcard-сертификат', 'Сайты', '?p=help#wildcard', 'help', 'маска поддомены txt dns звёздочка'],
        ['Скорость панели: почему страница открывалась долго', 'Настройки', '?p=settings#speed', 'settings', 'медленно тормозит долго открывается зависает скорость ждать'],
        ['Файлы сайта: файловый менеджер', 'Справка', '?p=help#files', 'help', 'файлы файловый менеджер загрузить скачать редактировать права распаковать архив ftp'],
        ['Таблицы и данные (Adminer)', 'Данные', '?p=databases#dbtool', 'databases', 'adminer phpmyadmin таблицы sql запрос импорт экспорт база'],
        ['Компоненты сервера: что установлено', 'Сервер', '?p=components', 'components', 'компоненты зависимости установить программы пакеты php mariadb git ftp docker acme zip unzip dig pdf чистый сервер'],
        ['Общий сертификат на несколько сайтов', 'Сайты', '?p=ssl#shared', 'ssl', 'wildcard вилкард поддомены один сертификат на все продлить общий маска'],
        ['Версия PHP сайта', 'Сайты', '?p=domains', 'config', 'сменить php настройки сайта конфигурация nginx apache редактор'],
        ['Приложения: WordPress', 'Сайты', '?p=apps', 'apps', 'установить вордпресс cms одной кнопкой блог'],
        ['Git: развёртывание из репозитория', 'Сайты', '?p=git', 'git', 'github gitlab deploy деплой синхронизация выкладка ключ веб-хук webhook'],
        ['Аналитика посещений', 'Сайты', '?p=analytics', 'analytics', 'статистика трафик посетители запросы боты ошибки 404'],
        ['Доступность сайтов', 'Сайты', '?p=checks', 'checks', 'диагностика мониторинг работает ли сайт время ответа uptime упал'],
        ['Свои проверки', 'Сайты', '?p=checks#own', 'checks', 'своя проверка служба порт ожидаемый ответ зависимости цепочка n8n qdrant neo4j ollama модель healthcheck мониторинг'],
        ['DNS: записи доменов', 'Сайты', '?p=dns', 'dns', 'a mx spf dmarc ns адрес'],
        ['FTP-аккаунты', 'Сайты', '?p=ftp', 'ftp', 'доступ к файлам загрузка proftpd пароль'],
        ['Базы данных', 'Данные', '?p=databases', 'databases', 'mysql mariadb создать базу пользователь дамп'],
        ['Создать базу данных', 'Данные', '?p=databases#create', 'databases', 'новая база mysql пользователь пароль'],
        ['Восстановить базу из дампа', 'Данные', '?p=databases', 'databases', 'вернуть откат restore'],
        ['Резервные копии', 'Данные', '?p=backups', 'backups', 'бэкап backup расписание архив восстановить'],
        ['Копии на Яндекс Диск и в облако', 'Данные', '?p=backups#remote', 'backups', 'webdav nextcloud облако внешнее хранилище выгрузка yandex disk google drive mail.ru'],
        ['Почта: очередь и ящики', 'Почта', '?p=mail', 'mail', 'exim dovecot письма замороженные frozen спам автоочистка'],
        ['Службы', 'Сервер', '?p=services', 'services', 'перезапуск nginx apache php mysql restart reload'],
        ['Перезагрузка сервера', 'Сервер', '?p=services', 'services', 'reboot перезагрузить'],
        ['Процессы и видеокарты', 'Сервер', '?p=processes', 'processes', 'нагрузка память cpu gpu nvidia top кто грузит'],
        ['Планировщик заданий', 'Сервер', '?p=cron', 'cron', 'cron расписание задания по времени'],
        ['Docker-контейнеры', 'Сервер', '?p=docker', 'docker', 'контейнер докер запуск остановка журнал'],
        ['Проверка защиты сервера', 'Безопасность', '?p=security', 'security', 'оценка аудит безопасность ssh root'],
        ['Уязвимости и обновления', 'Безопасность', '?p=security&t=vuln', 'security', 'cve обновить nginx apache php пакеты apt автообновление http2'],
        ['Файрвол и открытые порты', 'Безопасность', '?p=security&t=fw', 'security', 'firewall ufw порт закрыть открыть mysql 3306'],
        ['Блокировки адресов', 'Безопасность', '?p=security&t=bans', 'security', 'fail2ban crowdsec бан разблокировать подбор пароля ssh'],
        ['Происшествия', 'Сайты', '?p=incidents', 'radar', 'происшествие разбор авария инцидент что сломалось первопричина лента событий журнал когда упал почему не работал'],
        ['Карта сервера', 'Главная', '?p=overview&v=map', 'route', 'карта схема сервера как устроен связи зависимости поток запросов что сломалось первопричина визуализация'],
        ['Мои серверы', 'Сервер', '?p=servers', 'servers', 'мои серверы несколько серверов узлы другие панели список состояние на одном экране мониторинг соседний сервер'],
        ['API состояния', 'Настройки', '?p=apikeys', 'apikeys', 'api ключ токен доступ для программ мониторинг json status health только чтение интеграция'],
        ['Слепок сервера', 'Сервер', '?p=snapshot', 'snapshot', 'слепок клон перенос переезд миграция сервер копия развернуть восстановить новый сервер'],
        ['Изоляция сайтов', 'Безопасность', '?p=security&t=iso', 'security', 'изоляция сайты отдельный пользователь права каталог соседи взлом общий пользователь tmp'],
        ['Проверка сайтов на вирусы', 'Безопасность', '?p=scan', 'scan', 'антивирус вредоносный код malware шелл взлом карантин заражён'],
        ['Обновление панели', 'Настройки', '?p=settings#update', 'users', 'версия обновить update'],
        ['Адрес панели: домен и HTTPS', 'Настройки', '?p=settings#domain', 'users', 'свой домен ssl сертификат панели порт'],
        ['Оформление: светлая и тёмная тема', 'Настройки', '?p=settings#look', 'settings', 'тема тёмная темная светлая ночной режим dark оформление цвета вид'],
        ['Инструменты: сетевые проверки', 'Инструменты', '?p=tools', 'tools', 'инструменты утилиты проверка сеть tools'],
        ['Проверить IP-адрес или домен', 'Инструменты', '?p=tools#ip', 'tools', 'ip айпи чей адрес whois страна провайдер чёрный список blacklist ptr asn'],
        ['Скорость канала сервера', 'Инструменты', '?p=tools#speed', 'tools', 'скорость интернет speedtest спидтест мегабит канал задержка пинг'],
        ['Открытые порты: вид снаружи', 'Инструменты', '?p=tools#outside', 'tools', 'порты открыт закрыт снаружи извне сканер доступность port'],
        ['Трассировка: путь до адреса', 'Инструменты', '?p=tools#trace', 'tools', 'traceroute трассировка маршрут путь потери тормозит mtr'],
        ['Проверка сайта: ответ, сертификат, заголовки', 'Инструменты', '?p=tools#http', 'tools', 'редирект переадресация заголовки время ответа ttfb сертификат hsts'],
        ['Почта домена: SPF, DKIM, DMARC', 'Инструменты', '?p=tools#mail', 'tools', 'spf dkim dmarc спам письма не доходят почта mx ptr'],
        ['DNS по миру: распространение записи', 'Инструменты', '?p=tools#dns', 'tools', 'dns распространение запись обновилась propagation ns днс'],
        ['Генератор паролей и ключей', 'Инструменты', '?p=tools#gen', 'tools', 'пароль генератор ключ токен uuid cron расписание'],
        ['Что нового в этой версии', 'Настройки', '?p=settings&news=1', 'settings', 'что нового изменения обновление версия новости улучшения changelog'],
        ['Двухфакторный вход', 'Настройки', '?p=settings#totp', 'settings', '2fa totp код приложение google authenticator защита входа'],
        ['Журнал действий', 'Настройки', '?p=settings#audit', 'users', 'кто входил история лог аудит'],
        ['Оповещения в Telegram', 'Настройки', '?p=alerts', 'alerts', 'телеграм бот уведомления сообщения токен чат письма'],
        ['ИИ-виджет для сайтов', 'ИИ-помощник', '?p=widget', 'widget', 'виджет чат на сайте бот консультант посетители вопросы ответы по сайту rag индекс сканирование'],
        ['ИИ-помощник', 'ИИ-помощник', '?p=ai', 'ai', 'ии ai нейросеть чат gpt claude gemini робот ассистент спросить команда терминал помощь'],
        ['Подключение ИИ: ключ, модель, прокси', 'ИИ-помощник', '?p=ai&t=setup', 'ai', 'ключ api openai anthropic deepseek vllm ollama своя модель прокси эндпоинт endpoint доступ к серверу'],
        ['Лицензия и ключ', 'Настройки', '?p=settings#license', 'settings', 'лицензия ключ активация коммерческое использование dewiar'],
        ['Все возможности панели', 'Справка', '?p=help#all', 'help', 'справочник функции что умеет список разделов обзор возможностей'],
        ['Сообщить об ошибке', 'Настройки', '?p=feedback&new=bug', 'feedback', 'ошибка баг bug жучок жук не работает проблема поддержка разработчик диагностика написать'],
        ['Предложить идею', 'Настройки', '?p=feedback&new=idea', 'feedback', 'идея идеи лампочка пожелание предложение улучшение функция хочу'],
        ['Обращения и ответы разработчика', 'Настройки', '?p=feedback', 'feedback', 'поддержка ответ переписка сообщения'],
        ['Как устроена отправка диагностики', 'Справка', '?p=help#feedback', 'help', 'что отправляется разработчику пакет выгрузка приватность'],
        ['Пользователи и роли', 'Настройки', '?p=users', 'users', 'добавить пользователя менеджер наблюдатель доступ права сотрудник'],
        ['Сменить пароль', 'Настройки', '?p=users', 'users', 'пароль администратора password'],
        ['Справка', 'Настройки', '?p=help', 'help', 'помощь инструкция как'],
        ['Как подключить Telegram', 'Справка', '?p=help#alerts', 'help', 'botfather'],
        ['Если что-то не работает', 'Справка', '?p=help#trouble', 'help', 'ошибка проблема не открывается'],
    ];
    $idx = [];
    foreach ($entries as $e) {
        if (can(PAGE_ROLE[$e[3]] ?? 'viewer')) {
            $idx[] = ['t' => $e[0], 's' => $e[1], 'u' => $e[2], 'k' => $e[4]];
        }
    }
    $sites = helper_json_cached(['sites'], 300);
    foreach ($sites['data'] ?? [] as $site) {
        if (!site_access((string) $site['domain'], 'viewer')) {
            continue; // владелец сайта находит поиском только свои сайты
        }
        $idx[] = ['t' => $site['domain'], 's' => 'Сайт: страница сайта', 'u' => '?p=site&d=' . rawurlencode($site['domain']), 'k' => '', 'd' => 1];
        if (site_access((string) $site['domain']) && !empty($site['root'])) {
            $idx[] = ['t' => $site['domain'], 's' => 'Сайт: файлы', 'u' => '?p=files&d=' . rawurlencode($site['domain']), 'k' => 'файловый менеджер загрузить', 'd' => 1];
        }
        if (can('manager')) {
            $idx[] = ['t' => $site['domain'], 's' => 'Сайт: настройки', 'u' => '?p=config&d=' . rawurlencode($site['domain']), 'k' => '', 'd' => 1];
        }
        if (can('viewer')) {
            $idx[] = ['t' => $site['domain'], 's' => 'Сайт: аналитика', 'u' => '?p=analytics&d=' . rawurlencode($site['domain']), 'k' => '', 'd' => 1];
        }
    }
    return $idx;
}
