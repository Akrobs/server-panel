<?php
/**
 * Dewiar Server Panel — слепок сервера.
 *
 * Слепок — один файл, в котором всё, что создано в панели: сайты (описание, настройки nginx, файлы), базы данных
 * и их пользователи, сертификаты, FTP-учётные записи, задания планировщика, настройки оповещений и ИИ, пользователи панели.
 * На новом сервере со свежей панелью слепок разворачивается обратно: получается тот же сервер.
 *
 * Правила, от которых нельзя отступать:
 *  - снятие слепка только читает сервер;
 *  - разворачивание ничего не перезаписывает: сайт, база или учётная запись, которые уже есть, пропускаются с пометкой;
 *  - файл зашифрован паролем: в нём пароли баз, ключи сертификатов и токены. Без пароля его не прочитать и не развернуть;
 *  - сайты, созданные не в панели, в слепок не входят: их устройство панель не знает и повторить не сможет.
 *
 * Формат: tar → gzip → AES-256 (openssl, PBKDF2). Первым в архиве лежит каталог _dwr с описанием и мелкими файлами,
 * дальше каталоги сайтов как есть. Поэтому описание читается сразу, без распаковки всего файла.
 */

const SNAP_RE = '/^dewiar-slepok-[A-Za-z0-9._-]{1,90}\.dwrs$/';
const SNAP_FORMAT = 1;
const SNAP_SETTINGS = ['alerts.json', 'ai.json', 'checks.json']; // настройки панели, которые переносятся как есть

function snap_dir(): string
{
    $d = DUMP_DIR . '/snapshots';
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    return $d;
}

function snap_path(string $name): string
{
    if (!preg_match(SNAP_RE, $name) || !is_file(snap_dir() . "/$name")) {
        fail('Слепок не найден.');
    }
    return snap_dir() . "/$name";
}

/** Пароль слепка: не короче 10 знаков. Попадает в openssl через переменную окружения, в командной строке его нет. */
function snap_pass_check(string $pass): void
{
    if (mb_strlen($pass) < 10) {
        fail('Пароль слепка должен быть не короче 10 знаков: в файле пароли баз, ключи сертификатов и токены.');
    }
    if (strlen($pass) > 200 || preg_match('/[\x00-\x1f]/', $pass)) {
        fail('В пароле слепка есть недопустимые знаки.');
    }
}

/** Команда в оболочке с паролем в окружении. Возвращает код; $out — вывод. */
function snap_sh(string $script, string $pass, ?string &$out = null): int
{
    $p = @proc_open(['/bin/bash', '-c', 'set -o pipefail; ' . $script], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null,
        ['PATH' => (string) getenv('PATH'), 'DWR_SNAP_PASS' => $pass, 'HOME' => '/root', 'LC_ALL' => 'C']);
    if (!is_resource($p)) {
        $out = 'не удалось запустить оболочку';
        return 127;
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return proc_close($p);
}

const SNAP_ENC = 'openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -md sha256 -salt -pass env:DWR_SNAP_PASS';

/* ---------- Ход долгой работы: журнал и состояние ---------- */

function snap_log(string $line): void
{
    // Время пишем числом: часовой пояс сервера и человека могут не совпадать, страница покажет время по часам человека
    @file_put_contents(snap_dir() . '/job.log', time() . "\t" . $line . "\n", FILE_APPEND);
}

function snap_state(?array $set = null): array
{
    $f = snap_dir() . '/job.json';
    $st = json_decode((string) @file_get_contents($f), true);
    $st = is_array($st) ? $st : [];
    if ($set !== null) {
        $st = $set + $st;
        @file_put_contents($f, json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @chmod($f, 0600);
    }
    return $st;
}

/** Работа идёт, если состояние «running» и процесс жив. Упавшую без отметки считаем сорванной. */
function snap_busy(): bool
{
    $st = snap_state();
    if (($st['state'] ?? '') !== 'running') {
        return false;
    }
    $pid = (int) ($st['pid'] ?? 0);
    if ($pid > 0 && @file_exists("/proc/$pid")) {
        return true;
    }
    if ($pid === 0 && time() - (int) ($st['started'] ?? 0) < 60) {
        return true; // только что запущена, процесс ещё не отметился
    }
    snap_state(['state' => 'failed', 'error' => 'Работа прервалась: процесс остановлен (перезагрузка сервера или нехватка памяти).', 'finished' => time()]);
    return false;
}

/** Запуск работы в фоне: она может идти минуты, окно панели её не держит. Пароль передаётся файлом, который работа сразу удаляет. */
function snap_start(string $kind, array $opt): void
{
    if (snap_busy()) {
        fail('Сейчас уже идёт работа со слепком. Дождитесь её окончания.');
    }
    $id = bin2hex(random_bytes(6));
    $job = snap_dir() . "/job-$id.in";
    file_put_contents($job, json_encode(['kind' => $kind] + $opt));
    chmod($job, 0600);
    @unlink(snap_dir() . '/job.log');
    snap_state(['id' => $id, 'kind' => $kind, 'state' => 'running', 'started' => time(), 'finished' => 0, 'pid' => 0, 'error' => '', 'file' => (string) ($opt['file'] ?? ''), 'report' => null]);
    $self = is_file('/usr/local/sbin/dewiar-helper') ? ['/usr/local/sbin/dewiar-helper'] : [PHP_BINARY, $_SERVER['SCRIPT_FILENAME']];
    $rc = which(['systemd-run']) ? run(array_merge(['systemd-run', '--no-block', '--collect', '--unit', "dewiar-snap-$id"], $self, ['snapshot-job', $id]), $o) : 1;
    if ($rc !== 0) { // без systemd (контейнер): обычный фоновый процесс
        run(['sh', '-c', 'nohup ' . implode(' ', array_map('escapeshellarg', array_merge($self, ['snapshot-job', $id]))) . ' >/dev/null 2>&1 &'], $o);
    }
    echo $kind === 'make' ? "Снятие слепка запущено.\n" : "Разворачивание слепка запущено.\n";
}

function snap_job(string $id): void
{
    $job = snap_dir() . "/job-$id.in";
    if (!preg_match('/^[a-f0-9]{12}$/', $id) || !is_file($job)) {
        fail('Работа не найдена.');
    }
    $in = json_decode((string) file_get_contents($job), true) ?: [];
    unlink($job); // в файле пароль: на диске он больше не нужен
    @set_time_limit(0);
    ignore_user_abort(true);
    snap_state(['pid' => getmypid()]);
    $auto = !empty($in['auto']); // слепок по расписанию: после снятия выгружается в хранилище, старые убираются
    try {
        $report = ($in['kind'] ?? '') === 'make' ? snap_make((string) ($in['pass'] ?? '')) : snap_apply((string) ($in['file'] ?? ''), (string) ($in['pass'] ?? ''));
        if ($auto) {
            $report['auto'] = snapauto_after($report);
        }
        snap_state(['state' => 'done', 'finished' => time(), 'report' => $report]);
    } catch (Throwable $e) {
        if ($auto) {
            snapauto_failed($e->getMessage());
        }
        snap_log('ОШИБКА  ' . $e->getMessage());
        snap_state(['state' => 'failed', 'finished' => time(), 'error' => $e->getMessage()]);
    }
    // Что бы ни случилось, рабочие каталоги и недописанные файлы за собой убираем
    foreach (array_merge(glob(snap_dir() . '/.work-*') ?: [], glob(snap_dir() . '/*.dwrs.part') ?: [], glob(SITES_ROOT . '/.dwr-import-*') ?: []) as $junk) {
        run(['rm', '-rf', '--', $junk], $o);
    }
}

/* ---------- Что есть на сервере ---------- */

/** Сайты, созданные в панели (их описания), и сайты, которые в слепок не войдут. */
function snap_sites(): array
{
    $in = [];
    $out = [];
    foreach (load_sites(false) as $domain => $s) {
        $m = site_meta((string) $domain);
        if (!$m) {
            if (!empty($s['root']) || !empty($s['backend'])) {
                $out[] = ['domain' => (string) $domain, 'why' => 'создан не в панели'];
            }
            continue;
        }
        if (dirname((string) $m['home']) !== SITES_ROOT || !is_dir($m['home'])) {
            $out[] = ['domain' => (string) $domain, 'why' => 'каталог сайта не на обычном месте'];
            continue;
        }
        $in[(string) $domain] = $m;
    }
    return [$in, $out];
}

function snap_du(string $path): int
{
    run(['du', '-sb', '--', $path], $o);
    return (int) $o;
}

/** Пользователи MySQL с правами на эти базы: [[имя, хост], ...]. */
function snap_db_users(array $dbs): array
{
    if (!$dbs) {
        return [];
    }
    $list = implode(',', array_map(function ($d) {
        return "'" . addslashes($d) . "','" . addslashes(str_replace('_', '\\_', $d)) . "'";
    }, $dbs));
    if (mysql_exec("SELECT DISTINCT User, Host FROM mysql.db WHERE Db IN ($list) AND User NOT IN ('', 'root')", $o) !== 0) {
        return [];
    }
    $users = [];
    foreach (array_filter(array_map('trim', explode("\n", (string) $o))) as $line) {
        $c = explode("\t", $line);
        if (count($c) === 2 && preg_match('/^[A-Za-z0-9_.\-]{1,80}$/', $c[0]) && preg_match('/^[A-Za-z0-9_.%\-]{1,80}$/', $c[1])) {
            $users[] = $c;
        }
    }
    return $users;
}

/* ---------- Снятие слепка ---------- */

function snap_make(string $pass): array
{
    snap_pass_check($pass);
    if (!which(['openssl']) || !which(['tar']) || !which(['gzip'])) {
        throw new RuntimeException('На сервере нет openssl, tar или gzip: без них слепок не собрать.');
    }
    [$sites, $skipped] = snap_sites();
    $opt = site_options();
    $host = preg_replace('/[^A-Za-z0-9.-]/', '', (string) gethostname()) ?: 'server';
    $name = "dewiar-slepok-$host-" . date('Ymd-Hi') . '.dwrs';
    $dir = snap_dir();
    $work = "$dir/.work-" . bin2hex(random_bytes(4));
    mkdir("$work/_dwr/sites", 0700, true);
    $w = "$work/_dwr";
    $cleanup = function () use ($work, $dir, $name) {
        run(['rm', '-rf', '--', $work], $o);
        @unlink("$dir/$name.part");
    };
    snap_log('Сайтов, созданных в панели: ' . count($sites) . ($skipped ? '; не войдут в слепок: ' . count($skipped) : ''));

    $man = ['format' => SNAP_FORMAT, 'made' => time(), 'panel' => trim((string) @file_get_contents('/opt/dewiar-panel/VERSION')), 'host' => $host,
        'os' => trim((string) preg_replace('/^PRETTY_NAME="?([^"\n]*)"?$/m', '$1', (string) (preg_match('/^PRETTY_NAME=.*$/m', (string) @file_get_contents('/etc/os-release'), $mm) ? $mm[0] : ''))),
        'options' => ['conf_dir' => $opt['conf_dir'], 'listen80' => $opt['listen80'], 'listen443' => $opt['listen443'], 'web_user' => $opt['web_user']],
        'php' => array_column($opt['php'], 'ver'), 'sites' => [], 'dbs' => [], 'db_users' => [], 'certs' => [], 'ftp' => 0, 'cron' => 0, 'settings' => [], 'panel_users' => 0,
        'acme' => false, 'skipped' => $skipped];

    $bytes = 0;
    foreach ($sites as $domain => $m) {
        mkdir("$w/sites/$domain", 0700);
        file_put_contents("$w/sites/$domain/meta.json", json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (is_file($m['conf'])) {
            copy($m['conf'], "$w/sites/$domain/nginx.conf");
        }
        $size = snap_du($m['home']);
        $bytes += $size;
        $man['sites'][] = ['domain' => $domain, 'type' => $m['type'], 'php_ver' => $m['php_ver'], 'ssl' => !empty($m['ssl']), 'www' => !empty($m['www']), 'bytes' => $size];
        foreach (['crt', 'key'] as $ext) {
            if (is_file(SSL_DIR . "/$domain.$ext")) {
                @mkdir("$w/ssl", 0700);
                copy(SSL_DIR . "/$domain.$ext", "$w/ssl/$domain.$ext");
                $ext === 'crt' && ($man['certs'][] = $domain);
            }
        }
    }
    $free = (float) @disk_free_space($dir);
    if ($free > 0 && $free < $bytes * 0.7 + 200 * 1048576) {
        $cleanup();
        throw new RuntimeException('На диске мало места для слепка: файлы сайтов занимают ' . snap_mb($bytes) . ', свободно ' . snap_mb((int) $free) . '.');
    }

    // Базы данных и их пользователи. Пароли пользователей переносятся как есть (в виде, в котором их хранит MySQL): сайты продолжат работать.
    $dbs = which(['mariadb', 'mysql']) ? db_names_soft() : [];
    if ($dbs) {
        mkdir("$w/db", 0700);
    }
    foreach ($dbs as $db) {
        if (!mysqldump_to($db, "$w/db/$db.sql", $err)) {
            $cleanup();
            throw new RuntimeException("Не удалось выгрузить базу $db: $err");
        }
        $csRaw = '';
        mysql_exec("SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='" . addslashes($db) . "'", $csRaw);
        $cs = explode("\t", trim((string) $csRaw)); // кодировка и сравнение базы: на новом сервере она создаётся с теми же
        $man['dbs'][] = ['name' => $db, 'bytes' => (int) filesize("$w/db/$db.sql.gz"), 'charset' => (string) ($cs[0] ?? ''), 'collation' => (string) ($cs[1] ?? '')];
        snap_log("база $db выгружена");
    }
    $usersSql = [];
    foreach (snap_db_users($dbs) as [$u, $h]) {
        if (mysql_exec("SHOW CREATE USER '$u'@'$h'", $o) !== 0) {
            continue;
        }
        $create = trim((string) $o);
        mysql_exec("SHOW GRANTS FOR '$u'@'$h'", $o);
        $usersSql[] = ['user' => $u, 'host' => $h, 'create' => $create, 'grants' => array_values(array_filter(array_map('trim', explode("\n", (string) $o))))];
        $man['db_users'][] = $u;
    }
    if ($usersSql) {
        file_put_contents("$w/db/users.json", json_encode($usersSql, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    // Настройки и учётные записи
    mkdir("$w/etc", 0700);
    $etc = dirname(META_DIR);
    foreach (SNAP_SETTINGS as $f) {
        if (is_file("$etc/$f")) {
            copy("$etc/$f", "$w/etc/$f");
            $man['settings'][] = $f;
        }
    }
    if (is_file(USERS_FILE)) {
        copy(USERS_FILE, "$w/etc/users.json");
        $man['panel_users'] = count((array) json_decode((string) file_get_contents(USERS_FILE), true));
    }
    if (is_file(FTP_PASSWD)) {
        copy(FTP_PASSWD, "$w/etc/ftpd.passwd");
        $man['ftp'] = count(pftp_read());
    }
    if (is_file(CRON_FILE)) {
        copy(CRON_FILE, "$w/etc/cron");
        $man['cron'] = count(cron_read());
    }
    if (is_dir(ACME_HOME) && $man['certs']) { // учётная запись Let's Encrypt и сведения о выпущенных сертификатах: без них не будет автопродления
        run(['tar', '-cf', "$w/acme.tar", '--exclude=*.log', '-C', ACME_HOME, '.'], $o);
        $man['acme'] = is_file("$w/acme.tar");
    }
    $man['bytes'] = $bytes;
    file_put_contents("$w/manifest.json", json_encode($man, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    // Описание идёт в архиве первым, каталоги сайтов — следом, прямо со своего места: лишней копии на диске нет
    snap_log('Упаковка файлов сайтов (' . snap_mb($bytes) . ') и шифрование…');
    $tar = 'tar -c --warning=no-file-changed --warning=no-file-removed --ignore-failed-read -C ' . escapeshellarg($work) . ' _dwr/manifest.json _dwr';
    if ($sites) {
        $tar .= ' -C ' . escapeshellarg(SITES_ROOT) . ' ' . implode(' ', array_map('escapeshellarg', array_keys($sites)));
    }
    $rc = snap_sh("$tar | gzip -3 | " . SNAP_ENC . ' -out ' . escapeshellarg("$dir/$name.part") . '; r=("${PIPESTATUS[@]}"); echo "codes ${r[0]} ${r[1]} ${r[2]}"', $pass, $out);
    if (!preg_match('/codes ([01]) 0 0\s*$/', (string) $out)) { // tar: 1 — файл изменился во время чтения, это допустимо
        $cleanup();
        throw new RuntimeException('Не удалось собрать файл слепка: ' . mb_substr(trim((string) $out), -400));
    }
    rename("$dir/$name.part", "$dir/$name");
    chmod("$dir/$name", 0600);
    // Короткая карточка рядом с файлом: что внутри, без пароля и без секретов
    $card = ['made' => $man['made'], 'panel' => $man['panel'], 'host' => $host, 'sites' => array_column($man['sites'], 'domain'), 'dbs' => array_column($man['dbs'], 'name'),
        'certs' => count($man['certs']), 'ftp' => $man['ftp'], 'cron' => $man['cron'], 'skipped' => array_column($skipped, 'domain')];
    file_put_contents("$dir/$name.json", json_encode($card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    chmod("$dir/$name.json", 0600);
    run(['rm', '-rf', '--', $work], $o);
    snap_log('Готово: ' . $name . ', ' . snap_mb((int) filesize("$dir/$name")));
    return ['file' => $name, 'bytes' => (int) filesize("$dir/$name"), 'sites' => count($man['sites']), 'dbs' => count($man['dbs']), 'skipped' => $skipped];
}

function snap_mb(int $bytes): string
{
    return $bytes >= 1073741824 ? number_format($bytes / 1073741824, 1, ',', ' ') . ' ГБ' : number_format(max(0.1, $bytes / 1048576), 1, ',', ' ') . ' МБ';
}

/* ---------- Чтение описания и план разворачивания ---------- */

/** Описание из слепка. Читается только начало файла. Неверный пароль или чужой файл — понятная ошибка. */
function snap_manifest(string $file, string $pass): array
{
    $rc = snap_sh(SNAP_ENC . ' -d -in ' . escapeshellarg($file) . ' 2>/dev/null | gzip -dc 2>/dev/null | tar -xO --occurrence=1 _dwr/manifest.json 2>/dev/null', $pass, $out);
    $man = json_decode((string) $out, true);
    if (!is_array($man) || !isset($man['format'], $man['sites'])) {
        throw new RuntimeException('Не удалось прочитать слепок: пароль не подходит или файл повреждён.');
    }
    if ((int) $man['format'] > SNAP_FORMAT) {
        throw new RuntimeException('Слепок снят более новой версией панели (' . ($man['panel'] ?? '?') . '). Обновите панель на этом сервере и повторите.');
    }
    return $man;
}

/**
 * План: что будет создано на этом сервере, что пропущено и чего не хватает, чтобы начать.
 * Ничего не меняет. Существующее никогда не перезаписывается: совпавший сайт или база пропускаются.
 */
function snap_plan(array $man): array
{
    $opt = site_options();
    $have = array_column($opt['php'], 'ver');
    $existing = load_sites(false);
    $plan = ['sites' => [], 'dbs' => [], 'blockers' => [], 'notes' => []];
    $needPhp = [];
    $bytes = 0;
    foreach ($man['sites'] as $s) {
        $d = (string) $s['domain'];
        if (!preg_match(DOMAIN_RE, $d)) {
            continue;
        }
        if (isset($existing[$d]) || (!empty($s['www']) && isset($existing["www.$d"])) || is_dir(SITES_ROOT . "/$d") || is_file(META_DIR . "/$d.json")) {
            $plan['sites'][] = ['domain' => $d, 'do' => false, 'why' => 'такой сайт на этом сервере уже есть'];
            continue;
        }
        if ($s['type'] === 'php' && !in_array((string) $s['php_ver'], $have, true)) {
            $needPhp[(string) $s['php_ver']] = true;
        }
        $bytes += (int) ($s['bytes'] ?? 0);
        $plan['sites'][] = ['domain' => $d, 'do' => true, 'why' => ''];
    }
    foreach (array_keys($needPhp) as $v) {
        $plan['blockers'][] = "Нужен PHP $v: он не установлен. Поставьте его в разделе «Сервер» → «Компоненты» и повторите.";
    }
    $dbHave = $man['dbs'] ? db_names_soft() : [];
    if ($man['dbs'] && !which(['mariadb', 'mysql'])) {
        $plan['blockers'][] = 'В слепке есть базы данных, а MariaDB на этом сервере не установлена. Поставьте её в разделе «Сервер» → «Компоненты» и повторите.';
    } elseif ($man['dbs'] && mysql_exec('SELECT 1', $o) !== 0) {
        $plan['blockers'][] = 'Не удалось подключиться к базе данных от имени root: ' . trim((string) $o);
    }
    foreach ($man['dbs'] as $db) {
        $n = (string) $db['name'];
        $exists = in_array($n, $dbHave, true);
        $plan['dbs'][] = ['name' => $n, 'do' => !$exists, 'why' => $exists ? 'такая база уже есть' : ''];
        $bytes += $exists ? 0 : (int) ($db['bytes'] ?? 0) * 8; // выгрузка сжата, в базе она займёт в разы больше
    }
    if (!which(['openssl']) || !which(['tar']) || !which(['gzip'])) {
        $plan['blockers'][] = 'На сервере нет openssl, tar или gzip.';
    }
    $free = (float) @disk_free_space(is_dir(SITES_ROOT) ? SITES_ROOT : '/var');
    if ($free > 0 && $free < $bytes * 1.1 + 300 * 1048576) {
        $plan['blockers'][] = 'Мало места на диске: нужно около ' . snap_mb((int) ($bytes * 1.1)) . ', свободно ' . snap_mb((int) $free) . '.';
    }
    if (($man['options'] ?? []) != ['conf_dir' => $opt['conf_dir'], 'listen80' => $opt['listen80'], 'listen443' => $opt['listen443'], 'web_user' => $opt['web_user']]) {
        $plan['notes'][] = 'nginx на этом сервере устроен иначе, чем на исходном (другой каталог настроек или адреса). Настройки сайтов создаются заново по их описанию; ручные правки настроек nginx не переносятся, исходные файлы сохраняются рядом для сверки.';
    }
    if ($man['certs'] && !is_dir(ACME_HOME)) {
        $plan['notes'][] = 'Сертификаты переносятся и работают до конца своего срока. Чтобы они продлевались сами, поставьте acme.sh («Сервер» → «Компоненты») и перевыпустите их.';
    }
    if ($man['ftp'] && !which(['proftpd'])) {
        $plan['notes'][] = 'FTP-сервер на этом сервере не установлен: перенесённые FTP-учётные записи заработают после его установки.';
    }
    $plan['notes'][] = 'Домены ведут на старый сервер, пока вы не поменяете у регистратора запись A на адрес этого сервера.';
    $plan['counts'] = ['sites' => count(array_filter(array_column($plan['sites'], 'do'))), 'dbs' => count(array_filter(array_column($plan['dbs'], 'do'))), 'bytes' => $bytes];
    return $plan;
}

function snap_inspect(string $name, string $pass): void
{
    try {
        $man = snap_manifest(snap_path($name), $pass);
        $plan = snap_plan($man);
    } catch (Throwable $e) {
        fail($e->getMessage());
    }
    unset($man['options']);
    echo json_encode(['manifest' => $man, 'plan' => $plan], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/* ---------- Разворачивание ---------- */

function snap_apply(string $name, string $pass): array
{
    $file = snap_dir() . "/$name";
    if (!preg_match(SNAP_RE, $name) || !is_file($file)) {
        throw new RuntimeException('Слепок не найден.');
    }
    $man = snap_manifest($file, $pass);
    $plan = snap_plan($man);
    if ($plan['blockers']) {
        throw new RuntimeException("Разворачивание не начато:\n" . implode("\n", $plan['blockers']));
    }
    $opt = site_options();
    $web = (string) $opt['web_user'];
    $todo = array_column(array_filter($plan['sites'], function ($s) {
        return $s['do'];
    }), 'domain');
    $report = ['sites' => [], 'dbs' => [], 'notes' => $plan['notes'], 'skipped' => []];
    foreach ($plan['sites'] as $s) {
        $s['do'] || ($report['skipped'][] = "сайт {$s['domain']}: {$s['why']}");
    }
    if (!is_dir(SITES_ROOT)) {
        mkdir(SITES_ROOT, 0755, true);
    }
    $stage = SITES_ROOT . '/.dwr-import-' . bin2hex(random_bytes(4));
    mkdir($stage, 0700);
    $drop = function () use ($stage) {
        run(['rm', '-rf', '--', $stage], $o);
    };

    // Пользователи сайтов создаются до распаковки: tar сопоставляет владельцев файлов по именам
    $user = [];
    foreach ($todo as $d) {
        $user[$d] = 'dw_' . substr(md5($d), 0, 10);
        if (run(['id', $user[$d]], $o) !== 0 && run(['useradd', '--system', '--home-dir', SITES_ROOT . "/$d", '--shell', '/usr/sbin/nologin', $user[$d]], $o) !== 0) {
            $drop();
            throw new RuntimeException("Не удалось создать пользователя сайта $d: " . trim((string) $o));
        }
    }
    snap_log('Распаковка слепка: описание' . ($todo ? ' и файлы ' . count($todo) . ' ' . snap_pl(count($todo), 'сайта', 'сайтов', 'сайтов') : '') . '…');
    $members = '_dwr' . ($todo ? ' ' . implode(' ', array_map('escapeshellarg', $todo)) : '');
    snap_sh(SNAP_ENC . ' -d -in ' . escapeshellarg($file) . ' | gzip -dc | tar -x -p --same-owner -C ' . escapeshellarg($stage) . " $members" . '; r=("${PIPESTATUS[@]}"); echo "codes ${r[0]} ${r[1]} ${r[2]}"', $pass, $out);
    if (!preg_match('/codes 0 0 0\s*$/', (string) $out)) {
        $drop();
        throw new RuntimeException('Не удалось распаковать слепок: ' . mb_substr(trim((string) $out), -400));
    }
    $w = "$stage/_dwr";

    // Базы данных: только те, которых на сервере нет
    $newDbs = [];
    foreach ($plan['dbs'] as $db) {
        $n = (string) $db['name'];
        if (!$db['do']) {
            $report['skipped'][] = "база $n: {$db['why']}";
            continue;
        }
        if (!preg_match(DB_RE, $n) || !is_file("$w/db/$n.sql.gz")) {
            $report['dbs'][] = ['name' => $n, 'ok' => false, 'note' => 'в слепке нет выгрузки этой базы'];
            continue;
        }
        $cs = 'utf8mb4';
        $co = 'utf8mb4_unicode_ci';
        foreach ($man['dbs'] as $src) { // та же кодировка и то же сравнение, что были у базы на исходном сервере
            if ($src['name'] === $n && preg_match('/^[a-z0-9_]{2,40}$/', (string) ($src['charset'] ?? '')) && preg_match('/^[a-z0-9_]{2,60}$/', (string) ($src['collation'] ?? ''))) {
                $cs = $src['charset'];
                $co = $src['collation'];
            }
        }
        if (mysql_exec("CREATE DATABASE `$n` CHARACTER SET $cs COLLATE $co", $o) !== 0 && mysql_exec("CREATE DATABASE `$n` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci", $o) !== 0) {
            $report['dbs'][] = ['name' => $n, 'ok' => false, 'note' => 'не создана: ' . mb_substr(trim((string) $o), -200)];
            continue;
        }
        $bin = which(['mariadb', 'mysql']);
        $rc = snap_sh('gzip -dc ' . escapeshellarg("$w/db/$n.sql.gz") . ' | ' . escapeshellarg((string) $bin) . ' ' . escapeshellarg($n), '', $o);
        if ($rc !== 0) {
            mysql_exec("DROP DATABASE IF EXISTS `$n`", $x); // недозагруженная база хуже, чем её отсутствие; создана она только что нами
            $report['dbs'][] = ['name' => $n, 'ok' => false, 'note' => 'не загрузилась: ' . mb_substr(trim((string) $o), -200)];
            snap_log("ОШИБКА  база $n не загрузилась");
            continue;
        }
        $newDbs[$n] = true;
        $report['dbs'][] = ['name' => $n, 'ok' => true, 'note' => ''];
        snap_log("база $n загружена");
    }
    // Пользователи баз: создаём отсутствующих, права даём только на базы, загруженные сейчас
    $dbUsers = 0;
    foreach ((array) json_decode((string) @file_get_contents("$w/db/users.json"), true) as $u) {
        $uname = (string) ($u['user'] ?? '');
        $uhost = (string) ($u['host'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.\-]{1,80}$/', $uname) || !preg_match('/^[A-Za-z0-9_.%\-]{1,80}$/', $uhost)) {
            continue;
        }
        $grants = array_filter((array) ($u['grants'] ?? []), function ($g) use ($newDbs) {
            return preg_match('/^GRANT .+ ON `((?:[^`\\\\]|\\\\.)+)`\.\* TO /', (string) $g, $m) && isset($newDbs[str_replace('\\_', '_', $m[1])]);
        });
        if (!$grants) {
            continue; // его баз мы не загружали: пользователь не нужен
        }
        mysql_exec("SELECT COUNT(*) FROM mysql.user WHERE User='$uname' AND Host='$uhost'", $o);
        if ((int) trim((string) $o) > 0) {
            $report['skipped'][] = "пользователь базы $uname: уже есть, его пароль и права не тронуты";
            continue;
        }
        if (mysql_exec((string) $u['create'], $o) !== 0) {
            $report['skipped'][] = "пользователь базы $uname: не создан (" . mb_substr(trim((string) $o), 0, 120) . ')';
            continue;
        }
        foreach ($grants as $g) {
            mysql_exec((string) $g, $o);
        }
        $dbUsers++;
    }
    $dbUsers && mysql_exec('FLUSH PRIVILEGES', $o);

    // Сайты
    $sameLayout = ($man['options'] ?? []) == ['conf_dir' => $opt['conf_dir'], 'listen80' => $opt['listen80'], 'listen443' => $opt['listen443'], 'web_user' => $opt['web_user']];
    $phpBy = [];
    foreach ($opt['php'] as $p) {
        $phpBy[$p['ver']] = $p;
    }
    if (!is_dir(META_DIR)) {
        mkdir(META_DIR, 0700, true);
    }
    if (!is_dir(SOCK_DIR)) {
        mkdir(SOCK_DIR, 0755, true);
    }
    $made = [];
    $reloadPhp = [];
    foreach ($todo as $d) {
        $m = json_decode((string) @file_get_contents("$w/sites/$d/meta.json"), true);
        $row = ['domain' => $d, 'ok' => false, 'note' => ''];
        if (!is_array($m) || ($m['domain'] ?? '') !== $d || !is_dir("$stage/$d")) {
            $row['note'] = 'в слепке нет описания или файлов этого сайта';
            $report['sites'][] = $row;
            continue;
        }
        $home = SITES_ROOT . "/$d";
        // Описание сайта приводим к этому серверу: каталог настроек nginx и адреса приёма могут отличаться
        $m = ['home' => $home, 'root' => "$home/public", 'user' => $user[$d], 'conf' => $opt['conf_dir'] . "/dewiar-$d.conf",
            'listen80' => $opt['listen80'], 'listen443' => $opt['listen443'], 'sock' => SOCK_DIR . "/$d.sock"] + $m;
        if (!rename("$stage/$d", $home)) {
            $row['note'] = 'не удалось поставить каталог сайта на место';
            $report['sites'][] = $row;
            continue;
        }
        if (!empty($m['iso'])) {
            site_home_close($m, $web);
        }
        $hasCert = is_file("$w/ssl/$d.crt") && is_file("$w/ssl/$d.key");
        if ($hasCert) {
            is_dir(SSL_DIR) || mkdir(SSL_DIR, 0700, true);
            copy("$w/ssl/$d.crt", SSL_DIR . "/$d.crt");
            copy("$w/ssl/$d.key", SSL_DIR . "/$d.key");
            chmod(SSL_DIR . "/$d.key", 0600);
        } elseif (!empty($m['ssl'])) {
            $m['ssl'] = false;
            $row['note'] = 'сертификата в слепке не было: сайт открыт по http, выпустите сертификат заново';
        }
        // PHP: пул сайта. Сначала он, потом nginx: настройки сайта ссылаются на сокет пула
        if ($m['type'] === 'php') {
            $php = $phpBy[(string) $m['php_ver']];
            $pool = $php['pool_dir'] . "/dewiar-$d.conf";
            file_put_contents($pool, pool_text($m, $web));
            if (run([$php['bin'], '-t'], $t) !== 0) {
                unlink($pool);
                $row['note'] = 'PHP-FPM не принял настройки сайта: ' . mb_substr(trim((string) $t), -200);
                $report['sites'][] = $row;
                continue;
            }
            $reloadPhp[$php['unit']] = true;
        }
        // nginx: на таком же сервере — исходный файл как есть (с ручными правками), иначе создаём по описанию
        $saved = "$w/sites/$d/nginx.conf";
        $used = '';
        foreach ($sameLayout && is_file($saved) && $hasCert === !empty($m['ssl']) ? ['saved', 'fresh'] : ['fresh'] as $way) {
            file_put_contents($m['conf'], $way === 'saved' ? (string) file_get_contents($saved) : gen_site_conf($m));
            if (run([NGINX_BIN, '-t'], $t) === 0) {
                $used = $way;
                break;
            }
        }
        if ($used === '') {
            unlink($m['conf']);
            $row['note'] = 'nginx не принял настройки сайта: ' . mb_substr(trim((string) $t), -200) . '. Файлы сайта на месте: ' . $home;
            $report['sites'][] = $row;
            continue;
        }
        if ($used === 'fresh' && is_file($saved) && trim((string) file_get_contents($saved)) !== trim(gen_site_conf($m))) {
            copy($saved, $m['conf'] . '.iz-slepka'); // не *.conf: nginx этот файл не читает
            $row['note'] = trim($row['note'] . ' Настройки nginx созданы заново; исходный файл сохранён рядом (' . basename($m['conf']) . '.iz-slepka).');
        }
        file_put_contents(META_DIR . "/$d.json", json_encode($m, JSON_UNESCAPED_SLASHES));
        $made[$d] = $m;
        $row['ok'] = true;
        $report['sites'][] = $row;
        snap_log("сайт $d развёрнут");
    }
    foreach (array_keys($reloadPhp) as $unit) {
        run(['systemctl', 'reload', $unit], $o) === 0 || run(['systemctl', 'restart', $unit], $o);
    }
    if ($made) {
        $err = nginx_test_reload();
        if ($err !== null) {
            snap_log('ОШИБКА  nginx не перечитал настройки: ' . $err);
            $report['notes'][] = 'nginx не перечитал настройки: ' . $err;
        }
        sleep(1);
    }
    // Каждый развёрнутый сайт проверяем настоящим запросом
    foreach ($report['sites'] as &$row) {
        $m = $made[$row['domain']] ?? null;
        if ($m && in_array($m['type'], ['php', 'static'], true)) {
            $why = site_selftest($m);
            if ($why !== '' && $m['type'] === 'php') {
                sleep(2);
                $why = site_selftest($m);
            }
            $row['check'] = $why === '' ? 'отвечает' : 'не прошёл проверку: ' . $why;
            $why !== '' && snap_log("ВНИМАНИЕ  сайт {$row['domain']} $why");
        } elseif ($m) {
            $row['check'] = 'прокси: проверьте, что приложение запущено';
        }
    }
    unset($row);

    // FTP: учётные записи развёрнутых сайтов, с номерами пользователей этого сервера
    $acc = pftp_read();
    $ftpAdded = 0;
    foreach (@file("$w/etc/ftpd.passwd", FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        $c = explode(':', $l);
        if (count($c) < 7 || isset($acc[$c[0]])) {
            continue;
        }
        foreach ($made as $d => $m) {
            if ($c[5] === $m['home'] || strpos($c[5], $m['home'] . '/') === 0) {
                $pw = posix_getpwnam($m['user']);
                if ($pw) {
                    $c[2] = (string) $pw['uid'];
                    $c[3] = (string) $pw['gid'];
                    $acc[$c[0]] = $c;
                    $ftpAdded++;
                }
            }
        }
    }
    if ($ftpAdded) {
        pftp_write($acc);
        if (which(['proftpd']) && is_file(FTP_SNIP)) {
            run(['systemctl', 'reload', 'proftpd'], $o) === 0 || run(['systemctl', 'restart', 'proftpd'], $o);
        } elseif (which(['proftpd'])) {
            $report['notes'][] = 'FTP-учётные записи перенесены. Чтобы FTP-сервер их увидел, создайте в разделе FTP любую учётную запись: панель подключит свой файл к ProFTPD.';
        }
    }
    // Планировщик: задания пользователей, которые есть на этом сервере
    $jobs = cron_read();
    $ids = array_column($jobs, 'id');
    $cronAdded = 0;
    $meta = null;
    foreach (@file("$w/etc/cron", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^# dewiar:([a-f0-9]{8}):(.*)$/', $line, $mm)) {
            $meta = [$mm[1], (string) base64_decode($mm[2])];
        } elseif ($meta && preg_match('/^(\S+\s+\S+\s+\S+\s+\S+\s+\S+|@\w+)\s+(\S+)\s+(.+)$/', $line, $mm)) {
            if (!in_array($meta[0], $ids, true) && run(['id', $mm[2]], $o) === 0) {
                $jobs[] = ['id' => $meta[0], 'comment' => $meta[1], 'schedule' => $mm[1], 'user' => $mm[2], 'command' => $mm[3]];
                $cronAdded++;
            }
            $meta = null;
        }
    }
    $cronAdded && cron_write($jobs);
    // Настройки панели: только те, которых здесь ещё нет
    $etc = dirname(META_DIR);
    $set = [];
    foreach (SNAP_SETTINGS as $f) {
        if (is_file("$w/etc/$f") && !is_file("$etc/$f")) {
            copy("$w/etc/$f", "$etc/$f");
            chmod("$etc/$f", 0600);
            $set[] = $f;
        } elseif (is_file("$w/etc/$f")) {
            $report['skipped'][] = ($f === 'checks.json' ? 'свои проверки' : 'настройки ' . ($f === 'ai.json' ? 'ИИ-помощника' : 'оповещений')) . ': на этом сервере они уже заданы, оставлены как есть';
        }
    }
    // Пользователи панели: добавляем тех, кого здесь нет. Главного администратора новая панель завела сама.
    $usersAdded = 0;
    $src = (array) json_decode((string) @file_get_contents("$w/etc/users.json"), true);
    if ($src) {
        $cur = (array) json_decode((string) @file_get_contents(USERS_FILE), true);
        foreach ($src as $login => $u) {
            if (!isset($cur[$login]) && $login !== owner_login() && preg_match('/^[a-z0-9_.-]{2,32}$/i', (string) $login) && is_array($u)) {
                $cur[$login] = $u;
                $usersAdded++;
            }
        }
        if ($usersAdded) {
            file_put_contents(USERS_FILE, json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $perm = @stat($etc . '/config.php');
            $perm && @chown(USERS_FILE, $perm['uid']) && @chgrp(USERS_FILE, $perm['gid']);
            chmod(USERS_FILE, 0640);
        }
    }
    // Let's Encrypt: учётная запись и сведения о сертификатах, чтобы работало автопродление. Существующее не трогаем.
    if (is_file("$w/acme.tar") && is_dir(ACME_HOME) && $made) {
        run(['tar', '-xf', "$w/acme.tar", '--skip-old-files', '-C', ACME_HOME], $o);
    }
    $drop();
    $report['extra'] = ['db_users' => $dbUsers, 'ftp' => $ftpAdded, 'cron' => $cronAdded, 'settings' => $set, 'panel_users' => $usersAdded];
    $ok = count(array_filter(array_column($report['sites'], 'ok')));
    snap_log("Готово: сайтов развёрнуто $ok из " . count($todo) . ', баз загружено ' . count($newDbs));
    return $report;
}

function snap_pl(int $n, string $one, string $few, string $many): string
{
    $a = $n % 100;
    $b = $n % 10;
    return ($a > 10 && $a < 20) ? $many : ($b === 1 ? $one : ($b >= 2 && $b <= 4 ? $few : $many));
}

/* ---------- Список, загрузка, скачивание ---------- */

function snap_status(): array
{
    $dir = snap_dir();
    snap_busy();
    $st = snap_state();
    $list = [];
    foreach (scandir($dir) ?: [] as $f) {
        if (preg_match(SNAP_RE, $f)) {
            $card = json_decode((string) @file_get_contents("$dir/$f.json"), true);
            $list[] = ['file' => $f, 'bytes' => (int) filesize("$dir/$f"), 'time' => (int) filemtime("$dir/$f"), 'card' => is_array($card) ? $card : null];
        }
    }
    usort($list, function ($a, $b) {
        return $b['time'] <=> $a['time'];
    });
    [$sites, $skipped] = snap_sites();
    $dbs = which(['mariadb', 'mysql']) ? db_names_soft() : [];
    return ['job' => $st ? array_diff_key($st, ['pid' => 1]) : null, 'log' => mb_substr((string) @file_get_contents("$dir/job.log"), -6000), 'list' => $list,
        'here' => ['sites' => array_keys($sites), 'skipped' => $skipped, 'dbs' => $dbs, 'ftp' => count(pftp_read()), 'cron' => count(cron_read()),
            'free' => (int) @disk_free_space($dir), 'tools' => (bool) (which(['openssl']) && which(['tar']) && which(['gzip']))]];
}

/** Приём загружаемого слепка частями: большой файл одним запросом в панель не пройдёт. Часть дописывается строго в конец. */
function snap_put(string $id, string $offset): void
{
    if (!preg_match('/^[a-f0-9]{16}$/', $id) || !ctype_digit($offset)) {
        fail('Некорректный запрос загрузки.');
    }
    $dir = snap_dir();
    foreach (glob("$dir/upload-*.part") ?: [] as $old) { // брошенные загрузки старше суток убираем
        if (filemtime($old) < time() - 86400) {
            @unlink($old);
        }
    }
    $part = "$dir/upload-$id.part";
    $have = is_file($part) ? (int) filesize($part) : 0;
    if ($have !== (int) $offset) {
        fail("Часть пришла не по порядку: ожидалось смещение $have.");
    }
    $free = (float) @disk_free_space($dir);
    $in = fopen('php://stdin', 'rb');
    $out = fopen($part, 'ab');
    $n = (int) stream_copy_to_stream($in, $out);
    fclose($out);
    chmod($part, 0600);
    if ($free > 0 && $free < $n + 50 * 1048576) {
        @unlink($part);
        fail('На диске закончилось место: загрузка остановлена.');
    }
    echo json_encode(['size' => $have + $n]);
}

function snap_put_done(string $id, string $name): void
{
    $dir = snap_dir();
    $part = "$dir/upload-$id.part";
    if (!preg_match('/^[a-f0-9]{16}$/', $id) || !is_file($part)) {
        fail('Загрузка не найдена.');
    }
    if ((string) @file_get_contents($part, false, null, 0, 8) !== 'Salted__') {
        unlink($part);
        fail('Это не слепок Dewiar Server Panel: файл устроен иначе.');
    }
    if (!preg_match(SNAP_RE, $name) || is_file("$dir/$name")) {
        $name = 'dewiar-slepok-zagruzhen-' . date('Ymd-His') . '.dwrs';
    }
    rename($part, "$dir/$name");
    chmod("$dir/$name", 0600);
    echo json_encode(['file' => $name, 'bytes' => (int) filesize("$dir/$name")]);
}

function snap_dispatch(string $cmd, array $argv): bool
{
    $a = function (int $i) use ($argv) {
        return (string) ($argv[$i] ?? '');
    };
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    switch ($cmd) {
        case 'snapshot-status':
            echo json_encode(snap_status(), $json);
            return true;
        case 'snapshot-make': // пароль приходит на вход, в командной строке его нет
            $in = stdin_json();
            snap_pass_check((string) ($in['pass'] ?? ''));
            snap_start('make', ['pass' => (string) $in['pass']]);
            return true;
        case 'snapshot-inspect':
            snap_inspect($a(2), (string) (stdin_json()['pass'] ?? ''));
            return true;
        case 'snapshot-apply':
            $in = stdin_json();
            snap_path($a(2));
            try {
                $plan = snap_plan(snap_manifest(snap_path($a(2)), (string) ($in['pass'] ?? '')));
            } catch (Throwable $e) {
                fail($e->getMessage());
            }
            if ($plan['blockers']) {
                fail("Разворачивание не начато:\n" . implode("\n", $plan['blockers']));
            }
            snap_start('apply', ['pass' => (string) $in['pass'], 'file' => $a(2)]);
            return true;
        case 'snapshot-job':
            snap_job($a(2));
            return true;
        case 'snapshot-cat':
            readfile(snap_path($a(2)));
            return true;
        case 'snapshot-delete':
            $f = snap_path($a(2));
            unlink($f);
            @unlink("$f.json");
            echo "Слепок удалён с этого сервера.\n";
            return true;
        case 'snapshot-put':
            snap_put($a(2), $a(3));
            return true;
        case 'snapshot-put-done':
            snap_put_done($a(2), $a(3));
            return true;
    }
    return false;
}
