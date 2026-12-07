<?php
/**
 * ИИ-помощник: страница диалога, подключение поставщика и шаги разговора.
 * Ключ и выполнение команд живут в помощнике root (helper_ai.php); здесь только диалог и его хранение.
 */
declare(strict_types=1);

function ai_dir(): string
{
    $d = cfg()['data_dir'] . '/ai';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function ai_chat_load(string $id): ?array
{
    if (!preg_match('/^[a-f0-9]{12}$/', $id)) {
        return null;
    }
    $c = json_decode((string) @file_get_contents(ai_dir() . "/$id.json"), true);
    return is_array($c) && ($c['user'] ?? '') === (string) $_SESSION['user'] ? $c : null;
}

function ai_chat_save(array $c): void
{
    $c['time'] = time();
    file_put_contents(ai_dir() . "/{$c['id']}.json", json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
}

// Режимы вопросов: о чём помощник спрашивает, прежде чем выполнить команду. Что подходит под режим, решает помощник с правами root (ai_scope).
const AI_ASK_MODES = [
    'ask' => ['Спрашивать', 'Без вопроса помощник только читает. Всё, что меняет сервер, ждёт вашей кнопки.'],
    'services' => ['Службы без вопроса', 'Ещё без вопроса: перезапуск, запуск и перечитывание настроек служб. Остальное спрашивается.'],
    'most' => ['Почти всё без вопроса', 'Ещё без вопроса: правка настроек, создание и копирование файлов, права, установка пакетов, остановка служб. Спрашивается то, что не отменить или что уходит наружу: удаление, интернет, базы, сценарии, пользователи, ключи, брандмауэр.'],
];
const AI_MOST_MINUTES = 60; // самый свободный режим выключается сам

/** Режим по умолчанию для новых диалогов этого пользователя. Самый свободный режим по умолчанию не бывает. */
function ai_mode_default(?string $set = null): string
{
    $file = ai_dir() . '/modes.json';
    $all = json_decode((string) @file_get_contents($file), true);
    $all = is_array($all) ? $all : [];
    $user = (string) $_SESSION['user'];
    if ($set !== null) {
        $all[$user] = $set === 'services' ? 'services' : 'ask';
        @file_put_contents($file, json_encode($all, JSON_UNESCAPED_UNICODE));
    }
    return ($all[$user] ?? '') === 'services' ? 'services' : 'ask';
}

/** Режим вопросов диалога сейчас. Истёкший «почти всё» возвращается к режиму по умолчанию. */
function ai_chat_mode(array &$chat): string
{
    $mode = (string) ($chat['mode'] ?? 'ask');
    if (!isset(AI_ASK_MODES[$mode])) {
        $mode = 'ask';
    }
    if ($mode === 'most' && (int) ($chat['mode_until'] ?? 0) < time()) {
        $mode = $chat['mode'] = ai_mode_default();
        $chat['mode_expired'] = true; // покажем один раз, что режим выключился сам
        unset($chat['mode_until']);
    }
    return $mode;
}

function ai_chat_new(): array
{
    return ['id' => bin2hex(random_bytes(6)), 'user' => (string) $_SESSION['user'], 'title' => '', 'time' => time(), 'messages' => [], 'pending' => null, 'mode' => ai_mode_default()];
}

/** Удаляет диалог текущего пользователя вместе с его вложениями. Чужой диалог не трогает. */
function ai_chat_delete(string $id): bool
{
    $c = ai_chat_load($id);
    if (!$c) {
        return false;
    }
    foreach ((array) $c['messages'] as $m) {
        foreach ((array) ($m['files'] ?? []) as $f) {
            if ($meta = ai_file_meta((string) ($f['id'] ?? ''))) {
                foreach (['bin', 'json', 'txt'] as $ext) {
                    @unlink(ai_file_dir() . "/{$meta['id']}.$ext");
                }
            }
        }
    }
    return @unlink(ai_dir() . "/{$c['id']}.json");
}

/** Диалоги текущего пользователя, новые сверху. Старше 60 дней удаляются. */
function ai_chat_list(): array
{
    $out = [];
    foreach (glob(ai_file_dir() . '/*') ?: [] as $f) {
        if (time() - filemtime($f) > 60 * 86400) {
            @unlink($f);
        }
    }
    foreach (glob(ai_dir() . '/*.json') ?: [] as $f) {
        if (time() - filemtime($f) > 60 * 86400) {
            @unlink($f);
            continue;
        }
        $c = json_decode((string) file_get_contents($f), true);
        if (is_array($c) && ($c['user'] ?? '') === (string) $_SESSION['user'] && !empty($c['messages'])) {
            $out[] = ['id' => $c['id'], 'title' => $c['title'] ?: 'Без названия', 'time' => (int) $c['time']];
        }
    }
    usort($out, function ($a, $b) {
        return $b['time'] <=> $a['time'];
    });
    return array_slice($out, 0, 30);
}

/**
 * Карта возможностей панели для ИИ-помощника: «раздел меню: что в нём есть», только доступное этому пользователю.
 * Без неё помощник не знает, что умеет сама панель, и советует сторонние программы там, где есть готовая кнопка.
 * Источник тот же, что у быстрого поиска, поэтому новая возможность попадает к помощнику сама.
 */
function ai_panel_map(): string
{
    $by = [];
    foreach (search_index() as $e) {
        $t = trim((string) ($e['t'] ?? ''));
        if ($t !== '' && !preg_match('~^\?p=(logout|login)~', (string) ($e['u'] ?? ''))) {
            $by[(string) ($e['s'] ?? '')][$t] = 1;
        }
    }
    $lines = [];
    foreach ($by as $section => $titles) {
        $lines[] = ($section !== '' ? $section : 'Прочее') . ': ' . implode('; ', array_keys($titles)) . '.';
    }
    $lines[] = '';
    $lines[] = 'Подробнее о разделах:';
    foreach (help_features() as $f) { // те же описания, что в справке «Все возможности панели»
        $page = (string) preg_replace('/^\?p=([a-z]+).*$/', '$1', (string) $f[1]);
        if ($f[1] !== null && ($f[1] === '' || can(PAGE_ROLE[$page] ?? 'viewer'))) {
            $lines[] = '- ' . $f[0] . ': ' . $f[2];
        }
    }
    return implode("\n", $lines);
}

/* ---------- Вложения: изображения, PDF, Word, текстовые файлы ---------- */

function ai_file_dir(): string
{
    $d = ai_dir() . '/files';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function ai_file_meta(string $id): ?array
{
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
        return null;
    }
    $m = json_decode((string) @file_get_contents(ai_file_dir() . "/$id.json"), true);
    return is_array($m) && ($m['user'] ?? '') === (string) $_SESSION['user'] ? $m : null;
}

/** Запуск внешней программы от имени панели (не root): разбор чужих файлов не должен идти с правами администратора. */
function ai_tool(array $cmd, ?string &$out): int
{
    $p = @proc_open(array_merge(['timeout', '40'], $cmd), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) {
        $out = '';
        return 127;
    }
    $out = (string) stream_get_contents($pipes[1], 8000000);
    fclose($pipes[1]);
    return proc_close($p);
}

/** Текст из файла Word (.docx): это архив, текст лежит в word/document.xml. */
function ai_docx_text(string $file): ?string
{
    $xml = null;
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($file) === true) {
            $x = $z->getFromName('word/document.xml');
            $xml = $x === false ? null : $x;
            $z->close();
        }
    }
    if ($xml === null && ai_tool(['unzip', '-p', $file, 'word/document.xml'], $o) === 0) {
        $xml = $o;
    }
    if ($xml === null || $xml === '') {
        return null;
    }
    $xml = preg_replace(['~<w:tab[^>]*/>~', '~<w:br[^>]*/>~', '~</w:p>~', '~</w:tc>~'], ["\t", "\n", "\n", "\t"], $xml);
    return html_entity_decode(strip_tags((string) $xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Приём одного файла. Тело запроса — сам файл, имя передаётся в адресе. */
function ai_upload(): void
{
    $name = mb_substr((string) preg_replace('~[\x00-\x1f/\\\\<>:"|?*]~u', '', basename((string) ($_GET['name'] ?? 'файл'))), 0, 120) ?: 'файл';
    $data = (string) file_get_contents('php://input', false, null, 0, 20 * 1048576 + 1);
    if ($data === '') {
        ai_json(['error' => "Файл «{$name}» не получен. Возможно, он слишком большой: до 20 МБ."]);
        return;
    }
    if (strlen($data) > 20 * 1048576) {
        ai_json(['error' => "Файл «{$name}» больше 20 МБ."]);
        return;
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $id = bin2hex(random_bytes(8));
    $meta = ['id' => $id, 'user' => (string) $_SESSION['user'], 'name' => $name, 'time' => time()];
    $img = @getimagesizefromstring($data);
    if ($img && in_array($img['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
        if (strlen($data) > 6 * 1048576) {
            ai_json(['error' => "Изображение «{$name}» больше 6 МБ. Уменьшите его и повторите."]);
            return;
        }
        file_put_contents(ai_file_dir() . "/$id.bin", $data);
        $meta += ['kind' => 'image', 'mime' => $img['mime']];
    } else {
        $text = null;
        $tmp = ai_file_dir() . "/$id.tmp";
        if (strncmp($data, '%PDF', 4) === 0) {
            file_put_contents($tmp, $data);
            $rc = ai_tool(['pdftotext', '-layout', '-q', '-enc', 'UTF-8', $tmp, '-'], $text);
            @unlink($tmp);
            if ($rc === 127 || ($rc !== 0 && trim((string) $text) === '')) {
                ai_json(['error' => $rc === 127 || !is_executable('/usr/bin/pdftotext') ? "Чтобы читать PDF, на сервере нужна программа pdftotext. Поставьте её кнопкой: «Сервер» → «Компоненты»."
                    : "Не удалось прочитать PDF «{$name}»: файл повреждён или защищён паролем."]);
                return;
            }
            if (trim((string) $text) === '') {
                ai_json(['error' => "В PDF «{$name}» нет текста: это скан. Прикрепите страницы как изображения."]);
                return;
            }
        } elseif (strncmp($data, "PK\x03\x04", 4) === 0 && $ext === 'docx') {
            file_put_contents($tmp, $data);
            $text = ai_docx_text($tmp);
            @unlink($tmp);
            if ($text === null) {
                ai_json(['error' => "Не удалось прочитать «{$name}». Нужна программа unzip («Сервер» → «Компоненты») или файл повреждён."]);
                return;
            }
        } elseif ($ext === 'doc' || $ext === 'xls' || $ext === 'xlsx' || $ext === 'pptx' || strncmp($data, "PK\x03\x04", 4) === 0 || strncmp($data, "\xD0\xCF\x11\xE0", 4) === 0) {
            ai_json(['error' => "Формат файла «{$name}» не поддерживается. Подходят изображения, PDF, Word (.docx) и текстовые файлы. Старый .doc сохраните как .docx."]);
            return;
        } else {
            if (strlen($data) > 3 * 1048576 || strpos(substr($data, 0, 8000), "\0") !== false) {
                ai_json(['error' => "Файл «{$name}» не похож на текстовый или больше 3 МБ. Подходят изображения, PDF, Word (.docx) и текстовые файлы."]);
                return;
            }
            $text = mb_check_encoding($data, 'UTF-8') ? $data : (string) @iconv('CP1251', 'UTF-8//IGNORE', $data);
        }
        $text = trim((string) preg_replace("~[ \t]+\n~", "\n", (string) preg_replace("~\n{4,}~", "\n\n\n", str_replace("\r", '', (string) $text))));
        $full = mb_strlen($text);
        if ($full > 60000) {
            $text = mb_substr($text, 0, 60000) . "\n[… файл обрезан: показано 60 000 символов из $full …]";
        }
        $meta += ['kind' => 'doc', 'chars' => $full, 'text' => $text];
    }
    file_put_contents(ai_file_dir() . "/$id.json", json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    ai_json(['file' => ['id' => $id, 'kind' => $meta['kind'], 'name' => $name, 'chars' => $meta['chars'] ?? 0]]);
}

/** Сообщения в том виде, в каком их получает модель. Старые длинные выводы команд сокращаются. */
function ai_for_model(array $chat): array
{
    $out = [];
    $budget = 170000;
    $imagesGiven = false;
    foreach (array_reverse($chat['messages']) as $age => $m) {
        if ($m['role'] === 'note') { // пометка панели для человека (переход на запасное подключение): модели она не нужна
            continue;
        }
        $text = (string) $m['content'];
        $images = [];
        if ($m['role'] === 'tool') {
            $body = $budget < 30000 && mb_strlen($text) > 600 ? mb_substr($text, 0, 500) . "\n[вывод сокращён]" : $text;
            $text = ($m['state'] ?? '') === 'denied' ? "Пользователь отклонил команду:\n{$m['cmd']}\nНе повторяй её. Предложи другой путь или спроси, что не так."
                : (($m['state'] ?? '') === 'disabled' ? 'Команда не выполнена: выполнение команд выключено в настройках помощника.'
                    : "Результат команды (код завершения {$m['rc']}):\n```\n$body\n```");
        }
        foreach ((array) ($m['files'] ?? []) as $f) {
            $meta = ai_file_meta((string) $f['id']);
            if (!$meta) {
                $text .= "\n\n[Вложение «{$f['name']}» больше не доступно]";
            } elseif ($meta['kind'] === 'doc') {
                $text .= "\n\n[Содержимое файла «{$meta['name']}»]\n```\n" . ($budget > 40000 ? $meta['text'] : mb_substr($meta['text'], 0, 1500) . "\n[файл сокращён]") . "\n```";
            } elseif (!$imagesGiven && $age < 10) { // изображение идёт с каждым запросом, поэтому отправляем только недавние
                $images[] = ['mime' => $meta['mime'], 'data' => base64_encode((string) @file_get_contents(ai_file_dir() . "/{$meta['id']}.bin"))];
            } else {
                $text .= "\n\n[Изображение «{$meta['name']}» было показано раньше]";
            }
        }
        $imagesGiven = $imagesGiven || (bool) $images;
        $budget -= mb_strlen($text);
        if ($budget < 0 && $out) {
            break;
        }
        $out[] = ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $text] + ($images ? ['images' => $images] : []);
    }
    return array_reverse($out);
}

function ai_json(array $d): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Выполняет команду помощника. $remembered — команда не спрашивалась заново, потому что в этом диалоге
 * человек уже разрешил выполнять именно её без вопроса.
 */
function ai_run(array &$chat, string $cmd, bool $confirmed, bool $remembered = false, string $auto = ''): array
{
    @set_time_limit(150);
    [$rc, $out] = helper(['ai-exec'], (string) json_encode(['cmd' => $cmd, 'confirmed' => $confirmed, 'user' => (string) $_SESSION['user'], 'via' => $auto !== '' ? "mode:$auto" : ($remembered ? 'remembered' : '')]));
    $r = json_decode($out, true);
    if (!is_array($r)) {
        return ['state' => 'error', 'error' => 'Помощник не смог выполнить команду: ' . mb_substr($out, 0, 300)];
    }
    if ($r['state'] === 'confirm') {
        // Запомнить можно только обычное подтверждение: опасные команды и чтение файлов с паролями спрашиваются каждый раз
        $can = $r['level'] === 'confirm' && ($r['kind'] ?? '') !== 'secret';
        if ($can && !$confirmed && in_array($cmd, (array) ($chat['allow'] ?? []), true)) {
            return ai_run($chat, $cmd, true, true);
        }
        // Режим вопросов диалога: команда идёт без вопроса, если помощник отнёс её к этому режиму или к более узкому
        $mode = ai_chat_mode($chat);
        $scope = (string) ($r['scope'] ?? '');
        $rank = ['ask' => 0, 'services' => 1, 'most' => 2];
        if (!$confirmed && $auto === '' && $mode !== 'ask' && isset($rank[$scope]) && $rank[$scope] <= $rank[$mode]) {
            return ai_run($chat, $cmd, true, false, $mode);
        }
        $note = $mode === 'ask' || $r['level'] === 'danger' ? '' : 'Режим «' . AI_ASK_MODES[$mode][0] . '» эту команду не пропускает: ' . ((string) ($r['scope_why'] ?? '') !== '' ? (string) $r['scope_why'] : (isset(AI_ASK_MODES[$scope]) ? 'без вопроса она идёт только в режиме «' . AI_ASK_MODES[$scope][0] . '»' : 'она шире режима')) . '.';
        $chat['pending'] = ['cmd' => $cmd, 'level' => $r['level'], 'why' => $r['why'], 'can_remember' => $can, 'mode_note' => $note];
        return ['state' => 'confirm', 'cmd' => $cmd, 'level' => $r['level'], 'why' => $r['why'], 'can_remember' => $can, 'mode_note' => $note];
    }
    if ($r['state'] === 'disabled') {
        $chat['messages'][] = ['role' => 'tool', 'cmd' => $cmd, 'state' => 'disabled', 'content' => '', 'rc' => 0];
        return ['state' => 'disabled', 'cmd' => $cmd];
    }
    $autoName = $auto !== '' ? AI_ASK_MODES[$auto][0] : '';
    audit('ai: команда' . ($auto !== '' ? " (без вопроса: режим «{$autoName}»)" : ($remembered ? ' (разрешена ранее в диалоге)' : ($confirmed ? ' (подтверждена)' : ''))), $cmd, (int) $r['rc'] === 0);
    $chat['messages'][] = ['role' => 'tool', 'cmd' => $cmd, 'state' => 'ran', 'content' => (string) $r['output'], 'rc' => (int) $r['rc'], 'confirmed' => $confirmed] + ($remembered ? ['remembered' => true] : []) + ($auto !== '' ? ['auto' => $autoName] : []);
    return ['state' => 'ran', 'cmd' => $cmd, 'rc' => (int) $r['rc'], 'output' => (string) $r['output'], 'confirmed' => $confirmed, 'remembered' => $remembered, 'auto' => $autoName, 'more' => true];
}

/** Запросы страницы диалога. */
function ai_api(string $do): void
{
    if ($do === 'file') { // показ прикреплённого изображения его владельцу
        $meta = ai_file_meta((string) ($_GET['id'] ?? ''));
        if (!$meta || $meta['kind'] !== 'image') {
            http_response_code(404);
            return;
        }
        header('Content-Type: ' . $meta['mime']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');
        readfile(ai_file_dir() . "/{$meta['id']}.bin");
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_ok()) {
        http_response_code(403);
        ai_json(['error' => 'Сессия устарела. Обновите страницу.']);
        return;
    }
    session_write_close(); // долгий запрос к модели не должен задерживать остальные страницы панели
    if ($do === 'upload') {
        ai_upload();
        return;
    }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $chat = ai_chat_load((string) ($in['chat'] ?? '')) ?? ai_chat_new();

    if ($do === 'send') {
        $text = trim((string) ($in['text'] ?? ''));
        $files = [];
        foreach (array_slice((array) ($in['files'] ?? []), 0, 8) as $fid) {
            if ($meta = ai_file_meta((string) $fid)) {
                $files[] = ['id' => $meta['id'], 'kind' => $meta['kind'], 'name' => $meta['name']];
            }
        }
        if ($text === '' && $files) {
            $text = 'Посмотри вложение.';
        }
        if ($text === '' || mb_strlen($text) > 8000) {
            ai_json(['error' => $text === '' ? 'Напишите вопрос.' : 'Сообщение слишком длинное.']);
            return;
        }
        if ($chat['pending']) { // новый вопрос отменяет ожидавшую команду
            $chat['messages'][] = ['role' => 'tool', 'cmd' => $chat['pending']['cmd'], 'state' => 'denied', 'content' => '', 'rc' => 0];
            $chat['pending'] = null;
        }
        if ($chat['title'] === '') {
            $chat['title'] = mb_substr((string) preg_replace('/\s+/', ' ', $text), 0, 70);
        }
        $chat['messages'][] = ['role' => 'user', 'content' => $text] + ($files ? ['files' => $files] : []);
        ai_chat_save($chat);
        ai_json(['chat' => $chat['id'], 'more' => true]);
        return;
    }
    if ($do === 'step') {
        if ($chat['pending']) {
            ai_json(['chat' => $chat['id']] + ['state' => 'confirm'] + $chat['pending']);
            return;
        }
        @set_time_limit(240);
        [$rc, $out] = helper(['ai-chat'], (string) json_encode(['messages' => ai_for_model($chat), 'session' => (string) $chat['id'], 'panel' => ai_panel_map()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $r = json_decode($out, true);
        if (!is_array($r) || empty($r['ok'])) {
            ai_json(['chat' => $chat['id'], 'error' => is_array($r) ? (string) $r['error'] : 'Помощник не ответил: ' . mb_substr($out, 0, 300)]);
            return;
        }
        $text = (string) $r['text'];
        $cmd = preg_match('/```run[ \t]*\r?\n(.*?)\r?\n?```/s', $text, $m) ? trim($m[1]) : '';
        $shown = trim((string) preg_replace('/```run[ \t]*\r?\n.*?```/s', '', $text));
        if (!empty($r['notice'])) {
            $chat['messages'][] = ['role' => 'note', 'content' => (string) $r['notice']];
        }
        $chat['messages'][] = ['role' => 'assistant', 'content' => $text];
        $res = ['chat' => $chat['id'], 'text' => $shown, 'state' => 'done'] + (!empty($r['notice']) ? ['notice' => (string) $r['notice']] : []);
        if ($cmd !== '') {
            $res = ai_run($chat, $cmd, false) + $res;
        }
        ai_chat_save($chat);
        ai_json($res);
        return;
    }
    if ($do === 'decide') {
        if (!$chat['pending']) {
            ai_json(['chat' => $chat['id'], 'error' => 'Нет команды, ожидающей решения.']);
            return;
        }
        $cmd = (string) $chat['pending']['cmd'];
        if (!empty($in['approve']) && !empty($in['remember']) && !empty($chat['pending']['can_remember'])) { // «не спрашивать о ней в этом диалоге»: только эта команда, слово в слово
            $chat['allow'] = array_slice(array_values(array_unique(array_merge((array) ($chat['allow'] ?? []), [$cmd]))), -30);
        }
        $chat['pending'] = null;
        if (empty($in['approve'])) {
            $chat['messages'][] = ['role' => 'tool', 'cmd' => $cmd, 'state' => 'denied', 'content' => '', 'rc' => 0];
            $res = ['state' => 'denied', 'cmd' => $cmd, 'more' => true];
        } else {
            $res = ai_run($chat, $cmd, true);
        }
        ai_chat_save($chat);
        ai_json(['chat' => $chat['id']] + $res);
        return;
    }
    if ($do === 'delete') {
        @unlink(ai_dir() . "/{$chat['id']}.json");
        ai_json(['ok' => true]);
        return;
    }
    ai_json(['error' => 'Неизвестный запрос.']);
}

function page_ai(): void
{
    if (!feature_allowed('ai')) { // без ключа раздел объясняет, как его открыть; остальная панель работает как обычно
        if (isset($_GET['do'])) {
            http_response_code(403);
            ai_json(['error' => 'ИИ-помощник входит в лицензию. Введите ключ в «Настройках».']);
            return;
        }
        $res = license_post(form_post());
        if ($res && feature_allowed('ai')) {
            header('Location: ?p=ai');
            exit;
        }
        layout('ИИ-помощник', 'ai', ($res ? '<p class="' . ($res[0] === 0 ? 'ok-msg' : 'alert') . '">' . e($res[1]) . '</p>' : '')
            . '<section class="panel ai-hero"><div class="ai-orb" aria-hidden="true"><span></span></div><div><h2>Помощник, который видит сервер изнутри</h2>'
            . '<p>Спрашивайте и поручайте обычными словами. Помощник сам смотрит журналы, службы и настройки, находит причину и предлагает исправление.</p>'
            . '<p><b>ИИ-помощник входит в лицензию.</b> Всё остальное в панели работает без ключа.</p></div></section>' . license_block('?p=ai'));
        return;
    }
    if (isset($_GET['do'])) {
        ai_api((string) $_GET['do']);
        return;
    }
    $setup = ($_GET['t'] ?? '') === 'setup';
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'save') {
        @set_time_limit(120);
        $sel = trim((string) ($_POST['model'] ?? ''));
        $txt = trim((string) ($_POST['model_text'] ?? ''));
        // Поле «вручную» бывает заполнено заранее текущей моделью. Если его не трогали, а в списке выбрали другую, действует выбор из списка
        $model = $txt !== '' && !($sel !== '' && $txt === (string) ($_POST['model_text_was'] ?? '')) ? $txt : $sel;
        session_write_close(); // проверка подключения идёт секунды: остальные страницы панели не должны её ждать
        $result = helper(['ai-save'], (string) json_encode(['provider' => (string) ($_POST['provider'] ?? 'auto'), 'key' => trim((string) ($_POST['key'] ?? '')), 'base' => trim((string) ($_POST['base'] ?? '')),
            'model' => $model, 'proxy' => trim((string) ($_POST['proxy'] ?? ''))]));
        session_start();
        if ($result[0] !== 0) { // не сохранилось: показываем форму с тем, что ввели, а не с прежними настройками. Ключ не запоминаем
            $_SESSION['ai_form'] = ['provider' => (string) ($_POST['provider'] ?? 'auto'), 'base' => trim((string) ($_POST['base'] ?? '')), 'model' => $model, 'proxy' => trim((string) ($_POST['proxy'] ?? ''))];
        }
    } elseif ($op === 'exec_on' || $op === 'exec_off') {
        $result = helper(['ai-exec-mode'], (string) json_encode(['on' => $op === 'exec_on', 'login' => (string) $_SESSION['user'], 'password' => (string) ($_POST['password'] ?? '')]));
        audit('ai: выполнение команд ' . ($op === 'exec_on' ? 'включено' : 'выключено'), '', $result[0] === 0);
    } elseif ($op === 'spare') { // запасное подключение: другой ключ или другой поставщик
        @set_time_limit(120);
        session_write_close();
        $result = helper(['ai-save'], (string) json_encode(['spare' => true, 'provider' => (string) ($_POST['provider'] ?? 'auto'), 'key' => trim((string) ($_POST['key'] ?? '')),
            'base' => trim((string) ($_POST['base'] ?? '')), 'model' => trim((string) ($_POST['model_text'] ?? ''))]));
        session_start();
        audit('ai: добавлено запасное подключение', '', $result[0] === 0);
    } elseif ($op === 'use' || $op === 'drop') {
        $result = helper([$op === 'use' ? 'ai-use' : 'ai-drop'], (string) json_encode(['id' => (string) ($_POST['id'] ?? '')]));
        audit($op === 'use' ? 'ai: основное подключение сменено' : 'ai: запасное подключение удалено', '', $result[0] === 0);
    } elseif ($op === 'forget') {
        $result = helper(['ai-forget']);
    } elseif ($op === 'chat_mode') { // режим вопросов диалога: о чём помощник спрашивает перед выполнением команды
        $mode = (string) ($_POST['mode'] ?? 'ask');
        $ch = ai_chat_load((string) ($_POST['id'] ?? '')) ?: ai_chat_new();
        $err = '';
        if (!isset(AI_ASK_MODES[$mode])) {
            $err = 'Неизвестный режим.';
        } elseif ($mode === 'most') { // самый свободный режим включает только администратор лично, паролем, и на ограниченное время
            session_write_close();
            $r = helper(['ai-pass-check'], (string) json_encode(['login' => (string) $_SESSION['user'], 'password' => (string) ($_POST['password'] ?? '')]));
            session_start();
            $err = $r[0] === 0 ? '' : trim($r[1]);
        }
        if ($err === '') {
            $ch['mode'] = $mode;
            unset($ch['mode_until'], $ch['mode_expired']);
            if ($mode === 'most') {
                $ch['mode_until'] = time() + AI_MOST_MINUTES * 60;
            } else {
                ai_mode_default($mode); // «спрашивать» и «службы» запоминаются как выбор для новых диалогов
            }
            ai_chat_save($ch);
        }
        audit('ai: режим вопросов', AI_ASK_MODES[$mode][0] ?? $mode, $err === '');
        $_SESSION['flash_chat'] = $err !== '' ? 'Режим не изменён. ' . $err
            : 'Режим вопросов: «' . AI_ASK_MODES[$mode][0] . '»' . ($mode === 'most' ? ' до ' . date('H:i', (int) $ch['mode_until']) . ', только в этом диалоге.' : '. Он же будет в новых диалогах.');
        $_SESSION['flash_chat_bad'] = $err !== '';
        header('Location: ?p=ai&c=' . rawurlencode((string) $ch['id']));
        exit;
    } elseif ($op === 'chat_allow_clear') { // забыть команды, разрешённые в диалоге без вопроса
        $ch = ai_chat_load((string) ($_POST['id'] ?? ''));
        if ($ch) {
            $ch['allow'] = [];
            ai_chat_save($ch);
        }
        header('Location: ?p=ai' . ($ch ? '&c=' . rawurlencode((string) $ch['id']) : ''));
        exit;
    } elseif ($op === 'chat_del' || $op === 'chat_del_all') { // удаление диалогов: своих, вместе с вложениями
        $n = 0;
        foreach ($op === 'chat_del' ? [(string) ($_POST['id'] ?? '')] : array_column(ai_chat_list(), 'id') as $id) {
            $n += ai_chat_delete($id) ? 1 : 0;
        }
        $_SESSION['flash_chat'] = $n ? ($op === 'chat_del' ? 'Диалог удалён.' : 'Диалогов удалено: ' . $n . '.') : 'Диалог не найден: возможно, он уже удалён.';
        header('Location: ?p=ai');
        exit;
    }
    if ($result) {
        $_SESSION['flash'] = $result;
        header('Location: ?p=ai&t=setup');
        exit;
    }
    if (isset($_SESSION['flash'])) {
        $result = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    $res = helper_json(['ai-get']);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('ИИ-помощник', 'ai', (string) ob_get_clean());
        return;
    }
    $c = $res['data'];

    if (!$setup && $c['configured']) {
        $chat = ai_chat_load((string) ($_GET['c'] ?? ''));
        $data = ['chat' => $chat ? ['id' => $chat['id'], 'messages' => $chat['messages'], 'pending' => $chat['pending']] : null, 'exec' => $c['exec'], 'user' => (string) $_SESSION['user']];
        $list = ai_chat_list();
        if (isset($_SESSION['flash_chat'])) {
            echo '<p class="' . (!empty($_SESSION['flash_chat_bad']) ? 'alert' : 'ok-msg') . '">' . e((string) $_SESSION['flash_chat']) . '</p>';
            unset($_SESSION['flash_chat'], $_SESSION['flash_chat_bad']);
        }
        // Переключатель режима вопросов: виден, когда помощнику разрешено выполнять команды
        $modeHtml = '';
        if ($c['exec']) {
            $tmp = $chat ?: ['mode' => ai_mode_default()];
            $mode = ai_chat_mode($tmp);
            if ($chat && !empty($tmp['mode_expired'])) { // режим «почти всё» истёк: сохраняем возврат и говорим об этом один раз
                unset($tmp['mode_expired']);
                $chat = $tmp;
                ai_chat_save($chat);
                echo '<p class="ok-msg">Режим «' . AI_ASK_MODES['most'][0] . '» действовал ' . AI_MOST_MINUTES . ' минут и выключился. Сейчас: «' . AI_ASK_MODES[$mode][0] . '».</p>';
            }
            $modeHtml = '<details class="ai-mode ai-mode-' . $mode . '"><summary class="btn" title="О чём помощник спрашивает, прежде чем выполнить команду">Вопросы: <b>' . mb_strtolower(AI_ASK_MODES[$mode][0])
                . ($mode === 'most' ? ' до ' . date('H:i', (int) ($tmp['mode_until'] ?? 0)) : '') . '</b></summary><div class="ai-mode-list">';
            foreach (AI_ASK_MODES as $id => [$name, $about]) {
                $modeHtml .= '<form method="post" action="?p=ai" class="ai-mode-item' . ($id === $mode ? ' on' : '') . '">' . csrf_field() . '<input type="hidden" name="op" value="chat_mode"><input type="hidden" name="id" value="' . e((string) ($chat['id'] ?? '')) . '">'
                    . '<input type="hidden" name="mode" value="' . $id . '"><div class="ai-mode-text"><b>' . e($name) . '</b>' . ($id === $mode ? ' <span class="badge ok">сейчас</span>' : '') . '<p>' . e($about) . '</p>'
                    . ($id === 'most' && $id !== $mode ? '<p>Действует ' . AI_MOST_MINUTES . ' минут и только в этом диалоге. Включается паролем, с которым вы входите в панель.</p>'
                        . '<label>Пароль пользователя ' . e((string) $_SESSION['user']) . '<input type="password" name="password" required autocomplete="off"></label>' : '') . '</div>'
                    . ($id === $mode ? '' : '<button class="btn' . ($id === 'most' ? '' : ' primary') . '" type="submit">Выбрать</button>') . '</form>';
            }
            $modeHtml .= '<p class="ai-mode-foot">Красные команды и чтение файлов с паролями спрашиваются всегда, в любом режиме. <a href="?p=help#ai-modes">Подробнее о режимах</a></p></div></details>';
        }
        $del = function (string $id, string $label, string $cls, string $ask): string { // кнопка удаления с подтверждением
            return '<form method="post" action="?p=ai" class="ai-del" data-confirm="' . e($ask) . '">' . csrf_field() . '<input type="hidden" name="op" value="' . ($id === '' ? 'chat_del_all' : 'chat_del') . '">'
                . ($id === '' ? '' : '<input type="hidden" name="id" value="' . e($id) . '">') . '<button class="' . $cls . '" type="submit"' . ($label === '×' ? ' title="Удалить диалог" aria-label="Удалить диалог"' : '') . '>' . $label . '</button></form>';
        };
        echo '<div class="ai-bar"><span class="ai-model" title="Поставщик и модель">' . icon('ai', 'violet', 20) . e($c['provider_name']) . ' · <b>' . e($c['model']) . '</b></span>'
            . '<span class="badge ' . ($c['exec'] ? 'ok' : 'none') . '">' . ($c['exec'] ? 'Видит сервер и выполняет команды' : 'Только советы') . '</span>' . $modeHtml . '<span class="grow"></span>'
            . ($list ? '<details class="ai-history"><summary class="btn">Прежние диалоги <span class="ai-count">' . count($list) . '</span></summary><ul>' . implode('', array_map(function ($x) use ($del) {
                return '<li><a href="?p=ai&amp;c=' . e($x['id']) . '">' . e($x['title']) . '<small>' . date('d.m H:i', $x['time']) . '</small></a>'
                    . $del((string) $x['id'], '×', 'ai-del-x', 'Удалить диалог «' . mb_substr((string) $x['title'], 0, 60) . '»? Вернуть его будет нельзя.') . '</li>';
            }, $list)) . '<li class="ai-del-all">' . $del('', 'Удалить все диалоги', 'btn small danger', 'Удалить все ваши диалоги с помощником (' . count($list) . ')? Вернуть их будет нельзя.') . '</li></ul></details>' : '')
            . ($chat && !empty($chat['allow']) ? '<form method="post" action="?p=ai" class="ai-del">' . csrf_field() . '<input type="hidden" name="op" value="chat_allow_clear"><input type="hidden" name="id" value="' . e((string) $chat['id']) . '">'
                . '<button class="btn" type="submit" title="' . e(implode("\n", (array) $chat['allow'])) . '">Снова спрашивать (' . count((array) $chat['allow']) . ')</button></form>' : '')
            . ($chat && !empty($chat['messages']) ? $del((string) $chat['id'], 'Удалить диалог', 'btn danger', 'Удалить этот диалог? Вернуть его будет нельзя.') : '')
            . '<a class="btn" href="?p=ai">Новый диалог</a></div>';
        echo '<section class="ai-chat" id="ai-chat"><div class="ai-log" id="ai-log" aria-live="polite"></div>'
            . '<div class="ai-empty" id="ai-empty"><div class="ai-orb" aria-hidden="true"><span></span></div><h2>Чем помочь с сервером?</h2><p class="muted">'
            . ($c['exec'] ? 'Я вижу сервер изнутри: сам смотрю журналы, службы и настройки. Всё, что меняет сервер, делаю только после вашего подтверждения.'
                : 'Сейчас я могу только советовать. Чтобы я сам смотрел журналы и настройки, включите выполнение команд во вкладке «Подключение».') . '</p><div class="ai-chips">';
        foreach ($c['exec'] ? ['Проверь сервер: всё ли в порядке?', 'Что занимает место на диске?', 'Найди слабые места в защите', 'Почему в почтовой очереди много писем?', 'Какие ошибки были в журналах за сутки?', 'Что нагружает сервер прямо сейчас?']
            : ['Как ускорить сайт на WordPress?', 'Как настроить SPF и DKIM для почты?', 'Как защитить SSH от подбора паролей?'] as $q) {
            echo '<button type="button" class="ai-chip">' . e($q) . '</button>';
        }
        echo '</div></div><form class="ai-input" id="ai-form"><div class="ai-files" id="ai-files" hidden></div><div class="ai-input-row">'
            . '<button type="button" class="btn icon-btn ai-attach" id="ai-attach" title="Прикрепить файл: изображение, PDF, Word, текст" aria-label="Прикрепить файл">'
            . '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11.500l-8.200 8.200a5.200 5.200 0 0 1-7.400-7.400l8.700-8.700a3.500 3.500 0 0 1 5 5l-8.700 8.600a1.800 1.800 0 0 1-2.500-2.500l7.900-7.900"/></svg></button>'
            . '<input type="file" id="ai-file" multiple hidden accept="image/*,.pdf,.docx,.txt,.log,.md,.csv,.json,.conf,.cnf,.ini,.yml,.yaml,.xml,.sql,.php,.js,.css,.html,.sh,.py,.env.example">'
            . '<textarea id="ai-text" rows="1" placeholder="Спросите или поручите. Можно вставить снимок экрана или прикрепить файл" aria-label="Сообщение помощнику"></textarea>'
            . '<button class="btn primary" type="submit" id="ai-send">Отправить</button></div></form></section>';
        echo '<script type="application/json" id="ai-data">' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) . '</script><script src="' . asset('ai.js') . '"></script>';
        layout('ИИ-помощник', 'ai', (string) ob_get_clean());
        return;
    }

    /* --- подключение --- */
    echo form_result($result);
    if (!$setup && !$c['configured']) {
        echo '<section class="panel ai-hero"><div class="ai-orb" aria-hidden="true"><span></span></div><div><h2>Помощник, который видит сервер изнутри</h2>'
            . '<p>Спрашивайте и поручайте обычными словами. Помощник сам смотрит журналы, службы и настройки, находит причину и предлагает исправление. Всё, что меняет сервер, выполняется только после вашего подтверждения.</p>'
            . '<p class="muted">Нужен ключ любого поставщика ИИ или адрес своей модели в локальной сети.</p></div></section>';
    }
    echo howto_block('ai', !$c['configured']);
    $kept = null; // значения из неудавшегося сохранения: форма показывает их, а не прежние настройки
    if (isset($_SESSION['ai_form']) && is_array($_SESSION['ai_form'])) {
        $kept = $_SESSION['ai_form'];
        unset($_SESSION['ai_form']);
    }
    $f = ['provider' => (string) ($kept['provider'] ?? $c['provider']), 'base' => (string) ($kept['base'] ?? $c['base']), 'model' => (string) ($kept['model'] ?? $c['model']), 'proxy' => (string) ($kept['proxy'] ?? $c['proxy'])];
    $custom = strpos($f['provider'], 'custom') === 0; // свой сервер: формат OpenAI или Anthropic
    $modelText = $f['model'] !== '' && !($c['models'] && in_array($f['model'], $c['models'], true)) ? $f['model'] : '';
    echo '<form class="panel form wide" method="post" action="?p=ai&amp;t=setup" autocomplete="off" id="ai-setup">' . csrf_field() . '<input type="hidden" name="op" value="save"><h2>' . ($c['configured'] ? 'Подключение' : 'Подключить ИИ') . '</h2>';
    if ($c['configured']) {
        echo '<p><span class="badge ok">Подключено</span> ' . e($c['provider_name']) . ' · модель <b>' . e($c['model']) . '</b>' . ($c['has_proxy'] ? ' · через прокси' : '') . '</p>';
    }
    if ($kept) {
        echo '<p class="ai-kept">Настройки не сохранены. В форме оставлено то, что вы ввели: исправьте и сохраните ещё раз. Действует прежнее подключение.</p>';
    }
    echo '<div class="inline"><label>Поставщик<select name="provider" id="ai-provider"><option value="auto">Определить по ключу</option>';
    foreach ($c['providers'] as $id => $name) {
        echo '<option value="' . e($id) . '"' . ($f['provider'] === $id ? ' selected' : '') . '>' . e($name) . '</option>';
    }
    echo '</select></label><label style="flex:2">Ключ API<input name="key" type="text" class="masked" autocomplete="off" spellcheck="false" data-lpignore="true" placeholder="'
        . ($c['key_tail'] !== '' ? 'сохранён (…' . e($c['key_tail']) . '), оставьте пустым' : 'sk-…  ·  sk-ant-…  ·  AIza…') . '"></label></div>';
    echo '<div class="inline" id="ai-custom"' . ($custom ? '' : ' hidden') . '><label style="flex:2">Адрес своего сервера<input name="base" class="mono" placeholder="http://192.168.1.50:8000/v1" value="' . e($custom ? $f['base'] : '') . '">'
        . '<span class="muted">Любой сервер с интерфейсом OpenAI: vLLM, Ollama, LM Studio, llama.cpp. Ключ нужен, только если сервер его требует.</span></label></div>';
    echo '<div class="inline"><label>Модель' . ($c['models'] ? '<select name="model"><option value="">Выбрать автоматически</option>' . implode('', array_map(function ($m) use ($f) {
        return '<option' . ($m === $f['model'] ? ' selected' : '') . '>' . e($m) . '</option>';
    }, $c['models'])) . '</select>' : '<span class="muted" style="padding:10px 0">список появится после подключения</span>') . '</label>'
        . '<label>Или название вручную <span class="muted">можно с параметрами запроса: <span class="mono">модель@reasoning_effort=high</span></span><input name="model_text" class="mono" placeholder="например, qwen3-coder" value="' . e($modelText) . '"><input type="hidden" name="model_text_was" value="' . e($modelText) . '"></label></div>';
    echo '<label>Прокси <span class="muted">необязательно: если поставщик недоступен с адреса вашего сервера' . ($c['has_proxy'] ? '. Логин и пароль скрыты; чтобы убрать прокси, очистите поле' : '') . '</span><input name="proxy" class="mono" autocomplete="off" placeholder="http://user:password@203.0.113.5:3128 или socks5://…" value="' . e($f['proxy']) . '"></label>';
    echo '<div class="form-foot"><span class="muted">Панель проверит ключ и сама загрузит список моделей.</span><button class="btn primary" type="submit">' . ($c['configured'] ? 'Сохранить' : 'Подключить') . '</button></div></form>';

    if ($c['configured']) {
        // Запасные подключения: ключи других поставщиков или второй ключ того же. Переключение одной кнопкой; при отказе основного ключа — само.
        $saved = (array) ($c['saved'] ?? []);
        $hid = csrf_field();
        echo '<section class="panel" id="spare"><h2>Запасные подключения</h2><p class="muted">Добавьте ключи других поставщиков или второй ключ того же. Переключаться между ними можно одной кнопкой. '
            . 'Если основной ключ перестанут принимать или на нём кончатся деньги, помощник сам перейдёт на первое работающее запасное и скажет об этом в диалоге.</p>';
        echo '<ul class="ai-conns"><li class="on"><span class="badge ok">Основное</span><b>' . e($c['provider_name']) . '</b><span class="mono">' . e($c['model']) . '</span>'
            . ($c['key_tail'] !== '' ? '<span class="muted">ключ …' . e($c['key_tail']) . '</span>' : '') . ($c['exec'] ? '<span class="muted">доступ к серверу включён</span>' : '') . '</li>';
        foreach ($saved as $x) {
            echo '<li><span class="badge none">Запасное</span><b>' . e((string) $x['provider_name']) . '</b><span class="mono">' . e((string) $x['model']) . '</span>'
                . ($x['key_tail'] !== '' ? '<span class="muted">ключ …' . e((string) $x['key_tail']) . '</span>' : '') . ($x['base'] !== '' ? '<span class="muted mono">' . e((string) $x['base']) . '</span>' : '')
                . ($x['exec'] ? '<span class="muted">доступ к серверу включён</span>' : '') . '<span class="grow"></span>'
                . '<form method="post" action="?p=ai&amp;t=setup">' . $hid . '<input type="hidden" name="op" value="use"><input type="hidden" name="id" value="' . e((string) $x['id']) . '"><button class="btn" type="submit">Сделать основным</button></form>'
                . '<form method="post" action="?p=ai&amp;t=setup" data-confirm="Удалить запасное подключение? Его ключ будет стёрт с сервера.">' . $hid . '<input type="hidden" name="op" value="drop"><input type="hidden" name="id" value="' . e((string) $x['id']) . '"><button class="btn danger" type="submit">Удалить</button></form></li>';
        }
        echo '</ul><details class="ai-spare-add"' . ($saved ? '' : ' open') . '><summary class="btn">Добавить запасное подключение</summary>'
            . '<form class="form" method="post" action="?p=ai&amp;t=setup" autocomplete="off">' . $hid . '<input type="hidden" name="op" value="spare">'
            . '<div class="inline"><label>Поставщик<select name="provider" data-ai-provider><option value="auto">Определить по ключу</option>';
        foreach ($c['providers'] as $pid => $name) {
            echo '<option value="' . e($pid) . '">' . e($name) . '</option>';
        }
        echo '</select></label><label style="flex:2">Ключ API<input name="key" type="text" class="masked" autocomplete="off" spellcheck="false" data-lpignore="true" placeholder="sk-…  ·  sk-ant-…  ·  AIza…"></label></div>'
            . '<div class="inline" data-ai-custom hidden><label style="flex:2">Адрес своего сервера<input name="base" class="mono" placeholder="http://192.168.1.50:8000/v1"></label></div>'
            . '<div class="inline"><label>Модель <span class="muted">необязательно: панель выберет сама, потом можно сменить</span><input name="model_text" class="mono" placeholder="выбрать автоматически"></label></div>'
            . '<div class="form-foot"><span class="muted">Панель проверит ключ запросом к поставщику. Основное подключение при этом не меняется.</span><button class="btn primary" type="submit">Добавить</button></div></form></details></section>';

        echo '<section class="panel" id="exec"><h2>Доступ к серверу</h2>';
        if ($c['exec']) {
            echo '<p><span class="badge ok">Включён</span> Помощник выполняет команды на сервере от имени root.</p>';
        } else {
            echo '<p><span class="badge none">Выключен</span> Помощник не видит сервер и может только советовать.</p>';
        }
        echo '<ul class="ai-rules"><li><b>Сам, без вопросов</b> помощник выполняет только команды, которые читают состояние: журналы, службы, место на диске, настройки.</li>'
            . '<li><b>Только после кнопки «Выполнить»</b>: всё, что меняет сервер, обращается в интернет или читает файлы с паролями и ключами. Вы видите команду целиком до запуска.</li>'
            . '<li><b>Опасные команды</b> (удаление данных, остановка сервера, смена доступа) отмечаются красным.</li>'
            . '<li>Каждая выполненная команда записывается в журнал действий в «Настройках».</li></ul>';
        if ($c['exec']) {
            echo '<form method="post" action="?p=ai&amp;t=setup">' . csrf_field() . '<input type="hidden" name="op" value="exec_off"><button class="btn" type="submit">Выключить доступ к серверу</button></form>';
        } else {
            echo '<form class="ai-exec-form" method="post" action="?p=ai&amp;t=setup" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="exec_on">'
                . '<label>Пароль пользователя ' . e((string) $_SESSION['user']) . ' <input type="password" name="password" required autocomplete="off" style="width:240px"></label><button class="btn primary" type="submit">Включить доступ к серверу</button></form>'
                . '<p class="muted">Пароль нужен, чтобы включить это мог только администратор лично. Тот же самый, с которым вы входите в панель. Без пароля доступ включается из терминала сервера: <span class="mono">sudo dewiar-panel ai-access on</span></p>';
        }
        echo '</section>';
        echo '<section class="panel"><h2>Что уходит поставщику ИИ</h2><ul class="ai-rules"><li>Ваши вопросы и вывод выполненных команд: строки журналов, имена сайтов, настройки.</li>'
            . '<li>Пароли, токены, ключи и почтовые адреса в выводе команд заменяются на «[скрыто]» до отправки.</li>'
            . '<li>Ключ API хранится на вашем сервере в файле, доступном только root, и в панели не показывается.</li>'
            . '<li>Если данные не должны покидать вашу сеть, подключите свою модель: «Поставщик» → «Свой сервер».</li></ul>'
            . '<details><summary class="muted" style="cursor:pointer">Отключить помощника</summary><p style="margin-top:12px">'
            . action_btn('danger', 'ai_forget', '', 'Удалить ключи и отключить', 'Отключить ИИ-помощника', 'Ключи основного и запасных подключений будут удалены с сервера, доступ помощника к серверу выключен. Диалоги сохранятся.') . '</p></details></section>';
    }
    echo '<script src="' . asset('ai.js') . '"></script>';
    layout('ИИ-помощник', $c['configured'] ? 'ai-setup' : 'ai', (string) ob_get_clean(), $c['configured'] ? '' : 'Подключите модель, и помощник начнёт работать. <a href="?p=help#ai">Как это устроено</a>');
}
