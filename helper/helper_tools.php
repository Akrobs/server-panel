<?php
/**
 * Файловый менеджер сайта и работа с базами данных (Adminer).
 *
 * Файловый менеджер: помощник только определяет папку сайта и её владельца, а сами операции выполняет
 * отдельная программа от этого владельца (app/lib/fm_worker.php), не от root.
 *
 * Adminer: чужая программа, поэтому она работает отдельной службой от пользователя без прав и слушает только
 * 127.0.0.1. Снаружи к ней нет адреса: панель пускает к ней только вошедшего пользователя.
 */
declare(strict_types=1);

const FM_WORKER    = '/opt/dewiar-panel/lib/fm_worker.php';
const DBTOOL_DIR   = '/var/lib/dewiar-dbtool';
const DBTOOL_USER  = 'dewiar-dbtool';
const DBTOOL_UNIT  = '/etc/systemd/system/dewiar-dbtool.service';
const DBTOOL_PORT  = 18894;

/* ---------- Файловый менеджер ---------- */

/** Папка сайта и пользователь, от которого с ней работать: [папка, пользователь]. */
function fm_target(string $domain): array
{
    $domain = strtolower($domain);
    $sites = load_sites(false);
    if (!isset($sites[$domain]) || $domain[0] === '*') {
        fm_fail('Домен не найден в конфигурации nginx');
    }
    $root = (string) ($sites[$domain]['root'] ?? '');
    $real = $root !== '' ? realpath($root) : false;
    if ($real === false || !is_dir($real)) {
        fm_fail('У этого сайта нет папки с файлами на сервере (например, сайт передаёт запросы другому приложению).');
    }
    $base = $real;
    $parent = dirname($real);
    // Если сайт отдаёт подпапку вроде public, показываем папку сайта целиком: код и настройки лежат уровнем выше
    if (in_array(basename($real), ['public', 'public_html', 'web', 'htdocs', 'dist', 'build'], true) && substr_count($parent, '/') >= 3
        && fileowner($parent) === fileowner($real) && fileowner($real) !== 0) {
        $base = $parent;
    }
    if (substr_count($base, '/') < 2 || in_array($base, ['/etc', '/root', '/usr', '/var', '/home', '/opt', '/srv', '/var/www', '/var/lib', '/usr/share'], true)) {
        fm_fail('Папка сайта ' . $base . ' общая для сервера: открывать её в файловом менеджере небезопасно.');
    }
    $uid = (int) fileowner($base);
    $user = '';
    if ($uid !== 0 && function_exists('posix_getpwuid')) {
        $user = (string) (posix_getpwuid($uid)['name'] ?? '');
    }
    if ($user === '') { // папка принадлежит root: работаем от пользователя веб-сервера, изменить он сможет только то, что ему разрешено
        foreach (['www-data', 'nginx', 'nobody'] as $u) {
            if (function_exists('posix_getpwnam') && posix_getpwnam($u)) {
                $user = $u;
                break;
            }
        }
    }
    if ($user === '' || $user === 'root') {
        fm_fail('Не удалось определить пользователя сайта.');
    }
    return [$base, $user];
}

function fm_fail(string $msg): void
{
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit(1);
}

/** Одна операция файлового менеджера: параметры в аргументе, содержимое файла при необходимости в stdin, ответ в stdout. */
function fm_run(string $domain, string $b64): void
{
    $a = json_decode((string) base64_decode($b64, true), true);
    if (!is_array($a) || !in_array($a['op'] ?? '', ['list', 'stat', 'get', 'read', 'write', 'put', 'mkdir', 'newfile', 'rename', 'delete', 'chmod', 'extract', 'pack'], true)) {
        fm_fail('Неизвестная операция');
    }
    [$base, $user] = fm_target($domain);
    $a['base'] = $base; // папку задаёт помощник, а не страница панели
    $cmd = ['runuser', '-u', $user, '--', PHP_BINARY, '-d', 'open_basedir=', '-d', 'disable_functions=', '-d', 'memory_limit=256M', '-d', 'display_errors=0', FM_WORKER,
        base64_encode((string) json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))];
    $p = @proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    if (!is_resource($p)) {
        fm_fail('Не удалось запустить файловый менеджер от пользователя ' . $user);
    }
    exit(proc_close($p));
}

/* ---------- Загрузка файлов из интернета ---------- */

/** Скачивает адрес в файл: напрямую, при неудаче через прокси, заданный для ИИ-помощника. Возвращает текст ошибки или ''. */
function net_fetch(string $url, string $dest, array $headers = [], int $maxTime = 120): string
{
    $args = ['curl', '-fsSL', '--max-time', (string) $maxTime, '--connect-timeout', '12', '-o', $dest];
    foreach ($headers as $h) {
        array_push($args, '-H', $h);
    }
    $rc = run(array_merge($args, [$url]), $out);
    $proxy = function_exists('ai_cfg') ? (string) (ai_cfg()['proxy'] ?? '') : '';
    if ($rc !== 0 && $proxy !== '') {
        $k = (string) tempnam(sys_get_temp_dir(), 'dwk');
        chmod($k, 0600);
        file_put_contents($k, 'proxy = "' . addcslashes($proxy, "\\\"") . "\"\n");
        $rc = run(array_merge($args, ['-K', $k, $url]), $out);
        @unlink($k);
    }
    return $rc === 0 ? '' : (trim((string) $out) !== '' ? mb_substr(trim((string) $out), -300) : 'нет ответа');
}

/* ---------- Adminer ---------- */

function dbtool_alive(): bool
{
    $ctx = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
    return stripos((string) @file_get_contents('http://127.0.0.1:' . DBTOOL_PORT . '/dbtool.php', false, $ctx, 0, 4000), 'adminer') !== false;
}

/** Номер последней версии Adminer и адрес сборки только для MySQL: [версия, адрес] или ['', причина]. */
function dbtool_latest(): array
{
    $tmp = (string) tempnam(sys_get_temp_dir(), 'dwa');
    $err = net_fetch('https://api.github.com/repos/vrana/adminer/releases/latest', $tmp, ['Accept: application/vnd.github+json', 'User-Agent: DewiarServerPanel']);
    $d = json_decode((string) @file_get_contents($tmp), true);
    @unlink($tmp);
    if ($err !== '' || !is_array($d) || !preg_match('/^v?(\d+\.\d+(\.\d+)?)$/', (string) ($d['tag_name'] ?? ''), $m)) {
        // Запросы к api.github.com ограничены по числу в час: узнаём версию по адресу, на который ведёт страница последнего выпуска
        $m = null;
        foreach (array_unique(['', function_exists('ai_cfg') ? (string) (ai_cfg()['proxy'] ?? '') : '']) as $proxy) {
            $k = (string) tempnam(sys_get_temp_dir(), 'dwk');
            chmod($k, 0600);
            file_put_contents($k, $proxy !== '' ? 'proxy = "' . addcslashes($proxy, "\\\"") . "\"\n" : '');
            run(['curl', '-sS', '-K', $k, '--max-time', '20', '-o', '/dev/null', '-w', '%{redirect_url}', 'https://github.com/vrana/adminer/releases/latest'], $loc);
            @unlink($k);
            if (preg_match('~/releases/tag/v?(\d+\.\d+(\.\d+)?)$~', trim((string) $loc), $m)) {
                break;
            }
        }
        if (!$m) {
            return ['', $err !== '' ? $err : 'GitHub ответил не так, как ожидалось'];
        }
        $d = [];
    }
    $ver = $m[1];
    $url = "https://github.com/vrana/adminer/releases/download/v$ver/adminer-$ver-mysql.php";
    foreach ((array) ($d['assets'] ?? []) as $as) {
        if (($as['name'] ?? '') === "adminer-$ver-mysql.php" && preg_match('~^https://github\.com/vrana/adminer/releases/download/~', (string) ($as['browser_download_url'] ?? ''))) {
            $url = (string) $as['browser_download_url'];
        }
    }
    return [$ver, $url];
}

function dbtool_state(): array
{
    $ver = trim((string) @file_get_contents(DBTOOL_DIR . '/version'));
    $latest = trim((string) @file_get_contents(DBTOOL_DIR . '/latest'));
    $on = is_file(DBTOOL_DIR . '/www/dbtool.php') && is_file(DBTOOL_UNIT);
    return ['on' => $on, 'version' => $ver, 'latest' => $latest, 'newer' => $on && $ver !== '' && $latest !== '' && version_compare($latest, $ver, '>'), 'alive' => $on ? dbtool_alive() : false];
}

/** Ставит или обновляет Adminer и запускает его службу. */
function dbtool_setup(): void
{
    run([PHP_BINARY, '-m'], $mods);
    if (!preg_match('/^(mysqli|pdo_mysql)$/mi', (string) $mods)) {
        $pkg = 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-mysql';
        echo "Для работы с базами PHP нужен модуль MySQL. Устанавливаю пакет $pkg…\n";
        apt_install([$pkg]);
    }
    [$ver, $url] = dbtool_latest();
    if ($ver === '') {
        fail("Не удалось узнать последнюю версию Adminer на GitHub: $url\nПроверьте, что сервер выходит в интернет, или укажите прокси в разделе «ИИ-помощник» → «Подключение».");
    }
    echo "Скачиваю Adminer $ver (сборка только для MySQL и MariaDB)…\n";
    $tmp = (string) tempnam(sys_get_temp_dir(), 'dwa');
    $err = net_fetch($url, $tmp);
    $code = (string) @file_get_contents($tmp);
    if ($err !== '' || strlen($code) < 100000 || strlen($code) > 3000000 || strpos($code, '<?php') !== 0 || stripos($code, 'adminer') === false || run([PHP_BINARY, '-l', $tmp], $lint) !== 0) {
        @unlink($tmp);
        fail('Не удалось скачать Adminer' . ($err !== '' ? ": $err" : ': файл не похож на Adminer, установка отменена.'));
    }
    if (function_exists('posix_getpwnam') && !posix_getpwnam(DBTOOL_USER)
        && run(['useradd', '--system', '--home-dir', DBTOOL_DIR, '--shell', '/usr/sbin/nologin', DBTOOL_USER], $out) !== 0) {
        @unlink($tmp);
        fail("Не удалось создать пользователя для службы:\n" . trim((string) $out));
    }
    foreach ([DBTOOL_DIR => 0755, DBTOOL_DIR . '/www' => 0755, DBTOOL_DIR . '/sessions' => 0700] as $d => $mode) {
        if (!is_dir($d)) {
            mkdir($d, $mode, true);
        }
        chmod($d, $mode);
    }
    // Код программы принадлежит root: сама служба изменить его не может
    rename($tmp, DBTOOL_DIR . '/www/dbtool.php');
    chown(DBTOOL_DIR . '/www/dbtool.php', 'root');
    chmod(DBTOOL_DIR . '/www/dbtool.php', 0644);
    file_put_contents(DBTOOL_DIR . '/version', $ver);
    file_put_contents(DBTOOL_DIR . '/latest', $ver);
    if (function_exists('posix_getpwnam') && posix_getpwnam(DBTOOL_USER)) {
        run(['chown', '-R', DBTOOL_USER . ':' . DBTOOL_USER, DBTOOL_DIR . '/sessions'], $o);
    }
    $unit = "[Unit]\nDescription=Dewiar Server Panel: работа с базами данных (Adminer)\nAfter=network.target\n\n[Service]\nUser=" . DBTOOL_USER . "\nGroup=" . DBTOOL_USER . "\nEnvironment=PHP_CLI_SERVER_WORKERS=3\n"
        . 'ExecStart=' . PHP_BINARY . ' -d display_errors=0 -d log_errors=1 -d memory_limit=256M -d post_max_size=40M -d upload_max_filesize=32M -d max_execution_time=300 -d session.save_path=' . DBTOOL_DIR
        . '/sessions -S 127.0.0.1:' . DBTOOL_PORT . ' -t ' . DBTOOL_DIR . "/www\n"
        . "Restart=on-failure\nRestartSec=3\nNoNewPrivileges=yes\nProtectSystem=full\nProtectHome=yes\nPrivateTmp=yes\n\n[Install]\nWantedBy=multi-user.target\n";
    file_put_contents(DBTOOL_UNIT, $unit);
    run(['systemctl', 'daemon-reload'], $o);
    run(['systemctl', 'enable', 'dewiar-dbtool'], $o);
    run(['systemctl', 'restart', 'dewiar-dbtool'], $out);
    for ($i = 0; $i < 12 && !dbtool_alive(); $i++) {
        usleep(400000);
    }
    if (!dbtool_alive()) {
        run(['journalctl', '-u', 'dewiar-dbtool', '-n', '10', '--no-pager', '-o', 'cat'], $log);
        fail("Adminer $ver установлен, но его служба не отвечает.\n" . mb_substr(trim((string) $out . "\n" . (string) $log), -700));
    }
    echo "Готово: Adminer $ver работает. Открывается кнопкой «Открыть базы данных», только после входа в панель.\n";
}

function dbtool_off(): void
{
    run(['systemctl', 'disable', '--now', 'dewiar-dbtool'], $o);
    @unlink(DBTOOL_UNIT);
    run(['systemctl', 'daemon-reload'], $o);
    @unlink(DBTOOL_DIR . '/www/dbtool.php');
    echo "Adminer выключен и удалён с сервера. Базы данных не затронуты.\n";
}

/** Раз в сутки узнаёт, не вышла ли новая версия Adminer: панель покажет напоминание. */
function dbtool_check(): void
{
    $stamp = DBTOOL_DIR . '/checked';
    if (!is_file(DBTOOL_DIR . '/www/dbtool.php') || (is_file($stamp) && time() - filemtime($stamp) < 86400)) {
        return;
    }
    touch($stamp);
    [$ver] = dbtool_latest();
    if ($ver !== '') {
        file_put_contents(DBTOOL_DIR . '/latest', $ver);
    }
}

/* ---------- Версии PHP: неиспользуемые службы и защитные настройки ---------- */

/** Служба PHP-FPM из числа найденных на сервере или ошибка. */
function php_unit_find(string $unit): array
{
    $unit = preg_match('/\.service$/', $unit) ? $unit : $unit . '.service';
    foreach (php_versions() as $p) {
        if ($p['unit'] === $unit) {
            return $p;
        }
    }
    fail('Такой службы PHP на сервере нет');
}

/** Работает ли служба PHP-FPM, включён ли её автозапуск и сколько у неё пулов (по одному на сайт). */
function php_unit_use(string $unit, string $poolDir = ''): array
{
    $pools = 0;
    foreach ($poolDir !== '' ? (glob($poolDir . '/*.conf') ?: []) : [] as $f) {
        $pools += preg_match('/^\s*\[[^\]]+\]/m', (string) @file_get_contents($f)) ? 1 : 0;
    }
    run(['systemctl', 'is-active', $unit], $a);
    run(['systemctl', 'is-enabled', $unit], $e);
    return ['active' => trim((string) $a) === 'active', 'enabled' => trim((string) $e) === 'enabled', 'pools' => $pools];
}

/** Отключает автозапуск службы PHP, которой не пользуется ни один сайт. Пакет не удаляется: включить можно обратно. */
function php_unit_disable(string $unit): void
{
    $p = php_unit_find($unit);
    $use = php_unit_use($p['unit'], $p['pool_dir']);
    if ($use['active'] && $use['pools'] > 0) {
        fail("Служба {$p['unit']} работает, и у неё есть сайты (пулов: {$use['pools']}). Отключать её нельзя: эти сайты перестанут открываться.\nСначала переведите сайты на другую версию PHP.");
    }
    if (run(['systemctl', 'disable', '--now', $p['unit']], $out) !== 0) {
        fail("Не удалось отключить {$p['unit']}:\n" . trim((string) $out));
    }
    echo "Автозапуск {$p['unit']} отключён, служба остановлена. Пакет PHP {$p['ver']} остался на сервере: включить можно обратно.\n";
}

function php_unit_enable(string $unit): void
{
    $p = php_unit_find($unit);
    run(['systemctl', 'enable', $p['unit']], $out);
    $rc = run(['systemctl', 'start', $p['unit']], $out2);
    echo "Автозапуск {$p['unit']} включён." . ($rc === 0 ? ' Служба запущена.' : " Запустить её не удалось: скорее всего, у неё нет ни одного сайта.\n" . mb_substr(trim((string) $out2), -300)) . "\n";
}

/**
 * Выключает session.upload_progress для одной версии PHP: через него работает одна из атак на сессии.
 * Настройка кладётся отдельным файлом; если PHP после этого не принимает конфигурацию, файл убирается.
 */
function php_harden(string $unit): void
{
    $p = php_unit_find($unit);
    run([$p['bin'], '-i'], $info);
    if (!preg_match('/session\.upload_progress\.enabled => On/i', (string) $info)) {
        echo "У PHP {$p['ver']} эта настройка уже выключена.\n";
        return;
    }
    $dir = preg_match('~Scan this dir for additional \.ini files => (/\S+)~', (string) $info, $m) && is_dir($m[1]) ? $m[1] : '';
    $ini = preg_match('~Loaded Configuration File => (/\S+)~', (string) $info, $m2) && is_file($m2[1]) ? $m2[1] : '';
    $restore = null;
    if ($dir !== '') {
        $file = $dir . '/zz-dewiar-hardening.ini';
        file_put_contents($file, "; Dewiar Server Panel: защитные настройки. Чтобы вернуть как было, удалите этот файл и перечитайте конфиг службы.\nsession.upload_progress.enabled = 0\n");
        $restore = function () use ($file): void {
            @unlink($file);
        };
        $where = $file;
    } elseif ($ini !== '') {
        $old = (string) file_get_contents($ini);
        if (!is_dir(CONF_BAK)) {
            mkdir(CONF_BAK, 0700, true);
        }
        file_put_contents(CONF_BAK . '/' . trim(str_replace('/', '_', $ini), '_') . '.' . date('Ymd-His'), $old);
        $new = preg_match('/^\s*;?\s*session\.upload_progress\.enabled\s*=.*$/m', $old)
            ? (string) preg_replace('/^\s*;?\s*session\.upload_progress\.enabled\s*=.*$/m', 'session.upload_progress.enabled = 0', $old, 1)
            : rtrim($old) . "\n\n; Dewiar Server Panel\nsession.upload_progress.enabled = 0\n";
        file_put_contents($ini, $new);
        $restore = function () use ($ini, $old): void {
            file_put_contents($ini, $old);
        };
        $where = $ini;
    } else {
        fail("Не удалось найти файл настроек PHP {$p['ver']}. Попросите ИИ-помощника: «выключи session.upload_progress.enabled для PHP {$p['ver']}».");
    }
    run([$p['bin'], '-i'], $info2);
    $okTest = run([$p['bin'], '-t'], $t) === 0;
    if (!$okTest || preg_match('/session\.upload_progress\.enabled => On/i', (string) $info2)) {
        $restore();
        fail("Настройка не применилась, всё возвращено как было.\n" . mb_substr(trim((string) $t), -300));
    }
    echo "session.upload_progress выключен для PHP {$p['ver']}: $where\n";
    if (php_unit_use($p['unit'])['active']) {
        if (run(['systemctl', 'reload', $p['unit']], $out) !== 0 && run(['systemctl', 'restart', $p['unit']], $out) !== 0) {
            echo "Служба {$p['unit']} не перечитала настройки сама. Нажмите у неё «Перезапустить» в разделе «Сервер» → «Службы».\n";
        } else {
            echo "Служба {$p['unit']} перечитала настройки, сайты не прерывались.\n";
        }
    }
}

/* ---------- Чистый сервер: PHP для сайтов и база данных ---------- */

/** Чего не хватает серверу, чтобы держать сайты на PHP с базой данных. */
function stack_state(): array
{
    return ['php' => (bool) php_versions(), 'db' => which(['mariadb', 'mysql']) !== null, 'apt' => which(['apt-get']) !== null];
}

/** Ставит PHP-FPM с частыми модулями или MariaDB из хранилища системы. */
function stack_install(string $what): void
{
    if (!which(['apt-get'])) {
        fail('Автоматическая установка работает на Debian и Ubuntu. На этой системе поставьте пакет средствами системы.');
    }
    putenv('DEBIAN_FRONTEND=noninteractive');
    run(['apt-get', 'update', '-qq'], $o);
    if ($what === 'php') {
        echo "Устанавливаю PHP-FPM и модули, которые нужны большинству сайтов…\n";
        apt_install(['php-fpm', 'php-mysql', 'php-curl', 'php-gd', 'php-mbstring', 'php-xml', 'php-zip', 'php-intl']);
        foreach (php_versions() as $p) {
            run(['systemctl', 'enable', '--now', $p['unit']], $o);
        }
        $v = php_versions();
        if (!$v) {
            fail('Пакеты поставлены, но служба PHP-FPM не найдена. Нажмите «Разобраться с ИИ» или сообщите об ошибке кнопкой с жучком.');
        }
        echo 'Готово: PHP ' . implode(', ', array_column($v, 'ver')) . ". Теперь при создании сайта можно выбрать «Сайт на PHP».\n";
    } elseif ($what === 'db') {
        echo "Устанавливаю MariaDB…\n";
        apt_install(['mariadb-server']);
        run(['systemctl', 'enable', '--now', 'mariadb'], $o);
        if (!which(['mariadb', 'mysql'])) {
            fail('Пакет поставлен, но программа mariadb не найдена.');
        }
        echo "Готово: MariaDB работает. Базы и пользователи создаются в разделе «Данные» → «Базы данных».\nСнаружи база недоступна: она принимает подключения только с самого сервера.\n";
    } else {
        fail('Неизвестный набор');
    }
}

/* ---------- Компоненты сервера: что установлено и что можно поставить кнопкой ---------- */

/**
 * Программы, от которых зависят разделы панели. У каждой: название, для чего она нужна, стоит ли она,
 * и как её поставить — кнопкой здесь ('install'), своей кнопкой в другом разделе ('link') или никак.
 */
function components(): array
{
    $apt = which(['apt-get']) !== null;
    $c = [];
    $add = function (string $id, string $title, string $why, bool $on, array $how = []) use (&$c, $apt): void {
        $c[] = ['id' => $id, 'title' => $title, 'why' => $why, 'on' => $on, 'install' => !$on && $apt && !isset($how['link']) && !isset($how['action']),
            'link' => $how['link'] ?? '', 'action' => $how['action'] ?? '', 'size' => $how['size'] ?? ''];
    };
    $add('acme', 'acme.sh', 'Выпуск и продление сертификатов Let\'s Encrypt', is_file(ACME), ['size' => 'до 1 МБ']);
    $add('php', 'PHP для сайтов', 'Сайты на WordPress и других движках, установка приложений', (bool) php_versions(), ['size' => 'около 60 МБ']);
    $add('db', 'MariaDB', 'Базы данных сайтов, дампы', which(['mariadb', 'mysql']) !== null, ['size' => 'около 200 МБ']);
    $add('zip', 'zip и unzip', 'Файловый менеджер: архивы; вложения Word в ИИ-помощнике', which(['zip']) !== null && which(['unzip']) !== null, ['size' => 'до 1 МБ']);
    $add('dig', 'dig', 'Проверка записей DNS перед выпуском сертификата, раздел DNS', which(['dig']) !== null, ['size' => 'около 2 МБ']);
    $add('traceroute', 'traceroute', 'Инструменты: путь до адреса', which(['traceroute', 'tracepath']) !== null, ['size' => 'до 1 МБ']);
    $add('git', 'Git', 'Выкладка сайта из репозитория', which(['git']) !== null, ['size' => 'около 40 МБ']);
    $node = which(['node']) !== null && run(['node', '-v'], $nv) === 0 ? trim((string) $nv) : '';
    $add('node', 'Node.js LTS', 'Сборка сайтов через npm, программы и боты на Node.js' . ($node !== '' ? '. Сейчас стоит ' . $node : ''), $node !== '', ['size' => 'около 200 МБ']);
    $add('geo', 'Гео-база IP → страна', 'Карта на «Экране»: откуда к сайтам идут запросы. Встроена в панель, обновляется вместе с ней', geo_ready(), ['size' => 'встроена']);
    $add('ftp', 'FTP-сервер ProFTPD', 'FTP-аккаунты для загрузки файлов', which(['proftpd']) !== null || which(['vsftpd']) !== null || which(['pure-ftpd']) !== null, ['size' => 'около 5 МБ']);
    $add('pdf', 'pdftotext', 'Чтение PDF, приложенных к вопросу ИИ-помощнику', which(['pdftotext']) !== null, ['size' => 'около 20 МБ']);
    $add('docker', 'Docker', 'Раздел «Docker»: контейнеры на сервере', which(['docker']) !== null, ['size' => 'около 300 МБ']);
    $add('browser', 'Браузер для снимков', 'Снимки сайтов на вкладке «Сайты»', function_exists('shot_browser') && shot_browser() !== null, ['action' => 'shot_setup']);
    $add('dbtool', 'Adminer', 'Таблицы и запросы SQL в разделе «Базы данных»', is_file(DBTOOL_DIR . '/www/dbtool.php'), ['link' => '?p=databases#dbtool']);
    $add('ufw', 'Файрвол ufw', 'Закрывает снаружи лишние порты', which(['ufw']) !== null, ['link' => '?p=security&t=fw']);
    $add('fail2ban', 'fail2ban или CrowdSec', 'Блокирует адреса, подбирающие пароли. Достаточно одного из двух', which(['fail2ban-client']) !== null || which(['cscli']) !== null, ['link' => '?p=security&t=bans']);
    $add('autoupd', 'Автообновления безопасности', 'Система сама ставит исправления раз в сутки', which(['unattended-upgrade', 'unattended-upgrades']) !== null, ['link' => '?p=security']);
    $mail = which(['exim4', 'exim']) !== null || which(['postqueue']) !== null;
    $c[] = ['id' => 'mail', 'title' => 'Почтовый сервер', 'why' => 'Раздел «Почта»: очередь писем и ящики. Панель показывает уже работающий Exim или Postfix, сама почтовый сервер не ставит: ему нужна настройка домена и подписи писем',
        'on' => $mail, 'install' => false, 'link' => '', 'action' => '', 'size' => ''];
    return ['apt' => $apt, 'items' => $c];
}

/** Ставит acme.sh так же, как это делает установщик панели. */
function acme_install(): void
{
    if (is_file(ACME)) {
        echo "acme.sh уже установлен.\n";
        return;
    }
    foreach (['curl' => 'curl', 'tar' => 'tar', 'crontab' => 'cron'] as $bin => $pkg) {
        if (!which([$bin])) {
            apt_install([$pkg]);
        }
    }
    $tmp = (string) tempnam(sys_get_temp_dir(), 'dwacme');
    $dir = $tmp . '.d';
    mkdir($dir, 0700);
    $err = net_fetch('https://github.com/acmesh-official/acme.sh/archive/refs/heads/master.tar.gz', $tmp);
    if ($err !== '' || run(['tar', '-xzf', $tmp, '-C', $dir], $out) !== 0 || !is_file("$dir/acme.sh-master/acme.sh")) {
        @unlink($tmp);
        run(['rm', '-rf', $dir], $o);
        fail('Не удалось скачать acme.sh с GitHub' . ($err !== '' ? ": $err" : '') . "\nПроверьте, что сервер выходит в интернет, или укажите прокси в разделе «ИИ-помощник» → «Подключение».");
    }
    $p = proc_open(['./acme.sh', '--install', '--home', ACME_HOME], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, "$dir/acme.sh-master");
    $log = is_resource($p) ? (string) stream_get_contents($pipes[1]) : '';
    $rc = is_resource($p) ? proc_close($p) : 1;
    @unlink($tmp);
    run(['rm', '-rf', $dir], $o);
    if ($rc !== 0 || !is_file(ACME)) {
        fail("acme.sh не установился:\n" . mb_substr(trim($log), -500));
    }
    run([ACME, '--home', ACME_HOME, '--set-default-ca', '--server', 'letsencrypt'], $o);
    echo "Готово: acme.sh установлен. Сертификаты выпускаются на вкладке «SSL» и продлеваются сами.\n";
}

/** Откуда берётся Node.js и куда ставится. Каждая версия лежит в своём каталоге, в /usr/local/bin — ссылки на неё. */
const NODE_DIST = 'https://nodejs.org/dist';
const NODE_HOME = '/opt/dewiar-node';
const NODE_BIN = '/usr/local/bin';

/**
 * Ставит свежую версию Node.js с долгой поддержкой (LTS) из официальных сборок nodejs.org.
 * Пакет из системы для этого не годится: в Debian и Ubuntu он обычно старше и уже без поддержки.
 * Архив сверяется с контрольной суммой из SHASUMS256.txt того же выпуска. Подпись выпуска не проверяется:
 * подлинность держится на HTTPS сайта nodejs.org.
 */
function node_install(): void
{
    if (which(['node']) !== null) {
        echo "Node.js уже установлен.\n";
        return;
    }
    $arch = ['x86_64' => 'x64', 'aarch64' => 'arm64'][php_uname('m')] ?? null;
    if ($arch === null) {
        fail('Готовых сборок Node.js для процессора ' . php_uname('m') . ' панель не ставит. Поддерживаются x86_64 и aarch64.');
    }
    foreach (['curl' => 'curl', 'tar' => 'tar'] as $bin => $pkg) {
        if (!which([$bin])) {
            apt_install([$pkg]);
        }
    }
    foreach (['node', 'npm', 'npx'] as $name) { // чужие файлы с этими именами не затираем
        if (file_exists(NODE_BIN . "/$name") || is_link(NODE_BIN . "/$name")) {
            fail('В ' . NODE_BIN . " уже есть файл $name, хотя Node.js на сервере не найден. Панель чужие файлы не затирает: уберите его и повторите.");
        }
    }
    $tmp = (string) tempnam(sys_get_temp_dir(), 'dwnode');
    $clean = function () use ($tmp): void {
        @unlink($tmp);
        @unlink("$tmp.sum");
        run(['rm', '-rf', "$tmp.d"], $o);
    };
    $err = net_fetch(NODE_DIST . '/index.json', $tmp);
    $list = $err === '' ? json_decode((string) file_get_contents($tmp), true) : null;
    $ver = '';
    foreach (is_array($list) ? $list : [] as $rel) { // список идёт от новых к старым: берём первый выпуск с долгой поддержкой
        if (is_array($rel) && !empty($rel['lts']) && in_array("linux-$arch", (array) ($rel['files'] ?? []), true) && preg_match('/^v\d+\.\d+\.\d+$/', (string) ($rel['version'] ?? ''))) {
            $ver = (string) $rel['version'];
            break;
        }
    }
    if ($ver === '') {
        $clean();
        fail('Не удалось узнать текущую версию Node.js на nodejs.org' . ($err !== '' ? ": $err" : ': список выпусков пришёл в незнакомом виде')
            . "\nПроверьте, что сервер выходит в интернет, или укажите прокси в разделе «ИИ-помощник» → «Подключение».");
    }
    $file = "node-$ver-linux-$arch.tar.gz";
    echo "Скачиваю Node.js $ver (LTS) с nodejs.org…\n";
    $err = net_fetch(NODE_DIST . "/$ver/$file", $tmp, [], 540); // архив около 50 МБ: на медленном канале двух минут мало; панель ждёт действие до 10 минут
    $err = $err !== '' ? $err : net_fetch(NODE_DIST . "/$ver/SHASUMS256.txt", "$tmp.sum");
    if ($err !== '') {
        $clean();
        fail("Не удалось скачать $file: $err");
    }
    $want = preg_match('/^([a-f0-9]{64})\s+' . preg_quote($file, '/') . '$/m', (string) file_get_contents("$tmp.sum"), $m) ? $m[1] : '';
    if ($want === '' || !hash_equals($want, (string) hash_file('sha256', $tmp))) {
        $clean();
        fail("Скачанный архив $file не совпал с контрольной суммой выпуска. Ничего не установлено. Попробуйте ещё раз: возможно, загрузка оборвалась.");
    }
    mkdir("$tmp.d", 0700);
    $dir = NODE_HOME . "/$ver";
    if (run(['tar', '-xzf', $tmp, '-C', "$tmp.d", '--no-same-owner'], $out) !== 0 || !is_file("$tmp.d/node-$ver-linux-$arch/bin/node")) {
        $clean();
        fail("Архив $file не распаковался:\n" . mb_substr(trim((string) $out), -300));
    }
    @mkdir(NODE_HOME, 0755, true);
    run(['rm', '-rf', $dir], $o);
    if (run(['mv', "$tmp.d/node-$ver-linux-$arch", $dir], $out) !== 0) {
        $clean();
        fail('Не удалось перенести Node.js в ' . NODE_HOME . ":\n" . trim((string) $out));
    }
    $clean();
    run(['chown', '-R', 'root:root', $dir], $o);
    foreach (['node', 'npm', 'npx', 'corepack'] as $name) {
        if (file_exists("$dir/bin/$name") && !file_exists(NODE_BIN . "/$name")) {
            symlink("$dir/bin/$name", NODE_BIN . "/$name");
        }
    }
    if (run([NODE_BIN . '/node', '-v'], $v) !== 0) {
        foreach (['node', 'npm', 'npx', 'corepack'] as $name) {
            if (is_link(NODE_BIN . "/$name") && strpos((string) readlink(NODE_BIN . "/$name"), NODE_HOME . '/') === 0) {
                unlink(NODE_BIN . "/$name");
            }
        }
        run(['rm', '-rf', $dir], $o);
        fail("Node.js $ver не запустился на этой системе, установка отменена:\n" . mb_substr(trim((string) $v), -300) . "\nСкорее всего, система слишком старая для этой версии.");
    }
    run([NODE_BIN . '/npm', '-v'], $npm);
    echo 'Готово: Node.js ', trim((string) $v), ', npm ', trim((string) $npm), ". Команды node, npm и npx доступны всем пользователям сервера.\n",
        "Лежит в $dir, в ", NODE_BIN, " стоят ссылки.\n";
}

function component_install(string $id): void
{
    switch ($id) {
        case 'node':
            node_install();
            return;
        case 'geo':
            geo_install();
            return;
        case 'acme':
            acme_install();
            return;
        case 'php':
        case 'db':
            stack_install($id);
            return;
    }
    $pkgs = ['zip' => ['zip', 'unzip'], 'dig' => ['dnsutils'], 'traceroute' => ['traceroute'], 'git' => ['git'], 'pdf' => ['poppler-utils'], 'docker' => ['docker.io'], 'ftp' => ['proftpd-core']][$id] ?? null;
    if ($pkgs === null) {
        fail('Этот компонент ставится в своём разделе панели.');
    }
    putenv('DEBIAN_FRONTEND=noninteractive');
    run(['apt-get', 'update', '-qq'], $o);
    echo 'Устанавливаю: ' . implode(', ', $pkgs) . "…\n";
    if ($id === 'ftp' && which(['apt-get']) && run(['apt-get', 'install', '-y', 'proftpd-core'], $out) !== 0) {
        $pkgs = ['proftpd-basic']; // так пакет называется в более старых выпусках
    }
    apt_install($pkgs);
    if ($id === 'docker') {
        run(['systemctl', 'enable', '--now', 'docker'], $o);
    }
    if ($id === 'ftp') {
        run(['systemctl', 'enable', '--now', 'proftpd'], $o);
        echo "FTP-сервер работает. Аккаунты создаются в разделе «Сайты» → «FTP».\n";
    }
    echo "Готово.\n";
}

function tools_dispatch(string $cmd, array $argv): bool
{
    switch ($cmd) {
        case 'components':
            echo json_encode(components(), JSON_UNESCAPED_UNICODE);
            return true;
        case 'component-install':
            component_install((string) ($argv[2] ?? ''));
            return true;
        case 'stack-state':
            echo json_encode(stack_state());
            return true;
        case 'stack-install':
            stack_install((string) ($argv[2] ?? ''));
            return true;
        case 'php-unit-disable':
            php_unit_disable((string) ($argv[2] ?? ''));
            return true;
        case 'php-unit-enable':
            php_unit_enable((string) ($argv[2] ?? ''));
            return true;
        case 'php-harden':
            php_harden((string) ($argv[2] ?? ''));
            return true;
        case 'fm':
            fm_run((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
            return true;
        case 'dbtool-state':
            echo json_encode(dbtool_state(), JSON_UNESCAPED_UNICODE);
            return true;
        case 'dbtool-setup':
            dbtool_setup();
            return true;
        case 'dbtool-off':
            dbtool_off();
            return true;
    }
    return false;
}
