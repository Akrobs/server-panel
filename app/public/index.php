<?php
declare(strict_types=1);

/**
 * Dewiar Server Panel — единая точка входа.
 * Порядок работы: вход → проверка прав → действие (?p=api) или показ раздела (lib/routes.php).
 * Страницы лежат в lib/pages_*.php, общая рамка и меню — в lib/ui.php, справка — в lib/help.php.
 */

// Библиотеки панели. Порядок не важен: файлы только объявляют функции и константы.
foreach (['app', 'icons', 'charts', 'license', 'feedback', 'ai', 'widget', 'files', 'ui', 'routes', 'api', 'help', 'changelog', 'tools', 'geo', 'worldmap', 'pages_overview', 'pages_screen', 'pages_snapshot', 'statusapi', 'pages_nodes', 'pages_map', 'pages_incidents', 'pages_adopt', 'pages_sites', 'pages_data', 'pages_server', 'pages_security', 'pages_settings'] as $lib) {
    require __DIR__ . '/../lib/' . $lib . '.php';
}

sys_timezone_apply(); // время в панели — по часам сервера

// API состояния (/api/v1/…): программы ходят по ключу, без сессии и куки. Подробности в lib/statusapi.php.
$apiPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
if (strpos($apiPath, '/api/v1/') === 0 || $apiPath === '/api/v1') {
    status_api($apiPath);
    exit;
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'"); // data: в картинках нужен снимку страницы для сообщения об ошибке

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
if ($page === 'forgot') { // забытый пароль: страница открыта без входа
    route_forgot($method);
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

/* ---------- Права по ролям ---------- */

if ($page !== 'api' && !can(PAGE_ROLE[$page] ?? 'viewer')) {
    http_response_code(403);
    layout('Нет доступа', '', '<p class="alert">У вашей роли нет доступа к этому разделу. Обратитесь к администратору панели.</p>');
    exit;
}
if ($method === 'POST' && !can('manager') && !in_array($page, ['logout', 'settings', 'api', 'feedback', 'theme', 'news'], true) && !(in_array($page, ['files', 'site'], true) && can_site())) {
    http_response_code(403);
    layout('Только просмотр', '', '<p class="alert">Ваша роль позволяет только просматривать. Изменения может вносить менеджер или администратор.</p>');
    exit;
}

/* ---------- Действие или страница ---------- */

if ($page === 'api') {
    api_handle($method);
    exit;
}
route_run($page);
