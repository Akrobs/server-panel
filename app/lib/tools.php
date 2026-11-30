<?php
declare(strict_types=1);

/**
 * Раздел «Инструменты»: сетевые проверки, ради которых обычно открывают сторонние сайты.
 *
 * Все проверки выполняет сама панель от своего пользователя без прав root: dig, curl, traceroute.
 * Помощник с правами root здесь не участвует. Единственное обращение наружу «от имени панели» —
 * проверка портов из интернета: её делает центр на dewiar.pro и только по адресу самого сервера.
 * Адреса и имена из запроса никогда не попадают в командную строку без проверки (tool_target).
 */

/** Инструменты раздела: id => [название, значок, цвет значка, одна строка о том, что он делает]. */
const TOOLS = [
    'ip' => ['IP и домен', 'radar', 'teal', 'Чей адрес, страна, провайдер, обратная запись и чёрные списки почты'],
    'speed' => ['Скорость канала', 'bolt', 'amber', 'Скачивание, отдача и задержка с самого сервера'],
    'outside' => ['Вид снаружи', 'globe', 'blue', 'Какие порты сервера на самом деле открыты из интернета'],
    'trace' => ['Путь до адреса', 'route', 'violet', 'Через какие сети идёт соединение и где оно тормозит'],
    'http' => ['Проверка сайта', 'pulse', 'rose', 'Переадресации, время ответа по шагам, сертификат и заголовки защиты'],
    'mail' => ['Почта домена', 'mail', 'sky', 'SPF, DKIM, DMARC и обратная запись: почему письма попадают в спам'],
    'dns' => ['DNS по миру', 'layers', 'green', 'Что отвечают разные серверы имён после смены записи'],
    'gen' => ['Генераторы', 'key', 'orange', 'Пароли, ключи и строки расписания'],
];

/** Публичные серверы имён для сравнения ответов. */
const TOOL_RESOLVERS = [
    '8.8.8.8' => ['Google', 'США'], '1.1.1.1' => ['Cloudflare', 'мир'], '9.9.9.9' => ['Quad9', 'Швейцария'], '208.67.222.222' => ['OpenDNS', 'США'],
    '77.88.8.8' => ['Яндекс', 'Россия'], '94.140.14.14' => ['AdGuard', 'Кипр'], '185.222.222.222' => ['DNS.SB', 'Германия'], '4.2.2.2' => ['Level3', 'США'],
];

/** Чёрные списки почтовых адресов (DNSBL). Спрашиваются обычным DNS-запросом. */
const TOOL_BLACKLISTS = ['zen.spamhaus.org' => 'Spamhaus', 'bl.spamcop.net' => 'SpamCop', 'b.barracudacentral.org' => 'Barracuda', 'psbl.surriel.com' => 'PSBL', 'dnsbl-1.uceprotect.net' => 'UCEPROTECT'];

/**
 * Точки для замера скорости по умолчанию: [название, адрес для скачивания, адрес для отдачи или null, сколько потоков качать сразу].
 * Файл качается несколькими потоками: так точнее на быстрых каналах, и размер одного запроса остаётся в пределах,
 * которые точка разрешает (Cloudflare отказывает в запросах от 100 МБ). Список можно заменить в самом инструменте.
 */
const TOOL_SPEED_POINTS = [
    ['Cloudflare, ближайший узел', 'https://speed.cloudflare.com/__down?bytes=50000000', 'https://speed.cloudflare.com/__up', 4],
    ['OVH, Франция', 'https://proof.ovh.net/files/100Mb.dat', null, 2],
];

/** Порты для проверки снаружи: порт => [что это, 'web' | 'admin' | 'danger']. */
const TOOL_PORTS = [
    80 => ['HTTP, сайты', 'web'], 443 => ['HTTPS, сайты', 'web'], 22 => ['SSH', 'admin'], 21 => ['FTP', 'admin'], 25 => ['Почта, SMTP', 'web'], 587 => ['Почта, отправка', 'web'],
    3306 => ['MySQL и MariaDB', 'danger'], 5432 => ['PostgreSQL', 'danger'], 6379 => ['Redis', 'danger'], 27017 => ['MongoDB', 'danger'], 11211 => ['Memcached', 'danger'],
    9200 => ['Elasticsearch', 'danger'], 2375 => ['Docker без защиты', 'danger'], 8080 => ['Запасной HTTP', 'admin'], 3389 => ['Удалённый рабочий стол', 'danger'],
];

/* ---------- Общие части ---------- */

/** Ошибка, которую можно показать человеку как есть. */
final class ToolError extends RuntimeException
{
}

/** Путь к программе или null, если её нет на сервере. */
function tool_bin(string $name): ?string
{
    foreach (array_merge(explode(':', (string) getenv('PATH')), ['/usr/bin', '/bin', '/usr/sbin', '/sbin']) as $dir) {
        if ($dir !== '' && is_executable("$dir/$name")) {
            return "$dir/$name";
        }
    }
    return null;
}

/**
 * Запускает несколько команд одновременно и ждёт все, но не дольше $timeout секунд.
 * $cmds: ключ => массив аргументов (без оболочки, значит без подстановок). Возвращает ключ => вывод.
 */
function tool_exec_many(array $cmds, float $timeout = 6.0, ?string $stdinFile = null): array
{
    $procs = $out = [];
    foreach ($cmds as $k => $cmd) {
        $out[$k] = '';
        $p = @proc_open($cmd, [0 => ['file', $stdinFile ?? '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($p)) {
            stream_set_blocking($pipes[1], false);
            $procs[$k] = [$p, $pipes[1]];
        }
    }
    $until = microtime(true) + $timeout;
    while ($procs) {
        foreach ($procs as $k => [$p, $pipe]) {
            $out[$k] .= (string) stream_get_contents($pipe);
            $st = proc_get_status($p);
            if (!$st['running'] || microtime(true) > $until) {
                $out[$k] .= (string) stream_get_contents($pipe);
                fclose($pipe);
                $st['running'] ? proc_terminate($p, 9) : null;
                proc_close($p);
                unset($procs[$k]);
            }
        }
        $procs ? usleep(20000) : null;
    }
    return $out;
}

/** Разбирает то, что ввёл человек: домен или IP. Возвращает ['host' => ..., 'ip' => bool] или бросает ошибку. */
function tool_target(string $s): array
{
    $s = strtolower(trim($s));
    $s = (string) preg_replace('~^[a-z]+://~', '', $s);
    $s = rtrim(explode('/', $s)[0], '.');
    if (filter_var(trim($s, '[]'), FILTER_VALIDATE_IP)) {
        return ['host' => trim($s, '[]'), 'ip' => true];
    }
    $s = (string) preg_replace('~:\d+$~', '', $s);
    $idn = function_exists('idn_to_ascii') ? idn_to_ascii($s) : $s; // кириллические домены
    if (is_string($idn) && preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/', $idn)) {
        return ['host' => $idn, 'ip' => false];
    }
    throw new ToolError('Введите домен (example.com) или IP-адрес.');
}

/** Адрес из интернета, а не из локальной сети и не служебный. */
function tool_public(string $ip): bool
{
    return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

/** Несколько DNS-запросов одновременно. $q: ключ => [имя, тип, сервер или '']. Возвращает ключ => строки ответа. */
function tool_dig(array $q, float $timeout = 5.0): array
{
    $dig = tool_bin('dig');
    if ($dig === null) {
        throw new ToolError('На сервере нет программы dig. Установите её: «Сервер» → «Компоненты» → dig.');
    }
    $cmds = [];
    foreach ($q as $k => [$name, $type, $server]) {
        $cmds[$k] = array_merge([$dig, '+short', '+time=2', '+tries=1'], $server !== '' ? ['@' . $server] : [], $type === 'PTR' ? ['-x', $name] : [$name, $type]);
    }
    $res = [];
    foreach (tool_exec_many($cmds, $timeout) as $k => $text) {
        $res[$k] = array_values(array_filter(array_map('trim', explode("\n", $text)), function ($l) {
            return $l !== '' && $l[0] !== ';';
        }));
    }
    return $res;
}

/** Имя для запроса «чей это адрес» в базе Team Cymru и для чёрных списков: адрес задом наперёд. */
function tool_reverse(string $ip): ?string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return implode('.', array_reverse(explode('.', $ip)));
    }
    $bin = @inet_pton($ip);
    return $bin !== false && strlen($bin) === 16 ? implode('.', str_split(strrev(bin2hex($bin)))) : null;
}

/** Запросы о владельце адресов: возвращает ip => ['asn', 'prefix', 'cc', 'registry', 'allocated', 'name']. */
function tool_whois_many(array $ips): array
{
    $q = [];
    foreach (array_unique($ips) as $ip) {
        $rev = tool_public($ip) ? tool_reverse($ip) : null;
        if ($rev !== null) {
            $q[$ip] = [$rev . (strpos($ip, ':') === false ? '.origin.asn.cymru.com' : '.origin6.asn.cymru.com'), 'TXT', ''];
        }
    }
    $out = [];
    $names = [];
    foreach ($q ? tool_dig($q) : [] as $ip => $lines) {
        $f = array_map('trim', explode('|', trim($lines[0] ?? '', '"')));
        if (count($f) >= 3 && preg_match('/^\d+/', $f[0])) {
            $asn = explode(' ', $f[0])[0];
            $out[$ip] = ['asn' => $asn, 'prefix' => $f[1], 'cc' => strtoupper($f[2]), 'registry' => $f[3] ?? '', 'allocated' => $f[4] ?? '', 'name' => ''];
            $names[$asn] = ["AS$asn.asn.cymru.com", 'TXT', ''];
        }
    }
    foreach ($names ? tool_dig($names) : [] as $asn => $lines) {
        $f = array_map('trim', explode('|', trim($lines[0] ?? '', '"')));
        foreach ($out as $ip => $row) {
            if ($row['asn'] === (string) $asn) {
                $out[$ip]['name'] = (string) preg_replace('/,\s*[A-Z]{2}$/', '', (string) end($f));
            }
        }
    }
    return $out;
}

/** Состояние адреса в чёрных списках: [название => 'clean' | 'listed' | 'unknown']. Только IPv4: списки ведутся по ним. */
function tool_blacklists(string $ip): array
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !tool_public($ip)) {
        return [];
    }
    $q = [];
    foreach (TOOL_BLACKLISTS as $zone => $name) {
        $q[$name] = [tool_reverse($ip) . '.' . $zone, 'A', ''];
    }
    $out = [];
    foreach (tool_dig($q, 4.0) as $name => $lines) {
        $a = $lines[0] ?? '';
        // 127.255.255.x — служебный ответ «спрашивать через этот DNS нельзя», а не признак блокировки
        $out[$name] = $a === '' ? 'clean' : (strpos($a, '127.255.255.') === 0 || strpos($a, '127.') !== 0 ? 'unknown' : 'listed');
    }
    return $out;
}

/* ---------- 1. IP и домен ---------- */

function tool_ip(string $input): array
{
    $t = tool_target($input);
    $a = $aaaa = $r = [];
    if (!$t['ip']) {
        $r = tool_dig(['a' => [$t['host'], 'A', ''], 'aaaa' => [$t['host'], 'AAAA', ''], 'ns' => [$t['host'], 'NS', '']]);
        $a = array_values(array_filter($r['a'], function ($x) {
            return (bool) filter_var($x, FILTER_VALIDATE_IP);
        }));
        $aaaa = array_values(array_filter($r['aaaa'], function ($x) {
            return (bool) filter_var($x, FILTER_VALIDATE_IP);
        }));
        if (!$a && !$aaaa) {
            throw new ToolError('Домен ' . $t['host'] . ' не найден в DNS: у него нет записей A и AAAA.');
        }
    }
    $ip = $t['ip'] ? $t['host'] : ($a[0] ?? $aaaa[0]);
    $ptr = tool_dig(['ptr' => [$ip, 'PTR', '']])['ptr'];
    $who = tool_whois_many([$ip])[$ip] ?? null;
    return ['query' => $t['host'], 'is_ip' => $t['ip'], 'ip' => $ip, 'a' => $a, 'aaaa' => $aaaa, 'ns' => array_map(function ($x) {
        return rtrim($x, '.');
    }, $r['ns'] ?? []), 'ptr' => rtrim($ptr[0] ?? '', '.'), 'public' => tool_public($ip), 'who' => $who, 'bl' => tool_blacklists($ip)];
}

/* ---------- 2. DNS по миру ---------- */

function tool_dns(string $input, string $type): array
{
    $t = tool_target($input);
    $type = in_array($type, ['A', 'AAAA', 'MX', 'TXT', 'NS', 'CNAME'], true) ? $type : 'A';
    if ($t['ip']) {
        throw new ToolError('Здесь нужен домен, а не IP-адрес.');
    }
    $q = ['local' => [$t['host'], $type, '']];
    foreach (TOOL_RESOLVERS as $ip => $_) {
        $q[$ip] = [$t['host'], $type, $ip];
    }
    $rows = [];
    $seen = [];
    foreach (tool_dig($q, 5.0) as $k => $lines) {
        sort($lines);
        $key = implode("\n", $lines);
        $seen[$key] = ($seen[$key] ?? 0) + ($lines ? 1 : 0);
        $rows[] = ['id' => $k, 'name' => $k === 'local' ? 'Этот сервер' : TOOL_RESOLVERS[$k][0], 'where' => $k === 'local' ? 'его собственный DNS' : TOOL_RESOLVERS[$k][1] . ' · ' . $k, 'answers' => $lines, 'key' => md5($key)];
    }
    arsort($seen);
    return ['query' => $t['host'], 'type' => $type, 'rows' => $rows, 'main' => $seen && reset($seen) > 0 ? md5((string) array_key_first($seen)) : '', 'variants' => count(array_filter($seen))];
}

/* ---------- 3. Почта домена ---------- */

function tool_mail(string $input): array
{
    $t = tool_target($input);
    if ($t['ip']) {
        throw new ToolError('Здесь нужен домен, а не IP-адрес.');
    }
    $d = $t['host'];
    $selectors = ['default', 'mail', 'dkim', 'selector1', 'selector2', 'google', 's1', 's2', 'k1', 'mx', 'smtp', 'key1'];
    $q = ['mx' => [$d, 'MX', ''], 'txt' => [$d, 'TXT', ''], 'dmarc' => ["_dmarc.$d", 'TXT', '']];
    foreach ($selectors as $s) {
        $q["dkim:$s"] = ["$s._domainkey.$d", 'TXT', ''];
    }
    $r = tool_dig($q, 6.0);
    $mx = [];
    foreach ($r['mx'] as $line) {
        if (preg_match('/^(\d+)\s+(\S+)$/', $line, $m)) {
            $mx[] = [(int) $m[1], rtrim($m[2], '.')];
        }
    }
    sort($mx);
    $spf = '';
    foreach ($r['txt'] as $line) {
        $line = str_replace('" "', '', trim($line, '"'));
        $spf = stripos($line, 'v=spf1') === 0 ? $line : $spf;
    }
    $dmarc = '';
    foreach ($r['dmarc'] as $line) {
        $line = str_replace('" "', '', trim($line, '"'));
        $dmarc = stripos($line, 'v=DMARC1') === 0 ? $line : $dmarc;
    }
    $dkim = [];
    foreach ($selectors as $s) {
        if (preg_match('/(v=DKIM1|p=[A-Za-z0-9+\/]{20})/', implode('', $r["dkim:$s"]))) {
            $dkim[] = $s;
        }
    }
    $mxIp = $ptr = '';
    $ptrOk = false;
    $bl = [];
    if ($mx) {
        $mxIp = tool_dig(['a' => [$mx[0][1], 'A', '']])['a'][0] ?? '';
        if (filter_var($mxIp, FILTER_VALIDATE_IP)) {
            $ptr = rtrim(tool_dig(['p' => [$mxIp, 'PTR', '']])['p'][0] ?? '', '.');
            $ptrOk = $ptr !== '' && in_array($mxIp, tool_dig(['f' => [$ptr, 'A', '']])['f'], true);
            $bl = tool_blacklists($mxIp);
        }
    }
    $policy = preg_match('/\bp=(none|quarantine|reject)/i', $dmarc, $m) ? strtolower($m[1]) : '';
    $spfAll = preg_match('/([-~?+])all\b/i', $spf, $m) ? $m[1] : '';
    $listed = array_keys($bl, 'listed', true);
    // Каждая проверка: [название, состояние ok|warn|bad|none, что видно, что сделать, готовая запись]
    $checks = [
        ['MX: куда приходит почта', $mx ? 'ok' : 'bad', $mx ? implode(', ', array_map(function ($x) {
            return $x[1] . ' (' . $x[0] . ')';
        }, $mx)) : 'записей MX нет', $mx ? '' : 'Без записи MX письма на адреса этого домена не доходят. Добавьте её у регистратора.', $mx ? '' : "$d.  MX  10 mail.$d."],
        ['SPF: кто вправе отправлять', $spf === '' ? 'bad' : ($spfAll === '-' || $spfAll === '~' ? 'ok' : 'warn'), $spf !== '' ? $spf : 'записи нет',
            $spf === '' ? 'Без SPF письма от имени домена может отправлять кто угодно, и почтовые службы чаще кладут их в спам.' : ($spfAll === '-' || $spfAll === '~' ? '' : 'Запись есть, но не заканчивается на ~all или -all: подделку она не останавливает.'),
            $spf === '' || !($spfAll === '-' || $spfAll === '~') ? "$d.  TXT  \"v=spf1 mx a ~all\"" : ''],
        ['DKIM: подпись писем', $dkim ? 'ok' : 'none', $dkim ? 'найден ключ: ' . implode(', ', $dkim) : 'по обычным именам ключ не найден',
            $dkim ? '' : 'Имя ключа у каждой почтовой службы своё, поэтому «не найден» не значит «нет». Точный ответ даст заголовок DKIM-Signature в любом отправленном письме.', ''],
        ['DMARC: что делать с подделками', $dmarc === '' ? 'bad' : ($policy === 'none' ? 'warn' : 'ok'), $dmarc !== '' ? $dmarc : 'записи нет',
            $dmarc === '' ? 'Без DMARC почтовые службы сами решают, что делать с письмами, не прошедшими SPF и DKIM. Gmail и Яндекс требуют эту запись у массовых отправителей.' : ($policy === 'none' ? 'Политика p=none только наблюдает. Когда убедитесь, что свои письма проходят проверку, смените на p=quarantine.' : ''),
            $dmarc === '' ? "_dmarc.$d.  TXT  \"v=DMARC1; p=quarantine; rua=mailto:postmaster@$d\"" : ''],
        ['Обратная запись почтового сервера', !$mx ? 'none' : ($ptrOk ? 'ok' : 'warn'), $mxIp === '' ? 'нет почтового сервера' : $mxIp . ' → ' . ($ptr !== '' ? $ptr : 'нет записи PTR'),
            !$mx || $ptrOk ? '' : 'Имя, записанное за адресом почтового сервера, должно вести обратно на этот адрес. Запись PTR меняет хозяин адреса: хостинг или провайдер.', ''],
        ['Чёрные списки', !$bl ? 'none' : ($listed ? 'bad' : 'ok'), !$bl ? 'проверять нечего' : ($listed ? 'адрес ' . $mxIp . ' в списках: ' . implode(', ', $listed) : 'адрес ' . $mxIp . ' чист в ' . count(array_keys($bl, 'clean', true)) . ' списках из ' . count($bl)),
            $listed ? 'Письма с этого адреса многие службы отклоняют. На сайте каждого списка есть форма для исключения; сначала найдите и устраните причину рассылки.' : '', ''],
    ];
    $weight = ['ok' => 1.0, 'warn' => 0.5, 'none' => 0.6, 'bad' => 0.0];
    $score = (int) round(array_sum(array_map(function ($c, $w) use ($weight) {
        return $weight[$c[1]] * $w;
    }, $checks, [20, 25, 15, 20, 10, 10])));
    return ['query' => $d, 'score' => $score, 'checks' => $checks];
}

/* ---------- 4. Проверка сайта ---------- */

/** Сертификат узла: срок, издатель, имена. Пустой массив, если соединиться не удалось. */
function tool_cert(string $host, string $ip, int $port = 443): array
{
    $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client('ssl://' . (strpos($ip, ':') !== false ? "[$ip]" : $ip) . ":$port", $en, $es, 6, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) {
        return [];
    }
    $c = openssl_x509_parse(stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? '') ?: [];
    fclose($s);
    if (!$c) {
        return [];
    }
    $names = array_map(function ($x) {
        return trim(str_replace('DNS:', '', $x));
    }, explode(',', (string) ($c['extensions']['subjectAltName'] ?? '')));
    $match = false;
    foreach ($names as $n) {
        $match = $match || (bool) preg_match('/^' . str_replace('\*', '[^.]+', preg_quote($n, '/')) . '$/i', $host);
    }
    return ['days' => (int) floor(((int) $c['validTo_time_t'] - time()) / 86400), 'until' => date('d.m.Y', (int) $c['validTo_time_t']), 'issuer' => (string) ($c['issuer']['O'] ?? ($c['issuer']['CN'] ?? '')),
        'subject' => (string) ($c['subject']['CN'] ?? ''), 'names' => count($names), 'match' => $match];
}

function tool_http(string $input): array
{
    $curl = tool_bin('curl');
    if ($curl === null) {
        throw new ToolError('На сервере нет программы curl.');
    }
    $url = trim($input);
    $url = preg_match('~^https?://~i', $url) ? $url : 'https://' . $url;
    $hops = [];
    $final = [];
    for ($i = 0; $i < 7; $i++) {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host']) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
            throw new ToolError('Не похоже на адрес сайта: ' . $url);
        }
        $t = tool_target((string) $p['host']);
        $https = strtolower((string) $p['scheme']) === 'https';
        $port = (int) ($p['port'] ?? ($https ? 443 : 80));
        $ip = $t['ip'] ? $t['host'] : (tool_dig(['a' => [$t['host'], 'A', '']])['a'][0] ?? (tool_dig(['a' => [$t['host'], 'AAAA', '']])['a'][0] ?? ''));
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new ToolError('Домен ' . $t['host'] . ' не найден в DNS.');
        }
        // Проверка не должна становиться способом заглянуть во внутреннюю сеть сервера
        if (!tool_public($ip) && !(can('admin') && !preg_match('/^(127\.|169\.254\.|::1$|fe80:)/i', $ip))) {
            throw new ToolError('Адрес ' . $ip . ' внутренний: такие адреса этим инструментом не проверяются.');
        }
        $target = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $port : '') . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
        $fmt = "\n@@%{http_code}|%{time_namelookup}|%{time_connect}|%{time_appconnect}|%{time_starttransfer}|%{time_total}|%{size_download}|%{http_version}";
        $raw = tool_exec_many(['r' => [$curl, '-sS', '-o', '/dev/null', '-D', '-', '--compressed', '--max-time', '10', '--connect-timeout', '5', '--proto', '=http,https',
            '--resolve', $t['host'] . ":$port:" . (strpos($ip, ':') !== false ? "[$ip]" : $ip), '-A', 'DewiarPanel/' . DSP_VERSION . ' (site check)', '-w', $fmt, $target]], 12.0)['r'];
        if (!preg_match('/@@(\d+)\|([\d.]+)\|([\d.]+)\|([\d.]+)\|([\d.]+)\|([\d.]+)\|(\d+)\|([\d.]*)\s*$/', $raw, $m) || (int) $m[1] === 0) {
            $hops[] = ['url' => $target, 'ip' => $ip, 'code' => 0, 'ms' => 0, 'error' => 'нет ответа: сервер недоступен или не отвечает за 10 секунд'];
            break;
        }
        $headers = [];
        foreach (explode("\n", (string) strstr($raw, "\n@@", true)) as $line) {
            if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', trim($line), $h)) {
                $headers[strtolower($h[1])] = trim($h[2]);
            }
        }
        $ms = function (string $sec): int {
            return (int) round((float) $sec * 1000);
        };
        $hop = ['url' => $target, 'ip' => $ip, 'code' => (int) $m[1], 'ms' => $ms($m[6]), 'error' => ''];
        $hops[] = $hop;
        $next = (string) ($headers['location'] ?? '');
        if ((int) $m[1] >= 300 && (int) $m[1] < 400 && $next !== '') {
            $url = preg_match('~^https?://~i', $next) ? $next : $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $port : '') . ($next[0] === '/' ? $next : '/' . $next);
            continue;
        }
        $sec = [];
        foreach (['strict-transport-security' => 'HSTS: всегда HTTPS', 'content-security-policy' => 'CSP: откуда грузить скрипты', 'x-content-type-options' => 'Запрет угадывать тип файла',
            'x-frame-options' => 'Запрет встраивания в чужие страницы', 'referrer-policy' => 'Что сообщать другим сайтам'] as $name => $label) {
            $sec[] = [$label, $name, isset($headers[$name]) || ($name === 'x-frame-options' && stripos((string) ($headers['content-security-policy'] ?? ''), 'frame-ancestors') !== false)];
        }
        $final = ['url' => $target, 'host' => $t['host'], 'ip' => $ip, 'code' => (int) $m[1], 'https' => $https, 'http_version' => $m[8], 'size' => (int) $m[7],
            'timing' => ['dns' => $ms($m[2]), 'connect' => max(0, $ms($m[3]) - $ms($m[2])), 'tls' => $https ? max(0, $ms($m[4]) - $ms($m[3])) : 0,
                'wait' => max(0, $ms($m[5]) - $ms($https ? $m[4] : $m[3])), 'download' => max(0, $ms($m[6]) - $ms($m[5])), 'total' => $ms($m[6])],
            'server' => (string) ($headers['server'] ?? ''), 'encoding' => (string) ($headers['content-encoding'] ?? ''), 'security' => $sec,
            'cert' => $https ? tool_cert($t['host'], $ip, $port) : []];
        break;
    }
    return ['hops' => $hops, 'final' => $final, 'loop' => !$final && count($hops) >= 7];
}

/* ---------- 5. Путь до адреса ---------- */

function tool_trace(string $input): array
{
    $t = tool_target($input);
    $tr = tool_bin('traceroute');
    $tp = $tr === null ? tool_bin('tracepath') : null;
    if ($tr === null && $tp === null) {
        throw new ToolError('На сервере нет программы traceroute. Установите её: «Сервер» → «Компоненты» → traceroute.');
    }
    $cmd = $tr !== null ? [$tr, '-n', '-q', '1', '-w', '1', '-m', '24', $t['host']] : [$tp, '-n', '-m', '24', $t['host']];
    $raw = tool_exec_many(['t' => $cmd], 28.0)['t'];
    $hops = [];
    foreach (explode("\n", $raw) as $line) {
        if (preg_match('/^\s*(\d+)[:?]?\s+(?:\[[^\]]*\]\s+)?([0-9a-f.:]{3,})\s+([\d.]+)\s*ms/i', $line, $m) && filter_var($m[2], FILTER_VALIDATE_IP)) {
            $hops[(int) $m[1]] = ['n' => (int) $m[1], 'ip' => $m[2], 'ms' => round((float) $m[3], 1)];
        } elseif (preg_match('/^\s*(\d+)[:?]?\s+(\*|no reply)/', $line, $m) && !isset($hops[(int) $m[1]])) {
            $hops[(int) $m[1]] = ['n' => (int) $m[1], 'ip' => '', 'ms' => null];
        }
    }
    ksort($hops);
    while ($hops && end($hops)['ip'] === '') { // хвост из «не ответил» ничего не сообщает
        array_pop($hops);
    }
    if (!$hops) {
        throw new ToolError('Трассировка ничего не показала: возможно, хостинг не пропускает такие запросы.');
    }
    $ips = array_values(array_filter(array_column($hops, 'ip')));
    $who = tool_whois_many($ips);
    $q = [];
    foreach ($ips as $ip) {
        $q[$ip] = [$ip, 'PTR', ''];
    }
    $ptr = tool_dig($q, 5.0);
    $dest = $t['ip'] ? $t['host'] : (tool_dig(['a' => [$t['host'], 'A', '']])['a'][0] ?? '');
    foreach ($hops as $n => $h) {
        $w = $who[$h['ip']] ?? null;
        $hops[$n] += ['cc' => $w['cc'] ?? '', 'asn' => $w['asn'] ?? '', 'net' => $w['name'] ?? '', 'ptr' => rtrim($ptr[$h['ip']][0] ?? '', '.'), 'local' => $h['ip'] !== '' && !tool_public($h['ip'])];
    }
    return ['query' => $t['host'], 'dest' => $dest, 'reached' => $dest !== '' && in_array($dest, $ips, true), 'hops' => array_values($hops)];
}

/* ---------- 6. Скорость канала ---------- */

function tool_speed_history(?array $add = null): array
{
    $f = cfg()['data_dir'] . '/speed.json';
    $h = json_decode((string) @file_get_contents($f), true);
    $h = is_array($h) ? $h : [];
    if ($add !== null) {
        array_unshift($h, $add);
        @file_put_contents($f, json_encode(array_slice($h, 0, 30)), LOCK_EX);
    }
    return array_slice($h, 0, 30);
}

/** Точки замера: свои, если администратор их задал, иначе по умолчанию. */
function tool_speed_points(): array
{
    $own = json_decode((string) @file_get_contents(cfg()['data_dir'] . '/speed-points.json'), true);
    return is_array($own) && $own ? $own : TOOL_SPEED_POINTS;
}

/** Список точек из текста: строка = «Название | адрес скачивания | адрес отдачи (необязательно)». Пустой текст возвращает точки по умолчанию. */
function tool_speed_points_save(string $text): array
{
    $list = [];
    foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
        $f = array_map('trim', explode('|', $line));
        if ($line === '' || count($list) >= 6) {
            continue;
        }
        $ok = function (string $u): bool {
            return (bool) preg_match('~^https?://[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?(:\d{2,5})?(/[^\s"\'<>]{0,300})?$~i', $u);
        };
        if (count($f) < 2 || $f[0] === '' || !$ok($f[1]) || (($f[2] ?? '') !== '' && !$ok($f[2]))) {
            throw new ToolError('Не разобрал строку: «' . mb_substr($line, 0, 80) . '». Нужно: Название | адрес файла для скачивания | адрес для отдачи (можно не указывать).');
        }
        $list[] = [mb_substr($f[0], 0, 60), $f[1], ($f[2] ?? '') !== '' ? $f[2] : null, 3];
    }
    $file = cfg()['data_dir'] . '/speed-points.json';
    $list ? @file_put_contents($file, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) : @unlink($file);
    return tool_speed_points();
}

/** На сервере без внешнего адреса IPv6 curl идёт строго по IPv4: иначе он может выбрать адрес IPv6 и не соединиться. */
function tool_curl_family(): array
{
    foreach (explode("\n", (string) @file_get_contents('/proc/net/if_inet6')) as $line) {
        $f = preg_split('/\s+/', trim($line)) ?: [];
        if (count($f) >= 6 && $f[3] === '00' && $f[5] !== 'lo' && !preg_match('/^f[cd]/i', $f[0])) {
            return [];
        }
    }
    return ['-4'];
}

/** Почему точка не дала результата: по кодам ответа её потоков. */
function tool_speed_reason(array $codes): string
{
    $codes = array_values(array_unique(array_filter($codes)));
    if (!$codes) {
        return 'нет соединения за 8 секунд';
    }
    return 'точка отказала: код ' . implode(', ', $codes) . ($codes === [403] ? ' (запрос не принят)' : ($codes === [404] ? ' (файла больше нет)' : ''));
}

function tool_speed(string $phase, string $point): array
{
    $curl = tool_bin('curl');
    if ($curl === null) {
        throw new ToolError('На сервере нет программы curl.');
    }
    $points = tool_speed_points();
    $pt = $points[(int) $point] ?? $points[0];
    $base = array_merge([$curl, '-s', '-o', '/dev/null'], tool_curl_family());
    if ($phase === 'points') { // список точек для показа и правки
        return ['points' => $points, 'own' => is_file(cfg()['data_dir'] . '/speed-points.json'), 'text' => implode("\n", array_map(function ($p) {
            return $p[0] . ' | ' . $p[1] . ($p[2] !== null ? ' | ' . $p[2] : '');
        }, $points))];
    }
    if ($phase === 'points-save') {
        if (!can('admin')) {
            throw new ToolError('Менять точки замера может только администратор.');
        }
        tool_speed_points_save((string) ($_POST['text'] ?? ''));
        return tool_speed('points', '0');
    }
    if ($phase === 'ping') { // задержка до каждой точки: три соединения, берём лучшее; запрашиваются одни заголовки
        $cmds = [];
        foreach ($points as $id => $p) {
            for ($i = 0; $i < 3; $i++) {
                $cmds["$id:$i"] = array_merge($base, ['--max-time', '5', '-I', '-w', '%{time_namelookup} %{time_connect} %{http_code}', $p[1]]);
            }
        }
        $best = [];
        foreach (tool_exec_many($cmds, 7.0) as $k => $out) {
            [$id] = explode(':', $k);
            // Задержка — время установки соединения без поиска адреса в DNS: иначе медленный DNS выдаётся за медленный канал
            if (preg_match('/^([\d.]+) ([\d.]+) (\d+)/', trim($out), $m) && (int) $m[3] > 0 && (float) $m[2] > (float) $m[1]) {
                $best[$id] = min($best[$id] ?? 9e9, ((float) $m[2] - (float) $m[1]) * 1000);
            }
        }
        $trace = tool_exec_many(['t' => array_merge([$curl, '-s'], tool_curl_family(), ['--max-time', '5', 'https://speed.cloudflare.com/cdn-cgi/trace'])], 6.0)['t'];
        $info = [];
        foreach (explode("\n", $trace) as $line) {
            if (preg_match('/^(ip|loc|colo)=(\S+)/', $line, $m)) {
                $info[$m[1]] = $m[2];
            }
        }
        $list = [];
        foreach ($points as $id => $p) {
            $list[] = ['id' => $id, 'name' => $p[0], 'ms' => isset($best[$id]) ? round($best[$id], 1) : null, 'up' => $p[2] !== null];
        }
        return ['points' => $list, 'ip' => $info['ip'] ?? '', 'cc' => $info['loc'] ?? '', 'node' => $info['colo'] ?? ''];
    }
    if ($phase === 'down' || $phase === 'up') {
        $up = $phase === 'up';
        if ($up && $pt[2] === null) {
            return ['mbit' => null, 'name' => $pt[0], 'reason' => 'эта точка не принимает отдачу'];
        }
        $cmds = [];
        if ($up) {
            $tmp = cfg()['data_dir'] . '/speed-upload.bin';
            if (@filesize($tmp) !== 32 * 1048576) { // файл для отдачи: 32 МБ нулей, создаётся один раз
                $fh = @fopen($tmp, 'w');
                $fh && ftruncate($fh, 32 * 1048576) && fclose($fh);
            }
            for ($i = 0; $i < 3; $i++) {
                $cmds[$i] = array_merge($base, ['--max-time', '8', '-X', 'POST', '-H', 'Expect:', '-H', 'Content-Type: application/octet-stream', '-T', $tmp, '-w', '%{size_upload} %{time_total} %{http_code}', $pt[2]]);
            }
        } else {
            for ($i = 0; $i < max(1, min(6, (int) ($pt[3] ?? 3))); $i++) {
                $cmds[$i] = array_merge($base, ['--max-time', '8', '-w', '%{size_download} %{time_total} %{http_code}', $pt[1]]);
            }
        }
        $bytes = 0;
        $time = 0.0;
        $bad = [];
        foreach (tool_exec_many($cmds, 11.0) as $out) {
            if (preg_match('/^(\d+) ([\d.]+) (\d+)/', trim($out), $m)) {
                if (in_array((int) $m[3], [200, 206], true) || ($up && (int) $m[3] >= 200 && (int) $m[3] < 300)) {
                    $bytes += (int) $m[1];
                    $time = max($time, (float) $m[2]);
                } else {
                    $bad[] = (int) $m[3];
                }
            }
        }
        if ($bytes < 500000 || $time <= 0) { // точка ответила отказом или ничего не передала: это не то же, что «нет интернета»
            return ['mbit' => null, 'name' => $pt[0], 'reason' => tool_speed_reason($bad)];
        }
        return ['mbit' => round($bytes * 8 / $time / 1e6, 1), 'mb' => round($bytes / 1e6, 1), 'name' => $pt[0], 'reason' => ''];
    }
    if ($phase === 'save') { // браузер сообщает итог замера, чтобы он попал в историю
        $n = function (string $k): ?float {
            return isset($_POST[$k]) && is_numeric($_POST[$k]) ? round(min(100000.0, max(0.0, (float) $_POST[$k])), 1) : null;
        };
        return ['history' => tool_speed_history(['t' => time(), 'down' => $n('down'), 'up' => $n('up'), 'ms' => $n('ms')])];
    }
    return ['history' => tool_speed_history()];
}

/* ---------- 7. Вид снаружи ---------- */

function tool_outside(): array
{
    $key = (string) license_state()['key'];
    if ($key === '' || hub_url() === '') {
        throw new ToolError('Проверку снаружи выполняет dewiar.pro, а панель сейчас с ним не связана: в «Настройках» отключена лицензия.');
    }
    $panelPort = (int) ($_SERVER['SERVER_PORT'] ?? 0);
    $ports = array_keys(TOOL_PORTS);
    if ($panelPort > 0 && !isset(TOOL_PORTS[$panelPort])) {
        $ports[] = $panelPort;
    }
    $r = hub_call('a=probe', ['install' => install_id(), 'key' => $key, 'ports' => $ports], 14);
    if (!is_array($r) || empty($r['ok'])) {
        throw new ToolError('Проверка снаружи не удалась: ' . (string) ($r['error'] ?? ($GLOBALS['http_json_error'] ?? 'dewiar.pro не ответил')) . '.');
    }
    $rows = [];
    foreach ((array) $r['ports'] as $port => $open) {
        $port = (int) $port;
        [$label, $kind] = TOOL_PORTS[$port] ?? ['Панель управления', 'panel'];
        $state = !$open ? 'closed' : ($kind === 'danger' ? 'bad' : ($kind === 'web' ? 'ok' : 'warn'));
        $note = !$open ? '' : ['danger' => 'Не должен быть виден из интернета: такие службы взламывают первыми. Закройте порт: «Безопасность» → «Файрвол».',
            'admin' => 'Открыт для всех. Если он нужен только вам, оставьте доступ со своих адресов.',
            'panel' => 'Панель открыта напрямую, без шифрования. Подключите к ней домен с HTTPS: «Настройки» → «Адрес панели».', 'web' => ''][$kind];
        $rows[] = ['port' => $port, 'label' => $label, 'open' => (bool) $open, 'state' => $state, 'note' => $note];
    }
    usort($rows, function ($a, $b) {
        return [$b['open'], $a['port']] <=> [$a['open'], $b['port']];
    });
    return ['ip' => (string) $r['ip'], 'rows' => $rows, 'via_proxy' => ($GLOBALS['hub_via'] ?? '') === 'proxy'];
}

/* ---------- Обработчик запросов и страница ---------- */

/** POST ?p=tool: выполняет один инструмент и отвечает JSON. Страница ?p=tools вызывает его из браузера. */
function route_tool(): void
{
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_ok()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Запрос отклонён: обновите страницу и повторите.'], JSON_UNESCAPED_UNICODE);
        return;
    }
    session_write_close(); // проверка идёт секунды: остальные вкладки панели не должны её ждать
    @set_time_limit(90);
    $tool = (string) ($_POST['t'] ?? '');
    $q = substr(trim((string) ($_POST['q'] ?? '')), 0, 300);
    try {
        switch ($tool) {
            case 'ip':
                $data = tool_ip($q);
                break;
            case 'dns':
                $data = tool_dns($q, strtoupper((string) ($_POST['type'] ?? 'A')));
                break;
            case 'mail':
                $data = tool_mail($q);
                break;
            case 'http':
                $data = tool_http($q);
                break;
            case 'trace':
                $data = tool_trace($q);
                break;
            case 'speed':
                $data = tool_speed((string) ($_POST['phase'] ?? ''), (string) ($_POST['point'] ?? '0'));
                break;
            case 'outside':
                $data = tool_outside();
                break;
            default:
                throw new ToolError('Неизвестный инструмент.');
        }
        if (!($tool === 'speed' && in_array($_POST['phase'] ?? '', ['history', 'down', 'up', 'save', 'points'], true))) {
            audit('tools: ' . $tool, $q);
        }
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (ToolError $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
}

function page_tools(): void
{
    $sites = [];
    foreach ((helper_json_cached(['sites'], 300)['data'] ?? []) as $s) {
        if (!empty($s['domain']) && strpos((string) $s['domain'], '*') === false) {
            $sites[] = (string) $s['domain'];
        }
    }
    $mine = e((string) ($sites[0] ?? 'example.com'));
    $chips = function (string $tool) use ($sites): string {
        $h = '';
        foreach (array_slice($sites, 0, 6) as $d) {
            $h .= '<button type="button" class="chip-btn" data-fill="' . e($d) . '">' . e($d) . '</button>';
        }
        return $h !== '' ? '<div class="tl-chips"><span class="muted">Ваши сайты:</span>' . $h . '</div>' : '';
    };
    $form = function (string $tool, string $placeholder, string $button, string $extra = '') use ($chips): string {
        return '<form class="tl-form" data-tool="' . $tool . '"><input name="q" required autocomplete="off" spellcheck="false" placeholder="' . e($placeholder) . '" aria-label="' . e($placeholder) . '">' . $extra
            . '<button class="btn primary" type="submit">' . e($button) . '</button></form>' . $chips($tool);
    };
    $b = '<div class="tl-grid" role="tablist">';
    foreach (TOOLS as $id => [$title, $ico, $hue, $about]) {
        $b .= '<button type="button" class="tl-card" role="tab" data-open="' . $id . '" aria-controls="tl-' . $id . '"><span class="tl-ico">' . icon($ico, $hue, 34) . '</span><b>' . e($title) . '</b><small>' . e($about) . '</small></button>';
    }
    $b .= '</div>';
    $stage = function (string $id, string $inner): string {
        [$title, $ico, $hue, $about] = TOOLS[$id];
        return '<section class="panel tl-stage" id="tl-' . $id . '" data-stage="' . $id . '" hidden><header class="tl-head">' . icon($ico, $hue, 44) . '<div><h2>' . e($title) . '</h2><p class="muted">' . e($about) . '</p></div></header>'
            . $inner . '<div class="tl-out" data-out="' . $id . '" aria-live="polite"></div></section>';
    };
    $b .= $stage('ip', $form('ip', 'Домен или IP-адрес, например ' . html_entity_decode($mine), 'Проверить'))
        . $stage('speed', '<div class="tl-speed"><div class="tl-dial" data-dial><svg viewBox="0 0 240 150" aria-hidden="true"><path class="track" d="M30 130 A90 90 0 0 1 210 130"/><path class="fill" d="M30 130 A90 90 0 0 1 210 130" pathLength="100"/></svg>'
            . '<div class="tl-dial-num"><b data-speed-num>0</b><small data-speed-unit>Мбит/с</small></div><p class="tl-dial-label" data-speed-label>Готов к замеру</p></div>'
            . '<div class="tl-speed-side"><div class="tl-kpis"><div><small>Скачивание</small><b data-kpi="down">—</b></div><div><small>Отдача</small><b data-kpi="up">—</b></div><div><small>Задержка</small><b data-kpi="ms">—</b></div></div>'
            . '<button class="btn primary tl-go" type="button" data-speed-go>Измерить скорость</button><p class="muted">Замер идёт до 25 секунд и передаёт до 300 МБ: скачивание и отдача несколькими потоками, не дольше 8 секунд каждое. Если первая точка откажет, панель попробует следующую. Меряется канал сервера, а не вашего устройства.</p></div></div>'
            . '<ul class="tl-points" data-speed-points></ul><details class="tl-points-edit" data-points-edit><summary class="muted">Точки замера</summary><p class="muted">Откуда качать и куда отдавать. Публичные точки со временем закрываются или вводят ограничения: здесь их можно заменить. '
            . 'Строка: название | адрес файла для скачивания | адрес для отдачи (необязательно). Пустое поле возвращает точки по умолчанию.</p>'
            . '<textarea rows="4" spellcheck="false" data-points-text' . (can('admin') ? '' : ' readonly') . '></textarea>'
            . (can('admin') ? '<div class="row"><button class="btn" type="button" data-points-save>Сохранить точки</button><span class="muted" data-points-msg></span></div>' : '<p class="muted">Менять точки может администратор.</p>') . '</details>')
        . $stage('outside', '<p>Панель просит dewiar.pro постучаться в порты этого сервера из интернета. Изнутри сервера такую проверку сделать нельзя: файрвол хостинга и роутер видны только снаружи.</p>'
            . '<p><button class="btn primary tl-go" type="button" data-outside-go>Посмотреть снаружи</button></p>')
        . $stage('trace', $form('trace', 'Домен или IP-адрес', 'Проложить путь'))
        . $stage('http', $form('http', 'Адрес сайта, например ' . html_entity_decode($mine), 'Проверить сайт'))
        . $stage('mail', $form('mail', 'Домен, например ' . html_entity_decode($mine), 'Проверить почту'))
        . $stage('dns', $form('dns', 'Домен', 'Спросить серверы', '<select name="type" aria-label="Тип записи"><option>A</option><option>AAAA</option><option>MX</option><option>TXT</option><option>NS</option><option>CNAME</option></select>'))
        . $stage('gen', '<div class="tl-gen"><div class="tl-gen-box"><h3>Пароль</h3><output class="tl-secret" data-gen-out="pass"></output><div class="tl-gen-row"><label>Длина <input type="range" min="12" max="48" value="20" data-gen="len"><b data-gen-len>20</b></label>'
            . '<label class="check"><input type="checkbox" data-gen="sym" checked> знаки</label><button class="btn" type="button" data-gen-new="pass">Ещё</button><button class="btn primary" type="button" data-copy="pass">Скопировать</button></div></div>'
            . '<div class="tl-gen-box"><h3>Ключ или токен</h3><output class="tl-secret" data-gen-out="token"></output><div class="tl-gen-row"><label>Вид <select data-gen="kind"><option value="hex32">32 байта, hex</option><option value="b64">32 байта, base64</option><option value="uuid">UUID</option></select></label>'
            . '<button class="btn" type="button" data-gen-new="token">Ещё</button><button class="btn primary" type="button" data-copy="token">Скопировать</button></div></div>'
            . '<div class="tl-gen-box wide"><h3>Строка расписания</h3><div class="tl-gen-row"><label>Как часто <select data-gen="cron"><option value="*/5 * * * *">каждые 5 минут</option><option value="*/15 * * * *">каждые 15 минут</option><option value="0 * * * *">каждый час</option>'
            . '<option value="0 */6 * * *">каждые 6 часов</option><option value="30 3 * * *" selected>каждый день в 03:30</option><option value="0 4 * * 1">по понедельникам в 04:00</option><option value="0 5 1 * *">первого числа в 05:00</option></select></label>'
            . '<button class="btn primary" type="button" data-copy="cron">Скопировать</button></div><output class="tl-secret" data-gen-out="cron"></output><p class="muted">Пять полей: минута, час, день месяца, месяц, день недели. Вставляется в «Сервер» → «Планировщик».</p></div>'
            . '<p class="muted">Пароли и ключи создаются в вашем браузере и никуда не отправляются.</p></div>');
    $b .= '<p class="muted tl-foot">Кто нагружает сервер запросами, видно в разделе <a href="?p=analytics">«Аналитика»</a>: самые активные адреса и роботы.</p>'
        . '<script src="' . asset('tools.js') . '"></script>';
    layout('Инструменты', 'tools', $b, 'Сетевые проверки, ради которых обычно открывают сторонние сайты. Здесь они выполняются с самого сервера.');
}
