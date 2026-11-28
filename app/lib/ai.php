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

function ai_chat_new(): array
{
    return ['id' => bin2hex(random_bytes(6)), 'user' => (string) $_SESSION['user'], 'title' => '', 'time' => time(), 'messages' => [], 'pending' => null];
}

/** Диалоги текущего пользователя, новые сверху. Старше 60 дней удаляются. */
function ai_chat_list(): array
{
    $out = [];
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

/** Сообщения в том виде, в каком их получает модель. Старые длинные выводы команд сокращаются. */
function ai_for_model(array $chat): array
{
    $out = [];
    $budget = 90000;
    foreach (array_reverse($chat['messages']) as $m) {
        $text = (string) $m['content'];
        if ($m['role'] === 'tool') {
            $body = $budget < 30000 && mb_strlen($text) > 600 ? mb_substr($text, 0, 500) . "\n[вывод сокращён]" : $text;
            $text = ($m['state'] ?? '') === 'denied' ? "Пользователь отклонил команду:\n{$m['cmd']}\nНе повторяй её. Предложи другой путь или спроси, что не так."
                : (($m['state'] ?? '') === 'disabled' ? 'Команда не выполнена: выполнение команд выключено в настройках помощника.'
                    : "Результат команды (код завершения {$m['rc']}):\n```\n$body\n```");
        }
        $budget -= mb_strlen($text);
        if ($budget < 0 && $out) {
            break;
        }
        $out[] = ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $text];
    }
    return array_reverse($out);
}

function ai_json(array $d): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

function ai_run(array &$chat, string $cmd, bool $confirmed): array
{
    @set_time_limit(150);
    [$rc, $out] = helper(['ai-exec'], (string) json_encode(['cmd' => $cmd, 'confirmed' => $confirmed, 'user' => (string) $_SESSION['user']]));
    $r = json_decode($out, true);
    if (!is_array($r)) {
        return ['state' => 'error', 'error' => 'Помощник не смог выполнить команду: ' . mb_substr($out, 0, 300)];
    }
    if ($r['state'] === 'confirm') {
        $chat['pending'] = ['cmd' => $cmd, 'level' => $r['level'], 'why' => $r['why']];
        return ['state' => 'confirm', 'cmd' => $cmd, 'level' => $r['level'], 'why' => $r['why']];
    }
    if ($r['state'] === 'disabled') {
        $chat['messages'][] = ['role' => 'tool', 'cmd' => $cmd, 'state' => 'disabled', 'content' => '', 'rc' => 0];
        return ['state' => 'disabled', 'cmd' => $cmd];
    }
    audit('ai: команда' . ($confirmed ? ' (подтверждена)' : ''), $cmd, (int) $r['rc'] === 0);
    $chat['messages'][] = ['role' => 'tool', 'cmd' => $cmd, 'state' => 'ran', 'content' => (string) $r['output'], 'rc' => (int) $r['rc'], 'confirmed' => $confirmed];
    return ['state' => 'ran', 'cmd' => $cmd, 'rc' => (int) $r['rc'], 'output' => (string) $r['output'], 'confirmed' => $confirmed, 'more' => true];
}

/** Запросы страницы диалога. */
function ai_api(string $do): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_ok()) {
        http_response_code(403);
        ai_json(['error' => 'Сессия устарела. Обновите страницу.']);
        return;
    }
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    session_write_close(); // долгий запрос к модели не должен задерживать остальные страницы панели
    $chat = ai_chat_load((string) ($in['chat'] ?? '')) ?? ai_chat_new();

    if ($do === 'send') {
        $text = trim((string) ($in['text'] ?? ''));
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
        $chat['messages'][] = ['role' => 'user', 'content' => $text];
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
        [$rc, $out] = helper(['ai-chat'], (string) json_encode(['messages' => ai_for_model($chat)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $r = json_decode($out, true);
        if (!is_array($r) || empty($r['ok'])) {
            ai_json(['chat' => $chat['id'], 'error' => is_array($r) ? (string) $r['error'] : 'Помощник не ответил: ' . mb_substr($out, 0, 300)]);
            return;
        }
        $text = (string) $r['text'];
        $cmd = preg_match('/```run[ \t]*\r?\n(.*?)\r?\n?```/s', $text, $m) ? trim($m[1]) : '';
        $shown = trim((string) preg_replace('/```run[ \t]*\r?\n.*?```/s', '', $text));
        $chat['messages'][] = ['role' => 'assistant', 'content' => $text];
        $res = ['chat' => $chat['id'], 'text' => $shown, 'state' => 'done'];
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
        $result = helper(['ai-save'], (string) json_encode(['provider' => (string) ($_POST['provider'] ?? 'auto'), 'key' => trim((string) ($_POST['key'] ?? '')), 'base' => trim((string) ($_POST['base'] ?? '')),
            'model' => trim((string) (($_POST['model_text'] ?? '') !== '' ? $_POST['model_text'] : ($_POST['model'] ?? ''))), 'proxy' => trim((string) ($_POST['proxy'] ?? ''))]));
    } elseif ($op === 'exec_on' || $op === 'exec_off') {
        $result = helper(['ai-exec-mode'], (string) json_encode(['on' => $op === 'exec_on', 'login' => (string) $_SESSION['user'], 'password' => (string) ($_POST['password'] ?? '')]));
        audit('ai: выполнение команд ' . ($op === 'exec_on' ? 'включено' : 'выключено'), '', $result[0] === 0);
    } elseif ($op === 'forget') {
        $result = helper(['ai-forget']);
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
        echo '<div class="ai-bar"><span class="ai-model" title="Поставщик и модель">' . icon('ai', 'violet', 20) . e($c['provider_name']) . ' · <b>' . e($c['model']) . '</b></span>'
            . '<span class="badge ' . ($c['exec'] ? 'ok' : 'none') . '">' . ($c['exec'] ? 'Видит сервер и выполняет команды' : 'Только советы') . '</span><span class="grow"></span>'
            . ($list ? '<details class="ai-history"><summary class="btn">Прежние диалоги</summary><ul>' . implode('', array_map(function ($x) {
                return '<li><a href="?p=ai&amp;c=' . e($x['id']) . '">' . e($x['title']) . '<small>' . date('d.m H:i', $x['time']) . '</small></a></li>';
            }, $list)) . '</ul></details>' : '') . '<a class="btn" href="?p=ai">Новый диалог</a></div>';
        echo '<section class="ai-chat" id="ai-chat"><div class="ai-log" id="ai-log" aria-live="polite"></div>'
            . '<div class="ai-empty" id="ai-empty"><div class="ai-orb" aria-hidden="true"><span></span></div><h2>Чем помочь с сервером?</h2><p class="muted">'
            . ($c['exec'] ? 'Я вижу сервер изнутри: сам смотрю журналы, службы и настройки. Всё, что меняет сервер, делаю только после вашего подтверждения.'
                : 'Сейчас я могу только советовать. Чтобы я сам смотрел журналы и настройки, включите выполнение команд во вкладке «Подключение».') . '</p><div class="ai-chips">';
        foreach ($c['exec'] ? ['Проверь сервер: всё ли в порядке?', 'Что занимает место на диске?', 'Найди слабые места в защите', 'Почему в почтовой очереди много писем?', 'Какие ошибки были в журналах за сутки?', 'Что нагружает сервер прямо сейчас?']
            : ['Как ускорить сайт на WordPress?', 'Как настроить SPF и DKIM для почты?', 'Как защитить SSH от подбора паролей?'] as $q) {
            echo '<button type="button" class="ai-chip">' . e($q) . '</button>';
        }
        echo '</div></div><form class="ai-input" id="ai-form"><textarea id="ai-text" rows="1" placeholder="Спросите или поручите: «почему сайт shop.example.com отдаёт 502?»" aria-label="Сообщение помощнику"></textarea>'
            . '<button class="btn primary" type="submit" id="ai-send">Отправить</button></form></section>';
        echo '<script type="application/json" id="ai-data">' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) . '</script><script src="/assets/ai.js"></script>';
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
    $custom = $c['provider'] === 'custom';
    echo '<form class="panel form wide" method="post" action="?p=ai&amp;t=setup" autocomplete="off" id="ai-setup">' . csrf_field() . '<input type="hidden" name="op" value="save"><h2>' . ($c['configured'] ? 'Подключение' : 'Подключить ИИ') . '</h2>';
    if ($c['configured']) {
        echo '<p><span class="badge ok">Подключено</span> ' . e($c['provider_name']) . ' · модель <b>' . e($c['model']) . '</b>' . ($c['has_proxy'] ? ' · через прокси' : '') . '</p>';
    }
    echo '<div class="inline"><label>Поставщик<select name="provider" id="ai-provider"><option value="auto">Определить по ключу</option>';
    foreach ($c['providers'] as $id => $name) {
        echo '<option value="' . e($id) . '"' . ($c['provider'] === $id ? ' selected' : '') . '>' . e($name) . '</option>';
    }
    echo '</select></label><label style="flex:2">Ключ API<input name="key" type="text" class="masked" autocomplete="off" spellcheck="false" data-lpignore="true" placeholder="'
        . ($c['key_tail'] !== '' ? 'сохранён (…' . e($c['key_tail']) . '), оставьте пустым' : 'sk-…  ·  sk-ant-…  ·  AIza…') . '"></label></div>';
    echo '<div class="inline" id="ai-custom"' . ($custom ? '' : ' hidden') . '><label style="flex:2">Адрес своего сервера<input name="base" class="mono" placeholder="http://192.168.1.50:8000/v1" value="' . e($custom ? $c['base'] : '') . '">'
        . '<span class="muted">Любой сервер с интерфейсом OpenAI: vLLM, Ollama, LM Studio, llama.cpp. Ключ нужен, только если сервер его требует.</span></label></div>';
    echo '<div class="inline"><label>Модель' . ($c['models'] ? '<select name="model"><option value="">Выбрать автоматически</option>' . implode('', array_map(function ($m) use ($c) {
        return '<option' . ($m === $c['model'] ? ' selected' : '') . '>' . e($m) . '</option>';
    }, $c['models'])) . '</select>' : '<span class="muted" style="padding:10px 0">список появится после подключения</span>') . '</label>'
        . '<label>Или название вручную<input name="model_text" class="mono" placeholder="например, qwen3-coder" value="' . e($c['models'] && in_array($c['model'], $c['models'], true) ? '' : $c['model']) . '"></label></div>';
    echo '<label>Прокси <span class="muted">необязательно: если поставщик недоступен с адреса вашего сервера' . ($c['has_proxy'] ? '. Логин и пароль скрыты; чтобы убрать прокси, очистите поле' : '') . '</span><input name="proxy" class="mono" autocomplete="off" placeholder="http://user:password@203.0.113.5:3128 или socks5://…" value="' . e($c['proxy']) . '"></label>';
    echo '<div class="form-foot"><span class="muted">Панель проверит ключ и сама загрузит список моделей.</span><button class="btn primary" type="submit">' . ($c['configured'] ? 'Сохранить' : 'Подключить') . '</button></div></form>';

    if ($c['configured']) {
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
            . action_btn('danger', 'ai_forget', '', 'Удалить ключ и отключить', 'Отключить ИИ-помощника', 'Ключ будет удалён с сервера, доступ помощника к серверу выключен. Диалоги сохранятся.') . '</p></details></section>';
    }
    echo '<script src="/assets/ai.js"></script>';
    layout('ИИ-помощник', $c['configured'] ? 'ai-setup' : 'ai', (string) ob_get_clean(), $c['configured'] ? '' : 'Подключите модель, и помощник начнёт работать. <a href="?p=help#ai">Как это устроено</a>');
}
