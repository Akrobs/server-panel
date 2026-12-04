<?php
declare(strict_types=1);

/**
 * Действия панели: кнопки страниц отправляют сюда имя действия, панель передаёт его помощнику с правами root.
 * Имя действия из запроса никогда не попадает в команду напрямую: выполняется только то, что есть в api_actions().
 */

/** Действия, доступные только администратору (остальные — с роли «Менеджер»). */
const API_ADMIN_ONLY = '/^(service_|reboot|panel_|sec_|cron_|docker_|user_|alerts_|scan_|ai_|mail_autoclean|shot_setup|dbtool_|screen_|own_|nodes_|site_adopt|site_sandbox)/';

/** Действия, после которых сбрасываются и тяжёлые кеши (безопасность, обновления, нагрузка). */
const API_HEAVY_RESET = '/^(sec_|panel_|service_|reboot|docker_|user_|screen_)/';

/** Действие страницы => команда помощника. $arg — единственный параметр действия (домен, имя службы и т. п.). */
/** Действия, доступные владельцу сайта. Аргумент каждого — домен, и он должен быть среди сайтов этого человека. */
const API_SITE_OWNER = ['ssl_issue' => true, 'site_backup' => true];

function api_actions(string $arg): array
{
    return [
        'ssl_issue' => ['ssl-issue', $arg],
        'site_backup' => ['backup-site', $arg],
        'ssl_force' => ['ssl-issue', $arg, 'force'],
        'ssl_dns_start' => ['ssl-dns-start', $arg],
        'ssl_dns_finish' => ['ssl-dns-finish', $arg],
        'service_restart' => ['service-restart', $arg],
        'service_stop' => ['service-stop', $arg],
        'service_start' => ['service-start', $arg],
        'service_reload' => ['service-reload', $arg],
        'reboot' => ['reboot'],
        'db_dump' => ['db-dump', $arg],
        'dump_delete' => ['dump-delete', $arg],
        'site_delete' => ['site-delete', $arg],
        'site_isolate' => ['site-isolate', $arg], // закрыть каталог сайта от соседей, своя временная папка; с проверкой и откатом
        'site_log_on' => ['site-log-on', $arg],   // включить журнал посещений, выключенный в настройках nginx
        'site_restore' => ['site-restore', $arg], // вернуть сайт, убранный кнопкой «Удалить сайт»
        'site_purge' => ['site-purge', $arg],     // стереть сохранённые настройки удалённого сайта
        'backup_start' => ['backup-start'],
        'backup_delete' => ['backup-delete', $arg],
        'db_restore' => ['db-restore', $arg],
        'cron_delete' => ['cron-delete', $arg],
        'ftp_delete' => ['ftp-delete', $arg],
        'mail_flush' => ['mail-flush'],
        'mail_clear_frozen' => ['mail-clear-frozen'],
        'screen_block' => ['screen-block', $arg, client_ip()], // блокировка атакующего с «Экрана» (адрес или подсеть)
        'screen_trust' => ['screen-trust', $arg],     // отметить адрес своим: в тревогу не попадает
        'screen_untrust' => ['screen-untrust', $arg],
        'screen_unblock' => ['screen-unblock', $arg], // снять блокировку, поставленную с «Экрана»
        'git_deploy' => ['git-deploy', $arg],
        'git_deploy_force' => ['git-deploy', $arg, 'force'],
        'git_remove' => ['git-remove', $arg],
        'scan_start' => ['scan-start'],
        'scan_quarantine' => ['scan-quarantine', $arg],
        'scan_restore' => ['scan-restore', $arg],
        'scan_purge' => ['scan-purge', $arg],
        'sitecheck_run' => ['sitecheck-run'],
        'own_delete' => ['own-delete', $arg],
        'site_adopt_undo' => ['adopt-undo', $arg],
        'site_sandbox_on' => ['sandbox-on', $arg], // запрет запуска программ из PHP сайта; с проверкой и откатом
        'site_sandbox_off' => ['sandbox-off', $arg],
        'alerts_digest' => ['alerts-digest'],
        'nodes_delete' => ['nodes-delete', $arg],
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
        'sec_cs_unban' => ['sec-cs-unban', $arg],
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
}

/** Обрабатывает запрос ?p=api и завершает работу. */
function api_handle(string $method): void
{
    header('Content-Type: application/json; charset=utf-8');
    if ($method !== 'POST' || !csrf_ok()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'log' => 'Запрос отклонён: обновите страницу и повторите']);
        exit;
    }
    @set_time_limit(600);
    $action = (string) ($_POST['action'] ?? '');
    $arg = (string) ($_POST['arg'] ?? '');
    // Владелец сайта: только действия из короткого списка и только со своим сайтом
    $own = can_site() && isset(API_SITE_OWNER[$action]) && in_array($arg, my_sites(), true) && ($action !== 'ssl_issue' || site_ssl_self($arg));
    if (!$own && !can(preg_match(API_ADMIN_ONLY, $action) ? 'admin' : 'manager')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'log' => 'У вашей роли нет прав на это действие.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    session_write_close();
    $map = api_actions($arg);
    if ($action === 'panel_update' && !feature_allowed('updates')) {
        echo json_encode(['ok' => false, 'log' => 'Обновления входят в лицензию. Введите ключ в «Настройках», блок «Лицензия».'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (isset($map[$action])) {
        [$rc, $out] = helper($map[$action]);
        cache_clear((bool) preg_match(API_HEAVY_RESET, $action));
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
