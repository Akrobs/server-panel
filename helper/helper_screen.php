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

/** Адрес из интернета, а не из локальной сети и не служебный. */
function screen_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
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
    if (!screen_public($ip)) {
        return ''; // у адресов локальной сети страны нет, что бы ни значилось в базе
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

/**
 * Запрос в поисках уязвимостей. Служебные файлы (.env, .git, wp-config…) посетителям не нужны никогда — это проба при
 * любом ответе. Архивы, копии и чужие папки бывают и законными (сайт сам раздаёт .zip), поэтому их считаем пробой,
 * только когда сервер ответил отказом: значит, файла нет и его искали наугад.
 */
function screen_is_probe(string $url, int $status): bool
{
    if ($url === LOG_JUNK) { // не запрос HTTP: обрывок TLS, чужой протокол — так проверяют, что слушает порт. 408 (клиент молчал) бывает и у обычного браузера
        return $status === 400;
    }
    if (preg_match('~(/\.env|/\.git|/\.aws|/\.ssh|/\.svn|wp-config|/boaform|eval-stdin)~i', $url)) {
        return true;
    }
    return $status >= 400 && preg_match('~(/vendor/|/cgi-bin|/shell|/backup|\.(bak|sql|old|zip|tar|gz|7z)$)~i', $url);
}

/** Ярлыки, которые считаются поводом посмотреть на адрес. Автоматические клиенты и свои адреса сюда не входят. */
const SCREEN_ATTACK = ['flood' => 2, 'brute' => 2, 'scan' => 2, 'heavy' => 1];

/** Какой ярлык повесить адресу по его поведению за окно. Это предположение, не точное знание. */
function screen_label(array $b): array
{
    $hits = max(1, (int) $b['hits']);
    $span = max(60, (int) $b['last'] - (int) $b['first']);
    $rpm = $hits / ($span / 60);
    $e4 = (int) $b['e4'] / $hits;
    $err = ((int) $b['e4'] + (int) $b['e5']) / $hits;
    $paths = count((array) $b['paths']);
    // WordPress на неверный пароль отвечает 200, поэтому много отправок формы входа — признак сам по себе
    if ((int) ($b['authp'] ?? 0) >= 8 || ((int) $b['auth'] >= 5 && $e4 > 0.3)) {
        return ['brute', 'подбор пароля'];
    }
    if ((int) ($b['probe'] ?? 0) >= 5 || ($paths >= 20 && $e4 > 0.4)) {
        return ['scan', 'поиск уязвимостей'];
    }
    // Шквал: от десяти запросов в секунду дольше двух минут, либо от двух в секунду, когда сервер на треть отвечает отказом.
    // Просто частые запросы без отказов — ещё не атака: так ходят программы-клиенты и собственные службы владельца.
    $long = (int) $b['last'] - (int) $b['first'] >= 120; // разовый всплеск на минуту — ещё не шквал
    if (($rpm >= 600 && $long) || ($rpm >= 120 && $err >= 0.3 && $hits >= 200)) {
        return ['flood', 'шквал запросов'];
    }
    if ($rpm >= 120) {
        return ['heavy', 'частые запросы'];
    }
    if ((int) $b['bot'] >= $hits * 0.7 && $hits >= 10) {
        return ['bot', 'программа-клиент'];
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
    $empty = ['v' => SCREEN_STATE_V, 'logs' => [], 'ips' => [], 'min' => [], 'feed' => [], 'smin' => [], 'bans' => ['t' => 0, 'list' => []], 'home' => ['t' => 0, 'cc' => '']];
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

/**
 * Замок на время разбора журналов: два опроса не должны дочитывать журнал одновременно и считать строки дважды.
 * Ждём его не дольше $wait секунд. Раньше ждали сколько угодно: один затянувшийся разбор выстраивал за собой очередь
 * опросов, они занимали все рабочие процессы панели, и панель переставала отвечать (0.41.0).
 */
function screen_lock(float $wait = 2.0)
{
    $h = @fopen(screen_dir() . '/screen.lock', 'c');
    if (!$h) {
        return null;
    }
    $until = microtime(true) + $wait;
    while (!flock($h, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $until) {
            fclose($h);
            return null;
        }
        usleep(100000);
    }
    return $h;
}

/** Последний готовый разбор: его получают те, кто пришёл, пока идёт чужой разбор, и те, кто пришёл сразу следом. */
function screen_last(string $site, int $maxAge): ?array
{
    $f = screen_dir() . '/screen-last.json';
    if (!is_file($f) || time() - (int) filemtime($f) > $maxAge) {
        return null;
    }
    $d = json_decode((string) @file_get_contents($f), true);
    return is_array($d) && (string) ($d['site'] ?? '') === $site ? $d : null;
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
 * План чтения журналов: какой файл к какому сайту относить и какие сайты экран увидеть не сможет.
 * Сайт может писать посещения в несколько файлов (по одному на блок server) — читаем все; может не писать вовсе,
 * писать в общий журнал сервера или делить файл с другим сайтом — тогда честно говорим, что данных по нему нет.
 */
function screen_log_plan(array $sites): array
{
    $http = nginx_http_logs();
    $std = function (string $fmt): bool {
        return $fmt === '' || $fmt === 'combined' || $fmt === 'main';
    };
    $common = []; // общие журналы сервера: сюда пишут сайты без своего журнала
    $httpOff = false;
    foreach ($http['targets'] as $t) {
        if ($t['to'] === 'off') {
            $httpOff = true;
        } elseif ($t['to'][0] === '/') {
            $common[$t['to']] = $t;
        }
    }
    $read = [];
    $info = [];
    foreach ($sites as $domain => $s) {
        $domain = (string) $domain;
        $blocks = (array) ($s['access_logs'] ?? []);
        $i = ['files' => [], 'gone' => [], 'flags' => [], 'shared' => '', 'conf' => []];
        foreach ($blocks as $targets) {
            // Несколько журналов одного уровня повторяют друг друга: берём один, по возможности в обычном формате
            $main = null;
            foreach ($targets as $t) {
                $i['conf'][] = $t['to'] . ($t['fmt'] !== '' ? ' ' . $t['fmt'] : '') . (!empty($t['gz']) ? ' gzip' : '') . (!empty($t['nested']) ? ' (location)' : '');
                if (empty($t['nested']) && $t['to'][0] === '/' && ($main === null || (!$std($main['fmt']) && $std($t['fmt'])))) {
                    $main = $t;
                }
            }
            foreach ($targets as $t) {
                $to = (string) $t['to'];
                if ($to[0] !== '/') {
                    if ($main === null) {
                        $i['flags'][$to] = 1; // off, other, inherit
                    }
                    continue;
                }
                if (empty($t['nested']) && $t !== $main) {
                    continue;
                }
                if (isset($common[$to])) {
                    $i['flags']['inherit'] = 1; // сайт сам направлен в общий журнал сервера
                } elseif (!is_file($to)) {
                    $i['gone'][$to] = 1;
                } elseif (isset($read[$to]) && $read[$to] !== $domain) {
                    $i['shared'] = $read[$to];
                } else {
                    $read[$to] = $domain;
                    $i['files'][$to] = ['fmt' => (string) $t['fmt'], 'gz' => !empty($t['gz'])];
                }
            }
        }
        $i['conf'] = array_values(array_unique($i['conf']));
        $info[$domain] = $i;
    }
    foreach ($common as $path => $_) {
        if (is_file($path) && !isset($read[$path])) {
            $read[$path] = '';
        }
    }
    return ['read' => $read, 'sites' => $info, 'http_off' => $httpOff, 'http' => $http['targets'], 'formats' => $http['formats']];
}

/** Журналы для чтения: файл => сайт ('' — общий журнал сервера). */
function screen_logs(array $sites): array
{
    return screen_log_plan($sites)['read'];
}

/**
 * Сайты, по которым экран ничего показать не может, и почему: сайт => [код, объяснение].
 * $seen — что известно о каждом файле: 'ok' — время последней разобранной строки, 'miss' — [когда, сколько строк не разобрано].
 * Ноль запросов у такого сайта — не «посетителей нет», а «нет данных», и владелец должен это видеть.
 */
function screen_blind(array $plan, array $seen, int $now): array
{
    $since = $now - SCREEN_WINDOW;
    $out = [];
    foreach ($plan['sites'] as $d => $i) {
        if ($i['files']) {
            $ok = 0;
            $miss = 0;
            $gz = false;
            foreach ($i['files'] as $f => $t) {
                $ok = max($ok, (int) ($seen[$f]['ok'] ?? 0));
                if ((int) ($seen[$f]['miss'][0] ?? 0) >= $since) {
                    $miss += (int) ($seen[$f]['miss'][1] ?? 0);
                }
                $gz = $gz || $t['gz'];
            }
            if ($ok >= $since) {
                continue; // запросы видим
            }
            if ($gz) {
                $out[$d] = ['gzip', 'журнал пишется сжатым, читать его на лету нельзя'];
            } elseif ($miss >= 3) {
                $out[$d] = ['format', 'журнал ведётся в своём формате, панель его пока не понимает'];
            }
            continue; // иначе запросов за окно действительно не было
        }
        if ($i['shared'] !== '') {
            $out[$d] = ['shared', 'журнал общий с сайтом ' . $i['shared'] . ', запросы показаны у него'];
        } elseif ($i['gone']) {
            $out[$d] = ['missing', 'файл журнала не найден'];
        } elseif (isset($i['flags']['off']) || (isset($i['flags']['inherit']) && $plan['http_off'])) {
            $out[$d] = ['off', 'журнал посещений выключен в настройках nginx (access_log off)'];
        } elseif (isset($i['flags']['other'])) {
            $out[$d] = ['other', 'журнал пишется не в файл или путь к нему задан переменной'];
        } elseif (isset($i['flags']['inherit'])) {
            $out[$d] = ['common', 'своего журнала нет, запросы пишутся в общий журнал сервера и видны только в общем счёте'];
        }
    }
    return $out;
}

/** Вид строки журнала без содержимого: буквы и цифры заменены, остаются только разделители. По нему виден формат. */
function screen_line_shape(string $line): string
{
    $s = mb_scrub(substr(rtrim($line), 0, 600), 'UTF-8');
    $s = (string) preg_replace('/\p{L}+/u', 'a', $s);
    $s = (string) preg_replace('/\d+/', '9', $s);
    return mb_substr($s, 0, 240);
}

/**
 * Один опрос: дочитывает новые строки журналов каждого сайта, обновляет накопительную картину за окно,
 * выбрасывает умолкшие адреса и отдаёт готовое для показа.
 */
function screen_scan(string $site = ''): array
{
    // Только что готовый разбор отдаём как есть: несколько открытых экранов не должны разбирать журналы наперегонки
    $fresh = screen_last($site, 2);
    if ($fresh !== null) {
        return $fresh;
    }
    $lock = screen_lock();
    if (!$lock) { // разбор уже идёт в другом опросе: не встаём в очередь, отдаём последнее готовое
        return screen_last($site, 120) ?? ['busy' => true];
    }
    $t0 = microtime(true);
    $now = time();
    $since = $now - SCREEN_WINDOW;
    $st = screen_state_load();
    $sites = load_sites(false);
    $seen = [];
    $feed = [];

    $plan = screen_log_plan($sites);
    $logs = $plan['read'];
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
        $okTs = (int) ($prev['ok'] ?? 0); // время последней понятой строки: по нему видно, читается ли журнал вообще
        $missN = 0;
        while (($line = fgets($h)) !== false) {
            if (!log_parse($line, $m) || filter_var($m[1], FILTER_VALIDATE_IP) === false) {
                $missN += trim($line) !== '' ? 1 : 0;
                continue;
            }
            $ts = log_time($m[2]);
            if ($ts > $okTs && $ts <= $now + 60) {
                $okTs = $ts;
            }
            if ($ts < $since || $ts > $now + 60) {
                continue;
            }
            $ip = $m[1];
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
            // Открыть страницу входа — не попытка входа: считаем отправку формы и отказы в доступе
            $isAuth = screen_is_auth($url) && ($m[3] === 'POST' || $stt === 401 || $stt === 403);
            $isProbe = !$isAuth && screen_is_probe($url, $stt);
            if ($isAuth) {
                $b['auth']++;
                $b['authp'] += $m[3] === 'POST' ? 1 : 0;
            } elseif ($isProbe) {
                $b['probe']++;
            }
            // Один вход — обычное дело. Событием считаем отказ во входе либо третью и следующие отправки формы подряд.
            $notable = $isProbe || ($isAuth && ($stt === 401 || $stt === 403 || $stt === 429 || (int) $b['authp'] >= 3));
            if ($notable && $isAuth) {
                $b['authx'] = (int) ($b['authx'] ?? 0) + 1;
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
            if ($domain !== '') { // то же по каждому сайту: для выбора сайта на экране
                $st['smin'][$domain][$mk] = $st['smin'][$domain][$mk] ?? [0, 0];
                $st['smin'][$domain][$mk][0]++;
                $st['smin'][$domain][$mk][1] += $notable ? 1 : 0;
            }
            if ($notable) {
                $st['min'][$mk][1]++;
                $feed[] = [$ts, $ip, $domain, $m[3], mb_substr(mb_scrub((string) strtok($url, '?'), 'UTF-8'), 0, 64), $stt, $isAuth ? 'a' : 'p'];
                if (count($feed) > SCREEN_FEED * 4) {
                    $feed = array_slice($feed, -SCREEN_FEED);
                }
            }
        }
        $miss = (array) ($prev['miss'] ?? [0, 0]);
        if ($missN > 0) { // непонятые строки копим в пределах окна: по ним отличаем «чужой формат» от «тишины»
            $miss = [$now, min(1000000, ((int) ($miss[0] ?? 0) >= $since ? (int) ($miss[1] ?? 0) : 0) + $missN)];
        }
        $st['logs'][$log] = ['off' => ftell($h), 'size' => $size, 'ok' => $okTs, 'miss' => $miss];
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
    foreach ((array) ($st['smin'] ?? []) as $d => $mins) {
        foreach ($mins as $k => $_) {
            if ((int) $k < $minFrom) {
                unset($st['smin'][$d][$k]);
            }
        }
        if (!$st['smin'][$d]) {
            unset($st['smin'][$d]);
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
    $blocks = screen_blocks_expire(); // блокировки, поставленные с экрана: истёкшие снимаются сами
    // «Дом» на карте — страна самого сервера. Сначала по его внешнему адресу; если сервер стоит за роутером и знает
    // только локальный адрес — по адресу, на который указывает самый посещаемый сайт. Не чаще раза в час.
    $homeAge = $now - (int) ($st['home']['t'] ?? 0);
    if (geo_ready() && $homeAge > 3600) {
        $cc = '';
        foreach (screen_own_ips() as $ip) {
            if (strpos($ip, ':') === false && screen_public($ip)) {
                $cc = geo_cc($ip);
                break;
            }
        }
        if ($cc === '') {
            $bySite = [];
            foreach ($st['ips'] as $b) {
                foreach ((array) $b['sites'] as $d => $_) {
                    $bySite[$d] = ($bySite[$d] ?? 0) + 1;
                }
            }
            arsort($bySite);
            foreach (array_slice(array_keys($bySite), 0, 3) as $d) {
                // с пределом времени: обычный запрос имени при неисправном DNS может висеть десятки секунд
                run(['timeout', '2', 'getent', 'ahostsv4', (string) $d], $dns);
                $ip = (string) strtok(trim((string) $dns), " \t\n");
                if (filter_var($ip, FILTER_VALIDATE_IP) !== false && screen_public($ip)) {
                    $cc = geo_cc($ip);
                    break;
                }
            }
        }
        $st['home'] = ['t' => $now, 'cc' => $cc];
    }
    $blind = screen_blind($plan, (array) $st['logs'], $now);
    screen_state_save($st);
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    $banned = (array) ($st['bans']['list'] ?? []);
    $own = array_keys($blocks);
    // Чем закрыт адрес: '' — открыт, строка — наша блокировка (её можно снять с экрана), true — блокировка CrowdSec или fail2ban
    $isBlocked = function (string $ip) use ($banned, $own) {
        foreach ($own as $t) {
            if (screen_covers((string) $t, $ip)) {
                return (string) $t;
            }
        }
        return isset($banned[$ip]) ? true : '';
    };

    $byCc = [];
    $rows = [];
    $tot = ['hits' => 0, 'probe' => 0, 'bad' => 0, 'attack' => 0];
    $trust = screen_trust_list();
    $topIp = ['', 0, 'ok'];
    $perSite = []; // сайт → [источников, из них подозрительных]
    $shown = 0;
    foreach ($st['ips'] as $ip => $b) {
        $ip = (string) $ip;
        [$label, $labelText] = screen_label($b);
        if (!screen_public($ip)) {
            [$label, $labelText] = ['local', 'локальная сеть']; // сам сервер, роутер, соседние машины: проверки панели и внутренние службы
        } elseif (screen_trusted($ip, $trust)) {
            [$label, $labelText] = ['trust', 'свой адрес']; // владелец отметил адрес своим: в тревогу он не попадает
        }
        $rank = SCREEN_ATTACK[$label] ?? 0;
        foreach ((array) $b['sites'] as $d => $_) {
            $perSite[$d] = $perSite[$d] ?? [0, 0];
            $perSite[$d][0]++;
            $perSite[$d][1] += $rank > 0 ? 1 : 0;
        }
        if ($site !== '' && !isset($b['sites'][$site])) {
            continue; // выбран сайт: показываем только тех, кто к нему обращался
        }
        $shown++;
        $hits = (int) $b['hits'];
        $tot['hits'] += $hits;
        $tot['probe'] += (int) ($b['authx'] ?? 0) + (int) ($b['probe'] ?? 0);
        $tot['bad'] += $rank > 0 ? 1 : 0;
        $tot['attack'] += $rank > 1 ? 1 : 0;
        if ($hits > $topIp[1]) {
            $topIp = [$ip, $hits, $label];
        }
        $cc = (string) ($b['cc'] ?? '');
        if ($cc !== '') {
            $byCc[$cc] = $byCc[$cc] ?? ['hits' => 0, 'bad' => 0, 'ips' => 0, 'top' => 0];
            $byCc[$cc]['hits'] += $hits;
            $byCc[$cc]['ips']++;
            if ($rank > 0) {
                $byCc[$cc]['bad'] += $hits;
                $byCc[$cc]['top'] = max($byCc[$cc]['top'], $rank); // 2 — атака, 1 — частые запросы
            }
        }
        $span = max(60, (int) $b['last'] - (int) $b['first']);
        $rows[] = ['ip' => $ip, 'cc' => $cc, 'hits' => $hits, 'rpm' => round($hits / ($span / 60), 1),
            'e4' => (int) $b['e4'], 'e5' => (int) $b['e5'], 'label' => $label, 'label_text' => $labelText,
            'sites' => array_slice(array_map('strval', array_keys((array) $b['sites'])), 0, 4), 'last' => (int) $b['last'],
            'score' => round(screen_score($b), 1), 'blocked' => $isBlocked($ip) !== '', 'unblock' => is_string($isBlocked($ip)) ? $isBlocked($ip) : '', 'rank' => $rank];
    }
    usort($rows, function ($a, $b) {
        return [$b['rank'], $b['score']] <=> [$a['rank'], $a['score']];
    });

    $countries = [];
    foreach ($byCc as $cc => $v) {
        $countries[] = ['cc' => (string) $cc, 'hits' => $v['hits'], 'bad' => $v['bad'], 'ips' => $v['ips'], 'top' => $v['top']];
    }
    // Список сайтов для выбора: сколько запросов и источников у каждого за окно. Сайты без запросов тоже в списке.
    $siteHits = function (string $d) use ($st): int {
        return (int) array_sum(array_column((array) ($st['smin'][$d] ?? []), 0));
    };
    $sitesOut = [];
    foreach (array_unique(array_merge(array_map('strval', array_keys($sites)), array_map('strval', array_keys($perSite)))) as $d) {
        $sitesOut[] = ['d' => $d, 'hits' => $siteHits($d), 'ips' => $perSite[$d][0] ?? 0, 'bad' => $perSite[$d][1] ?? 0, 'log' => (string) ($blind[$d][0] ?? '')];
    }
    usort($sitesOut, function ($a, $b) {
        return [$b['hits'], $a['d']] <=> [$a['hits'], $b['d']];
    });
    $series = []; // пятнадцать минут, от старой к текущей
    for ($k = intdiv($now, 60) - 14; $k <= intdiv($now, 60); $k++) {
        $series[] = ($site !== '' ? ($st['smin'][$site][(string) $k] ?? null) : ($st['min'][(string) $k] ?? null)) ?? [0, 0];
    }
    $feedOut = [];
    $feedSrc = $site === '' ? $st['feed'] : array_values(array_filter($st['feed'], function ($f) use ($site) {
        return (string) $f[2] === $site;
    }));
    foreach (array_slice($feedSrc, -14) as $f) {
        $feedOut[] = ['t' => (int) $f[0], 'ip' => (string) $f[1], 'cc' => (string) ($st['ips'][$f[1]]['cc'] ?? ''), 'site' => (string) $f[2],
            'm' => (string) $f[3], 'url' => (string) $f[4], 'st' => (int) $f[5], 'k' => (string) $f[6]];
    }

    $result = [
        'now' => $now,
        'took_ms' => (int) round((microtime(true) - $t0) * 1000), // сколько занял разбор: видно в выгрузке, если экран начнёт тормозить
        'window' => SCREEN_WINDOW,
        'geo_ready' => geo_ready(),
        'home' => (string) ($st['home']['cc'] ?? ''),
        'site' => $site,
        'sites' => $sitesOut,
        // Сайты, по которым данных нет (журнал выключен, общий, в чужом формате): ноль у них — не «тишина»
        'blind' => array_map(function ($d, $v) {
            return ['d' => (string) $d, 'code' => $v[0], 'why' => $v[1]];
        }, array_keys($blind), array_values($blind)),
        // запросы считаем по поминутным счётчикам: у адресов счёт копится дольше окна и завышал бы итог
        'totals' => ['hits' => $site !== '' ? $siteHits($site) : (int) array_sum(array_column($st['min'], 0)), 'ips' => $shown, 'bad' => $tot['bad'], 'attack' => $tot['attack'], 'probe' => $tot['probe'],
            'blocked' => count($banned) + count($own)],
        'blocks' => array_map(function ($t, $v) {
            return ['target' => (string) $t, 'until' => (int) $v['until'], 'at' => (int) $v['at'], 'via' => (string) $v['via']];
        }, array_keys($blocks), array_values($blocks)),
        'series' => $series,
        'countries' => $countries,
        'feed' => $feedOut,
        'rows' => array_slice($rows, 0, SCREEN_TOP),
        // Почти весь трафик с одного адреса, и ведёт он себя как обычный посетитель — в журнал, скорее всего, пишется
        // адрес CDN или прокси, а не клиента. При шквале с одного адреса подсказка не нужна: это атака.
        'cdn_hint' => ($tot['hits'] > 50 && $topIp[1] > $tot['hits'] * 0.6 && $topIp[2] === 'ok'),
    ];
    $f = screen_dir() . '/screen-last.json'; // готовый разбор — тем, кто придёт в ближайшие секунды или пока идёт следующий разбор
    @file_put_contents($f . '.tmp', json_encode($result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    @chmod($f . '.tmp', 0600);
    @rename($f . '.tmp', $f);
    return $result;
}

/* ---------- Выгрузка для разбора ---------- */

/**
 * Сводка за окно наблюдения — чтобы разработчик мог подстроить правила оценки под настоящий трафик.
 * Это не журнал: в файле счётчики по источникам, самые частые программы-клиенты и адреса страниц.
 * У адресов посетителей скрыто последнее число, параметры запросов (всё после «?») отброшены.
 */
function screen_export(): array
{
    $now = time();
    $since = $now - SCREEN_WINDOW;
    $ips = [];
    $uaAll = [];
    $pathAll = [];
    $lines = 0;
    $plan = screen_log_plan(load_sites(false));
    $seen = []; // по каждому файлу: сколько строк понято и не понято — чтобы было видно, почему у сайта нет данных
    foreach ($plan['read'] as $log => $domain) {
        $h = @fopen($log, 'rb');
        if (!$h) {
            continue;
        }
        $size = (int) filesize($log);
        if ($size > SCREEN_MAX_READ * 2) {
            fseek($h, $size - SCREEN_MAX_READ * 2);
            fgets($h);
        }
        $seen[$log] = ['ok' => 0, 'miss' => [$now, 0], 'in' => 0, 'shape' => ''];
        while (($line = fgets($h)) !== false) {
            if (!log_parse($line, $m) || filter_var($m[1], FILTER_VALIDATE_IP) === false) {
                if (trim($line) !== '') {
                    $seen[$log]['miss'][1]++;
                    $seen[$log]['shape'] = $line;
                }
                continue;
            }
            $ts = log_time($m[2]);
            if ($ts <= $now + 60) {
                $seen[$log]['ok'] = max($seen[$log]['ok'], $ts);
            }
            if ($ts < $since || $ts > $now + 60) {
                continue;
            }
            $seen[$log]['in']++;
            $lines++;
            $ip = $m[1];
            $stt = (int) $m[5];
            $path = mb_substr(mb_scrub((string) strtok((string) $m[4], '?'), 'UTF-8'), 0, 90);
            $ua = mb_substr(mb_scrub((string) ($m[8] ?? ''), 'UTF-8'), 0, 140);
            $b = $ips[$ip] ?? ['hits' => 0, 'e4' => 0, 'e5' => 0, 'bot' => 0, 'auth' => 0, 'authp' => 0, 'probe' => 0, 'paths' => [], 'sites' => [], 'first' => $ts, 'last' => $ts, 'ua' => [], 'req' => []];
            $b['hits']++;
            $b['first'] = min($b['first'], $ts);
            $b['last'] = max($b['last'], $ts);
            if ($stt >= 500) {
                $b['e5']++;
            } elseif ($stt >= 400) {
                $b['e4']++;
            }
            if ($ua !== '' && preg_match(BOT_RE, $ua)) {
                $b['bot']++;
            }
            $isAuth = screen_is_auth($path) && ($m[3] === 'POST' || $stt === 401 || $stt === 403);
            if ($isAuth) {
                $b['auth']++;
                $b['authp'] += $m[3] === 'POST' ? 1 : 0;
            } elseif (screen_is_probe($path, $stt)) {
                $b['probe']++;
            }
            if (count($b['paths']) < 24) {
                $b['paths'][$path] = 1;
            }
            if ($domain !== '') {
                $b['sites'][$domain] = 1;
            }
            $rk = $m[3] . ' ' . $path . ' ' . $stt;
            if (isset($b['ua'][$ua]) || count($b['ua']) < 4) {
                $b['ua'][$ua] = ($b['ua'][$ua] ?? 0) + 1;
            }
            if (isset($b['req'][$rk]) || count($b['req']) < 12) {
                $b['req'][$rk] = ($b['req'][$rk] ?? 0) + 1;
            }
            $ips[$ip] = $b;
            if (isset($uaAll[$ua]) || count($uaAll) < 400) {
                $uaAll[$ua] = ($uaAll[$ua] ?? 0) + 1;
            }
            if (isset($pathAll[$rk]) || count($pathAll) < 800) {
                $pathAll[$rk] = ($pathAll[$rk] ?? 0) + 1;
            }
        }
        fclose($h);
    }
    // Журналы по сайтам: откуда экран берёт данные и где их нет. Содержимого строк здесь нет — только счётчики и вид строки.
    $blind = screen_blind($plan, $seen, $now);
    $fileInfo = function (string $f, array $t) use ($seen, $now) {
        $x = $seen[$f] ?? null;
        return ['file' => $f, 'format' => $t['fmt'] !== '' ? $t['fmt'] : 'combined', 'bytes' => (int) @filesize($f), 'written_seconds_ago' => $now - (int) @filemtime($f),
            'lines_understood_in_window' => (int) ($x['in'] ?? 0), 'lines_not_understood' => (int) ($x['miss'][1] ?? 0),
            'last_understood_seconds_ago' => !empty($x['ok']) ? $now - (int) $x['ok'] : null,
            'not_understood_looks_like' => ($x['shape'] ?? '') !== '' ? screen_line_shape((string) $x['shape']) : null];
    };
    $logsOut = [];
    $usedFmt = [];
    foreach ($plan['sites'] as $d => $i) {
        $files = [];
        foreach ($i['files'] as $f => $t) {
            $files[] = $fileInfo((string) $f, $t);
            $usedFmt[$t['fmt']] = 1;
        }
        $logsOut[] = ['site' => (string) $d, 'no_data' => isset($blind[$d]) ? $blind[$d][0] : null, 'reason' => $blind[$d][1] ?? null,
            'nginx' => $i['conf'], 'files' => $files, 'missing_files' => array_keys($i['gone']), 'shared_with' => $i['shared'] !== '' ? $i['shared'] : null];
    }
    $serverLog = [];
    foreach ($plan['read'] as $f => $domain) {
        if ($domain === '') {
            $serverLog[] = $fileInfo((string) $f, ['fmt' => '', 'gz' => false]);
        }
    }
    foreach ($plan['http'] as $t) {
        $usedFmt[$t['fmt']] = 1;
    }
    $trust = screen_trust_list();
    $labels = [];
    $src = [];
    foreach ($ips as $ip => $b) {
        $ip = (string) $ip;
        [$label] = !screen_public($ip) ? ['local'] : (screen_trusted($ip, $trust) ? ['trust'] : screen_label($b));
        $labels[$label] = ($labels[$label] ?? 0) + 1;
        $span = max(60, $b['last'] - $b['first']);
        arsort($b['ua']);
        arsort($b['req']);
        $src[] = ['ip' => preg_replace('/(\.\d+|:[0-9a-f]*)$/i', '.x', $ip), 'cc' => geo_cc($ip), 'label' => $label, 'rank' => SCREEN_ATTACK[$label] ?? 0,
            'hits' => $b['hits'], 'rpm' => round($b['hits'] / ($span / 60), 1), 'seconds' => $b['last'] - $b['first'], 'e4' => $b['e4'], 'e5' => $b['e5'],
            'bot_ua' => $b['bot'], 'auth' => $b['auth'], 'auth_post' => $b['authp'], 'probe' => $b['probe'], 'paths' => count($b['paths']) . (count($b['paths']) >= 24 ? '+' : ''),
            'sites' => array_keys($b['sites']), 'ua' => $b['ua'], 'requests' => $b['req']];
    }
    usort($src, function ($a, $b) {
        return [$b['rank'], $b['hits']] <=> [$a['rank'], $a['hits']];
    });
    arsort($uaAll);
    arsort($pathAll);
    $uaTop = [];
    foreach (array_slice($uaAll, 0, 60, true) as $ua => $n) {
        $uaTop[] = ['ua' => (string) $ua, 'hits' => $n, 'counted_as_bot' => $ua !== '' && (bool) preg_match(BOT_RE, (string) $ua)];
    }
    return ['what' => 'Dewiar Server Panel: сводка «Экрана» для настройки правил. Не журнал: адреса посетителей без последнего числа, запросы без параметров.',
        'panel' => trim((string) @file_get_contents('/opt/dewiar-panel/VERSION')), 'made' => date('c', $now), 'window_seconds' => SCREEN_WINDOW,
        'rules' => ['flood' => 'от 600 запросов в минуту, либо от 120 при доле отказов от 30%', 'heavy' => 'от 120 запросов в минуту', 'brute' => 'от 8 отправок формы входа, либо от 5 обращений ко входу при доле отказов 4xx от 30%',
            'scan' => 'от 5 проб, либо от 20 разных путей при доле 4xx от 40%', 'bot' => 'от 70% запросов с признаком программы в User-Agent и от 10 запросов', 'bot_re' => BOT_RE],
        'last_scan_ms' => (int) (screen_last('', 3600)['took_ms'] ?? -1),
        'totals' => ['requests' => $lines, 'sources' => count($ips), 'by_label' => $labels, 'trusted_entries' => count($trust), 'geo_ready' => geo_ready()],
        'logs' => ['sites' => $logsOut, 'server_log' => $serverLog, 'http_level' => array_map(function ($t) {
            return $t['to'] . ($t['fmt'] !== '' ? ' ' . $t['fmt'] : '');
        }, $plan['http']), 'formats' => array_intersect_key($plan['formats'], $usedFmt)],
        'sources' => array_slice($src, 0, 250), 'user_agents' => $uaTop, 'requests' => array_slice($pathAll, 0, 80, true)];
}

/* ---------- Подробности об одном источнике ---------- */

/**
 * Что делал один адрес за последний час: какие страницы запрашивал, какой программой, какие получал ответы.
 * Нужно, чтобы решение о блокировке принималось по фактам, а не по одному ярлыку.
 */
function screen_detail(string $ip): array
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        fail('Неверный адрес.');
    }
    $now = time();
    $since = $now - 3600; // смотрим за час, а не за окно экрана: всплеск мог закончиться, а строка ещё на экране
    $req = [];
    $ua = [];
    $codes = [];
    $perMin = [];
    $hits = 0;
    $first = 0;
    $last = 0;
    foreach (screen_logs(load_sites(false)) as $log => $domain) {
        $h = @fopen($log, 'rb');
        if (!$h) {
            continue;
        }
        $size = (int) filesize($log);
        if ($size > SCREEN_MAX_READ * 2) {
            fseek($h, $size - SCREEN_MAX_READ * 2);
            fgets($h);
        }
        $prefix = $ip . ' ';
        while (($line = fgets($h)) !== false) {
            if (strncmp($line, $prefix, strlen($prefix)) !== 0 || !log_parse($line, $m)) {
                continue; // чужие строки отсеиваем до разбора: так быстрее на больших журналах
            }
            $ts = log_time($m[2]);
            if ($ts < $since || $ts > $now + 60) {
                continue;
            }
            $hits++;
            $first = $first === 0 ? $ts : min($first, $ts);
            $last = max($last, $ts);
            $stt = (int) $m[5];
            $k = $m[3] . ' ' . mb_substr(mb_scrub((string) strtok((string) $m[4], '?'), 'UTF-8'), 0, 90) . "\t" . $stt . "\t" . $domain;
            if (isset($req[$k]) || count($req) < 300) {
                $req[$k] = ($req[$k] ?? 0) + 1;
            }
            $u = mb_substr(mb_scrub((string) ($m[8] ?? ''), 'UTF-8'), 0, 120);
            if (isset($ua[$u]) || count($ua) < 50) {
                $ua[$u] = ($ua[$u] ?? 0) + 1;
            }
            $c = (string) intdiv($stt, 100);
            $codes[$c] = ($codes[$c] ?? 0) + 1;
            $mk = intdiv($ts, 60);
            $perMin[$mk] = ($perMin[$mk] ?? 0) + 1;
        }
        fclose($h);
    }
    arsort($req);
    arsort($ua);
    $reqOut = [];
    foreach (array_slice($req, 0, 8, true) as $k => $n) {
        [$what, $stt, $d] = explode("\t", (string) $k);
        $reqOut[] = ['what' => $what, 'st' => (int) $stt, 'site' => $d, 'n' => $n];
    }
    $uaOut = [];
    foreach (array_slice($ua, 0, 3, true) as $u => $n) {
        $uaOut[] = ['ua' => (string) $u, 'n' => $n];
    }
    return ['ip' => $ip, 'hits' => $hits, 'first' => $first, 'last' => $last, 'kinds' => count($req), 'peak' => $perMin ? max($perMin) : 0, 'peak_at' => $perMin ? (int) array_search(max($perMin), $perMin) * 60 : 0, 'minutes' => count($perMin),
        'codes' => $codes, 'requests' => $reqOut, 'ua' => $uaOut];
}

/* ---------- Свои адреса ---------- */

/** Адреса и подсети, которые владелец отметил своими: собственные службы, офис, проверенные клиенты. */
function screen_trust_list(): array
{
    $l = json_decode((string) @file_get_contents(screen_dir() . '/screen-trust.json'), true);
    return is_array($l) ? array_values(array_filter($l, 'is_string')) : [];
}

function screen_trusted(string $ip, array $list): bool
{
    foreach ($list as $t) {
        if (screen_covers($t, $ip)) {
            return true;
        }
    }
    return false;
}

/** Отмечает адрес своим или снимает отметку. */
function screen_trust(string $ip, bool $on): void
{
    $ip = trim($ip);
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        fail('Неверный адрес.');
    }
    $l = array_values(array_diff(screen_trust_list(), [$ip]));
    if ($on) {
        if (count($l) >= 500) {
            fail('В списке своих адресов уже 500 записей. Уберите лишние.');
        }
        $l[] = $ip;
    }
    $f = screen_dir() . '/screen-trust.json';
    file_put_contents($f, json_encode($l), LOCK_EX);
    @chmod($f, 0600);
    echo $on ? "Адрес $ip отмечен как свой: в тревогу и в число подозрительных он больше не попадает.\n" : "Отметка «свой» с адреса $ip снята.\n";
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
        screen_remember_block($target, 'crowdsec');
        echo "Заблокировано на 4 часа: $target. Блокировка снимется сама; снять раньше можно на «Экране», вкладка «Заблокированные».\n";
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
    screen_remember_block($target, 'ufw');
    echo "Заблокировано на 4 часа: $target. Блокировка снимется сама; снять раньше можно на «Экране», вкладка «Заблокированные».\n";
}

/*
 * Блокировки с экрана всегда временные: SCREEN_BLOCK_HOURS часов. Список лежит отдельным файлом, а не в состоянии
 * разбора: состояние сбрасывается при смене формата, а про блокировку забывать нельзя — иначе её некому будет снять.
 */
const SCREEN_BLOCK_HOURS = 4;

function screen_blocks(): array
{
    $l = json_decode((string) @file_get_contents(screen_dir() . '/screen-blocks.json'), true);
    $out = [];
    foreach (is_array($l) ? $l : [] as $t => $v) {
        if (is_array($v) && isset($v['until'])) {
            $out[(string) $t] = ['until' => (int) $v['until'], 'at' => (int) ($v['at'] ?? 0), 'via' => (string) ($v['via'] ?? '')];
        }
    }
    return $out;
}

function screen_blocks_save(array $l): void
{
    $f = screen_dir() . '/screen-blocks.json';
    file_put_contents($f, json_encode($l), LOCK_EX);
    @chmod($f, 0600);
}

function screen_remember_block(string $target, string $via): void
{
    $l = screen_blocks();
    $l[$target] = ['until' => time() + SCREEN_BLOCK_HOURS * 3600, 'at' => time(), 'via' => $via];
    screen_blocks_save($l);
}

/** Снимает само правило. CrowdSec убирает своё решение, файрвол — запрещающее правило. */
function screen_lift(string $target, string $via): bool
{
    if ($via === 'crowdsec' && which(['cscli'])) {
        return run(array_merge(['cscli', 'decisions', 'delete'], strpos($target, '/') !== false ? ['-r', $target] : ['-i', $target]), $out) === 0;
    }
    if ($via === 'ufw' && which(['ufw'])) {
        return run(['ufw', '--force', 'delete', 'deny', 'from', $target], $out) === 0;
    }
    return false;
}

/** Снимает истёкшие блокировки и возвращает действующие. Вызывается при каждом опросе экрана и раз в 5 минут по таймеру. */
function screen_blocks_expire(): array
{
    $l = screen_blocks();
    $changed = false;
    foreach ($l as $t => $v) {
        if ($v['until'] <= time()) {
            if ($v['via'] === 'ufw') {
                screen_lift((string) $t, 'ufw'); // решение CrowdSec истекает само, правило файрвола надо убрать
            }
            unset($l[$t]);
            $changed = true;
        }
    }
    if ($changed) {
        screen_blocks_save($l);
    }
    return $l;
}

/** Разблокировать адрес или подсеть, заблокированные с экрана. */
function screen_unblock(string $target): void
{
    $target = trim($target);
    $l = screen_blocks();
    if (!isset($l[$target])) {
        fail('Такой блокировки в списке экрана нет: возможно, она уже истекла. Блокировки CrowdSec и fail2ban снимаются в разделе «Безопасность».');
    }
    if (!screen_lift($target, $l[$target]['via'])) {
        fail('Не удалось снять правило. Проверьте его в разделе «Безопасность» → «Файрвол».');
    }
    unset($l[$target]);
    screen_blocks_save($l);
    echo "Разблокировано: $target. Адрес снова может обращаться к сайтам.\n";
}

function screen_dispatch(string $cmd, array $argv): bool
{
    switch ($cmd) {
        case 'screen':
            $site = strtolower((string) ($argv[2] ?? '')); // необязательный сайт: экран показывает только его
            echo json_encode(screen_scan(preg_match('/^[a-z0-9.-]{1,253}$/', $site) ? $site : ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            return true;
        case 'screen-block':
            screen_block((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
            return true;
        case 'screen-detail':
            echo json_encode(screen_detail((string) ($argv[2] ?? '')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            return true;
        case 'screen-unblock':
            screen_unblock((string) ($argv[2] ?? ''));
            return true;
        case 'screen-export':
            echo json_encode(screen_export(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT), "\n";
            return true;
        case 'screen-trust':
            screen_trust((string) ($argv[2] ?? ''), true);
            return true;
        case 'screen-untrust':
            screen_trust((string) ($argv[2] ?? ''), false);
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
