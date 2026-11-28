<?php
/**
 * Dewiar Hub — центр обращений пользователей Dewiar Server Panel.
 * Хранение в файлах, без базы данных. Папку можно просто загрузить на сайт по FTP.
 * Файлы с данными имеют расширение .php и начинаются со строки, прекращающей выполнение:
 * если открыть такой файл в браузере, сервер ничего не покажет.
 */
declare(strict_types=1);

const HUB_VERSION = '1.0';
const HUB_GUARD = "<?php exit; __halt_compiler();\n"; // всё, что ниже этой строки, сервер не выполняет и не разбирает

if (!function_exists('mb_substr')) { // на хостинге может не быть расширения mbstring
    function mb_substr($s, $start, $len = null) { return $len === null ? substr($s, $start) : substr($s, $start, $len); }
    function mb_strlen($s) { return strlen($s); }
}

function hub_dir(): string
{
    return getenv('DEWIAR_HUB_DATA') ?: dirname(__DIR__) . '/data';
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
    if (is_file("$dir/config.php")) {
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
    file_put_contents("$dir/config.php", "<?php\nreturn " . var_export(['admin_hash' => password_hash($pass, PASSWORD_DEFAULT), 'tg_token' => '', 'tg_chat' => ''], true) . ";\n", LOCK_EX);
    file_put_contents("$dir/ADMIN-PASSWORD.php", HUB_GUARD . "Пароль администратора центра обращений: $pass\nПосле первого входа удалите этот файл.\n");
    @chmod($dir, 0750);
    @chmod("$dir/ADMIN-PASSWORD.php", 0640);
    return true;
}

function hub_cfg(): array
{
    static $c = null;
    if ($c === null) {
        $f = hub_dir() . '/config.php';
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($f, true);
        }
        $c = is_file($f) ? (require $f) : [];
        $c += ['admin_hash' => '', 'tg_token' => '', 'tg_chat' => ''];
    }
    return $c;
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
function hub_notify(string $text): void
{
    $c = hub_cfg();
    if ($c['tg_token'] === '' || $c['tg_chat'] === '') {
        return;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 8, 'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['chat_id' => $c['tg_chat'], 'text' => $text, 'disable_web_page_preview' => 'true'])]]);
    @file_get_contents('https://api.telegram.org/bot' . $c['tg_token'] . '/sendMessage', false, $ctx);
}

function hub_clean_text($v, int $max): string
{
    $s = is_string($v) ? $v : '';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}
