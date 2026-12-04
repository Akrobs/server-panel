<?php
declare(strict_types=1);

/**
 * Карта панели: какой раздел что показывает, кому он доступен и какая статья справки к нему относится.
 * Новый раздел добавляется здесь: строка в routes(), роль в PAGE_ROLE и, если есть, статья в PAGE_HELP.
 */

/** Раздел панели => статья справки, которую открывает кнопка «?» у заголовка. */
const PAGE_HELP = ['overview' => 'overview', 'tools' => 'tools', 'ai' => 'ai', 'ai-setup' => 'ai', 'widget' => 'widget', 'domains' => 'sitepage', 'ssl' => 'ssl', 'newsite' => 'newsite', 'config' => 'editor', 'apps' => 'apps', 'git' => 'git',
    'site' => 'sitepage', 'files' => 'files', 'components' => 'components', 'analytics' => 'analytics', 'checks' => 'checks', 'incidents' => 'incidents', 'adopt' => 'adopt', 'dns' => 'dnshelp', 'ftp' => 'ftp', 'databases' => 'db', 'backups' => 'backups', 'mail' => 'mail', 'services' => 'services',
    'processes' => 'processes', 'cron' => 'cron', 'docker' => 'docker', 'security' => 'protect', 'security-vuln' => 'vuln', 'security-fw' => 'firewall', 'security-bans' => 'bans', 'security-iso' => 'isolation', 'snapshot' => 'snapshot',
    'scan' => 'scan', 'settings' => 'access', 'alerts' => 'alerts', 'users' => 'users', 'apikeys' => 'api', 'servers' => 'servers', 'feedback' => 'feedback'];

/** Раздел панели => наименьшая роль, которой он открыт. Разделы, которых здесь нет, открыты с роли «Наблюдатель». */
const PAGE_ROLE = ['help' => 'site', 'theme' => 'site', 'news' => 'site', 'tools' => 'manager', 'tool' => 'manager', 'domains' => 'site', 'site' => 'site', 'files' => 'site', 'shot' => 'site', 'settings' => 'site', 'fbpoll' => 'site', 'newsite' => 'manager', 'config' => 'manager', 'apps' => 'manager', 'git' => 'manager', 'ftp' => 'manager', 'download' => 'manager',
    'bdownload' => 'site', 'ai' => 'admin', 'widget' => 'admin', 'components' => 'admin', 'security' => 'admin', 'scan' => 'admin', 'alerts' => 'admin', 'cron' => 'admin', 'docker' => 'admin', 'users' => 'admin', 'apikeys' => 'admin', 'servers' => 'admin', 'adopt' => 'admin', 'screen' => 'admin', 'wavatar' => 'admin', 'snapshot' => 'admin'];

/** Раздел панели => функция, которая его показывает. Неизвестный раздел открывает главную страницу. */
function routes(): array
{
    return [
        'domains' => 'page_domains',
        'ssl' => 'page_ssl',
        'newsite' => 'page_newsite',
        'databases' => 'page_databases',
        'services' => 'page_services',
        'security' => 'page_security',
        'settings' => 'page_settings',
        'apps' => 'page_apps',
        'git' => 'page_git',
        'checks' => 'page_checks',
        'incidents' => 'page_incidents',
        'adopt' => 'page_adopt',
        'scan' => 'page_scan',
        'docker' => 'page_docker',
        'users' => 'page_users',
        'apikeys' => 'page_apikeys',
        'servers' => 'page_servers',
        'analytics' => 'page_analytics',
        'alerts' => 'page_alerts',
        'site' => 'page_site_view',
        'shot' => 'page_shot',
        'feedback' => 'page_feedback',
        'ai' => 'page_ai',
        'widget' => 'page_widget',
        'files' => 'page_files',
        'components' => 'page_components',
        'processes' => 'page_processes',
        'backups' => 'page_backups',
        'cron' => 'page_cron',
        'ftp' => 'page_ftp',
        'mail' => 'page_mail',
        'dns' => 'page_dns',
        'help' => 'page_help',
        'config' => 'route_config',
        'download' => 'route_download',
        'bdownload' => 'route_bdownload',
        'ping' => 'route_ping',
        'fbpoll' => 'route_fbpoll',
        'screen' => 'route_screen',
        'snapshot' => 'route_snapshot',
        'wavatar' => 'route_wavatar',
        'theme' => 'route_theme',
        'news' => 'route_news',
        'tools' => 'page_tools',
        'tool' => 'route_tool',
    ];
}

/** Показывает раздел по его имени из адреса (?p=...). */
function route_run(string $page): void
{
    (routes()[$page] ?? 'page_overview')();
}

/** Редактор настроек сайта: домен приходит в адресе. */
function route_config(): void
{
    page_site((string) ($_GET['d'] ?? ''));
}

/** Скачивание копии базы данных. */
function route_download(): void
{
    download_dump((string) ($_GET['f'] ?? ''));
}

/** Скачивание файла из резервной копии. */
function route_bdownload(): void
{
    download_backup((string) ($_GET['id'] ?? ''), (string) ($_GET['f'] ?? ''));
}

/** Номер версии: страница обновления ждёт по нему, когда панель перезапустится. */
function route_ping(): void
{
    header('Content-Type: application/json');
    echo json_encode(['version' => DSP_VERSION]);
}

/** Вызывается страницей в фоне: проверяет, не ответил ли разработчик. */
function route_fbpoll(): void
{
    header('Content-Type: application/json');
    license_check();
    $n = fb_unread(true, !empty($_GET['now']));
    echo json_encode(['unread' => $n, 'changed' => (int) ($GLOBALS['fb_changed'] ?? 0)]);
}

/** Смена темы оформления: кнопка в меню и блок «Оформление» в настройках. После сохранения возвращает на ту же страницу. */
function route_theme(): void
{
    $back = (string) ($_POST['back'] ?? '');
    if (!preg_match('/^\?p=[a-z0-9-]+(&[a-z0-9_]+=[\w.%:@+-]*)*(#[a-z0-9-]+)?$/i', $back) || strlen($back) > 200 || strpos($back, '?p=theme') === 0) {
        $back = '?p=settings#look';
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && csrf_ok()) {
        ui_theme_save((string) ($_POST['theme'] ?? ''));
    }
    header('Location: ' . $back);
}

/** Окно «Что нового» закрыто: запоминаем версию, чтобы не показывать его этому пользователю повторно. */
function route_news(): void
{
    header('Content-Type: application/json');
    $ok = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && csrf_ok() && ui_pref_save('seen', DSP_VERSION);
    echo json_encode(['ok' => $ok]);
}
