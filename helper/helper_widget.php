<?php
/**
 * ИИ-виджет для сайтов: включение и выключение. Работает от root, но сам на вопросы посетителей не отвечает:
 * это делает отдельная служба от пользователя без прав (папка widget). Здесь только то, чему нужны права:
 * создать службу, добавить сайту адрес /dewiar-ai/ в nginx, передать службе копию настроек ИИ.
 *
 * Пока виджет не включён ни для одного сайта, на сервере нет ни службы, ни пользователя, ни изменений в nginx.
 */
declare(strict_types=1);

const WIDGET_DATA = '/var/lib/dewiar-widget';
const WIDGET_NGX  = '/etc/dewiar-panel/widget';
const WIDGET_CODE = '/opt/dewiar-panel/widget';
const WIDGET_USER = 'dewiar-widget';
const WIDGET_UNIT = '/etc/systemd/system/dewiar-widget.service';
const WIDGET_PORT = 18893;

function widget_dir(string $domain): string
{
    return WIDGET_DATA . '/sites/' . $domain;
}

/** Сайт из настроек nginx или ошибка. */
function widget_site(string $domain): array
{
    $domain = strtolower($domain);
    $sites = load_sites(false);
    if (!isset($sites[$domain]) || $domain[0] === '*') {
        fail('Домен не найден в конфигурации nginx');
    }
    return $sites[$domain];
}

function widget_cfg(string $domain): array
{
    $c = json_decode((string) @file_get_contents(widget_dir($domain) . '/config.json'), true);
    return (is_array($c) ? $c : []) + ['on' => false, 'title' => 'Помощник сайта', 'greeting' => 'Здравствуйте! Задайте вопрос о сайте, я отвечу по его материалам.', 'color' => '#0c7c72', 'side' => 'right',
        'limit_day' => 300, 'contact' => '', 'extra' => '', 'max_pages' => 150, 'skip' => '', 'avatar' => ''];
}

/** Права на папку данных: писать в неё может только служба виджета. */
function widget_own(string $path): void
{
    if (function_exists('posix_getpwnam') && posix_getpwnam(WIDGET_USER)) {
        run(['chown', '-R', WIDGET_USER . ':' . WIDGET_USER, $path], $o);
    }
}

function widget_cfg_write(string $domain, array $c, array $site): void
{
    $ssl = $site['ssl'] && $site['cert'];
    $ip = '127.0.0.1';
    foreach ((array) ($site['listens'] ?? []) as $l) { // сайт слушает конкретный адрес сервера: сканер обращается по нему
        if ($l[1] === (bool) $ssl && preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', (string) $l[0], $m)) {
            $ip = $m[1];
            break;
        }
    }
    $names = array_values(array_filter((array) $site['names'], function ($n) {
        return $n !== '' && $n[0] !== '*';
    }));
    $c = ['names' => $names, 'scheme' => $ssl ? 'https' : 'http', 'ip' => $ip, 'port' => $ssl ? 443 : 80] + $c;
    $dir = widget_dir($domain);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    file_put_contents("$dir/config.json", json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    widget_own(WIDGET_DATA);
}

/** Копия настроек ИИ для службы виджета: ей нужен ключ, чтобы спрашивать модель. Вызывается и при смене настроек ИИ. */
function widget_sync_ai(bool $force = false): void
{
    if (!$force && !is_file(WIDGET_DATA . '/ai.json')) {
        return; // виджет ни разу не включали: копия ключа никому не нужна
    }
    $c = ai_cfg();
    $f = WIDGET_DATA . '/ai.json';
    file_put_contents($f, json_encode(['type' => AI_PROVIDERS[$c['provider']][2] ?? 'openai', 'base' => (string) $c['base'], 'key' => (string) $c['key'], 'model' => ai_model_parse((string) $c['model'])[0], 'extra' => ai_model_parse((string) $c['model'])[1], 'proxy' => (string) $c['proxy'],
        'own' => ai_custom((string) $c['provider'])], // свой сервер: в формате Anthropic ключ передаётся двумя заголовками
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    chmod($f, 0600);
    widget_own($f);
}

function widget_alive(): bool
{
    $ctx = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
    return trim((string) @file_get_contents('http://127.0.0.1:' . WIDGET_PORT . '/ping', false, $ctx)) === 'ok';
}

/** Создаёт пользователя и службу виджета, если их ещё нет, и убеждается, что служба отвечает. */
function widget_service_up(): void
{
    if (!is_dir(WIDGET_CODE)) {
        fail('Файлы виджета не установлены. Обновите панель: «Настройки» → «Обновление панели».');
    }
    if (function_exists('posix_getpwnam') && !posix_getpwnam(WIDGET_USER)) {
        if (run(['useradd', '--system', '--home-dir', WIDGET_DATA, '--shell', '/usr/sbin/nologin', WIDGET_USER], $out) !== 0) {
            fail("Не удалось создать пользователя для службы виджета:\n" . trim((string) $out));
        }
    }
    if (!is_dir(WIDGET_DATA . '/sites')) {
        mkdir(WIDGET_DATA . '/sites', 0750, true);
    }
    chmod(WIDGET_DATA, 0750);
    widget_own(WIDGET_DATA);
    widget_sync_ai(true);
    $unit = "[Unit]\nDescription=Dewiar Server Panel: ИИ-виджет для сайтов\nAfter=network.target\n\n[Service]\nUser=" . WIDGET_USER . "\nGroup=" . WIDGET_USER . "\nEnvironment=PHP_CLI_SERVER_WORKERS=6\n"
        . 'ExecStart=' . PHP_BINARY . ' -d display_errors=0 -d log_errors=1 -d memory_limit=128M -d post_max_size=64K -d upload_max_filesize=1K -S 127.0.0.1:' . WIDGET_PORT . ' ' . WIDGET_CODE . "/server.php\n"
        . "Restart=on-failure\nRestartSec=3\nNoNewPrivileges=yes\nProtectSystem=full\nProtectHome=yes\nPrivateTmp=yes\n\n[Install]\nWantedBy=multi-user.target\n";
    if ((string) @file_get_contents(WIDGET_UNIT) !== $unit) {
        file_put_contents(WIDGET_UNIT, $unit);
        run(['systemctl', 'daemon-reload'], $o);
        run(['systemctl', 'restart', 'dewiar-widget'], $o);
    }
    run(['systemctl', 'enable', '--now', 'dewiar-widget'], $out);
    for ($i = 0; $i < 12 && !widget_alive(); $i++) {
        usleep(400000);
    }
    if (!widget_alive()) {
        run(['journalctl', '-u', 'dewiar-widget', '-n', '12', '--no-pager', '-o', 'cat'], $log);
        fail("Служба виджета не запустилась, сайт не изменён.\n" . mb_substr(trim((string) $out . "\n" . (string) $log), -900));
    }
}

/** Выключает службу, когда виджет не включён ни на одном сайте: лишнего на сервере не работает. */
function widget_service_gc(): void
{
    foreach (glob(WIDGET_DATA . '/sites/*/config.json') ?: [] as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        if (!empty($c['on'])) {
            return;
        }
    }
    run(['systemctl', 'disable', '--now', 'dewiar-widget'], $o);
}

function widget_ngx_file(string $domain): string
{
    return WIDGET_NGX . "/$domain.conf";
}

function widget_include_line(string $domain): string
{
    return 'include ' . widget_ngx_file($domain) . '; # dewiar-widget';
}

/**
 * Добавляет или убирает у сайта адрес /dewiar-ai/. В файлах сайта меняется одна строка include после server_name.
 * Прежние файлы сохраняются; если nginx не принимает настройки, всё возвращается как было.
 */
function widget_nginx(string $domain, array $site, bool $on): void
{
    $line = widget_include_line($domain);
    $conf = widget_ngx_file($domain);
    $hadConf = is_file($conf) ? (string) file_get_contents($conf) : null;
    $changed = [];
    foreach ((array) $site['files'] as $file) {
        $old = (string) @file_get_contents($file);
        if ($old === '') {
            continue;
        }
        // сначала убираем прежнюю строку, если она была
        $new = (string) preg_replace('~^[ \t]*include[ \t]+' . preg_quote($conf, '~') . ';[^\n]*\n~m', '', $old);
        if ($on) {
            $new = (string) preg_replace_callback('~^([ \t]*)server_name[ \t]+([^;]+);[^\n]*\n~m', function ($m) use ($domain, $line) {
                $names = preg_split('/\s+/', strtolower(trim($m[2]))) ?: [];
                return in_array($domain, $names, true) ? $m[0] . $m[1] . $line . "\n" : $m[0];
            }, $new);
        }
        if ($new !== $old) {
            $changed[$file] = $old;
            if (!is_dir(CONF_BAK)) {
                mkdir(CONF_BAK, 0700, true);
            }
            file_put_contents(CONF_BAK . '/' . trim(str_replace('/', '_', $file), '_') . '.' . date('Ymd-His'), $old);
            file_put_contents($file, $new);
        }
    }
    if ($on && !$changed && strpos(implode("\n", array_map(function ($f) {
        return (string) @file_get_contents($f);
    }, (array) $site['files'])), $line) === false) {
        widget_service_gc();
        fail('Не удалось найти в настройках nginx строку server_name с именем ' . $domain . '. Сайт не изменён.');
    }
    if ($on) {
        if (!is_dir(WIDGET_NGX)) {
            mkdir(WIDGET_NGX, 0755, true);
        }
        file_put_contents($conf, "# Dewiar Server Panel: ИИ-виджет сайта $domain. Создано автоматически, меняйте в панели.\n"
            . "location ^~ /dewiar-ai/ {\n    proxy_pass http://127.0.0.1:" . WIDGET_PORT . "/;\n    proxy_http_version 1.1;\n    proxy_set_header Host \$host;\n"
            . "    proxy_set_header X-Widget-Site \"$domain\";\n    proxy_set_header X-Real-IP \$remote_addr;\n    proxy_set_header Connection \"\";\n"
            . "    proxy_connect_timeout 5s;\n    proxy_read_timeout 120s;\n    client_max_body_size 32k;\n}\n");
    }
    $err = nginx_test_reload();
    if ($err !== null) { // возвращаем всё как было
        foreach ($changed as $file => $old) {
            file_put_contents($file, $old);
        }
        if ($hadConf === null) {
            @unlink($conf);
        } else {
            file_put_contents($conf, $hadConf);
        }
        nginx_test_reload();
        if ($on) {
            widget_service_gc();
        }
        fail("nginx не принял настройки виджета, всё возвращено как было, сайты работают как раньше:\n" . trim($err));
    }
    if (!$on) {
        @unlink($conf);
    }
}

/** Запускает сканирование сайта отдельной задачей от пользователя без прав. */
function widget_scan(string $domain): void
{
    $dir = widget_dir($domain);
    file_put_contents("$dir/status.json", json_encode(['state' => 'running', 'pages' => 0, 'chunks' => 0, 'started' => time(), 'time' => time(), 'error' => '']));
    widget_own($dir);
    $cmd = [PHP_BINARY, '-d', 'memory_limit=512M', WIDGET_CODE . '/crawl.php', $domain];
    $hasUser = function_exists('posix_getpwnam') && posix_getpwnam(WIDGET_USER);
    $rc = $hasUser ? run(array_merge(['systemd-run', '--no-block', '--collect', '--unit', 'dewiar-widget-scan-' . substr(md5($domain), 0, 8) . '-' . time(),
        '--uid=' . WIDGET_USER, '--gid=' . WIDGET_USER, '--property=NoNewPrivileges=yes', '--property=ProtectHome=yes'], $cmd), $out) : 1;
    if ($rc !== 0) { // без systemd: обычный фоновый запуск
        $pre = $hasUser ? 'runuser -u ' . escapeshellarg(WIDGET_USER) . ' -- ' : '';
        run(['sh', '-c', 'nohup ' . $pre . implode(' ', array_map('escapeshellarg', $cmd)) . ' >/dev/null 2>&1 &'], $out);
    }
}

function widget_state(string $domain): array
{
    $dir = widget_dir($domain);
    $status = json_decode((string) @file_get_contents("$dir/status.json"), true);
    if (is_array($status) && ($status['state'] ?? '') === 'running' && time() - (int) ($status['time'] ?? 0) > 1200) {
        $status['state'] = 'error'; // сканер давно молчит: считаем, что он остановился
        $status['error'] = 'Сканирование прервалось. Запустите его ещё раз.';
    }
    $usage = json_decode((string) @file_get_contents("$dir/usage.json"), true);
    $today = is_array($usage) && ($usage['day'] ?? '') === date('Y-m-d') ? (int) ($usage['n'] ?? 0) : 0;
    $hasIndex = is_file("$dir/index.json");
    return ['status' => is_array($status) ? $status : null, 'today' => $today, 'indexed' => $hasIndex ? (int) filemtime("$dir/index.json") : 0,
        'error' => is_array($usage) && time() - (int) ($usage['error_time'] ?? 0) < 86400 ? (string) ($usage['error'] ?? '') : '', 'error_time' => is_array($usage) ? (int) ($usage['error_time'] ?? 0) : 0];
}

function widget_save(string $domain): void
{
    $site = widget_site($domain);
    $domain = $site['domain'];
    $in = stdin_json();
    $c = widget_cfg($domain);
    $text = function ($v, int $max): string {
        return mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', is_string($v) ? $v : '')), 0, $max);
    };
    $c['title'] = $text($in['title'] ?? '', 60) ?: 'Помощник сайта';
    $c['greeting'] = $text($in['greeting'] ?? '', 300) ?: 'Здравствуйте! Задайте вопрос о сайте.';
    $c['color'] = preg_match('/^#[0-9a-f]{6}$/i', (string) ($in['color'] ?? '')) ? strtolower((string) $in['color']) : '#0c7c72';
    $c['side'] = ($in['side'] ?? '') === 'left' ? 'left' : 'right';
    // Образ помощника: строка точек, которую собрал браузер администратора из картинки. Сама картинка на сервер не попадает.
    $c['avatar'] = preg_match('/^[A-Za-z0-9_-](?:[A-Za-z0-9_-]{3}){12,1200}$/', (string) ($in['avatar'] ?? '')) ? (string) $in['avatar'] : '';
    $c['limit_day'] = max(10, min(100000, (int) ($in['limit_day'] ?? 300)));
    $c['max_pages'] = max(5, min(500, (int) ($in['max_pages'] ?? 150)));
    $c['contact'] = $text($in['contact'] ?? '', 200);
    $c['skip'] = $text($in['skip'] ?? '', 500);
    $rescan = $text($in['extra'] ?? '', 60000) !== $c['extra'] || $c['skip'] !== widget_cfg($domain)['skip'] || $c['max_pages'] !== (int) widget_cfg($domain)['max_pages'];
    $c['extra'] = $text($in['extra'] ?? '', 60000);
    widget_cfg_write($domain, $c, $site);
    echo "Настройки виджета сохранены.\n";
    if ($rescan && !empty($c['on'])) {
        widget_scan($domain);
        echo "Материалы изменились: сайт сканируется заново, это займёт несколько минут.\n";
    }
}

function widget_on(string $domain): void
{
    $site = widget_site($domain);
    $domain = $site['domain'];
    $ai = ai_cfg();
    if ($ai['base'] === '' || $ai['model'] === '') {
        fail('Сначала подключите ИИ: раздел «ИИ-помощник» → «Подключение». Виджет отвечает той же моделью.');
    }
    if (function_exists('license_allows') && !license_allows('ai')) {
        fail('ИИ-виджет входит в лицензию. Проверьте её в «Настройках», блок «Лицензия».');
    }
    widget_service_up(); // если служба не запустится, до настроек сайта дело не дойдёт
    $c = widget_cfg($domain);
    widget_cfg_write($domain, $c, $site);
    widget_nginx($domain, $site, true); // при ошибке nginx всё возвращается и виджет остаётся выключенным
    $c['on'] = true;
    widget_cfg_write($domain, $c, $site);
    echo "Виджет включён. Сайту добавлен адрес /dewiar-ai/, остальные настройки сайта не тронуты.\n";
    widget_scan($domain);
    echo "Сайт сканируется: через несколько минут виджет сможет отвечать по его страницам.\n";
}

function widget_off(string $domain): void
{
    $site = widget_site($domain);
    $domain = $site['domain'];
    widget_nginx($domain, $site, false);
    $c = widget_cfg($domain);
    $c['on'] = false;
    widget_cfg_write($domain, $c, $site);
    widget_service_gc();
    echo "Виджет выключен, адрес /dewiar-ai/ у сайта убран. Настройки и индекс сохранены на случай, если включите снова.\n";
}

/** Раз в неделю индекс включённых сайтов обновляется сам. Вызывается из регулярной проверки панели. */
function widget_schedule(): void
{
    foreach (glob(WIDGET_DATA . '/sites/*/config.json') ?: [] as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        $dir = dirname($f);
        $domain = basename($dir);
        $st = widget_state($domain);
        if (!empty($c['on']) && ($st['status']['state'] ?? '') !== 'running' && time() - max($st['indexed'], (int) ($st['status']['time'] ?? 0)) > 7 * 86400) {
            widget_scan($domain);
            return; // по одному сайту за проход
        }
    }
}

function widget_dispatch(string $cmd, array $argv): bool
{
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $domain = strtolower((string) ($argv[2] ?? ''));
    switch ($cmd) {
        case 'widget-list':
            $out = [];
            foreach (load_sites(false) as $d => $s) {
                if ($d[0] === '*') {
                    continue;
                }
                $c = widget_cfg((string) $d);
                $st = widget_state((string) $d);
                $out[] = ['domain' => $d, 'on' => !empty($c['on']), 'state' => $st['status']['state'] ?? '', 'pages' => (int) ($st['status']['pages'] ?? 0), 'today' => $st['today'], 'indexed' => $st['indexed'], 'error' => $st['error']];
            }
            $ai = ai_cfg();
            echo json_encode(['ai' => $ai['base'] !== '' && $ai['model'] !== '', 'model' => (string) $ai['model'], 'sites' => $out], $json);
            return true;
        case 'widget-get':
            $site = widget_site($domain);
            $domain = $site['domain'];
            $log = [];
            foreach (array_slice(array_reverse(array_filter(explode("\n", (string) @file_get_contents(widget_dir($domain) . '/log.jsonl')))), 0, 40) as $line) {
                $r = json_decode($line, true);
                if (is_array($r)) {
                    $log[] = $r;
                }
            }
            $ai = ai_cfg();
            echo json_encode(['domain' => $domain, 'ssl' => (bool) ($site['ssl'] && $site['cert']), 'cfg' => widget_cfg($domain), 'ai' => $ai['base'] !== '' && $ai['model'] !== '', 'model' => (string) $ai['model'],
                'service' => is_file(WIDGET_UNIT) ? widget_alive() : null, 'log' => $log] + widget_state($domain), $json);
            return true;
        case 'widget-save':
            widget_save($domain);
            return true;
        case 'widget-on':
            widget_on($domain);
            return true;
        case 'widget-off':
            widget_off($domain);
            return true;
        case 'widget-scan':
            $site = widget_site($domain);
            if (empty(widget_cfg($site['domain'])['on'])) {
                fail('Сначала включите виджет для этого сайта.');
            }
            widget_cfg_write($site['domain'], widget_cfg($site['domain']), $site); // имена и адрес сайта могли измениться
            widget_scan($site['domain']);
            echo "Сканирование запущено. Обычно оно занимает несколько минут.\n";
            return true;
    }
    return false;
}
