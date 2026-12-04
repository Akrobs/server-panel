<?php
/**
 * Мои серверы: состояние других серверов с Dewiar Server Panel на одном экране.
 *
 * Как устроено. У каждого сервера есть API состояния только для чтения (см. app/lib/statusapi.php). Здесь хранится
 * список чужих панелей — название, адрес и ключ — и раз в 5 минут (и при открытии страницы) с каждой забирается
 * /api/v1/status. Управлять другим сервером отсюда нельзя: ключ даёт только чтение.
 *
 * Зачем ещё. Сервер не может сам сообщить, что пропал из интернета. Сосед может: если сервер из списка
 * не ответил два раза подряд, в Telegram уходит сообщение (переключатель у каждого сервера свой).
 *
 * Безопасность. Ключи лежат в файле, доступном только root, и в панель обратно не отдаются. Запросы идут через curl
 * от пользователя nobody, только по http и https, без перенаправлений. Из ответа берутся известные поля, остальное
 * отбрасывается: чужой сервер не может подсунуть в страницу произвольные данные.
 */

const NODES_FILE  = '/etc/dewiar-panel/nodes.json';
const NODES_STATE = '/var/lib/dewiar-checks/nodes.json';
const NODES_MAX   = 20;

function nodes_read(): array
{
    $l = json_decode((string) @file_get_contents(NODES_FILE), true);
    $out = [];
    foreach (is_array($l) ? $l : [] as $n) {
        if (is_array($n) && preg_match('/^[a-f0-9]{8}$/', (string) ($n['id'] ?? ''))) {
            $out[$n['id']] = $n + ['name' => '', 'url' => '', 'key' => '', 'insecure' => false, 'notify' => true];
        }
    }
    return $out;
}

function nodes_save(array $list): void
{
    if (!is_dir(dirname(NODES_FILE))) {
        mkdir(dirname(NODES_FILE), 0700, true);
    }
    $tmp = NODES_FILE . '.new';
    file_put_contents($tmp, json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    chmod($tmp, 0600);
    rename($tmp, NODES_FILE);
}

function nodes_state(): array
{
    $s = json_decode((string) @file_get_contents(NODES_STATE), true);
    return is_array($s) ? $s : [];
}

/** Из ответа чужой панели оставляем только известные поля нужного вида. */
function nodes_pick(array $d): array
{
    $str = function ($v, int $max): string {
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', ' ', is_scalar($v) ? (string) $v : '') ?? '', 0, $max);
    };
    $st = in_array($d['state'] ?? '', ['ok', 'warn', 'bad'], true) ? $d['state'] : 'warn';
    $problems = [];
    foreach (array_slice(is_array($d['problems'] ?? null) ? $d['problems'] : [], 0, 30) as $p) {
        if (is_array($p)) {
            $problems[] = ['state' => ($p['state'] ?? '') === 'bad' ? 'bad' : 'warn', 'text' => $str($p['text'] ?? '', 200)];
        }
    }
    $count = function ($list, callable $ok): array {
        $list = is_array($list) ? $list : [];
        return [count(array_filter($list, function ($x) use ($ok) {
            return is_array($x) && $ok($x);
        })), count($list)];
    };
    $sv = is_array($d['server'] ?? null) ? $d['server'] : [];
    $load = is_array($sv['load'] ?? null) ? (float) ($sv['load'][0] ?? 0) : 0.0;
    return [
        'state' => $st, 'problems' => $problems,
        'host' => $str($d['panel']['host'] ?? '', 80), 'version' => $str($d['panel']['version'] ?? '', 20),
        'cpus' => max(1, (int) ($sv['cpus'] ?? 1)), 'load' => round($load, 2), 'mem' => round((float) ($sv['mem_used_pct'] ?? 0), 1), 'disk' => round((float) ($sv['disk_used_pct'] ?? 0), 1),
        'uptime' => (int) ($sv['uptime'] ?? 0),
        'sites' => $count($d['sites'] ?? [], function ($x) {
            return ($x['state'] ?? '') !== 'bad';
        }),
        'checks' => $count($d['checks'] ?? [], function ($x) {
            return in_array($x['state'] ?? '', ['ok', 'warn'], true);
        }),
        'services' => $count($d['services'] ?? [], function ($x) {
            return !empty($x['active']);
        }),
    ];
}

/** Забирает состояние всех серверов одним запуском curl. Возвращает число опрошенных. */
function nodes_poll(): int
{
    $list = nodes_read();
    $state = array_intersect_key(nodes_state(), $list);
    if (!$list) {
        is_file(NODES_STATE) && @file_put_contents(NODES_STATE, '{}', LOCK_EX);
        return 0;
    }
    $now = time();
    $got = [];
    if ($curl = which(['curl'])) {
        $nobody = function_exists('posix_getpwnam') ? posix_getpwnam('nobody') : false;
        $runuser = $nobody ? which(['runuser']) : null;
        $dir = rtrim(sys_get_temp_dir(), '/') . '/dwr-nodes-' . bin2hex(random_bytes(6));
        if (@mkdir($dir, 0700)) {
            $runuser && @chown($dir, (int) $nobody['uid']);
            $cfg = "parallel\nparallel-immediate\nparallel-max = 10\n";
            $i = 0;
            foreach ($list as $id => $n) {
                $cfg .= ($i++ ? "next\n" : '') . "silent\nurl = " . own_q(rtrim($n['url'], '/') . '/api/v1/status') . "\noutput = " . own_q("$dir/$id.json")
                    . "\nwrite-out = " . own_q("$id\\t%{http_code}\\t%{time_total}\\t%{exitcode}\\n") . "\nmax-time = 12\nconnect-timeout = 6\nuser-agent = \"DewiarPanel-Nodes/1.0\"\n"
                    . "proto = \"=http,https\"\nmax-redirs = 0\nmax-filesize = 1048576\nheader = " . own_q('Authorization: Bearer ' . $n['key']) . "\n" . ($n['insecure'] ? "insecure\n" : '');
            }
            $cmd = $runuser ? [$runuser, '-u', 'nobody', '--', $curl, '-q', '-K', '-'] : [$curl, '-q', '-K', '-'];
            $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', ['PATH' => (string) getenv('PATH'), 'LC_ALL' => 'C']);
            if (is_resource($p)) {
                fwrite($pipes[0], $cfg);
                fclose($pipes[0]);
                $out = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                proc_close($p);
                foreach (explode("\n", $out) as $line) {
                    $f = explode("\t", trim($line));
                    if (count($f) === 4 && isset($list[$f[0]])) {
                        $file = "$dir/{$f[0]}.json";
                        $got[$f[0]] = [(int) $f[1], (int) $f[3], is_file($file) && !is_link($file) ? (string) @file_get_contents($file, false, null, 0, 1048576) : ''];
                    }
                }
            }
            foreach ((array) @scandir($dir) as $f) {
                $f !== '.' && $f !== '..' && @unlink("$dir/$f");
            }
            @rmdir($dir);
        }
    }
    foreach ($list as $id => $n) {
        [$code, $exit, $body] = $got[$id] ?? [0, -1, ''];
        $data = $code === 200 ? json_decode($body, true) : null;
        $err = '';
        if ($exit === -1) {
            $err = 'Опросить не удалось: curl на этом сервере не запустился или слишком старый';
        } elseif ($exit === 60 || $exit === 51) {
            $err = 'Сертификат сервера не прошёл проверку';
        } elseif ($code === 0) {
            $why = [28 => 'Не ответил за 12 секунд', 7 => 'Соединение отклонено', 6 => 'Имя сервера не найдено'];
            $err = $why[$exit] ?? 'Не отвечает';
        } elseif ($code === 401) {
            $err = 'Ключ не подошёл: возможно, его отозвали';
        } elseif ($code === 404) {
            $err = 'По этому адресу нет API: панель старше 0.45.0 или в ней не создан ни один ключ';
        } elseif ($code === 429) {
            $err = 'Сервер просит спрашивать реже';
        } elseif ($code !== 200 || !is_array($data) || !isset($data['state'], $data['panel'])) {
            $err = $code === 200 ? 'Ответ не похож на Dewiar Server Panel' : "Ответ $code вместо состояния";
        }
        $prev = $state[$id] ?? [];
        $state[$id] = $err === ''
            ? ['time' => $now, 'ok' => true, 'error' => '', 'fails' => 0, 'seen' => $now, 'data' => nodes_pick($data)]
            : ['time' => $now, 'ok' => false, 'error' => $err, 'fails' => (int) ($prev['fails'] ?? 0) + 1, 'seen' => (int) ($prev['seen'] ?? 0), 'data' => $prev['data'] ?? null];
    }
    if (!is_dir(dirname(NODES_STATE))) {
        mkdir(dirname(NODES_STATE), 0700, true);
    }
    file_put_contents(NODES_STATE, json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod(NODES_STATE, 0600);
    return count($list);
}

/** Список для страницы. Ключи не отдаются. $fresh — опросить заново, если данным больше 30 секунд. */
function nodes_report(bool $fresh): array
{
    $list = nodes_read();
    $state = nodes_state();
    if ($fresh && $list) {
        $old = 0;
        foreach ($list as $id => $n) {
            $old = max($old, time() - (int) ($state[$id]['time'] ?? 0));
        }
        if ($old > 30) {
            nodes_poll();
            $state = nodes_state();
        }
    }
    $out = [];
    foreach ($list as $id => $n) {
        $s = $state[$id] ?? null;
        $out[] = ['id' => $id, 'name' => $n['name'], 'url' => $n['url'], 'insecure' => (bool) $n['insecure'], 'notify' => (bool) $n['notify'], 'key_tail' => substr((string) $n['key'], -4),
            'checked' => (int) ($s['time'] ?? 0), 'ok' => $s ? (bool) $s['ok'] : null, 'error' => (string) ($s['error'] ?? ''), 'seen' => (int) ($s['seen'] ?? 0), 'data' => $s['data'] ?? null];
    }
    usort($out, function ($a, $b) {
        return strcmp(mb_strtolower($a['name']), mb_strtolower($b['name']));
    });
    return ['nodes' => $out, 'max' => NODES_MAX];
}

/** Сообщение о сервере, который не ответил два раза подряд. О своих бедах живой сервер сообщает сам, их не дублируем. */
function nodes_alerts(int $now): array
{
    $out = [];
    $state = nodes_state();
    foreach (nodes_read() as $id => $n) {
        $s = $state[$id] ?? null;
        if ($n['notify'] && $s && !$s['ok'] && (int) $s['fails'] >= 2 && $now - (int) $s['time'] < 900) {
            $out["node:$id"] = ['Сервер «' . $n['name'] . '» не отвечает: ' . mb_strtolower(mb_substr($s['error'], 0, 1)) . mb_substr($s['error'], 1), 6 * 3600, true];
        }
    }
    return $out;
}

function nodes_put(array $in): void
{
    $list = nodes_read();
    $id = (string) ($in['id'] ?? '');
    $old = $id !== '' ? ($list[$id] ?? null) : null;
    if ($id !== '' && !$old) {
        fail('Сервер не найден: возможно, его уже убрали из списка.');
    }
    if (!$old && count($list) >= NODES_MAX) {
        fail('В списке может быть не больше ' . NODES_MAX . ' серверов.');
    }
    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 40 || preg_match('/[\x00-\x1F\x7F<>]/', $name)) {
        fail('Назовите сервер: до 40 знаков.');
    }
    $url = rtrim(trim((string) ($in['url'] ?? '')), '/');
    $url = preg_replace('~/api/v1(/status|/health|/mcp)?$~', '', $url) ?? $url; // вставили адрес API целиком — берём адрес панели
    $p = parse_url($url);
    if ($url === '' || strlen($url) > 200 || preg_match('/[\s"\\\\\x00-\x1F\x7F]/', $url) || !is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)
        || empty($p['host']) || isset($p['user']) || isset($p['query']) || isset($p['fragment'])) {
        fail('Адрес панели записывается как https://panel.example.com или https://203.0.113.5:8443, без пробелов.');
    }
    foreach ($list as $o) {
        if ($o['id'] !== $id && (mb_strtolower($o['name']) === mb_strtolower($name) || strtolower($o['url']) === strtolower($url))) {
            fail('Сервер с таким названием или адресом уже есть в списке.');
        }
    }
    $key = trim((string) ($in['key'] ?? ''));
    if ($key === '' && $old) {
        $key = (string) $old['key']; // пустое поле — прежний ключ остаётся
    }
    if (!preg_match('/^dwr_[a-f0-9]{48}$/', $key)) {
        fail('Ключ выглядит как dwr_ и 48 знаков после. Его создают на том сервере: «Настройки» → «API».');
    }
    $n = ['id' => $old['id'] ?? bin2hex(random_bytes(4)), 'name' => $name, 'url' => $url, 'key' => $key, 'insecure' => !empty($in['insecure']), 'notify' => !empty($in['notify'])];
    $list[$n['id']] = $n;
    nodes_save($list);
    nodes_poll();
    $s = nodes_state()[$n['id']] ?? null;
    echo $old ? "Сервер «{$name}» сохранён." : "Сервер «{$name}» добавлен.";
    echo $s && $s['ok'] ? " Связь есть.\n" : ' Связи пока нет: ' . mb_strtolower(mb_substr((string) ($s['error'] ?? 'не отвечает'), 0, 1)) . mb_substr((string) ($s['error'] ?? 'не отвечает'), 1) . ".\n";
    exit(0);
}

function nodes_delete(string $id): void
{
    $list = nodes_read();
    if (!isset($list[$id])) {
        fail('Сервер не найден: возможно, его уже убрали из списка.');
    }
    $name = $list[$id]['name'];
    unset($list[$id]);
    nodes_save($list);
    $s = nodes_state();
    unset($s[$id]);
    @file_put_contents(NODES_STATE, json_encode($s, JSON_UNESCAPED_UNICODE), LOCK_EX);
    echo "Сервер «{$name}» убран из списка. Ключ на том сервере остаётся действующим, пока его не отзовут там.\n";
    exit(0);
}

function nodes_dispatch(string $cmd, array $argv): bool
{
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    switch ($cmd) {
        case 'nodes-list':
            echo json_encode(nodes_report(($argv[2] ?? '') === 'fresh'), $json);
            return true;
        case 'nodes-save':
            $in = json_decode((string) stream_get_contents(STDIN), true);
            nodes_put(is_array($in) ? $in : []);
            return true;
        case 'nodes-delete':
            nodes_delete((string) ($argv[2] ?? ''));
            return true;
        case 'nodes-poll':
            echo 'Опрошено серверов: ' . nodes_poll() . ".\n";
            return true;
    }
    return false;
}
