<?php
/**
 * Свои проверки: адрес HTTP или порт, ожидаемый ответ и зависимости между проверками.
 *
 * Зачем. «Доступность» спрашивает только главные страницы сайтов. Службы без сайта (n8n, Qdrant, Neo4j, своя модель,
 * очередь, база) ей не видны, и «код 200» ещё не значит, что служба отдаёт то, что нужно. Своя проверка задаёт адрес,
 * ожидаемый код и текст в ответе. Зависимости связывают проверки в цепочку: если не отвечает база, проверки того,
 * что стоит на ней, не шумят, а показывают «ждёт», и оповещение приходит одно, о первопричине.
 *
 * Безопасность. Создаёт и меняет проверки только администратор. Тело ответа никуда не сохраняется и не показывается:
 * из него берётся один признак, найден ли ожидаемый текст. Запросы идут через curl от пользователя nobody, только
 * по http и https, без переходов по перенаправлениям. Заголовок с ключом лежит в файле, доступном только root,
 * и в панель обратно не отдаётся.
 */

const OWN_FILE    = '/etc/dewiar-panel/checks.json';
const OWN_HISTORY = '/var/lib/dewiar-checks/own.json';
const OWN_MAX     = 30;
const OWN_KEEP    = 288; // сутки при проверке раз в 5 минут

function own_read(): array
{
    $l = json_decode((string) @file_get_contents(OWN_FILE), true);
    $out = [];
    foreach (is_array($l) ? $l : [] as $c) {
        if (is_array($c) && preg_match('/^[a-f0-9]{8}$/', (string) ($c['id'] ?? ''))) {
            $out[$c['id']] = $c + ['name' => '', 'kind' => 'http', 'url' => '', 'host' => '', 'port' => 0, 'method' => 'GET', 'body' => '', 'codes' => '200-299',
                'text' => '', 'header' => '', 'insecure' => false, 'timeout' => 10, 'after' => [], 'notify' => true, 'on' => true];
        }
    }
    return $out;
}

function own_save(array $list): void
{
    if (!is_dir(dirname(OWN_FILE))) {
        mkdir(dirname(OWN_FILE), 0700, true);
    }
    $tmp = OWN_FILE . '.new';
    file_put_contents($tmp, json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    chmod($tmp, 0600);
    rename($tmp, OWN_FILE);
}

function own_history(): array
{
    $h = json_decode((string) @file_get_contents(OWN_HISTORY), true);
    return is_array($h) ? $h : [];
}

/** «200», «200-299», «200,204,301-302» → список пар [от, до]; пустая строка — любой успешный ответ. */
function own_codes(string $s): ?array
{
    $s = str_replace([' ', '–', '—'], ['', '-', '-'], trim($s));
    if ($s === '') {
        return [[200, 299]];
    }
    $out = [];
    foreach (explode(',', $s) as $p) {
        if (!preg_match('/^([1-5]\d\d)(?:-([1-5]\d\d))?$/', $p, $m)) {
            return null;
        }
        $a = (int) $m[1];
        $b = isset($m[2]) ? (int) $m[2] : $a;
        if ($b < $a) {
            return null;
        }
        $out[] = [$a, $b];
    }
    return $out;
}

function own_codes_text(array $pairs): string
{
    return implode(',', array_map(function ($p) {
        return $p[0] === $p[1] ? (string) $p[0] : $p[0] . '-' . $p[1];
    }, $pairs));
}

/** Есть ли путь по зависимостям от $from до $to: так ловим замкнутый круг. */
function own_reaches(array $list, string $from, string $to, array $seen = []): bool
{
    if ($from === $to) {
        return true;
    }
    if (isset($seen[$from]) || !isset($list[$from])) {
        return false;
    }
    $seen[$from] = true;
    foreach ($list[$from]['after'] as $p) {
        if (own_reaches($list, (string) $p, $to, $seen)) {
            return true;
        }
    }
    return false;
}

/** Проверяет присланную форму и возвращает готовую запись; при ошибке объясняет её и останавливается. */
function own_clean(array $in, array $list, ?array $old): array
{
    $s = function (string $k) use ($in): string {
        return trim((string) ($in[$k] ?? ''));
    };
    $c = ['id' => $old['id'] ?? bin2hex(random_bytes(4))];
    $c['name'] = $s('name');
    if ($c['name'] === '' || mb_strlen($c['name']) > 60 || preg_match('/[\x00-\x1F\x7F<>]/', $c['name'])) {
        fail('Назовите проверку: до 60 знаков, без служебных символов.');
    }
    foreach ($list as $o) {
        if ($o['id'] !== $c['id'] && mb_strtolower($o['name']) === mb_strtolower($c['name'])) {
            fail('Проверка с таким названием уже есть.');
        }
    }
    $c['kind'] = $s('kind') === 'tcp' ? 'tcp' : 'http';
    $c += ['url' => '', 'host' => '', 'port' => 0, 'method' => 'GET', 'body' => '', 'codes' => '200-299', 'text' => '', 'header' => '', 'insecure' => false];
    if ($c['kind'] === 'http') {
        $u = $s('url');
        $p = parse_url($u);
        if ($u === '' || strlen($u) > 300 || preg_match('/[\s"\\\\\x00-\x1F\x7F]/', $u) || !is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || empty($p['host'])) {
            fail('Адрес должен начинаться с http:// или https:// и быть без пробелов, например http://127.0.0.1:6333/readyz');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            fail('Логин и пароль в адресе не поддерживаются: передайте ключ в поле «Заголовок».');
        }
        $c['url'] = $u;
        $c['method'] = strtoupper($s('method')) === 'POST' ? 'POST' : 'GET';
        $c['body'] = $c['method'] === 'POST' ? (string) ($in['body'] ?? '') : '';
        if (strlen($c['body']) > 4000 || preg_match('/[\x00]/', $c['body'])) {
            fail('Тело запроса слишком длинное: до 4000 знаков.');
        }
        $codes = own_codes($s('codes'));
        if ($codes === null) {
            fail('Ожидаемый код записывается так: 200, или 200-299, или 200,204.');
        }
        $c['codes'] = own_codes_text($codes);
        $c['text'] = $s('text');
        if (mb_strlen($c['text']) > 200 || preg_match('/[\x00-\x1F\x7F]/', $c['text'])) {
            fail('Ожидаемый текст: до 200 знаков, одной строкой.');
        }
        $h = $s('header');
        if ($h !== '') {
            if (!preg_match('/^[A-Za-z0-9-]{1,40}:\s*[\x20-\x7E]{1,500}$/', $h)) {
                fail('Заголовок записывается как «Имя: значение», латиницей, например api-key: abc123');
            }
            $c['header'] = $h;
        } elseif ($old && empty($in['header_drop'])) {
            $c['header'] = (string) ($old['header'] ?? ''); // пустое поле — прежний заголовок остаётся
        }
        $c['insecure'] = !empty($in['insecure']);
    } else {
        $c['host'] = strtolower($s('host'));
        $c['port'] = (int) $s('port');
        if (!preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $c['host'])) {
            fail('Узел — это адрес или имя без пробелов, например 127.0.0.1');
        }
        if ($c['port'] < 1 || $c['port'] > 65535) {
            fail('Порт — число от 1 до 65535.');
        }
    }
    $c['timeout'] = max(1, min(30, (int) ($in['timeout'] ?? 10) ?: 10));
    $c['after'] = [];
    foreach ((array) ($in['after'] ?? []) as $p) {
        $p = (string) $p;
        if ($p === $c['id'] || !isset($list[$p]) || in_array($p, $c['after'], true)) {
            continue;
        }
        if (own_reaches($list, $p, $c['id'])) {
            fail('Получается замкнутый круг: «' . $list[$p]['name'] . '» сама зависит от этой проверки.');
        }
        $c['after'][] = $p;
    }
    $c['notify'] = !empty($in['notify']);
    $c['on'] = !empty($in['on']);
    return $c;
}

/** Порядок «сначала то, от чего зависят»: [id => глубина]. Зависимость от выключенной или удалённой проверки не учитывается. */
function own_order(array $list): array
{
    $depth = [];
    $walk = function (string $id, array $path) use (&$walk, &$depth, $list): int {
        if (isset($depth[$id])) {
            return $depth[$id];
        }
        $d = 0;
        foreach ($list[$id]['after'] as $p) {
            if (isset($list[$p]) && !isset($path[$p])) {
                $d = max($d, $walk($p, $path + [$id => true]) + 1);
            }
        }
        return $depth[$id] = $d;
    };
    foreach (array_keys($list) as $id) {
        $walk((string) $id, []);
    }
    // Дерево для показа: каждая проверка сразу после первой из тех, от кого зависит
    $out = [];
    $put = function (string $id) use (&$put, &$out, $list, $depth): void {
        if (isset($out[$id])) {
            return;
        }
        $out[$id] = $depth[$id];
        $kids = array_filter(array_keys($list), function ($k) use ($list, $id) {
            return ($list[$k]['after'][0] ?? null) === $id;
        });
        usort($kids, function ($a, $b) use ($list) {
            return strcmp(mb_strtolower($list[$a]['name']), mb_strtolower($list[$b]['name']));
        });
        foreach ($kids as $k) {
            $put((string) $k);
        }
    };
    $roots = array_keys(array_filter($list, function ($c) use ($list) {
        return !isset($list[$c['after'][0] ?? '']);
    }));
    usort($roots, function ($a, $b) use ($list) {
        return strcmp(mb_strtolower($list[$a]['name']), mb_strtolower($list[$b]['name']));
    });
    foreach ($roots as $r) {
        $put((string) $r);
    }
    foreach (array_keys($list) as $id) { // на случай повреждённого файла: ничего не теряем
        $put((string) $id);
    }
    return $out;
}

function own_q(string $v): string
{
    return '"' . str_replace(['\\', '"', "\n", "\r", "\t"], ['\\\\', '\\"', '\\n', '\\r', '\\t'], $v) . '"';
}

/** Запросы HTTP одним запуском curl, параллельно. Возвращает [id => [код, мс, код выхода curl, найден ли текст]]. */
function own_probe_http(array $list): array
{
    if (!$list || !($curl = which(['curl']))) {
        return [];
    }
    $nobody = function_exists('posix_getpwnam') ? posix_getpwnam('nobody') : false;
    $runuser = $nobody ? which(['runuser']) : null;
    $dir = rtrim(sys_get_temp_dir(), '/') . '/dwr-own-' . bin2hex(random_bytes(6));
    if (!@mkdir($dir, 0700)) {
        return [];
    }
    if ($runuser) {
        @chown($dir, (int) $nobody['uid']);
    }
    $cfg = "parallel\nparallel-immediate\nparallel-max = 8\n"; // immediate: запросы к одному узлу не ждут друг друга
    $n = 0;
    foreach ($list as $id => $c) {
        $t = (int) $c['timeout'];
        $cfg .= ($n++ ? "next\n" : '') . "silent\nurl = " . own_q($c['url']) . "\noutput = " . own_q($c['text'] !== '' ? "$dir/$id.body" : '/dev/null')
            . "\nwrite-out = " . own_q("$id\\t%{http_code}\\t%{time_total}\\t%{exitcode}\\n") . "\nmax-time = $t\nconnect-timeout = " . min($t, 6)
            . "\nuser-agent = \"DewiarPanel-Check/1.0\"\nproto = \"=http,https\"\nmax-redirs = 0\nmax-filesize = 2097152\nlimit-rate = \"512k\"\n";
        if ($c['insecure']) {
            $cfg .= "insecure\n";
        }
        if ($c['header'] !== '') {
            $cfg .= 'header = ' . own_q($c['header']) . "\n";
        }
        if ($c['method'] === 'POST') {
            $cfg .= "request = \"POST\"\ndata-binary = " . own_q($c['body']) . "\n";
            if (stripos($c['header'], 'content-type:') !== 0) {
                $cfg .= "header = \"Content-Type: application/json\"\n";
            }
        }
    }
    // Настройки с ключами идут в curl через стандартный ввод: в списке процессов их не видно
    $cmd = $runuser ? [$runuser, '-u', 'nobody', '--', $curl, '-q', '-K', '-'] : [$curl, '-q', '-K', '-'];
    // Окружение чистое: проверки местных служб не должны уходить через прокси из переменных окружения
    $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', ['PATH' => (string) getenv('PATH'), 'LC_ALL' => 'C']);
    $out = '';
    if (is_resource($p)) {
        fwrite($pipes[0], $cfg);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);
    }
    $res = [];
    foreach (explode("\n", $out) as $line) {
        $f = explode("\t", trim($line));
        if (count($f) === 4 && isset($list[$f[0]])) {
            $found = null;
            if ($list[$f[0]]['text'] !== '') {
                $file = "$dir/{$f[0]}.body";
                $body = is_file($file) && !is_link($file) ? (string) @file_get_contents($file, false, null, 0, 524288) : '';
                $found = $body !== '' && mb_stripos($body, $list[$f[0]]['text']) !== false;
            }
            $res[$f[0]] = [(int) $f[1], (int) round((float) str_replace(',', '.', $f[2]) * 1000), (int) $f[3], $found];
        }
    }
    foreach ((array) @scandir($dir) as $f) {
        if ($f !== '.' && $f !== '..') {
            @unlink("$dir/$f");
        }
    }
    @rmdir($dir);
    return $res;
}

/** Порты проверяются все сразу, без ожидания друг друга. Возвращает [id => [открыт ли, мс, не дождались ли]]. */
function own_probe_tcp(array $list): array
{
    $res = [];
    $wait = [];
    $t0 = microtime(true);
    foreach ($list as $id => $c) {
        $s = @stream_socket_client('tcp://' . $c['host'] . ':' . $c['port'], $en, $es, (float) $c['timeout'], STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if (!$s) {
            $res[$id] = [false, (int) round((microtime(true) - $t0) * 1000), false];
            continue;
        }
        stream_set_blocking($s, false);
        $wait[$id] = $s;
    }
    while ($wait) {
        $now = microtime(true);
        foreach ($wait as $id => $s) {
            if ($now - $t0 >= $list[$id]['timeout']) {
                $res[$id] = [false, (int) round(($now - $t0) * 1000), true];
                fclose($s);
                unset($wait[$id]);
            }
        }
        if (!$wait) {
            break;
        }
        $r = null;
        $w = array_values($wait);
        $e = array_values($wait);
        if (@stream_select($r, $w, $e, 0, 200000) > 0) {
            foreach ($wait as $id => $s) {
                if (in_array($s, $w, true) || in_array($s, $e, true)) {
                    $res[$id] = [@stream_socket_get_name($s, true) !== false, (int) round((microtime(true) - $t0) * 1000), false];
                    fclose($s);
                    unset($wait[$id]);
                }
            }
        }
    }
    return $res;
}

/** Оценка одного ответа HTTP: [состояние, пояснение]. */
function own_judge_http(array $c, ?array $r): array
{
    if ($r === null) {
        return ['bad', 'Проверить не удалось: curl на сервере не запустился или слишком старый'];
    }
    [$code, $ms, $exit, $found] = $r;
    if ($exit === 60 || $exit === 51) {
        return ['bad', 'Проблема с сертификатом'];
    }
    if ($exit === 63) {
        return ['bad', 'Ответ больше 2 МБ: такой большой ответ не проверяется'];
    }
    if ($code === 0) {
        $why = [28 => 'Не ответил за ' . $c['timeout'] . ' с', 7 => 'Соединение отклонено (служба не запущена или слушает другой порт)', 6 => 'Имя узла не найдено'];
        return ['bad', $why[$exit] ?? 'Не отвечает'];
    }
    $fits = false;
    foreach (own_codes($c['codes']) ?? [[200, 299]] as $p) {
        $fits = $fits || ($code >= $p[0] && $code <= $p[1]);
    }
    if (!$fits) {
        return ['bad', "Ответ $code, ожидался " . str_replace('-', '–', $c['codes'])];
    }
    if ($found === false) {
        return ['bad', 'В ответе нет текста «' . $c['text'] . '»'];
    }
    if ($ms > 5000) {
        return ['warn', 'Отвечает медленно'];
    }
    return ['ok', $c['text'] !== '' ? "Ответ $code, текст найден" : "Ответ $code"];
}

/** Выполняет все включённые проверки и дописывает историю. Строка истории: [время, состояние, мс, код, пояснение]. */
function own_run(): int
{
    $list = array_filter(own_read(), function ($c) {
        return $c['on'];
    });
    $h = own_history();
    $all = own_read();
    foreach (array_keys($h) as $id) {
        if (!isset($all[$id])) {
            unset($h[$id]);
        }
    }
    if (!$list) {
        if ($h || is_file(OWN_HISTORY)) {
            @file_put_contents(OWN_HISTORY, json_encode($h, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
        return 0;
    }
    $http = own_probe_http(array_filter($list, function ($c) {
        return $c['kind'] === 'http';
    }));
    $tcp = own_probe_tcp(array_filter($list, function ($c) {
        return $c['kind'] === 'tcp';
    }));
    $now = time();
    $state = [];
    $order = own_order($list);
    asort($order); // сначала те, от кого зависят
    foreach (array_keys($order) as $id) {
        $c = $list[$id];
        $blocked = '';
        foreach ($c['after'] as $p) {
            if (isset($state[$p]) && in_array($state[$p][0], ['bad', 'wait'], true)) {
                $blocked = $state[$p][0] === 'wait' ? $state[$p][3] : $list[$p]['name']; // называем первопричину, а не промежуточное звено
                break;
            }
        }
        if ($c['kind'] === 'http') {
            [$st, $why] = own_judge_http($c, $http[$id] ?? null);
            $ms = $http[$id][1] ?? 0;
            $code = $http[$id][0] ?? 0;
        } else {
            $r = $tcp[$id] ?? [false, 0, false];
            [$st, $why] = $r[0] ? [$r[1] > 5000 ? 'warn' : 'ok', $r[1] > 5000 ? 'Отвечает медленно' : 'Порт открыт'] : ['bad', $r[2] ? 'Не ответил за ' . $c['timeout'] . ' с' : 'Порт закрыт (служба не запущена или слушает другой порт)'];
            $ms = $r[1];
            $code = $r[0] ? 1 : 0;
        }
        if ($blocked !== '') {
            $state[$id] = ['wait', 'Ждёт: «' . $blocked . '»', $ms, $blocked];
            $code = 0;
        } else {
            $state[$id] = [$st, $why, $ms, ''];
        }
        $h[$id][] = [$now, $state[$id][0], $ms, $code, $state[$id][1]];
        $h[$id] = array_slice($h[$id], -OWN_KEEP);
    }
    if (!is_dir(dirname(OWN_HISTORY))) {
        mkdir(dirname(OWN_HISTORY), 0700, true);
    }
    file_put_contents(OWN_HISTORY, json_encode($h, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod(OWN_HISTORY, 0600);
    return count($list);
}

function own_target(array $c): string
{
    return $c['kind'] === 'tcp' ? 'порт ' . $c['host'] . ':' . $c['port'] : $c['method'] . ' ' . $c['url'];
}

/** Список для страницы, в порядке цепочек. Заголовок с ключом не отдаётся: только его имя. */
function own_report(): array
{
    $list = own_read();
    $h = own_history();
    $out = [];
    foreach (own_order($list) as $id => $depth) {
        $c = $list[$id];
        $rows = $h[$id] ?? [];
        $last = $rows ? end($rows) : null;
        $up = 0;
        $n = 0;
        $sum = 0;
        $k = 0;
        foreach ($rows as $r) {
            if ($r[1] === 'wait') {
                continue; // пока ждала, сама не проверялась: в долю рабочего времени не входит
            }
            $n++;
            $up += $r[1] !== 'bad' ? 1 : 0;
            if ($r[1] !== 'bad') {
                $sum += $r[2];
                $k++;
            }
        }
        $x = ['id' => $id, 'depth' => min(4, $depth), 'name' => $c['name'], 'kind' => $c['kind'], 'target' => own_target($c), 'url' => $c['url'], 'host' => $c['host'], 'port' => $c['port'],
            'method' => $c['method'], 'body' => $c['body'], 'codes' => $c['codes'], 'text' => $c['text'], 'header_name' => $c['header'] !== '' ? trim(explode(':', $c['header'])[0]) : '',
            'insecure' => (bool) $c['insecure'], 'timeout' => (int) $c['timeout'], 'notify' => (bool) $c['notify'], 'on' => (bool) $c['on'],
            'after' => array_values(array_filter($c['after'], function ($p) use ($list) {
                return isset($list[$p]);
            }))];
        $x['after_names'] = array_map(function ($p) use ($list) {
            return $list[$p]['name'];
        }, $x['after']);
        if (!$c['on']) {
            $x += ['state' => 'off', 'state_text' => 'Выключена'];
        } elseif (!$last) {
            $x += ['state' => 'new', 'state_text' => 'Ещё не проверялась'];
        } else {
            $x += ['state' => $last[1], 'state_text' => $last[4], 'ms' => $last[2], 'time' => $last[0]];
        }
        $x += ['ms' => 0, 'time' => 0, 'uptime' => $n ? round(100 * $up / $n, 1) : null, 'avg' => $k ? (int) round($sum / $k) : 0,
            'spark' => array_map(function ($r) {
                return [$r[2], in_array($r[1], ['bad', 'wait'], true) ? 0 : 1];
            }, array_slice($rows, -48))];
        $out[] = $x;
    }
    return ['checks' => $out, 'max' => OWN_MAX];
}

/**
 * Что сообщить в Telegram: [ключ => [текст, через сколько напомнить, сообщать ли о восстановлении]].
 * Проверка считается упавшей после двух неудач подряд. Те, что «ждут», своих сообщений не дают: о них сказано в сообщении о первопричине.
 */
function own_alerts(int $now): array
{
    $list = own_read();
    $h = own_history();
    $out = [];
    foreach ($list as $id => $c) {
        $rows = $h[$id] ?? [];
        $n = count($rows);
        if (!$c['on'] || !$c['notify'] || $n < 2 || $now - $rows[$n - 1][0] > 900 || $rows[$n - 1][1] !== 'bad' || $rows[$n - 2][1] !== 'bad') {
            continue;
        }
        $waiting = [];
        foreach ($list as $o) {
            $r = $h[$o['id']] ?? [];
            $l = $r ? end($r) : null;
            if ($o['on'] && $l && $l[1] === 'wait' && $l[4] === 'Ждёт: «' . $c['name'] . '»') {
                $waiting[] = '«' . $o['name'] . '»';
            }
        }
        $out["own:$id"] = ['Проверка «' . $c['name'] . '» не проходит: ' . mb_strtolower(mb_substr($rows[$n - 1][4], 0, 1)) . mb_substr($rows[$n - 1][4], 1)
            . ($waiting ? '. Из-за этого ждут: ' . implode(', ', $waiting) : ''), 6 * 3600, true];
    }
    return $out;
}

function own_put(array $in): void
{
    $list = own_read();
    $id = (string) ($in['id'] ?? '');
    $old = $id !== '' ? ($list[$id] ?? null) : null;
    if ($id !== '' && !$old) {
        fail('Проверка не найдена: возможно, её уже удалили.');
    }
    if (!$old && count($list) >= OWN_MAX) {
        fail('Проверок может быть не больше ' . OWN_MAX . '.');
    }
    $c = own_clean($in, $list, $old);
    $list[$c['id']] = $c;
    own_save($list);
    own_run(); // сразу показываем результат, не дожидаясь очередного круга
    $rows = own_history()[$c['id']] ?? [];
    $last = $rows ? end($rows) : null;
    echo $old ? 'Проверка «' . $c['name'] . '» сохранена.' : 'Проверка «' . $c['name'] . '» добавлена.';
    echo $last && $c['on'] ? ' Сейчас: ' . mb_strtolower(mb_substr($last[4], 0, 1)) . mb_substr($last[4], 1) . ".\n" : "\n";
    exit(0);
}

function own_delete(string $id): void
{
    $list = own_read();
    if (!isset($list[$id])) {
        fail('Проверка не найдена: возможно, её уже удалили.');
    }
    $name = $list[$id]['name'];
    unset($list[$id]);
    foreach ($list as $k => $c) { // у зависевших от неё эта зависимость снимается
        $list[$k]['after'] = array_values(array_diff($c['after'], [$id]));
    }
    own_save($list);
    $h = own_history();
    unset($h[$id]);
    @file_put_contents(OWN_HISTORY, json_encode($h, JSON_UNESCAPED_UNICODE), LOCK_EX);
    echo "Проверка «{$name}» удалена.\n";
    exit(0);
}

function checks_dispatch(string $cmd, array $argv): bool
{
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    switch ($cmd) {
        case 'own-list':
            echo json_encode(own_report(), $json);
            return true;
        case 'own-save':
            $in = json_decode((string) stream_get_contents(STDIN), true);
            own_put(is_array($in) ? $in : []);
            return true;
        case 'own-delete':
            own_delete((string) ($argv[2] ?? ''));
            return true;
        case 'own-run':
            $n = own_run();
            echo $n ? "Свои проверки выполнены: $n.\n" : "Включённых своих проверок нет.\n";
            return true;
    }
    return false;
}
