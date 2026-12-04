<?php
/**
 * Dewiar Server Panel — дополнительные команды помощника.
 * Подключается из helper.php и использует его функции (run, fail, which, load_sites и другие).
 * Здесь: пользователи панели, создание баз, установка приложений, копии во внешнее хранилище,
 * развёртывание из Git, проверка файлов сайтов, доступность сайтов, Docker.
 */
declare(strict_types=1);

const USERS_FILE = '/etc/dewiar-panel/users.json';
const GIT_ETC    = '/etc/dewiar-panel/git';
const GIT_VAR    = '/var/lib/dewiar-git';
const GIT_URL_RE = '~^(https://[A-Za-z0-9._\~:/?#@%+=\-]+|ssh://[A-Za-z0-9._@:/\~+\-]+|[A-Za-z0-9._\-]+@[A-Za-z0-9.\-]+:[A-Za-z0-9._/\~+\-]+)$~';
const SCAN_DIR   = '/var/lib/dewiar-scan';
const QUAR_DIR   = '/var/lib/dewiar-quarantine';
const CHECK_FILE = '/var/lib/dewiar-checks/history.json';
const REMOTE_CFG = '/etc/dewiar-panel/backup-remote.json';
const GIT_FILE_PROTO = 'never';
const WP_URLS    = ['ru' => 'https://ru.wordpress.org/latest-ru_RU.tar.gz', 'en' => 'https://wordpress.org/latest.tar.gz'];

function stdin_json(): array
{
    $in = json_decode((string) stream_get_contents(STDIN), true);
    return is_array($in) ? $in : [];
}

function owner_name(string $path): ?string
{
    $uid = @fileowner($path);
    if ($uid === false || $uid === 0 || !function_exists('posix_getpwuid')) {
        return null;
    }
    $pw = posix_getpwuid($uid);
    return $pw ? (string) $pw['name'] : null;
}

/** Запуск команды от имени пользователя сайта, без оболочки. */
function run_as(string $user, array $cmd, ?string &$out = null, array $env = []): int
{
    $full = ['runuser', '-u', $user, '--', 'env'];
    foreach ($env as $k => $v) {
        $full[] = "$k=$v";
    }
    return run(array_merge($full, $cmd), $out);
}

/* ---------- Пользователи панели ---------- */

function users_read(): array
{
    $u = json_decode((string) @file_get_contents(USERS_FILE), true);
    return is_array($u) ? $u : [];
}

function users_write(array $u): void
{
    file_put_contents(USERS_FILE, json_encode($u, JSON_UNESCAPED_UNICODE));
    @chgrp(USERS_FILE, 'dewiar-panel');
    chmod(USERS_FILE, 0640);
}

function owner_login(): string
{
    $c = is_file(PANEL_CFG) ? (require PANEL_CFG) : [];
    return (string) ($c['login'] ?? '');
}

function user_save(): void
{
    $in = stdin_json();
    $login = strtolower(trim((string) ($in['login'] ?? '')));
    $role = (string) ($in['role'] ?? '');
    $pass = (string) ($in['password'] ?? '');
    if (!preg_match('/^[a-z][a-z0-9_.\-]{2,31}$/', $login)) {
        fail('Логин: латинские буквы, цифры, точка, дефис и подчёркивание, от 3 до 32 символов, начинается с буквы');
    }
    if ($login === strtolower(owner_login())) {
        fail('Это логин владельца панели. Его пароль меняется командой dewiar-panel password.');
    }
    if (!in_array($role, ['admin', 'manager', 'viewer', 'site'], true)) {
        fail('Выберите роль');
    }
    $sites = [];
    if ($role === 'site') { // владелец сайта: только существующие сайты этого сервера
        $known = load_sites(false);
        foreach ((array) ($in['sites'] ?? []) as $d) {
            $d = strtolower(trim((string) $d));
            if ($d === '') {
                continue;
            }
            if (!isset($known[$d]) || $d[0] === '*') {
                fail("Сайта $d нет в настройках nginx. Укажите домены так, как они называются на вкладке «Сайты».");
            }
            $sites[$d] = true;
        }
        if (!$sites) {
            fail('Для роли «Владелец сайта» укажите хотя бы один сайт.');
        }
    }
    $u = users_read();
    $new = !isset($u[$login]);
    if ($new && count($u) >= 50) {
        fail('Слишком много пользователей');
    }
    if ($pass !== '' || $new) {
        if (strlen($pass) < 10 || strlen($pass) > 200) {
            fail('Пароль должен быть не короче 10 символов');
        }
        $u[$login]['hash'] = password_hash($pass, PASSWORD_DEFAULT);
    }
    $u[$login]['role'] = $role;
    $u[$login]['sites'] = array_keys($sites);
    users_write($u);
    echo $new ? "Пользователь $login создан.\n" : "Пользователь $login изменён.\n";
    exit(0);
}

function user_delete(string $login): void
{
    $u = users_read();
    if (!isset($u[$login])) {
        fail('Пользователь не найден');
    }
    unset($u[$login]);
    users_write($u);
    echo "Пользователь $login удалён. Его открытые сеансы завершатся при следующем действии.\n";
    exit(0);
}

function user_totp(string $login, string $secret): void
{
    if ($secret !== '' && !preg_match('/^[A-Z2-7]{32}$/', $secret)) {
        fail('Некорректный ключ двухфакторного входа');
    }
    if ($login === owner_login()) {
        panel_cfg_update(function ($c) use ($secret) {
            if ($secret === '') {
                unset($c['totp']);
            } else {
                $c['totp'] = $secret;
            }
            return $c;
        });
    } else {
        $u = users_read();
        if (!isset($u[$login])) {
            fail('Пользователь не найден');
        }
        if ($secret === '') {
            unset($u[$login]['totp']);
        } else {
            $u[$login]['totp'] = $secret;
        }
        users_write($u);
    }
    echo $secret === '' ? "Двухфакторный вход для $login выключен.\n" : "Двухфакторный вход для $login включён.\n";
    exit(0);
}

/* ---------- Создание базы данных ---------- */

function mysql_exec(string $sql, ?string &$out = null): int
{
    $bin = which(['mariadb', 'mysql']);
    if (!$bin) {
        $out = 'На сервере нет базы данных MariaDB. Поставьте её кнопкой: «Сервер» → «Компоненты».';
        return 127;
    }
    return run([$bin, '-N', '-B', '-e', $sql], $out);
}

function gen_password(int $len = 20): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $p = '';
    for ($i = 0; $i < $len; $i++) {
        $p .= $abc[random_int(0, strlen($abc) - 1)];
    }
    return $p;
}

/** Создаёт базу и пользователя с полными правами на неё. Возвращает [база, пользователь, пароль]. */
function db_create_core(string $name, string $user, string $pass): array
{
    if (!preg_match('/^[a-z][a-z0-9_]{0,47}$/', $name)) {
        fail('Имя базы: латинские буквы в нижнем регистре, цифры и подчёркивание, начинается с буквы');
    }
    if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $user)) {
        fail('Имя пользователя базы: до 32 символов, латинские буквы в нижнем регистре, цифры и подчёркивание');
    }
    if ($pass === '') {
        $pass = gen_password();
    } elseif (!preg_match('/^[A-Za-z0-9!@#%^*_+=.,\-]{10,64}$/', $pass)) {
        fail('Пароль: от 10 символов, латинские буквы, цифры и знаки !@#%^*_+=.,-');
    }
    if (mysql_exec('SHOW DATABASES', $o) !== 0) {
        fail("Не удалось подключиться к MySQL от имени root. Проверьте /root/.my.cnf.\n" . trim((string) $o));
    }
    if (in_array($name, array_map('trim', explode("\n", (string) $o)), true)) {
        fail("База $name уже существует");
    }
    mysql_exec("SELECT COUNT(*) FROM mysql.user WHERE User='$user'", $o);
    if ((int) trim((string) $o) > 0) {
        fail("Пользователь базы $user уже существует. Выберите другое имя.");
    }
    $sql = "CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
        . "CREATE USER '$user'@'localhost' IDENTIFIED BY '$pass'; GRANT ALL PRIVILEGES ON `$name`.* TO '$user'@'localhost'; FLUSH PRIVILEGES;";
    if (mysql_exec($sql, $o) !== 0) {
        fail("База не создана:\n" . trim((string) $o));
    }
    return [$name, $user, $pass];
}

/* ---------- Установка приложений ---------- */

function app_install(): void
{
    $in = stdin_json();
    if (($in['app'] ?? '') !== 'wordpress') {
        fail('Неизвестное приложение');
    }
    $lang = ($in['lang'] ?? 'ru') === 'en' ? 'en' : 'ru';
    if (!php_versions()) {
        fail('На сервере нет PHP для сайтов, а WordPress без него не работает. Поставьте его кнопкой: «Сервер» → «Компоненты».');
    }
    foreach (['curl', 'tar'] as $t) {
        if (!which([$t])) {
            fail("Не найдена программа $t");
        }
    }
    // Сначала скачиваем: если сайт wordpress.org недоступен, ничего создавать не будем.
    $tmp = sys_get_temp_dir() . '/dewiar-wp-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0700);
    $clean = function () use ($tmp) {
        run(['rm', '-rf', $tmp], $o);
    };
    if (run(['curl', '-fsSL', '-m', '180', '-o', "$tmp/wp.tgz", WP_URLS[$lang]], $o) !== 0 || run(['tar', 'xzf', "$tmp/wp.tgz", '-C', $tmp], $o2) !== 0
        || !is_file("$tmp/wordpress/wp-config-sample.php")) {
        $clean();
        fail("Не удалось загрузить WordPress с wordpress.org. Сайт не создан.\n" . trim((string) $o));
    }
    echo "WordPress загружен.\n";
    $m = site_create_core(['domain' => $in['domain'] ?? '', 'www' => !empty($in['www']), 'type' => 'php', 'php_ver' => $in['php_ver'] ?? '']);
    $short = substr(preg_replace('/[^a-z0-9]/', '', $m['domain']), 0, 20) . '_' . substr(md5($m['domain']), 0, 5);
    [$db, $dbu, $dbp] = db_create_core('wp_' . $short, substr('wp_' . $short, 0, 32), '');
    echo "База данных: $db\n";
    @unlink($m['root'] . '/index.html');
    run(['cp', '-a', "$tmp/wordpress/.", $m['root'] . '/'], $o);
    $cfg = (string) file_get_contents("$tmp/wordpress/wp-config-sample.php");
    $cfg = str_replace(['database_name_here', 'username_here', 'password_here'], [$db, $dbu, $dbp], $cfg);
    $cfg = preg_replace_callback("/'put your unique phrase here'/", function () {
        return "'" . bin2hex(random_bytes(32)) . "'";
    }, $cfg);
    file_put_contents($m['root'] . '/wp-config.php', $cfg);
    chmod($m['root'] . '/wp-config.php', 0640);
    run(['chown', '-R', $m['user'] . ':' . $m['user'], $m['home']], $o);
    $clean();
    echo "Файлы WordPress размещены в {$m['root']}\n\n";
    echo "Готово. Осталось два шага:\n1. Направьте домен {$m['domain']} на сервер и включите SSL в карточке сайта.\n"
        . "2. Откройте http://{$m['domain']}/ и придумайте название сайта, логин и пароль администратора WordPress.\n";
    exit(0);
}

/* ---------- Копии во внешнее хранилище (WebDAV: Яндекс Диск, Nextcloud и другие) ---------- */

function remote_cfg(): array
{
    $c = json_decode((string) @file_get_contents(REMOTE_CFG), true);
    return (is_array($c) ? $c : []) + ['on' => false, 'url' => '', 'user' => '', 'pass' => ''];
}

/** Запрос к WebDAV. Пароль передаётся через временный файл настроек, а не в командной строке. */
function dav(array $c, array $args, ?string &$out = null): int
{
    $k = tempnam(sys_get_temp_dir(), 'dav');
    chmod($k, 0600);
    file_put_contents($k, 'user = "' . addcslashes($c['user'] . ':' . $c['pass'], "\\\"") . "\"\n");
    $rc = run(array_merge(['curl', '-sS', '-K', $k, '--connect-timeout', '20', '-w', "\n%{http_code}"], $args), $out);
    unlink($k);
    return $rc;
}

function dav_code(?string $out): int
{
    return (int) substr(trim((string) $out), -3);
}

function remote_base(array $c): string
{
    return rtrim($c['url'], '/') . '/dewiar-backups/' . rawurlencode((string) gethostname());
}

function remote_mkdirs(array $c, string $setId = ''): ?string
{
    $base = rtrim($c['url'], '/');
    foreach (array_filter(['dewiar-backups', rawurlencode((string) gethostname()), $setId]) as $part) {
        $base .= '/' . $part;
        dav($c, ['-X', 'MKCOL', $base . '/'], $o);
        $code = dav_code($o);
        if (!in_array($code, [201, 405, 301, 200, 204], true)) {
            return $code === 0 ? 'хранилище не отвечает, проверьте адрес и доступ сервера в интернет'
                : "хранилище ответило кодом $code при создании папки" . ($code === 401 ? ' (неверный логин или пароль приложения)' : '');
        }
    }
    return null;
}

function remote_save(): void
{
    $in = stdin_json();
    $c = remote_cfg();
    $url = trim((string) ($in['url'] ?? ''));
    if (!preg_match('~^https://[A-Za-z0-9._\-]+(:\d+)?(/[A-Za-z0-9._\~%/\-]*)?$~', $url)) {
        fail('Адрес хранилища должен начинаться с https://, например https://webdav.yandex.ru');
    }
    $user = trim((string) ($in['user'] ?? ''));
    if ($user === '' || strlen($user) > 200 || preg_match('/[\r\n:]/', $user)) {
        fail('Укажите логин хранилища');
    }
    $pass = (string) ($in['pass'] ?? '');
    if ($pass !== '') {
        if (strlen($pass) > 300 || preg_match('/[\r\n]/', $pass)) {
            fail('Некорректный пароль');
        }
        $c['pass'] = $pass;
    }
    if ($c['pass'] === '') {
        fail('Укажите пароль приложения');
    }
    $c = ['on' => !empty($in['on']), 'url' => $url, 'user' => $user, 'pass' => $c['pass']];
    $err = remote_mkdirs($c);
    if ($err !== null) {
        fail("Подключиться к хранилищу не удалось: $err.\nНастройки не сохранены.");
    }
    file_put_contents(REMOTE_CFG, json_encode($c));
    chmod(REMOTE_CFG, 0600);
    echo "Хранилище подключено, папка dewiar-backups создана.\n" . ($c['on'] ? "Каждая новая копия будет выгружаться туда автоматически.\n" : "Выгрузка пока выключена.\n");
    exit(0);
}

/** Выгрузка набора копий и удаление старых наборов в хранилище. Возвращает строки для журнала. */
function remote_upload_set(string $dir, int $keepDays): array
{
    $c = remote_cfg();
    if (!$c['on'] || $c['url'] === '') {
        return [];
    }
    $id = basename($dir);
    $log = [];
    $err = remote_mkdirs($c, $id);
    if ($err !== null) {
        return ["ОШИБКА  внешнее хранилище: $err"];
    }
    foreach (scandir($dir) as $f) {
        if (!preg_match(BFILE_RE, $f)) {
            continue;
        }
        $rc = dav($c, ['-T', "$dir/$f", '--max-time', '14400', remote_base($c) . "/$id/" . rawurlencode($f)], $o);
        $code = dav_code($o);
        $log[] = ($rc === 0 && in_array($code, [200, 201, 204], true)) ? "выгружено  $f" : "ОШИБКА  выгрузка $f: код $code" . ($code === 507 ? ' (в хранилище закончилось место)' : '');
    }
    dav($c, ['-X', 'PROPFIND', '-H', 'Depth: 1', remote_base($c) . '/'], $o);
    if (preg_match_all('~/(\d{8})-(\d{4})/?<~', (string) $o, $m, PREG_SET_ORDER)) {
        $limit = date('Ymd', time() - $keepDays * 86400);
        foreach ($m as $s) {
            if ($s[1] < $limit && "{$s[1]}-{$s[2]}" !== $id) {
                dav($c, ['-X', 'DELETE', remote_base($c) . "/{$s[1]}-{$s[2]}/"], $o2);
                $log[] = "удалена старая копия в хранилище {$s[1]}-{$s[2]}";
            }
        }
    }
    return $log;
}

/* ---------- Развёртывание сайта из Git ---------- */

function git_conf(string $domain): ?array
{
    $c = json_decode((string) @file_get_contents(GIT_ETC . "/$domain.json"), true);
    return is_array($c) ? $c : null;
}

function git_site(string $domain): array
{
    $domain = strtolower($domain);
    $sites = preg_match(DOMAIN_RE, $domain) ? load_sites(false) : [];
    if (!isset($sites[$domain])) {
        fail('Сайт не найден');
    }
    $root = $sites[$domain]['root'] ? realpath($sites[$domain]['root']) : false;
    if (!$root || !is_dir($root)) {
        fail('У сайта нет каталога с файлами (например, это прокси на приложение).');
    }
    $user = owner_name($root);
    if ($user === null) {
        fail('Каталог сайта принадлежит root. Развёртывание из Git выполняется от имени владельца сайта: смените владельца каталога.');
    }
    return ['domain' => $domain, 'root' => $root, 'user' => $user];
}

function git_info(string $domain): array
{
    $s = git_site($domain);
    $c = git_conf($s['domain']);
    return ['domain' => $s['domain'], 'root' => $s['root'], 'user' => $s['user'], 'configured' => $c !== null,
        'repo' => $c ? preg_replace('~//[^/@]+@~', '//***@', (string) $c['repo']) : '', 'branch' => $c['branch'] ?? 'main',
        'pubkey' => $c ? trim((string) @file_get_contents(GIT_ETC . "/{$s['domain']}.key.pub")) : '',
        'token' => $c['token'] ?? '', 'last' => $c['last'] ?? null, 'git' => which(['git']) !== null];
}

function git_list(): array
{
    $out = [];
    foreach (glob(GIT_ETC . '/*.json') ?: [] as $f) {
        $c = json_decode((string) file_get_contents($f), true);
        if (is_array($c)) {
            $out[basename($f, '.json')] = ['repo' => preg_replace('~//[^/@]+@~', '//***@', (string) $c['repo']), 'branch' => $c['branch'], 'last' => $c['last'] ?? null];
        }
    }
    return $out;
}

function git_setup(): void
{
    $in = stdin_json();
    $s = git_site((string) ($in['domain'] ?? ''));
    $repo = trim((string) ($in['repo'] ?? ''));
    $branch = trim((string) ($in['branch'] ?? 'main'));
    if (!preg_match(GIT_URL_RE, $repo) || $repo[0] === '-') {
        fail("Адрес репозитория должен выглядеть так:\n  git@github.com:имя/репозиторий.git\n  https://gitlab.com/имя/репозиторий.git");
    }
    if (!preg_match('~^[A-Za-z0-9._/\-]{1,100}$~', $branch) || $branch[0] === '-') {
        fail('Некорректное имя ветки');
    }
    if (!which(['git'])) {
        apt_install(['git']);
    }
    if (!which(['ssh-keygen'])) {
        apt_install(['openssh-client']);
    }
    if (!is_dir(GIT_ETC)) {
        mkdir(GIT_ETC, 0700, true);
    }
    $key = GIT_ETC . "/{$s['domain']}.key";
    if (!is_file($key)) {
        if (run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'dewiar-panel:' . $s['domain'], '-f', $key], $o) !== 0) {
            fail("Не удалось создать ключ доступа:\n$o");
        }
    }
    $old = git_conf($s['domain']) ?? [];
    $c = ['repo' => $repo, 'branch' => $branch, 'token' => $old['token'] ?? bin2hex(random_bytes(16)), 'last' => $old['last'] ?? null];
    file_put_contents(GIT_ETC . "/{$s['domain']}.json", json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    chmod(GIT_ETC . "/{$s['domain']}.json", 0600);
    echo "Репозиторий привязан к сайту {$s['domain']}.\n";
    echo strpos($repo, 'https://') === 0 ? "Для закрытого репозитория по HTTPS укажите токен доступа прямо в адресе: https://ТОКЕН@github.com/имя/репозиторий.git\n"
        : "Добавьте ключ со страницы в настройки репозитория (Deploy keys) с правом только на чтение, затем нажмите «Развернуть».\n";
    exit(0);
}

function git_deploy(string $domain, bool $force): void
{
    $s = git_site($domain);
    $c = git_conf($s['domain']);
    if (!$c) {
        fail('Сначала привяжите репозиторий к сайту.');
    }
    $gd = GIT_VAR . "/{$s['domain']}.git";
    $home = GIT_VAR . "/{$s['domain']}.home";
    $first = !is_dir($gd);
    if ($first) {
        $files = array_values(array_diff(scandir($s['root']), ['.', '..', 'index.html', '.well-known']));
        if ($files && !$force) {
            fail("В каталоге сайта уже есть файлы (" . count($files) . ").\nПервое развёртывание заменит файлы, которые есть в репозитории. Остальные останутся на месте.\n"
                . "Если вы согласны, нажмите «Развернуть с заменой»: перед этим панель сохранит архив текущих файлов.");
        }
        if ($files) {
            $bk = '/var/backups/dewiar-panel/git-before';
            if (!is_dir($bk)) {
                mkdir($bk, 0700, true);
            }
            $arch = "$bk/{$s['domain']}-" . date('Ymd-His') . '.tar.gz';
            if (run(['tar', '-czf', $arch, '-C', dirname($s['root']), basename($s['root'])], $o) > 1) {
                fail("Не удалось сохранить текущие файлы, развёртывание отменено:\n$o");
            }
            echo "Текущие файлы сохранены: $arch\n";
        }
    }
    foreach ([GIT_VAR, $home, "$home/.ssh"] as $d) {
        if (!is_dir($d)) {
            mkdir($d, 0711, true);
        }
    }
    copy(GIT_ETC . "/{$s['domain']}.key", "$home/key");
    chmod("$home/key", 0600);
    if ($first) {
        mkdir($gd, 0700, true);
    }
    run(['chown', '-R', $s['user'], $home, $gd], $o);
    chmod($home, 0700);
    $env = ['HOME' => $home, 'GIT_TERMINAL_PROMPT' => '0',
        'GIT_SSH_COMMAND' => "ssh -i $home/key -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=$home/.ssh/known_hosts -o BatchMode=yes -o ConnectTimeout=20"];
    $git = ['git', '-c', 'protocol.ext.allow=never', '-c', 'protocol.file.allow=' . GIT_FILE_PROTO, '-c', 'safe.directory=*', '--git-dir=' . $gd, '--work-tree=' . $s['root']];
    $log = '';
    $step = function (array $args) use ($s, $git, $env, &$log): int {
        $rc = run_as($s['user'], array_merge($git, $args), $o, $env);
        $log .= trim((string) $o) . "\n";
        return $rc;
    };
    $ok = true;
    if ($first) {
        $ok = $step(['init', '-q']) === 0 && $step(['remote', 'add', 'origin', $c['repo']]) === 0;
    } else {
        $step(['remote', 'set-url', 'origin', $c['repo']]);
    }
    $ok = $ok && $step(['fetch', '--depth', '1', '--no-tags', 'origin', $c['branch']]) === 0 && $step(['checkout', '-f', '--detach', 'FETCH_HEAD']) === 0;
    $commit = '';
    if ($ok) {
        run_as($s['user'], array_merge($git, ['log', '-1', '--format=%h %s']), $commit, $env);
    } elseif ($first) {
        run(['rm', '-rf', $gd], $o); // неудачная первая попытка не должна мешать следующей
    }
    $log = preg_replace('~//[^/@\s]+@~', '//***@', trim($log));
    $c['last'] = ['time' => time(), 'ok' => $ok, 'commit' => mb_substr(trim((string) $commit), 0, 120), 'log' => mb_substr((string) $log, -1500)];
    file_put_contents(GIT_ETC . "/{$s['domain']}.json", json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    if (!$ok) {
        $hint = stripos((string) $log, 'permission denied') !== false || stripos((string) $log, 'could not read') !== false || stripos((string) $log, 'authentication') !== false
            ? "\n\nРепозиторий не пускает сервер. Проверьте, что ключ со страницы добавлен в Deploy keys репозитория (или что в адресе указан токен)." : '';
        fail("Развёртывание не удалось:\n$log$hint");
    }
    echo $log !== '' ? "$log\n" : '';
    echo 'Развёрнуто: ' . trim((string) $commit) . "\nФайлы сайта обновлены. Файлы, которых нет в репозитории (загрузки, настройки), не тронуты.\n";
    exit(0);
}

/** Вызов из веб-хука GitHub/GitLab: проверяем секрет и запускаем развёртывание в фоне. */
function git_hook(string $domain, string $token): void
{
    $domain = strtolower($domain);
    $c = preg_match(DOMAIN_RE, $domain) ? git_conf($domain) : null;
    if (!$c || !preg_match('/^[a-f0-9]{32}$/', $token) || !hash_equals((string) $c['token'], $token)) {
        fail('denied');
    }
    if (time() - (int) ($c['hook_at'] ?? 0) < 20) {
        echo "busy\n";
        exit(0);
    }
    $c['hook_at'] = time();
    file_put_contents(GIT_ETC . "/$domain.json", json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    run(['systemd-run', '--no-block', '--collect', '--unit', 'dewiar-git-' . substr(md5($domain), 0, 8) . '-' . time(), '/usr/local/sbin/dewiar-helper', 'git-deploy', $domain], $o);
    echo "ok\n";
    exit(0);
}

function git_remove(string $domain): void
{
    $domain = strtolower($domain);
    if (!preg_match(DOMAIN_RE, $domain) || !git_conf($domain)) {
        fail('Репозиторий к этому сайту не привязан');
    }
    foreach (["$domain.json", "$domain.key", "$domain.key.pub"] as $f) {
        @unlink(GIT_ETC . "/$f");
    }
    run(['rm', '-rf', GIT_VAR . "/$domain.git", GIT_VAR . "/$domain.home"], $o);
    echo "Репозиторий отвязан от сайта $domain. Файлы сайта остались на месте.\n";
    exit(0);
}

/* ---------- Проверка файлов сайтов на вредоносный код ---------- */

/** Признаки: [уровень, пояснение, регулярное выражение]. Уровень 2 — почти наверняка вредоносный код, 1 — подозрительно. */
function scan_rules(): array
{
    $req = '\$_(?:POST|GET|REQUEST|COOKIE|SERVER)';
    return [
        [2, 'Скрытый код: выполнение зашифрованной строки', '/\b(?:eval|assert)\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|urldecode|hex2bin)\s*\(/i'],
        [2, 'Многослойная расшифровка кода', '/\b(?:base64_decode|gzinflate|gzuncompress|str_rot13)\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|str_rot13|strrev)\s*\(/i'],
        [2, 'Выполняет код, присланный в запросе', '/\b(?:eval|assert)\s*\(\s*(?:stripslashes\s*\(\s*)?' . $req . '/i'],
        [2, 'Выполняет команды сервера, присланные в запросе', '/\b(?:system|exec|passthru|shell_exec|popen|proc_open)\s*\(\s*(?:stripslashes\s*\(\s*)?' . $req . '/i'],
        [2, 'Вызывает функцию, имя которой прислано в запросе', '/' . $req . '\s*\[[^\]]{1,40}\]\s*\(\s*' . $req . '/i'],
        [2, 'Известная веб-оболочка для управления взломанным сайтом', '/FilesMan|c99shell|r57shell|b374k|WSO\s+\d\.\d|IndoXploit|AnonymousFox|alfa[\s_-]?shell|Mini\s?Shell|p0wny/i'],
        [2, 'Сохраняет на сервер файл, присланный в запросе, под именем из запроса', '/(?:file_put_contents|fwrite)\s*\(\s*' . $req . '[^;]{0,80}' . $req . '/i'],
        [1, 'Устаревший способ выполнения кода через preg_replace', '/preg_replace\s*\(\s*([\'"])(.)(?:(?!\2).){0,200}\2[a-z]*e[a-z]*\1/i'],
        [1, 'Создаёт функцию из данных запроса', '/create_function\s*\([^;]{0,120}' . $req . '/i'],
        [1, 'Собирает имя функции по частям, чтобы скрыть её', '/\$\w+\s*=\s*[\'"](?:b[\'".\s]+a[\'".\s]+s[\'".\s]+e|as[\'".\s]+se[\'".\s]+rt|ev[\'".\s]+al)/i'],
    ];
}

function scan_file(string $path, string $rel, array $rules): ?array
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $isPhp = in_array($ext, ['php', 'phtml', 'php5', 'php7', 'php8', 'pht', 'inc', 'module'], true);
    $isImg = in_array($ext, ['ico', 'jpg', 'jpeg', 'png', 'gif', 'svg', 'txt'], true);
    if (!$isPhp && !$isImg) {
        return null;
    }
    $size = @filesize($path);
    if ($size === false || $size === 0 || $size > 3145728) {
        return null;
    }
    $data = (string) @file_get_contents($path);
    $hit = null;
    if ($isImg) {
        if ($ext !== 'txt' && $ext !== 'svg' && preg_match('/<\?php\s/i', $data, $m, PREG_OFFSET_CAPTURE)) {
            $hit = [2, 'PHP-код внутри файла, который выдаёт себя за картинку', $m[0][1]];
        } else {
            return null;
        }
    }
    if (!$hit) {
        foreach ($rules as $r) {
            if (preg_match($r[2], $data, $m, PREG_OFFSET_CAPTURE) && ($hit === null || $r[0] > $hit[0])) {
                $hit = [$r[0], $r[1], $m[0][1]];
                if ($r[0] === 2) {
                    break;
                }
            }
        }
    }
    if (!$hit && $isPhp) {
        if (preg_match('~/(?:uploads?|files|images|img|media|cache|tmp)/[^/]*$~i', '/' . $rel) && strpos($rel, 'index.php') === false) {
            $hit = [1, 'PHP-файл в каталоге для загрузок: обычно там бывают только картинки и документы', 0];
        } elseif (basename($path)[0] === '.') {
            $hit = [1, 'Скрытый PHP-файл (имя начинается с точки)', 0];
        } elseif (preg_match('/^[^\n]{20000,}$/m', $data, $m, PREG_OFFSET_CAPTURE) && preg_match('/\beval\s*\(/', $data)) {
            $hit = [1, 'Очень длинная строка нечитаемого кода с выполнением через eval', $m[0][1]];
        }
    }
    if (!$hit) {
        return null;
    }
    $snip = substr($data, max(0, $hit[2] - 40), 220);
    $snip = preg_replace('/[^\x20-\x7E\x{0400}-\x{04FF}]+/u', ' ', mb_convert_encoding($snip, 'UTF-8', 'UTF-8')) ?? '';
    return ['level' => $hit[0], 'why' => $hit[1], 'snippet' => trim($snip), 'size' => $size, 'mtime' => (int) @filemtime($path)];
}

function scan_run(): void
{
    if (!is_dir(SCAN_DIR)) {
        mkdir(SCAN_DIR, 0700, true);
    }
    @set_time_limit(0);
    ini_set('memory_limit', '512M');
    $rules = scan_rules();
    $started = time();
    $found = [];
    $files = 0;
    $seen = [];
    $sitesDone = 0;
    $sites = load_sites(false);
    $progress = function (string $now) use (&$files, &$found, &$sitesDone, $sites, $started) {
        file_put_contents(SCAN_DIR . '/progress.json', json_encode(['started' => $started, 'site' => $now, 'files' => $files, 'found' => count($found), 'done' => $sitesDone, 'total' => count($sites)]));
    };
    foreach ($sites as $s) {
        $root = $s['root'] ? realpath($s['root']) : false;
        $sitesDone++;
        if (!$root || !is_dir($root) || substr_count($root, '/') < 2 || isset($seen[$root])) {
            continue;
        }
        $seen[$root] = true;
        $progress($s['domain']);
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), function ($f) {
            return !($f->isDir() && in_array($f->getFilename(), ['node_modules', '.git'], true)) && !$f->isLink();
        }), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $files++;
            $path = $f->getPathname();
            $r = scan_file($path, substr($path, strlen($root) + 1), $rules);
            if ($r) {
                $found[] = ['id' => substr(md5($path), 0, 12), 'domain' => $s['domain'], 'path' => $path] + $r;
                if (count($found) >= 2000) {
                    break 2;
                }
            }
            if ($files % 2000 === 0) {
                $progress($s['domain']);
            }
        }
    }
    usort($found, function ($a, $b) {
        return [$b['level'], $b['mtime']] <=> [$a['level'], $a['mtime']];
    });
    file_put_contents(SCAN_DIR . '/report.json', json_encode(['started' => $started, 'finished' => time(), 'files' => $files, 'found' => $found], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    @unlink(SCAN_DIR . '/progress.json');
    echo "Проверено файлов: $files, подозрительных: " . count($found) . "\n";
    exit(0);
}

function scan_report(): array
{
    $rep = json_decode((string) @file_get_contents(SCAN_DIR . '/report.json'), true);
    $prog = json_decode((string) @file_get_contents(SCAN_DIR . '/progress.json'), true);
    if (is_array($prog) && time() - (int) @filemtime(SCAN_DIR . '/progress.json') > 1800) {
        $prog = null; // проверка оборвалась
    }
    $quar = [];
    foreach (glob(QUAR_DIR . '/*.json') ?: [] as $f) {
        $q = json_decode((string) file_get_contents($f), true);
        if (is_array($q)) {
            $quar[] = $q;
        }
    }
    if (is_array($rep)) {
        $rep['found'] = array_values(array_filter($rep['found'], function ($x) {
            return is_file($x['path']);
        }));
    }
    return ['report' => is_array($rep) ? $rep : null, 'progress' => is_array($prog) ? $prog : null, 'quarantine' => $quar];
}

function scan_quarantine(string $id): void
{
    $rep = json_decode((string) @file_get_contents(SCAN_DIR . '/report.json'), true);
    foreach ($rep['found'] ?? [] as $x) {
        if ($x['id'] === $id && is_file($x['path'])) {
            if (!is_dir(QUAR_DIR)) {
                mkdir(QUAR_DIR, 0700, true);
            }
            $st = stat($x['path']);
            $meta = ['id' => $id, 'path' => $x['path'], 'domain' => $x['domain'], 'why' => $x['why'], 'uid' => $st['uid'], 'gid' => $st['gid'], 'mode' => $st['mode'] & 0777, 'time' => time()];
            if (!@rename($x['path'], QUAR_DIR . "/$id.bin")) {
                if (!@copy($x['path'], QUAR_DIR . "/$id.bin") || !@unlink($x['path'])) {
                    fail('Не удалось переместить файл в карантин');
                }
            }
            chmod(QUAR_DIR . "/$id.bin", 0600);
            file_put_contents(QUAR_DIR . "/$id.json", json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            echo "Файл перемещён в карантин и больше не выполняется:\n{$x['path']}\nЕсли сайт после этого сломался, файл можно вернуть.\n";
            exit(0);
        }
    }
    fail('Файл не найден. Запустите проверку заново.');
}

function scan_restore(string $id): void
{
    $q = preg_match('/^[a-f0-9]{12}$/', $id) ? json_decode((string) @file_get_contents(QUAR_DIR . "/$id.json"), true) : null;
    if (!is_array($q) || !is_file(QUAR_DIR . "/$id.bin")) {
        fail('Файл в карантине не найден');
    }
    if (file_exists($q['path'])) {
        fail('На прежнем месте уже есть файл с таким именем');
    }
    if (!@rename(QUAR_DIR . "/$id.bin", $q['path']) && !(@copy(QUAR_DIR . "/$id.bin", $q['path']) && @unlink(QUAR_DIR . "/$id.bin"))) {
        fail('Не удалось вернуть файл: проверьте, что каталог существует');
    }
    @chown($q['path'], (int) $q['uid']);
    @chgrp($q['path'], (int) $q['gid']);
    @chmod($q['path'], (int) $q['mode']);
    unlink(QUAR_DIR . "/$id.json");
    echo "Файл возвращён на место: {$q['path']}\n";
    exit(0);
}

function scan_purge(string $id): void
{
    if (!preg_match('/^[a-f0-9]{12}$/', $id) || !is_file(QUAR_DIR . "/$id.json")) {
        fail('Файл в карантине не найден');
    }
    @unlink(QUAR_DIR . "/$id.bin");
    unlink(QUAR_DIR . "/$id.json");
    echo "Файл удалён окончательно.\n";
    exit(0);
}

/* ---------- Доступность сайтов ---------- */

function checks_read(): array
{
    $h = json_decode((string) @file_get_contents(CHECK_FILE), true);
    return is_array($h) ? $h : [];
}

/** Запрашивает главную страницу каждого сайта прямо на сервере и запоминает код ответа и время. */
function sitecheck_run(): void
{
    if (!which(['curl'])) {
        return;
    }
    $args = ['curl', '-s', '--parallel', '--parallel-max', '8', '--max-time', '15', '--connect-timeout', '6', '-A', 'DewiarPanel-Check/1.0'];
    $n = 0;
    foreach (load_sites(false) as $d => $s) {
        if ($d[0] === '*') {
            continue;
        }
        $ssl = $s['ssl'] && $s['cert'];
        $ip = '127.0.0.1';
        foreach ($s['listens'] as $l) { // сайт слушает конкретный адрес сервера: спрашиваем по нему
            if ($l[1] === (bool) $ssl && preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $l[0], $m)) {
                $ip = $m[1];
                break;
            }
        }
        $port = $ssl ? 443 : 80;
        if ($n++ > 0) {
            $args[] = '--next';
            array_push($args, '-s', '--max-time', '15', '--connect-timeout', '6', '-A', 'DewiarPanel-Check/1.0');
        }
        array_push($args, '--resolve', "$d:$port:$ip", '-o', '/dev/null', '-w', "$d\t%{http_code}\t%{time_total}\t%{exitcode}\n", ($ssl ? 'https' : 'http') . "://$d/");
    }
    if ($n === 0) {
        return;
    }
    run($args, $out);
    $h = checks_read();
    $now = time();
    $seen = [];
    foreach (explode("\n", (string) $out) as $line) {
        $c = explode("\t", trim($line));
        if (count($c) === 4 && preg_match(DOMAIN_RE, $c[0])) {
            $seen[$c[0]] = true;
            $h[$c[0]][] = [$now, (int) $c[1], (int) round((float) str_replace(',', '.', $c[2]) * 1000), (int) $c[3]];
            $h[$c[0]] = array_slice($h[$c[0]], -288); // сутки при проверке раз в 5 минут
        }
    }
    foreach (array_keys($h) as $d) {
        if (!isset($seen[$d]) && $now - (int) (end($h[$d])[0] ?? 0) > 86400) {
            unset($h[$d]);
        }
    }
    if (!is_dir(dirname(CHECK_FILE))) {
        mkdir(dirname(CHECK_FILE), 0700, true);
    }
    file_put_contents(CHECK_FILE, json_encode($h), LOCK_EX);
}

/** Оценка одного замера: ok — сайт отвечает, warn — отвечает с замечанием, bad — не работает. */
function check_state(array $r): array
{
    [$t, $code, $ms, $exit] = $r;
    if ($exit === 60 || $exit === 51) {
        return ['bad', 'Проблема с сертификатом'];
    }
    if ($code === 0) {
        return ['bad', $exit === 28 ? 'Не ответил за 15 секунд' : 'Не отвечает'];
    }
    if ($code >= 500) {
        return ['bad', "Ошибка сервера $code"];
    }
    if ($code === 404) {
        return ['warn', 'Главная страница не найдена (404)'];
    }
    if ($ms > 5000) {
        return ['warn', 'Отвечает медленно'];
    }
    return ['ok', $code >= 300 && $code < 400 ? "Перенаправляет ($code)" : ($code === 401 ? 'Закрыт паролем (401)' : ($code === 403 ? 'Доступ запрещён (403)' : 'Работает'))];
}

function sitecheck_report(): array
{
    $out = [];
    foreach (checks_read() as $d => $rows) {
        $last = end($rows);
        $up = 0;
        $sum = 0;
        foreach ($rows as $r) {
            $up += check_state($r)[0] !== 'bad' ? 1 : 0;
            $sum += $r[2];
        }
        $st = check_state($last);
        $out[] = ['domain' => $d, 'state' => $st[0], 'text' => $st[1], 'code' => $last[1], 'ms' => $last[2], 'time' => $last[0],
            'uptime' => round(100 * $up / count($rows), 1), 'avg' => (int) round($sum / count($rows)), 'checks' => count($rows),
            'spark' => array_map(function ($r) {
                return [$r[2], check_state($r)[0] === 'bad' ? 0 : 1];
            }, array_slice($rows, -48))];
    }
    usort($out, function ($a, $b) {
        $o = ['bad' => 0, 'warn' => 1, 'ok' => 2];
        return [$o[$a['state']], $a['domain']] <=> [$o[$b['state']], $b['domain']];
    });
    return $out;
}

/* ---------- Docker ---------- */

function docker_list(): array
{
    if (!which(['docker'])) {
        return ['installed' => false, 'containers' => []];
    }
    $rc = run(['docker', 'ps', '-a', '--format', '{{.ID}}\t{{.Names}}\t{{.Image}}\t{{.State}}\t{{.Status}}\t{{.Ports}}'], $out);
    if ($rc !== 0) {
        return ['installed' => true, 'error' => trim((string) $out), 'containers' => []];
    }
    $stats = [];
    run(['docker', 'stats', '--no-stream', '--format', '{{.ID}}\t{{.CPUPerc}}\t{{.MemUsage}}'], $so);
    foreach (explode("\n", (string) $so) as $line) {
        $c = explode("\t", $line);
        if (count($c) === 3) {
            $stats[$c[0]] = [$c[1], trim(explode('/', $c[2])[0])];
        }
    }
    $list = [];
    foreach (explode("\n", trim((string) $out)) as $line) {
        $c = explode("\t", $line);
        if (count($c) >= 5) {
            $list[] = ['id' => $c[0], 'name' => $c[1], 'image' => $c[2], 'state' => $c[3], 'status' => $c[4], 'ports' => $c[5] ?? '',
                'cpu' => $stats[$c[0]][0] ?? '', 'mem' => $stats[$c[0]][1] ?? ''];
        }
    }
    return ['installed' => true, 'containers' => $list];
}

function docker_action(string $action, string $id): void
{
    if (!in_array($action, ['start', 'stop', 'restart'], true) || !preg_match('/^[a-f0-9]{12,64}$/', $id)) {
        fail('Некорректный запрос');
    }
    $rc = run(['docker', $action, $id], $out);
    $names = ['start' => 'запущен', 'stop' => 'остановлен', 'restart' => 'перезапущен'];
    echo $rc === 0 ? "Контейнер {$names[$action]}.\n" : "Не удалось:\n" . trim((string) $out) . "\n";
    exit($rc === 0 ? 0 : 1);
}

function docker_logs(string $id): void
{
    if (!preg_match('/^[a-f0-9]{12,64}$/', $id)) {
        fail('Некорректный запрос');
    }
    run(['docker', 'logs', '--tail', '200', '--timestamps', $id], $out);
    echo mb_substr((string) $out, -60000);
    exit(0);
}

/* ---------- Диагностический пакет для обращения к разработчику ---------- */

/** Вырезает из текста пароли, токены, ключи и почтовые адреса. */
function scrub(string $t): string
{
    $t = preg_replace('/-----BEGIN [A-Z ]+-----.*?-----END [A-Z ]+-----/s', '[ключ скрыт]', $t) ?? $t;
    $t = preg_replace('/\b\d{6,12}:[A-Za-z0-9_\-]{30,60}\b/', '[токен скрыт]', $t) ?? $t;
    $t = preg_replace('~(https?://)[^/@\s]+@~i', '$1[скрыто]@', $t) ?? $t;
    $t = preg_replace('/([?&](?:t|token|key|csrf|password|pass|secret)=)[^&\s"\']+/i', '$1[скрыто]', $t) ?? $t;
    $t = preg_replace('/(\b[^\s=:]*(?:password|passwd|secret|token|api[_-]?key|authorization|auth_basic_user_file)[^\s=:]*["\']?[ \t]*[=:]?[ \t]*)[^\n;]+/i', '$1[скрыто]', $t) ?? $t;
    $t = preg_replace('/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[a-z]{2,})/i', '***@$1', $t) ?? $t;
    return $t;
}

function tail_log(array $cmd, int $max = 12000): string
{
    run($cmd, $o);
    return scrub(mb_substr((string) $o, -$max));
}

function diag_bundle(array $opt): array
{
    $os = preg_match('/^PRETTY_NAME="?([^"\n]+)/m', (string) @file_get_contents('/etc/os-release'), $m) ? $m[1] : PHP_OS;
    run([NGINX_BIN, '-v'], $nv);
    $ab = which(['apache2', 'httpd']);
    $av = '';
    if ($ab) {
        run([$ab, '-v'], $av);
    }
    $tools = [];
    foreach (['curl', 'tar', 'git', 'ufw', 'fail2ban-client', 'cscli', 'docker', 'doveadm', 'exim4', 'postqueue', 'proftpd', 'mariadb', 'mysql', 'apt-get', 'yum', 'ss', 'runuser', 'ssh-keygen', 'nvidia-smi'] as $t) {
        if (which([$t])) {
            $tools[] = $t;
        }
    }
    $units = [];
    foreach (['dewiar-panel.service', 'dewiar-metrics.timer', 'dewiar-alerts.timer', 'dewiar-backup.timer'] as $u) {
        run(['systemctl', 'is-active', $u], $st);
        $units[$u] = trim((string) $st);
    }
    run(['systemctl', 'show', '-p', 'NRestarts', '--value', 'dewiar-panel.service'], $restarts);
    run(['df', '-hP', '-x', 'tmpfs', '-x', 'devtmpfs', '-x', 'squashfs', '-x', 'overlay'], $df);
    $d = ['generated' => date('c'), 'panel' => trim((string) @file_get_contents('/opt/dewiar-panel/VERSION')), 'os' => $os, 'kernel' => php_uname('r'), 'sudo' => trim(explode("\n", (string) @shell_exec('sudo -V 2>/dev/null'))[0]), 'php_panel' => PHP_VERSION,
        'php_ext' => array_values(array_intersect(['mbstring', 'openssl', 'curl', 'zlib', 'posix', 'iconv', 'json'], array_map('strtolower', get_loaded_extensions()))),
        'nginx' => trim((string) $nv), 'apache' => trim(explode("\n", (string) $av)[0]), 'tools' => $tools, 'units' => $units, 'panel_restarts' => trim((string) $restarts),
        'acme' => is_executable(ACME), 'disk' => trim((string) $df), 'load' => sys_getloadavg(), 'services' => list_services()];

    $names = [];
    $rc = run([NGINX_BIN, '-T'], $dump);
    if (strpos((string) $dump, '# configuration file ') === false) {
        $d['nginx_error'] = scrub(mb_substr((string) $dump, 0, 3000));
    } else {
        $sites = [];
        foreach (load_sites(true) as $s) {
            $names = array_merge($names, $s['names']);
            $sites[] = ['domain' => $s['domain'], 'names' => count($s['names']), 'ssl' => $s['ssl'], 'cert' => $s['cert'] ? basename(dirname($s['cert'])) . '/' . basename($s['cert']) : null,
                'cert_days' => $s['cert_info'] ? (int) floor(($s['cert_info']['not_after'] - time()) / 86400) : null, 'issuer' => $s['cert_info']['issuer'] ?? null,
                'root' => $s['root'], 'root_exists' => $s['root'] ? is_dir($s['root']) : false, 'backend' => $s['backend'], 'wildcard' => $s['wildcard'], 'managed' => $s['managed'], 'files' => $s['files']];
        }
        $d['sites'] = $sites;
        $o = site_options();
        unset($o['domains']);
        $d['site_options'] = $o;
        if (!empty($opt['nginx'])) {
            $d['nginx_config'] = mb_substr(scrub((string) $dump), 0, 300000);
        }
    }
    $d['log_panel'] = tail_log(['journalctl', '-u', 'dewiar-panel', '-n', '150', '--no-pager', '-o', 'short-iso']);
    $d['log_alerts'] = tail_log(['journalctl', '-u', 'dewiar-alerts', '-n', '25', '--no-pager', '-o', 'short-iso'], 4000);
    $d['log_backup'] = tail_log(['journalctl', '-u', 'dewiar-backup', '-n', '25', '--no-pager', '-o', 'short-iso'], 4000);
    if (empty($opt['domains']) && $names) { // имена сайтов заменяются на условные
        $names = array_values(array_unique($names));
        usort($names, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        $map = [];
        foreach ($names as $i => $n) {
            $map[$n] = 'site' . ($i + 1) . '.example';
        }
        $json = strtr((string) json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $map);
        $d = json_decode($json, true) ?: $d;
        $d['domains_hidden'] = true;
    }
    return $d;
}

/* ---------- Снимки сайтов для карточек ---------- */

function shot_dir(): string
{
    $panel = is_file(PANEL_CFG) ? (array) (include PANEL_CFG) : [];
    $d = (string) ($panel['data_dir'] ?? '/var/lib/dewiar-panel') . '/shots';
    if (!is_dir($d)) {
        mkdir($d, 0755, true);
    }
    return $d;
}

function shot_browser(): ?string
{
    return which(['google-chrome-stable', 'google-chrome', 'chromium', 'chromium-browser']);
}

const SHOT_NEED = "Снимок делает сам сервер, а не браузер на вашем компьютере: серверу нужна своя программа-браузер, которая работает без окна.\nСейчас её на сервере нет. Установите её кнопкой «Установить браузер для снимков» на вкладке «Сайты».";

/**
 * Ставит на сервер браузер для снимков. В Debian это пакет chromium. В Ubuntu Chromium поставляется только
 * как snap-пакет, который не запускается от пользователя без прав, поэтому там ставится Google Chrome
 * из официального пакета Google.
 */
function shot_setup(): void
{
    if ($b = shot_browser()) {
        echo "Браузер для снимков уже установлен: $b\n";
    } else {
        if (!which(['apt-get'])) {
            fail('Автоматическая установка поддерживается на Debian и Ubuntu. На этом сервере установите Chromium или Google Chrome вручную.');
        }
        putenv('DEBIAN_FRONTEND=noninteractive');
        $ubuntu = (bool) preg_match('/^ID=ubuntu$/m', (string) @file_get_contents('/etc/os-release'));
        run(['dpkg', '--print-architecture'], $arch);
        $arch = trim((string) $arch);
        $done = false;
        if (!$ubuntu) {
            echo "Устанавливаю пакет chromium…\n";
            $done = run(['apt-get', 'install', '-y', '--no-install-recommends', 'chromium'], $out) === 0 && shot_browser() !== null;
            if (!$done) {
                echo "Пакет chromium поставить не удалось:\n" . mb_substr(trim((string) $out), -400) . "\n";
            }
        }
        if (!$done) {
            if ($arch !== 'amd64') {
                fail("Для процессора $arch готового пакета нет. Установите Chromium вручную так, чтобы команда chromium запускалась без snap.");
            }
            echo "Скачиваю Google Chrome с dl.google.com…\n";
            $deb = sys_get_temp_dir() . '/dewiar-chrome-' . bin2hex(random_bytes(6)) . '.deb';
            $url = 'https://dl.google.com/linux/direct/google-chrome-stable_current_amd64.deb';
            $rc = run(['curl', '-fsSL', '--max-time', '300', '--connect-timeout', '15', '-o', $deb, $url], $out);
            $proxy = function_exists('ai_cfg') ? (string) (ai_cfg()['proxy'] ?? '') : '';
            if ($rc !== 0 && $proxy !== '') { // напрямую не вышло: пробуем через прокси, заданный для ИИ-помощника
                echo "Напрямую скачать не удалось, пробую через прокси…\n";
                $k = sys_get_temp_dir() . '/dewiar-curl-' . bin2hex(random_bytes(6));
                file_put_contents($k, 'proxy = "' . addcslashes($proxy, '"\\') . "\"\n");
                chmod($k, 0600);
                $rc = run(['curl', '-fsSL', '--max-time', '300', '--connect-timeout', '15', '-K', $k, '-o', $deb, $url], $out);
                @unlink($k);
            }
            if ($rc !== 0 || run(['dpkg-deb', '--field', $deb, 'Package'], $pkg) !== 0 || trim((string) $pkg) !== 'google-chrome-stable') {
                @unlink($deb);
                fail("Не удалось скачать Google Chrome с dl.google.com." . (trim((string) $out) !== '' ? "\n" . mb_substr(trim((string) $out), -300) : '')
                    . "\nПроверьте, что сервер выходит в интернет. Если Google с сервера недоступен, укажите прокси в разделе «ИИ-помощник» → «Подключение» и повторите.");
            }
            echo "Устанавливаю (это занимает 1–3 минуты)…\n";
            $rc = run(['apt-get', 'install', '-y', '--no-install-recommends', $deb], $out);
            @unlink($deb);
            if ($rc !== 0 || !shot_browser()) {
                fail("Не удалось установить Google Chrome:\n" . mb_substr(trim((string) $out), -700));
            }
        }
        echo 'Браузер установлен: ' . shot_browser() . "\n";
    }
    // Проверяем на первом сайте и запускаем снимки остальных в фоне
    $sites = array_values(array_filter(array_keys(load_sites(false)), function ($d) {
        return $d[0] !== '*';
    }));
    if ($sites) {
        echo site_shot((string) $sites[0], true) ? "Пробный снимок сделан: {$sites[0]}.\n" : "Браузер установлен, но пробный снимок {$sites[0]} не получился. Откройте страницу сайта и нажмите «Сделать снимок»: панель покажет причину.\n";
        @unlink(shot_dir() . '/.last');
        if (count($sites) > 1) {
            site_shots_schedule();
            echo 'Снимки остальных сайтов (' . (count($sites) - 1) . ") делаются в фоне: появятся на вкладке «Сайты» в течение нескольких минут.\n";
        }
    }
}

/**
 * Снимок главной страницы сайта. Браузер запускается от пользователя nobody, а не от root и не от панели:
 * страница сайта — чужое содержимое, и у процесса, который её открывает, не должно быть никаких прав.
 */
function site_shot(string $domain, bool $quiet = false): bool
{
    $sites = load_sites(false);
    $domain = strtolower($domain);
    if (!isset($sites[$domain])) {
        if (!$quiet) {
            fail('Домен не найден в конфигурации nginx');
        }
        return false;
    }
    $bin = shot_browser();
    if (!$bin) {
        if (!$quiet) {
            fail(SHOT_NEED);
        }
        return false;
    }
    $tmp = sys_get_temp_dir() . '/dewiar-shot-' . bin2hex(random_bytes(6));
    mkdir($tmp, 0700);
    @chown($tmp, 'nobody');
    $site = $sites[$domain];
    $ssl = $site['ssl'] && $site['cert'];
    $url = ($ssl ? 'https://' : 'http://') . $domain . '/';
    // Сайт лежит на этом же сервере, поэтому браузер открывает его напрямую, минуя внешний адрес:
    // так снимок получается и в закрытой сети, где сервер не видит сам себя по внешнему адресу.
    $ip = '127.0.0.1';
    foreach ((array) ($site['listens'] ?? []) as $l) {
        if ($l[1] === (bool) $ssl && preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', (string) $l[0], $m)) {
            $ip = $m[1];
            break;
        }
    }
    $rules = [];
    foreach (array_slice((array) ($site['names'] ?? [$domain]), 0, 20) as $name) {
        if (preg_match('/^[a-z0-9.\-]+$/i', (string) $name)) {
            $rules[] = "MAP $name $ip";
        }
    }
    $ok = false;
    $log = '';
    foreach ([[], ['--no-sandbox']] as $extra) { // второй вариант — для серверов, где изоляция браузера недоступна (контейнеры)
        run(array_merge(['timeout', '-k', '5', '50', 'runuser', '-u', 'nobody', '--', 'env', 'HOME=' . $tmp, 'XDG_RUNTIME_DIR=' . $tmp, 'XDG_CONFIG_HOME=' . $tmp, 'XDG_CACHE_HOME=' . $tmp,
            $bin, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run', '--disable-extensions', '--mute-audio', '--disable-dev-shm-usage', '--ignore-certificate-errors',
            '--user-data-dir=' . $tmp . '/profile', '--window-size=1280,800', '--force-device-scale-factor=0.5', '--virtual-time-budget=8000', '--host-resolver-rules=' . implode(', ', $rules), '--screenshot=' . $tmp . '/shot.png'], $extra, [$url]), $log);
        if (is_file("$tmp/shot.png") && filesize("$tmp/shot.png") > 1500) {
            $ok = true;
            break;
        }
    }
    if ($ok) {
        $to = shot_dir() . "/$domain.png";
        copy("$tmp/shot.png", $to);
        chmod($to, 0644);
    }
    run(['rm', '-rf', '--', $tmp]);
    if (!$ok && !$quiet) {
        fail("Браузер не смог сделать снимок $url.\n" . mb_substr(trim((string) $log), -600));
    }
    return $ok;
}

/** Обновление снимков всех сайтов: запускается раз в сутки в фоне. */
function site_shots_all(): void
{
    if (!shot_browser()) {
        return;
    }
    $n = 0;
    foreach (array_keys(load_sites(false)) as $domain) {
        $f = shot_dir() . "/$domain.png";
        if ($n < 80 && (!is_file($f) || time() - filemtime($f) > 20 * 3600)) {
            site_shot((string) $domain, true);
            $n++;
        }
    }
    foreach (glob(shot_dir() . '/*.png') ?: [] as $f) { // снимки удалённых сайтов убираем
        if (time() - filemtime($f) > 14 * 86400) {
            @unlink($f);
        }
    }
    echo "Снимков обновлено: $n\n";
}

/** Раз в сутки запускает обновление снимков отдельной задачей, чтобы не задерживать проверки. */
function site_shots_schedule(): void
{
    $stamp = shot_dir() . '/.last';
    if (!shot_browser() || (is_file($stamp) && time() - filemtime($stamp) < 86400)) {
        return;
    }
    touch($stamp);
    run(['systemd-run', '--no-block', '--collect', '--unit', 'dewiar-shots-' . time(), '/usr/local/sbin/dewiar-helper', 'site-shots-all'], $o);
}

/* ---------- Разбор команд ---------- */

function ext_dispatch(string $cmd, array $argv): bool
{
    $a = function (int $i) use ($argv): string {
        return (string) ($argv[$i] ?? '');
    };
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    switch ($cmd) {
        case 'diag-bundle':
            echo json_encode(diag_bundle(stdin_json()), $json);
            return true;
        case 'users':
            $u = [];
            foreach (users_read() as $login => $x) {
                $u[] = ['login' => $login, 'role' => $x['role'], 'totp' => !empty($x['totp'])];
            }
            echo json_encode($u, $json);
            return true;
        case 'user-save':
            user_save();
            return true;
        case 'user-delete':
            user_delete($a(2));
            return true;
        case 'user-totp':
            user_totp($a(2), trim((string) stream_get_contents(STDIN)));
            return true;
        case 'db-create':
            $in = stdin_json();
            [$n, $u, $p] = db_create_core((string) ($in['name'] ?? ''), (string) ($in['user'] ?? ($in['name'] ?? '')), (string) ($in['pass'] ?? ''));
            echo "База данных создана.\n\nБаза:          $n\nПользователь:  $u\nПароль:        $p\nСервер:        localhost\n\nСохраните пароль: в панели он больше не показывается.\n";
            return true;
        case 'app-install':
            app_install();
            return true;
        case 'backup-remote':
            $c = remote_cfg();
            echo json_encode(['on' => $c['on'], 'url' => $c['url'], 'user' => $c['user'], 'has_pass' => $c['pass'] !== ''], $json);
            return true;
        case 'backup-remote-save':
            remote_save();
            return true;
        case 'backup-remote-off':
            @unlink(REMOTE_CFG);
            echo "Выгрузка во внешнее хранилище отключена, сохранённый пароль удалён. Уже выгруженные копии остались в хранилище.\n";
            return true;
        case 'git-info':
            echo json_encode(git_info($a(2)), $json);
            return true;
        case 'site-shot':
            site_shot($a(2));
            echo "Снимок сайта обновлён.\n";
            return true;
        case 'shot-setup':
            shot_setup();
            return true;
        case 'site-shots-all':
            site_shots_all();
            return true;
        case 'git-list':
            echo json_encode(git_list(), $json);
            return true;
        case 'git-setup':
            git_setup();
            return true;
        case 'git-deploy':
            git_deploy($a(2), $a(3) === 'force');
            return true;
        case 'git-hook':
            git_hook($a(2), $a(3));
            return true;
        case 'git-remove':
            git_remove($a(2));
            return true;
        case 'scan-start':
            $rc = run(['systemd-run', '--no-block', '--collect', '--unit', 'dewiar-scan-' . time(), '--nice=15', '/usr/local/sbin/dewiar-helper', 'scan-run'], $o);
            echo $rc === 0 ? "Проверка запущена в фоне. Обновите страницу через пару минут.\n" : "Не удалось запустить проверку:\n$o\n";
            exit($rc === 0 ? 0 : 1);
        case 'scan-run':
            scan_run();
            return true;
        case 'scan-report':
            echo json_encode(scan_report(), $json);
            return true;
        case 'scan-quarantine':
            scan_quarantine($a(2));
            return true;
        case 'scan-restore':
            scan_restore($a(2));
            return true;
        case 'scan-purge':
            scan_purge($a(2));
            return true;
        case 'sitecheck-run':
            sitecheck_run();
            $own = own_run();
            echo 'Сайты проверены.' . ($own ? " Свои проверки выполнены: $own." : '') . "\n";
            return true;
        case 'sitecheck':
            echo json_encode(sitecheck_report(), $json);
            return true;
        case 'docker-list':
            echo json_encode(docker_list(), $json);
            return true;
        case 'docker-start':
        case 'docker-stop':
        case 'docker-restart':
            docker_action(substr($cmd, 7), $a(2));
            return true;
        case 'docker-logs':
            docker_logs($a(2));
            return true;
    }
    return false;
}
