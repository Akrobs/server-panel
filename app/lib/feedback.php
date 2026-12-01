<?php
/**
 * Обратная связь: сообщения об ошибках и идеи, отправка в центр обращений разработчика,
 * ответы разработчика прямо в панели. Пользователь видит всё, что уходит с его сервера.
 * Разработчик может написать и первым: такие сообщения (тип msg) панель забирает из центра сама
 * и показывает только администратору.
 */
declare(strict_types=1);

function fb_dir(): string
{
    $d = cfg()['data_dir'] . '/feedback';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function fb_load(string $id): ?array
{
    if (!preg_match('/^[a-f0-9]{10}$/', $id)) {
        return null;
    }
    $t = json_decode((string) @file_get_contents(fb_dir() . "/$id.json"), true);
    return is_array($t) ? $t : null;
}

function fb_save(array $t): void
{
    file_put_contents(fb_dir() . "/{$t['lid']}.json", json_encode($t, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
}

function fb_all(): array
{
    $out = [];
    foreach (glob(fb_dir() . '/*.json') ?: [] as $f) {
        $t = json_decode((string) file_get_contents($f), true);
        if (is_array($t) && isset($t['lid'])) {
            $out[] = $t;
        }
    }
    usort($out, function ($a, $b) {
        return $b['time'] <=> $a['time'];
    });
    return $out;
}

/** Случайный номер установки: по нему разработчик видит, что обращения пришли с одного сервера, но не знает с какого. */
function install_id(): string
{
    $f = cfg()['data_dir'] . '/install-id';
    $id = trim((string) @file_get_contents($f));
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
        $id = bin2hex(random_bytes(8));
        @file_put_contents($f, $id);
    }
    return $id;
}

/** Адрес центра обращений. Хранится в репозитории панели, чтобы его можно было сменить без обновления панелей. */
function hub_url(): string
{
    $c = cfg();
    if (isset($c['hub_url'])) {
        return (string) $c['hub_url'];
    }
    $f = $c['data_dir'] . '/cache-hub.txt';
    if (!is_file($f) || time() - filemtime($f) > 21600) {
        @touch($f); // сразу отмечаем попытку; если GitHub недоступен, остаёмся на прежнем адресе
        $u = github_raw('HUB');
        if (preg_match('~^https://[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-/]*)?$~', $u)) {
            @file_put_contents($f, rtrim($u, '/') . '/');
        }
    }
    $u = trim((string) @file_get_contents($f));
    if ($u === '') { // адрес, пришедший вместе с панелью
        $u = trim((string) @file_get_contents(__DIR__ . '/../HUB'));
        $u = preg_match('~^https://[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-/]*)?$~', $u) ? rtrim($u, '/') . '/' : '';
    }
    return $u;
}

function http_json(string $url, ?array $body = null, int $timeout = 12): ?array
{
    $opt = ['timeout' => $timeout, 'ignore_errors' => true, 'header' => "Content-Type: application/json\r\nUser-Agent: DewiarPanel/" . DSP_VERSION . "\r\n"];
    if ($body !== null) {
        $opt['method'] = 'POST';
        $opt['content'] = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    @error_clear_last();
    $raw = @file_get_contents($url, false, stream_context_create(['http' => $opt]));
    $d = json_decode((string) $raw, true);
    if (!is_array($d)) { // запоминаем причину, чтобы показать её человеку
        $e = error_get_last();
        $GLOBALS['http_json_error'] = $raw === false ? trim((string) preg_replace(['~^.*?\):\s*~', '~^Failed to open stream:\s*~i'], '', (string) ($e['message'] ?? 'нет ответа')))
            : 'сервер ответил не так, как ожидалось' . (isset($http_response_header[0]) ? ' (' . $http_response_header[0] . ')' : '');
    }
    return is_array($d) ? $d : null;
}

/**
 * Запрос к центру на dewiar.pro через помощника: сначала напрямую, при неудаче через прокси, если он задан.
 * Причина неудачи остаётся в $GLOBALS['http_json_error'].
 */
function hub_call(string $query, ?array $body = null, int $timeout = 12): ?array
{
    $hub = hub_url();
    if ($hub === '') {
        $GLOBALS['http_json_error'] = 'адрес центра неизвестен';
        return null;
    }
    if (!empty($GLOBALS['hub_down'])) { // центр только что не ответил: в этом же запросе больше не ждём
        $GLOBALS['http_json_error'] = (string) $GLOBALS['hub_down'];
        return null;
    }
    @set_time_limit($timeout * 2 + 30);
    [$rc, $out] = helper(['hub-request'], (string) json_encode(['hub' => $hub, 'query' => $query, 'body' => $body, 'timeout' => $timeout], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    $r = json_decode($out, true);
    if (!is_array($r)) {
        $GLOBALS['http_json_error'] = 'помощник панели не ответил';
        return null;
    }
    $GLOBALS['hub_via'] = (string) ($r['via'] ?? '');
    $d = json_decode((string) ($r['body'] ?? ''), true);
    if (!is_array($d)) {
        $GLOBALS['http_json_error'] = ($r['error'] ?? '') !== '' ? (string) $r['error'] : 'центр ответил не так, как ожидалось (код ' . (int) ($r['code'] ?? 0) . ')';
        $GLOBALS['hub_down'] = $GLOBALS['http_json_error'];
        @touch(cfg()['data_dir'] . '/hub-down'); // фоновые проверки подождут 15 минут
        return null;
    }
    @unlink(cfg()['data_dir'] . '/hub-down');
    return $d;
}

/** Центр недавно не отвечал: фоновые проверки пока не делаем, чтобы не задерживать страницы. Кнопки работают всегда. */
function hub_resting(): bool
{
    $f = cfg()['data_dir'] . '/hub-down';
    return is_file($f) && time() - filemtime($f) < 900;
}

/** Отправка обращения в центр. Возвращает [успех, сообщение]. */
function fb_send(array &$t): array
{
    if (!in_array($t['status'], ['draft', 'local'], true)) { // уже отправлено: повторная отправка формы (обновили страницу) второе обращение не создаёт
        return [true, 'Обращение уже отправлено. Ответ появится здесь же.'];
    }
    $hub = hub_url();
    if ($hub === '') {
        return [false, 'Центр обращений ещё не подключён. Скачайте пакет и передайте его разработчику любым удобным способом.'];
    }
    // lid — номер черновика: по нему центр узнаёт повторную отправку и не заводит второе обращение
    $body = ['type' => $t['type'], 'text' => $t['text'], 'contact' => $t['contact'], 'page' => $t['page'],
        'version' => DSP_VERSION, 'install' => install_id(), 'lid' => $t['lid'], 'diag' => $t['diag']];
    $shot = fb_shot_data($t);
    // Со снимком запрос не должен превысить мегабайт: столько по умолчанию принимает nginx перед центром. Не помещается — уходит без снимка.
    if ($shot !== null && strlen($shot) + strlen((string) json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE)) < 950000) {
        $body['shot'] = $shot;
    }
    $r = hub_call('a=submit', $body, 25);
    if (!$r) {
        return [false, 'Центр обращений не ответил. Обращение сохранено в панели, отправку можно повторить позже.'];
    }
    if (empty($r['ok'])) {
        return [false, 'Центр обращений не принял сообщение: ' . (string) ($r['error'] ?? 'ошибка')];
    }
    $t['hub_id'] = (string) $r['id'];
    $t['hub_key'] = (string) $r['key'];
    $t['status'] = 'sent';
    $t['sent'] = time();
    fb_save($t);
    return [true, 'Обращение отправлено. Ответ появится здесь же.'];
}

/**
 * Забирает ответы разработчика. Возвращает true, если появились новые.
 * $seen = true означает, что переписку открыл человек: разработчик увидит отметку «прочитано».
 */
function fb_poll(array &$t, bool $seen = false): bool
{
    if (empty($t['hub_id']) || ($hub = hub_url()) === '') {
        return false;
    }
    $r = hub_call('a=thread&id=' . $t['hub_id'] . '&key=' . $t['hub_key'] . ($seen ? '&seen=1' : ''), null, 6);
    if (!$r || empty($r['ok'])) {
        return false;
    }
    $new = count($r['messages']) > count($t['messages'] ?? []);
    $last = $r['messages'] ? end($r['messages']) : null;
    $t['messages'] = $r['messages'];
    $t['status'] = $r['status'] === 'closed' ? 'closed' : ($r['status'] === 'answered' ? 'answered' : 'sent');
    if ($new && $last && $last['from'] === 'dev') {
        $t['unread'] = true;
    }
    $t['polled'] = time();
    fb_save($t);
    return $new;
}

/**
 * Забирает из центра сообщения, которые разработчик написал владельцу этого сервера первым.
 * Центр отдаёт их только панели, знающей и номер установки, и ключ лицензии. Возвращает число новых.
 */
function fb_inbox(): int
{
    $key = (string) license_state()['key'];
    if ($key === '' || hub_url() === '') {
        return 0;
    }
    $f = cfg()['data_dir'] . '/feedback-inbox.json';
    @touch(cfg()['data_dir'] . '/feedback-inbox-poll');
    $have = json_decode((string) @file_get_contents($f), true);
    $have = is_array($have) ? array_values(array_filter($have, 'is_string')) : [];
    $r = hub_call('a=inbox', ['install' => install_id(), 'key' => $key, 'have' => $have], 6);
    if (!$r || empty($r['ok']) || !is_array($r['items'] ?? null)) {
        return 0;
    }
    // Центр заодно называет переписки, где появился ответ: их панель забирает сразу, не дожидаясь очереди.
    $GLOBALS['fb_news'] = array_values(array_filter((array) ($r['news'] ?? []), 'is_string'));
    $n = 0;
    foreach ($r['items'] as $it) {
        $id = (string) ($it['id'] ?? '');
        $k = (string) ($it['key'] ?? '');
        if (!preg_match('/^[a-f0-9]{12}$/', $id) || !preg_match('/^[a-f0-9]{32}$/', $k) || in_array($id, $have, true) || !is_string($it['text'] ?? null)) {
            continue;
        }
        $msgs = [];
        foreach ((array) ($it['messages'] ?? []) as $m) {
            if (is_array($m) && is_string($m['text'] ?? null)) {
                $msgs[] = ['from' => ($m['from'] ?? '') === 'dev' ? 'dev' : 'user', 'text' => mb_substr($m['text'], 0, 6000), 'time' => (int) ($m['time'] ?? 0)];
            }
        }
        $t = ['lid' => bin2hex(random_bytes(5)), 'type' => 'msg', 'text' => mb_substr($it['text'], 0, 6000), 'contact' => '', 'page' => '', 'time' => (int) ($it['created'] ?? time()),
            'status' => ($it['status'] ?? '') === 'closed' ? 'closed' : 'answered', 'messages' => $msgs, 'version' => DSP_VERSION, 'diag' => null, 'hub_id' => $id, 'hub_key' => $k, 'unread' => true, 'polled' => time()];
        fb_save($t);
        $have[] = $id;
        $n++;
    }
    if ($n) { // запоминаем полученное: убранное из списка сообщение второй раз не придёт
        @file_put_contents($f, json_encode(array_slice($have, -300)), LOCK_EX);
    }
    return $n;
}

/** Пора ли спросить центр о новых сообщениях разработчика (не чаще раза в $every секунд). */
function fb_inbox_due(int $every): bool
{
    $stamp = cfg()['data_dir'] . '/feedback-inbox-poll';
    return !is_file($stamp) || time() - filemtime($stamp) > $every;
}

/** Видит ли текущий пользователь это обращение: сообщения разработчика адресованы владельцу сервера. */
function fb_visible(array $t): bool
{
    return ($t['type'] ?? '') !== 'msg' || can('admin');
}

/**
 * Сколько обращений с непрочитанным ответом. С $poll = true (фоновый запрос страницы) не чаще раза
 * в 20 минут спрашивает центр обращений о новых ответах; обычный показ страницы сеть не трогает.
 */
function fb_unread(bool $poll = false, bool $now = false): int
{
    // $now: человек открыл «Обращения» — проверяем сразу, но всё равно в фоне, страница не ждёт
    $poll = $poll && !hub_resting();
    $GLOBALS['fb_changed'] = 0;
    if ($poll && fb_inbox_due($now ? 45 : 600)) {
        $GLOBALS['fb_changed'] += fb_inbox();
    }
    $all = fb_all();
    $done = [];
    $left = 5;
    foreach ($all as $k => $t) { // переписки, о которых центр сказал: есть новый ответ
        if ($poll && $left > 0 && !hub_resting() && !empty($t['hub_id']) && in_array($t['hub_id'], (array) ($GLOBALS['fb_news'] ?? []), true)) {
            $GLOBALS['fb_changed'] += fb_poll($all[$k]) ? 1 : 0;
            $done[$t['hub_id']] = true;
            $left--;
        }
    }
    // Остальные открытые обращения — по очереди и редко: на случай, если центр о них не сообщает (старые обращения, панель без лицензии)
    $stamp = cfg()['data_dir'] . '/feedback-poll';
    if ($poll && $all && (!is_file($stamp) || time() - filemtime($stamp) > ($now ? 45 : 1200))) {
        @touch($stamp);
        $left = 3;
        foreach ($all as $k => $t) {
            if ($left > 0 && !hub_resting() && !empty($t['hub_id']) && !isset($done[$t['hub_id']]) && ($t['status'] ?? '') !== 'closed' && time() - (int) $t['time'] < 90 * 86400) {
                $GLOBALS['fb_changed'] += fb_poll($all[$k]) ? 1 : 0;
                $left--;
            }
        }
    }
    $n = 0;
    foreach ($all as $t) {
        $n += !empty($t['unread']) && fb_visible($t) ? 1 : 0;
    }
    return $n;
}

/** Предел длины одного сообщения: столько принимает центр обращений. */
const FB_MAX = 6000;

/** Текст из формы: переводы строк приводятся к одному знаку, чтобы длина считалась так же, как её видит человек. */
function fb_text(string $raw): string
{
    return trim(str_replace(["\r\n", "\r"], "\n", $raw));
}

/**
 * Замечание о длине или null. Длинный текст панель не обрезает молча: человек должен знать, что дошло не всё.
 * Раньше обращение просто укорачивалось до 6000 знаков, и конец подробного описания терялся.
 */
function fb_text_error(string $text): ?string
{
    $n = mb_strlen($text);
    if ($n < 5) {
        return 'Опишите подробнее: что вы делали и что получилось.';
    }
    return $n > FB_MAX ? 'Текст длиннее ' . FB_MAX . " знаков: сейчас в нём $n. Сократите его или отправьте по частям: продолжение можно дописать ответом в этом же обращении. Ничего не потеряно, текст остался в поле." : null;
}

function fb_package(array $t): array
{
    unset($t['hub_key']);
    if (($shot = fb_shot_data($t)) !== null) {
        $t['shot'] = $shot; // в пакете снимок лежит целиком: файл передают разработчику как есть
    }
    return ['dewiar_report' => 1] + $t;
}

/**
 * Снимок страницы, который браузер сделал в момент нажатия на жучка. Принимается только JPEG разумного размера;
 * проверяется содержимое, а не заявленный тип. Возвращает двоичные данные или null.
 */
function fb_shot_decode(string $data): ?string
{
    if (!preg_match('~^data:image/jpeg;base64,([A-Za-z0-9+/]+={0,2})$~', $data, $m) || strlen($m[1]) > 700000) {
        return null;
    }
    $bin = base64_decode($m[1], true);
    if ($bin === false || strncmp($bin, "\xFF\xD8\xFF", 3) !== 0) {
        return null;
    }
    $info = @getimagesizefromstring($bin);
    return $info && $info[2] === IMAGETYPE_JPEG && $info[0] <= 4000 && $info[1] <= 4000 ? $bin : null;
}

function fb_shot_file(array $t): string
{
    return fb_dir() . "/{$t['lid']}.jpg";
}

/** Снимок обращения в виде data:-адреса или null, если его нет. */
function fb_shot_data(array $t): ?string
{
    $bin = !empty($t['shot']) ? @file_get_contents(fb_shot_file($t)) : false;
    return is_string($bin) && $bin !== '' ? 'data:image/jpeg;base64,' . base64_encode($bin) : null;
}

/** Миниатюра снимка на странице обращения: по нажатию открывается в полный размер. */
function fb_shot_view(array $t): string
{
    if (empty($t['shot']) || !is_file(fb_shot_file($t))) {
        return '';
    }
    $src = '?p=feedback&amp;shot=' . e($t['lid']);
    return '<a class="fb-shot" href="' . $src . '" target="_blank" rel="noopener" title="Открыть снимок в полный размер"><img src="' . $src . '" alt="Снимок страницы панели" loading="lazy"></a>';
}

function page_feedback(): void
{
    $types = ['bug' => ['Ошибка', 'bug', 'rose'], 'idea' => ['Идея', 'bulb', 'amber'], 'msg' => ['Сообщение разработчика', 'mail', 'teal']];
    $msgStates = ['answered' => ['ok', 'От разработчика'], 'sent' => ['none', 'Вы ответили'], 'closed' => ['none', 'Закрыто']];
    $states = ['draft' => ['none', 'Черновик'], 'local' => ['warn', 'Не отправлено'], 'sent' => ['warn', 'Ждёт ответа'], 'answered' => ['ok', 'Есть ответ'], 'closed' => ['none', 'Закрыто']];
    $admin = can('admin');
    $result = null;
    $op = form_post();
    $id = (string) ($_GET['id'] ?? '');

    if (isset($_GET['shot'])) {
        $t = fb_load((string) $_GET['shot']);
        if (!$t || !fb_visible($t) || empty($t['shot']) || !is_file(fb_shot_file($t))) {
            http_response_code(404);
            return;
        }
        header('Content-Type: image/jpeg');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        readfile(fb_shot_file($t));
        return;
    }
    if (isset($_GET['dl']) && ($t = fb_load((string) $_GET['dl'])) && fb_visible($t)) {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="dewiar-' . $t['type'] . '-' . $t['lid'] . '.json"');
        echo json_encode(fb_package($t), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        return;
    }

    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'prepare') {
        $type = ($_POST['type'] ?? '') === 'idea' ? 'idea' : 'bug';
        $text = fb_text((string) ($_POST['text'] ?? ''));
        if (($why = fb_text_error($text)) !== null) {
            $result = [1, $why];
        } else {
            $t = ['lid' => bin2hex(random_bytes(5)), 'type' => $type, 'text' => $text, 'contact' => mb_substr(trim((string) ($_POST['contact'] ?? '')), 0, 200),
                'page' => mb_substr(preg_replace('/[^a-z0-9_&=.\-]/i', '', (string) ($_POST['from'] ?? '')), 0, 80), 'time' => time(), 'status' => 'draft', 'messages' => [],
                'version' => DSP_VERSION, 'diag' => null];
            if ($admin && !empty($_POST['inc_diag'])) { // диагностику может приложить только администратор
                @set_time_limit(120);
                [$rc, $out] = helper(['diag-bundle'], (string) json_encode(['domains' => !empty($_POST['inc_domains']), 'nginx' => !empty($_POST['inc_nginx'])]));
                $diag = json_decode($out, true);
                $t['diag'] = is_array($diag) ? $diag : ['error' => mb_substr($out, 0, 2000)];
                $t['diag']['browser'] = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
                $t['diag']['actions'] = array_map(function ($r) {
                    return [date('c', (int) $r[0]), $r[3], $r[5]];
                }, audit_read(25));
                $t['diag']['slow_pages'] = array_map(function ($r) { // что задерживало страницы панели
                    return [date('c', (int) $r[0]), $r[1], $r[3], $r[4]];
                }, perf_read(20));
            }
            if ($type === 'bug' && ($bin = fb_shot_decode((string) ($_POST['shot'] ?? ''))) !== null) {
                $t['shot'] = (bool) @file_put_contents(fb_shot_file($t), $bin, LOCK_EX);
                @chmod(fb_shot_file($t), 0600);
            }
            fb_save($t);
            header('Location: ?p=feedback&id=' . $t['lid']);
            exit;
        }
    } elseif (in_array($op, ['send', 'save', 'savedl', 'nodiag', 'noshot', 'reply', 'delete', 'read'], true) && ($t = fb_load((string) ($_POST['id'] ?? ''))) && fb_visible($t)) {
        $id = $t['lid'];
        $editable = in_array($t['status'], ['draft', 'local'], true); // пока обращение не ушло, его можно править
        $bad = null;
        if ($editable && in_array($op, ['send', 'save', 'savedl'], true) && isset($_POST['text'])) {
            $text = fb_text((string) $_POST['text']);
            if (($why = fb_text_error($text)) !== null) {
                $bad = [1, $why];
            } else {
                $t['text'] = $text;
                $t['contact'] = mb_substr(trim((string) ($_POST['contact'] ?? $t['contact'])), 0, 200);
                fb_save($t);
            }
        }
        if ($bad) {
            $result = $bad;
        } elseif ($op === 'send') {
            [$ok, $msg] = fb_send($t);
            if (!$ok && $t['status'] === 'draft') {
                $t['status'] = 'local';
                fb_save($t);
            }
            $result = [$ok ? 0 : 1, $msg];
        } elseif ($op === 'savedl') { // пакет скачивается с тем текстом, который сейчас в поле
            header('Location: ?p=feedback&dl=' . $id);
            exit;
        } elseif ($op === 'save') {
            $result = $editable ? [0, 'Черновик сохранён. Разработчику он уйдёт, когда вы нажмёте «Отправить».'] : [1, 'Обращение уже отправлено: дополнить его можно сообщением ниже.'];
        } elseif ($op === 'nodiag') {
            if ($editable) {
                $t['diag'] = null;
                fb_save($t);
            }
            $result = [0, 'Диагностика убрана: уйдут только текст, версия панели и название страницы.'];
        } elseif ($op === 'noshot') {
            if ($editable) {
                @unlink(fb_shot_file($t));
                unset($t['shot']);
                fb_save($t);
            }
            $result = [0, 'Снимок страницы убран.'];
        } elseif ($op === 'reply') {
            $text = fb_text((string) ($_POST['text'] ?? ''));
            if (mb_strlen($text) > FB_MAX) {
                $result = [1, 'Сообщение длиннее ' . FB_MAX . ' знаков: сейчас в нём ' . mb_strlen($text) . '. Отправьте его двумя частями. Текст остался в поле.'];
            } else {
                $r = ($text !== '' && !empty($t['hub_id'])) ? hub_call('a=reply&id=' . $t['hub_id'] . '&key=' . $t['hub_key'], ['text' => $text]) : null;
                $result = !empty($r['ok']) ? [0, 'Сообщение отправлено.'] : [1, 'Не удалось отправить: ' . (string) ($r['error'] ?? 'центр обращений не ответил')];
                fb_poll($t);
            }
        } elseif ($op === 'delete') {
            @unlink(fb_dir() . "/{$t['lid']}.json");
            @unlink(fb_shot_file($t));
            header('Location: ?p=feedback');
            exit;
        }
        if ($result && !$bad && ($result[0] === 0 || $op === 'send')) { // после действия открываем страницу заново: обновление страницы не повторит отправку
            $_SESSION['flash'] = $result;
            header('Location: ?p=feedback&id=' . $id);
            exit;
        }
    }
    if ($result === null && isset($_SESSION['flash'])) {
        $result = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }

    ob_start();
    if ($result) {
        echo '<p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . e($result[1]) . '</p>';
    }

    /* --- одно обращение --- */
    if ($id !== '' && ($t = fb_load($id)) && fb_visible($t)) {
        $mine = $t['type'] !== 'msg'; // переписку начал пользователь панели
        if (!empty($t['hub_id']) && !hub_resting() && (!empty($t['unread']) || time() - (int) ($t['polled'] ?? 0) > 20)) {
            fb_poll($t, true); // заодно разработчик узнаёт, что сообщение открыли
        }
        if (!empty($t['unread'])) {
            $t['unread'] = false;
            fb_save($t);
        }
        $st = (!$mine ? ($msgStates[$t['status']] ?? null) : null) ?? ($states[$t['status']] ?? $states['draft']);
        $form = function (string $op, string $label, string $cls = '') use ($t): string {
            return '<form method="post" action="?p=feedback&amp;id=' . e($t['lid']) . '" style="display:inline">' . csrf_field() . '<input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="id" value="' . e($t['lid'])
                . '"><button class="btn ' . $cls . '" type="submit">' . $label . '</button></form>';
        };
        $draft = in_array($t['status'], ['draft', 'local'], true);
        $head = '<div class="fb-meta">' . icon($types[$t['type']][1], $types[$t['type']][2], 26) . '<b>' . $types[$t['type']][0] . '</b><span class="badge ' . $st[0] . '">' . $st[1] . '</span><span class="muted">'
            . date('d.m.Y H:i', (int) $t['time']) . '</span></div>';
        echo '<p><a class="btn" href="?p=feedback">← Все обращения</a></p>';
        if ($draft) {
            // Черновик: текст и контакт правятся прямо здесь. Кнопки «Удалить» и «Убрать диагностику» относятся к своим формам (атрибут form).
            $hub = hub_url();
            $here = '?p=feedback&amp;id=' . e($t['lid']);
            $hid = csrf_field() . '<input type="hidden" name="id" value="' . e($t['lid']) . '">';
            $posted = isset($_POST['text']) && $result && $result[0] !== 0; // правка не принята: показываем то, что человек ввёл
            echo '<form id="fb-noshot" method="post" action="' . $here . '">' . $hid . '<input type="hidden" name="op" value="noshot"></form>'
                . '<form id="fb-del" method="post" action="' . $here . '" data-confirm="Удалить черновик? Текст и приложенная диагностика пропадут.">' . $hid . '<input type="hidden" name="op" value="delete"></form>'
                . '<form id="fb-nodiag" method="post" action="' . $here . '">' . $hid . '<input type="hidden" name="op" value="nodiag"></form>';
            echo '<form class="panel form wide" method="post" action="' . $here . '" data-fb-draft>' . $hid . '<button type="submit" name="op" value="save" hidden></button>' . $head
                . '<label>' . ($t['type'] === 'bug' ? 'Что пошло не так' : 'Ваша идея') . ' <span class="muted">пока обращение не отправлено, текст можно править и дополнять</span>'
                . '<textarea name="text" rows="' . max(5, min(16, substr_count((string) $t['text'], "\n") + 3)) . '" required data-max="' . FB_MAX . '">' . e($posted ? (string) $_POST['text'] : (string) $t['text']) . '</textarea></label>'
                . '<label>Как с вами связаться <span class="muted">необязательно: ответ и так придёт в панель</span><input name="contact" placeholder="почта или Telegram" value="' . e($posted ? (string) ($_POST['contact'] ?? '') : (string) $t['contact']) . '"></label>'
                . '<h2 style="margin:8px 0 -8px">Что будет отправлено</h2><p>' . ($hub !== '' ? 'Сообщение уйдёт разработчику панели на <span class="mono">' . e((string) parse_url($hub, PHP_URL_HOST)) . '</span>.' : 'Центр обращений ещё не подключён: скачайте пакет и передайте его разработчику любым удобным способом.')
                . ' Вместе с текстом отправляются версия панели и название страницы.' . ($t['diag'] ? ' Ниже — диагностика, которую вы приложили. Пароли, токены, ключи и почтовые адреса из неё вырезаны.' : ' Диагностика не приложена.') . '</p>';
            if (($shot = fb_shot_view($t)) !== '') {
                echo '<div class="fb-shot-row">' . $shot . '<div><b>Снимок страницы</b><p class="muted">То, что было на экране, когда вы нажали на жучка. Пароли в полях и показанные панелью ключи скрыты. Если на снимке есть лишнее, уберите его.</p>'
                    . '<button class="btn" type="submit" form="fb-noshot">Убрать снимок</button></div></div>';
            }
            if ($t['diag']) {
                echo '<details><summary class="muted" style="cursor:pointer">Показать диагностику целиком (' . number_format(strlen((string) json_encode($t['diag'])) / 1024, 0, ',', ' ') . ' КБ)</summary><pre class="code" style="margin-top:10px">'
                    . e((string) json_encode($t['diag'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) . '</pre></details>';
            }
            echo '<div class="fb-actions">' . ($hub !== '' ? '<button class="btn primary" type="submit" name="op" value="send">' . ($t['status'] === 'local' ? 'Повторить отправку' : 'Отправить') . '</button>' : '')
                . '<button class="btn" type="submit" name="op" value="save">Сохранить черновик</button>'
                . '<button class="btn" type="submit" name="op" value="savedl">Скачать пакет</button>'
                . ($t['diag'] ? '<button class="btn" type="submit" form="fb-nodiag">Убрать диагностику</button>' : '')
                . '<span class="grow"></span><button class="btn danger" type="submit" form="fb-del">Удалить</button></div></form>';
        } else {
            echo '<section class="panel">' . $head . '<div class="bubble ' . ($mine ? 'me' : 'dev') . '">' . ($mine ? '' : '<small>Разработчик панели · ' . date('d.m.Y H:i', (int) $t['time']) . '</small>') . nl2br(e($t['text']))
                . (($shot = fb_shot_view($t)) !== '' ? '<div class="fb-shot-sent">' . $shot . '</div>' : '') . '</div>';
            foreach ($t['messages'] as $m) {
                echo '<div class="bubble ' . ($m['from'] === 'dev' ? 'dev' : 'me') . '"><small>' . ($m['from'] === 'dev' ? 'Разработчик' : 'Вы') . ' · ' . date('d.m.Y H:i', (int) $m['time']) . '</small>' . nl2br(e($m['text'])) . '</div>';
            }
            echo '</section>';
        }
        if (!$draft) {
            if ($t['status'] !== 'closed') {
                echo '<form class="panel form" method="post" action="?p=feedback&amp;id=' . e($t['lid']) . '">' . csrf_field() . '<input type="hidden" name="op" value="reply"><input type="hidden" name="id" value="' . e($t['lid']) . '">'
                    . '<label>' . ($mine ? 'Дополнить или ответить' : 'Ответить разработчику') . '<textarea name="text" rows="3" required data-max="' . FB_MAX . '">' . e($result && $result[0] !== 0 && $op === 'reply' ? (string) ($_POST['text'] ?? '') : '') . '</textarea></label><div><button class="btn primary" type="submit">Отправить</button></div></form>';
            }
            echo '<div class="fb-actions">' . ($mine ? '<a class="btn" href="?p=feedback&amp;dl=' . e($t['lid']) . '">Скачать пакет</a>' : '') . $form('delete', 'Убрать из списка') . '</div>';
        }
        layout($types[$t['type']][0], 'feedback', (string) ob_get_clean());
        return;
    }

    /* --- новое обращение --- */
    $new = (string) ($_GET['new'] ?? ($op === 'prepare' ? ($_POST['type'] ?? '') : ''));
    if ($new === 'bug' || $new === 'idea') {
        $bug = $new === 'bug';
        echo '<p><a class="btn" href="?p=feedback">← Все обращения</a></p><form class="panel form wide" method="post" action="?p=feedback">' . csrf_field()
            . '<input type="hidden" name="op" value="prepare"><input type="hidden" name="type" value="' . $new . '"><input type="hidden" name="from" value="' . e((string) ($_GET['from'] ?? ($_POST['from'] ?? ''))) . '">'
            . '<label>' . ($bug ? 'Что пошло не так' : 'Ваша идея') . '<textarea name="text" rows="6" required autofocus data-max="' . FB_MAX . '" placeholder="' . ($bug ? 'Что вы делали, что ожидали увидеть и что получилось. Текст ошибки, если он был.' : 'Что добавить или сделать удобнее и зачем это вам.') . '">'
            . e((string) ($_POST['text'] ?? '')) . '</textarea></label>'
            . '<label>Как с вами связаться <span class="muted">необязательно: ответ и так придёт в панель</span><input name="contact" placeholder="почта или Telegram" value="' . e((string) ($_POST['contact'] ?? '')) . '"></label>';
        if ($bug) { // блок показывает скрипт, если в момент нажатия на жучка удалось сделать снимок страницы
            echo '<fieldset class="fb-shot-pick" data-fb-shot hidden><legend>Снимок страницы</legend>'
                . '<label class="check"><input type="checkbox" data-shot-on checked> Приложить снимок страницы, на которой вы нажали на жучка</label>'
                . '<img data-shot-img alt="Снимок страницы панели" title="Нажмите, чтобы увеличить">'
                . '<span class="muted">Так разработчик увидит то же, что видели вы. Пароли в полях и показанные панелью ключи на снимке скрыты, но имена сайтов и адреса остаются. Посмотрите на снимок: если на нём есть лишнее, снимите галочку.</span>'
                . '<input type="hidden" name="shot"></fieldset>';
        }
        if ($admin) {
            echo '<fieldset><legend>Приложить диагностику</legend>'
                . '<label class="check"><input type="checkbox" name="inc_diag" value="1"' . ($bug ? ' checked' : '') . '> Сведения о сервере: версии, службы, журнал панели, последние действия</label>'
                . '<label class="check"><input type="checkbox" name="inc_domains" value="1"' . ($bug ? ' checked' : '') . '> Включить настоящие имена сайтов <span class="muted">без галочки они заменяются на site1, site2…</span></label>'
                . '<label class="check"><input type="checkbox" name="inc_nginx" value="1"> Конфигурация nginx целиком <span class="muted">нужна, если панель неверно показывает сайты</span></label>'
                . '<span class="muted">Пароли, токены, ключи и почтовые адреса вырезаются автоматически. Файлы сайтов, базы данных и письма не отправляются никогда. На следующем шаге вы увидите всё, что уйдёт, и сможете отказаться.</span></fieldset>';
        }
        echo '<div class="form-foot"><span class="muted">Сначала покажем, что будет отправлено.</span><button class="btn primary" type="submit">Далее</button></div></form>';
        layout($bug ? 'Сообщить об ошибке' : 'Предложить идею', 'feedback', (string) ob_get_clean(), $bug ? 'Опишите проблему: сообщение уйдёт разработчику панели, ответ придёт сюда же.' : 'Расскажите, чего не хватает: ответ разработчика придёт сюда же.');
        return;
    }

    /* --- список --- */
    echo '<div class="toolbar"><span class="grow"></span><a class="btn primary" href="?p=feedback&amp;new=bug">' . icon('bug', 'rose', 20) . ' Сообщить об ошибке</a><a class="btn" href="?p=feedback&amp;new=idea">' . icon('bulb', 'amber', 20) . ' Предложить идею</a></div>';
    // Список строится из сохранённого; новые ответы страница запрашивает в фоне и обновляется, если они есть.
    echo '<span id="fb-sync" hidden></span>';
    $all = array_values(array_filter(fb_all(), 'fb_visible'));
    if (!$all) {
        echo '<section class="panel"><p class="muted">Обращений пока нет. Если что-то работает не так или чего-то не хватает, напишите: кнопки с жучком и лампочкой есть на каждой странице.</p></section>';
    } else {
        echo '<section class="panel"><ul class="fb-list">';
        foreach ($all as $t) {
            $st = ($t['type'] === 'msg' ? ($msgStates[$t['status']] ?? null) : null) ?? ($states[$t['status']] ?? $states['draft']);
            echo '<li><a href="?p=feedback&amp;id=' . e($t['lid']) . '"' . (!empty($t['unread']) ? ' class="unread"' : '') . '>' . icon($types[$t['type']][1], $types[$t['type']][2], 24)
                . '<span class="t">' . e(mb_substr((string) preg_replace('/\s+/', ' ', $t['text']), 0, 100)) . '</span><span class="muted">' . date('d.m.Y', (int) $t['time']) . '</span><span class="badge ' . $st[0] . '">' . $st[1]
                . (!empty($t['unread']) ? ' · новое' : '') . '</span></a></li>';
        }
        echo '</ul></section>';
    }
    layout('Обращения', 'feedback', (string) ob_get_clean(), 'Ваши сообщения разработчику панели, его ответы и письма от него.');
}
