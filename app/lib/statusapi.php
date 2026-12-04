<?php
/**
 * API состояния: только чтение, по ключу.
 *
 * Зачем. Чтобы состояние сервера могли забрать другие программы: внешний монитор, своя сводка, второй сервер
 * с панелью («Мои серверы»), ИИ-ассистент. Отдаётся то же, что видно на «Главной» и в «Доступности»: нагрузка,
 * память, диск, службы, сайты, свои проверки, сертификаты.
 *
 * Чего здесь нет и не будет: ни одного действия. Только GET; ключ не даёт войти в панель и ничего не меняет.
 * В ответе нет адресов своих проверок, заголовков, путей, IP посетителей и содержимого журналов.
 *
 * Ключи. Создаёт и отзывает администратор («Настройки» → «API»). Панель хранит не ключ, а его отпечаток (SHA-256),
 * поэтому показать ключ второй раз нельзя. Ключ передаётся в заголовке Authorization, а не в адресе: адреса попадают
 * в журналы. Пока ключей нет, API выключен. Подбор ключа и слишком частые запросы упираются в ограничения.
 */

const API_KEYS_MAX  = 10;
const API_PER_MIN   = 120; // запросов в минуту на один ключ
const API_BAD_MAX   = 20;  // неверных ключей с одного адреса за 10 минут

function api_keys_file(): string
{
    return cfg()['data_dir'] . '/api-keys.json';
}

function api_keys(): array
{
    $l = json_decode((string) @file_get_contents(api_keys_file()), true);
    return array_values(array_filter(is_array($l) ? $l : [], function ($k) {
        return is_array($k) && isset($k['id'], $k['hash'], $k['name']);
    }));
}

function api_keys_save(array $list): void
{
    $f = api_keys_file();
    file_put_contents($f, json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($f, 0600);
}

/** Создаёт ключ и возвращает [ошибка или null, сам ключ]. Ключ виден только в этот момент. */
function api_key_new(string $name): array
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 40 || preg_match('/[\x00-\x1F\x7F<>]/', $name)) {
        return ['Назовите ключ, чтобы потом понять, кому он выдан: до 40 знаков.', ''];
    }
    $list = api_keys();
    if (count($list) >= API_KEYS_MAX) {
        return ['Ключей может быть не больше ' . API_KEYS_MAX . '. Отзовите ненужный.', ''];
    }
    foreach ($list as $k) {
        if (mb_strtolower($k['name']) === mb_strtolower($name)) {
            return ['Ключ с таким названием уже есть.', ''];
        }
    }
    $key = 'dwr_' . bin2hex(random_bytes(24));
    $list[] = ['id' => bin2hex(random_bytes(4)), 'name' => $name, 'hash' => hash('sha256', $key), 'tail' => substr($key, -4), 'created' => time(), 'used' => 0, 'by' => (string) ($_SESSION['user'] ?? '')];
    api_keys_save($list);
    return [null, $key];
}

function api_key_drop(string $id): ?string
{
    $list = api_keys();
    foreach ($list as $i => $k) {
        if ($k['id'] === $id) {
            unset($list[$i]);
            api_keys_save($list);
            return $k['name'];
        }
    }
    return null;
}

function api_out(int $code, array $body): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Счётчики ограничений в одном файле: неверные ключи по адресам и запросы по ключам. Возвращает, можно ли продолжать. */
function api_limit(string $what, string $who, int $max, int $window, bool $count = true): bool
{
    $f = cfg()['data_dir'] . '/api-limit.json';
    $h = @fopen($f, 'c+');
    if (!$h) {
        return true; // не смогли посчитать — не мешаем работе, ключ всё равно проверяется
    }
    flock($h, LOCK_EX);
    $d = json_decode((string) stream_get_contents($h), true);
    $d = is_array($d) ? $d : [];
    $now = time();
    foreach ($d as $k => $v) {
        if ($now - (int) ($v[1] ?? 0) > 600) {
            unset($d[$k]);
        }
    }
    $key = $what . ':' . $who;
    $v = $d[$key] ?? [0, $now];
    if ($now - $v[1] >= $window) {
        $v = [0, $now];
    }
    $ok = $v[0] < $max;
    if ($count) {
        $v[0]++;
        $d[$key] = $v;
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, (string) json_encode($d));
    }
    flock($h, LOCK_UN);
    fclose($h);
    @chmod($f, 0600);
    return $ok;
}

/** Собирает состояние сервера. Всё берётся из тех же источников, что и страницы панели; ответ помощника живёт 20 секунд. */
function api_status(): array
{
    $s = sys_stats();
    $problems = [];
    $worst = 'ok';
    $mark = function (string $st, string $text) use (&$problems, &$worst): void {
        if ($st === 'bad' || ($st === 'warn' && $worst === 'ok')) {
            $worst = $st;
        }
        $problems[] = ['state' => $st, 'text' => $text];
    };
    $diskPct = $s['disk_total'] > 0 ? round(100 * $s['disk_used'] / $s['disk_total'], 1) : 0;
    $memPct = $s['mem_total'] > 0 ? round(100 * $s['mem_used'] / $s['mem_total'], 1) : 0;
    if ($diskPct >= 95) {
        $mark('bad', "Диск заполнен на $diskPct%");
    } elseif ($diskPct >= 90) {
        $mark('warn', "Диск заполнен на $diskPct%");
    }

    $services = [];
    foreach (helper_json_cached(['services'], 20)['data'] ?? [] as $sv) {
        $name = preg_replace('/\.service$/', '', (string) ($sv['unit'] ?? ''));
        $services[] = ['name' => $name, 'active' => ($sv['active'] ?? '') === 'active', 'state' => (string) ($sv['active'] ?? '')];
        if (($sv['active'] ?? '') === 'failed') {
            $mark('bad', "Служба $name остановилась с ошибкой");
        }
    }

    $sites = [];
    foreach (helper_json_cached(['sitecheck'], 20)['data'] ?? [] as $x) {
        $sites[$x['domain']] = ['domain' => $x['domain'], 'state' => $x['state'], 'text' => $x['text'], 'code' => (int) $x['code'], 'ms' => (int) $x['ms'],
            'uptime_day' => (float) $x['uptime'], 'checked' => (int) $x['time'], 'cert_days' => null];
        if ($x['state'] === 'bad') {
            $mark('bad', 'Сайт ' . $x['domain'] . ': ' . mb_strtolower($x['text']));
        }
    }
    $seenCert = [];
    foreach (helper_json_cached(['sites'], 120)['data'] ?? [] as $site) {
        $cs = cert_state($site);
        $d = (string) ($site['domain'] ?? '');
        if ($cs[2] === null || $d === '') {
            continue;
        }
        if (isset($sites[$d])) {
            $sites[$d]['cert_days'] = $cs[2];
        }
        $file = (string) ($site['cert'] ?? $d);
        if ($cs[2] <= 7 && !isset($seenCert[$file])) { // общий сертификат на несколько сайтов называем один раз
            $seenCert[$file] = true;
            $mark($cs[2] < 0 ? 'bad' : 'warn', "Сертификат $d: " . mb_strtolower($cs[1]));
        }
    }

    $checks = [];
    foreach (helper_json_cached(['own-list'], 20)['data']['checks'] ?? [] as $c) {
        if (!$c['on']) {
            continue;
        }
        $checks[] = ['id' => $c['id'], 'name' => $c['name'], 'kind' => $c['kind'], 'state' => $c['state'], 'text' => $c['state_text'], 'ms' => (int) $c['ms'],
            'uptime_day' => $c['uptime'], 'after' => $c['after_names'], 'checked' => (int) $c['time']];
        if ($c['state'] === 'bad') {
            $mark('bad', 'Проверка «' . $c['name'] . '»: ' . mb_strtolower(mb_substr($c['state_text'], 0, 1)) . mb_substr($c['state_text'], 1));
        }
    }
    return [
        'state' => $worst, // ok — всё в порядке, warn — есть замечания, bad — что-то не работает
        'problems' => $problems,
        'time' => time(),
        'panel' => ['version' => DSP_VERSION, 'host' => $s['host']],
        'server' => ['uptime' => $s['uptime'], 'cpus' => $s['cpus'], 'load' => array_map(function ($v) {
            return round((float) $v, 2);
        }, array_slice($s['load'], 0, 3)), 'mem_used_pct' => $memPct, 'mem_total' => (int) $s['mem_total'], 'disk_used_pct' => $diskPct, 'disk_total' => (int) $s['disk_total']],
        'services' => $services,
        'sites' => array_values($sites),
        'checks' => $checks,
    ];
}

/** Точка входа для адресов /api/v1/…: вызывается из index.php до сессии, чтобы не раздавать программам куки. */
function status_api(string $path): void
{
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $keys = api_keys();
    if (!$keys) {
        api_out(404, ['error' => 'API выключен: администратор панели ещё не создал ни одного ключа.']);
        return;
    }
    $ip = client_ip() ?: 'unknown';
    $given = '';
    if (preg_match('/^Bearer\s+(dwr_[a-f0-9]{48})$/', trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '')), $m)) {
        $given = hash('sha256', $m[1]);
    }
    $who = null;
    foreach ($keys as $i => $k) {
        if ($given !== '' && hash_equals((string) $k['hash'], $given)) {
            $who = $i;
        }
    }
    if ($who === null) {
        // Верный ключ проходит всегда; ограничение касается только неверных, чтобы чужой подбор с общего адреса не отключил вашу программу
        if (!api_limit('bad', $ip, API_BAD_MAX, 600)) {
            header('Retry-After: 600');
            api_out(429, ['error' => 'Слишком много неверных ключей с этого адреса. Повторите через 10 минут.']);
            return;
        }
        header('WWW-Authenticate: Bearer');
        api_out(401, ['error' => 'Нужен ключ в заголовке «Authorization: Bearer dwr_…». Ключ создаётся в панели: «Настройки» → «API».']);
        return;
    }
    $path = rtrim($path, '/');
    $mcp = $path === '/api/v1/mcp';
    if (!$mcp && $method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        api_out(405, ['error' => 'API только для чтения: поддерживается один метод, GET.']);
        return;
    }
    if (!api_limit('key', $keys[$who]['id'], API_PER_MIN, 60)) {
        header('Retry-After: 60');
        api_out(429, ['error' => 'Слишком часто: не больше ' . API_PER_MIN . ' запросов в минуту на один ключ.']);
        return;
    }
    if (time() - (int) ($keys[$who]['used'] ?? 0) > 60) { // отметка «когда пользовались» обновляется не чаще раза в минуту
        $keys[$who]['used'] = time();
        $keys[$who]['used_ip'] = $ip;
        api_keys_save($keys);
    }
    if ($mcp) {
        mcp_handle($method);
    } elseif ($path === '/api/v1/status') {
        api_out(200, api_status());
    } elseif ($path === '/api/v1/health') { // для внешних мониторов: им достаточно кода ответа
        $st = api_status();
        api_out($st['state'] === 'bad' ? 503 : 200, ['state' => $st['state'], 'problems' => $st['problems'], 'time' => $st['time']]);
    } else {
        api_out(404, ['error' => 'Такого адреса нет.', 'endpoints' => ['/api/v1/status' => 'полное состояние сервера', '/api/v1/health' => 'коротко: код 200, пока всё работает, и 503, если что-то не работает', '/api/v1/mcp' => 'то же состояние для ИИ-ассистентов по протоколу MCP']]);
    }
}

/* ---------- MCP: то же состояние для ИИ-ассистентов ---------- */

/*
 * MCP (Model Context Protocol) — способ, которым ИИ-ассистенты подключают внешние источники. Здесь это тонкая обёртка
 * над api_status(): четыре инструмента, все только читают. Ключ тот же, что у API.
 *
 * Транспорт — Streamable HTTP: каждый запрос JSON-RPC приходит отдельным POST, ответ — один JSON, без потоков и сессий.
 * Поддержаны обе эпохи протокола: редакция 2026-07-28 (версия и сведения о клиенте в _meta каждого запроса, метод
 * server/discover, заголовки Mcp-Method и Mcp-Name сверяются с телом) и прежние 2025-03-26…2025-11-25 (сначала initialize).
 */

const MCP_MODERN = ['2026-07-28'];
const MCP_LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];

function mcp_tools(): array
{
    $none = ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false];
    $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    return [
        ['name' => 'server_status', 'title' => 'Состояние сервера', 'description' => 'Общая оценка сервера (ok, warn или bad), список замечаний, нагрузка, память и диск. Начинать стоит с этого инструмента.', 'inputSchema' => $none, 'annotations' => $ro],
        ['name' => 'list_sites', 'title' => 'Сайты', 'description' => 'Сайты сервера: отвечает ли каждый, код и время ответа, доля рабочего времени за сутки, сколько дней до конца сертификата.',
            'inputSchema' => ['type' => 'object', 'properties' => ['only_problems' => ['type' => 'boolean', 'description' => 'Показать только сайты с замечаниями']], 'additionalProperties' => false], 'annotations' => $ro],
        ['name' => 'list_checks', 'title' => 'Свои проверки', 'description' => 'Проверки служб, заданные администратором (базы, очереди, модели, n8n и другие): состояние, причина отказа и от каких проверок зависит каждая. «wait» значит, что проверка ждёт, пока заработает первопричина.', 'inputSchema' => $none, 'annotations' => $ro],
        ['name' => 'list_services', 'title' => 'Службы', 'description' => 'Системные службы сервера (nginx, PHP, база данных, почта) и работают ли они.', 'inputSchema' => $none, 'annotations' => $ro],
    ];
}

/** Выполняет инструмент и возвращает [текст для ассистента, ошибка ли это]. */
function mcp_call(string $name, array $args): ?array
{
    $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE;
    $st = api_status();
    $word = ['ok' => 'всё в порядке', 'warn' => 'есть замечания', 'bad' => 'что-то не работает'];
    switch ($name) {
        case 'server_status':
            return ['Сервер ' . $st['panel']['host'] . ': ' . $word[$st['state']] . '. Замечаний: ' . count($st['problems']) . ".\n"
                . json_encode(['state' => $st['state'], 'problems' => $st['problems'], 'server' => $st['server'], 'panel' => $st['panel'], 'time' => $st['time'],
                    'counts' => ['sites' => count($st['sites']), 'checks' => count($st['checks']), 'services' => count($st['services'])]], $j), false];
        case 'list_sites':
            $l = $st['sites'];
            if (!empty($args['only_problems'])) {
                $l = array_values(array_filter($l, function ($x) {
                    return $x['state'] !== 'ok' || ($x['cert_days'] !== null && $x['cert_days'] <= 7);
                }));
            }
            return ['Сайтов: ' . count($l) . (!empty($args['only_problems']) ? ' (только с замечаниями)' : '') . ". Проверка идёт раз в 5 минут.\n" . json_encode($l, $j), false];
        case 'list_checks':
            return ['Своих проверок: ' . count($st['checks']) . ".\n" . json_encode($st['checks'], $j), false];
        case 'list_services':
            return ['Служб: ' . count($st['services']) . ".\n" . json_encode($st['services'], $j), false];
    }
    return null;
}

function mcp_send(int $http, $id, ?array $result, ?array $error = null): void
{
    $body = ['jsonrpc' => '2.0', 'id' => $id] + ($error ? ['error' => $error] : ['result' => $result ?: new stdClass()]);
    api_out($http, $body);
}

function mcp_handle(string $method): void
{
    // Страница чужого сайта в браузере не должна дотянуться до панели: Origin, если он есть, обязан совпадать с адресом панели
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && strcasecmp((string) parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : ''), (string) ($_SERVER['HTTP_HOST'] ?? '')) !== 0) {
        mcp_send(403, null, null, ['code' => -32600, 'message' => 'Origin not allowed']);
        return;
    }
    if ($method !== 'POST') {
        header('Allow: POST');
        mcp_send(405, null, null, ['code' => -32600, 'message' => 'Use POST: this MCP endpoint has no GET stream and no sessions']);
        return;
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, 262144);
    $rq = json_decode($raw, true);
    if (!is_array($rq) || ($rq['jsonrpc'] ?? '') !== '2.0' || !is_string($rq['method'] ?? null)) {
        mcp_send(400, null, null, is_array($rq) ? ['code' => -32600, 'message' => 'Invalid Request: one JSON-RPC 2.0 request per POST'] : ['code' => -32700, 'message' => 'Parse error']);
        return;
    }
    $rpc = $rq['method'];
    $params = is_array($rq['params'] ?? null) ? $rq['params'] : [];
    $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
    $hasId = array_key_exists('id', $rq);
    $id = $rq['id'] ?? null;
    $hdrVer = trim((string) ($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? ''));
    $metaVer = isset($meta['io.modelcontextprotocol/protocolVersion']) ? (string) $meta['io.modelcontextprotocol/protocolVersion'] : '';
    $all = array_merge(MCP_MODERN, MCP_LEGACY);
    $server = ['name' => 'dewiar-server-panel', 'title' => 'Dewiar Server Panel', 'version' => DSP_VERSION];
    $about = 'Состояние сервера под управлением Dewiar Server Panel: только чтение. Начните с server_status; подробности дают list_sites, list_checks и list_services. Изменить что-либо на сервере через это подключение нельзя.';

    if (!$hasId) { // уведомление (например, notifications/initialized у прежних клиентов): принять и ничего не отвечать
        http_response_code(202);
        return;
    }
    $modern = $metaVer !== '' || in_array($hdrVer, MCP_MODERN, true);
    if ($modern) {
        if ($hdrVer === '' || $metaVer === '' || $hdrVer !== $metaVer) {
            mcp_send(400, $id, null, ['code' => -32020, 'message' => 'Header mismatch: MCP-Protocol-Version header must be present and equal to _meta io.modelcontextprotocol/protocolVersion']);
            return;
        }
        if (!in_array($metaVer, MCP_MODERN, true)) {
            mcp_send(400, $id, null, ['code' => -32022, 'message' => 'Unsupported protocol version', 'data' => ['supported' => $all, 'requested' => $metaVer]]);
            return;
        }
        $un = function (string $v): string { // значение заголовка может прийти в виде =?base64?…?=
            return preg_match('/^=\?base64\?(.*)\?=$/', $v, $m) ? (string) base64_decode($m[1], true) : $v;
        };
        if ((string) ($_SERVER['HTTP_MCP_METHOD'] ?? '') !== $rpc) {
            mcp_send(400, $id, null, ['code' => -32020, 'message' => 'Header mismatch: Mcp-Method header must equal the request method']);
            return;
        }
        if ($rpc === 'tools/call' && $un((string) ($_SERVER['HTTP_MCP_NAME'] ?? '')) !== (string) ($params['name'] ?? '')) {
            mcp_send(400, $id, null, ['code' => -32020, 'message' => 'Header mismatch: Mcp-Name header must equal params.name']);
            return;
        }
        $m = ['_meta' => ['io.modelcontextprotocol/serverInfo' => $server]];
        if ($rpc === 'server/discover') {
            mcp_send(200, $id, ['resultType' => 'complete', 'supportedVersions' => $all, 'capabilities' => ['tools' => new stdClass()], 'instructions' => $about, 'ttlMs' => 3600000, 'cacheScope' => 'private'] + $m);
        } elseif ($rpc === 'tools/list') {
            mcp_send(200, $id, ['resultType' => 'complete', 'tools' => mcp_tools(), 'ttlMs' => 3600000, 'cacheScope' => 'private'] + $m);
        } elseif ($rpc === 'tools/call') {
            $r = mcp_call((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
            if ($r === null) {
                mcp_send(200, $id, null, ['code' => -32602, 'message' => 'Unknown tool: ' . mb_substr((string) ($params['name'] ?? ''), 0, 60)]);
            } else {
                mcp_send(200, $id, ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => $r[0]]], 'isError' => $r[1]] + $m);
            }
        } else {
            mcp_send(404, $id, null, ['code' => -32601, 'message' => 'Method not found']);
        }
        return;
    }
    // Прежние редакции: сначала initialize, версия согласуется один раз
    if ($hdrVer !== '' && !in_array($hdrVer, MCP_LEGACY, true)) {
        mcp_send(400, $id, null, ['code' => -32022, 'message' => 'Unsupported protocol version', 'data' => ['supported' => $all, 'requested' => $hdrVer]]);
        return;
    }
    if ($rpc === 'initialize') {
        $want = (string) ($params['protocolVersion'] ?? '');
        mcp_send(200, $id, ['protocolVersion' => in_array($want, MCP_LEGACY, true) ? $want : MCP_LEGACY[0], 'capabilities' => ['tools' => new stdClass()], 'serverInfo' => $server, 'instructions' => $about]);
    } elseif ($rpc === 'ping') {
        mcp_send(200, $id, []);
    } elseif ($rpc === 'tools/list') {
        mcp_send(200, $id, ['tools' => mcp_tools()]);
    } elseif ($rpc === 'tools/call') {
        $r = mcp_call((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
        if ($r === null) {
            mcp_send(200, $id, null, ['code' => -32602, 'message' => 'Unknown tool: ' . mb_substr((string) ($params['name'] ?? ''), 0, 60)]);
        } else {
            mcp_send(200, $id, ['content' => [['type' => 'text', 'text' => $r[0]]], 'isError' => $r[1]]);
        }
    } else {
        mcp_send(200, $id, null, ['code' => -32601, 'message' => 'Method not found']);
    }
}

/* ---------- Настройки → API: ключи ---------- */

function page_apikeys(): void
{
    $result = null;
    $made = '';
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'new') {
        [$err, $made] = api_key_new((string) ($_POST['name'] ?? ''));
        audit('Ключ API создан', trim((string) ($_POST['name'] ?? '')), $err === null);
        $result = $err !== null ? [1, $err] : null;
    } elseif ($op === 'drop') {
        $name = api_key_drop((string) ($_POST['id'] ?? ''));
        audit('Ключ API отозван', (string) $name, $name !== null);
        $_SESSION['flash'] = $name !== null ? [0, "Ключ «{$name}» отозван: программы с ним больше не получат ответа."] : [1, 'Ключ не найден: возможно, его уже отозвали.'];
        header('Location: ?p=apikeys');
        exit;
    }
    if (!$result && isset($_SESSION['flash'])) {
        $result = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    $keys = api_keys();
    $base = (is_https() ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'адрес-панели');
    ob_start();
    if ($result) {
        echo '<p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . e($result[1]) . '</p>';
    }
    if ($made !== '') {
        echo '<section class="panel api-made"><h2>Ключ создан: скопируйте его сейчас</h2><p>Панель хранит только отпечаток ключа, поэтому второй раз показать его не сможет. Если потеряете, отзовите этот и создайте новый.</p>'
            . '<pre class="code api-key">' . e($made) . '</pre><p class="muted">Нажмите на ключ: он выделится целиком.</p>'
            . '<p class="muted">Проверка из терминала любого компьютера:</p><pre class="code">curl -H "Authorization: Bearer ' . e($made) . '" ' . e($base) . '/api/v1/status</pre></section>';
    }
    echo '<section class="panel"><h2>Состояние сервера для других программ</h2>'
        . '<p class="api-lead">API отдаёт то же, что видно на «Главной» и в «Доступности»: нагрузку, память, диск, службы, сайты, свои проверки и сроки сертификатов. '
        . 'Он <b>только для чтения</b>: ключ не даёт войти в панель и ничего на сервере не меняет. Пригодится внешнему монитору, своей сводке и списку «Мои серверы» в другой панели. '
        . '<a href="?p=help#api">Подробнее в справке</a>.</p>'
        . '<ul class="api-urls"><li><span class="mono">' . e($base) . '/api/v1/status</span><span class="muted">полное состояние в JSON</span></li>'
        . '<li><span class="mono">' . e($base) . '/api/v1/health</span><span class="muted">коротко для мониторов: код 200, пока всё работает, и 503, если что-то не работает</span></li>'
        . '<li><span class="mono">' . e($base) . '/api/v1/mcp</span><span class="muted">для ИИ-ассистентов (протокол MCP): можно спросить о сервере обычными словами</span></li></ul>'
        . '<p class="muted">Ключ передаётся в заголовке: <span class="mono">Authorization: Bearer dwr_…</span>. Для MCP в настройках ассистента указываются тот же адрес и тот же заголовок.</p></section>';

    echo '<section class="panel"><h2>Ключи</h2>';
    if (!$keys) {
        echo '<p class="muted">Ключей нет, поэтому API сейчас выключен: на любой запрос панель ответит отказом.</p>';
    } else {
        echo '<ul class="own-list">';
        foreach ($keys as $k) {
            $used = (int) ($k['used'] ?? 0);
            echo '<li class="rm-item"><div class="rm-who"><b>' . e($k['name']) . '</b><span class="mono muted">dwr_…' . e((string) ($k['tail'] ?? '')) . '</span></div>'
                . '<div class="rm-meta"><span>создан ' . date('d.m.Y', (int) $k['created']) . (($k['by'] ?? '') !== '' ? ', ' . e($k['by']) : '') . '</span>'
                . '<span>' . ($used ? 'последний запрос ' . date('d.m.Y H:i', $used) . (($k['used_ip'] ?? '') !== '' ? ' с адреса ' . e($k['used_ip']) : '') : 'ещё не использовался') . '</span></div>'
                . '<form class="rm-acts" method="post" action="?p=apikeys">' . csrf_field() . '<input type="hidden" name="op" value="drop"><input type="hidden" name="id" value="' . e($k['id']) . '">'
                . '<button class="btn danger" type="submit">Отозвать</button></form></li>';
        }
        echo '</ul>';
    }
    echo '<form class="form api-new" method="post" action="?p=apikeys">' . csrf_field() . '<input type="hidden" name="op" value="new">'
        . '<label>Новый ключ: кому или для чего<input name="name" required maxlength="40" placeholder="Например: монитор, сводка, второй сервер" value="' . e($result && $result[0] !== 0 ? (string) ($_POST['name'] ?? '') : '') . '"></label>'
        . '<div class="form-foot"><span class="muted">Каждой программе — свой ключ: тогда один можно отозвать, не трогая остальные.</span><button class="btn primary" type="submit">Создать ключ</button></div></form></section>';
    layout('API', 'apikeys', (string) ob_get_clean(), 'Доступ к состоянию сервера для других программ: только чтение, по ключу.');
}
