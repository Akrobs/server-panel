<?php
declare(strict_types=1);

require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/charts.php';
require __DIR__ . '/../lib/icons.php';
require __DIR__ . '/../lib/pages2.php';
require __DIR__ . '/../lib/feedback.php';
require __DIR__ . '/../lib/ai.php';
require __DIR__ . '/../lib/widget.php';
require __DIR__ . '/../lib/files.php';
require __DIR__ . '/../lib/license.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'");

session_boot();
register_shutdown_function('perf_finish');
$page = (string) ($_GET['p'] ?? 'overview');
if ($page === 'overview' && can_site()) {
    $page = 'domains'; // владельцу сайта главная страница сервера закрыта: его главная — список его сайтов
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
// Сессия держит блокировку: пока одна страница строится, остальные запросы того же человека ждут.
// Обычному показу страницы запись в сессию не нужна, поэтому блокировку сразу отпускаем.
if ($method === 'GET' && !in_array($page, ['login', 'logout', 'alerts', 'ai', 'settings', 'widget', 'files'], true)) {
    session_write_close();
}

/* ---------- Вход и выход ---------- */

if ($page === 'login') {
    $error = null;
    if ($method === 'POST') {
        $error = csrf_ok() ? try_login((string) ($_POST['login'] ?? ''), (string) ($_POST['password'] ?? ''), (string) ($_POST['code'] ?? '')) : 'Сессия устарела, обновите страницу';
        if ($error === null) {
            header('Location: ?p=overview');
            exit;
        }
    }
    render_login($error);
    exit;
}
if ($page === 'hook') { // вызов из GitHub или GitLab после отправки изменений
    [$rc, $out] = helper(['git-hook', (string) ($_GET['d'] ?? ''), (string) ($_GET['t'] ?? '')]);
    http_response_code($rc === 0 ? 200 : 403);
    header('Content-Type: text/plain; charset=utf-8');
    echo $rc === 0 ? trim($out) : 'denied';
    exit;
}
if (!logged_in()) {
    if ($page === 'api') {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'log' => 'Требуется вход']);
        exit;
    }
    header('Location: ?p=login');
    exit;
}
if ($page === 'logout' && $method === 'POST' && csrf_ok()) {
    $_SESSION = [];
    session_destroy();
    header('Location: ?p=login');
    exit;
}

/** Раздел панели => статья справки, которую открывает кнопка «?» у заголовка. */
const PAGE_HELP = ['overview' => 'overview', 'ai' => 'ai', 'ai-setup' => 'ai', 'widget' => 'widget', 'domains' => 'sitepage', 'ssl' => 'ssl', 'newsite' => 'newsite', 'config' => 'editor', 'apps' => 'apps', 'git' => 'git',
    'site' => 'sitepage', 'files' => 'files', 'components' => 'components', 'analytics' => 'analytics', 'checks' => 'checks', 'dns' => 'dnshelp', 'ftp' => 'ftp', 'databases' => 'db', 'backups' => 'backups', 'mail' => 'mail', 'services' => 'services',
    'processes' => 'processes', 'cron' => 'cron', 'docker' => 'docker', 'security' => 'protect', 'security-vuln' => 'vuln', 'security-fw' => 'firewall', 'security-bans' => 'bans',
    'scan' => 'scan', 'settings' => 'access', 'alerts' => 'alerts', 'users' => 'users', 'feedback' => 'feedback'];

/* ---------- Права по ролям ---------- */

const PAGE_ROLE = ['help' => 'site', 'domains' => 'site', 'site' => 'site', 'files' => 'site', 'shot' => 'site', 'settings' => 'site', 'fbpoll' => 'site', 'newsite' => 'manager', 'config' => 'manager', 'apps' => 'manager', 'git' => 'manager', 'ftp' => 'manager', 'download' => 'manager',
    'bdownload' => 'manager', 'ai' => 'admin', 'widget' => 'admin', 'components' => 'admin', 'security' => 'admin', 'scan' => 'admin', 'alerts' => 'admin', 'cron' => 'admin', 'docker' => 'admin', 'users' => 'admin'];

if ($page !== 'api' && !can(PAGE_ROLE[$page] ?? 'viewer')) {
    http_response_code(403);
    layout('Нет доступа', '', '<p class="alert">У вашей роли нет доступа к этому разделу. Обратитесь к администратору панели.</p>');
    exit;
}
if ($method === 'POST' && !can('manager') && !in_array($page, ['logout', 'settings', 'api', 'feedback'], true) && !($page === 'files' && can_site())) {
    http_response_code(403);
    layout('Только просмотр', '', '<p class="alert">Ваша роль позволяет только просматривать. Изменения может вносить менеджер или администратор.</p>');
    exit;
}

/* ---------- Действия ---------- */

if ($page === 'api') {
    header('Content-Type: application/json; charset=utf-8');
    if ($method !== 'POST' || !csrf_ok()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'log' => 'Запрос отклонён: обновите страницу и повторите']);
        exit;
    }
    @set_time_limit(600);
    $action = (string) ($_POST['action'] ?? '');
    $arg = (string) ($_POST['arg'] ?? '');
    if (!can(preg_match('/^(service_|reboot|panel_|sec_|cron_|docker_|user_|alerts_|scan_|ai_|mail_autoclean|shot_setup|dbtool_)/', $action) ? 'admin' : 'manager')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'log' => 'У вашей роли нет прав на это действие.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    session_write_close();
    $map = [
        'ssl_issue' => ['ssl-issue', $arg],
        'ssl_force' => ['ssl-issue', $arg, 'force'],
        'ssl_dns_start' => ['ssl-dns-start', $arg],
        'ssl_dns_finish' => ['ssl-dns-finish', $arg],
        'service_restart' => ['service-restart', $arg],
        'service_reload' => ['service-reload', $arg],
        'reboot' => ['reboot'],
        'db_dump' => ['db-dump', $arg],
        'dump_delete' => ['dump-delete', $arg],
        'site_delete' => ['site-delete', $arg],
        'backup_start' => ['backup-start'],
        'backup_delete' => ['backup-delete', $arg],
        'db_restore' => ['db-restore', $arg],
        'cron_delete' => ['cron-delete', $arg],
        'ftp_delete' => ['ftp-delete', $arg],
        'mail_flush' => ['mail-flush'],
        'mail_clear_frozen' => ['mail-clear-frozen'],
        'git_deploy' => ['git-deploy', $arg],
        'git_deploy_force' => ['git-deploy', $arg, 'force'],
        'git_remove' => ['git-remove', $arg],
        'scan_start' => ['scan-start'],
        'scan_quarantine' => ['scan-quarantine', $arg],
        'scan_restore' => ['scan-restore', $arg],
        'scan_purge' => ['scan-purge', $arg],
        'sitecheck_run' => ['sitecheck-run'],
        'docker_start' => ['docker-start', $arg],
        'docker_stop' => ['docker-stop', $arg],
        'docker_restart' => ['docker-restart', $arg],
        'user_delete' => ['user-delete', $arg],
        'backup_remote_off' => ['backup-remote-off'],
        'panel_update' => ['panel-update'],
        'panel_check' => ['panel-update-check'],
        'sec_autoupd_on' => ['sec-autoupd-on'],
        'sec_f2b_on' => ['sec-f2b-on'],
        'sec_f2b_unban' => ['sec-f2b-unban', $arg],
        'sec_fw_on' => ['sec-fw-on'],
        'sec_fw_confirm' => ['sec-fw-confirm'],
        'sec_fw_off' => ['sec-fw-off'],
        'sec_fw_deny' => ['sec-fw-deny', $arg],
        'sec_fw_delete' => ['sec-fw-delete', $arg],
        'mail_autoclean_on' => ['mail-autoclean-on'],
        'mail_autoclean_off' => ['mail-autoclean-off'],
        'alerts_find_chat' => ['alerts-find-chat'],
        'alerts_disconnect' => ['alerts-disconnect'],
        'site_shot' => ['site-shot', $arg],
        'sec_stack' => ['stack-install', $arg],
        'sec_component' => ['component-install', $arg],
        'sec_php_off' => ['php-unit-disable', $arg],
        'sec_php_on' => ['php-unit-enable', $arg],
        'sec_php_harden' => ['php-harden', $arg],
        'dbtool_setup' => ['dbtool-setup'],
        'dbtool_off' => ['dbtool-off'],
        'shot_setup' => ['shot-setup'],
        'ai_forget' => ['ai-forget'],
        'alerts_test' => ['alerts-test'],
        'alerts_run' => ['alerts-run'],
        'sec_refresh' => ['sec-refresh'],
        'sec_upgrade' => ['sec-upgrade'],
        'sec_http2_off' => ['sec-http2-off'],
        'sec_apache_http2_off' => ['sec-apache-http2-off'],
    ];
    if ($action === 'panel_update' && !feature_allowed('updates')) {
        echo json_encode(['ok' => false, 'log' => 'Обновления входят в лицензию. Введите ключ в «Настройках», блок «Лицензия».'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (isset($map[$action])) {
        [$rc, $out] = helper($map[$action]);
        cache_clear((bool) preg_match('/^(sec_|panel_|service_|reboot|docker_|user_)/', $action));
        if ($action === 'panel_check') { // помощник отвечает данными, человеку показываем обычный текст
            $v = json_decode($out, true);
            if (!is_array($v) || empty($v['latest'])) {
                $rc = 1;
                $out = "Не удалось узнать номер последней версии: нет связи с github.com.\nПроверьте, что сервер выходит в интернет, и повторите.";
            } elseif (version_compare((string) $v['latest'], (string) $v['current'], '>')) {
                $out = "Вышла новая версия: {$v['latest']}.\nУ вас установлена {$v['current']}.\nЗакройте это окно и нажмите «Обновить панель до {$v['latest']}».";
            } else {
                $out = "У вас последняя версия: {$v['current']}.\nОбновлять нечего.";
            }
        }
        audit($action, $arg, $rc === 0);
    } else {
        $rc = 1;
        $out = 'Неизвестное действие';
    }
    echo json_encode(['ok' => $rc === 0, 'log' => $out], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Страницы ---------- */

switch ($page) {
    case 'domains':
        page_domains();
        break;
    case 'ssl':
        page_ssl();
        break;
    case 'newsite':
        page_newsite();
        break;
    case 'config':
        page_site((string) ($_GET['d'] ?? ''));
        break;
    case 'databases':
        page_databases();
        break;
    case 'download':
        download_dump((string) ($_GET['f'] ?? ''));
        break;
    case 'services':
        page_services();
        break;
    case 'security':
        page_security();
        break;
    case 'settings':
        page_settings();
        break;
    case 'apps':
        page_apps();
        break;
    case 'git':
        page_git();
        break;
    case 'checks':
        page_checks();
        break;
    case 'scan':
        page_scan();
        break;
    case 'docker':
        page_docker();
        break;
    case 'users':
        page_users();
        break;
    case 'ping':
        header('Content-Type: application/json');
        echo json_encode(['version' => DSP_VERSION]);
        break;
    case 'analytics':
        page_analytics();
        break;
    case 'alerts':
        page_alerts();
        break;
    case 'site':
        page_site_view();
        break;
    case 'shot':
        page_shot();
        break;
    case 'feedback':
        page_feedback();
        break;
    case 'ai':
        page_ai();
        break;
    case 'widget':
        page_widget();
        break;
    case 'files':
        page_files();
        break;
    case 'components':
        page_components();
        break;
    case 'fbpoll': // вызывается страницей в фоне: проверяет, не ответил ли разработчик
        header('Content-Type: application/json');
        license_check();
        $n = fb_unread(true, !empty($_GET['now']));
        echo json_encode(['unread' => $n, 'changed' => (int) ($GLOBALS['fb_changed'] ?? 0)]);
        break;
    case 'processes':
        page_processes();
        break;
    case 'backups':
        page_backups();
        break;
    case 'bdownload':
        download_backup((string) ($_GET['id'] ?? ''), (string) ($_GET['f'] ?? ''));
        break;
    case 'cron':
        page_cron();
        break;
    case 'ftp':
        page_ftp();
        break;
    case 'mail':
        page_mail();
        break;
    case 'dns':
        page_dns();
        break;
    case 'help':
        page_help();
        break;
    default:
        page_overview();
}

function render_login(?string $error): void
{
    ?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Вход — Dewiar Server Panel</title>
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="stylesheet" href="/assets/style.css">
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
</form>
</body>
</html><?php
}

/** Разделы меню и вкладки внутри них. Показываются только доступные текущей роли. */
function nav_groups(): array
{
    $g = [
        'overview' => ['Главная', 'home', 'teal', ['overview' => 'Главная']],
        'ai' => ['ИИ-помощник', 'ai', 'violet', ['ai' => 'Диалог', 'widget' => 'ИИ-виджет для сайтов', 'ai-setup' => 'Подключение']],
        'domains' => ['Сайты', 'sites', 'blue', ['domains' => 'Сайты', 'ssl' => 'SSL', 'apps' => 'Приложения', 'git' => 'Git', 'analytics' => 'Аналитика', 'checks' => 'Доступность', 'dns' => 'DNS', 'ftp' => 'FTP']],
        'databases' => ['Данные', 'db', 'violet', ['databases' => 'Базы данных', 'backups' => 'Резервные копии']],
        'mail' => ['Почта', 'mail', 'sky', ['mail' => 'Почта']],
        'services' => ['Сервер', 'server', 'orange', ['services' => 'Службы', 'processes' => 'Процессы', 'cron' => 'Планировщик', 'docker' => 'Docker', 'components' => 'Компоненты']],
        'security' => ['Безопасность', 'shield', 'rose', ['security' => 'Проверка защиты', 'security-vuln' => 'Уязвимости', 'security-fw' => 'Файрвол', 'security-bans' => 'Блокировки', 'scan' => 'Проверка файлов']],
        'settings' => ['Настройки', 'settings', 'violet', ['settings' => 'Панель', 'alerts' => 'Оповещения', 'users' => 'Пользователи', 'feedback' => 'Обращения', 'help' => 'Справка']],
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
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e($_SESSION['csrf']) ?>">
<title><?= e($title) ?> — Dewiar Server Panel</title>
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="stylesheet" href="/assets/style.css">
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
  <?php if (can('viewer')): ?>
  <div class="side-tools">
    <a class="btn icon-btn" href="?p=feedback&amp;new=bug&amp;from=<?= $fbFrom ?>" title="Сообщить об ошибке" aria-label="Сообщить об ошибке"><?= icon('bug', 'rose', 22) ?></a>
    <a class="btn icon-btn" href="?p=feedback&amp;new=idea&amp;from=<?= $fbFrom ?>" title="Предложить идею" aria-label="Предложить идею"><?= icon('bulb', 'amber', 22) ?></a>
    <a class="fb-new" id="fb-new" href="?p=feedback"<?= $fbNew ? '' : ' hidden' ?>>Сообщение разработчика<?= $fbNew > 1 ? ': ' . $fbNew : '' ?></a>
  </div>
  <?php endif; ?>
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
<dialog id="dlg">
  <h2 id="dlg-title"></h2>
  <p id="dlg-text"></p>
  <pre id="dlg-log" hidden></pre>
  <div class="dlg-actions">
    <button class="btn" id="dlg-cancel" type="button">Отмена</button>
    <button class="btn primary" id="dlg-ok" type="button">Выполнить</button>
  </div>
</dialog>
<script src="/assets/app.js"></script>
</body>
</html><?php
}

function action_btn(string $cls, string $action, string $arg, string $label, string $title, string $text, string $next = ''): string
{
    return '<button class="btn ' . $cls . '" data-action="' . e($action) . '" data-arg="' . e($arg) . '" data-title="' . e($title)
        . '" data-text="' . e($text) . '"' . ($next !== '' ? ' data-next="' . e($next) . '"' : '') . '>' . e($label) . '</button>';
}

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
        foreach (sec_checks($aud['data'], $sec['data'] ?? []) as $ch) {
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

/* ---------- Сайты: витрина ---------- */

/** Группы сайтов с одним общим сертификатом (например, *.example.com): группа => сайты. */
function cert_groups(array $list): array
{
    $groups = [];
    foreach ($list as $site) {
        if (!empty($site['group']) && (!empty($site['shared']) || !empty($site['cert_wild']))) {
            $groups[$site['group']][] = $site;
        }
    }
    return $groups;
}

function page_domains(): void
{
    $sites = helper_json(['sites']);
    ob_start();
    if (isset($sites['error'])) {
        echo '<p class="alert">' . nl2br(e($sites['error'])) . '</p>';
        layout('Сайты', 'domains', (string) ob_get_clean());
        return;
    }
    $list = $sites['data'];
    if (can_site()) { // владелец сайта видит только свои сайты
        $mine = my_sites();
        $list = array_values(array_filter($list, function ($s) use ($mine) {
            return in_array($s['domain'], $mine, true);
        }));
    }
    usort($list, function ($a, $b) {
        return strcmp($a['domain'], $b['domain']);
    });
    $up = [];
    foreach (helper_json(['sitecheck'])['data'] ?? [] as $x) {
        $up[$x['domain']] = $x;
    }
    echo '<div class="toolbar"><input id="q" type="search" placeholder="Поиск по домену" aria-label="Поиск по домену">'
        . '<span class="muted grow">Всего: ' . count($list) . '</span>' . (can('manager') ? '<a class="btn primary" href="?p=newsite">Новый сайт</a>' : '') . '</div>';
    // Сертификаты, которым нужно внимание: коротко, подробности на вкладке «SSL»
    $soon = [];
    foreach ($list as $site) {
        $st = cert_state($site);
        if (in_array($st[0], ['warn', 'bad'], true)) {
            $soon[$site['group'] ?? $site['domain']] = (int) ($st[2] ?? 0);
        }
    }
    if ($soon && can('viewer')) {
        $min = min($soon);
        echo '<a class="notice ' . ($min <= 7 ? 'bad' : 'warn') . '" href="?p=ssl">' . icon('lock', $min <= 7 ? 'rose' : 'amber', 22) . '<span><b>' . ($min < 0 ? 'Сертификат истёк.' : 'Сертификат истекает через ' . $min . ' дн.')
            . '</b>' . (count($soon) > 1 ? ' Внимания требуют сертификатов: ' . count($soon) . '.' : '') . '</span><span class="go">Перейти к SSL →</span></a>';
    }
    if (can('admin') && !shot_ready()) {
        echo '<div class="notice"><span><b>Снимков сайтов пока нет.</b> Их делает сам сервер, а не ваш браузер: для этого на сервер нужно один раз поставить программу-браузер, которая работает без окна.</span>'
            . action_btn('', 'shot_setup', '', 'Установить браузер для снимков', 'Браузер для снимков сайтов',
                'На сервер будет установлен браузер: в Debian — Chromium из репозитория системы, в Ubuntu — Google Chrome с dl.google.com (около 350 МБ вместе с библиотеками). Он запускается только для снимков, без окна и от пользователя без прав. Занимает 1–3 минуты.') . '</div>';
    }
    echo '<div class="showcase">';
    foreach ($list as $site) {
        $d = $site['domain'];
        $st = cert_state($site);
        $chk = $up[$d] ?? null;
        $handler = !empty($site['php_ver']) ? 'PHP ' . $site['php_ver'] : backend_label($site['backend']);
        echo '<a class="site-tile" href="?p=site&amp;d=' . e(rawurlencode($d)) . '" data-names="' . e(implode(' ', $site['names'])) . '">' . site_thumb($d)
            . '<span class="st-name">' . ($chk ? '<i class="dot ' . e($chk['state']) . '" title="' . e($chk['text']) . '"></i>' : '') . '<b>' . e($d) . '</b></span>'
            . '<span class="st-meta"><span>' . e($handler) . '</span>' . ($st[0] !== 'ok' ? '<span class="badge ' . $st[0] . '">' . e($st[1]) . '</span>' : '') . '</span></a>';
    }
    echo '</div>';
    layout('Сайты', 'domains', (string) ob_get_clean(), 'Все сайты из настроек nginx. Нажмите на сайт, чтобы открыть его страницу: адрес, настройки, доступность, посещения.');
}

/* ---------- SSL-сертификаты ---------- */

function page_ssl(): void
{
    $sites = helper_json(['sites']);
    ob_start();
    if (isset($sites['error'])) {
        echo '<p class="alert">' . nl2br(e($sites['error'])) . '</p>';
        layout('SSL-сертификаты', 'ssl', (string) ob_get_clean());
        return;
    }
    $list = $sites['data'];
    usort($list, function ($a, $b) {
        $da = cert_state($a)[2];
        $db = cert_state($b)[2];
        return ($da ?? 99999) <=> ($db ?? 99999) ?: strcmp($a['domain'], $b['domain']);
    });
    echo '<div class="toolbar"><input id="q" type="search" placeholder="Поиск по домену" aria-label="Поиск по домену"><span class="grow"></span></div>';
    $groups = cert_groups($list);
    if ($groups) {
        echo '<section class="panel shared-certs" id="shared"><h2>Общие сертификаты</h2><p class="muted">Один сертификат работает сразу на нескольких сайтах. Продлевается он один раз, и все сайты получают новый срок.</p>';
        foreach ($groups as $gid => $members) {
            $site = $members[0];
            $st = cert_state($site);
            $d = $site['domain'];
            $doms = array_column($members, 'domain');
            echo '<div class="shared-cert" data-names="' . e(implode(' ', $doms)) . '"><header><h3>' . e(cert_label($site)) . '</h3><span class="badge ' . $st[0] . '">' . e($st[1]) . '</span><span class="muted">сайтов: ' . count($members) . '</span></header>'
                . '<p class="muted">' . e(implode(', ', array_slice($doms, 0, 8))) . (count($doms) > 8 ? ' и ещё ' . (count($doms) - 8) : '') . '</p>';
            if (!empty($site['cert_wild']) || !empty($site['wildcard'])) {
                if (!empty($site['dns_pending'])) {
                    echo '<div class="dns"><b>Шаг 2. Добавьте TXT-записи у регистратора домена</b>';
                    foreach ($site['dns_pending'] as $r) {
                        echo '<div class="rec"><span>Имя</span><code>' . e($r['name']) . '</code><span>Значение</span><code>' . e($r['value']) . '</code></div>';
                    }
                    echo '<p class="muted">Если регистратор сам дописывает домен, в поле «Имя» вводите только часть до домена, например <code>_acme-challenge</code>. Две записи с одним именем нужны обе. После сохранения подождите 5–30 минут.</p></div><p>'
                        . action_btn('primary', 'ssl_dns_finish', $d, 'Записи добавлены — выпустить', 'Выпустить общий сертификат', 'Панель проверит, что TXT-записи видны в DNS, запросит сертификат и установит его сразу на все сайты группы.') . ' '
                        . action_btn('', 'ssl_dns_start', $d, 'Получить новые записи', 'Получить новые TXT-записи', 'Прежние значения перестанут действовать. Используйте, если задание устарело или записи были введены с ошибкой.') . '</p>';
                } else {
                    echo '<p>' . action_btn(in_array($st[0], ['warn', 'bad'], true) ? 'primary' : '', 'ssl_dns_start', $d, 'Продлить: получить TXT-записи', 'Продление общего сертификата, шаг 1',
                        'Let\'s Encrypt выдаст TXT-записи. Их нужно добавить у регистратора домена, затем подтвердить здесь. Сертификат обновится сразу на всех сайтах группы.')
                        . ' <a href="?p=help#shared">Как это работает и можно ли без ручных записей</a></p>';
                }
            } else {
                echo '<p class="muted">Этот сертификат выдан на несколько имён без маски. Продлить его из панели пока нельзя: перевыпустите его тем же способом, каким получали. <a href="?p=help#shared">Подробнее</a></p>';
            }
            echo '</div>';
        }
        echo '</section>';
    }
    $own = 0;
    echo '<h2 class="sub">Сертификаты отдельных сайтов</h2><div class="cards">';
    foreach ($list as $site) {
        $st = cert_state($site);
        $d = $site['domain'];
        if (!empty($site['group']) && isset($groups[$site['group']])) {
            continue; // сертификат этого сайта общий: он в блоке выше
        }
        $own++;
        $inGroup = false;
        $aliases = array_values(array_diff($site['names'], [$d]));
        $ci = $site['cert_info'] ?? null;
        echo '<article class="card" data-names="' . e(implode(' ', $site['names'])) . '">';
        echo '<header><h3><a href="?p=site&amp;d=' . e(rawurlencode($d)) . '">' . e($d) . '</a> <a class="ext" href="' . ($site['ssl'] ? 'https://' : 'http://') . e($d) . '" target="_blank" rel="noopener" title="Открыть сайт в новой вкладке">↗</a>'
            . '</h3><span class="badge ' . $st[0] . '">' . e($st[1]) . '</span></header>';
        echo '<div class="chips">';
        if (!empty($site['managed'])) {
            echo '<span class="own">Создан в панели</span>';
        }
        foreach (array_slice($aliases, 0, 4) as $al) {
            echo '<span>' . e($al) . '</span>';
        }
        if (count($aliases) > 4) {
            echo '<span>+' . (count($aliases) - 4) . '</span>';
        }
        echo '</div><dl>';
        if ($ci) {
            echo '<dt>Сертификат</dt><dd>до ' . date('d.m.Y', (int) $ci['not_after']) . ($ci['issuer'] ? ', ' . e($ci['issuer']) : '') . '</dd>';
        }
        echo '</dl>';

        if ($inGroup) {
            echo '<p class="shared-note">Сертификат общий: <b>' . e(cert_label($site)) . '</b>' . (!empty($site['shared']) ? ', ещё ' . count($site['shared']) . ' сайтов' : '') . '. <a href="#shared">Продлевается вверху страницы</a></p>';
        } elseif (!empty($site['dns_pending'])) {
            echo '<div class="dns"><b>Шаг 2. Добавьте TXT-записи у регистратора домена</b>';
            foreach ($site['dns_pending'] as $r) {
                echo '<div class="rec"><span>Имя</span><code>' . e($r['name']) . '</code><span>Значение</span><code>' . e($r['value']) . '</code></div>';
            }
            echo '<p class="muted">Нажмите на значение, чтобы выделить его целиком. Если регистратор сам дописывает домен, в поле «Имя» вводите только часть до домена, например <code>_acme-challenge</code>. '
                . 'Две записи с одним именем нужны обе. После сохранения подождите 5–30 минут.</p></div>';
        }
        echo '<footer>';
        if ($inGroup) {
            // кнопки сертификата — в блоке «Общие сертификаты»
        } elseif (!empty($site['wildcard'])) {
            if (!empty($site['dns_pending'])) {
                echo action_btn('primary', 'ssl_dns_finish', $d, 'Записи добавлены — выпустить', 'Выпустить wildcard-сертификат',
                    'Панель проверит, что TXT-записи видны в DNS, и только после этого запросит сертификат для ' . $d . '.');
                echo action_btn('', 'ssl_dns_start', $d, 'Получить новые записи', 'Получить новые TXT-записи',
                    'Прежние значения перестанут действовать. Используйте, если задание устарело или записи были введены с ошибкой.');
            } elseif ($site['cert']) {
                echo action_btn('primary', 'ssl_dns_start', $d, 'Wildcard SSL: получить TXT-записи', 'Wildcard-сертификат, шаг 1',
                    'Let\'s Encrypt выдаст TXT-записи для ' . $d . '. Их нужно добавить у регистратора домена, затем подтвердить в панели.');
            }
        } elseif ($site['cert'] || !empty($site['managed'])) {
            echo action_btn('primary', 'ssl_issue', $d, $site['cert'] ? 'Выпустить / продлить SSL' : 'Включить SSL', 'Сертификат для ' . $d,
                'Будет запрошен сертификат Let\'s Encrypt для ' . $d . ' и установлен в nginx. Обычно это занимает до минуты.');
            if ($site['cert']) {
                echo action_btn('', 'ssl_force', $d, 'Перевыпустить', 'Перевыпустить принудительно',
                    'Сертификат для ' . $d . ' будет выпущен заново, даже если текущий ещё действует. Лимит Let\'s Encrypt: не больше 5 одинаковых сертификатов в неделю.');
            }
        }
        echo '</footer></article>';
    }
    echo '</div>' . ($own ? '' : '<p class="muted">У всех сайтов общие сертификаты: они в блоке выше.</p>');
    layout('SSL-сертификаты', 'ssl', (string) ob_get_clean(), 'Сертификаты всех сайтов. Первыми идут те, у которых срок истекает раньше. <a href="?p=help#ssl">Как работает продление</a> · <a href="?p=help#wildcard">Wildcard-сертификаты</a>');
}

function page_newsite(): void
{
    $result = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) {
            $result = [1, 'Сессия устарела, обновите страницу'];
        } else {
            $result = helper(['site-create'], (string) json_encode([
                'domain' => trim((string) ($_POST['domain'] ?? '')), 'www' => !empty($_POST['www']),
                'type' => (string) ($_POST['type'] ?? ''), 'php_ver' => (string) ($_POST['php_ver'] ?? ''),
                'proxy_url' => trim((string) ($_POST['proxy_url'] ?? '')),
            ]));
        }
    }
    $opt = helper_json(['site-options']);
    ob_start();
    echo '<p><a class="btn" href="?p=domains">← К сайтам</a></p>';
    if ($result) {
        echo '<section class="panel"><p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . ($result[0] === 0 ? 'Сайт создан.' : 'Сайт не создан.') . '</p><pre class="code">' . e($result[1]) . '</pre></section>';
    }
    if (isset($opt['error'])) {
        echo '<p class="alert">' . nl2br(e($opt['error'])) . '</p>';
    } elseif (!$opt['data']['conf_dir']) {
        echo '<p class="alert">В nginx.conf не подключён каталог для дополнительных сайтов. Добавьте в блок http строку <code>include /etc/nginx/conf.d/*.conf;</code>, создайте каталог и обновите страницу.</p>';
    } else {
        $php = $opt['data']['php'];
        $type = (string) ($_POST['type'] ?? ($php ? 'php' : 'static'));
        echo '<form class="panel form" method="post" action="?p=newsite"><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
        echo '<label>Домен<input name="domain" required placeholder="example.com" value="' . e($result && $result[0] !== 0 ? ($_POST['domain'] ?? '') : '') . '"></label>';
        echo '<label class="check"><input type="checkbox" name="www" value="1" checked> Добавить имя с www</label>';
        echo '<fieldset><legend>Тип сайта</legend>';
        echo '<label class="check"><input type="radio" name="type" value="php"' . ($type === 'php' ? ' checked' : '') . ($php ? '' : ' disabled') . '> PHP-сайт'
            . ($php ? '' : ' <span class="muted">(службы PHP-FPM на сервере не найдены)</span>') . '</label>';
        echo '<label class="check"><input type="radio" name="type" value="static"' . ($type === 'static' ? ' checked' : '') . '> Статический сайт (HTML, CSS, JS)</label>';
        echo '<label class="check"><input type="radio" name="type" value="proxy"' . ($type === 'proxy' ? ' checked' : '') . '> Прокси на приложение (Node.js, Python и другие)</label></fieldset>';
        if ($php) {
            echo '<label>Версия PHP<select name="php_ver">';
            foreach ($php as $v) {
                echo '<option>' . e($v['ver']) . '</option>';
            }
            echo '</select><span class="muted">Используется только для PHP-сайта. Версию можно сменить позже.</span></label>';
        }
        echo '<label>Адрес приложения<input name="proxy_url" placeholder="http://127.0.0.1:3000"><span class="muted">Только для прокси.</span></label>';
        echo '<p class="muted">Конфигурация появится в <span class="mono">' . e($opt['data']['conf_dir']) . '</span>, файлы сайта в <span class="mono">/var/www/dewiar/домен/public</span>. Сайт создаётся без SSL, сертификат включается кнопкой в карточке, когда домен направлен на сервер.</p>';
        echo '<button class="btn primary" type="submit">Создать сайт</button></form>';
    }
    layout('Новый сайт', 'domains', (string) ob_get_clean(), 'Панель создаст каталог, отдельного пользователя, настройки nginx и, для PHP-сайта, отдельный пул PHP-FPM. Существующие сайты не затрагиваются.');
}

function page_site(string $domain): void
{
    $result = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) {
            $result = [1, 'Сессия устарела, обновите страницу'];
        } elseif (($_POST['op'] ?? '') === 'php') {
            $result = helper(['site-php', $domain, (string) ($_POST['php_ver'] ?? '')]);
        } elseif (($_POST['op'] ?? '') === 'save') {
            $result = helper(['config-save', $domain, (string) ($_POST['file'] ?? '')], (string) ($_POST['content'] ?? ''));
        }
    }
    $res = helper_json(['site-config', $domain]);
    $sites = helper_json(['sites']);
    $site = null;
    foreach ($sites['data'] ?? [] as $s) {
        if ($s['domain'] === $domain) {
            $site = $s;
        }
    }
    ob_start();
    echo '<p><a class="btn" href="?p=domains">← К сайтам</a></p>';
    if ($result) {
        echo '<section class="panel"><p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . ($result[0] === 0 ? 'Выполнено.' : 'Не выполнено.') . '</p><pre class="code">' . e($result[1]) . '</pre></section>';
    }
    if (isset($res['error']) || !$site) {
        echo '<p class="alert">' . nl2br(e($res['error'] ?? 'Сайт не найден')) . '</p>';
        layout('Сайт ' . $domain, 'domains', (string) ob_get_clean());
        return;
    }
    if (!empty($site['managed'])) {
        echo '<section class="panel"><h2>Управление сайтом</h2>';
        if ($site['type'] === 'php') {
            $opt = helper_json(['site-options']);
            echo '<form method="post" action="?p=config&amp;d=' . e(rawurlencode($domain)) . '" class="inline"><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
                . '<input type="hidden" name="op" value="php"><label>Версия PHP <select name="php_ver">';
            foreach ($opt['data']['php'] ?? [] as $v) {
                echo '<option' . ($v['ver'] === $site['php_ver'] ? ' selected' : '') . '>' . e($v['ver']) . '</option>';
            }
            echo '</select></label><button class="btn primary" type="submit">Сменить версию</button></form>';
        }
        echo '<p>' . action_btn('danger', 'site_delete', $domain, 'Удалить сайт', 'Удалить сайт ' . $domain,
            'Сайт будет отключён и убран из nginx. Файлы сайта останутся на сервере, их можно удалить вручную.', '?p=domains') . '</p></section>';
    } else {
        echo '<p class="muted">Этот сайт создан не в панели. Версия PHP и другие параметры меняются в его конфигурации ниже.</p>';
    }
    foreach ($res['data'] as $f) {
        echo '<form class="panel" method="post" action="?p=config&amp;d=' . e(rawurlencode($domain)) . '"><h2>' . ($f['kind'] === 'nginx' ? 'nginx' : 'Apache')
            . ' <span class="mono muted">' . e($f['file']) . '</span></h2><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
            . '<input type="hidden" name="op" value="save"><input type="hidden" name="file" value="' . e($f['file']) . '">'
            . '<textarea name="content" class="editor" spellcheck="false" rows="' . min(34, max(8, substr_count($f['content'], "\n") + 2)) . '" aria-label="Содержимое файла">' . e($f['content']) . '</textarea>'
            . '<div class="form-foot"><span class="muted">Перед применением настройки проверяются. При ошибке прежний файл возвращается автоматически.</span>'
            . '<button class="btn primary" type="submit">Сохранить и применить</button></div></form>';
    }
    layout('Сайт ' . $domain, 'domains', (string) ob_get_clean(), 'Настройки веб-сервера для этого сайта. <a href="?p=help#editor">Как работает редактор и откат</a>');
}

/* ---------- Базы данных ---------- */

/** Блок «Таблицы и данные»: включение Adminer и вход в него. */
function dbtool_block(): void
{
    $dt = helper_json(['dbtool-state'])['data'] ?? ['on' => false];
    echo '<section class="panel" id="dbtool"><h2>Таблицы и данные</h2>';
    if (!empty($dt['on'])) {
        echo '<p>Просмотр и правка таблиц, запросы SQL, импорт и экспорт. Откроется в новой вкладке; имя и пароль пользователя базы вводятся там.</p>'
            . (empty($dt['alive']) ? '<p class="alert">Служба не отвечает. Нажмите «Обновить Adminer»: она будет установлена заново.</p>' : '')
            . (!empty($dt['newer']) ? '<p class="alert">Вышел Adminer ' . e((string) $dt['latest']) . ', у вас ' . e((string) $dt['version']) . '. Обновите: в новых версиях закрывают уязвимости.</p>' : '')
            . '<div class="fb-actions"><a class="btn primary" href="/dbtool.php" target="_blank" rel="noopener">Открыть базы данных ↗</a>';
        if (can('admin')) {
            echo action_btn('', 'dbtool_setup', '', 'Обновить Adminer', 'Обновление Adminer', 'Панель скачает последнюю версию Adminer с GitHub и перезапустит его службу. Базы данных не затрагиваются.')
                . action_btn('', 'dbtool_off', '', 'Выключить', 'Выключить работу с таблицами', 'Служба Adminer будет остановлена, программа удалена с сервера. Базы данных не затрагиваются.');
        }
        echo '<span class="muted">Adminer ' . e((string) ($dt['version'] ?? '')) . '</span></div>';
    } else {
        echo '<p>Просмотр и правка таблиц, запросы SQL, импорт и экспорт через Adminer — аналог phpMyAdmin в одном файле.</p>'
            . '<p class="muted">Adminer работает отдельной службой от пользователя без прав и открывается только после входа в панель: снаружи его адреса не существует.</p>'
            . (can('admin') ? '<p>' . action_btn('primary', 'dbtool_setup', '', 'Включить работу с таблицами', 'Работа с таблицами (Adminer)',
                'Панель скачает последнюю версию Adminer с GitHub (сборка только для MySQL и MariaDB, около 400 КБ) и запустит его отдельной службой без прав. Если у PHP нет модуля MySQL, он будет установлен. Занимает до минуты.') . '</p>'
                : '<p class="muted">Включить может администратор панели.</p>');
    }
    echo '</section>';
}

function page_databases(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'create') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $result = helper(['db-create'], (string) json_encode(['name' => $name, 'user' => trim((string) ($_POST['user'] ?? '')) ?: $name, 'pass' => (string) ($_POST['pass'] ?? '')]));
    }
    $dbs = helper_json(['databases']);
    $dumps = helper_json(['dumps']);
    ob_start();
    echo form_result($result);
    echo stack_block();
    dbtool_block();
    echo '<section class="panel"><h2>Базы данных</h2>';
    if (isset($dbs['error'])) {
        echo '<p class="alert">' . nl2br(e($dbs['error'])) . '</p>';
    } elseif (!$dbs['data']) {
        echo '<p class="muted">Пользовательских баз данных нет.</p>';
    } else {
        $max = max(1.0, max(array_column($dbs['data'], 'size')));
        echo '<table><thead><tr><th>База</th><th>Таблиц</th><th>Размер</th><th></th></tr></thead><tbody>';
        foreach ($dbs['data'] as $db) {
            echo '<tr><td><b>' . e($db['name']) . '</b></td><td>' . (int) $db['tables'] . '</td><td><div class="sizebar"><i style="width:' . max(2, (int) round($db['size'] / $max * 100)) . '%"></i></div>' . e(fmt_bytes((float) $db['size'])) . '</td>'
                . '<td class="right">' . action_btn('primary', 'db_dump', $db['name'], 'Сделать дамп', 'Дамп базы ' . $db['name'],
                    'Будет создана сжатая копия базы ' . $db['name'] . '. Сайт при этом продолжает работать. Для больших баз это может занять несколько минут.') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    if (can('manager')) {
        echo '<details class="panel" id="create"><summary><b>Создать базу данных</b> <span class="muted">с отдельным пользователем</span></summary>'
            . '<form method="post" action="?p=databases" class="form" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="create">'
            . '<label>Имя базы<input name="name" required pattern="[a-z][a-z0-9_]{0,47}" placeholder="shop"><span class="muted">Латинские буквы в нижнем регистре, цифры и подчёркивание.</span></label>'
            . '<label>Пользователь базы<input name="user" pattern="[a-z][a-z0-9_]{0,31}" placeholder="как имя базы"></label>'
            . '<label>Пароль<input name="pass" type="text" class="masked" autocomplete="off" placeholder="оставьте пустым — панель создаст надёжный"></label>'
            . '<div class="form-foot"><span class="muted">Пароль будет показан один раз после создания.</span><button class="btn primary" type="submit">Создать базу</button></div></form></details>';
    }
    echo '<section class="panel"><h2>Сохранённые дампы</h2>';
    if (isset($dumps['error'])) {
        echo '<p class="alert">' . nl2br(e($dumps['error'])) . '</p>';
    } elseif (!$dumps['data']) {
        echo '<p class="muted">Дампов пока нет.</p>';
    } else {
        echo '<table><thead><tr><th>Файл</th><th>Создан</th><th>Размер</th><th></th></tr></thead><tbody>';
        foreach ($dumps['data'] as $d) {
            echo '<tr><td class="mono">' . e($d['file']) . '</td><td>' . date('d.m.Y H:i', (int) $d['time']) . '</td><td>' . e(fmt_bytes((float) $d['size'])) . '</td>'
                . '<td class="right"><a class="btn" href="?p=download&amp;f=' . e(rawurlencode($d['file'])) . '">Скачать</a> '
                . action_btn('', 'db_restore', 'dump:' . $d['file'], 'Восстановить', 'Восстановить базу из дампа',
                    'Содержимое базы будет заменено данными из файла ' . $d['file'] . '. Текущее состояние перед этим сохранится отдельным дампом.') . ' '
                . action_btn('', 'dump_delete', $d['file'], 'Удалить', 'Удалить дамп', 'Файл ' . $d['file'] . ' будет удалён с сервера. Восстановить его будет нельзя.') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    layout('Базы данных', 'databases', (string) ob_get_clean(), 'Дамп — это полная копия базы в одном сжатом файле. Сделайте его перед обновлением сайта или переносом. <a href="?p=help#db">Как восстановить базу из дампа</a>');
}

function download_dump(string $file): void
{
    $dumps = helper_json(['dumps']);
    foreach ($dumps['data'] ?? [] as $d) {
        if ($d['file'] === $file) {
            session_write_close();
            @set_time_limit(0);
            header('Content-Type: application/gzip');
            header('Content-Length: ' . (int) $d['size']);
            header('Content-Disposition: attachment; filename="' . $d['file'] . '"');
            helper_stream(['dump-read', $file]);
            return;
        }
    }
    http_response_code(404);
    layout('Файл не найден', 'databases', '<p class="alert">Такого дампа на сервере нет.</p><p><a class="btn" href="?p=databases">К базам данных</a></p>');
}

/* ---------- Службы ---------- */

function page_services(): void
{
    $services = helper_json(['services']);
    ob_start();
    if (isset($services['error'])) {
        echo '<p class="alert">' . nl2br(e($services['error'])) . '</p>';
    } else {
        echo '<section class="panel"><table><thead><tr><th>Служба</th><th>Состояние</th><th>Автозапуск</th><th></th></tr></thead><tbody>';
        foreach ($services['data'] as $sv) {
            $ss = svc_state($sv);
            $name = (string) preg_replace('/\.service$/', '', $sv['unit']);
            echo '<tr><td><b>' . e($name) . '</b></td><td><span class="badge ' . $ss[0] . '">' . $ss[1] . '</span></td><td>' . ($sv['enabled'] === 'enabled' ? 'Включён' : e($sv['enabled'])) . '</td><td class="right">';
            if (preg_match('/^(nginx|apache2|httpd|(fp2-)?php[0-9.]*-?fpm)$/', $name)) {
                echo action_btn('', 'service_reload', $sv['unit'], 'Перечитать конфиг', 'Перечитать конфигурацию ' . $name,
                    'Служба ' . $name . ' применит новые настройки без остановки. Сайты не прерываются.') . ' ';
            }
            if ($ss[0] === 'bad') { // остановлена, хотя должна запускаться: даём разобраться и, для PHP, убрать из автозапуска
                if (preg_match('/^(fp2-)?php[0-9.]*-?fpm$/', $name)) {
                    echo action_btn('', 'sec_php_off', $sv['unit'], 'Отключить автозапуск', 'Отключить ' . $name, 'Служба ' . $name . ' перестанет запускаться при загрузке сервера. Если на ней работают сайты, панель откажет. Пакет не удаляется: включить можно обратно.') . ' ';
                }
                echo ai_ask_btn('Служба ' . $name . ' на сервере остановлена, хотя её автозапуск включён. Посмотри её состояние и журнал, выясни причину и скажи, нужна ли она: какие сайты или программы ей пользуются. Предложи, что сделать. Менять что-либо только после моего подтверждения.') . ' ';
            }
            echo action_btn('', 'service_restart', $sv['unit'], 'Перезапустить', 'Перезапустить ' . $name,
                'Служба ' . $name . ' будет перезапущена. Для nginx сначала проверяется конфигурация.') . '</td></tr>';
        }
        echo '</tbody></table></section>';
    }
    echo '<section class="panel"><h2>Сервер</h2><p class="muted">Полная перезагрузка сервера. Все сайты будут недоступны 1–3 минуты.</p>'
        . action_btn('danger', 'reboot', '', 'Перезагрузить сервер', 'Перезагрузить сервер',
            'Сервер будет перезагружен целиком. Сайты, почта и панель будут недоступны 1–3 минуты.') . '</section>';
    layout('Службы и сервер', 'services', (string) ob_get_clean(), '«Перечитать конфиг» применяет новые настройки без остановки сайтов. «Перезапустить» останавливает службу на несколько секунд. <a href="?p=help#services">Когда что выбирать</a>');
}

/* ---------- Справка ---------- */

function page_help(): void
{
    ob_start();
    help_body();
    $html = (string) ob_get_clean();
    if (isset($_GET['part'])) { // одна статья для окна с кнопки «?»
        header('Content-Type: text/html; charset=utf-8');
        echo preg_match('~<section class="panel help" id="' . preg_quote((string) $_GET['part'], '~') . '">(.*?)</section>~s', $html, $m) ? $m[1] : '<p>Статья не найдена.</p>';
        return;
    }
    layout('Справка', 'help', $html, 'Как устроена панель и что делает каждая кнопка.');
}

function help_body(): void
{
    ?>
<nav class="toc">
  <a href="#all"><b>Все возможности</b></a><a href="#license">Лицензия</a><a href="#components">Компоненты сервера</a><a href="#update">Обновление панели</a><a href="#speed">Скорость панели</a><a href="#access">Доступ по домену и 2FA</a><a href="#overview">Обзор и графики</a><a href="#analytics">Аналитика</a><a href="#widget">ИИ-виджет для сайтов</a><a href="#ai">ИИ-помощник</a><a href="#alerts">Оповещения</a><a href="#feedback">Ошибки и идеи</a><a href="#sitepage">Сайты</a><a href="#files">Файлы сайта</a><a href="#ssl">SSL-сертификаты</a><a href="#shared">Общие сертификаты</a><a href="#wildcard">Wildcard-сертификаты</a><a href="#newsite">Новый сайт</a>
  <a href="#editor">Редактор настроек</a><a href="#git">Git</a><a href="#scan">Проверка файлов</a><a href="#protect">Защита сервера</a><a href="#db">Базы данных</a><a href="#backups">Резервные копии</a><a href="#cron">Планировщик</a><a href="#ftp">FTP</a><a href="#mail">Почта</a><a href="#dnshelp">DNS</a><a href="#services">Службы и сервер</a><a href="#vuln">Уязвимости и обновления</a><a href="#security">Доступ к панели</a><a href="#trouble">Если что-то не работает</a>
</nav>

<section class="panel help" id="all"><h2>Все возможности панели</h2>
<p>Полный список того, что умеет панель. Любой раздел можно найти и через поиск: <b>Ctrl+K</b> на любой странице.</p>
<table class="ref"><thead><tr><th>Раздел</th><th>Что умеет</th></tr></thead><tbody>
<?php
    $ref = [
        ['Главное', null, null],
        ['ИИ-помощник', '?p=ai', 'Отвечает на вопросы о сервере и выполняет поручения обычными словами. Сам смотрит журналы, службы и настройки; всё, что меняет сервер, делает после вашего подтверждения. Принимает снимки экрана, фото, PDF, Word и текстовые файлы. Работает с ключом любого поставщика ИИ или со своей моделью в локальной сети, поддерживает прокси.'],
        ['ИИ-виджет для сайтов', '?p=widget', 'Кнопка в углу вашего сайта: посетитель задаёт вопрос, ИИ отвечает по страницам сайта и вашим материалам. Сканирование сайта, лимиты, список вопросов посетителей. Отдельная служба без доступа к серверу.'],
        ['Главная', '?p=overview', 'Состояние сервера на одном экране: процессор, оперативная память, диск, сеть, видеокарты, графики за час, сутки и неделю, сертификаты, которым скоро истекать.'],
        ['Быстрый поиск', '', 'Ctrl+K: разделы, настройки, домены и статьи справки по первым буквам.'],
        ['Сайты', null, null],
        ['Сайты', '?p=domains', 'Витрина: плитка со снимком на каждый сайт из действующей конфигурации nginx, включая созданные в FASTPANEL. У каждого сайта своя страница: настройки, версия PHP, доступность, посещения.'],
        ['SSL', '?p=ssl', 'Выпуск и автопродление сертификатов Let\'s Encrypt, общие и wildcard-сертификаты через TXT-запись в DNS, продление одного сертификата сразу для всех его сайтов.'],
        ['Новый сайт', '?p=newsite', 'Сайт на PHP с отдельным пользователем и пулом PHP-FPM, статический сайт или прокси на приложение.'],
        ['Приложения', '?p=apps', 'Установка WordPress одной кнопкой: сайт, база данных и файлы.'],
        ['Git', '?p=git', 'Выкладка сайта из GitHub, GitLab и других Git-серверов кнопкой или автоматически при отправке изменений. Свой ключ на каждый сайт, откат к прежней версии.'],
        ['Редактор настроек', '?p=domains', 'Правка файлов nginx и Apache с проверкой перед применением. При ошибке прежний файл возвращается сам.'],
        ['Аналитика', '?p=analytics', 'Посещаемость по журналам nginx: запросы, посетители, трафик, ошибки, популярные страницы, источники, доля ботов. Без счётчиков на сайте.'],
        ['Доступность', '?p=checks', 'Проверка каждого сайта раз в 5 минут: код ответа, время ответа, доля времени в работе.'],
        ['DNS', '?p=dns', 'Проверка записей доменов: адрес, MX, SPF, DMARC.'],
        ['FTP', '?p=ftp', 'Аккаунты ProFTPD, привязанные к каталогу одного сайта.'],
        ['Данные', null, null],
        ['Базы данных', '?p=databases', 'Создание баз и пользователей MySQL и MariaDB, дампы, скачивание, восстановление из дампа.'],
        ['Резервные копии', '?p=backups', 'Ежедневные копии файлов сайтов и баз по расписанию, хранение на сервере, выгрузка на Яндекс Диск, Nextcloud и другие хранилища WebDAV.'],
        ['Почта', '?p=mail', 'Разбор почтовой очереди простыми словами, очистка замороженных писем, автоочистка, список ящиков.'],
        ['Сервер', null, null],
        ['Службы', '?p=services', 'Состояние, перезапуск и перечитывание конфигурации nginx, Apache, PHP, базы данных, почты; перезагрузка сервера.'],
        ['Процессы', '?p=processes', 'Что нагружает процессор и память, видеокарты NVIDIA: загрузка, видеопамять, температура.'],
        ['Планировщик', '?p=cron', 'Задания cron: добавление и удаление, просмотр остальных заданий сервера.'],
        ['Docker', '?p=docker', 'Контейнеры: состояние, запуск, остановка, перезапуск, журнал.'],
        ['Безопасность', null, null],
        ['Проверка защиты', '?p=security', 'Оценка защиты сервера и список действий: SSH, обновления, открытые порты, права на файлы.'],
        ['Уязвимости', '?p=security&amp;t=vuln', 'Сверка версий nginx, Apache и PHP с исправлениями известных уязвимостей, установка обновлений безопасности, автообновление.'],
        ['Файрвол', '?p=security&amp;t=fw', 'Включение файрвола со страховкой: если доступ к серверу пропал, прежние правила вернутся через 3 минуты. Открытие и закрытие портов.'],
        ['Блокировки', '?p=security&amp;t=bans', 'Защита от подбора паролей (fail2ban): кто заблокирован, разблокировка.'],
        ['Проверка файлов', '?p=scan', 'Поиск вредоносного кода в файлах сайтов, карантин, возврат из карантина.'],
        ['Настройки и связь', null, null],
        ['Оповещения', '?p=alerts', 'Сообщения в Telegram: истекающие сертификаты, место на диске, память, перегрузка, упавшие службы и сайты, всплески ошибок и трафика, новые письма.'],
        ['Пользователи', '?p=users', 'Несколько пользователей с ролями: администратор, менеджер, наблюдатель. Двухфакторный вход для каждого.'],
        ['Панель', '?p=settings', 'Свой домен для панели с HTTPS, двухфакторный вход, журнал действий, обновление одной кнопкой, лицензия.'],
        ['Обращения', '?p=feedback', 'Сообщения разработчику об ошибках и идеи: кнопки с жучком и лампочкой внизу меню. Ответ приходит в панель.'],
    ];
    foreach ($ref as $r) {
        echo $r[1] === null ? '<tr class="ref-group"><th colspan="2">' . e($r[0]) . '</th></tr>'
            : '<tr><td>' . ($r[1] !== '' && can(PAGE_ROLE[(string) preg_replace('/^\?p=([a-z]+).*$/', '$1', $r[1])] ?? 'viewer') ? '<a href="' . $r[1] . '"><b>' . e($r[0]) . '</b></a>' : '<b>' . e($r[0]) . '</b>') . '</td><td>' . $r[2] . '</td></tr>';
    }
?>
</tbody></table></section>

<section class="panel help" id="license"><h2>Лицензия</h2>
<ul>
  <li><b>Бесплатно, без запроса:</b> ставить панель на свои серверы и управлять своими сайтами, в том числе сайтами своей фирмы. Читать код и проверять его безопасность.</li>
  <li><b>Только с лицензией автора:</b> оказывать на базе панели услуги другим (хостинг, администрирование), продавать её и встраивать в свои продукты, изменять код, копировать и распространять панель.</li>
  <li>Лицензия выдаётся ключом через <a href="https://dewiar.pro" target="_blank" rel="noopener">dewiar.pro</a>. Ключ вводится в «Настройках», блок «Лицензия».</li>
  <li><b>Ключ ничего не блокирует.</b> Без ключа, после его отзыва или если dewiar.pro недоступен, сайты и управление ими работают как обычно. Лицензия открывает функции, которые автор оставил для её владельцев; сейчас это ИИ-помощник и оповещения в Telegram.</li>
  <li><b>Лицензию панель получает сама</b> при первом запуске, чтобы ИИ-помощник и оповещения работали сразу. Автор может приостановить или заблокировать лицензию.</li>
  <li><b>Что панель сообщает автору</b> раз в сутки: версию панели, систему и версию PHP, часовой пояс, число сайтов, включены ли ИИ-помощник и оповещения, случайный номер установки. Имена сайтов, адреса и содержимое сервера не передаются.</li>
  <li><b>Если сервер не видит dewiar.pro</b> (закрытая сеть, блокировка): панель сама повторяет запрос через прокси из раздела «ИИ-помощник» → «Подключение». Если прокси не задан, поле для него появится в блоке «Лицензия»; этот же прокси получит ИИ-помощник. Пока связи нет, ИИ-помощник и оповещения работают. Через тот же прокси панель отправляет оповещения в Telegram, если он недоступен напрямую.</li>
  <li><b>Отказаться</b> можно в «Настройках»: «Отказаться от лицензии». После этого панель к dewiar.pro не обращается, ИИ-помощник и оповещения выключаются, остальное работает.</li>
</ul></section>

<section class="panel help" id="update"><h2>Обновление панели</h2>
<p>Улучшения выходят новыми версиями. Панель проверяет их сама и сообщает на главной странице, когда версия появилась.</p>
<ul>
  <li><b>В панели:</b> раздел «Настройки», блок «Обновление панели». Если вышла новая версия, там появляется кнопка «Обновить панель до …». Страница сама перезагрузится, когда обновление закончится. Терминал не нужен.</li>
  <li>Кнопка «Проверить наличие обновлений» спрашивает номер последней версии прямо сейчас. Сразу после выхода версии ответ может запаздывать на несколько минут.</li>
  <li><b>В терминале сервера:</b> <span class="mono">dewiar-panel update</span></li>
  <li>Обновление занимает около минуты. Сайты, логин, пароль и все настройки сохраняются.</li>
  <li>Номер установленной версии показан внизу слева под именем пользователя.</li>
</ul></section>

<section class="panel help" id="components"><h2>Компоненты сервера</h2>
<p>«Сервер» → «Компоненты». Разделы панели опираются на обычные программы системы. Здесь видно, какие из них стоят, а недостающие ставятся кнопкой, без терминала.</p>
<ul>
  <li>Установщик панели сам ставит необходимое: nginx, PHP для самой панели, curl, tar, cron, openssl, zip и unzip, dig, acme.sh. Поэтому панель можно ставить и на чистый сервер.</li>
  <li><b>PHP для сайтов</b> и <b>MariaDB</b> на чистом сервере ставятся кнопками из блока «Первые шаги» на главной или здесь.</li>
  <li>Крупные и нужные не всем программы (Git, FTP-сервер, Docker, чтение PDF, браузер для снимков, Adminer) ставятся по желанию.</li>
  <li>Файрвол, защита от подбора паролей и автообновления включаются в разделе «Безопасность»: им нужна не только установка, но и настройка.</li>
  <li>Почтовый сервер панель не ставит: ему нужны настройка домена и подписи писем. Раздел «Почта» показывает уже работающий сервер.</li>
  <li>Всё ставится из хранилища пакетов системы (кроме acme.sh, Adminer и браузера Chrome в Ubuntu: они скачиваются с GitHub и dl.google.com). Автоматическая установка работает на Debian и Ubuntu.</li>
</ul></section>

<section class="panel help" id="speed"><h2>Если панель открывается медленно</h2>
<ul>
  <li>В «Настройках» есть блок <b>«Скорость панели»</b>. Туда попадает каждая страница, которая открывалась дольше 3 секунд, с разбивкой: на что ушло время.</li>
  <li>«Связь с dewiar.pro» и «запрос к GitHub» означают, что сервер долго ждал ответа из сети. Страницы от этого не зависят: если центр не ответил, панель 15 минут к нему не обращается.</li>
  <li>«Проверка обновлений системы» и «проверка защиты сервера» считаются долго сами по себе, поэтому их результат хранится 10 минут.</li>
  <li>«Ожидание другого запроса» означает, что страница ждала, пока закончится предыдущее действие этого же пользователя.</li>
  <li>Этот список сам попадает в диагностику, когда вы сообщаете об ошибке кнопкой с жучком.</li>
</ul></section>

<section class="panel help" id="access"><h2>Доступ по домену, HTTPS и двухфакторный вход</h2>
<p>Настраивается в разделе «Настройки».</p>
<h3>Свой адрес с HTTPS</h3>
<ol>
  <li>У регистратора домена создайте A-запись, например <span class="mono">panel.example.com</span>, на внешний адрес сервера. Нужна именно A-запись, а не NS.</li>
  <li>Подождите 5–30 минут и введите это имя в «Настройках». Панель сама получит сертификат и включит HTTPS.</li>
  <li>После этого панель открывается как <span class="mono">https://panel.example.com</span>, без номера порта. Сертификат продлевается сам.</li>
</ol>
<ul>
  <li>Прежний адрес с номером порта продолжает работать внутри вашей сети.</li>
  <li>Если сервер стоит за роутером, пробросьте на него порты 80 и 443.</li>
  <li>Никакой привязки к IP-адресу и активации у панели нет: при смене адреса достаточно поправить A-запись.</li>
</ul>
<h3>Двухфакторный вход</h3>
<ul>
  <li>При входе, кроме пароля, нужен шестизначный код из приложения на телефоне: Google Authenticator, Яндекс Ключ, Aegis и подобные.</li>
  <li><b>Включите его обязательно, если панель доступна из интернета.</b></li>
  <li>Если телефон потерян, выключите двухфакторный вход из терминала сервера: <span class="mono">dewiar-panel 2fa-off</span></li>
</ul>
<h3>Журнал действий</h3>
<p>В «Настройках» видно, кто, когда и с какого адреса входил в панель и что в ней делал.</p></section>

<section class="panel help" id="analytics"><h2>Аналитика</h2>
<ul>
  <li>Панель читает журналы посещений nginx и показывает запросы, посетителей, трафик и ошибки по каждому сайту за сутки или неделю.</li>
  <li><b>Посетители</b> считаются по уникальным адресам. Несколько человек за одним роутером видны как один посетитель.</li>
  <li><b>Боты</b> — поисковые роботы, сканеры и программы. Высокая доля ботов на небольшом сайте — обычное дело.</li>
  <li><b>Ошибки 5xx</b> означают сбой на стороне сайта. <b>404</b> — запросы несуществующих страниц, часто это сканеры, ищущие уязвимости.</li>
  <li>Данные берутся из последних 24 МБ журнала каждого сайта. На очень посещаемых сайтах неделя может быть показана не полностью.</li>
  <li>Счётчики на сайты ставить не нужно, сторонним сервисам ничего не передаётся.</li>
</ul></section>

<section class="panel help" id="ai"><h2>ИИ-помощник</h2>
<p>Помощник отвечает на вопросы о сервере и выполняет поручения, написанные обычными словами: «почему сайт отдаёт 502», «что занимает место», «проверь защиту».</p>
<h3>Подключение</h3>
<ul>
  <li>Откройте «ИИ-помощник» → «Подключение» и вставьте ключ API. Поставщика панель определяет по виду ключа: Anthropic, OpenAI, Google, DeepSeek, Groq, xAI, OpenRouter. Mistral выбирается в списке вручную.</li>
  <li>Список моделей загружается сам, модель можно сменить в любой момент.</li>
  <li><b>Своя модель в локальной сети:</b> «Поставщик» → «Свой сервер», адрес вида <span class="mono">http://192.168.1.50:8000/v1</span>. Подходит любой сервер с интерфейсом OpenAI: vLLM, Ollama, LM Studio. Данные при этом не покидают вашу сеть.</li>
  <li><b>Прокси:</b> если поставщик недоступен с адреса сервера, укажите прокси HTTP или SOCKS5.</li>
</ul>
<h3>Доступ к серверу</h3>
<ul>
  <li>Сразу после подключения помощник только советует. Чтобы он сам смотрел сервер, включите «Доступ к серверу» и подтвердите это своим паролем от панели.</li>
  <li>Команды, которые только читают состояние, выполняются сразу. Всё, что меняет сервер, обращается в интернет или читает файлы с паролями, ждёт кнопки «Выполнить». Команду видно целиком до запуска.</li>
  <li>Опасные команды отмечены красным. Решение всегда за вами.</li>
  <li>Команды выполняются от имени root. Включайте доступ, только если панель закрыта от посторонних: вход по HTTPS и двухфакторный вход.</li>
  <li>Все выполненные команды записываются в журнал действий и в файл <span class="mono">/var/log/dewiar-panel-ai.log</span>.</li>
</ul>
<h3>Файлы и снимки экрана</h3>
<ul>
  <li>К сообщению можно прикрепить до 8 файлов: кнопкой со скрепкой, перетаскиванием в окно диалога или вставкой из буфера обмена (Ctrl+V), например снимок экрана с ошибкой.</li>
  <li><b>Изображения</b> (JPEG, PNG, WebP, GIF) передаются модели как есть; большие уменьшаются до 1600 точек. Модель должна уметь читать изображения.</li>
  <li><b>PDF, Word (.docx) и текстовые файлы</b> (журналы, конфигурации, CSV, код): панель извлекает из них текст и передаёт модели, до 60 000 знаков на файл. Для PDF на сервере нужна программа pdftotext (пакет poppler-utils).</li>
  <li>Сканы без текстового слоя прикрепляйте как изображения. Старый формат .doc сохраните как .docx.</li>
  <li>Содержимое прикреплённых файлов уходит поставщику ИИ целиком, без вырезания паролей: не прикрепляйте файлы с секретами.</li>
</ul>
<h3>Что уходит поставщику</h3>
<p>Ваши вопросы, прикреплённые файлы и вывод выполненных команд. Пароли, токены, ключи и почтовые адреса заменяются на «[скрыто]». Ключ API хранится в файле, доступном только root.</p></section>

<section class="panel help" id="widget"><h2>ИИ-виджет для сайтов</h2>
<p>Кнопка в углу вашего сайта: посетитель задаёт вопрос, ИИ отвечает по страницам этого сайта. Раздел «ИИ-помощник» → «ИИ-виджет для сайтов».</p>
<h3>Как включить</h3>
<ol>
  <li>Подключите ИИ в «ИИ-помощник» → «Подключение». Виджет отвечает той же моделью: по ключу поставщика или своей, например vLLM в локальной сети.</li>
  <li>Выберите сайт и нажмите «Включить виджет». Панель просканирует страницы сайта и построит по ним поиск. Обычно это несколько минут.</li>
  <li>Откройте пробную страницу и задайте несколько вопросов. Посетители её не видят.</li>
  <li>Вставьте строку кода из раздела перед <span class="mono">&lt;/body&gt;</span> на страницы сайта. Пока строки нет, виджета на сайте нет.</li>
</ol>
<h3>Как он отвечает</h3>
<ul>
  <li>По вопросу панель находит подходящие фрагменты страниц и передаёт модели только их. Модели запрещено выдумывать: если ответа на сайте нет, она так и говорит и называет контакт, который вы указали.</li>
  <li>Под ответом виджет показывает ссылки на страницы, откуда взят ответ.</li>
  <li>Чего нет на страницах (цены, сроки, условия), впишите в «Свои материалы». После сохранения сайт сканируется заново.</li>
  <li>Индекс обновляется сам раз в неделю, кнопка «Пересканировать сайт» делает это сразу. Сканируется до 150 страниц, предел можно поднять до 500.</li>
  <li>Если сайт рисует страницы скриптами в браузере, сканер увидит мало текста: в этом случае опирайтесь на «Свои материалы».</li>
  <li>ИИ может ошибаться. Виджет предупреждает об этом посетителя, а в разделе видно, о чём спрашивали и что он ответил.</li>
</ul>
<h3>Лимиты</h3>
<ul>
  <li>Предел вопросов в сутки на сайт задаёте вы (по умолчанию 300): он защищает платный ключ и видеокарту от перерасхода.</li>
  <li>Один посетитель: не больше 10 вопросов за 10 минут и 40 за сутки, вопрос до 500 знаков.</li>
  <li>Вопросы принимаются только со страниц самого сайта.</li>
</ul>
<h3>Что меняется на сервере</h3>
<ul>
  <li>Пока виджет не включён ни для одного сайта, на сервере не меняется ничего.</li>
  <li>При первом включении появляется отдельная служба <span class="mono">dewiar-widget</span> от пользователя без прав. У неё нет доступа к панели, к серверу и к файлам сайтов; с ИИ-помощником панели она не связана. Ей передаётся копия ключа ИИ: без него она не может спрашивать модель.</li>
  <li>В настройки сайта добавляется одна строка <span class="mono">include</span> с адресом <span class="mono">/dewiar-ai/</span>. Прежний файл сохраняется; если nginx не принимает изменение, оно отменяется.</li>
  <li>«Выключить виджет» убирает эту строку. Когда виджет выключен на всех сайтах, служба останавливается.</li>
  <li>В сами страницы сайта панель ничего не вставляет: код ставите вы.</li>
</ul>
<h3>Что сохраняется</h3>
<p>Текст вопросов и начало ответов, чтобы вы видели, о чём спрашивают. Адреса посетителей не сохраняются. Вопрос посетителя и найденные фрагменты страниц уходят выбранному поставщику ИИ; со своей моделью в локальной сети наружу не уходит ничего.</p></section>

<section class="panel help" id="alerts"><h2>Оповещения в Telegram</h2>
<ol>
  <li>В Telegram откройте <b>@BotFather</b>, отправьте <span class="mono">/newbot</span>, придумайте имя. В ответ придёт токен.</li>
  <li>Откройте своего нового бота и нажмите «Запустить».</li>
  <li>В панели откройте «Настройки» → «Оповещения», вставьте токен и нажмите «Подключить». Панель сама найдёт ваш чат, включит оповещения и пришлёт проверочное сообщение.</li>
</ol>
<ul>
  <li>Если бота ещё не запускали, панель подскажет это сделать и покажет кнопку «Готово, я нажал „Запустить“».</li>
  <li>Проверки идут каждые 5 минут. О каждой проблеме приходит одно сообщение, повтор — только если она не устранена через несколько часов.</li>
  <li>Когда проблема исчезает (служба поднялась, место освободилось), приходит сообщение «Больше не актуально».</li>
  <li>«Упала служба» сообщает о службах, которые работали и остановились. Службы, которые не запускались с момента подключения оповещений, поломкой не считаются.</li>
  <li>Чтобы получать оповещения в группу, добавьте бота в группу, напишите там любое сообщение и подключите бота заново («Сменить бота или отключить Telegram»).</li>
  <li>Токен хранится только на вашем сервере и в панели после сохранения не показывается.</li>
</ul></section>

<section class="panel help" id="feedback"><h2>Ошибки и идеи: связь с разработчиком</h2>
<p>Внизу меню на каждой странице есть две кнопки: жучок — сообщить об ошибке, лампочка — предложить идею.</p>
<ul>
  <li>Опишите, что произошло. К сообщению об ошибке администратор может приложить диагностику: версии программ, состояние служб, список сайтов, журнал панели.</li>
  <li>Пароли, токены, ключи и почтовые адреса вырезаются автоматически. Файлы сайтов, базы данных и письма не отправляются никогда.</li>
  <li>Перед отправкой панель показывает всё, что уйдёт с сервера. Можно отказаться или вместо отправки скачать пакет файлом.</li>
  <li>Имена сайтов можно скрыть: снимите галочку «Включить настоящие имена сайтов», и они заменятся на site1, site2.</li>
  <li>Ответ разработчика приходит в панель: в меню появляется метка «Сообщение разработчика», переписка лежит в «Настройки» → «Обращения».</li>
  <li>Разработчик может написать и первым, например предупредить о важном обновлении. Такое письмо появляется там же, видит его только администратор, на него можно ответить. Панель проверяет почту, пока открыта в браузере, примерно раз в 10 минут.</li>
  <li>Когда вы открываете переписку, разработчик видит отметку «прочитано». Письма приходят только серверу с лицензией: панель называет центру свой номер установки и ключ.</li>
</ul></section>

<section class="panel help" id="overview"><h2>Обзор и графики</h2>
<ul>
  <li><b>Видеокарты</b> NVIDIA показываются автоматически, если на сервере есть <span class="mono">nvidia-smi</span>: загрузка, видеопамять, температура, потребление. Раздел «Процессы» показывает, какие программы нагружают сервер.</li>
  <li><b>Кольца</b> показывают, какая часть процессора, оперативной памяти и диска занята сейчас. Состояние подписано словами: «В норме» до 75%, «Высоко» до 90%, «Критично» выше.</li>
  <li><b>Графики</b> строятся по замерам раз в минуту, история хранится 7 дней. Период переключается кнопками «1 час», «24 часа», «7 дней». Наведите курсор на график, чтобы увидеть значение в конкретный момент.</li>
  <li><b>Средняя нагрузка</b> сравнивается с числом ядер. Если она долго выше числа ядер, серверу не хватает мощности.</li>
  <li><b>Сертификаты</b>: полоса показывает, сколько доменов в каждом состоянии. В списке ниже только те, которым осталось меньше 30 дней.</li>
</ul></section>

<section class="panel help" id="ssl"><h2>SSL-сертификаты</h2>
<p>Вкладка «SSL» в разделе «Сайты». Вверху общие сертификаты, которые работают сразу на нескольких сайтах, ниже сертификаты отдельных сайтов. Первыми идут те, у которых срок истекает раньше.</p>
<h3>Что означают метки</h3>
<ul>
  <li><span class="badge ok">Действует</span> до конца срока 30 дней и больше, делать ничего не нужно.</li>
  <li><span class="badge warn">Осталось N дн.</span> меньше 30 дней. Если домен уже продлевался через панель обычным способом, он обновится сам.</li>
  <li><span class="badge bad">Истекает / Истёк</span> осталось 7 дней или меньше. Продлите вручную.</li>
  <li><span class="badge none">SSL не настроен</span> сайт работает только по HTTP.</li>
</ul>
<h3>Кнопки</h3>
<ul>
  <li><b>Выпустить / продлить SSL</b> запрашивает бесплатный сертификат Let's Encrypt на 90 дней и ставит его на место текущего.</li>
  <li><b>Перевыпустить</b> запрашивает новый сертификат в любом случае. Лимит Let's Encrypt: не больше 5 одинаковых сертификатов в неделю.</li>
  <li><b>Включить SSL</b> есть у сайтов, созданных в панели: выпускает сертификат и включает HTTPS с перенаправлением.</li>
</ul>
<h3>Если сертификат не выдаётся</h3>
<p>Перед выпуском панель показывает в журнале, куда ведёт домен: записи <b>A</b> (IPv4) и <b>AAAA</b> (IPv6). Let's Encrypt в первую очередь проверяет домен по IPv6. Если запись AAAA ведёт на другой адрес, проверка попадает не на этот сервер и сертификат не выдаётся: панель скажет об этом прямо. Удалите запись AAAA у регистратора или укажите в ней адрес этого сервера.</p>
<p>Если у сервера есть свой адрес IPv6, сайты, созданные в панели, и сама панель по домену принимают подключения и по IPv4, и по IPv6.</p>
<h3>Автопродление</h3>
<p>Обычный сертификат достаточно один раз продлить кнопкой. После этого сервер сам обновляет его примерно за 30 дней до конца срока. Wildcard-сертификаты сами не продлеваются, см. следующий раздел.</p>
<h3>Как вернуть прежний сертификат</h3>
<p>Перед первой заменой панель сохраняет исходные файлы рядом, с окончанием <span class="mono">.before-dewiar</span>. Скопируйте их обратно под прежним именем и нажмите «Перечитать конфиг» у nginx.</p></section>

<section class="panel help" id="sitepage"><h2>Сайты: витрина, страница сайта и снимки</h2>
<ul>
  <li>Вкладка «Сайты» показывает все сайты из настроек nginx плитками, включая созданные ещё в FastPanel. Точка у имени: зелёная — сайт отвечает, красная — нет. Метка сертификата появляется, только когда ему нужно внимание; сами сертификаты на соседней вкладке «SSL».</li>
  <li>Нажмите на плитку: откроется страница, где всё о сайте собрано в одном месте.</li>
  <li>Вверху: адрес, состояние сертификата, дополнительные имена, обработчик (версия PHP или прокси), каталог с файлами и файлы настроек nginx.</li>
  <li>Кнопки ведут к настройкам сайта и версии PHP, продлению сертификата, развёртыванию из Git.</li>
  <li>«Доступность» показывает последнюю проверку и время ответа, «Посещения за сутки» — запросы, посетителей, трафик и ошибки.</li>
  <li><b>Снимок сайта</b> делает сам сервер, а не браузер на вашем компьютере. Для этого на сервере нужна своя программа-браузер, которая работает без окна. Ставится один раз кнопкой «Установить браузер для снимков» на вкладке «Сайты»: в Debian это Chromium, в Ubuntu — Google Chrome.</li>
  <li>Браузер запускается только на время снимка, от пользователя без прав. Сайт он открывает прямо на сервере, минуя внешний адрес, поэтому снимки получаются и в закрытой сети.</li>
  <li>Снимки обновляются раз в сутки, кнопка «Обновить снимок» на странице сайта делает это сразу. Пока снимка нет, показывается плитка с первой буквой домена.</li>
</ul></section>

<section class="panel help" id="shared"><h2>Общий сертификат на несколько сайтов</h2>
<p>Один сертификат может работать сразу на многих сайтах, например <span class="mono">*.example.com</span> на всех поддоменах. Панель находит такие сертификаты сама и показывает их вверху вкладки «SSL», в блоке «Общие сертификаты».</p>
<ul>
  <li><b>Продлевается один раз для всех.</b> Кнопка «Продлить: получить TXT-записи» в блоке «Общие сертификаты». После выпуска новый срок получают все сайты группы.</li>
  <li>В карточках сайтов группы кнопок сертификата нет: обычный выпуск записал бы в общий файл сертификат на одно имя и сломал HTTPS на остальных сайтах. Панель это блокирует.</li>
  <li>На главной и в оповещениях общий сертификат считается один раз, а не по числу сайтов.</li>
  <li><b>Продление через TXT-записи ручное:</b> каждые 60–90 дней нужно повторять оба шага, как описано ниже.</li>
</ul>
<h3>Можно ли без ручных записей</h3>
<ul>
  <li><b>Отдельный сертификат каждому сайту.</b> Он проверяется через сам сайт, без DNS, и продлевается сам. Для этого у сайта в настройках nginx должен быть указан свой файл сертификата, а не общий.</li>
  <li><b>DNS с доступом по ключу.</b> Если перенести DNS домена к поставщику с программным доступом (например, Cloudflare), сертификат с маской можно продлевать автоматически. В панели этого пока нет.</li>
</ul></section>

<section class="panel help" id="wildcard"><h2>Wildcard-сертификаты</h2>
<p>Сертификат для маски вида <span class="mono">*.domain.com</span> покрывает все поддомены. Let's Encrypt выдаёт его только после проверки через TXT-записи в DNS. Если у сайта в nginx есть имя с маской, в карточке вместо обычной кнопки появляется «Wildcard SSL».</p>
<ol>
  <li>Нажмите <b>«Wildcard SSL: получить TXT-записи»</b>. В карточке появятся имя и значение записей.</li>
  <li>Откройте настройки домена у регистратора и добавьте TXT-записи. Обычно их две с одинаковым именем <span class="mono">_acme-challenge</span> и разными значениями, нужны обе.</li>
  <li>Подождите 5–30 минут, пока записи разойдутся по DNS.</li>
  <li>Нажмите <b>«Записи добавлены — выпустить»</b>. Панель сначала сама проверит, что записи видны, и только потом обратится в Let's Encrypt.</li>
</ol>
<ul>
  <li>Если записи ещё не видны, панель скажет, каких не хватает. Лимиты Let's Encrypt при этом не расходуются.</li>
  <li>После выпуска TXT-записи можно удалить.</li>
  <li><b>Такой сертификат не продлевается сам.</b> Каждые 90 дней оба шага нужно повторять, значения записей каждый раз новые. Панель покажет предупреждение за 30 дней.</li>
</ul></section>

<section class="panel help" id="newsite"><h2>Новый сайт</h2>
<p>Кнопка «Новый сайт» на вкладке «Сайты». Панель создаёт каталог, отдельного пользователя и настройки nginx.</p>
<ul>
  <li><b>PHP-сайт</b> получает собственный пул PHP-FPM выбранной версии. Сайты изолированы друг от друга.</li>
  <li><b>Статический сайт</b> отдаёт готовые файлы.</li>
  <li><b>Прокси</b> передаёт запросы приложению, которое слушает указанный адрес.</li>
  <li>Файлы загружайте в <span class="mono">/var/www/dewiar/домен/public</span>.</li>
  <li>Версия PHP у таких сайтов меняется на странице «Настройки» одной кнопкой. У сайтов из FastPanel она меняется в конфигурации.</li>
  <li>При включении SSL и смене типа панель переписывает конфигурацию созданного ею сайта. Ручные правки в этом файле при этом теряются.</li>
  <li>«Удалить сайт» отключает сайт и убирает его из nginx. Файлы остаются на сервере.</li>
</ul></section>

<section class="panel help" id="editor"><h2>Редактор настроек</h2>
<p>На странице сайта показаны его файлы конфигурации nginx и Apache. Их можно менять прямо в панели.</p>
<ul>
  <li>При нажатии «Сохранить и применить» панель записывает файл и проверяет настройки веб-сервера.</li>
  <li>Если проверка не прошла, прежний файл возвращается автоматически, сайты продолжают работать. Текст ошибки показывается на странице.</li>
  <li>Каждая прежняя версия файла сохраняется в <span class="mono">/var/backups/dewiar-panel/configs</span>.</li>
</ul></section>

<section class="panel help" id="files"><h2>Файлы сайта</h2>
<p>Кнопка «Файлы» на странице сайта. Это файловый менеджер: всё, что обычно делают по FTP, прямо в панели.</p>
<ul>
  <li><b>Открыть</b>: нажатие на папку открывает её, на текстовый файл (до 1,5 МБ) — редактор, на остальные файлы — скачивание.</li>
  <li><b>Загрузить</b>: кнопка «Загрузить файлы» или перетащите файлы в окно. Один файл до 30 МБ; большие файлы загружайте по FTP.</li>
  <li><b>В строке файла</b>: скачать, переименовать, сменить права, удалить; у архивов — распаковать (.zip, .tar.gz, .tgz, .tar) в ту же папку.</li>
  <li><b>Отметьте несколько строк</b>, чтобы удалить их или собрать в архив.</li>
  <li><b>Права</b> задаются тремя цифрами: обычно 644 для файлов и 755 для папок.</li>
  <li>Удаление необратимо: корзины нет. Перед большими изменениями сделайте резервную копию.</li>
</ul>
<h3>Чьими правами это делается</h3>
<p>Все действия выполняются от системного пользователя сайта, а не от администратора сервера: так же, как если бы владелец зашёл по FTP. Выйти за пределы папки сайта нельзя. Если папка не открывается или в неё нельзя писать, значит у пользователя сайта нет на неё прав; панель их не обходит.</p>
<p>Если сайт отдаёт подпапку вроде <span class="mono">public</span>, менеджер открывает папку сайта целиком: код и настройки лежат уровнем выше.</p></section>

<section class="panel help" id="db"><h2>Базы данных</h2>
<h3>Таблицы и данные</h3>
<ul>
  <li>Блок «Таблицы и данные» открывает Adminer: просмотр и правка таблиц, запросы SQL, импорт и экспорт. Это аналог phpMyAdmin.</li>
  <li>Включает его администратор кнопкой «Включить работу с таблицами»: панель скачивает последнюю версию с GitHub, сборку только для MySQL и MariaDB.</li>
  <li>Имя и пароль пользователя базы вводятся в самом Adminer. Панель их не знает и не хранит.</li>
  <li>Adminer работает отдельной службой от пользователя без прав и открывается только после входа в панель. Адреса, по которому его можно найти снаружи, нет.</li>
  <li>Панель раз в сутки проверяет, не вышла ли новая версия, и напоминает обновить: в Adminer регулярно закрывают уязвимости.</li>
  <li>Файл для импорта через Adminer — до 32 МБ. Большие дампы восстанавливайте кнопкой «Восстановить» ниже.</li>
</ul>
<h3>Дампы</h3>
<ul>
  <li><b>Сделать дамп</b> создаёт полную копию базы. Сайт при этом продолжает работать.</li>
  <li>Дампы хранятся на сервере в <span class="mono">/var/backups/dewiar-panel</span>. Скачивайте важные копии к себе.</li>
  <li>Старые дампы панель сама не удаляет. Следите за местом на диске.</li>
</ul>
<h3>Как восстановить базу из дампа</h3>
<p>Нажмите «Восстановить» напротив дампа. Содержимое базы заменяется данными из файла. Перед этим панель сама сохраняет текущее состояние базы отдельным дампом, так что действие можно отменить.</p></section>

<section class="panel help" id="backups"><h2>Резервные копии</h2>
<ul>
  <li>Включите расписание, выберите час запуска и срок хранения. Копия создаётся раз в сутки: архив файлов каждого сайта и дамп каждой базы.</li>
  <li>«Создать копию сейчас» запускает создание в фоне. Для больших сайтов это занимает несколько минут, обновите страницу позже.</li>
  <li>Копии хранятся на этом же сервере в <span class="mono">/var/backups/dewiar-panel/auto</span>. <b>Если откажет диск, пропадут и они.</b> Важные копии скачивайте к себе.</li>
  <li>Базу можно восстановить кнопкой. Файлы сайта восстанавливаются вручную: скачайте архив и распакуйте его в каталог сайта.</li>
  <li>Копии старше срока хранения удаляются автоматически. Если на диске меньше 5% места, новая копия не создаётся.</li>
</ul></section>

<section class="panel help" id="cron"><h2>Планировщик</h2>
<ul>
  <li>Задание состоит из расписания, пользователя и команды. Расписание записывается пятью полями cron: минута, час, день месяца, месяц, день недели.</li>
  <li>Примеры: <span class="mono">*/5 * * * *</span> каждые 5 минут, <span class="mono">0 3 * * *</span> каждый день в 03:00, <span class="mono">0 9 * * 1</span> по понедельникам в 09:00.</li>
  <li>Запускайте задания сайта от имени владельца его файлов, а не от root.</li>
  <li>Задания, созданные не в панели (в том числе оставшиеся от FastPanel), показаны списком только для просмотра.</li>
</ul></section>

<section class="panel help" id="ftp"><h2>FTP</h2>
<ul>
  <li>Аккаунт привязывается к одному сайту и видит только его каталог.</li>
  <li>Поддерживается сервер ProFTPD. Аккаунты, созданные раньше в FastPanel, продолжают работать, но в этом списке не показываются.</li>
  <li>Файлы, загруженные по FTP, получают того же владельца, что и остальные файлы сайта.</li>
  <li>FTP передаёт пароль открытым текстом. Если ваш клиент умеет, включайте в нём шифрование (FTPS).</li>
</ul></section>

<section class="panel help" id="mail"><h2>Почта</h2>
<ul>
  <li>Страница показывает почтовый сервер, очередь писем и список ящиков.</li>
  <li><b>Очередь</b> — письма, которые сервер ещё не смог отправить. Несколько писем в очереди — норма. Сотни писем означают проблему с доставкой или рассылку спама со взломанного сайта.</li>
  <li>Панель сама разбирает очередь: показывает, кому и от кого письма, и пишет простыми словами, что это и что делать.</li>
  <li>«Удалить замороженные» убирает письма, которые сервер не смог доставить. «Автоочистка» делает это сама каждый день.</li>
  <li>В «Оповещениях» можно включить сообщения в Telegram о новых письмах в выбранных ящиках: приходят отправитель и тема.</li>
  <li>Создание и удаление ящиков из панели пока недоступно. Существующие ящики работают как раньше.</li>
</ul></section>

<section class="panel help" id="dnshelp"><h2>DNS</h2>
<ul>
  <li>Страница показывает, как ваши домены видны из интернета: адрес, серверы имён, почтовые записи.</li>
  <li>Метка «Другой адрес» означает, что домен указывает не туда же, куда большинство ваших доменов. Сертификат для такого домена не выпустится.</li>
  <li>SPF и DMARC нужны, чтобы письма с домена не попадали в спам. «Нет» означает, что запись стоит добавить у регистратора.</li>
  <li>Сами записи меняются у регистратора домена. Панель их только проверяет. Данные обновляются раз в 15 минут или кнопкой.</li>
</ul></section>

<section class="panel help" id="services"><h2>Службы и сервер</h2>
<ul>
  <li><b>Перечитать конфиг</b> применяет изменённые настройки без остановки.</li>
  <li><b>Перезапустить</b> останавливает и запускает службу заново. Сайты недоступны несколько секунд.</li>
  <li><b>Перезагрузить сервер</b> перезагружает всю машину на 1–3 минуты.</li>
</ul>
<p>Перед действиями с nginx и Apache панель проверяет их настройки. Если в них ошибка, действие отменяется.</p></section>

<section class="panel help" id="apps"><h2>Приложения</h2>
<p>Установка готового приложения на новый сайт одной кнопкой. Сейчас доступен WordPress.</p>
<ol>
  <li>Заранее направьте домен на сервер: A-запись у регистратора.</li>
  <li>Введите домен нового сайта, выберите версию PHP и язык, нажмите «Установить WordPress».</li>
  <li>Панель создаст сайт, базу данных и пользователя базы, загрузит WordPress и свяжет их.</li>
  <li>Откройте сайт в браузере и завершите установку: название сайта и пароль администратора WordPress.</li>
</ol>
<ul>
  <li>Сайт появляется на вкладке «Сайты». Сертификат включается на вкладке «SSL» или на странице сайта, кнопкой «Включить SSL».</li>
  <li>Существующие сайты установка не затрагивает. Домен не должен быть занят другим сайтом.</li>
  <li>Любой другой сайт можно развернуть из репозитория на вкладке «Git».</li>
</ul></section>

<section class="panel help" id="checks"><h2>Доступность сайтов</h2>
<ul>
  <li>Раз в 5 минут панель открывает главную страницу каждого сайта и записывает код ответа и время ответа.</li>
  <li>Зелёный: сайт ответил. Жёлтый: отвечает медленно или с перенаправлением не туда. Красный: ошибка или нет ответа.</li>
  <li>График показывает время ответа, процент — долю успешных проверок за период.</li>
  <li>Кнопка «Проверить сейчас» запускает проверку вне расписания.</li>
  <li>Если включены оповещения, о сайте, который не ответил два раза подряд, придёт сообщение в Telegram, и ещё одно — когда он восстановится.</li>
</ul></section>

<section class="panel help" id="processes"><h2>Процессы</h2>
<ul>
  <li>Тридцать программ, которые сильнее всего нагружают сервер. Сортировка по процессору или по памяти.</li>
  <li>«Процессор» — средняя загрузка одного ядра за время работы процесса. «Занимает» — оперативная память.</li>
  <li>Если на сервере есть видеокарты NVIDIA, вверху показаны их загрузка, видеопамять, температура и потребление.</li>
  <li>Завершать процессы отсюда нельзя. Службу можно перезапустить на вкладке «Службы»; разобраться, что это за процесс, поможет ИИ-помощник.</li>
</ul></section>

<section class="panel help" id="docker"><h2>Docker</h2>
<ul>
  <li>Список контейнеров на сервере: имя, образ, состояние, порты.</li>
  <li>Кнопки «Запустить», «Остановить», «Перезапустить» действуют на один контейнер.</li>
  <li>«Журнал» показывает последние строки вывода контейнера.</li>
  <li>Создавать и удалять контейнеры панель не умеет: это делается в терминале или через ИИ-помощника.</li>
  <li>Если Docker на сервере не установлен, раздел сообщит об этом.</li>
</ul></section>

<section class="panel help" id="users"><h2>Пользователи панели</h2>
<ul>
  <li><b>Администратор</b> может всё, включая безопасность, пользователей, ИИ-помощника и обновление панели.</li>
  <li><b>Менеджер</b> работает с сайтами, базами, копиями и почтой. Раздел «Безопасность», пользователи и настройки сервера ему закрыты.</li>
  <li><b>Наблюдатель</b> только смотрит: ничего изменить не может.</li>
  <li>Пароль нового пользователя не короче 10 символов. Двухфакторный вход каждый включает себе сам в «Настройках».</li>
  <li>Владельца панели, созданного при установке, удалить нельзя. Его пароль меняется командой <span class="mono">dewiar-panel password</span>.</li>
  <li>Кто что делал, видно в журнале действий в «Настройках».</li>
</ul></section>

<section class="panel help" id="firewall"><h2>Файрвол</h2>
<ul>
  <li>Файрвол закрывает все порты сервера, кроме разрешённых. Панель использует ufw.</li>
  <li><b>Страховка от потери доступа.</b> После включения у вас есть 3 минуты, чтобы нажать «Подтвердить». Если не нажать (например, вы потеряли связь с сервером), прежние правила вернутся сами.</li>
  <li>Перед включением панель показывает, какие порты останутся открытыми: SSH, сайты, почта, порт самой панели.</li>
  <li>«Открыть порт» добавляет разрешение, «Удалить» убирает его. Закрывая порт, убедитесь, что им не пользуется нужная служба.</li>
</ul></section>

<section class="panel help" id="bans"><h2>Блокировки</h2>
<ul>
  <li>Защита от подбора паролей (fail2ban) следит за журналами и на время блокирует адреса, с которых много раз вводили неверный пароль.</li>
  <li>В списке видно, какие адреса заблокированы и за что: SSH, почта, FTP.</li>
  <li>«Разблокировать» снимает блокировку с адреса, если под неё попали вы сами или ваш сотрудник.</li>
  <li>Если защита не установлена, раздел предложит включить её одной кнопкой.</li>
</ul></section>

<section class="panel help" id="git"><h2>Git: выкладка сайта из репозитория</h2>
<ol>
  <li>Раздел «Сайты» → вкладка «Git» → выберите сайт и укажите адрес репозитория и ветку.</li>
  <li>Для закрытого репозитория добавьте показанный ключ в его настройки (Deploy keys). Ключ даёт доступ только на чтение и только к этому репозиторию.</li>
  <li>Нажмите «Развернуть». Файлы из репозитория появятся в каталоге сайта.</li>
</ol>
<ul>
  <li>Подходит GitHub, GitLab, Bitbucket, Gitea и любой другой Git-сервер: и по SSH, и по HTTPS.</li>
  <li>Файлы, которых нет в репозитории (загруженные картинки, настройки с паролями), при развёртывании не трогаются.</li>
  <li>Служебная папка Git хранится вне каталога сайта, поэтому историю и исходники нельзя скачать через браузер.</li>
  <li>Если в каталоге уже есть файлы, первое развёртывание делается кнопкой «Развернуть с заменой»: перед этим панель сохраняет их архив.</li>
  <li><b>Автоматически:</b> укажите в репозитории адрес веб-хука со страницы сайта, и сайт будет обновляться при каждой отправке изменений. Для этого панель должна быть доступна из интернета.</li>
  <li>Развёртывание выполняется от имени владельца сайта, а не root.</li>
</ul></section>

<section class="panel help" id="scan"><h2>Проверка файлов сайтов</h2>
<ul>
  <li>Раздел «Безопасность» → «Проверка файлов». Панель ищет в PHP-файлах и картинках признаки взлома.</li>
  <li><b>Опасно</b> — явные признаки вредоносного кода. <b>Подозрительно</b> — файл выглядит необычно, посмотрите сами.</li>
  <li><b>В карантин</b> убирает файл из каталога сайта в закрытое хранилище. Действие обратимо: файл можно вернуть на место.</li>
  <li>Проверка может ошибаться. Плагины кеширования и защиты иногда содержат похожий код, а новый вид заражения может пройти незамеченным.</li>
  <li>Найденный вредоносный файл — следствие. Причина обычно в устаревшей CMS, плагине или украденном пароле: обновите их и смените пароли.</li>
</ul></section>

<section class="panel help" id="protect"><h2>Защита сервера</h2>
<p>Раздел «Безопасность» открывается проверкой защиты: панель осматривает сервер и показывает оценку и список пунктов с пояснениями.</p>
<ul>
  <li><b>Файрвол</b> закрывает все порты, кроме нужных. При включении панель оставляет открытыми порты, которые сейчас используются (сайты, SSH, почта, сама панель), и закрывает снаружи базы данных.</li>
  <li><b>Страховка от потери доступа.</b> После включения файрвола у вас есть 3 минуты, чтобы нажать «Подтвердить, всё работает». Если подтверждения нет, файрвол выключается сам.</li>
  <li><b>Защита от подбора паролей</b> (fail2ban) блокирует на час адрес, с которого 5 раз подряд неверно ввели пароль SSH. Заблокированные адреса видны на вкладке «Блокировки», любой можно разблокировать.</li>
  <li><b>Автоустановка обновлений безопасности</b>: система сама ставит исправления раз в сутки. Обычные обновления остаются за вами.</li>
  <li><b>Вход по SSH.</b> Панель показывает, разрешён ли вход root по паролю, но сама эти настройки не меняет: ошибка здесь лишает доступа к серверу. Как изменить, написано в пояснении к пункту.</li>
  <li><b>Попытки подбора пароля</b> есть на любом сервере с открытым SSH. Сотни в сутки — обычный фон интернета, а не признак взлома.</li>
</ul></section>

<section class="panel help" id="vuln"><h2>Уязвимости и обновления</h2>
<p>Страница «Безопасность» показывает версии nginx, Apache и PHP, сверяет их с исправлениями от ноября 2026 года и показывает обновления, доступные в репозиториях сервера.</p>
<ul>
  <li><b>Исправлена</b>: версия не ниже исправленной, либо исправление упомянуто в журнале изменений пакета. Дистрибутивы часто переносят исправления, не меняя номер версии.</li>
  <li><b>Уязвима</b>: версия старая и включена функция, через которую работает атака. Обновите пакет или примените защитную меру.</li>
  <li><b>Риск снижен</b>: версия старая, но опасная функция выключена.</li>
  <li><b>Выключить HTTP/2</b> убирает HTTP/2 из всех конфигов nginx. Сайты продолжают работать по HTTP/1.1, чуть медленнее на страницах с большим числом файлов. Прежние файлы сохраняются, при ошибке всё возвращается.</li>
  <li><b>Установить обновления</b> обновляет только пакеты nginx, Apache, PHP и OpenSSL. Ваши файлы конфигурации сохраняются. Перед обновлением сделайте дампы баз.</li>
  <li>Если пакет установлен из репозитория FastPanel, обновлений для него может больше не быть. Тогда остаются защитные меры и переход на пакеты из репозитория системы.</li>
  <li>Список известных уязвимостей зашит в версию панели и обновляется вместе с ней. Проверка доступных обновлений работает всегда.</li>
  <li><b>Обновление панели</b>: когда выходит новая версия, на главной появляется сообщение, а здесь кнопка «Обновить панель». Сайты и настройки при обновлении не затрагиваются. Из терминала то же делает команда <span class="mono">dewiar-panel update</span>.</li>
</ul><h3>Что можно сделать прямо из панели</h3>
<ul>
  <li><b>«Не используется»</b>: служба этой версии PHP остановлена и ни один сайт не обслуживает, поэтому в счёт уязвимых она не идёт. Кнопка «Отключить автозапуск» убирает её из запуска при загрузке сервера. Пакет остаётся на сервере, «Включить снова» возвращает как было.</li>
  <li><b>«Выключить upload_progress»</b> отключает у этой версии PHP настройку, через которую работает одна из атак на сессии, и перечитывает настройки без остановки сайтов. Если PHP не примет изменение, оно отменяется.</li>
  <li><b>«Разобраться с ИИ»</b> есть у каждого пункта, который не в порядке, а также у остановленных служб и опасных открытых портов. Кнопка открывает ИИ-помощника с готовым вопросом об этом пункте: он сам посмотрит сервер, объяснит и предложит шаги, а менять что-либо будет только после вашего подтверждения.</li>
  <li>Версии PHP из старой панели (пакеты <span class="mono">fastpanel2-php…</span>) обновить нельзя: их хранилище недоступно. Сайты с таких версий стоит перевести на PHP из системы и отключить старую службу.</li>
</ul>
</section>

<section class="panel help" id="security"><h2>Доступ к панели</h2>
<ul>
  <li>Панель работает по HTTP и рассчитана на доступ из локальной сети. Не открывайте её порт в интернет.</li>
  <li>После 5 неверных паролей вход блокируется на 5 минут.</li>
  <li>Сменить пароль: по SSH выполните <span class="mono">dewiar-panel password</span>. Сменить адрес, порт или логин: <span class="mono">dewiar-panel setup</span>.</li>
</ul></section>

<section class="panel help" id="trouble"><h2>Если что-то не работает</h2>
<ul>
  <li><b>Панель не открывается.</b> По SSH: <span class="mono">systemctl status dewiar-panel</span>, журнал: <span class="mono">journalctl -u dewiar-panel -n 50</span>.</li>
  <li><b>Сертификат не выпускается.</b> Причина написана в журнале после нажатия кнопки. Чаще всего домен не указывает на сервер или закрыт порт 80.</li>
  <li><b>Графики пустые.</b> Проверьте таймер: <span class="mono">systemctl status dewiar-metrics.timer</span>.</li>
  <li><b>Копии не создаются.</b> Проверьте таймер: <span class="mono">systemctl status dewiar-backup.timer</span>, журнал: <span class="mono">journalctl -u dewiar-backup -n 50</span>.</li>
  <li><b>Не видны базы данных.</b> Пользователь root должен входить в MySQL без пароля или через файл <span class="mono">/root/.my.cnf</span>.</li>
  <li><b>Сертификат вернулся к старому.</b> Возможно, его перезаписала служба FastPanel. Остановите её.</li>
</ul>
<p class="muted">Версия панели: <?= DSP_VERSION ?>. Установка и обновление описаны в файле Ustanovka.pdf в репозитории проекта.</p></section>
    <?php
}

/* ---------- Безопасность ---------- */

function sec_card(string $name, string $version, string $cls, string $state, array $lines, string $buttons = ''): string
{
    $h = '<article class="card"><header><h3>' . e($name) . ' <span class="mono muted">' . e($version) . '</span></h3><span class="badge ' . $cls . '">' . e($state) . '</span></header><ul class="plain">';
    foreach ($lines as $l) {
        $h .= '<li>' . $l . '</li>';
    }
    if ($cls === 'bad' || $cls === 'warn') {
        $buttons .= ($buttons !== '' ? ' ' : '') . ai_ask_btn('На сервере установлен ' . $name . ' ' . $version . '. Панель показывает для него состояние «' . $state . '»: ' . strip_tags(implode(' ', $lines))
            . ' Проверь на сервере, используется ли он сайтами и насколько это опасно именно здесь, и предложи по шагам, что сделать: обновить, отключить или снизить риск. Менять что-либо только после моего подтверждения.');
    }
    return $h . '</ul>' . ($buttons !== '' ? '<footer>' . $buttons . '</footer>' : '') . '</article>';
}

function origin_line(array $c): string
{
    if (empty($c['pkg'])) {
        return 'Установлен не из пакета: обновляется вручную.';
    }
    $o = (string) ($c['origin'] ?? '');
    $warn = stripos($o, 'fastpanel') !== false ? ' <b>Это репозиторий FastPanel: обновлений в нём может больше не быть.</b>' : '';
    return 'Пакет <span class="mono">' . e($c['pkg']) . '</span>, источник: ' . e($o !== '' ? $o : 'не определён') . '.' . $warn;
}

function sec_tabs(string $on): string
{
    return ''; // вкладки раздела выводит общий макет
}

function page_security(): void
{
    $t = (string) ($_GET['t'] ?? '');
    if ($t === 'vuln') {
        page_security_vuln();
    } elseif ($t === 'fw') {
        page_security_fw();
    } elseif ($t === 'bans') {
        page_security_bans();
    } else {
        page_security_check();
    }
}

function page_security_vuln(): void
{
    $res = helper_json(['security']);
    ob_start();
    echo sec_tabs('vuln');
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Безопасность', 'security-vuln', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    echo '<div class="cards">';

    if ($n = $d['nginx']) {
        $v = $n['version'];
        $old = version_compare($v, '1.9.5', '>=') && (version_compare($v, '1.30.7', '<') || (version_compare($v, '1.31.0', '>=') && version_compare($v, '1.31.9', '<')));
        $lines = ['Уязвимости от 18.11.2026 (NGINX2Root, главная — CVE-2026-123007 в HTTP/2). Исправлены в 1.30.7 и 1.31.9.', origin_line($n)];
        $btn = '';
        if (!$old || $n['backport']) {
            $st = ['ok', 'Исправлена'];
            $lines[] = $n['backport'] ? 'Исправление перенесено в пакет дистрибутива (есть в журнале изменений).' : 'Версия не ниже исправленной.';
        } elseif ($n['http2']) {
            $st = ['bad', 'Уязвима'];
            $lines[] = '<b>HTTP/2 включён</b>: уязвимость доступна из интернета без авторизации.';
            $btn = action_btn('primary', 'sec_http2_off', '', 'Выключить HTTP/2', 'Выключить HTTP/2 в nginx',
                'HTTP/2 будет убран из всех конфигов nginx. Сайты продолжат работать по HTTP/1.1. Прежние файлы сохраняются, при ошибке изменения отменяются.');
        } else {
            $st = ['warn', 'Риск снижен'];
            $lines[] = 'Версия старая, но HTTP/2 выключен: главная уязвимость не срабатывает. Обновите nginx при первой возможности.';
        }
        if ($n['keep_conn']) {
            $lines[] = 'В конфигурации включён <span class="mono">fastcgi_keep_conn on</span>: это условие для атаки на PHP-FPM (CVE-2026-129289). Уберите его в редакторе конфигурации.';
        }
        echo sec_card('nginx', $v, $st[0], $st[1], $lines, $btn);
    }

    if ($a = $d['apache']) {
        $v = $a['version'];
        $old = version_compare($v, '2.4.55', '>=') && version_compare($v, '2.4.71', '<');
        $lines = ['Уязвимость CVE-2026-119618 в модуле HTTP/2, исправлена в 2.4.71 от 11.11.2026. Сообщалось об атаках.', origin_line($a)];
        $btn = '';
        if (!$old || $a['backport']) {
            $st = ['ok', 'Исправлена'];
            $lines[] = $a['backport'] ? 'Исправление перенесено в пакет дистрибутива (есть в журнале изменений).' : 'Версия вне уязвимого диапазона 2.4.55–2.4.70.';
        } elseif ($a['http2']) {
            $st = ['bad', 'Уязвима'];
            $lines[] = '<b>Модуль HTTP/2 загружен.</b> Если Apache стоит за nginx и слушает только локальный адрес, снаружи он недоступен, но модуль лучше отключить.';
            $btn = action_btn('primary', 'sec_apache_http2_off', '', 'Отключить модуль HTTP/2', 'Отключить HTTP/2 в Apache',
                'Модуль http2 будет отключён, Apache перезапущен. Сайты за nginx этого не заметят.');
        } else {
            $st = ['warn', 'Риск снижен'];
            $lines[] = 'Версия старая, но модуль HTTP/2 не загружен: уязвимость не срабатывает.';
        }
        echo sec_card('Apache', $v, $st[0], $st[1], $lines, $btn);
    }

    foreach ($d['php'] as $p) {
        $v = $p['version'];
        $st = php_state($p);
        $lines = ['Выпуск исправлений от 19.11.2026: 8.2.36, 8.3.37, 8.4.28, 8.5.13. Критические ошибки в сессиях и PHP-FPM.', origin_line($p), $st[2]];
        $btn = '';
        $used = !isset($p['used']) || $p['used'];
        if (!$used && $p['unit']) {
            $btn = !empty($p['enabled'])
                ? action_btn('primary', 'sec_php_off', (string) $p['unit'], 'Отключить автозапуск', 'Отключить PHP ' . $v, 'Служба ' . $p['unit'] . ' перестанет запускаться при загрузке сервера. Сайтов на ней нет, пакет не удаляется: включить можно обратно.')
                : action_btn('', 'sec_php_on', (string) $p['unit'], 'Включить снова', 'Включить PHP ' . $v, 'Автозапуск службы ' . $p['unit'] . ' будет включён. Нужно, только если вы собираетесь перевести на эту версию сайт.');
        } elseif ($st[0] !== 'ok' && $p['upload_progress'] && $p['unit']) {
            $btn = action_btn('primary', 'sec_php_harden', (string) $p['unit'], 'Выключить upload_progress', 'Защитная настройка PHP ' . $v,
                'Панель выключит session.upload_progress.enabled для PHP ' . $v . ' и перечитает настройки службы без остановки сайтов. Отслеживание хода загрузки файлов через сессию перестанет работать; обычную загрузку файлов на сайтах это не затрагивает.');
        }
        if ($used && $st[0] !== 'ok' && $p['upload_progress']) {
            $lines[] = 'Включён <span class="mono">session.upload_progress.enabled</span>, через него работает одна из атак на сессии. Выключите в php.ini, если сайты его не используют.';
        }
        echo sec_card('PHP' . ($p['unit'] ? ' FPM' : ''), $v, $st[0], $st[1], $lines, $btn);
    }
    echo '</div>';

    echo '<p class="muted" style="margin-top:26px">Обновление самой панели находится в разделе <a href="?p=settings#update">Настройки</a>.</p>';

    echo '<section class="panel"><h2>Обновления пакетов</h2>';
    if (!$d['updates']) {
        echo '<p class="muted">На этом сервере нет apt. Обновления проверяются по SSH средствами системы (yum или dnf).</p>';
    } else {
        $u = $d['updates'];
        echo '<p>Доступно обновлений в системе: <b>' . (int) $u['total'] . '</b>, из них для веб-сервера и PHP: <b>' . count($u['web']) . '</b>. '
            . '<span class="muted">Списки пакетов обновлялись ' . ($u['checked'] ? date('d.m.Y H:i', (int) $u['checked']) : 'неизвестно когда') . '.</span></p>';
        if ($u['web']) {
            echo '<table><thead><tr><th>Пакет</th><th>Установлена</th><th>Доступна</th></tr></thead><tbody>';
            foreach ($u['web'] as $w) {
                echo '<tr><td><b>' . e($w['pkg']) . '</b></td><td class="mono">' . e($w['old']) . '</td><td class="mono">' . e($w['new']) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<p style="margin-top:16px">' . action_btn('', 'sec_refresh', '', 'Проверить обновления', 'Проверить обновления',
            'Сервер заново загрузит списки пакетов из репозиториев. Ничего не устанавливается.');
        if ($u['web']) {
            echo ' ' . action_btn('primary', 'sec_upgrade', '', 'Установить обновления веб-сервера и PHP', 'Установить обновления',
                'Будут обновлены только пакеты nginx, Apache, PHP и OpenSSL из таблицы. Файлы конфигурации сохраняются. Службы перезапустятся, сайты могут быть недоступны несколько секунд. Перед обновлением сделайте дампы баз.');
        }
        echo '</p>';
    }
    echo '</section><p class="muted">Сведения об уязвимостях актуальны на 24.11.2026 и обновляются вместе с панелью.</p>';
    layout('Безопасность', 'security-vuln', (string) ob_get_clean(), 'Версии nginx, Apache и PHP, сверка с ноябрьскими исправлениями 2026 года и доступные обновления. <a href="?p=help#vuln">Что означают состояния и кнопки</a>');
}

/* ---------- Общая обработка форм ---------- */

function form_result(?array $result): string
{
    if (!$result) {
        return '';
    }
    cache_clear();
    return '<section class="panel"><p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . ($result[0] === 0 ? 'Выполнено.' : 'Не выполнено.') . '</p><pre class="code">' . e($result[1]) . '</pre></section>';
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

/* ---------- Резервные копии ---------- */

function page_backups(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'remote') {
        @set_time_limit(120);
        $result = helper(['backup-remote-save'], (string) json_encode(['on' => !empty($_POST['on']), 'url' => trim((string) ($_POST['url'] ?? '')), 'user' => trim((string) ($_POST['user'] ?? '')), 'pass' => (string) ($_POST['pass'] ?? '')]));
    } elseif ($op === 'config') {
        $result = helper(['backup-config'], (string) json_encode(['enabled' => !empty($_POST['enabled']), 'hour' => (int) ($_POST['hour'] ?? 3),
            'keep_days' => (int) ($_POST['keep_days'] ?? 7), 'files' => !empty($_POST['files']), 'db' => !empty($_POST['db'])]));
    }
    $res = helper_json(['backups']);
    ob_start();
    echo form_result($result);
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Резервные копии', 'backups', (string) ob_get_clean());
        return;
    }
    $c = $res['data']['cfg'];
    echo '<form class="panel form" method="post" action="?p=backups">' . csrf_field() . '<input type="hidden" name="op" value="config"><h2>Расписание</h2>';
    echo '<label class="check"><input type="checkbox" name="enabled" value="1"' . ($c['enabled'] ? ' checked' : '') . '> Создавать копию каждый день</label>';
    echo '<div class="inline"><label>Час запуска <select name="hour">';
    for ($h = 0; $h < 24; $h++) {
        echo '<option value="' . $h . '"' . ($h === (int) $c['hour'] ? ' selected' : '') . '>' . sprintf('%02d:10', $h) . '</option>';
    }
    echo '</select></label><label>Хранить, дней <input type="number" name="keep_days" min="1" max="90" value="' . (int) $c['keep_days'] . '" style="width:90px"></label></div>';
    echo '<label class="check"><input type="checkbox" name="files" value="1"' . ($c['files'] ? ' checked' : '') . '> Файлы сайтов</label>';
    echo '<label class="check"><input type="checkbox" name="db" value="1"' . ($c['db'] ? ' checked' : '') . '> Базы данных</label>';
    echo '<div class="form-foot"><span class="muted">Свободно на диске: ' . e(fmt_bytes((float) $res['data']['free'])) . '</span><button class="btn primary" type="submit">Сохранить расписание</button></div></form>';

    $rem = helper_json(['backup-remote']);
    $r = $rem['data'] ?? ['on' => false, 'url' => '', 'user' => '', 'has_pass' => false];
    echo '<details class="panel" id="remote"' . ($r['url'] === '' ? '' : ' open') . '><summary><b>Копии во внешнее хранилище</b> ' . ($r['on'] ? '<span class="badge ok">Выгрузка включена</span>' : '<span class="muted">Яндекс Диск, Nextcloud, Облако Mail.ru</span>') . '</summary>'
        . '<form method="post" action="?p=backups#remote" class="form wide" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="remote">'
        . '<div class="inline"><label style="flex:2">Адрес хранилища (WebDAV)<input name="url" id="dav-url" required placeholder="https://webdav.yandex.ru" value="' . e($r['url']) . '"></label>'
        . '<label>Готовые адреса<select data-fill="dav-url"><option value="">выбрать…</option><option value="https://webdav.yandex.ru">Яндекс Диск</option><option value="https://webdav.cloud.mail.ru">Облако Mail.ru</option>'
        . '<option value="https://ВАШ-NEXTCLOUD/remote.php/dav/files/ЛОГИН">Nextcloud</option></select></label></div>'
        . '<div class="inline"><label>Логин<input name="user" required value="' . e($r['user']) . '" placeholder="имя@yandex.ru"></label>'
        . '<label>Пароль приложения<input name="pass" type="text" class="masked" autocomplete="off" placeholder="' . ($r['has_pass'] ? 'сохранён, оставьте пустым' : 'не основной пароль от почты') . '"></label></div>'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($r['on'] || $r['url'] === '' ? ' checked' : '') . '> Выгружать туда каждую новую копию</label>'
        . '<div class="form-foot"><span class="muted">Копии складываются в папку dewiar-backups. Старые удаляются по тому же сроку хранения.</span><button class="btn primary" type="submit">Проверить и сохранить</button></div></form>'
        . '<p class="muted"><b>Яндекс Диск:</b> пароль приложения создаётся в Яндекс ID → Безопасность → Пароли приложений → «Файлы (WebDAV)». Большие архивы Яндекс принимает медленно. '
        . '<b>Google Диск</b> не поддерживает этот способ подключения, для него нужна отдельная авторизация: появится позже.</p>'
        . ($r['url'] !== '' ? '<p>' . action_btn('danger', 'backup_remote_off', '', 'Отключить хранилище', 'Отключить внешнее хранилище', 'Выгрузка прекратится, сохранённый пароль будет удалён. Уже выгруженные копии останутся в хранилище.') . '</p>' : '') . '</details>';

    echo '<div class="toolbar"><h2 class="grow">Готовые копии</h2>'
        . ($res['data']['running'] ? '<span class="badge warn">Копия создаётся</span>' : action_btn('primary', 'backup_start', '', 'Создать копию сейчас', 'Создать резервную копию',
            'Копия файлов сайтов и баз будет создаваться в фоне. Для больших сайтов это занимает несколько минут.')) . '</div>';
    if (!$res['data']['sets']) {
        echo '<p class="muted">Копий пока нет.</p>';
    }
    foreach ($res['data']['sets'] as $set) {
        $state = !$set['done'] ? ['warn', 'Создаётся'] : ($set['errors'] ? ['bad', 'С ошибками: ' . $set['errors']] : ['ok', 'Готова']);
        echo '<details class="panel"><summary><b>' . date('d.m.Y H:i', (int) $set['time']) . '</b> <span class="muted">' . count($set['files']) . ' файлов, ' . e(fmt_bytes((float) $set['size']))
            . '</span> <span class="badge ' . $state[0] . '">' . e($state[1]) . '</span></summary><table><tbody>';
        foreach ($set['files'] as $f) {
            $isDb = strpos($f['name'], 'db-') === 0;
            echo '<tr><td>' . ($isDb ? 'База' : 'Сайт') . '</td><td class="mono">' . e($f['name']) . '</td><td>' . e(fmt_bytes((float) $f['size'])) . '</td><td class="right">'
                . '<a class="btn" href="?p=bdownload&amp;id=' . e($set['id']) . '&amp;f=' . e(rawurlencode($f['name'])) . '">Скачать</a>'
                . ($isDb ? ' ' . action_btn('', 'db_restore', 'auto:' . $set['id'] . '/' . $f['name'], 'Восстановить', 'Восстановить базу из копии',
                    'Содержимое базы будет заменено данными из копии от ' . date('d.m.Y H:i', (int) $set['time']) . '. Текущее состояние перед этим сохранится отдельным дампом.') : '') . '</td></tr>';
        }
        echo '</tbody></table><p style="margin-top:14px">' . action_btn('danger', 'backup_delete', $set['id'], 'Удалить копию', 'Удалить резервную копию',
            'Копия от ' . date('d.m.Y H:i', (int) $set['time']) . ' будет удалена с сервера. Восстановить её будет нельзя.') . '</p></details>';
    }
    layout('Резервные копии', 'backups', (string) ob_get_clean(), 'Ежедневные копии файлов сайтов и баз данных. Копии лежат на этом же сервере, важные скачивайте к себе. <a href="?p=help#backups">Как это работает</a>');
}

function download_backup(string $id, string $file): void
{
    $res = helper_json(['backups']);
    foreach ($res['data']['sets'] ?? [] as $set) {
        foreach ($set['id'] === $id ? $set['files'] : [] as $f) {
            if ($f['name'] === $file) {
                session_write_close();
                @set_time_limit(0);
                header('Content-Type: application/gzip');
                header('Content-Length: ' . (int) $f['size']);
                header('Content-Disposition: attachment; filename="' . $id . '-' . $file . '"');
                helper_stream(['backup-read', $id, $file]);
                return;
            }
        }
    }
    http_response_code(404);
    layout('Файл не найден', 'backups', '<p class="alert">Такого файла в резервных копиях нет.</p>');
}

/* ---------- Планировщик ---------- */

function page_cron(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'add') {
        $result = helper(['cron-add'], (string) json_encode(['schedule' => (string) ($_POST['schedule'] ?? ''), 'user' => (string) ($_POST['user'] ?? ''),
            'command' => (string) ($_POST['command'] ?? ''), 'comment' => (string) ($_POST['comment'] ?? '')]));
    }
    $res = helper_json(['cron-list']);
    ob_start();
    echo form_result($result);
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Планировщик', 'cron', (string) ob_get_clean());
        return;
    }
    $keep = $result && $result[0] !== 0;
    echo '<form class="panel form wide" method="post" action="?p=cron">' . csrf_field() . '<input type="hidden" name="op" value="add"><h2>Новое задание</h2>';
    echo '<div class="inline"><label>Расписание<input name="schedule" id="cron-schedule" required placeholder="*/5 * * * *" class="mono" value="' . e($keep ? ($_POST['schedule'] ?? '') : '') . '"></label>'
        . '<label>Готовые варианты<select data-fill="cron-schedule"><option value="">выбрать…</option><option value="*/5 * * * *">каждые 5 минут</option><option value="0 * * * *">каждый час</option>'
        . '<option value="0 3 * * *">каждый день в 03:00</option><option value="0 9 * * 1">по понедельникам в 09:00</option><option value="0 0 1 * *">первого числа месяца</option></select></label>'
        . '<label>От имени<select name="user">';
    foreach ($res['data']['users'] as $u) {
        echo '<option>' . e($u) . '</option>';
    }
    echo '</select></label></div>';
    echo '<label>Команда<input name="command" required class="mono" placeholder="/usr/bin/php /var/www/site/cron.php" value="' . e($keep ? ($_POST['command'] ?? '') : '') . '"></label>';
    echo '<label>Пометка для себя<input name="comment" maxlength="120" placeholder="Например: рассылка писем" value="' . e($keep ? ($_POST['comment'] ?? '') : '') . '"></label>';
    echo '<div class="form-foot"><span class="muted">Пять полей: минута, час, день месяца, месяц, день недели.</span><button class="btn primary" type="submit">Добавить задание</button></div></form>';

    echo '<section class="panel"><h2>Задания панели</h2>';
    if (!$res['data']['own']) {
        echo '<p class="muted">Заданий пока нет.</p>';
    } else {
        echo '<table><thead><tr><th>Расписание</th><th>От имени</th><th>Команда</th><th></th></tr></thead><tbody>';
        foreach ($res['data']['own'] as $j) {
            echo '<tr><td class="mono">' . e($j['schedule']) . '</td><td>' . e($j['user']) . '</td><td><span class="mono">' . e($j['command']) . '</span>'
                . ($j['comment'] !== '' ? '<div class="muted">' . e($j['comment']) . '</div>' : '') . '</td><td class="right">'
                . action_btn('', 'cron_delete', $j['id'], 'Удалить', 'Удалить задание', 'Задание «' . $j['command'] . '» больше не будет запускаться.') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    if ($res['data']['other']) {
        echo '<details class="panel"><summary><b>Другие задания на сервере</b> <span class="muted">' . count($res['data']['other']) . ', только просмотр</span></summary><table><tbody>';
        foreach ($res['data']['other'] as $o) {
            echo '<tr><td class="mono muted">' . e($o['source']) . '</td><td class="mono">' . e($o['line']) . '</td></tr>';
        }
        echo '</tbody></table></details>';
    }
    layout('Планировщик', 'cron', (string) ob_get_clean(), 'Задания, которые сервер выполняет по расписанию: обновление данных, рассылки, очистка. <a href="?p=help#cron">Как записывать расписание</a>');
}

/* ---------- FTP ---------- */

function page_ftp(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'add') {
        $result = helper(['ftp-add'], (string) json_encode(['login' => (string) ($_POST['login'] ?? ''), 'password' => (string) ($_POST['password'] ?? ''), 'domain' => (string) ($_POST['domain'] ?? '')]));
    } elseif ($op === 'passwd') {
        $result = helper(['ftp-passwd'], (string) json_encode(['login' => (string) ($_POST['login'] ?? ''), 'password' => (string) ($_POST['password'] ?? '')]));
    }
    $res = helper_json(['ftp-info']);
    ob_start();
    echo form_result($result);
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('FTP', 'ftp', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    if ($d['server'] !== 'proftpd') {
        echo '<section class="panel"><p>' . ($d['server'] ? 'На сервере установлен FTP-сервер <b>' . e($d['server']) . '</b>. Управление аккаунтами из панели пока поддерживается только для ProFTPD.'
            : 'FTP-сервер на этом сервере не найден. Файлы можно загружать через «Файлы» на странице сайта или по SFTP: он работает через SSH и не требует настройки.'
                . (can('admin') ? ' FTP-сервер ставится кнопкой: <a href="?p=components">«Сервер» → «Компоненты»</a>.' : '')) . '</p></section>';
    } elseif (!$d['confd']) {
        echo '<p class="alert">В настройках ProFTPD не подключён каталог /etc/proftpd/conf.d. Добавьте в proftpd.conf строку <code>Include /etc/proftpd/conf.d/</code> и обновите страницу.</p>';
    } else {
        echo '<form class="panel form" method="post" action="?p=ftp" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="add"><h2>Новый аккаунт</h2>';
        echo '<label>Логин<input name="login" required pattern="[a-z][a-z0-9_\-]{2,31}" placeholder="site_ftp"></label>';
        echo '<label>Пароль<input name="password" type="password" required minlength="10" autocomplete="new-password"><span class="muted">Не короче 10 символов.</span></label>';
        echo '<label>Сайт<select name="domain">';
        foreach ($d['sites'] as $s) {
            echo '<option value="' . e($s['domain']) . '">' . e($s['domain']) . '</option>';
        }
        echo '</select><span class="muted">Аккаунт будет видеть только каталог этого сайта.</span></label><button class="btn primary" type="submit">Создать аккаунт</button></form>';
        echo '<section class="panel"><h2>Аккаунты панели</h2>';
        if (!$d['accounts']) {
            echo '<p class="muted">Аккаунтов пока нет.</p>';
        } else {
            echo '<table><thead><tr><th>Логин</th><th>Каталог</th><th>Новый пароль</th><th></th></tr></thead><tbody>';
            foreach ($d['accounts'] as $a) {
                echo '<tr><td><b>' . e($a['login']) . '</b></td><td class="mono">' . e($a['home']) . '</td><td><form method="post" action="?p=ftp" class="inline" style="margin:0" autocomplete="off">' . csrf_field()
                    . '<input type="hidden" name="op" value="passwd"><input type="hidden" name="login" value="' . e($a['login']) . '"><input name="password" type="password" minlength="10" required aria-label="Новый пароль" autocomplete="new-password" style="width:170px">'
                    . '<button class="btn" type="submit">Сменить</button></form></td><td class="right">'
                    . action_btn('', 'ftp_delete', $a['login'], 'Удалить', 'Удалить FTP-аккаунт', 'Аккаунт ' . $a['login'] . ' потеряет доступ. Файлы сайта не удаляются.') . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';
    }
    layout('FTP', 'ftp', (string) ob_get_clean(), 'Доступ к файлам сайта по FTP. Каждый аккаунт привязан к одному сайту. <a href="?p=help#ftp">Подробнее</a>');
}

/* ---------- Почта ---------- */

function page_mail(): void
{
    $res = helper_json(['mail-info']);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Почта', 'mail', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    if (!$d['mta']) {
        echo '<section class="panel"><p>Почтовый сервер (Exim или Postfix) на этом сервере не найден.</p></section>';
        layout('Почта', 'mail', (string) ob_get_clean());
        return;
    }
    $q = (int) $d['queue'];
    $qs = $q >= 200 ? ['bad', 'Очередь переполнена'] : ($q >= 30 ? ['warn', 'Очередь растёт'] : ['ok', 'В норме']);
    echo '<div class="stats"><div class="stat"><div class="stat-label">Почтовый сервер</div><div class="stat-value">' . ($d['mta'] === 'exim' ? 'Exim' : 'Postfix') . ($d['dovecot'] ? ' + Dovecot' : '') . '</div></div>'
        . '<div class="stat"><div class="stat-label">Писем в очереди</div><div class="stat-value">' . $q . '</div><span class="badge ' . $qs[0] . '">' . $qs[1] . '</span></div>'
        . '<div class="stat"><div class="stat-label">Замороженных</div><div class="stat-value">' . (int) $d['frozen'] . '</div><div class="muted">сервер не смог их доставить</div></div>'
        . '<div class="stat"><div class="stat-label">Почтовых ящиков</div><div class="stat-value">' . ($d['mailboxes'] === null ? '—' : count($d['mailboxes'])) . '</div></div></div>';
    echo '<section class="panel"><h2>Очередь писем</h2>';
    if ($q === 0) {
        echo '<p class="muted">Очередь пуста, все письма отправлены.</p>';
    } else {
        $kind = (string) ($d['kind'] ?? 'other');
        if ($kind === 'local') {
            echo '<div class="advice"><p><b>Что это.</b> Почти все письма адресованы локальным пользователям сервера, а не людям. Это служебные сообщения: '
                . (!empty($d['cron']) ? 'отчёты заданий по расписанию (cron)' : 'отчёты заданий и уведомления системы') . '. Доставить их некуда, поэтому они копятся. <b>Это не спам и не взлом</b>, на ваши почтовые ящики они не влияют.</p>'
                . '<p><b>Что сделать.</b></p><ol><li>Нажмите «Удалить замороженные»: очередь очистится.</li><li>Включите автоочистку, чтобы такие письма удалялись сами.</li>'
                . '<li>Чтобы они перестали появляться, допишите в конец команды задания <span class="mono">&gt;/dev/null 2&gt;&amp;1</span>. Какое это задание, видно по теме письма ниже.</li></ol></div>';
        } elseif ($kind === 'spam') {
            echo '<div class="advice bad"><p><b>Похоже на рассылку спама.</b> В очереди сотни писем разным внешним адресатам. Обычно это означает взломанный сайт или украденный пароль почтового ящика. '
                . 'Посмотрите ниже, от кого письма, смените пароль этого ящика и проверьте сайт. Очередь можно очистить кнопкой «Удалить замороженные» после устранения причины.</p></div>';
        } else {
            echo '<div class="advice"><p>Несколько писем в очереди — обычное дело: сервер повторяет отправку, если почта получателя временно недоступна. Тревожный признак — сотни писем или быстрый рост.</p></div>';
        }
        echo '<div class="two">' . bar_table('Кому адресованы', $d['top_rcpt'] ?? [], 'Нет данных.') . bar_table('От кого', $d['top_from'] ?? [], 'Нет данных.') . '</div>';
        if (!empty($d['subjects'])) {
            echo '<h3 style="margin:22px 0 8px">Темы писем (пример)</h3><ul class="plain">';
            foreach ($d['subjects'] as $sj) {
                echo '<li class="mono">' . e($sj) . '</li>';
            }
            echo '</ul>';
        }
        echo '<p style="margin-top:18px">';
        if ($d['frozen'] > 0) {
            echo action_btn('primary', 'mail_clear_frozen', '', 'Удалить замороженные', 'Удалить замороженные письма', 'Письма, которые сервер не смог доставить (' . (int) $d['frozen'] . '), будут удалены из очереди без возможности восстановления. На почтовые ящики это не влияет.') . ' ';
        }
        if ($d['mta'] === 'exim') {
            echo !empty($d['autoclean'])
                ? action_btn('', 'mail_autoclean_off', '', 'Выключить автоочистку', 'Выключить автоочистку', 'Замороженные письма перестанут удаляться автоматически.') . ' <span class="badge ok">Автоочистка включена</span> '
                : action_btn('', 'mail_autoclean_on', '', 'Включить автоочистку', 'Включить автоочистку', 'Каждый день в 04:30 панель будет удалять письма, которые заморожены дольше двух дней. Задание появится в «Планировщике».') . ' ';
        }
        echo action_btn('', 'mail_flush', '', 'Повторить отправку', 'Повторить отправку', 'Сервер заново попробует доставить все письма из очереди.') . '</p>';
        echo '<details style="margin-top:18px"><summary class="muted" style="cursor:pointer">Показать первые письма очереди как есть</summary><pre class="code" style="margin-top:10px">' . e(implode("\n", $d['lines'])) . '</pre></details>';
    }
    echo '</section><section class="panel"><h2>Почтовые ящики</h2>';
    if ($d['mailboxes'] === null) {
        echo '<p class="muted">Список ящиков получить не удалось: Dovecot не установлен или не отдаёт список пользователей.</p>';
    } elseif (!$d['mailboxes']) {
        echo '<p class="muted">Ящиков нет.</p>';
    } else {
        echo '<div class="chips big">';
        foreach ($d['mailboxes'] as $m) {
            echo '<span>' . e($m) . '</span>';
        }
        echo '</div>';
    }
    echo '<p class="muted" style="margin-top:14px">Создание, удаление ящиков и смена паролей появятся в следующих версиях. Существующие ящики работают как раньше.</p></section>';
    layout('Почта', 'mail', (string) ob_get_clean(), 'Состояние почтового сервера, очередь писем и список ящиков. Записи SPF и DMARC проверяются на странице <a href="?p=dns">DNS</a>. <a href="?p=help#mail">Подробнее</a>');
}

/* ---------- DNS ---------- */

function dns_lookup(string $domain): array
{
    $pick = function (int $type, string $key) use ($domain): array {
        $out = [];
        foreach (@dns_get_record($domain, $type) ?: [] as $r) {
            if (isset($r[$key])) {
                $out[] = (string) $r[$key];
            }
        }
        sort($out);
        return $out;
    };
    $spf = false;
    foreach ($pick(DNS_TXT, 'txt') as $t) {
        $spf = $spf || stripos($t, 'v=spf1') === 0;
    }
    $dmarc = false;
    foreach (@dns_get_record('_dmarc.' . $domain, DNS_TXT) ?: [] as $r) {
        $dmarc = $dmarc || stripos((string) ($r['txt'] ?? ''), 'v=DMARC1') === 0;
    }
    return ['a' => $pick(DNS_A, 'ip'), 'ns' => $pick(DNS_NS, 'target'), 'mx' => $pick(DNS_MX, 'target'), 'spf' => $spf, 'dmarc' => $dmarc];
}

function page_dns(): void
{
    $sites = helper_json(['sites']);
    ob_start();
    if (isset($sites['error'])) {
        echo '<p class="alert">' . nl2br(e($sites['error'])) . '</p>';
        layout('DNS', 'dns', (string) ob_get_clean());
        return;
    }
    $file = cfg()['data_dir'] . '/cache-dns.json';
    if (isset($_GET['refresh'])) {
        @unlink($file);
    }
    $data = (is_file($file) && time() - filemtime($file) < 900) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($data)) {
        @set_time_limit(180);
        session_write_close();
        $data = [];
        foreach ($sites['data'] as $s) {
            $data[$s['domain']] = dns_lookup($s['domain']);
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }
    $count = [];
    foreach ($data as $r) {
        foreach ($r['a'] as $ip) {
            $count[$ip] = ($count[$ip] ?? 0) + 1;
        }
    }
    arsort($count);
    $main = (string) (array_key_first($count) ?? '');
    echo '<div class="toolbar"><span class="muted grow">Проверено: ' . date('d.m.Y H:i', is_file($file) ? (int) filemtime($file) : time())
        . ($main !== '' ? '. Основной адрес ваших доменов: <b>' . e($main) . '</b>' : '') . '</span><a class="btn" href="?p=dns&amp;refresh=1">Проверить заново</a></div>';
    echo '<section class="panel"><table><thead><tr><th>Домен</th><th>Адрес (A)</th><th>Серверы имён</th><th>Почта (MX)</th><th>SPF</th><th>DMARC</th></tr></thead><tbody>';
    foreach ($data as $domain => $r) {
        if (!$r['a']) {
            $st = '<span class="badge bad">Не найден</span>';
        } elseif ($main !== '' && !in_array($main, $r['a'], true)) {
            $st = '<span class="mono">' . e(implode(', ', $r['a'])) . '</span> <span class="badge warn">Другой адрес</span>';
        } else {
            $st = '<span class="mono">' . e(implode(', ', $r['a'])) . '</span>';
        }
        $yn = function (bool $v, bool $need): string {
            return $v ? '<span class="badge ok">Есть</span>' : ($need ? '<span class="badge warn">Нет</span>' : '<span class="muted">—</span>');
        };
        echo '<tr><td><b>' . e($domain) . '</b></td><td>' . $st . '</td><td class="mono">' . e(implode(', ', array_slice($r['ns'], 0, 2)) ?: '—') . '</td><td class="mono">'
            . e(implode(', ', array_slice($r['mx'], 0, 2)) ?: '—') . '</td><td>' . $yn($r['spf'], (bool) $r['mx']) . '</td><td>' . $yn($r['dmarc'], (bool) $r['mx']) . '</td></tr>';
    }
    echo '</tbody></table></section>';
    layout('DNS', 'dns', (string) ob_get_clean(), 'Как ваши домены видны из интернета. Сами записи меняются у регистратора домена, панель их проверяет. <a href="?p=help#dnshelp">Что означают столбцы</a>');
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

function page_analytics(): void
{
    $hours = ($_GET['r'] ?? '') === '7d' ? 168 : 24;
    $domain = (string) ($_GET['d'] ?? '');
    $rk = $hours === 168 ? '7d' : '24h';
    @set_time_limit(180);
    $res = helper_json_cached(['analytics', $domain !== '' ? $domain : '*', (string) $hours], 300);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Аналитика', 'analytics', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    $t = $d['totals'];
    echo '<div class="toolbar">' . ($domain !== '' ? '<a class="btn" href="?p=analytics&amp;r=' . $rk . '">← Все сайты</a><h2 class="grow">' . e($domain) . '</h2>' : '<span class="muted grow">Данные из журналов nginx, обновляются раз в 5 минут</span>')
        . '<div class="seg" role="group" aria-label="Период">';
    foreach (['24h' => '24 часа', '7d' => '7 дней'] as $k => $label) {
        echo '<a href="?p=analytics&amp;r=' . $k . ($domain !== '' ? '&amp;d=' . e(rawurlencode($domain)) : '') . '"' . ($k === $rk ? ' class="on" aria-current="true"' : '') . '>' . $label . '</a>';
    }
    echo '</div></div>';
    if ($d['bad_sample'] !== '') {
        echo '<p class="alert">Часть журналов записана в формате, который панель пока не понимает (' . (int) $d['bad_count'] . ' строк). Пришлите разработчику этот пример строки:</p><pre class="code">' . e($d['bad_sample']) . '</pre>';
    }
    $hits = max(1, (int) $t['hits']);
    $tile = function (string $label, string $value, string $note = '') {
        return '<div class="stat"><div class="stat-label">' . e($label) . '</div><div class="stat-big">' . e($value) . '</div><div class="muted">' . e($note) . '</div></div>';
    };
    echo '<div class="stats">'
        . $tile('Запросов', number_format((float) $t['hits'], 0, ',', ' '), 'в среднем ' . number_format($t['hits'] / $hours, 0, ',', ' ') . ' в час')
        . $tile('Посетителей', number_format((float) $t['visitors'], 0, ',', ' '), 'уникальных адресов')
        . $tile('Трафик', fmt_bytes((float) $t['bytes']), 'отдано посетителям')
        . $tile('Ошибки сервера', number_format((float) $t['e5'], 0, ',', ' '), 'ответы 5xx, ' . number_format(100 * $t['e5'] / $hits, 1, ',', '') . '% запросов')
        . $tile('Боты', number_format(100 * $t['bots'] / $hits, 0, ',', '') . '%', 'роботы и сканеры')
        . '</div>';
    echo '<div class="charts one">' . chart_card('Запросы по часам', $d['series'], [['col' => 1, 'label' => 'Запросы', 'color' => CHART_C1], ['col' => 2, 'label' => 'Ошибки 5xx', 'color' => CHART_C2]], 'int', $hours * 3600, $hours) . '</div>';

    if ($domain === '') {
        echo '<section class="panel"><h2>Сайты по посещаемости</h2><table class="bars"><thead><tr><th>Сайт</th><th class="num">Запросов</th><th></th><th class="num">Посетителей</th><th class="num">Трафик</th><th class="num">404 и др.</th><th class="num">5xx</th></tr></thead><tbody>';
        $max = max(1, max(array_column($d['sites'], 'hits') ?: [1]));
        foreach ($d['sites'] as $s) {
            echo '<tr><td><a href="?p=analytics&amp;r=' . $rk . '&amp;d=' . e(rawurlencode($s['domain'])) . '"><b>' . e($s['domain']) . '</b></a></td>';
            if (!$s['log']) {
                echo '<td colspan="6" class="muted">журнал посещений не найден или отключён</td></tr>';
                continue;
            }
            echo '<td class="num">' . number_format((float) $s['hits'], 0, ',', ' ') . '</td><td class="barcell"><div class="sizebar wide"><i style="width:' . ($s['hits'] ? max(2, (int) round($s['hits'] / $max * 100)) : 0) . '%"></i></div></td>'
                . '<td class="num">' . number_format((float) $s['visitors'], 0, ',', ' ') . '</td><td class="num">' . e(fmt_bytes((float) $s['bytes'])) . '</td><td class="num">' . number_format((float) $s['e4'], 0, ',', ' ') . '</td>'
                . '<td class="num">' . ($s['e5'] > 0 ? '<span class="badge ' . ($s['e5'] / max(1, $s['hits']) > 0.02 ? 'bad' : 'warn') . '">' . number_format((float) $s['e5'], 0, ',', ' ') . '</span>' : '0') . '</td></tr>';
        }
        echo '</tbody></table></section>';
    } elseif (!$d['log']) {
        echo '<section class="panel"><p>Для этого сайта журнал посещений не найден: в настройках nginx он отключён или записывается в необычное место.</p></section>';
    } else {
        $st = $d['status'];
        $names = ['2' => ['ok', 'Успешно (2xx)'], '3' => ['none', 'Перенаправления (3xx)'], '4' => ['warn', 'Ошибки запроса (4xx)'], '5' => ['bad', 'Ошибки сервера (5xx)']];
        echo '<section class="panel"><h2>Ответы сервера</h2><div class="dist" role="img" aria-label="Распределение ответов по кодам">';
        foreach ($names as $k => $n) {
            if (($st[$k] ?? 0) > 0) {
                echo '<i class="' . $n[0] . '" style="flex:' . (int) $st[$k] . '" title="' . $n[1] . ': ' . (int) $st[$k] . '"></i>';
            }
        }
        echo '</div><div class="legend">';
        foreach ($names as $k => $n) {
            echo '<span><i class="sw ' . $n[0] . '"></i>' . $n[1] . ': <b>' . number_format((float) ($st[$k] ?? 0), 0, ',', ' ') . '</b></span>';
        }
        echo '</div></section><div class="two">';
        echo bar_table('Популярные страницы', $d['top_urls'], 'Запросов за период не было.');
        echo bar_table('Откуда приходят', $d['top_refs'], 'Переходов с других сайтов не было.');
        echo bar_table('Самые активные адреса', $d['top_ips'], 'Запросов за период не было.');
        echo bar_table('Не найдено (404)', $d['top_404'], 'Запросов несуществующих страниц не было.');
        echo '</div>';
        if ($d['top_5xx']) {
            echo '<div style="margin-top:24px">' . bar_table('Страницы с ошибками сервера (5xx)', $d['top_5xx'], '') . '</div>';
        }
    }
    layout('Аналитика', 'analytics', (string) ob_get_clean(), 'Посещаемость сайтов по журналам nginx: без счётчиков и сторонних сервисов. <a href="?p=help#analytics">Как читать эти цифры</a>');
}

/* ---------- Оповещения ---------- */

function page_alerts(): void
{
    if (!feature_allowed('alerts')) { // оповещения входят в лицензию; проверки доступности сайтов продолжают работать
        $res = license_post(form_post());
        if ($res && feature_allowed('alerts')) {
            header('Location: ?p=alerts');
            exit;
        }
        layout('Оповещения', 'alerts', ($res ? '<p class="' . ($res[0] === 0 ? 'ok-msg' : 'alert') . '">' . e($res[1]) . '</p>' : '')
            . '<section class="panel"><h2>Оповещения в Telegram входят в лицензию</h2><p>Панель сообщает в Telegram об истекающих сертификатах, нехватке места и памяти, перегрузке, упавших службах и сайтах. '
            . 'Лицензия бесплатна для своих сайтов и выдаётся сразу, одной кнопкой.</p></section>' . license_block('?p=alerts'));
        return;
    }
    $labels = [
        'cert' => ['Истекает сертификат', 'три сообщения: за 3 дня, за 1 день и когда сертификат истёк', ''],
        'disk' => ['Заканчивается место на диске', 'порог заполнения', '%'],
        'mem' => ['Заканчивается оперативная память', 'порог заполнения, два замера подряд', '%'],
        'load' => ['Сервер перегружен', 'нагрузка выше числа ядер во столько раз', '×'],
        'site' => ['Сайт не работает', 'две неудачные проверки подряд; сообщение и о восстановлении', ''],
        'service' => ['Упала служба', 'служба работала и остановилась: nginx, Apache, PHP, база данных, почта', ''],
        'queue' => ['Растёт почтовая очередь', 'писем в очереди', 'шт.'],
        'errors' => ['Сайты отдают ошибки', 'ответов 5xx за 5 минут', 'шт.'],
        'traffic' => ['Аномальная активность', 'запросов больше обычного во столько раз', '×'],
        'login' => ['Подбор пароля к панели', 'пять неверных попыток входа подряд', ''],
        'update' => ['Вышла новая версия панели', 'проверка раз в сутки', ''],
    ];
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'connect') {
        $result = helper(['alerts-connect'], (string) json_encode(['token' => trim((string) ($_POST['token'] ?? ''))]));
    } elseif ($op === 'save') {
        $rules = [];
        foreach ($labels as $k => $l) {
            $rules[$k] = ['on' => !empty($_POST['on'][$k]), 'value' => (int) ($_POST['value'][$k] ?? 0)];
        }
        $result = helper(['alerts-save'], (string) json_encode(['enabled' => !empty($_POST['enabled']), 'rules' => $rules,
            'mailboxes' => array_values(array_map('strval', (array) ($_POST['mailboxes'] ?? [])))]));
    }
    if ($result) { // после действия открываем страницу заново, чтобы обновление страницы не повторяло отправку формы
        $_SESSION['flash'] = $result;
        header('Location: ?p=alerts');
        exit;
    }
    if (isset($_SESSION['flash'])) {
        $result = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    $res = helper_json(['alerts-get']);
    ob_start();
    echo form_result($result);
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Оповещения', 'alerts', (string) ob_get_clean());
        return;
    }
    $c = $res['data'];
    $ready = $c['has_token'] && $c['chat_id'] !== '';
    $bot = $c['bot'] !== '' ? '@' . $c['bot'] : 'своего бота';
    $connect = function (string $label, bool $withToken) {
        return '<form class="form" method="post" action="?p=alerts" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="connect">'
            . ($withToken ? '<label>Токен бота<input name="token" type="text" class="masked" required autocomplete="off" spellcheck="false" data-lpignore="true" placeholder="123456789:AAH…" style="max-width:520px"></label>' : '')
            . '<div><button class="btn primary" type="submit">' . $label . '</button></div></form>';
    };
    echo '<section class="panel tg">';
    if ($ready) {
        echo '<div class="tg-head"><span class="badge ' . ($c['enabled'] ? 'ok' : 'none') . '">' . ($c['enabled'] ? 'Подключено' : 'Подключено, оповещения выключены') . '</span><span>' . ($c['bot'] !== '' ? 'Бот <b>' . e($bot) . '</b> пишет в чат <b>' : 'Сообщения приходят в чат <b>')
            . e($c['chat_name'] !== '' ? $c['chat_name'] : $c['chat_id']) . '</b></span></div><p>'
            . action_btn('', 'alerts_test', '', 'Проверочное сообщение', 'Отправить проверочное сообщение', 'В ваш Telegram придёт короткое сообщение от панели.') . ' '
            . action_btn('', 'alerts_run', '', 'Проверить сервер сейчас', 'Проверить сейчас', 'Панель выполнит все включённые проверки и отправит оповещения о новых проблемах.') . '</p>'
            . '<details><summary class="muted">Сменить бота или отключить Telegram</summary><div class="tg-more">' . $connect('Подключить другого бота', true) . '<p>'
            . action_btn('danger', 'alerts_disconnect', '', 'Отключить Telegram', 'Отключить Telegram', 'Панель забудет токен и чат. Правила оповещений сохранятся.') . '</p></div></details>';
    } elseif ($c['has_token']) {
        echo '<h2>Остался один шаг</h2><ol class="steps"><li>Откройте ' . ($c['bot'] !== '' ? '<a href="https://t.me/' . e($c['bot']) . '" target="_blank" rel="noopener"><b>' . e($bot) . '</b></a>' : 'своего бота') . ' в Telegram и нажмите <b>«Запустить»</b> (или напишите ему любое слово).</li>'
            . '<li>Вернитесь сюда и нажмите кнопку ниже. В Telegram придёт проверочное сообщение.</li></ol>' . $connect('Готово, я нажал «Запустить»', false)
            . '<details><summary class="muted">Вставить другой токен</summary><div class="tg-more">' . $connect('Подключить', true) . '</div></details>';
    } else {
        echo '<h2>Подключить Telegram</h2><ol class="steps"><li>В Telegram откройте <a href="https://t.me/BotFather" target="_blank" rel="noopener"><b>@BotFather</b></a>, отправьте <span class="mono">/newbot</span> и придумайте боту имя. В ответ придёт токен.</li>'
            . '<li>Откройте созданного бота и нажмите <b>«Запустить»</b>.</li><li>Вставьте токен сюда и нажмите «Подключить».</li></ol>' . $connect('Подключить', true);
    }
    echo '</section>';

    echo '<form class="panel form wide" method="post" action="?p=alerts" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="save"><h2>О чём сообщать</h2>';
    echo '<label class="check"><input type="checkbox" name="enabled" value="1"' . ($c['enabled'] || !$ready ? ' checked' : '') . ($ready ? '' : ' disabled') . '> <b>Оповещения включены</b>'
        . ($ready ? '' : ' <span class="muted">включатся сами, когда подключите Telegram</span>') . '</label>' . ($ready ? '' : '<input type="hidden" name="enabled" value="1">');
    echo '<table class="rules"><thead><tr><th>Событие</th><th>Порог</th></tr></thead><tbody>';
    foreach ($labels as $k => $l) {
        $r = $c['rules'][$k];
        echo '<tr><td><label class="check"><input type="checkbox" name="on[' . $k . ']" value="1"' . ($r['on'] ? ' checked' : '') . '> <span><b>' . e($l[0]) . '</b><small class="muted">' . e($l[1]) . '</small></span></label></td><td>';
        if (isset($r['value'])) {
            echo '<input type="number" name="value[' . $k . ']" value="' . (int) $r['value'] . '" aria-label="' . e($l[0] . ': ' . $l[1]) . '" style="width:100px"> <span class="muted">' . e($l[2]) . '</span>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    if ($c['all_mailboxes']) {
        echo '<fieldset><legend>Сообщать о новых письмах в ящиках</legend>';
        foreach ($c['all_mailboxes'] as $mb) {
            echo '<label class="check"><input type="checkbox" name="mailboxes[]" value="' . e($mb) . '"' . (in_array($mb, $c['mailboxes'], true) ? ' checked' : '') . '> ' . e($mb) . '</label>';
        }
        echo '<span class="muted">В Telegram приходит отправитель и тема письма, без текста. Проверка раз в 5 минут. Отмечайте только ящики, владельцы которых об этом знают.</span></fieldset>';
    }
    echo '<div class="form-foot"><span class="muted">Проверки выполняются каждые 5 минут.'
        . ($c['last'] ? ' Последняя: ' . date('d.m.Y H:i', (int) $c['last']) . '.' : '') . '</span><button class="btn primary" type="submit">Сохранить</button></div></form>';

    if ($c['last_error'] !== '') {
        echo '<p class="alert">Последнее оповещение не доставлено: ' . e($c['last_error']) . '</p>';
    }
    if ($c['active']) {
        echo '<section class="panel"><h2>Сейчас требует внимания</h2><ul class="list">';
        foreach ($c['active'] as $a) {
            echo '<li><span>' . e($a) . '</span><span class="badge warn">Сообщено</span></li>';
        }
        echo '</ul></section>';
    }
    layout('Оповещения', 'alerts', (string) ob_get_clean(), 'Сообщения в Telegram о проблемах на сервере: истекающие сертификаты, перегрузка, нехватка места, упавшие службы. <a href="?p=help#alerts">Подробнее</a>');
}

/* ---------- Процессы ---------- */

function page_processes(): void
{
    $sort = ($_GET['s'] ?? '') === 'mem' ? 'mem' : 'cpu';
    $list = proc_list($sort);
    $gpus = gpu_stats();
    ob_start();
    echo '<div class="toolbar"><span class="muted grow">Первые 30 процессов. Процессор показан как средняя загрузка одного ядра за время работы процесса.</span><div class="seg" role="group" aria-label="Сортировка">'
        . '<a href="?p=processes&amp;s=cpu"' . ($sort === 'cpu' ? ' class="on" aria-current="true"' : '') . '>По процессору</a>'
        . '<a href="?p=processes&amp;s=mem"' . ($sort === 'mem' ? ' class="on" aria-current="true"' : '') . '>По памяти</a></div><a class="btn" href="?p=processes&amp;s=' . $sort . '">Обновить</a></div>';
    if ($gpus) {
        echo '<div class="stats">';
        foreach ($gpus as $i => $g) {
            echo gauge('Видеокарта' . (count($gpus) > 1 ? ' ' . ($i + 1) : '') . ': ' . $g['name'], $g['util'] / 100, 'видеопамять ' . fmt_bytes($g['mem_used']) . ' из ' . fmt_bytes($g['mem_total']),
                trim(($g['temp'] !== null ? $g['temp'] . ' °C' : '') . ($g['power'] !== null ? ' · ' . round($g['power']) . ' Вт' : ''), ' ·'));
        }
        echo '</div>';
    }
    echo '<section class="panel">';
    if (!$list) {
        echo '<p class="muted">Список процессов получить не удалось.</p>';
    } else {
        echo '<table class="bars"><thead><tr><th>Процесс</th><th>Пользователь</th><th class="num">Процессор</th><th class="num">Память</th><th class="num">Занимает</th><th class="num">Работает</th></tr></thead><tbody>';
        foreach ($list as $p) {
            echo '<tr><td><span class="mono cmd" title="' . e($p['cmd']) . '">' . e(mb_strimwidth($p['cmd'], 0, 90, '…')) . '</span><div class="muted">PID ' . $p['pid'] . '</div></td><td>' . e($p['user']) . '</td>'
                . '<td class="num">' . number_format($p['cpu'], 1, ',', '') . '%</td><td class="num">' . number_format($p['mem'], 1, ',', '') . '%</td><td class="num">' . e(fmt_bytes($p['rss'])) . '</td><td class="num">' . e(fmt_uptime($p['time'])) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    layout('Процессы', 'processes', (string) ob_get_clean(), 'Какие программы сейчас нагружают процессор и занимают память.');
}

/* ---------- Быстрый поиск ---------- */

function search_index(): array
{
    // [название, где находится, адрес, страница для проверки прав, слова для поиска]
    $entries = [
        ['Сайты', 'Сайты', '?p=domains', 'domains', 'домены витрина список сайтов снимки превью страница сайта'],
        ['SSL-сертификаты', 'Сайты', '?p=ssl', 'ssl', 'сертификаты продлить выпустить https ssl letsencrypt срок истекает'],
        ['Новый сайт', 'Сайты', '?p=newsite', 'newsite', 'создать добавить домен php статический прокси'],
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
        ['Блокировки адресов', 'Безопасность', '?p=security&t=bans', 'security', 'fail2ban бан разблокировать подбор пароля ssh'],
        ['Проверка сайтов на вирусы', 'Безопасность', '?p=scan', 'scan', 'антивирус вредоносный код malware шелл взлом карантин заражён'],
        ['Обновление панели', 'Настройки', '?p=settings#update', 'users', 'версия обновить update'],
        ['Адрес панели: домен и HTTPS', 'Настройки', '?p=settings#domain', 'users', 'свой домен ssl сертификат панели порт'],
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

/* ---------- Настройки панели ---------- */

/** Блок «Скорость панели»: какие страницы открывались дольше 3 секунд и что именно их задержало. */
function perf_block(): string
{
    $names = ['session' => 'ожидание другого запроса', 'hub-request' => 'связь с dewiar.pro', 'github' => 'запрос к GitHub', 'sites' => 'чтение настроек сайтов',
        'security' => 'проверка обновлений системы', 'sec-audit' => 'проверка защиты сервера', 'sec-status' => 'проверка защиты сервера', 'panel-update-check' => 'проверка новой версии панели',
        'analytics' => 'разбор журналов посещений', 'sitecheck' => 'история доступности', 'mail' => 'почтовая очередь', 'overview' => 'сбор показателей сервера', 'services' => 'состояние служб'];
    $rows = perf_read(15);
    $h = '<section class="panel" id="speed"><h2>Скорость панели</h2>';
    if (!$rows) {
        return $h . '<p class="muted">За последние две недели ни одна страница не открывалась дольше 3 секунд.</p></section>';
    }
    $titles = [];
    foreach (nav_groups() as $grp) {
        foreach ($grp[3] as $id => $name) {
            $titles[$id] = $grp[0] === $name ? $name : $grp[0] . ' → ' . $name;
        }
    }
    $h .= '<p class="muted">Страницы, которые открывались дольше 3 секунд, и на что ушло время. Если панель тормозит, приложите этот список к сообщению об ошибке: он попадает в диагностику сам.</p>'
        . '<table><thead><tr><th>Когда</th><th>Страница</th><th>Сколько</th><th>На что ушло время</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $parts = [];
        $known = 0.0;
        foreach ((array) $r[4] as $x) {
            $parts[] = e($names[$x[0]] ?? 'помощник: ' . $x[0]) . ' — <b>' . number_format((float) $x[1], 1, ',', ' ') . ' с</b>';
            $known += (float) $x[1];
        }
        if ((float) $r[3] - $known >= 1) {
            $parts[] = 'остальное — ' . number_format((float) $r[3] - $known, 1, ',', ' ') . ' с';
        }
        $h .= '<tr><td style="white-space:nowrap">' . date('d.m H:i', (int) $r[0]) . '</td><td>' . e($titles[(string) $r[1]] ?? (string) $r[1]) . '</td><td style="white-space:nowrap"><b>' . number_format((float) $r[3], 1, ',', ' ') . ' с</b></td><td>'
            . implode('<br>', $parts) . '</td></tr>';
    }
    return $h . '</tbody></table><form method="post" action="?p=settings#speed" style="margin-top:14px">' . csrf_field() . '<input type="hidden" name="op" value="perf_clear"><button class="btn" type="submit">Очистить список</button></form></section>';
}

function page_settings(): void
{
    $result = null;
    $op = form_post();
    $me = current_user();
    $base = ['totp' => $me['totp']];
    $admin = can('admin');
    if (in_array($op, ['domain_set', 'domain_off'], true) && !$admin) {
        $op = null;
    }
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'perf_clear' && can('admin')) {
        @unlink(perf_file());
        $result = [0, 'Журнал медленных страниц очищен.'];
    } elseif (strpos((string) $op, 'license_') === 0 && can('admin')) {
        $result = license_post($op);
    } elseif ($op === 'domain_set') {
        @set_time_limit(600);
        $result = helper(['panel-domain-set', trim((string) ($_POST['domain'] ?? ''))]);
    } elseif ($op === 'domain_off') {
        $result = helper(['panel-domain-off']);
    } elseif ($op === 'totp_start') {
        $_SESSION['totp_new'] = base32_secret();
    } elseif ($op === 'totp_enable') {
        $secret = (string) ($_SESSION['totp_new'] ?? '');
        if ($secret === '' || !totp_verify($secret, (string) ($_POST['code'] ?? ''))) {
            $result = [1, 'Код не подошёл. Проверьте, что ключ введён в приложение без ошибок и время на телефоне установлено автоматически.'];
        } else {
            $result = helper(['user-totp', $me['login']], $secret);
            if ($result[0] === 0) {
                unset($_SESSION['totp_new']);
                $base['totp'] = $secret;
            }
        }
    } elseif ($op === 'totp_off') {
        if (empty($base['totp']) || !totp_verify((string) $base['totp'], (string) ($_POST['code'] ?? ''))) {
            $result = [1, 'Для отключения введите действующий код из приложения.'];
        } else {
            $result = helper(['user-totp', $me['login']], '');
            if ($result[0] === 0) {
                unset($base['totp']);
            }
        }
    }
    $info = helper_json(['panel-info']);
    $domain = (string) ($info['data']['domain'] ?? '');
    $listen = (string) ($info['data']['listen'] ?? '');
    ob_start();
    echo form_result($result);

    if ($admin) {
    $pu = helper_json_cached(['panel-update-check'], 21600);
    $latest = $pu['data']['latest'] ?? null;
    echo '<section class="panel" id="update"><h2>Обновление панели</h2>';
    if (!$latest) {
        echo '<p>Установлена версия <b>' . e(DSP_VERSION) . '</b>. <span class="muted">Узнать последнюю версию не удалось: нет доступа к github.com.</span></p>';
    } elseif (version_compare($latest, DSP_VERSION, '>')) {
        echo '<p>Установлена версия <b>' . e(DSP_VERSION) . '</b>, доступна <b>' . e($latest) . '</b> <span class="badge warn">Есть обновление</span></p>';
    } else {
        echo '<p>Установлена версия <b>' . e(DSP_VERSION) . '</b> <span class="badge ok">Последняя</span></p>';
    }
    $newer = $latest && version_compare($latest, DSP_VERSION, '>');
    $updText = 'Панель загрузит последнюю версию и перезапустится. Сайты не затрагиваются, логин, пароль и настройки сохраняются. Страница обновится сама, когда всё будет готово.';
    if (!feature_allowed('updates')) {
        echo '<p class="muted">Обновления входят в лицензию. Введите ключ ниже, в блоке «Лицензия».</p>';
        $newer = false;
    }
    echo '<p>' . ($newer ? action_btn('primary', 'panel_update', '', 'Обновить панель до ' . $latest, 'Обновление панели', $updText) . ' ' : '')
        . action_btn('', 'panel_check', '', 'Проверить наличие обновлений', 'Проверить обновления панели', 'Панель узнает номер последней версии. Ничего не устанавливается.')
        . '</p><p class="muted">Панель сама проверяет новые версии раз в 6 часов и пишет о них на главной странице. Терминал для обновления не нужен.</p>'
        . ($newer ? '' : '<details><summary class="muted" style="cursor:pointer">Панель работает со сбоями?</summary><p style="margin-top:12px">'
            . action_btn('', 'panel_update', '', 'Установить текущую версию заново', 'Переустановка панели', $updText) . '</p></details>') . '</section>';

    echo license_block('?p=settings');

    echo '<section class="panel" id="domain"><h2>Адрес панели</h2>';
    if ($domain !== '') {
        echo '<p>Панель открывается по адресу <a href="https://' . e($domain) . '"><b>https://' . e($domain) . '</b></a> <span class="badge ok">HTTPS включён</span></p>'
            . '<p class="muted">Внутри вашей сети продолжает работать и прежний адрес: http://' . e($listen) . '. Сертификат продлевается автоматически.</p>'
            . '<form method="post" action="?p=settings">' . csrf_field() . '<input type="hidden" name="op" value="domain_off"><button class="btn danger" type="submit">Отключить доступ по домену</button></form>';
    } else {
        echo '<p>Сейчас панель открывается по адресу <b>http://' . e($listen) . '</b> <span class="badge warn">Без шифрования</span></p>'
            . '<p class="muted">Чтобы открывать её по своему имени с HTTPS: создайте у регистратора A-запись на внешний адрес сервера, подождите 5–30 минут и введите имя ниже. Панель сама получит сертификат.</p>'
            . '<form method="post" action="?p=settings" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="domain_set">'
            . '<label>Домен для панели <input name="domain" required placeholder="panel.example.com" style="width:300px"></label><button class="btn primary" type="submit">Подключить и включить HTTPS</button></form>'
            . '<p class="muted">Займёт до минуты. Если что-то не получится, настройки вернутся к прежним.</p>';
    }
    echo '</section>';

    } // конец блоков администратора

    echo '<section class="panel" id="totp"><h2>Двухфакторный вход для ' . e($me['login']) . '</h2>';
    if (!empty($base['totp'])) {
        echo '<p>При входе запрашивается код из приложения. <span class="badge ok">Включён</span></p>'
            . '<form method="post" action="?p=settings#totp" class="inline" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="totp_off">'
            . '<label>Код из приложения <input name="code" inputmode="numeric" required placeholder="6 цифр" style="width:140px"></label><button class="btn danger" type="submit">Выключить</button></form>'
            . '<p class="muted">Если телефон потерян: в терминале сервера выполните <span class="mono">dewiar-panel 2fa-off</span></p>';
    } elseif (!empty($_SESSION['totp_new'])) {
        $sec = (string) $_SESSION['totp_new'];
        echo '<ol class="steps"><li>Откройте на телефоне приложение для кодов: Google Authenticator, Яндекс Ключ, Aegis или похожее.</li>'
            . '<li>Выберите «Добавить аккаунт», затем «Ввести ключ вручную». Название — любое, например Dewiar Panel. Тип — по времени.</li>'
            . '<li>Введите ключ:<div class="secret">' . e(implode(' ', str_split($sec, 4))) . '</div></li>'
            . '<li>Введите сюда шесть цифр, которые покажет приложение:</li></ol>'
            . '<form method="post" action="?p=settings#totp" class="inline" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="totp_enable">'
            . '<label>Код из приложения <input name="code" inputmode="numeric" required autofocus placeholder="6 цифр" style="width:140px"></label><button class="btn primary" type="submit">Подтвердить и включить</button></form>';
    } else {
        echo '<p>Сейчас для входа достаточно пароля. <span class="badge ' . ($domain !== '' ? 'bad' : 'warn') . '">Выключен</span></p>'
            . '<p class="muted">С двухфакторным входом, кроме пароля, нужен код из приложения на телефоне. Украденного пароля для входа будет недостаточно.'
            . ($domain !== '' ? ' <b>Панель доступна из интернета, включите его.</b>' : '') . '</p>'
            . '<form method="post" action="?p=settings#totp">' . csrf_field() . '<input type="hidden" name="op" value="totp_start"><button class="btn primary" type="submit">Настроить двухфакторный вход</button></form>';
    }
    echo '</section>';

    if (!$admin) {
        layout('Настройки', 'settings', (string) ob_get_clean(), 'Защита вашего входа в панель.');
        return;
    }
    echo perf_block();

    echo '<section class="panel" id="audit"><h2>Журнал действий</h2>';
    $log = audit_read(100);
    if (!$log) {
        echo '<p class="muted">Записей пока нет.</p>';
    } else {
        echo '<table><thead><tr><th>Когда</th><th>Кто</th><th>Откуда</th><th>Действие</th><th>Итог</th></tr></thead><tbody>';
        foreach ($log as $r) {
            echo '<tr><td>' . date('d.m.Y H:i', (int) $r[0]) . '</td><td>' . e($r[1]) . '</td><td class="mono">' . e($r[2]) . '</td><td>' . e($r[3]) . ($r[4] !== '' ? ' <span class="muted">' . e($r[4]) . '</span>' : '') . '</td><td>'
                . ($r[5] === null ? '<span class="muted">—</span>' : ($r[5] ? '<span class="badge ok">Выполнено</span>' : '<span class="badge bad">Ошибка</span>')) . '</td></tr>';
        }
        echo '</tbody></table><p class="muted" style="margin-top:12px">Показаны последние 100 записей.</p>';
    }
    echo '</section>';
    layout('Настройки', 'settings', (string) ob_get_clean(), 'Адрес панели, защита входа и журнал действий. <a href="?p=help#access">Подробнее</a>');
}

/* ---------- Безопасность: проверка защиты ---------- */

/** Пункты проверки: [состояние, заголовок, пояснение, кнопка или ссылка (HTML), метка]. */
function sec_checks(array $a, array $vuln): array
{
    $c = [];
    [$vb, $vw] = $vuln ? security_counts($vuln) : [0, 0];
    $c[] = [$vb ? 'bad' : ($vw ? 'warn' : 'ok'), 'Уязвимости nginx, Apache и PHP',
        $vb ? "Уязвимых компонентов: $vb. Обновите их или примените защитные меры." : ($vw ? "Компонентов, требующих проверки: $vw." : 'Известных уязвимостей в установленных версиях нет.'),
        ($vb || $vw) ? '<a class="btn" href="?p=security&amp;t=vuln">Посмотреть</a>' : '', 'vuln'];
    $c[] = [$a['sec_updates'] > 0 ? 'bad' : 'ok', 'Обновления безопасности системы',
        $a['sec_updates'] > 0 ? 'Ждут установки: ' . (int) $a['sec_updates'] . '. В них исправления известных уязвимостей.' : 'Все обновления безопасности установлены.',
        $a['sec_updates'] > 0 ? '<a class="btn" href="?p=security&amp;t=vuln">К обновлениям</a>' : '', 'upd'];
    $c[] = [$a['autoupd'] ? 'ok' : 'warn', 'Автоустановка обновлений безопасности',
        $a['autoupd'] ? 'Система сама ставит исправления безопасности раз в сутки.' : 'Выключена: исправления появляются на сервере только когда вы ставите их вручную.',
        (!$a['autoupd'] && $a['apt']) ? action_btn('primary', 'sec_autoupd_on', '', 'Включить', 'Включить автоустановку', 'Система будет сама ставить обновления безопасности раз в сутки. Обычные обновления останутся ручными.') : '', 'auto'];
    $risky = $a['plan']['close'];
    $fwOn = $a['fw']['active'];
    $c[] = [$fwOn ? 'ok' : ($risky ? 'bad' : 'warn'), 'Файрвол',
        $fwOn ? 'Включён: снаружи доступны только разрешённые порты.' : 'Выключен: снаружи доступен любой порт, который слушает сервер.',
        $fwOn ? '' : '<a class="btn primary" href="?p=security&amp;t=fw">Настроить</a>', 'fw'];
    if ($risky) {
        $names = implode(', ', array_map(function ($p) {
            return $p['name'] . ' (' . $p['port'] . ')';
        }, $risky));
        $c[] = [$fwOn ? 'ok' : 'bad', 'Базы данных не видны снаружи',
            $fwOn ? "Файрвол закрывает: $names." : "Принимают подключения с любых адресов: $names. Базам данных доступ из интернета не нужен, их подбирают и взламывают в первую очередь.",
            $fwOn ? '' : '<a class="btn" href="?p=security&amp;t=fw">Закрыть файрволом</a>', 'db'];
    }
    $fails = (int) $a['ssh_fail']['count'];
    $c[] = [$a['f2b']['active'] ? 'ok' : ($fails > 100 ? 'bad' : 'warn'), 'Защита от подбора паролей',
        $a['f2b']['active'] ? 'fail2ban работает: адреса, подбирающие пароль, блокируются.' : 'Не установлена. За сутки неудачных попыток входа по SSH: ' . $fails . '.',
        $a['f2b']['active'] ? '<a class="btn" href="?p=security&amp;t=bans">Блокировки</a>' : ($a['apt'] ? action_btn('primary', 'sec_f2b_on', '', 'Включить', 'Включить защиту от подбора', 'Будет установлен fail2ban. После 5 неудачных попыток входа по SSH за 10 минут адрес блокируется на час.') : ''), 'f2b'];
    if ($a['ssh']['installed']) {
        $rootPw = $a['ssh']['root'] === 'yes' && $a['ssh']['password'] !== 'no';
        $c[] = [$rootPw ? 'warn' : 'ok', 'Вход root по SSH',
            $rootPw ? 'Разрешён вход root по паролю: это главная цель подбора. Создайте ключ SSH и укажите в /etc/ssh/sshd_config строку PermitRootLogin prohibit-password, затем выполните systemctl reload ssh. Сначала убедитесь, что вход по ключу работает.'
                : 'Вход root по паролю запрещён' . ($a['ssh']['root'] === 'no' ? ' полностью.' : ', допускается только по ключу.'), '', 'sshroot'];
        $c[] = [$a['ssh']['password'] === 'no' ? 'ok' : 'none', 'Вход по SSH только по ключам',
            $a['ssh']['password'] === 'no' ? 'Парольный вход выключен, подобрать пароль невозможно.' : 'Парольный вход разрешён. Это допустимо при включённой защите от подбора, но ключи надёжнее.', '', 'sshpw'];
    }
    if ($a['uid0'] || $a['nopass']) {
        $c[] = ['bad', 'Подозрительные учётные записи',
            ($a['uid0'] ? 'Права администратора, кроме root, имеют: ' . implode(', ', $a['uid0']) . '. ' : '') . ($a['nopass'] ? 'Без пароля: ' . implode(', ', $a['nopass']) . '. ' : '') . 'Если вы не создавали их сами, сервер мог быть взломан.', '', 'users'];
    } else {
        $c[] = ['ok', 'Учётные записи', 'Лишних администраторов и записей без пароля нет.', '', 'users'];
    }
    $c[] = [$a['reboot'] ? 'warn' : 'ok', 'Перезагрузка после обновлений',
        $a['reboot'] ? 'Установлено обновление ядра или системных библиотек. Оно начнёт действовать после перезагрузки сервера.' : 'Не требуется.',
        $a['reboot'] ? '<a class="btn" href="?p=services">К перезагрузке</a>' : '', 'reboot'];
    if ($a['panel_https']) {
        $c[] = [$a['panel_2fa'] ? 'ok' : 'bad', 'Вход в панель', $a['panel_2fa'] ? 'Панель работает по HTTPS, включён двухфакторный вход.' : 'Панель доступна из интернета, но защищена только паролем.',
            $a['panel_2fa'] ? '' : '<a class="btn primary" href="?p=settings#totp">Включить 2FA</a>', 'panel'];
    } else {
        $c[] = [$a['panel_2fa'] ? 'ok' : 'none', 'Вход в панель', $a['panel_2fa'] ? 'Включён двухфакторный вход.' : 'Панель открывается по HTTP и рассчитана на локальную сеть. Для доступа из интернета подключите домен с HTTPS и двухфакторный вход.',
            $a['panel_2fa'] ? '' : '<a class="btn" href="?p=settings">Настройки</a>', 'panel'];
    }
    return $c;
}

function page_security_check(): void
{
    $aud = helper_json(['sec-audit']);
    $vuln = helper_json_cached(['security'], 600);
    ob_start();
    echo sec_tabs('');
    if (isset($aud['error'])) {
        echo '<p class="alert">' . nl2br(e($aud['error'])) . '</p>';
        layout('Безопасность', 'security', (string) ob_get_clean());
        return;
    }
    $a = $aud['data'];
    $checks = sec_checks($a, $vuln['data'] ?? []);
    $cnt = ['ok' => 0, 'warn' => 0, 'bad' => 0, 'none' => 0];
    foreach ($checks as $ch) {
        $cnt[$ch[0]]++;
    }
    $scored = $cnt['ok'] + $cnt['warn'] + $cnt['bad'];
    $ratio = $scored ? ($cnt['ok'] + 0.5 * $cnt['warn']) / $scored : 0;
    $pct = (int) round($ratio * 100);
    $cls = $cnt['bad'] ? 'bad' : ($cnt['warn'] ? 'warn' : 'ok');
    $verdict = $cnt['bad'] ? 'Есть серьёзные пробелы' : ($cnt['warn'] ? 'Защита неполная' : 'Сервер защищён');
    $len = 2 * M_PI * 52;
    echo '<section class="panel score"><svg viewBox="0 0 130 130" aria-hidden="true"><circle class="track" cx="65" cy="65" r="52"/><circle class="arc ' . $cls . '" cx="65" cy="65" r="52" stroke-dasharray="'
        . round($len * $ratio, 1) . ' ' . round($len, 1) . '" transform="rotate(-90 65 65)"/><text x="65" y="73" text-anchor="middle">' . $pct . '</text></svg>'
        . '<div><h2>' . $verdict . '</h2><p>Оценка защиты: <b>' . $pct . ' из 100</b>. В порядке: <b>' . $cnt['ok'] . '</b>, стоит улучшить: <b>' . $cnt['warn'] . '</b>, требует действий: <b>' . $cnt['bad'] . '</b>.</p>'
        . '<p class="muted">Панель проверяет обновления, файрвол, открытые порты, защиту от подбора паролей, вход по SSH и учётные записи. Начните с пунктов, отмеченных красным.</p></div></section>';
    $order = ['bad' => 0, 'warn' => 1, 'none' => 2, 'ok' => 3];
    usort($checks, function ($x, $y) use ($order) {
        return $order[$x[0]] <=> $order[$y[0]];
    });
    $labels = ['ok' => 'В порядке', 'warn' => 'Стоит улучшить', 'bad' => 'Требует действий', 'none' => 'К сведению'];
    echo '<section class="panel"><ul class="checks">';
    foreach ($checks as $ch) {
        echo '<li><span class="badge ' . $ch[0] . '">' . $labels[$ch[0]] . '</span><div><b>' . e($ch[1]) . '</b><p>' . e($ch[2]) . '</p></div><div class="check-act">' . $ch[3] . (in_array($ch[0], ['bad', 'warn'], true) ? ' ' . ai_ask_btn('Проверка защиты в панели показывает пункт «' . $ch[1] . '»: ' . $ch[2]
            . ' Проверь на сервере, как обстоят дела на самом деле, объясни простыми словами, чем это грозит, и предложи по шагам, как исправить. Менять что-либо только после моего подтверждения.') : '') . '</div></li>';
    }
    echo '</ul></section>';
    $f = $a['ssh_fail'];
    echo '<section class="panel"><h2>Попытки подбора пароля по SSH за сутки: ' . number_format((float) $f['count'], 0, ',', ' ') . '</h2>';
    if ($f['top']) {
        echo '<table class="bars"><tbody>';
        $max = max(1, max(array_column($f['top'], 1)));
        foreach ($f['top'] as $r) {
            echo '<tr><td class="mono">' . e($r[0]) . '</td><td class="num">' . (int) $r[1] . '</td><td class="barcell"><div class="sizebar wide"><i style="width:' . max(2, (int) round($r[1] / $max * 100)) . '%"></i></div></td></tr>';
        }
        echo '</tbody></table><p class="muted" style="margin-top:12px">Такие попытки идут на любой сервер в интернете. Опасны они только при слабом пароле и без защиты от подбора.</p>';
    } else {
        echo '<p class="muted">Попыток не зафиксировано.</p>';
    }
    echo '</section>';
    layout('Безопасность', 'security', (string) ob_get_clean(), 'Насколько сервер защищён и что стоит сделать в первую очередь. <a href="?p=help#protect">Что проверяется</a>');
}

function page_security_fw(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'allow') {
        $result = helper(['sec-fw-allow', preg_replace('/\s+/', '', (string) ($_POST['port'] ?? '')) . '/' . (($_POST['proto'] ?? '') === 'udp' ? 'udp' : 'tcp')]);
    }
    $aud = helper_json(['sec-audit']);
    ob_start();
    echo sec_tabs('fw') . form_result($result);
    if (isset($aud['error'])) {
        echo '<p class="alert">' . nl2br(e($aud['error'])) . '</p>';
        layout('Безопасность', 'security-fw', (string) ob_get_clean());
        return;
    }
    $a = $aud['data'];
    $fw = $a['fw'];
    $fmt = function (array $ps): string {
        return implode(', ', array_map(function ($p) {
            return $p['port'] . '/' . $p['proto'] . ($p['proc'] !== '' ? ' (' . $p['proc'] . ')' : '');
        }, $ps));
    };
    if ($fw['active'] && $fw['pending']) {
        echo '<section class="panel advice warn"><h2>Подтвердите, что всё работает</h2><p>Файрвол включён. Проверьте, что сайты открываются и вы по-прежнему подключаетесь по SSH. Если не подтвердить в течение 3 минут, файрвол выключится сам.</p><p>'
            . action_btn('primary', 'sec_fw_confirm', '', 'Подтвердить, всё работает', 'Оставить файрвол включённым', 'Автоматическое выключение будет отменено, файрвол останется включённым.') . '</p></section>';
    }
    echo '<section class="panel"><h2>Файрвол <span class="badge ' . ($fw['active'] ? 'ok">Включён' : 'warn">Выключен') . '</span></h2>';
    if (!$fw['active']) {
        if (!$fw['tool'] && !$a['apt']) {
            echo '<p>На этом сервере не найден ufw, и панель не может установить его сама. Установите ufw средствами системы и обновите страницу.</p>';
        } else {
            echo '<p>При включении панель оставит открытыми порты, которые сейчас используются, и закроет всё остальное.</p><dl class="plan"><dt>Останутся открыты</dt><dd class="mono">' . e($fmt($a['plan']['allow'])) . '</dd>';
            if ($a['plan']['close']) {
                echo '<dt>Будут закрыты снаружи</dt><dd class="mono">' . e(implode(', ', array_map(function ($p) {
                    return $p['port'] . ' (' . $p['name'] . ')';
                }, $a['plan']['close']))) . '</dd>';
            }
            echo '</dl><p>' . action_btn('primary', 'sec_fw_on', '', 'Включить файрвол', 'Включить файрвол', 'Панель откроет используемые порты и закроет остальные. После включения у вас будет 3 минуты, чтобы подтвердить, что всё работает. Без подтверждения файрвол выключится сам, доступ к серверу вы не потеряете.')
                . '</p><p class="muted">Сайты на самом сервере продолжат обращаться к базам данных: закрывается только доступ снаружи.</p>';
        }
    } else {
        echo '<table><thead><tr><th>Порт или служба</th><th>Правило</th><th>Откуда</th><th></th></tr></thead><tbody>';
        foreach ($fw['rules'] as $r) {
            $simple = preg_match('~^\d{1,5}/(tcp|udp)$~', $r['to']) && $r['action'] === 'ALLOW' && stripos($r['from'], 'Anywhere') === 0 && strpos($r['from'], 'v6') === false;
            echo '<tr><td class="mono">' . e($r['to']) . '</td><td><span class="badge ' . ($r['action'] === 'ALLOW' ? 'ok">Разрешён' : 'none">Закрыт') . '</span></td><td>' . e(str_replace('Anywhere', 'отовсюду', $r['from'])) . '</td><td class="right">'
                . ($simple ? action_btn('', 'sec_fw_delete', $r['to'], 'Закрыть', 'Закрыть порт ' . $r['to'], 'Разрешение для порта ' . $r['to'] . ' будет удалено, снаружи он станет недоступен.') : '') . '</td></tr>';
        }
        echo '</tbody></table><form method="post" action="?p=security&amp;t=fw" class="inline" style="margin-top:18px">' . csrf_field() . '<input type="hidden" name="op" value="allow">'
            . '<label>Открыть порт <input name="port" inputmode="numeric" pattern="[0-9]{1,5}" required placeholder="8080" style="width:110px"></label><label>Протокол <select name="proto"><option>tcp</option><option>udp</option></select></label>'
            . '<button class="btn primary" type="submit">Открыть</button></form><p>'
            . action_btn('danger', 'sec_fw_off', '', 'Выключить файрвол', 'Выключить файрвол', 'Все порты сервера снова станут доступны снаружи. Правила сохранятся и вернутся при включении.') . '</p>';
    }
    echo '</section><section class="panel"><h2>Что сервер слушает</h2><table><thead><tr><th>Порт</th><th>Программа</th><th>Принимает с</th><th>Оценка</th></tr></thead><tbody>';
    foreach ($a['ports'] as $p) {
        $risk = $p['proto'] === 'tcp' && in_array($p['port'], [3306, 5432, 6379, 11211, 27017, 9200, 2375, 5984], true);
        echo '<tr><td class="mono">' . (int) $p['port'] . '/' . e($p['proto']) . '</td><td>' . e($p['proc'] !== '' ? $p['proc'] : '—') . '</td><td>' . e($p['addr']) . '</td><td>'
            . ($risk ? ($fw['active'] ? '<span class="badge ok">Закрыт файрволом</span>' : '<span class="badge bad">Не должен быть открыт</span> ' . ai_ask_btn('На сервере порт ' . (int) $p['port'] . ' (' . $p['proc'] . ') принимает подключения с адреса «' . $p['addr'] . '», файрвол выключен. Проверь, действительно ли он доступен не только самому серверу, кому он нужен, и предложи, как закрыть его безопасно: настройкой самой программы или файрволом. Менять что-либо только после моего подтверждения.', 'small')) : '<span class="muted">обычный</span>') . '</td></tr>';
    }
    echo '</tbody></table><p class="muted" style="margin-top:12px">Показаны порты, доступные не только самому серверу. Если сервер стоит за роутером, снаружи видны лишь те из них, что проброшены на роутере.</p></section>';
    layout('Безопасность', 'security-fw', (string) ob_get_clean(), 'Файрвол закрывает снаружи всё, кроме нужных портов. <a href="?p=help#protect">Как это работает и чем страхуется</a>');
}

function page_security_bans(): void
{
    $aud = helper_json(['sec-audit']);
    ob_start();
    echo sec_tabs('bans');
    if (isset($aud['error'])) {
        echo '<p class="alert">' . nl2br(e($aud['error'])) . '</p>';
        layout('Безопасность', 'security-bans', (string) ob_get_clean());
        return;
    }
    $f = $aud['data']['f2b'];
    if (!$f['active']) {
        echo '<section class="panel"><h2>Защита от подбора паролей <span class="badge warn">' . ($f['installed'] ? 'Остановлена' : 'Не установлена') . '</span></h2>'
            . '<p>fail2ban следит за журналом входов и на час блокирует адрес, с которого 5 раз подряд ввели неверный пароль SSH.</p><p>'
            . ($aud['data']['apt'] ? action_btn('primary', 'sec_f2b_on', '', 'Включить защиту', 'Включить защиту от подбора', 'Будет установлен и запущен fail2ban с защитой входа по SSH.') : 'Установите пакет fail2ban средствами системы.') . '</p></section>';
    } else {
        foreach ($f['jails'] as $j) {
            echo '<section class="panel"><h2>' . e($j['name'] === 'sshd' ? 'Вход по SSH' : $j['name']) . ' <span class="badge ok">Защищён</span></h2><p>Заблокировано сейчас: <b>' . (int) $j['banned'] . '</b>, всего за время работы: <b>' . (int) $j['total'] . '</b>.</p>';
            if ($j['ips']) {
                echo '<table><tbody>';
                foreach ($j['ips'] as $ip) {
                    echo '<tr><td class="mono">' . e($ip) . '</td><td class="right">' . action_btn('', 'sec_f2b_unban', $ip, 'Разблокировать', 'Разблокировать ' . $ip, 'Адрес ' . $ip . ' снова сможет подключаться к серверу.') . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="muted">Заблокированных адресов сейчас нет.</p>';
            }
            echo '</section>';
        }
        echo '<p class="muted">Если вы сами несколько раз ошиблись паролем и не можете подключиться по SSH, найдите здесь свой адрес и разблокируйте его.</p>';
    }
    layout('Безопасность', 'security-bans', (string) ob_get_clean(), 'Адреса, заблокированные за подбор пароля. <a href="?p=help#protect">Подробнее</a>');
}
