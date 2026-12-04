<?php
// Dewiar Hub — приём обращений от панелей и выдача ответов. Вызывается панелями, не людьми.
declare(strict_types=1);
require __DIR__ . '/lib/hub.php';
hub_init();

// После ответа панели, не задерживая его: уведомления в Telegram и, при необходимости, копия данных в Telegram.
register_shutdown_function(function () {
    if (function_exists('session_write_close')) {
        @session_write_close();
    }
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } else { // без FastCGI: ответ уже целиком отправлен с длиной, панель его дочитает и не будет ждать
        @ignore_user_abort(true);
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @flush();
    }
    hub_later_run();
    hub_backup_auto();
});

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function out(array $d, int $code = 200): void
{
    http_response_code($code);
    $body = (string) json_encode($d, JSON_UNESCAPED_UNICODE);
    header('Content-Length: ' . strlen($body)); // панель получает ответ сразу, а не когда центр закончит уведомления
    echo $body;
    exit;
}

$action = (string) ($_GET['a'] ?? '');
$raw = (string) file_get_contents('php://input', false, null, 0, 1500001); // с запасом на снимок страницы
if (strlen($raw) > 1500000) {
    out(['ok' => false, 'error' => 'Сообщение слишком большое'], 413);
}
$in = json_decode($raw, true);
$in = is_array($in) ? $in : [];

if ($action === 'ping') {
    out(['ok' => true, 'hub' => HUB_VERSION]);
}

if ($action === 'license_request') { // панель получает лицензию: сама при первом запуске или по кнопке
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        out(['ok' => false, 'error' => 'Нужен POST'], 405);
    }
    $install = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['install'] ?? '')), 0, 16);
    if (strlen($install) !== 16) {
        out(['ok' => false, 'error' => 'Нет номера установки.'], 400);
    }
    $info = hub_device_info($in['info'] ?? ['version' => $in['version'] ?? '']);
    $lock = hub_lock();
    $all = hub_licenses();
    foreach ($all as $key => $lic) { // с одного сервера — одна лицензия: повторный запрос возвращает прежний ключ
        if (($lic['install'] ?? '') === $install) {
            out(['ok' => true, 'key' => $key, 'status' => hub_license_status($lic), 'owner' => (string) $lic['owner'], 'expires' => (string) $lic['expires']]);
        }
    }
    if (!hub_rate_ok('licreq:' . hub_client_addr(), 6)) {
        out(['ok' => false, 'error' => 'Слишком много запросов с вашего адреса. Повторите через час.'], 429);
    }
    $auto = !empty(hub_cfg()['lic_auto']);
    $owner = hub_clean_text($in['name'] ?? '', 120);
    $key = hub_license_new_key();
    $all = [$key => ['owner' => $owner, 'contact' => hub_clean_text($in['contact'] ?? '', 160), 'purpose' => ($in['purpose'] ?? '') === 'clients' ? 'clients' : (($in['purpose'] ?? '') === 'own' ? 'own' : ''),
        'note' => hub_clean_text($in['comment'] ?? '', 500), 'expires' => '', 'revoked' => false, 'paused' => false, 'pending' => !$auto, 'source' => 'request', 'install' => $install, 'created' => time(),
        'seen' => [$install => ['time' => time(), 'first' => time()] + $info]]] + $all;
    hub_licenses_save($all);
    $place = hub_tz_place($info['tz']);
    hub_notify_later('🖥 Новая установка панели ' . $info['version'] . ($auto ? '' : ' (лицензия ждёт вашего одобрения)') . "\n" . ($owner !== '' ? $owner . "\n" : '')
        . trim(($place ? hub_country($place[0]) . ', ' : '') . $info['tz'] . ' · ' . $info['os'], ' ·') . "\nСайтов: " . $info['sites'] . ($info['partner'] !== '' ? "\nЧерез партнёра: " . $info['partner'] : '') . "\nВсего установок: " . count($all));
    out(['ok' => true, 'key' => $key, 'status' => $auto ? 'active' : 'pending', 'owner' => $owner, 'expires' => '']);
}

if ($action === 'license_profile') { // владелец сервера представился: имя и контакт
    $key = strtoupper(trim((string) ($in['key'] ?? '')));
    $lock = hub_lock();
    $all = hub_licenses();
    $install = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['install'] ?? '')), 0, 16);
    $owner = hub_clean_text($in['name'] ?? '', 120);
    if (!isset($all[$key]) || ($all[$key]['install'] ?? '') !== $install || mb_strlen($owner) < 2 || !hub_rate_ok('licprof:' . hub_client_addr(), 10)) {
        out(['ok' => false, 'error' => 'Не удалось сохранить. Проверьте имя и повторите.'], 400);
    }
    $all[$key]['owner'] = $owner;
    $all[$key]['contact'] = hub_clean_text($in['contact'] ?? '', 160);
    $all[$key]['purpose'] = ($in['purpose'] ?? '') === 'clients' ? 'clients' : 'own';
    $all[$key]['note'] = hub_clean_text($in['comment'] ?? '', 500);
    hub_licenses_save($all);
    hub_notify_later("👤 Владелец панели представился\n" . $owner . "\n" . $all[$key]['contact'] . "\n" . ($all[$key]['purpose'] === 'clients' ? 'Назначение: услуги клиентам' : 'Назначение: свои сайты')
        . ($all[$key]['note'] !== '' ? "\n" . $all[$key]['note'] : ''));
    out(['ok' => true, 'owner' => $owner]);
}

if ($action === 'license') { // панель раз в сутки спрашивает, действует ли ключ, и сообщает общие сведения о сервере
    if (!hub_rate_ok('lic:' . hub_client_addr(), 120)) {
        out(['ok' => false, 'error' => 'Слишком много запросов'], 429);
    }
    $key = strtoupper(trim((string) ($in['key'] ?? '')));
    $lock = hub_lock();
    $all = hub_licenses();
    if (!preg_match('/^DWR(-[A-Z2-9]{5}){4}$/', $key) || !isset($all[$key])) {
        out(['ok' => true, 'status' => 'unknown']);
    }
    $install = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['install'] ?? '')), 0, 16);
    if ($install !== '') { // на одном ключе хранится не больше 50 серверов
        $first = (int) ($all[$key]['seen'][$install]['first'] ?? time());
        $all[$key]['seen'][$install] = ['time' => time(), 'first' => $first] + hub_device_info($in['info'] ?? ['version' => $in['version'] ?? '']);
        if (count($all[$key]['seen']) > 50) {
            uasort($all[$key]['seen'], function ($a, $b) {
                return $b['time'] <=> $a['time'];
            });
            $all[$key]['seen'] = array_slice($all[$key]['seen'], 0, 50, true);
        }
        hub_licenses_save($all, true); // рядовая запись: панель отметилась
    }
    out(['ok' => true, 'status' => hub_license_status($all[$key]), 'owner' => (string) $all[$key]['owner'], 'expires' => (string) $all[$key]['expires']]);
}

if ($action === 'probe') { // панель просит взглянуть на неё снаружи: какие порты её сервера открыты из интернета
    $key = strtoupper(trim((string) ($in['key'] ?? '')));
    $install = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['install'] ?? '')), 0, 16);
    $all = hub_licenses();
    if (strlen($install) !== 16 || !isset($all[$key]) || (!isset($all[$key]['seen'][$install]) && ($all[$key]['install'] ?? '') !== $install)) {
        out(['ok' => false, 'error' => 'Проверка снаружи доступна панели с действующей лицензией'], 403);
    }
    if (!hub_rate_ok('probe:' . $key, 30)) {
        out(['ok' => false, 'error' => 'Слишком много проверок за час, попробуйте позже'], 429);
    }
    // Проверяется только тот адрес, с которого пришёл запрос: чужой адрес указать нельзя.
    // Заголовкам о «настоящем адресе» верим, только если запрос пришёл от своего же сервера (прокси перед PHP).
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $public = function (string $a): bool {
        return (bool) filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    };
    if (!$public($ip)) {
        $fwd = trim(explode(',', (string) ($_SERVER['HTTP_X_REAL_IP'] ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')))[0]);
        $ip = $public($fwd) ? $fwd : $ip;
    }
    if (!$public($ip) && !getenv('DEWIAR_HUB_PROBE_LOCAL')) {
        out(['ok' => false, 'error' => 'Не удалось определить внешний адрес сервера'], 400);
    }
    $ports = array_slice(array_values(array_unique(array_filter(array_map('intval', (array) ($in['ports'] ?? [])), function ($p) {
        return $p > 0 && $p < 65536;
    }))), 0, 24);
    $host = strpos($ip, ':') !== false ? "[$ip]" : $ip;
    $socks = [];
    $open = [];
    foreach ($ports as $p) {
        $open[$p] = false;
        $s = @stream_socket_client("tcp://$host:$p", $en, $es, 3, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if ($s) {
            stream_set_blocking($s, false);
            $socks[$p] = $s;
        }
    }
    $until = microtime(true) + 3.0;
    while ($socks && microtime(true) < $until) {
        $r = null;
        $w = array_values($socks);
        $e = array_values($socks);
        if (@stream_select($r, $w, $e, 0, 200000) === false) {
            break;
        }
        foreach ($socks as $p => $s) {
            if (in_array($s, $w, true) || in_array($s, $e, true)) {
                $open[$p] = @stream_socket_get_name($s, true) !== false; // имя собеседника есть только у состоявшегося соединения
                fclose($s);
                unset($socks[$p]);
            }
        }
    }
    foreach ($socks as $s) {
        fclose($s);
    }
    out(['ok' => true, 'ip' => $ip, 'ports' => $open, 'checked' => time()]);
}

if ($action === 'inbox') { // панель спрашивает, не написал ли ей автор
    if (!hub_rate_ok('inbox:' . hub_client_addr(), 120)) {
        out(['ok' => false, 'error' => 'Слишком много запросов'], 429);
    }
    $install = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['install'] ?? '')), 0, 16);
    $key = strtoupper(trim((string) ($in['key'] ?? '')));
    $all = hub_licenses();
    // Сообщения отдаются только панели, которая знает и свой номер установки, и ключ лицензии этого сервера.
    if (strlen($install) !== 16 || !isset($all[$key]) || (!isset($all[$key]['seen'][$install]) && ($all[$key]['install'] ?? '') !== $install)) {
        out(['ok' => true, 'items' => []]);
    }
    $have = array_flip(array_filter((array) ($in['have'] ?? []), 'is_string'));
    $items = $news = [];
    foreach (hub_inbox_ids($install) as $id) {
        $t = hub_ticket_load($id);
        if (!$t || ($t['install'] ?? '') !== $install) {
            continue;
        }
        if (($t['type'] ?? '') === 'msg' && !isset($have[$id])) { // новое письмо автора: отдаём целиком
            $items[] = ['id' => $t['id'], 'key' => $t['key'], 'text' => $t['text'], 'created' => (int) $t['created'], 'status' => $t['status'], 'messages' => $t['messages']];
            hub_mark($t, 'delivered');
            continue;
        }
        $end = $t['messages'] ? end($t['messages']) : null;
        if ($end && ($end['from'] ?? '') === 'dev' && (int) ($t['delivered'] ?? 0) < hub_last_dev_time($t)) {
            $news[] = $id; // в известной панели переписке есть ответ, который она ещё не забрала
        }
    }
    out(['ok' => true, 'items' => $items, 'news' => $news]);
}

if ($action === 'submit') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        out(['ok' => false, 'error' => 'Нужен POST'], 405);
    }
    if (!hub_rate_ok(hub_client_addr())) {
        out(['ok' => false, 'error' => 'Слишком много обращений за час, попробуйте позже'], 429);
    }
    $type = ($in['type'] ?? '') === 'idea' ? 'idea' : 'bug';
    $text = hub_clean_text($in['text'] ?? '', 6000);
    if (mb_strlen($text) < 5) {
        out(['ok' => false, 'error' => 'Опишите подробнее'], 400);
    }
    $install = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['install'] ?? '')), 0, 16);
    $client = substr((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['lid'] ?? '')), 0, 20);
    // Повторная отправка того же обращения (панель не дождалась ответа и повторила, человек обновил страницу):
    // второе обращение не создаётся, панель получает номер и ключ уже принятого.
    if (($dup = hub_ticket_same($install, $client, $text)) !== null) {
        out(['ok' => true, 'id' => $dup['id'], 'key' => $dup['key'], 'again' => true]);
    }
    $shot = $type === 'bug' ? hub_shot_clean($in['shot'] ?? '') : '';
    $t = ['id' => bin2hex(random_bytes(6)), 'key' => bin2hex(random_bytes(16)), 'type' => $type, 'text' => $text, 'client' => $client, 'shot' => $shot !== '',
        'contact' => hub_clean_text($in['contact'] ?? '', 200), 'page' => hub_clean_text($in['page'] ?? '', 200),
        'version' => hub_clean_text($in['version'] ?? '', 20), 'install' => $install,
        'diag' => is_array($in['diag'] ?? null) ? $in['diag'] : null, 'created' => time(), 'status' => 'new',
        'messages' => [], 'unread' => true, 'from' => substr(sha1(hub_client_addr()), 0, 10)];
    if ($shot !== '') { // снимок лежит отдельно от обращения: списки обращений остаются лёгкими
        hub_data_write((string) hub_shot_path($t['id']), ['jpeg' => $shot]);
    }
    hub_ticket_save($t);
    hub_inbox_add((string) $t['install'], $t['id']); // чтобы панель одним запросом узнавала, где появился ответ
    $d = hub_device_find((string) $t['install']);
    hub_notify_later(($type === 'bug' ? '🐞 Ошибка' : '💡 Идея') . ' · ' . ($d ? hub_device_label($d) : 'панель ' . $t['version']) . "\n" . mb_substr($text, 0, 500));
    out(['ok' => true, 'id' => $t['id'], 'key' => $t['key']]);
}

// Дальше нужен номер обращения и его секретный ключ: их знает только панель, которая его создала.
$t = hub_ticket_load((string) ($_GET['id'] ?? ''));
if (!$t || !hash_equals((string) $t['key'], (string) ($_GET['key'] ?? ''))) {
    out(['ok' => false, 'error' => 'Обращение не найдено'], 404);
}

if ($action === 'thread') {
    hub_mark($t, 'delivered'); // панель забрала ответ
    if (!empty($_GET['seen'])) { // переписку открыл человек
        hub_mark($t, 'read');
    }
    out(['ok' => true, 'status' => $t['status'], 'messages' => $t['messages']]);
}

if ($action === 'reply') {
    if (!hub_rate_ok(hub_client_addr(), 30)) {
        out(['ok' => false, 'error' => 'Слишком много сообщений за час'], 429);
    }
    $text = hub_clean_text($in['text'] ?? '', 6000);
    if (mb_strlen($text) < 2) {
        out(['ok' => false, 'error' => 'Пустое сообщение'], 400);
    }
    if (count($t['messages']) >= 200) {
        out(['ok' => false, 'error' => 'В обращении слишком много сообщений'], 400);
    }
    $t['messages'][] = ['from' => 'user', 'text' => $text, 'time' => time()];
    $t['status'] = 'new';
    $t['unread'] = true;
    hub_ticket_save($t);
    $d = hub_device_find((string) ($t['install'] ?? ''));
    hub_notify_later('💬 ' . ($t['type'] === 'msg' ? 'Ответ на ваше сообщение' : 'Ответ пользователя по обращению ' . $t['id']) . ($d ? "\n" . hub_device_label($d) : '') . "\n" . mb_substr($text, 0, 500));
    out(['ok' => true]);
}

out(['ok' => false, 'error' => 'Неизвестный запрос'], 400);
