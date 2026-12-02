<?php

declare(strict_types=1);

/**
 * Модуль «Экран»: живая картина запросов к сайтам из журналов nginx.
 * Работает на уже имеющихся логах — ничего наружу не уходит. Показывает, кто и как часто стучится,
 * помечает похожее на атаку (эвристика, не приговор) и позволяет заблокировать адрес или подсеть.
 * Карта по странам зажигается, только если установлена гео-база IP→страна (компонент «Гео-база»).
 */

const SCREEN_WINDOW = 900;                 // окно наблюдения, секунд (15 минут)
const SCREEN_STATE = 'screen-state.json';  // накопительное состояние между опросами (в каталоге данных)
const SCREEN_MAX_READ = 8388608;           // сколько новых байт журнала читать за один опрос, не больше
const SCREEN_TOP = 80;                     // сколько адресов отдавать в таблицу
const SCREEN_STATE_V = 2;                  // номер формата состояния: при смене окно начинается заново
const SCREEN_MAX_IPS = 4000;               // сколько адресов держать в памяти при массовой атаке
const SCREEN_BANS_TTL = 20;                // как часто переспрашивать блокировки у CrowdSec и fail2ban, секунд
const SCREEN_FEED = 40;                    // сколько последних событий хранить для ленты

/* ---------- Гео-база: IP → код страны ---------- */

/** Каталог данных панели (как его видит помощник). */
function screen_dir(): string
{
    $panel = is_file(PANEL_CFG) ? (array) (require PANEL_CFG) : [];
    return (string) ($panel['data_dir'] ?? '/var/lib/dewiar-panel');
}

function geo_file(): string
{
    // База встроена в панель и приходит с каждым обновлением: скачивать её серверу не нужно.
    // Файл в каталоге данных (если его собрали вручную командой geo-build) имеет приоритет.
    $own = screen_dir() . '/geo-ip4.bin';
    return is_file($own) && filesize($own) >= 10 ? $own : __DIR__ . '/geo-ip4.bin';
}

/** База есть и это набор записей по 10 байт (start4, end4, cc2). */
function geo_ready(): bool
{
    $f = geo_file();
    $s = is_file($f) ? (int) filesize($f) : 0;
    return $s >= 10 && $s % 10 === 0;
}

/**
 * Код страны по адресу IPv4. Двоичный поиск по отсортированным непересекающимся диапазонам в файле:
 * ~20 чтений на адрес, база в память не грузится. IPv6 в базе стран нет — для него возвращается ''.
 */
function geo_cc(string $ip): string
{
    static $h = false;
    static $n = 0;
    if (!geo_ready() || strpos($ip, ':') !== false) {
        return '';
    }
    $v = ip2long($ip);
    if ($v === false) {
        return '';
    }
    $v &= 0xFFFFFFFF;
    if ($h === false) {
        $h = @fopen(geo_file(), 'rb');
        $n = $h ? (int) (filesize(geo_file()) / 10) : 0;
    }
    if (!$h || $n === 0) {
        return '';
    }
    $lo = 0;
    $hi = $n - 1;
    while ($lo <= $hi) {
        $mid = ($lo + $hi) >> 1;
        fseek($h, $mid * 10);
        $rec = (string) fread($h, 10);
        if (strlen($rec) < 10) {
            break;
        }
        $start = unpack('N', substr($rec, 0, 4))[1];
        $end = unpack('N', substr($rec, 4, 4))[1];
        if ($v < $start) {
            $hi = $mid - 1;
        } elseif ($v > $end) {
            $lo = $mid + 1;
        } else {
            $cc = substr($rec, 8, 2);
            return preg_match('/^[A-Z]{2}$/', $cc) ? $cc : '';
        }
    }
    return '';
}

/**
 * Собирает упакованную гео-базу из CSV «начало,конец,код» (формат ip-location-db). Возвращает число диапазонов.
 * В настоящих данных мелкие диапазоны лежат внутри крупных (сеть провайдера внутри блока страны). Двоичному поиску
 * нужны непересекающиеся отрезки, поэтому диапазоны раскладываются: побеждает самый узкий, остаток крупного
 * остаётся за его страной. Соседние отрезки одной страны склеиваются.
 */
function geo_build_from_csv(string $csv, string $out): int
{
    $in = @fopen($csv, 'r');
    if (!$in) {
        fail('Не удалось прочитать файл гео-базы.');
    }
    @ini_set('memory_limit', '1024M');
    $rows = [];
    while (($line = fgets($in)) !== false) {
        $p = explode(',', trim($line));
        if (count($p) < 3) {
            continue;
        }
        $a = ip2long($p[0]);
        $b = ip2long($p[1]);
        $cc = strtoupper(substr(trim($p[2]), 0, 2));
        if ($a === false || $b === false || $b < $a || !preg_match('/^[A-Z]{2}$/', $cc)) {
            continue;
        }
        $rows[] = pack('NN', $a, 0xFFFFFFFF - $b) . $cc; // сортировка строк: начало по возрастанию, при равном начале — широкий раньше узкого
    }
    fclose($in);
    if (!$rows) {
        fail('В файле гео-базы не нашлось ни одного диапазона.');
    }
    sort($rows, SORT_STRING);

    $o = @fopen($out . '.tmp', 'wb');
    if (!$o) {
        fail('Не удалось записать гео-базу в каталог данных.');
    }
    $n = 0;
    $last = null; // [начало, конец, страна] — последний отрезок, ещё не записанный: ждёт склейки с соседом
    $emit = function (int $s, int $e, string $cc) use (&$last, &$n, $o): void {
        if ($e < $s) {
            return;
        }
        if ($last !== null && $last[2] === $cc && $last[1] + 1 === $s) {
            $last[1] = $e;
            return;
        }
        if ($last !== null) {
            fwrite($o, pack('NN', $last[0], $last[1]) . $last[2]);
            $n++;
        }
        $last = [$s, $e, $cc];
    };
    $stack = []; // открытые диапазоны: каждый следующий лежит внутри предыдущего
    $pos = 0;    // до этого адреса всё уже записано
    foreach ($rows as $r) {
        $u = unpack('Na/Nb', $r);
        $a = $u['a'];
        $b = 0xFFFFFFFF - $u['b'];
        $cc = substr($r, 8, 2);
        while ($stack && end($stack)[1] < $a) { // диапазон закончился раньше нового: дописываем его хвост
            $top = array_pop($stack);
            $emit($pos, $top[1], $top[2]);
            $pos = max($pos, $top[1] + 1);
        }
        if ($stack) {
            $emit($pos, $a - 1, end($stack)[2]); // кусок внешнего диапазона перед вложенным
        }
        $pos = max($pos, $a);
        $stack[] = [$a, $b, $cc];
    }
    while ($stack) {
        $top = array_pop($stack);
        $emit($pos, $top[1], $top[2]);
        $pos = max($pos, $top[1] + 1);
    }
    if ($last !== null) {
        fwrite($o, pack('NN', $last[0], $last[1]) . $last[2]);
        $n++;
    }
    fclose($o);
    rename($out . '.tmp', $out);
    @chmod($out, 0644);
    return $n;
}

/** Кнопка «Установить» в «Компонентах» осталась от версий, где базу надо было скачивать. Теперь она встроена. */
function geo_install(): void
{
    if (!geo_ready()) {
        fail('Гео-база входит в состав панели, но её файл не найден. Обновите панель: «Настройки» → «Обновление панели».');
    }
    echo "Гео-база встроена в панель и обновляется вместе с ней: устанавливать ничего не нужно. Карта на «Экране» уже работает.\n";
}

/* ---------- Разбор журналов: живая картина ---------- */

/** Адрес страницы входа: подбор пароля идёт сюда. */
function screen_is_auth(string $url): bool
{
    return (bool) preg_match('~(wp-login|xmlrpc\.php|/administrator|/user/login|/login\b|/signin|/owa/|/autodiscover|phpmyadmin)~i', $url);
}

/** Адрес, который запрашивают только в поисках уязвимостей: служебные файлы, копии, чужие оболочки. */
function screen_is_probe(string $url): bool
{
    return (bool) preg_match('~(/\.env|/\.git|/\.aws|/\.ssh|/\.svn|/vendor/|wp-config|/boaform|/cgi-bin|eval-stdin|/shell|/backup|\.(bak|sql|old|zip|tar|gz|7z)$)~i', $url);
}

/** Какой ярлык повесить адресу по его поведению за окно. Это предположение, не точное знание. */
function screen_label(array $b): array
{
    $hits = max(1, (int) $b['hits']);
    $span = max(60, (int) $b['last'] - (int) $b['first']);
    $rpm = $hits / ($span / 60);
    $e4 = (int) $b['e4'] / $hits;
    $paths = count((array) $b['paths']);
    if ($rpm >= 120) {
        return ['flood', 'шквал запросов'];
    }
    // WordPress на неверный пароль отвечает 200, поэтому много отправок формы входа — признак сам по себе
    if ((int) ($b['authp'] ?? 0) >= 8 || ((int) $b['auth'] >= 5 && $e4 > 0.3)) {
        return ['brute', 'подбор пароля'];
    }
    if ((int) ($b['probe'] ?? 0) >= 5 || ($paths >= 20 && $e4 > 0.4)) {
        return ['scan', 'поиск уязвимостей'];
    }
    if ((int) $b['bot'] >= $hits * 0.7 && $hits >= 10) {
        return ['bot', 'бот'];
    }
    return ['ok', 'обычный'];
}

/** Оценка «шумности» адреса для сортировки: наверх самые назойливые и подозрительные. */
function screen_score(array $b): float
{
    $span = max(60, (int) $b['last'] - (int) $b['first']);
    $rpm = (int) $b['hits'] / ($span / 60);
    return $rpm + (int) $b['e4'] * 0.5 + ((int) $b['auth'] + (int) ($b['probe'] ?? 0)) * 5 + (count((array) $b['paths']) >= 20 ? 10 : 0);
}

function screen_state_load(): array
{
    $s = json_decode((string) @file_get_contents(screen_dir() . '/' . SCREEN_STATE), true);
    $empty = ['v' => SCREEN_STATE_V, 'logs' => [], 'ips' => [], 'min' => [], 'feed' => [], 'bans' => ['t' => 0, 'list' => []], 'blocked' => [], 'home' => ['t' => 0, 'cc' => '']];
    return is_array($s) && (int) ($s['v'] ?? 0) === SCREEN_STATE_V ? $s + $empty : $empty; // состояние старого формата не разбираем: начинаем окно заново
}

function screen_state_save(array $s): void
{
    // В адресах запросов бывает двоичный мусор: без подстановки json_encode вернул бы false и состояние пропало бы
    $json = json_encode($s, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return;
    }
    $f = screen_dir() . '/' . SCREEN_STATE;
    @file_put_contents($f . '.tmp', $json, LOCK_EX);
    @chmod($f . '.tmp', 0600);
    @rename($f . '.tmp', $f);
}

/** Замок на время опроса: два открытых «Экрана» не должны дочитывать журнал одновременно и считать строки дважды. */
function screen_lock()
{
    $h = @fopen(screen_dir() . '/screen.lock', 'c');
    if ($h) {
        flock($h, LOCK_EX);
    }
    return $h;
}

/** Адрес попадает под цель блокировки (адрес или подсеть IPv4). */
function screen_covers(string $target, string $ip): bool
{
    if ($target === $ip) {
        return true;
    }
    if (strpos($target, '/') === false) {
        return false;
    }
    [$net, $mask] = explode('/', $target, 2);
    $a = ip2long($net);
    $b = ip2long($ip);
    if ($a === false || $b === false) {
        return false;
    }
    $m = (int) $mask === 0 ? 0 : (~0 << (32 - (int) $mask)) & 0xFFFFFFFF;
    return ($a & $m) === ($b & $m);
}

/** Собственные адреса сервера: их блокировать нельзя, и по первому внешнему определяется «дом» на карте. */
function screen_own_ips(): array
{
    run(['hostname', '-I'], $out);
    $ips = [];
    foreach (preg_split('/\s+/', trim((string) $out)) ?: [] as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $ips[] = $ip;
        }
    }
    return $ips;
}

/**
 * Один опрос: дочитывает новые строки журналов каждого сайта, обновляет накопительную картину за окно,
 * выбрасывает умолкшие адреса и отдаёт готовое для показа.
 */
function screen_scan(): array
{
    $lock = screen_lock();
    $now = time();
    $since = $now - SCREEN_WINDOW;
    $st = screen_state_load();
    $sites = load_sites(false);
    $seen = [];
    $feed = [];

    $logs = [];
    foreach ($sites as $domain => $s) {
        $log = (string) ($s['access_log'] ?? '');
        if ($log !== '' && is_file($log) && !isset($logs[$log])) {
            $logs[$log] = $domain;
        }
    }
    foreach (['/var/log/nginx/access.log'] as $common) { // сайты без своего журнала пишут в общий журнал сервера
        if (is_file($common) && !isset($logs[$common])) {
            $logs[$common] = '';
        }
    }
    foreach ($logs as $log => $domain) {
        $seen[$log] = true;
        $size = (int) filesize($log);
        $prev = $st['logs'][$log] ?? ['off' => 0, 'size' => 0];
        $off = ($prev['size'] <= $size && $prev['off'] <= $size) ? (int) $prev['off'] : 0; // файл стал меньше — его прокрутили, читаем сначала
        if ($size - $off > SCREEN_MAX_READ) {
            $off = $size - SCREEN_MAX_READ; // накопилось слишком много (первый заход или шквал): берём только хвост
        }
        $h = @fopen($log, 'rb');
        if (!$h) {
            continue;
        }
        if ($off > 0) {
            fseek($h, $off);
            if ($off !== (int) $prev['off']) {
                fgets($h); // не с границы строки — выкидываем обрезок
            }
        }
        while (($line = fgets($h)) !== false) {
            if (!preg_match(LOG_RE, $line, $m)) {
                continue;
            }
            $ts = log_time($m[2]);
            if ($ts < $since || $ts > $now + 60) {
                continue;
            }
            $ip = $m[1];
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $stt = (int) $m[5];
            $url = (string) $m[4];
            $ua = (string) ($m[8] ?? '');
            $b = $st['ips'][$ip] ?? null;
            if ($b === null || $now - (int) $b['first'] > SCREEN_WINDOW * 2) { // адрес «живёт» дольше двух окон — считаем с чистого листа, чтобы частота не размазывалась
                $b = ['cc' => $b['cc'] ?? null, 'hits' => 0, 'e4' => 0, 'e5' => 0, 'bot' => 0, 'auth' => 0, 'authp' => 0, 'probe' => 0, 'paths' => [], 'sites' => [], 'first' => $ts, 'last' => $ts];
            }
            $b['hits']++;
            $b['last'] = max((int) $b['last'], $ts);
            $b['first'] = min((int) $b['first'], $ts);
            if ($stt >= 500) {
                $b['e5']++;
            } elseif ($stt >= 400) {
                $b['e4']++;
            }
            if ($ua !== '' && preg_match(BOT_RE, $ua)) {
                $b['bot']++;
            }
            $isAuth = screen_is_auth($url);
            $isProbe = !$isAuth && screen_is_probe($url);
            if ($isAuth) {
                $b['auth']++;
                $b['authp'] += $m[3] === 'POST' ? 1 : 0;
            } elseif ($isProbe) {
                $b['probe']++;
            }
            if (count($b['paths']) < 24) { // для ярлыка хватает двадцати разных путей; храним короткие отпечатки, а не сами адреса
                $b['paths'][dechex(crc32((string) strtok($url, '?')))] = 1;
            }
            if ($domain !== '' && count($b['sites']) < 6) {
                $b['sites'][$domain] = 1;
            }
            $st['ips'][$ip] = $b;

            $mk = (string) intdiv($ts, 60); // поминутный пульс: [всего запросов, из них к входу и служебным файлам]
            $st['min'][$mk] = $st['min'][$mk] ?? [0, 0];
            $st['min'][$mk][0]++;
            if ($isAuth || $isProbe) {
                $st['min'][$mk][1]++;
                $feed[] = [$ts, $ip, $domain, $m[3], mb_substr(mb_scrub((string) strtok($url, '?'), 'UTF-8'), 0, 64), $stt, $isAuth ? 'a' : 'p'];
                if (count($feed) > SCREEN_FEED * 4) {
                    $feed = array_slice($feed, -SCREEN_FEED);
                }
            }
        }
        $st['logs'][$log] = ['off' => ftell($h), 'size' => $size];
        fclose($h);
    }

    foreach ($st['ips'] as $ip => $b) { // умолкшие дольше окна уходят с экрана
        if ((int) $b['last'] < $since) {
            unset($st['ips'][$ip]);
        } elseif (($b['cc'] ?? null) === null || ($b['cc'] === '' && geo_ready() && empty($st['geo_seen']))) {
            $st['ips'][$ip]['cc'] = geo_cc($ip); // гео ищем один раз на адрес и запоминаем
        }
    }
    $st['geo_seen'] = geo_ready(); // базу поставили позже — один раз доопределим страны уже известным адресам
    if (count($st['ips']) > SCREEN_MAX_IPS) { // при массовой атаке не даём состоянию разрастись: оставляем самых активных
        uasort($st['ips'], function ($a, $b) {
            return (int) $b['hits'] <=> (int) $a['hits'];
        });
        $st['ips'] = array_slice($st['ips'], 0, SCREEN_MAX_IPS, true);
    }
    foreach ($st['logs'] as $log => $_) { // забытые журналы (сайт удалён) не копим
        if (!isset($seen[$log])) {
            unset($st['logs'][$log]);
        }
    }
    $minFrom = intdiv($since, 60);
    foreach ($st['min'] as $k => $_) {
        if ((int) $k < $minFrom) {
            unset($st['min'][$k]);
        }
    }
    $st['feed'] = array_values(array_filter(array_merge((array) $st['feed'], $feed), function ($f) use ($since) {
        return (int) $f[0] >= $since;
    }));
    usort($st['feed'], function ($a, $b) {
        return $a[0] <=> $b[0];
    });
    $st['feed'] = array_slice($st['feed'], -SCREEN_FEED);

    // Блокировки CrowdSec и fail2ban спрашиваем не на каждый опрос: это отдельные команды, им хватит раза в 20 секунд
    if ($now - (int) ($st['bans']['t'] ?? 0) >= SCREEN_BANS_TTL) {
        $list = [];
        foreach (array_merge(crowdsec_status()['bans'] ?? [], f2b_status()['bans'] ?? []) as $x) {
            $list[(string) ($x['ip'] ?? '')] = 1;
        }
        unset($list['']);
        $st['bans'] = ['t' => $now, 'list' => $list];
    }
    foreach ((array) $st['blocked'] as $t => $until) { // блокировки, поставленные с экрана: помним, пока действуют
        if ((int) $until < $now) {
            unset($st['blocked'][$t]);
        }
    }
    // «Дом» на карте — страна самого сервера: по первому внешнему адресу. Раз в час, либо когда появилась гео-база
    if (geo_ready() && ($now - (int) ($st['home']['t'] ?? 0) > 3600 || ($st['home']['cc'] ?? '') === '')) {
        $cc = '';
        foreach (screen_own_ips() as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                $cc = geo_cc($ip);
                break;
            }
        }
        $st['home'] = ['t' => $now, 'cc' => $cc];
    }
    screen_state_save($st);
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    $banned = (array) ($st['bans']['list'] ?? []);
    $own = array_keys((array) $st['blocked']);
    $isBlocked = function (string $ip) use ($banned, $own): bool {
        if (isset($banned[$ip])) {
            return true;
        }
        foreach ($own as $t) {
            if (screen_covers((string) $t, $ip)) {
                return true;
            }
        }
        return false;
    };

    $byCc = [];
    $rows = [];
    $tot = ['hits' => 0, 'probe' => 0, 'bad' => 0];
    $topIp = ['', 0, 'ok'];
    foreach ($st['ips'] as $ip => $b) {
        $ip = (string) $ip;
        [$label, $labelText] = screen_label($b);
        $hits = (int) $b['hits'];
        $tot['hits'] += $hits;
        $tot['probe'] += (int) $b['auth'] + (int) ($b['probe'] ?? 0);
        $tot['bad'] += $label !== 'ok' ? 1 : 0;
        if ($hits > $topIp[1]) {
            $topIp = [$ip, $hits, $label];
        }
        $cc = (string) ($b['cc'] ?? '');
        if ($cc !== '') {
            $byCc[$cc] = $byCc[$cc] ?? ['hits' => 0, 'bad' => 0, 'ips' => 0, 'top' => 'ok'];
            $byCc[$cc]['hits'] += $hits;
            $byCc[$cc]['ips']++;
            if ($label !== 'ok') {
                $byCc[$cc]['bad'] += $hits;
                $byCc[$cc]['top'] = $byCc[$cc]['top'] === 'ok' || $label === 'flood' ? $label : $byCc[$cc]['top'];
            }
        }
        $span = max(60, (int) $b['last'] - (int) $b['first']);
        $rows[] = ['ip' => $ip, 'cc' => $cc, 'hits' => $hits, 'rpm' => round($hits / ($span / 60), 1),
            'e4' => (int) $b['e4'], 'e5' => (int) $b['e5'], 'label' => $label, 'label_text' => $labelText,
            'sites' => array_slice(array_map('strval', array_keys((array) $b['sites'])), 0, 4), 'last' => (int) $b['last'],
            'score' => round(screen_score($b), 1), 'blocked' => $isBlocked($ip)];
    }
    usort($rows, function ($a, $b) {
        return [$b['label'] !== 'ok', $b['score']] <=> [$a['label'] !== 'ok', $a['score']];
    });

    $countries = [];
    foreach ($byCc as $cc => $v) {
        $countries[] = ['cc' => (string) $cc, 'hits' => $v['hits'], 'bad' => $v['bad'], 'ips' => $v['ips'], 'top' => $v['top']];
    }
    $series = []; // пятнадцать минут, от старой к текущей
    for ($k = intdiv($now, 60) - 14; $k <= intdiv($now, 60); $k++) {
        $series[] = $st['min'][(string) $k] ?? [0, 0];
    }
    $feedOut = [];
    foreach (array_slice($st['feed'], -14) as $f) {
        $feedOut[] = ['t' => (int) $f[0], 'ip' => (string) $f[1], 'cc' => (string) ($st['ips'][$f[1]]['cc'] ?? ''), 'site' => (string) $f[2],
            'm' => (string) $f[3], 'url' => (string) $f[4], 'st' => (int) $f[5], 'k' => (string) $f[6]];
    }

    return [
        'now' => $now,
        'window' => SCREEN_WINDOW,
        'geo_ready' => geo_ready(),
        'home' => (string) ($st['home']['cc'] ?? ''),
        'totals' => ['hits' => $tot['hits'], 'ips' => count($st['ips']), 'bad' => $tot['bad'], 'probe' => $tot['probe'],
            'blocked' => count($banned) + count($own)],
        'series' => $series,
        'countries' => $countries,
        'feed' => $feedOut,
        'rows' => array_slice($rows, 0, SCREEN_TOP),
        // Почти весь трафик с одного адреса, и ведёт он себя как обычный посетитель — в журнал, скорее всего, пишется
        // адрес CDN или прокси, а не клиента. При шквале с одного адреса подсказка не нужна: это атака.
        'cdn_hint' => ($tot['hits'] > 50 && $topIp[1] > $tot['hits'] * 0.6 && $topIp[2] === 'ok'),
    ];
}

/* ---------- Блокировка ---------- */

/** Блокирует адрес или подсеть: через CrowdSec, если он работает, иначе правилом файрвола. $client — адрес того, кто нажал кнопку. */
function screen_block(string $target, string $client = ''): void
{
    $target = trim($target);
    $isRange = strpos($target, '/') !== false;
    $ip = $isRange ? explode('/', $target, 2)[0] : $target;
    if ($isRange) {
        $mask = explode('/', $target, 2)[1];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || !ctype_digit($mask) || (int) $mask < 16 || (int) $mask > 32) {
            fail('Неверная подсеть. Допустимо от /16 до /32.');
        }
    } elseif (filter_var($target, FILTER_VALIDATE_IP) === false) {
        fail('Неверный адрес.');
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        fail('Это частный или служебный адрес. Блокировать его нельзя: так можно отрезать внутренние службы сервера.');
    }
    if ($client !== '' && screen_covers($target, $client)) {
        fail('Это ваш собственный адрес: с него вы сейчас открыли панель. Блокировка отрезала бы вас от сервера, поэтому она отменена.');
    }
    foreach (screen_own_ips() as $own) {
        if (screen_covers($target, $own)) {
            fail('Это адрес самого сервера. Блокировать его нельзя.');
        }
    }
    $cs = crowdsec_status();
    if (!empty($cs['active']) && which(['cscli'])) {
        $arg = $isRange ? ['-r', $target] : ['-i', $target];
        $rc = run(array_merge(['cscli', 'decisions', 'add'], $arg, ['-d', '4h', '-R', 'dewiar: экран']), $out);
        if ($rc !== 0) {
            fail("CrowdSec не принял блокировку:\n" . mb_substr(trim((string) $out), -300));
        }
        screen_remember_block($target, time() + 4 * 3600);
        echo "Заблокировано через CrowdSec на 4 часа: $target. Правило применится в течение нескольких секунд.\n";
        return;
    }
    if (!which(['ufw'])) {
        fail('На сервере нет ни CrowdSec, ни ufw: заблокировать нечем. Включите защиту в разделе «Безопасность».');
    }
    $rc = run(['ufw', 'insert', '1', 'deny', 'from', $target], $out);
    if ($rc !== 0) {
        // при пустом наборе правил ufw не знает позицию 1 — пробуем без неё
        $rc = run(['ufw', 'deny', 'from', $target], $out);
    }
    if ($rc !== 0) {
        fail("Файрвол не принял правило:\n" . mb_substr(trim((string) $out), -300));
    }
    screen_remember_block($target, time() + 30 * 86400);
    echo "Заблокировано правилом файрвола: $target. Снять можно в «Безопасность» → «Файрвол».\n";
}

/** Запоминает блокировку, поставленную с экрана, чтобы строка оставалась отмеченной и после следующего опроса. */
function screen_remember_block(string $target, int $until): void
{
    $lock = screen_lock();
    $st = screen_state_load();
    $st['blocked'][$target] = $until;
    screen_state_save($st);
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function screen_dispatch(string $cmd, array $argv): bool
{
    switch ($cmd) {
        case 'screen':
            echo json_encode(screen_scan(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return true;
        case 'screen-block':
            screen_block((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
            return true;
        case 'geo-install':
            geo_install();
            return true;
        case 'geo-build': // для выпуска и стенда: собрать базу из локального CSV (второй параметр — куда записать)
            $n = geo_build_from_csv((string) ($argv[2] ?? ''), (string) ($argv[3] ?? '') !== '' ? (string) $argv[3] : screen_dir() . '/geo-ip4.bin');
            echo "Собрано диапазонов: $n\n";
            return true;
    }
    return false;
}
