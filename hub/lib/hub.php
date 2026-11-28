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
/**
 * Запрос к Telegram. Возвращает [успех, результат или текст ошибки].
 * Сначала через расширение curl строго по IPv4 (на серверах с неработающим IPv6 обычный запрос зависает),
 * затем обычным запросом PHP.
 */
function hub_tg_call(string $token, string $method, array $params): array
{
    $url = 'https://api.telegram.org/bot' . $token . '/' . $method;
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
