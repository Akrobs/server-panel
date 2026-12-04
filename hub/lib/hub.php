<?php
/**
 * Dewiar Hub — центр обращений пользователей Dewiar Server Panel.
 * Хранение в файлах, без базы данных. Папку можно просто загрузить на сайт по FTP.
 * Файлы с данными имеют расширение .php и начинаются со строки, прекращающей выполнение:
 * если открыть такой файл в браузере, сервер ничего не покажет.
 */
declare(strict_types=1);

const HUB_VERSION = '1.15';
// Адрес Telegram. Переменная окружения нужна только для проверки на стенде: в работе её не задают.
define('HUB_TG_API', rtrim((string) (getenv('DEWIAR_HUB_TG_API') ?: 'https://api.telegram.org'), '/'));
const HUB_GUARD = "<?php exit; __halt_compiler();\n"; // всё, что ниже этой строки, сервер не выполняет и не разбирает

if (!function_exists('mb_substr')) { // на хостинге может не быть расширения mbstring
    function mb_substr($s, $start, $len = null) { return $len === null ? substr($s, $start) : substr($s, $start, $len); }
    function mb_strlen($s) { return strlen($s); }
}

/**
 * Где лежат данные центра (обращения, лицензии, настройки). Порядок поиска:
 * 1. путь из переменной окружения DEWIAR_HUB_DATA;
 * 2. папка на постоянном томе, если данные туда перенесены (важно для сайтов в контейнере, см. hub_disk_kind);
 * 3. папка рядом с папкой центра (panel-hub-data);
 * 4. папка data внутри папки центра — как было изначально.
 */
function hub_dir(): string
{
    static $found = null;
    $env = getenv('DEWIAR_HUB_DATA');
    if ($env) {
        return $env;
    }
    if ($found !== null && is_dir($found)) {
        return $found;
    }
    $has = function (string $d): bool {
        return is_file("$d/settings.php") || is_file("$d/licenses.php") || is_dir("$d/tickets");
    };
    foreach (hub_volumes() as $mp) {
        foreach (glob($mp . '/.dewiar-hub-data-*', GLOB_ONLYDIR) ?: [] as $d) {
            if ($has($d)) {
                return $found = $d;
            }
        }
    }
    return $found = $has(hub_dir_safe()) ? hub_dir_safe() : hub_dir_inside();
}

function hub_dir_inside(): string
{
    return dirname(__DIR__) . '/data';
}

function hub_dir_safe(): string
{
    return dirname(__DIR__, 2) . '/' . basename(dirname(__DIR__)) . '-data';
}

/* ---------- На каком диске лежат данные ---------- */

/** Точки монтирования из /proc: путь => тип файловой системы. Пусто, если узнать нельзя (не Linux, закрыт доступ). */
function hub_mounts(): array
{
    static $m = null;
    if ($m === null) {
        $m = [];
        foreach (explode("\n", (string) @file_get_contents('/proc/self/mountinfo')) as $line) {
            $parts = explode(' - ', $line, 2);
            $left = explode(' ', $parts[0]);
            if (isset($parts[1], $left[4])) {
                $m[str_replace('\040', ' ', $left[4])] = explode(' ', $parts[1])[0];
            }
        }
    }
    return $m;
}

/**
 * Что будет с папкой при пересоздании сайта:
 * 'ephemeral' — временный слой контейнера: при пересборке или новой выкладке всё, что записано после сборки, пропадает;
 * 'volume' — отдельно подключённый постоянный том; 'disk' — обычный диск сервера; 'unknown' — узнать не удалось.
 */
function hub_disk_kind(string $dir): string
{
    $m = hub_mounts();
    if (!$m) {
        return 'unknown';
    }
    $real = rtrim((string) (realpath($dir) ?: $dir), '/') . '/';
    $best = '/';
    foreach ($m as $mp => $fs) {
        if ($mp !== '/' && strpos($real, rtrim($mp, '/') . '/') === 0 && strlen($mp) > strlen($best)) {
            $best = $mp;
        }
    }
    $fs = (string) ($m[$best] ?? '');
    if (in_array($fs, ['tmpfs', 'ramfs'], true)) {
        return 'ephemeral';
    }
    return $best !== '/' ? 'volume' : (in_array($fs, ['overlay', 'overlayfs', 'aufs'], true) ? 'ephemeral' : 'disk');
}

/** Постоянные тома, куда веб-сервер может писать: туда можно перенести данные, если сайт живёт в контейнере. */
function hub_volumes(): array
{
    static $v = null;
    if ($v === null) {
        $v = [];
        foreach (hub_mounts() as $mp => $fs) {
            if ($mp === '/' || in_array($fs, ['tmpfs', 'ramfs', 'proc', 'sysfs', 'devpts', 'mqueue', 'cgroup', 'cgroup2', 'devtmpfs', 'overlay', 'shm', 'nsfs', 'tracefs', 'debugfs', 'securityfs', 'bpf'], true)
                || preg_match('~^/(proc|sys|dev|run|etc|tmp|usr|bin|sbin|lib|lib64|boot)(/|$)~', $mp)) {
                continue;
            }
            if (@is_dir($mp) && @is_writable($mp)) {
                $v[] = rtrim($mp, '/');
            }
        }
    }
    return $v;
}

/* ---------- Копия данных одним файлом ---------- */

/** Все данные центра одним файлом JSON: для скачивания, для отправки в Telegram и для восстановления. */
function hub_backup_make(): string
{
    $dir = hub_dir();
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        if ($f->isFile() && strpos($rel, 'rate/') !== 0 && strpos($rel, 'shots/') !== 0 && !in_array($rel, ['rollback.php', 'backup-sent.php', 'backup.lock'], true) && $f->getSize() < 4000000) {
            $files[$rel] = base64_encode((string) file_get_contents($f->getPathname()));
        }
    }
    return (string) json_encode(['dewiar_hub_backup' => 1, 'made' => time(), 'hub' => HUB_VERSION, 'seq' => hub_seq()[0], 'files' => $files]);
}

/** Восстанавливает данные из копии. Возвращает [удалось ли, сообщение]. Текущие файлы с теми же именами заменяются. */
function hub_backup_restore(string $raw): array
{
    $raw = strncmp($raw, "\x1f\x8b", 2) === 0 && function_exists('gzdecode') ? (string) @gzdecode($raw) : $raw;
    $d = json_decode($raw, true);
    if (!is_array($d) || empty($d['dewiar_hub_backup']) || !is_array($d['files'] ?? null)) {
        return [false, 'Это не файл копии данных центра.'];
    }
    $dir = hub_dir();
    $n = 0;
    foreach ($d['files'] as $rel => $b64) {
        if (!is_string($rel) || !preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)?$~', $rel) || !preg_match('~\.(php|html|htaccess)$|^\.?htaccess$~', $rel)) {
            continue;
        }
        $body = base64_decode((string) $b64, true);
        if ($body === false || (substr($rel, -4) === '.php' && strpos($body, '<?php') !== 0)) {
            continue;
        }
        @mkdir(dirname("$dir/$rel"), 0750, true);
        $n += @file_put_contents("$dir/$rel", $body, LOCK_EX) !== false ? 1 : 0;
    }
    @unlink("$dir/rollback.php");
    hub_rollback_ack();
    return [$n > 0, $n > 0 ? 'Восстановлено файлов: ' . $n . '. Копия сделана ' . date('d.m.Y H:i', (int) ($d['made'] ?? 0)) . '.' : 'В копии не нашлось подходящих файлов.'];
}

/** Отправляет файл в Telegram владельцу центра. Возвращает [удалось ли, причина отказа]. */
function hub_tg_file(string $name, string $bytes, string $caption): array
{
    $c = hub_cfg();
    if ($c['tg_token'] === '' || $c['tg_chat'] === '') {
        return [false, 'Telegram не подключён'];
    }
    $url = HUB_TG_API . '/bot' . $c['tg_token'] . '/sendDocument';
    $bd = '----dewiarhub' . bin2hex(random_bytes(8));
    $body = "--$bd\r\nContent-Disposition: form-data; name=\"chat_id\"\r\n\r\n{$c['tg_chat']}\r\n--$bd\r\nContent-Disposition: form-data; name=\"caption\"\r\n\r\n$caption\r\n"
        . "--$bd\r\nContent-Disposition: form-data; name=\"document\"; filename=\"$name\"\r\nContent-Type: application/octet-stream\r\n\r\n$bytes\r\n--$bd--\r\n";
    $raw = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ["Content-Type: multipart/form-data; boundary=$bd"], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8]);
        $raw = curl_exec($ch);
        curl_close($ch);
    }
    if ($raw === false && ini_get('allow_url_fopen')) {
        $raw = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => 25, 'ignore_errors' => true, 'header' => "Content-Type: multipart/form-data; boundary=$bd\r\n", 'content' => $body]]));
    }
    $d = json_decode((string) $raw, true);
    return !empty($d['ok']) ? [true, ''] : [false, (string) ($d['description'] ?? 'Telegram не ответил')];
}

/**
 * Пора ли отправлять копию. Изменения бывают двух видов. Существенные — обращение, ответ, новая лицензия, правка
 * лицензии: копия уходит в течение часа. Рядовые — панель отметилась и обновила сведения о сервере: таких записей
 * десятки в сутки, ради них копия уходит не чаще раза в сутки. Иначе чат заваливало одинаковыми файлами каждый час.
 * $state — [номер записи в отправленной копии, время попытки, ошибка, номер существенной записи]; $seq — hub_seq().
 */
function hub_backup_due(array $state, array $seq, int $now, bool $force = false): bool
{
    if ($force) {
        return true;
    }
    $age = $now - (int) ($state[1] ?? 0);
    $failed = (string) ($state[2] ?? '') !== '';
    if ((int) $seq[2] !== (int) ($state[3] ?? -1) && $age >= 3600) {
        return true;
    }
    return (int) $seq[0] !== (int) ($state[0] ?? 0) && $age >= ($failed ? 3600 : 86400);
}

/**
 * Страховка от потери данных: копия уходит владельцу в Telegram сама (когда — см. hub_backup_due).
 * Если сайт пересоздадут и данные пропадут, последняя копия останется в чате и восстановится одной загрузкой.
 */
function hub_backup_auto(bool $force = false): array
{
    $file = hub_dir() . '/backup-sent.php';
    if (!hub_backup_due(hub_data_read($file) ?? [0, 0], hub_seq(), time(), $force)) {
        return [false, ''];
    }
    // Отправка идёт секунду-другую. Без замка два запроса, пришедшие одновременно, оба успевали решить «пора»
    // и присылали одну и ту же копию дважды.
    $lock = @fopen(hub_dir() . '/backup.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return [false, $force ? 'Копия уже отправляется, подождите несколько секунд.' : ''];
    }
    $state = hub_data_read($file) ?? [0, 0]; // пока ждали замок, копию мог отправить соседний запрос
    $seq = hub_seq();
    $res = [false, ''];
    if (hub_backup_due($state, $seq, time(), $force)) {
        $json = hub_backup_make();
        $gz = function_exists('gzencode');
        $res = hub_tg_file('dewiar-hub-backup-' . date('Ymd-Hi') . '.json' . ($gz ? '.gz' : ''), $gz ? (string) gzencode($json, 6) : $json,
            'Копия данных центра обращений · ' . date('d.m.Y H:i') . "\nВосстановление: «Данные» → «Восстановить из копии».");
        hub_data_write($file, [$res[0] ? $seq[0] : (int) ($state[0] ?? 0), time(), $res[0] ? '' : $res[1], $res[0] ? $seq[2] : (int) ($state[3] ?? -1)]);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $res;
}

/* ---------- Защита от отката данных ---------- */

/** Файл-отметка вне папки данных: помнит номер последней записи. По нему видно, если данные заменили старой копией. */
function hub_mark_file(): string
{
    return rtrim((string) sys_get_temp_dir(), '/') . '/dewiar-hub-' . substr(sha1(dirname(__DIR__)), 0, 12) . '.mark';
}

/** Номер и время последней записи в данных: [номер, время]. */
function hub_seq(): array
{
    $d = hub_data_read(hub_dir() . '/seq.php');
    // [номер последней записи, когда, номер последней существенной записи]; в старых данных третьего числа нет
    return [(int) ($d[0] ?? 0), (int) ($d[1] ?? 0), (int) ($d[2] ?? ($d[0] ?? 0))];
}

/** Каждая запись обращения или лицензии увеличивает номер в данных и в отметке снаружи. */
function hub_seq_bump(bool $routine = false): void
{
    hub_rollback(); // если данные откатили, сначала запоминаем это: следующая запись сравняла бы номера
    $was = hub_seq();
    $n = $was[0] + 1;
    // $routine — панель просто отметилась: запись есть, но торопиться с копией ради неё незачем (см. hub_backup_due)
    hub_data_write(hub_dir() . '/seq.php', [$n, time(), $routine ? $was[2] : $n]);
    @file_put_contents(hub_mark_file(), json_encode([$n, time()]), LOCK_EX);
}

function hub_mark_read(): array
{
    $m = json_decode((string) @file_get_contents(hub_mark_file()), true);
    return is_array($m) ? $m : [];
}

/**
 * Если отметка снаружи новее, чем номер в данных, данные вернулись к более раннему состоянию:
 * папку data заменили старой копией или сайт выложили поверх. Возвращает [сколько записей потеряно, когда была последняя].
 * Обнаруженный откат записывается в данные и показывается владельцу, пока тот не подтвердит, что видел.
 */
function hub_rollback(): ?array
{
    $flag = hub_dir() . '/rollback.php';
    $saved = hub_data_read($flag);
    if ($saved) {
        return [(int) $saved[0], (int) $saved[1]];
    }
    $m = hub_mark_read();
    $have = hub_seq()[0];
    if ($m && (int) $m[0] > $have) {
        $found = [(int) $m[0] - $have, (int) ($m[1] ?? 0)];
        hub_data_write($flag, $found);
        return $found;
    }
    return null;
}

/** Владелец увидел предупреждение: дальше считаем текущие данные верными. */
function hub_rollback_ack(): void
{
    @unlink(hub_dir() . '/rollback.php');
    @file_put_contents(hub_mark_file(), json_encode(hub_seq()), LOCK_EX);
}

/** Чтение и запись файла данных с защитной первой строкой. */
function hub_data_read(string $file): ?array
{
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return null;
    }
    $d = json_decode(substr($raw, strlen(HUB_GUARD)), true);
    return is_array($d) ? $d : null;
}

function hub_data_write(string $file, array $d): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    file_put_contents($file, HUB_GUARD . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
}

/** Первый запуск: создаём каталог данных и пароль администратора. Пароль кладётся в файл, который виден только по FTP. */
function hub_init(): bool
{
    $dir = hub_dir();
    // PHP и FTP часто работают от разных пользователей одной группы: папка должна читаться группой,
    // иначе владелец сайта не сможет открыть по FTP файл с первым паролем.
    if (is_dir($dir) && (fileperms($dir) & 0050) !== 0050) {
        @chmod($dir, 0750);
        @chmod("$dir/ADMIN-PASSWORD.php", 0640);
    }
    if (is_file("$dir/settings.php") || is_file("$dir/config.php")) {
        return false;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        http_response_code(500);
        exit('Не удалось создать папку data. Дайте веб-серверу право записи в папку центра обращений.');
    }
    @file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
    @file_put_contents("$dir/index.html", '');
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $pass = '';
    for ($i = 0; $i < 18; $i++) {
        $pass .= $abc[random_int(0, strlen($abc) - 1)];
    }
    hub_data_write("$dir/settings.php", ['admin_hash' => password_hash($pass, PASSWORD_DEFAULT), 'tg_token' => '', 'tg_chat' => '', 'tg_bot' => '', 'secret' => bin2hex(random_bytes(32))]);
    file_put_contents("$dir/ADMIN-PASSWORD.php", HUB_GUARD . "Пароль администратора центра обращений: $pass\nПосле первого входа удалите этот файл.\n");
    @chmod($dir, 0750);
    @chmod("$dir/ADMIN-PASSWORD.php", 0640);
    return true;
}

/**
 * Настройки центра. Хранятся как данные, а не как подключаемый PHP-файл: так их не затрагивает кеш
 * кода PHP (opcache), из-за которого сохранённое могло не применяться.
 */
function hub_cfg(bool $fresh = false): array
{
    static $c = null;
    if ($c === null || $fresh) {
        $dir = hub_dir();
        $c = hub_data_read("$dir/settings.php");
        if ($c === null) { // переход с прежнего формата
            $c = is_file("$dir/config.php") ? (array) (include "$dir/config.php") : [];
            if ($c) {
                hub_data_write("$dir/settings.php", $c);
            }
        }
        $c += ['admin_hash' => '', 'tg_token' => '', 'tg_chat' => '', 'tg_bot' => '', 'secret' => '', 'lic_auto' => true];
    }
    return $c;
}

function hub_cfg_save(array $c): void
{
    hub_data_write(hub_dir() . '/settings.php', $c);
    hub_cfg(true);
}

/** Секрет центра: им подписываются формы кабинета. */
function hub_secret(): string
{
    $c = hub_cfg();
    if (strlen((string) $c['secret']) < 32) {
        $c['secret'] = bin2hex(random_bytes(32));
        hub_cfg_save($c);
    }
    return (string) $c['secret'];
}

/**
 * Защита форм от подделки запросов. Подпись не хранится в сессии: на некоторых сайтах сессия между
 * запросами не сохраняется, и форма молча не принималась.
 */
function hub_csrf_token(string $who, int $back = 0): string
{
    return hash_hmac('sha256', 'form|' . $who . '|' . date('Y-m-d', time() - $back), hub_secret());
}

function hub_csrf_ok(string $who, string $given): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && strcasecmp((string) parse_url($origin, PHP_URL_HOST), (string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))) !== 0) {
        return false; // форму отправили с другого сайта
    }
    return $given !== '' && (hash_equals(hub_csrf_token($who), $given) || hash_equals(hub_csrf_token($who, 86400), $given));
}

function hub_h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hub_ticket_path(string $id): ?string
{
    return preg_match('/^[a-f0-9]{12}$/', $id) ? hub_dir() . "/tickets/$id.php" : null;
}

function hub_ticket_load(string $id): ?array
{
    $p = hub_ticket_path($id);
    return $p ? hub_data_read($p) : null;
}

function hub_ticket_save(array $t): void
{
    $t['updated'] = time();
    hub_data_write(hub_dir() . "/tickets/{$t['id']}.php", $t);
    hub_seq_bump();
}

function hub_tickets_all(): array
{
    $out = [];
    foreach (glob(hub_dir() . '/tickets/*.php') ?: [] as $f) {
        $t = hub_data_read($f);
        if (is_array($t)) {
            unset($t['diag']); // в списке диагностика не нужна
            $out[] = $t;
        }
    }
    usort($out, function ($a, $b) {
        return $b['updated'] <=> $a['updated'];
    });
    return $out;
}

/** Короткий ответ «исправлено в версии X» для тех, кому ещё не ответили. */
function hub_fixed_text(string $ver, string $type = 'bug'): string
{
    return $type === 'idea'
        ? "Сделано в версии $ver. Обновите панель кнопкой в «Настройках».\nЕсли получилось не так, как вы ожидали, напишите здесь же."
        : "Исправлено в версии $ver. Обновите панель кнопкой в «Настройках», затем повторите действие.\nЕсли не поможет, напишите здесь же.";
}

/** Номер версии панели в виде 0.27.0 или пустая строка. */
function hub_version_clean($v): string
{
    $v = trim((string) $v);
    return preg_match('/^\d+(\.\d+){1,2}$/', $v) ? $v : '';
}

/**
 * Закрывает обращения с отметкой «исправлено в версии X», когда панель пользователя обновилась до этой версии.
 * Если после обновления человек напишет снова, обращение вернётся в «Нужен ваш ответ» обычным порядком.
 */
function hub_autoclose(): int
{
    $ver = [];
    foreach (hub_devices() as $d) {
        $ver[$d['install']] = (string) $d['version'];
    }
    $n = 0;
    foreach (hub_tickets_all() as $x) {
        $have = $ver[$x['install'] ?? ''] ?? '';
        if (empty($x['fixed_in']) || $x['status'] !== 'answered' || $have === '' || !version_compare($have, (string) $x['fixed_in'], '>=')) {
            continue;
        }
        $t = hub_ticket_load((string) $x['id']);
        if ($t) {
            $t['status'] = 'closed';
            $t['closed_auto'] = $have;
            $t['unread'] = false;
            hub_ticket_save($t);
            $n++;
        }
    }
    return $n;
}

/**
 * Сводка для владельца: сколько обращений ждут ответа, сколько отвечено, но не решено, сколько закрыто.
 * wait — последнее слово за пользователем; work — ошибки и идеи, на которые ответили, но не закрыли;
 * done — закрытые; mine — письма автора, на которые пользователь пока не отвечал (рассылка считается одним).
 */
function hub_counts(?array $all = null): array
{
    $c = ['wait' => 0, 'work' => 0, 'upd' => 0, 'done' => 0, 'mine' => 0, 'bug' => 0, 'idea' => 0, 'wait_bug' => 0, 'wait_idea' => 0, 'wait_msg' => 0];
    $bulk = [];
    foreach ($all ?? hub_tickets_all() as $x) {
        $type = (string) ($x['type'] ?? 'bug');
        if ($x['status'] === 'closed') {
            $c['done']++;
        } elseif ($x['status'] === 'new') {
            $c['wait']++;
            $c['wait_' . $type] = ($c['wait_' . $type] ?? 0) + 1;
        } elseif ($type === 'msg') {
            if (empty($x['bulk']) || !isset($bulk[$x['bulk']])) {
                $c['mine']++;
            }
            $bulk[(string) ($x['bulk'] ?? '')] = true;
        } else {
            $c['work']++;
            $c['upd'] += empty($x['fixed_in']) ? 0 : 1;
        }
        if ($x['status'] !== 'closed' && isset($c[$type]) && $type !== 'msg') {
            $c[$type]++;
        }
    }
    return $c;
}

/* ---------- Пакетные ответы и рассылки ---------- */

/** Ответ автора в обращение. $close закрывает его; пустой текст с $close просто закрывает. */
function hub_reply(array $t, string $text, bool $close = false, string $fixedIn = ''): void
{
    if ($fixedIn !== '' && $text === '' && $t['status'] === 'new' && ($t['type'] ?? '') !== 'msg') { // человеку ещё не ответили: сообщаем об исправлении
        $text = hub_fixed_text($fixedIn, (string) ($t['type'] ?? 'bug'));
    }
    if ($text !== '') {
        $t['messages'][] = ['from' => 'dev', 'text' => $text, 'time' => time()];
        $t['status'] = 'answered';
    }
    if ($fixedIn !== '' && ($t['type'] ?? '') !== 'msg') { // исправление вышло в этой версии: закроется, когда пользователь обновится
        $t['fixed_in'] = $fixedIn;
        $t['status'] = $t['status'] === 'closed' ? 'closed' : 'answered';
    }
    if ($close) {
        $t['status'] = 'closed';
        unset($t['closed_auto']);
    }
    $t['unread'] = false;
    hub_ticket_save($t);
}

/** Новое сообщение автора владельцу устройства. $bulk — номер рассылки, если письмо уходит сразу многим. */
function hub_msg_create(array $d, string $text, string $bulk = ''): array
{
    $t = ['id' => bin2hex(random_bytes(6)), 'key' => bin2hex(random_bytes(16)), 'type' => 'msg', 'text' => $text, 'contact' => '', 'page' => '', 'version' => (string) $d['version'],
        'install' => (string) $d['install'], 'diag' => null, 'created' => time(), 'status' => 'answered', 'messages' => [], 'unread' => false, 'from' => 'dev'];
    if ($bulk !== '') {
        $t['bulk'] = $bulk;
    }
    hub_ticket_save($t);
    hub_inbox_add((string) $d['install'], $t['id']);
    return $t;
}

/** Устройства для рассылки: все или только с панелью старше указанной версии. Одно устройство — одно письмо. */
function hub_devices_pick(string $below = ''): array
{
    $out = [];
    foreach (hub_devices() as $d) {
        if (!preg_match('/^[a-f0-9]{16}$/', (string) $d['install']) || isset($out[$d['install']])) {
            continue;
        }
        if ($below !== '' && !version_compare((string) ($d['version'] ?: '0'), $below, '<')) {
            continue;
        }
        $out[$d['install']] = $d;
    }
    return array_values($out);
}

/**
 * Разбор файла с готовыми ответами. Формат:
 * {"answers":[{"id":"…","text":"…","open":false,"fixed_in":"0.27.0"}],"broadcast":{"text":"…","below":"0.27.0"}}
 * Возвращает ['answers' => [[обращение|null, id, текст, закрыть, исправлено в версии]], 'broadcast' => [текст, версия, устройства]|null, 'error' => '']
 */
function hub_answers_parse(string $json): array
{
    $d = json_decode($json, true);
    if (!is_array($d) || (!isset($d['answers']) && !isset($d['broadcast']))) {
        return ['answers' => [], 'broadcast' => null, 'error' => 'Это не файл ответов: нужен JSON с разделом answers или broadcast.'];
    }
    $answers = [];
    foreach (array_slice((array) ($d['answers'] ?? []), 0, 500) as $a) {
        $id = is_array($a) ? (string) ($a['id'] ?? '') : '';
        $text = is_array($a) ? hub_clean_text($a['text'] ?? '', 6000) : '';
        $fixed = is_array($a) ? hub_version_clean($a['fixed_in'] ?? '') : '';
        if ($id === '') {
            continue;
        }
        // Ответ из файла закрывает обращение сам: отдельно нажимать ничего не нужно.
        // Оставить открытым можно явно: "open": true (например, если обещано сделать позже).
        $answers[] = [hub_ticket_load($id), $id, $text, empty($a['open']), $fixed];
    }
    $bc = null;
    if (is_array($d['broadcast'] ?? null) && ($text = hub_clean_text($d['broadcast']['text'] ?? '', 6000)) !== '') {
        $below = preg_match('/^\d+(\.\d+){1,2}$/', (string) ($d['broadcast']['below'] ?? '')) ? (string) $d['broadcast']['below'] : '';
        $bc = [$text, $below, hub_devices_pick($below)];
    }
    return ['answers' => $answers, 'broadcast' => $bc, 'error' => !$answers && !$bc ? 'В файле нет ни одного ответа.' : ''];
}

/** Не больше $max обращений в час с одного адреса. */
function hub_rate_ok(string $ip, int $max = 15): bool
{
    $f = hub_dir() . '/rate/' . sha1($ip) . '.php';
    $now = time();
    $hits = array_values(array_filter(hub_data_read($f) ?? [], function ($t) use ($now) {
        return $now - $t < 3600;
    }));
    if (count($hits) >= $max) {
        return false;
    }
    $hits[] = $now;
    hub_data_write($f, $hits);
    return true;
}

function hub_client_addr(): string
{
    $ip = (string) ($_SERVER['HTTP_X_REAL_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/** Сообщение владельцу в Telegram о новом обращении (если настроено). */
/**
 * Запрос к Telegram. Возвращает [успех, результат или текст ошибки].
 * Сначала через расширение curl строго по IPv4 (на серверах с неработающим IPv6 обычный запрос зависает),
 * затем обычным запросом PHP.
 */
function hub_tg_call(string $token, string $method, array $params): array
{
    $url = HUB_TG_API . '/bot' . $token . '/' . $method;
    $post = http_build_query($params);
    $raw = false;
    $why = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]);
        $raw = curl_exec($ch);
        $why = $raw === false ? curl_error($ch) : '';
        curl_close($ch);
    }
    if ($raw === false && ini_get('allow_url_fopen')) {
        foreach ([[], ['socket' => ['bindto' => '0:0']]] as $extra) {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 10, 'ignore_errors' => true,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $post]] + $extra);
            $raw = @file_get_contents($url, false, $ctx);
            if ($raw !== false) {
                break;
            }
        }
    }
    $d = json_decode((string) $raw, true);
    if (!is_array($d)) {
        if (!function_exists('curl_init') && !ini_get('allow_url_fopen')) {
            return [false, 'На сервере сайта выключены и расширение curl, и allow_url_fopen: PHP не может обращаться к другим сайтам.'];
        }
        return [false, 'Сервер сайта не смог связаться с api.telegram.org' . ($why !== '' ? ' (' . $why . ')' : '') . '. Проверьте, что с этого сервера Telegram доступен.'];
    }
    if (!empty($d['ok'])) {
        return [true, $d['result'] ?? []];
    }
    $desc = (string) ($d['description'] ?? 'ошибка');
    if (stripos($desc, 'unauthorized') !== false || stripos($desc, 'not found') === 0) {
        return [false, 'Telegram не принял токен бота. Скопируйте его заново из сообщения @BotFather целиком.'];
    }
    if (stripos($desc, 'chat not found') !== false || stripos($desc, 'initiate conversation') !== false || stripos($desc, 'blocked by the user') !== false) {
        return [false, 'Этот бот ещё не может вам писать. Откройте именно этого бота в Telegram, нажмите «Запустить» (или напишите ему любое слово) и повторите.'];
    }
    return [false, 'Telegram ответил: ' . $desc];
}

function hub_tg(string $token, string $chat, string $text): array
{
    [$ok, $res] = hub_tg_call($token, 'sendMessage', ['chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => 'true']);
    return [$ok, $ok ? '' : (string) $res];
}

/** Ищет чат, из которого последним писали боту. Возвращает [номер чата или '', имя или текст ошибки]. */
function hub_tg_find_chat(string $token): array
{
    [$ok, $res] = hub_tg_call($token, 'getUpdates', ['limit' => 50]);
    if (!$ok && stripos((string) $res, 'webhook') !== false) { // бот раньше использовался другой программой
        hub_tg_call($token, 'deleteWebhook', []);
        [$ok, $res] = hub_tg_call($token, 'getUpdates', ['limit' => 50]);
    }
    if (!$ok) {
        return ['', (string) $res];
    }
    $chat = null;
    foreach ((array) $res as $u) {
        $m = $u['message'] ?? ($u['channel_post'] ?? ($u['my_chat_member'] ?? null));
        if (isset($m['chat']['id'])) {
            $chat = $m['chat'];
        }
    }
    if (!$chat) {
        return ['', ''];
    }
    return [(string) $chat['id'], (string) ($chat['title'] ?? trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? '')))];
}

/* ---------- Лицензии и устройства ---------- */

/** Блокировка на время изменения списка лицензий: панели обращаются одновременно. */
function hub_lock()
{
    $h = @fopen(hub_dir() . '/lock', 'c');
    if ($h) {
        flock($h, LOCK_EX);
    }
    return $h;
}

/** Сведения о сервере, которые присылает панель. Только общие: без имён сайтов и адресов. */
function hub_device_info($in): array
{
    $in = is_array($in) ? $in : [];
    $tz = (string) ($in['tz'] ?? '');
    return ['version' => hub_clean_text($in['version'] ?? '', 20), 'os' => hub_clean_text($in['os'] ?? '', 60), 'php' => hub_clean_text($in['php'] ?? '', 12),
        'tz' => preg_match('~^[A-Za-z_]+(/[A-Za-z0-9_+\-]+){0,2}$~', $tz) ? $tz : '', 'sites' => max(0, min(100000, (int) ($in['sites'] ?? 0))),
        'ai' => !empty($in['ai']), 'tg' => !empty($in['tg']),
        'partner' => preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/', (string) ($in['partner'] ?? '')) ? (string) $in['partner'] : '']; // хостинг, поставивший панель
}

/** Все устройства: по одному на каждую установку панели, новые проверки сверху. */
function hub_devices(): array
{
    $out = [];
    foreach (hub_licenses() as $key => $lic) {
        foreach ((array) ($lic['seen'] ?? []) as $install => $d) {
            $out[] = ['key' => $key, 'install' => (string) $install, 'owner' => (string) $lic['owner'], 'contact' => (string) ($lic['contact'] ?? ''), 'status' => hub_license_status($lic),
                'first' => (int) ($d['first'] ?? ($lic['created'] ?? 0))] + $d + ['time' => 0, 'version' => '', 'os' => '', 'php' => '', 'tz' => '', 'sites' => 0, 'ai' => false, 'tg' => false, 'partner' => ''];
        }
    }
    usort($out, function ($a, $b) {
        return $b['time'] <=> $a['time'];
    });
    return $out;
}

/** Место на карте по часовому поясу: город пояса, без определения по адресу. Возвращает [страна, широта, долгота] или null. */
function hub_tz_place(string $tz): ?array
{
    if ($tz === '' || $tz === 'UTC' || strpos($tz, 'Etc/') === 0) {
        return null;
    }
    try {
        $loc = (new DateTimeZone($tz))->getLocation();
    } catch (Throwable $e) {
        return null;
    }
    return is_array($loc) && ($loc['country_code'] ?? '??') !== '??' ? [(string) $loc['country_code'], (float) $loc['latitude'], (float) $loc['longitude']] : null;
}

function hub_country(string $code): string
{
    static $n = ['BY' => 'Беларусь', 'RU' => 'Россия', 'UA' => 'Украина', 'KZ' => 'Казахстан', 'UZ' => 'Узбекистан', 'KG' => 'Киргизия', 'AM' => 'Армения', 'GE' => 'Грузия', 'AZ' => 'Азербайджан', 'MD' => 'Молдова',
        'LT' => 'Литва', 'LV' => 'Латвия', 'EE' => 'Эстония', 'PL' => 'Польша', 'DE' => 'Германия', 'NL' => 'Нидерланды', 'FR' => 'Франция', 'GB' => 'Великобритания', 'FI' => 'Финляндия', 'SE' => 'Швеция', 'CZ' => 'Чехия',
        'TR' => 'Турция', 'US' => 'США', 'CA' => 'Канада', 'IL' => 'Израиль', 'AE' => 'ОАЭ', 'CN' => 'Китай', 'IN' => 'Индия', 'RS' => 'Сербия', 'BG' => 'Болгария', 'ES' => 'Испания', 'IT' => 'Италия', 'TJ' => 'Таджикистан', 'TM' => 'Туркмения'];
    if (!isset($n[$code]) && class_exists('Locale')) { // редкая страна: название даёт расширение intl, если оно есть
        $name = (string) Locale::getDisplayRegion('-' . $code, 'ru');
        return $name !== '' && $name !== $code ? $name : $code;
    }
    return $n[$code] ?? $code;
}

/**
 * Листание длинного списка: «Показаны 21–40 из 137» и номера страниц. $url — адрес без номера страницы,
 * он дописывается параметром pg. Возвращает пустую строку, если всё помещается на одной странице.
 */
function hub_pager(int $total, int $page, int $per, string $url, string $anchor = ''): string
{
    $pages = (int) ceil($total / max(1, $per));
    if ($pages < 2) {
        return '';
    }
    $page = max(1, min($pages, $page));
    $link = function (int $n, string $label, bool $on = false) use ($url, $anchor): string {
        return $on ? '<b>' . $label . '</b>' : '<a href="' . $url . ($n > 1 ? '&amp;pg=' . $n : '') . $anchor . '">' . $label . '</a>';
    };
    $h = '<nav class="pager" aria-label="Страницы"><span class="muted">Показаны ' . (($page - 1) * $per + 1) . '–' . min($total, $page * $per) . ' из ' . $total . '</span><span class="pages">'
        . ($page > 1 ? $link($page - 1, '← Назад') : '');
    $gap = false;
    for ($n = 1; $n <= $pages; $n++) {
        if ($n === 1 || $n === $pages || abs($n - $page) <= 2) {
            $h .= $link($n, (string) $n, $n === $page);
            $gap = false;
        } elseif (!$gap) {
            $h .= '<i>…</i>';
            $gap = true;
        }
    }
    return $h . ($page < $pages ? $link($page + 1, 'Дальше →') : '') . '</span></nav>';
}

/* ---------- Сообщения автора устройствам ---------- */

/** Список сообщений, адресованных одной установке панели: по нему панель забирает их, не перебирая все обращения. */
function hub_inbox_path(string $install): ?string
{
    return preg_match('/^[a-f0-9]{16}$/', $install) ? hub_dir() . "/inbox/$install.php" : null;
}

function hub_inbox_ids(string $install): array
{
    $p = hub_inbox_path($install);
    return $p ? array_values(array_filter(hub_data_read($p) ?? [], 'is_string')) : [];
}

function hub_inbox_add(string $install, string $id): void
{
    $p = hub_inbox_path($install);
    if ($p) {
        hub_data_write($p, array_slice(array_merge([$id], hub_inbox_ids($install)), 0, 100));
    }
}

/** Устройство по номеру установки или null. */
function hub_device_find(string $install): ?array
{
    if ($install === '') {
        return null;
    }
    foreach (hub_devices() as $d) {
        if ($d['install'] === $install) {
            return $d;
        }
    }
    return null;
}

/** Короткая подпись устройства: владелец, страна, версия панели. */
function hub_device_label(array $d, bool $owner = true): string
{
    $place = hub_tz_place((string) $d['tz']);
    return ($owner ? ($d['owner'] !== '' ? $d['owner'] : 'не представился') . ' · ' : '') . ($place ? hub_country($place[0]) . ' · ' : '') . 'панель ' . ($d['version'] ?: '?')
        . (($d['partner'] ?? '') !== '' ? ' · через ' . $d['partner'] : '');
}

/** Время последнего сообщения автора в переписке (0, если автор ещё не писал). */
function hub_last_dev_time(array $t): int
{
    $last = ($t['type'] ?? '') === 'msg' ? (int) $t['created'] : 0;
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (($m['from'] ?? '') === 'dev') {
            $last = max($last, (int) $m['time']);
        }
    }
    return $last;
}

/** Отметка «панель забрала» или «пользователь открыл» без изменения порядка в списке. */
function hub_mark(array &$t, string $what): void
{
    $last = hub_last_dev_time($t);
    $end = $t['messages'] ? end($t['messages']) : null;
    if ($last > 0 && (int) ($t[$what] ?? 0) < $last && (!$end || ($end['from'] ?? '') === 'dev')) {
        $t[$what] = time();
        hub_data_write((string) hub_ticket_path($t['id']), $t);
    }
}

function hub_licenses(): array
{
    return hub_data_read(hub_dir() . '/licenses.php') ?? [];
}

function hub_licenses_save(array $l, bool $routine = false): void
{
    hub_data_write(hub_dir() . '/licenses.php', $l);
    hub_seq_bump($routine);
}

function hub_license_new_key(): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $parts = [];
    for ($i = 0; $i < 4; $i++) {
        $p = '';
        for ($j = 0; $j < 5; $j++) {
            $p .= $abc[random_int(0, 31)];
        }
        $parts[] = $p;
    }
    return 'DWR-' . implode('-', $parts);
}

/** Состояние лицензии: pending (ждёт одобрения), revoked (заблокирована), paused (приостановлена), expired, active. */
function hub_license_status(array $lic): string
{
    if (!empty($lic['revoked'])) {
        return 'revoked';
    }
    if (!empty($lic['pending'])) {
        return 'pending';
    }
    if (!empty($lic['paused'])) {
        return 'paused';
    }
    return ($lic['expires'] ?? '') !== '' && strtotime($lic['expires'] . ' 23:59:59') < time() ? 'expired' : 'active';
}

/**
 * Снимок страницы, приложенный к обращению: только JPEG разумного размера. Возвращает его в base64 или ''.
 * Картинка проверяется по содержимому, а не по словам отправителя.
 */
function hub_shot_clean($data): string
{
    if (!is_string($data) || !preg_match('~^data:image/jpeg;base64,([A-Za-z0-9+/]+={0,2})$~', $data, $m) || strlen($m[1]) > 700000) {
        return '';
    }
    $bin = base64_decode($m[1], true);
    if ($bin === false || strncmp($bin, "\xFF\xD8\xFF", 3) !== 0) {
        return '';
    }
    $info = @getimagesizefromstring($bin);
    return $info && $info[2] === IMAGETYPE_JPEG && $info[0] <= 4000 && $info[1] <= 4000 ? $m[1] : '';
}

function hub_shot_path(string $id): ?string
{
    return preg_match('/^[a-f0-9]{12}$/', $id) ? hub_dir() . "/shots/$id.php" : null;
}

/** Снимок обращения в двоичном виде или null. */
function hub_shot_load(string $id): ?string
{
    $p = hub_shot_path($id);
    $d = $p && is_file($p) ? hub_data_read($p) : null;
    $bin = is_array($d) && is_string($d['jpeg'] ?? null) ? base64_decode($d['jpeg'], true) : false;
    return $bin !== false && $bin !== '' ? $bin : null;
}

/** Архив ZIP без сжатия из набора [имя => содержимое]: снимки уже сжаты, а зависеть от расширения zip незачем. */
function hub_zip(array $files): string
{
    $body = $dir = '';
    [$time, $date] = [(int) date('G') << 11 | (int) date('i') << 5 | (int) date('s') >> 1, ((int) date('Y') - 1980) << 9 | (int) date('n') << 5 | (int) date('j')];
    foreach ($files as $name => $data) {
        $name = (string) $name;
        $data = (string) $data;
        $head = pack('vvvvvVVVvv', 20, 0x0800, 0, $time, $date, crc32($data), strlen($data), strlen($data), strlen($name), 0);
        $dir .= "PK\x01\x02" . pack('v', 20) . $head . pack('vvvVV', 0, 0, 0, 0, strlen($body)) . $name;
        $body .= "PK\x03\x04" . $head . $name . $data;
    }
    return $body . $dir . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($dir), strlen($body), 0);
}

/**
 * Уже принятое обращение этой установки, если панель прислала его повторно. Узнаётся по номеру черновика в панели;
 * панели старых версий номер не присылают, для них повтором считается тот же текст в течение 15 минут.
 */
function hub_ticket_same(string $install, string $client, string $text): ?array
{
    foreach (array_slice(hub_inbox_ids($install), 0, 30) as $id) {
        $t = hub_ticket_load($id);
        if (!$t || ($t['install'] ?? '') !== $install || ($t['type'] ?? '') === 'msg') {
            continue;
        }
        $known = (string) ($t['client'] ?? '');
        if ($client !== '' && $known !== '' ? $known === $client : (($t['text'] ?? '') === $text && time() - (int) ($t['created'] ?? 0) < 900)) {
            return $t;
        }
    }
    return null;
}

/** Работа, которую центр делает после ответа панели: уведомления в Telegram не должны задерживать ответ. */
function hub_later(callable $job): void
{
    $GLOBALS['hub_later'][] = $job;
}

function hub_later_run(): void
{
    $jobs = $GLOBALS['hub_later'] ?? [];
    $GLOBALS['hub_later'] = [];
    foreach ($jobs as $job) {
        try {
            $job();
        } catch (Throwable $e) {
            // уведомление не дошло: обращение уже сохранено, оно важнее
        }
    }
}

function hub_notify_later(string $text): void
{
    hub_later(function () use ($text) {
        hub_notify($text);
    });
}

/** Уведомление о новом обращении. Ошибка запоминается и показывается в кабинете. */
function hub_notify(string $text): void
{
    $c = hub_cfg();
    if ($c['tg_token'] === '' || $c['tg_chat'] === '') {
        return;
    }
    [$ok, $err] = hub_tg((string) $c['tg_token'], (string) $c['tg_chat'], $text);
    $f = hub_dir() . '/notify.php';
    if (!$ok) {
        hub_data_write($f, ['time' => time(), 'error' => $err]);
    } elseif (is_file($f)) {
        @unlink($f);
    }
}

function hub_clean_text($v, int $max): string
{
    $s = is_string($v) ? $v : '';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}
