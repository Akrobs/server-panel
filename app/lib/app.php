<?php
declare(strict_types=1);

define('DSP_VERSION', trim((string) @file_get_contents(__DIR__ . '/../VERSION')) ?: (trim((string) @file_get_contents(__DIR__ . '/../../VERSION')) ?: 'dev'));

function cfg(): array
{
    static $c = null;
    if ($c === null) {
        $path = getenv('DEWIAR_CONFIG') ?: '/etc/dewiar-panel/config.php';
        if (!is_file($path)) {
            http_response_code(500);
            exit('Нет файла конфигурации. Запустите install.sh');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true); // настройки меняет помощник, читаем всегда свежие
        }
        $c = require $path;
        $c += [
            'data_dir' => '/var/lib/dewiar-panel',
            'helper_cmd' => ['sudo', '-n', '/usr/local/sbin/dewiar-helper'],
        ];
    }
    return $c;
}

function e($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Вызов привилегированного помощника. Возвращает [код, вывод]. */
/* ---------- Учёт времени: что задержало страницу ---------- */

/** Запоминает, сколько секунд заняла операция. В журнал попадают только медленные страницы. */
function perf_add(string $what, float $sec): void
{
    $GLOBALS['perf'][] = [$what, round($sec, 2)];
}

function perf_file(): string
{
    return cfg()['data_dir'] . '/slow.log';
}

/** Вызывается в конце запроса: страницы дольше 3 секунд записываются с разбивкой, на что ушло время. */
function perf_finish(): void
{
    $total = microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    $page = (string) ($_GET['p'] ?? 'overview');
    if ($total < 3 || in_array($page, ['api', 'download', 'bdownload', 'fbpoll', 'shot', 'tool'], true) || isset($_GET['do'])) {
        return; // действия и скачивания длятся долго по своей природе
    }
    $parts = array_values(array_filter((array) ($GLOBALS['perf'] ?? []), function ($x) {
        return $x[1] >= 0.3;
    }));
    usort($parts, function ($a, $b) {
        return $b[1] <=> $a[1];
    });
    $f = perf_file();
    if (is_file($f) && filesize($f) > 200000) { // оставляем свежую половину
        @file_put_contents($f, substr((string) file_get_contents($f), -100000), LOCK_EX);
    }
    @file_put_contents($f, json_encode([time(), preg_replace('/[^a-z0-9_\-]/i', '', $page . (isset($_GET['t']) ? '-' . $_GET['t'] : '')), $_SERVER['REQUEST_METHOD'] ?? 'GET', round($total, 1), array_slice($parts, 0, 6)],
        JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

/** Последние медленные открытия страниц: [время, страница, метод, секунд, [[операция, секунд], …]]. */
function perf_read(int $limit = 20): array
{
    $out = [];
    foreach (array_reverse(array_filter(explode("\n", (string) @file_get_contents(perf_file())))) as $line) {
        $r = json_decode($line, true);
        if (is_array($r) && count($r) >= 5 && time() - (int) $r[0] < 14 * 86400) {
            $out[] = $r;
            if (count($out) >= $limit) {
                break;
            }
        }
    }
    return $out;
}

function helper(array $args, ?string $stdin = null): array
{
    $perfStart = microtime(true);
    $cmd = array_merge(cfg()['helper_cmd'], $args);
    $in = $stdin === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'];
    $p = @proc_open($cmd, [0 => $in, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        return [127, 'Не удалось запустить помощник панели'];
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($p);
    perf_add((string) ($args[0] ?? ''), microtime(true) - $perfStart);
    return [$rc, trim($out . ($err !== '' ? "\n" . $err : ''))];
}

/** Запрос к GitHub за маленьким файлом настроек. Сначала строго по IPv4: на серверах с неработающим IPv6 обычный запрос зависает. */
function github_raw(string $name): string
{
    $t = microtime(true);
    $raw = false;
    foreach ([['socket' => ['bindto' => '0:0']], []] as $extra) {
        $raw = @file_get_contents('https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/' . $name, false, stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true]] + $extra));
        if ($raw !== false) {
            break;
        }
    }
    perf_add('github', microtime(true) - $t);
    return trim((string) $raw);
}

function helper_json(array $args): array
{
    [$rc, $out] = helper($args);
    $data = json_decode($out, true);
    if ($rc !== 0 || !is_array($data)) {
        return ['error' => $out !== '' ? $out : 'Помощник вернул пустой ответ'];
    }
    return ['data' => $data];
}

/** Ответ помощника с кешем на $ttl секунд (для тяжёлых проверок на главной). */
function helper_json_cached(array $args, int $ttl): array
{
    $file = cfg()['data_dir'] . '/cache-' . preg_replace('/[^a-z0-9]+/', '-', implode('-', $args)) . '.json';
    if (is_file($file) && time() - filemtime($file) < $ttl) {
        $d = json_decode((string) file_get_contents($file), true);
        if (is_array($d)) {
            return ['data' => $d];
        }
    }
    $res = helper_json($args);
    if (isset($res['data'])) {
        @file_put_contents($file, json_encode($res['data']), LOCK_EX);
    }
    return $res;
}

/**
 * Сброс кеша после действия. Тяжёлые проверки (безопасность, обновления системы) сбрасываются только
 * когда действие могло их изменить ($all): иначе после любой кнопки главная страница считала их заново.
 */
function cache_clear(bool $all = true): void
{
    foreach (glob(cfg()['data_dir'] . '/cache-*.json') ?: [] as $f) {
        if ($all || !preg_match('~/cache-(security|sec-audit|panel-update-check|usage-info)\.json$~', $f)) {
            @unlink($f);
        }
    }
}

/** Состояние версии PHP относительно исправлений от 19.11.2026: [класс, подпись, пояснение]. */
function php_state(array $p): array
{
    $fixed = ['8.2' => '8.2.36', '8.3' => '8.3.37', '8.4' => '8.4.28', '8.5' => '8.5.13'];
    $v = $p['version'];
    $br = implode('.', array_slice(explode('.', $v), 0, 2));
    if ($p['backport']) {
        return ['ok', 'Исправлена', 'Исправление перенесено в пакет дистрибутива (есть в журнале изменений).'];
    }
    if (version_compare($br, '8.6', '>=') || (isset($fixed[$br]) && version_compare($v, $fixed[$br], '>='))) {
        return ['ok', 'Исправлена', 'Версия не ниже исправленной.'];
    }
    if (!empty($p['unit']) && isset($p['used']) && !$p['used']) { // служба остановлена и сайтов у неё нет: снаружи до неё не добраться
        return ['none', 'Не используется', 'Служба этой версии остановлена и ни один сайт не обслуживает: через сайты она недоступна.'
            . (!empty($p['enabled']) ? ' Автозапуск включён: при загрузке сервера она пытается стартовать впустую.' : ' Автозапуск отключён.')];
    }
    if (preg_match('/ubuntu\.com|debian\.org/i', (string) ($p['origin'] ?? ''))) {
        return ['warn', 'Проверьте обновления', 'Пакет сопровождает дистрибутив: исправления он получает без смены номера версии. Упоминания этой уязвимости в журнале пакета пока нет. Нажмите «Проверить обновления» ниже и установите их, когда появятся.'];
    }
    if (!isset($fixed[$br])) {
        return ['bad', 'Не поддерживается', '<b>Ветка ' . e($br) . ' снята с поддержки</b>: разработчики PHP исправлений для неё не выпускают. Переводите сайты на 8.3 или новее.'];
    }
    return ['bad', 'Уязвима', 'Нужна версия ' . $fixed[$br] . ' или новее.'];
}

/** Состояние службы: [класс, подпись]. Выключенная намеренно служба не считается неисправной. */
function svc_state(array $sv): array
{
    if (in_array($sv['active'], ['active', 'activating', 'reloading'], true)) {
        return ['ok', 'Работает'];
    }
    return $sv['enabled'] === 'enabled' ? ['bad', 'Остановлена'] : ['none', 'Выключена'];
}

function run_plain(array $cmd): string
{
    $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) {
        return '';
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($p);
    return $out;
}

/** Видеокарты NVIDIA через nvidia-smi: загрузка, память, температура. Пустой список, если карт нет. */
function gpu_stats(): array
{
    $bin = null;
    foreach (['/usr/bin/nvidia-smi', '/usr/local/bin/nvidia-smi'] as $b) {
        if (is_executable($b)) {
            $bin = $b;
            break;
        }
    }
    if (!$bin) {
        return [];
    }
    $out = run_plain([$bin, '--query-gpu=name,utilization.gpu,memory.used,memory.total,temperature.gpu,power.draw', '--format=csv,noheader,nounits']);
    $gpus = [];
    foreach (explode("\n", trim($out)) as $line) {
        $c = array_map('trim', explode(',', $line));
        if (count($c) >= 5 && is_numeric($c[3]) && (float) $c[3] > 0) {
            $gpus[] = ['name' => $c[0], 'util' => (float) $c[1], 'mem_used' => (float) $c[2] * 1048576, 'mem_total' => (float) $c[3] * 1048576,
                'temp' => is_numeric($c[4]) ? (int) $c[4] : null, 'power' => is_numeric($c[5] ?? '') ? (float) $c[5] : null];
        }
    }
    return $gpus;
}

/** Температура процессора в градусах, если датчик доступен. */
function cpu_temp(): ?int
{
    foreach (glob('/sys/class/hwmon/hwmon*') ?: [] as $h) {
        $name = trim((string) @file_get_contents("$h/name"));
        if (in_array($name, ['coretemp', 'k10temp', 'zenpower', 'cpu_thermal'], true) && is_readable("$h/temp1_input")) {
            return (int) round((int) file_get_contents("$h/temp1_input") / 1000);
        }
    }
    foreach (glob('/sys/class/thermal/thermal_zone*') ?: [] as $z) {
        $type = trim((string) @file_get_contents("$z/type"));
        if (in_array($type, ['x86_pkg_temp', 'cpu-thermal', 'cpu_thermal', 'acpitz'], true) && is_readable("$z/temp")) {
            $t = (int) round((int) file_get_contents("$z/temp") / 1000);
            if ($t > 0 && $t < 130) {
                return $t;
            }
        }
    }
    return null;
}

/** Самые прожорливые процессы. */
function proc_list(string $sort): array
{
    $out = run_plain(['ps', '-eo', 'pid,user:20,pcpu,pmem,rss,etimes,args', '--sort=' . ($sort === 'mem' ? '-rss' : '-pcpu'), '--no-headers']);
    $res = [];
    foreach (array_slice(explode("\n", trim($out)), 0, 30) as $line) {
        $c = preg_split('/\s+/', trim($line), 7);
        if (count($c) === 7) {
            $res[] = ['pid' => (int) $c[0], 'user' => $c[1], 'cpu' => (float) $c[2], 'mem' => (float) $c[3], 'rss' => (float) $c[4] * 1024, 'time' => (int) $c[5], 'cmd' => $c[6]];
        }
    }
    return $res;
}

/** Сколько компонентов (nginx, Apache, PHP) требуют внимания: [критично, предупреждение]. */
function security_counts(array $d): array
{
    $bad = 0;
    $warn = 0;
    if ($n = $d['nginx'] ?? null) {
        $v = $n['version'];
        $old = version_compare($v, '1.9.5', '>=') && (version_compare($v, '1.30.7', '<') || (version_compare($v, '1.31.0', '>=') && version_compare($v, '1.31.9', '<')));
        if ($old && !$n['backport']) {
            $n['http2'] ? $bad++ : $warn++;
        }
    }
    if ($a = $d['apache'] ?? null) {
        if (version_compare($a['version'], '2.4.55', '>=') && version_compare($a['version'], '2.4.71', '<') && !$a['backport']) {
            $a['http2'] ? $bad++ : $warn++;
        }
    }
    foreach ($d['php'] ?? [] as $p) {
        $st = php_state($p)[0];
        $bad += $st === 'bad' ? 1 : 0;
        $warn += $st === 'warn' ? 1 : 0;
    }
    return [$bad, $warn];
}

/** Передаёт вывод помощника прямо в ответ (для скачивания файлов). */
function helper_stream(array $args): void
{
    $cmd = array_merge(cfg()['helper_cmd'], $args);
    $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (is_resource($p)) {
        fpassthru($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);
    }
}

/* ---------- Сессия и вход ---------- */

function session_boot(): void
{
    $dir = cfg()['data_dir'] . '/sessions';
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
    }
    session_name('dewiarsid');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => is_https()]);
    $t = microtime(true);
    session_start();
    perf_add('session', microtime(true) - $t); // ожидание, пока другой запрос этого же пользователя отпустит сессию
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
}

/** Все пользователи панели: владелец из основного файла настроек и остальные из users.json. */
function users_all(): array
{
    $c = cfg();
    $u = [(string) $c['login'] => ['hash' => (string) ($c['pass_hash'] ?? ''), 'role' => 'admin', 'totp' => (string) ($c['totp'] ?? ''), 'owner' => true]];
    $file = (string) ($c['users_file'] ?? '/etc/dewiar-panel/users.json');
    foreach (json_decode((string) @file_get_contents($file), true) ?: [] as $login => $x) {
        if (!isset($u[$login]) && isset($x['hash'], $x['role'])) {
            $u[(string) $login] = ['hash' => (string) $x['hash'], 'role' => (string) $x['role'], 'totp' => (string) ($x['totp'] ?? ''), 'owner' => false,
                'sites' => array_values(array_filter(array_map('strval', (array) ($x['sites'] ?? []))))];
        }
    }
    return $u;
}

function current_user(): ?array
{
    static $me = false;
    if ($me === false) {
        $login = (string) ($_SESSION['user'] ?? '');
        $all = $login !== '' ? users_all() : [];
        $me = isset($all[$login]) ? $all[$login] + ['login' => $login] : null;
    }
    return $me;
}

function logged_in(): bool
{
    return current_user() !== null; // удалённый пользователь теряет доступ при следующем запросе
}

// «Владелец сайта» ниже наблюдателя: ему закрыто всё, что не открыто для него явно, и он видит только свои сайты.
const ROLE_LEVEL = ['site' => 1, 'viewer' => 2, 'manager' => 3, 'admin' => 4];
const ROLE_NAMES = ['admin' => 'Администратор', 'manager' => 'Менеджер', 'viewer' => 'Наблюдатель', 'site' => 'Владелец сайта'];

/** Хватает ли прав текущему пользователю: viewer < manager < admin. */
function can(string $need): bool
{
    $me = current_user();
    return $me !== null && (ROLE_LEVEL[$me['role']] ?? 0) >= (ROLE_LEVEL[$need] ?? 99);
}

/** Текущий пользователь — владелец сайта: видит только свои сайты и ничего из настроек сервера. */
function can_site(): bool
{
    return (current_user()['role'] ?? '') === 'site';
}

/** Домены владельца сайта. */
function my_sites(): array
{
    return can_site() ? (array) (current_user()['sites'] ?? []) : [];
}

/** Можно ли пользователю работать с этим сайтом: роль не ниже $need (для всех сайтов) или это его собственный сайт. */
function site_access(string $domain, string $need = 'manager'): bool
{
    return $domain !== '' && (can($need) || (can_site() && in_array($domain, my_sites(), true)));
}

/** Кнопка «Разобраться с ИИ»: открывает ИИ-помощника с готовым вопросом об этом пункте. Отправляет его человек сам. */
function ai_ask_btn(string $question, string $cls = ''): string
{
    if (!can('admin')) {
        return '';
    }
    return '<a class="btn ai-ask ' . $cls . '" href="?p=ai&amp;c=new&amp;ask=' . e(rawurlencode(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $question)), 0, 1200))) . '" title="Открыть ИИ-помощника с вопросом об этом пункте">Разобраться с ИИ</a>';
}

/**
 * Кнопка «Объяснить с ИИ» для длинного текста (вывод неудавшегося действия, строки журнала). Вопрос едет к помощнику
 * через хранилище вкладки, а не в адресе; подставляется в поле, отправляет его человек сам.
 */
function ai_explain_btn(string $question, string $label = 'Объяснить с ИИ'): string
{
    if (!can('admin')) {
        return '';
    }
    return '<button type="button" class="btn ai-ask" data-ask="' . e(mb_substr($question, 0, 5000)) . '" title="Открыть ИИ-помощника с этим текстом">' . e($label) . '</button>';
}

/* ---------- Вид панели: тема ---------- */

/** Темы оформления. «auto» следует за настройкой системы у того, кто смотрит. */
const THEMES = ['light' => 'Светлая', 'dark' => 'Тёмная', 'auto' => 'Как в системе'];

/** Личные настройки вида лежат в каталоге данных панели по логину: права root для них не нужны. */
function ui_prefs(): array
{
    $d = json_decode((string) @file_get_contents(cfg()['data_dir'] . '/ui-prefs.json'), true);
    return is_array($d) ? $d : [];
}

/** Тема текущего пользователя: light, dark или auto. Пока человек не выбирал, панель светлая, как раньше. */
function ui_theme(): string
{
    $t = (string) (ui_prefs()[(string) ($_SESSION['user'] ?? '')]['theme'] ?? 'light');
    return isset(THEMES[$t]) ? $t : 'light';
}

/** Сохраняет одну личную настройку текущего пользователя (тему, последнюю увиденную версию). */
function ui_pref_save(string $key, string $value): bool
{
    $login = (string) ($_SESSION['user'] ?? '');
    if ($login === '') {
        return false;
    }
    $all = ui_prefs();
    $all[$login][$key] = $value;
    return @file_put_contents(cfg()['data_dir'] . '/ui-prefs.json', json_encode($all, JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
}

function ui_theme_save(string $theme): bool
{
    return isset(THEMES[$theme]) && ui_pref_save('theme', $theme);
}

/**
 * Атрибуты тега html. Выбранная тема ставится сразу, без скрипта; для «как в системе» и для страницы входа
 * (где пользователь ещё неизвестен) тему уточняет assets/theme.js до показа страницы.
 */
function html_attrs(?string $theme): string
{
    return 'lang="ru"' . ($theme === null ? '' : ' data-theme-pref="' . $theme . '"') . ' data-theme="' . ($theme === 'dark' ? 'dark' : 'light') . '"';
}

/** Адрес файла оформления с номером версии: после обновления панели браузер не покажет страницу со старыми стилями. */
function asset(string $name): string
{
    return '/assets/' . $name . '?v=' . rawurlencode(DSP_VERSION);
}

function csrf_ok(): bool
{
    $t = $_SERVER['HTTP_X_CSRF'] ?? ($_POST['csrf'] ?? '');
    return is_string($t) && $t !== '' && hash_equals($_SESSION['csrf'] ?? '', $t);
}

function throttle_file(): string
{
    return cfg()['data_dir'] . '/login-throttle.json';
}

function throttle_wait(): int
{
    $d = json_decode((string) @file_get_contents(throttle_file()), true) ?: [];
    return max(0, (int) ($d['until'] ?? 0) - time());
}

function throttle_fail(): void
{
    $d = json_decode((string) @file_get_contents(throttle_file()), true) ?: [];
    $fails = (int) ($d['fails'] ?? 0) + 1;
    $d = ['fails' => $fails, 'until' => $fails >= 5 ? time() + 300 : 0];
    if ($fails >= 5) {
        $d['fails'] = 0;
    }
    @file_put_contents(throttle_file(), json_encode($d), LOCK_EX);
}

/** Панель открыта через nginx по HTTPS (см. «Настройки»). */
function is_https(): bool
{
    return ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function client_ip(): string
{
    $ip = (string) ($_SERVER['HTTP_X_REAL_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

/** Журнал действий администратора: кто, откуда, что сделал. */
function audit(string $action, string $detail = '', ?bool $ok = null): void
{
    $file = cfg()['data_dir'] . '/audit.log';
    $line = json_encode([time(), (string) ($_SESSION['user'] ?? '-'), client_ip(), $action, mb_substr($detail, 0, 200), $ok], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    if (@filesize($file) > 1048576) {
        $lines = @file($file) ?: [];
        @file_put_contents($file, implode('', array_slice($lines, -3000)), LOCK_EX);
    }
}

function audit_read(int $n = 100): array
{
    $out = [];
    foreach (array_reverse(array_slice(@file(cfg()['data_dir'] . '/audit.log', FILE_IGNORE_NEW_LINES) ?: [], -$n)) as $l) {
        $r = json_decode($l, true);
        if (is_array($r) && count($r) >= 6) {
            $out[] = $r;
        }
    }
    return $out;
}

/* ---------- Двухфакторный вход (TOTP, RFC 6238) ---------- */

function base32_secret(): string
{
    $abc = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = '';
    foreach (str_split(random_bytes(32)) as $b) {
        $s .= $abc[ord($b) & 31];
    }
    return $s;
}

function base32_decode_str(string $s): string
{
    $abc = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper($s)) as $ch) {
        $p = strpos($abc, $ch);
        if ($p !== false) {
            $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
        }
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr((int) bindec($byte));
        }
    }
    return $out;
}

function totp_code(string $secret, int $counter): string
{
    $h = hash_hmac('sha1', pack('N*', 0) . pack('N*', $counter), base32_decode_str($secret), true);
    $o = ord($h[19]) & 0xf;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Код принимается за текущие 30 секунд и за соседние интервалы (часы телефона могут отставать). */
function totp_verify(string $secret, string $code): bool
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen((string) $code) !== 6) {
        return false;
    }
    $t = intdiv(time(), 30);
    foreach ([0, -1, 1] as $d) {
        if (hash_equals(totp_code($secret, $t + $d), (string) $code)) {
            return true;
        }
    }
    return false;
}

function try_login(string $login, string $pass, string $code = ''): ?string
{
    $wait = throttle_wait();
    if ($wait > 0) {
        return 'Слишком много попыток. Повторите через ' . (int) ceil($wait / 60) . ' мин.';
    }
    $all = users_all();
    $u = $all[$login] ?? null;
    $okUser = $u !== null;
    // для неизвестного логина всё равно считаем хеш, чтобы по времени ответа нельзя было угадать логины
    $okPass = password_verify($pass, $u['hash'] ?? '$2y$10$abcdefghijklmnopqrstuuJ3Yd0sVwyQyKQF3QfZ8l0yqg3d7XhK6');
    $c = ['totp' => $u['totp'] ?? ''];
    if ($okUser && $okPass && !empty($c['totp']) && !totp_verify((string) $c['totp'], $code)) {
        throttle_fail();
        sleep(1);
        audit('Вход', 'неверный код из приложения', false);
        return 'Неверный код из приложения. Проверьте, что время на телефоне установлено автоматически.';
    }
    if ($okUser && $okPass) {
        session_regenerate_id(true);
        $_SESSION['user'] = $login;
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        @unlink(throttle_file());
        audit('Вход', 'успешно', true);
        return null;
    }
    throttle_fail();
    sleep(1);
    audit('Вход', 'неверный логин или пароль: ' . $login, false);
    return 'Неверный логин или пароль';
}

/* ---------- Сведения о системе ---------- */

/**
 * Часовой пояс сервера. PHP без настройки date.timezone считает время по UTC, и тогда время в панели расходится
 * с часами сервера, cron и журналами nginx. Если пояс в php.ini не задан явно, берём системный.
 */
function sys_timezone_apply(): void
{
    if ((string) get_cfg_var('date.timezone') !== '') { // пояс задан в php.ini явно: уважаем (ini_get не годится: с PHP 8.2 он отвечает «UTC» и без настройки)
        return;
    }
    $tz = trim((string) @file_get_contents('/etc/timezone'));
    if ($tz === '' && is_link('/etc/localtime') && preg_match('~zoneinfo/(.+)$~', (string) @readlink('/etc/localtime'), $m)) {
        $tz = $m[1];
    }
    if ($tz !== '' && preg_match('~^[A-Za-z0-9_+/-]{1,64}$~', $tz)) {
        @date_default_timezone_set($tz);
    }
}

function sys_stats(): array
{
    $mem = [];
    foreach (@file('/proc/meminfo') ?: [] as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
            $mem[$m[1]] = (int) $m[2] * 1024;
        }
    }
    $total = $mem['MemTotal'] ?? 0;
    $avail = $mem['MemAvailable'] ?? 0;
    $up = (int) floatval((string) @file_get_contents('/proc/uptime'));
    $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [0, 0, 0]) : [0, 0, 0];
    $cpus = max(1, preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo')));
    $dt = (float) @disk_total_space('/');
    $df = (float) @disk_free_space('/');
    return [
        'host' => gethostname() ?: 'server',
        'load' => $load, 'cpus' => $cpus,
        'mem_total' => $total, 'mem_used' => max(0, $total - $avail),
        'disk_total' => $dt, 'disk_used' => max(0, $dt - $df),
        'uptime' => $up,
    ];
}

function fmt_bytes(float $b): string
{
    $u = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
    $i = 0;
    while ($b >= 1024 && $i < 4) {
        $b /= 1024;
        $i++;
    }
    return number_format($b, $i >= 3 ? 1 : 0, ',', ' ') . ' ' . $u[$i];
}

function fmt_uptime(int $s): string
{
    $d = intdiv($s, 86400);
    $h = intdiv($s % 86400, 3600);
    return $d > 0 ? "$d дн. $h ч" : $h . ' ч ' . intdiv($s % 3600, 60) . ' мин';
}

/** Состояние сертификата сайта: [класс, подпись, дней]. */
/** Как назвать сертификат человеку: имя с маской, если оно есть, иначе главное имя. */
function cert_label(array $site): string
{
    foreach ((array) ($site['cert_names'] ?? []) as $n) {
        if ($n[0] === '*') {
            return $n;
        }
    }
    return (string) (($site['cert_info']['cn'] ?? '') !== '' ? $site['cert_info']['cn'] : $site['domain']);
}

function cert_state(array $site): array
{
    $ci = $site['cert_info'] ?? null;
    if (!$ci) {
        return ['none', $site['ssl'] ? 'Файл сертификата не найден' : 'SSL не настроен', null];
    }
    $days = (int) floor(($ci['not_after'] - time()) / 86400);
    if ($days < 0) {
        return ['bad', 'Истёк ' . date('d.m.Y', $ci['not_after']), $days];
    }
    if ($days <= 7) {
        return ['bad', "Истекает через $days дн.", $days];
    }
    if ($days < 30) {
        return ['warn', "Осталось $days дн.", $days];
    }
    return ['ok', "Действует, $days дн.", $days];
}

function backend_label(?string $b): string
{
    if (!$b) {
        return 'Статический сайт';
    }
    if (preg_match('/php[-_]?(\d)\.?(\d)/i', $b, $m)) {
        return 'PHP ' . $m[1] . '.' . $m[2];
    }
    if (preg_match('/^https?:/i', $b)) {
        return 'Прокси на ' . preg_replace('~^https?://~i', '', $b);
    }
    return $b;
}
