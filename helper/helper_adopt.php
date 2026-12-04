<?php
/**
 * Перевод сайта под управление панели: для сайтов, которые создала FASTPANEL или которые настроены вручную.
 *
 * Зачем. Сайт, созданный не в панели, панель только показывает: он не попадает в слепок сервера, его нельзя
 * отделить от соседей, сменить ему версию PHP кнопкой. После перевода это обычный сайт панели.
 *
 * Как это устроено, чтобы ничего не сломать:
 *  - переводится один сайт за раз, по кнопке, после показа плана и предупреждений;
 *  - файлы сайта КОПИРУЮТСЯ в новый каталог, прежние остаются на месте нетронутыми; база данных не трогается вовсе;
 *  - до переключения и сразу после него панель запрашивает главную страницу сайта и сравнивает ответы;
 *    если ответ стал хуже, прежние настройки nginx возвращаются сами;
 *  - прежние файлы настроек nginx не удаляются, а откладываются: кнопка «Вернуть как было» ставит их на место.
 *
 * Чего перевод не переносит, и о чём он предупреждает заранее: правила .htaccess (после перевода сайт обслуживает
 * nginx без Apache), особые правила из прежних настроек nginx, задания планировщика, которые смотрят в старый каталог.
 */

const ADOPT_DIR = '/etc/dewiar-panel/adopted';
const ADOPT_MAX_BYTES = 5368709120; // 5 ГБ: больше кнопкой не копируем, запрос к панели не должен висеть часами

/** Запрашивает главную страницу сайта у самого сервера: [код, размер тела, заголовок страницы]. */
function adopt_probe(string $domain, array $site): array
{
    $ssl = !empty($site['ssl']) && !empty($site['cert']);
    $ip = '127.0.0.1';
    foreach ((array) ($site['listens'] ?? []) as $l) {
        if ($l[1] === (bool) $ssl && preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $l[0], $m)) {
            $ip = $m[1];
            break;
        }
    }
    $port = $ssl ? 443 : 80;
    $tmp = tempnam(sys_get_temp_dir(), 'dwr-adopt-');
    $cmd = ['curl', '-q', '-s', '-k', '--max-time', '20', '--connect-timeout', '6', '--max-filesize', '5242880', '-A', 'DewiarPanel-Adopt/1.0', '--resolve', "$domain:$port:$ip",
        '-o', $tmp, '-w', '%{http_code}', ($ssl ? 'https' : 'http') . "://$domain/"];
    $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', ['PATH' => (string) getenv('PATH'), 'LC_ALL' => 'C']);
    $code = 0;
    if (is_resource($p)) {
        $code = (int) trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        proc_close($p);
    }
    $body = (string) @file_get_contents($tmp, false, null, 0, 1048576);
    $size = (int) @filesize($tmp);
    @unlink($tmp);
    return [$code, $size, preg_match('~<title[^>]*>(.*?)</title>~is', $body, $m) ? trim(mb_substr(html_entity_decode(strip_tags($m[1])), 0, 120)) : ''];
}

/** Что обслуживает сайт сейчас: [вид (static|php|proxy), через Apache ли, подсказка версии PHP]. */
function adopt_kind(array $site): array
{
    $b = (string) ($site['backend'] ?? '');
    if ($b === '') {
        return ['static', false, ''];
    }
    $ver = preg_match('~php[-_]?(\d)\.?(\d)~i', $b, $m) ? $m[1] . '.' . $m[2] : '';
    if (strpos($b, 'unix:') === 0 || stripos($b, 'fastcgi') === 0) {
        if ($ver === '' && preg_match('~unix:(/[^\s;]+)~', $b, $sm)) { // в имени сокета версии нет: ищем пул, который его слушает
            foreach (php_versions() as $p) {
                foreach (glob($p['pool_dir'] . '/*.conf') ?: [] as $f) {
                    if (preg_match('~^\s*listen\s*=\s*' . preg_quote($sm[1], '~') . '\s*$~m', (string) @file_get_contents($f, false, null, 0, 65536))) {
                        return ['php', false, $p['ver']];
                    }
                }
            }
        }
        return ['php', false, $ver];
    }
    if (preg_match('~^https?://(127\.0\.0\.1|localhost|\[::1\]):(\d+)~', $b, $m)) {
        run(['ss', '-H', '-ltnp', 'sport = :' . $m[2]], $o);
        if (preg_match('~"(apache2|httpd)"~', (string) $o)) { // за nginx стоит Apache: так FASTPANEL обслуживает сайты на PHP
            $hint = '';
            foreach (array_merge(glob('/etc/apache2/fastpanel2-sites/*/*.conf') ?: [], glob('/etc/apache2/sites-enabled/*.conf') ?: [], glob('/etc/httpd/conf.d/*.conf') ?: []) as $f) {
                $t = (string) @file_get_contents($f, false, null, 0, 65536);
                if (preg_match('~ServerName\s+' . preg_quote((string) $site['domain'], '~') . '\b~i', $t) && preg_match('~php[-_]?(\d)\.?(\d)~i', $t, $pm)) {
                    $hint = $pm[1] . '.' . $pm[2];
                    break;
                }
            }
            return ['php', true, $hint];
        }
    }
    return ['proxy', false, ''];
}

/** Файлы .htaccess сайта и то, что в них выходит за рамки обычного «всё на index.php». */
function adopt_htaccess(string $root): array
{
    $out = [];
    $scan = function (string $dir, int $depth) use (&$scan, &$out, $root): void {
        if ($depth > 3 || count($out) >= 20) {
            return;
        }
        foreach ((array) @scandir($dir) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = "$dir/$f";
            if ($f === '.htaccess' && is_file($p)) {
                $special = [];
                foreach (preg_split('/\R/', (string) @file_get_contents($p, false, null, 0, 262144)) ?: [] as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#') {
                        continue;
                    }
                    if (preg_match('~^(Redirect|RedirectMatch|AuthType|AuthUserFile|Require|Deny|Allow|Order|php_value|php_flag|Header|ErrorDocument|SetEnv|AddHandler|Options)\b~i', $line)
                        || (preg_match('~^RewriteRule\b~i', $line) && !preg_match('~^RewriteRule\s+(\^index\\\\\.php\$\s+-|\.\*?\s+/?index\.php|\^\s+/?index\.php|\^\(\.\*\)\$\s+/?index\.php)~i', $line))) {
                        $special[] = mb_substr($line, 0, 120);
                    }
                }
                if ($special) {
                    $out[] = ['file' => ltrim(substr($p, strlen($root)), '/'), 'rules' => array_slice($special, 0, 5), 'count' => count($special)];
                }
            } elseif (is_dir($p) && !is_link($p) && !in_array($f, ['node_modules', 'vendor', '.git', 'cache'], true)) {
                $scan($p, $depth + 1);
            }
        }
    };
    $scan($root, 0);
    return $out;
}

/** Особые правила в прежних настройках nginx: всё, кроме обычных location для файлов и PHP. */
function adopt_nginx_extra(array $site, string $domain, bool &$wwwRedirect = false): array
{
    $out = [];
    foreach (array_unique((array) ($site['files'] ?? [])) as $f) {
        $t = (string) @file_get_contents($f, false, null, 0, 262144);
        if (preg_match_all('~^\s*(location\s+[^{]+|rewrite\s+[^;]+|auth_basic\s+[^;]+|return\s+30\d[^;]+|limit_req\s+[^;]+|add_header\s+[^;]+)~m', $t, $m)) {
            foreach ($m[1] as $x) {
                $x = trim(preg_replace('/\s+/', ' ', $x) ?? '');
                if (preg_match('#^return\s+30[12]\s+(\$scheme|https?)://(www\.)?' . preg_quote($domain, '#') . '(\$request_uri|/)?$#', $x)) {
                    $wwwRedirect = true; // переадресация между вариантами имени с www и без: это не особое правило, о ней скажем отдельно
                    continue;
                }
                $loc = preg_match('#^location\s+(.*)$#', $x, $lm) ? trim($lm[1]) : null;
                $usual = $loc !== null && ($loc === '/' || $loc === '= /' || strpos($loc, '.php') !== false || strpos($loc, '.well-known') !== false || $loc[0] === '@'
                    || preg_match('#^~\*?\s*/\\\.#', $loc) || (($loc[0] ?? '') === '~' && strpos($loc, '\\.(') !== false)); // «/», PHP, скрытые файлы, статика по расширениям
                if (!$usual && !preg_match('#^return\s+301\s+https://#', $x) && !in_array($x, $out, true)) {
                    $out[] = mb_substr($x, 0, 110);
                }
            }
        }
    }
    return array_slice($out, 0, 12);
}

/** План перевода: что за сайт, что помешает, о чём предупредить. Ничего не меняет. */
function adopt_plan(string $domain): array
{
    $sites = load_sites(false);
    $s = $sites[$domain] ?? null;
    $plan = ['domain' => $domain, 'can' => false, 'blockers' => [], 'warnings' => [], 'notes' => []];
    if (!$s) {
        $plan['blockers'][] = 'Такого сайта нет в настройках nginx.';
        return $plan;
    }
    if (site_meta($domain)) {
        $plan['blockers'][] = 'Этот сайт уже под управлением панели.';
        return $plan;
    }
    if (($why = site_remove_blocker($sites, $domain)) !== null) {
        $plan['blockers'][] = str_replace(
            ['а кнопкой убирается файл целиком. Уберите блок сайта в редакторе: «Настройки и версия PHP».', 'Кнопкой убирается файл целиком, поэтому они пропали бы тоже. Уберите блок сайта в редакторе: «Настройки и версия PHP».', 'Удалить его нельзя.'],
            ['а при переводе откладывается файл целиком. Сначала вынесите блок сайта в отдельный файл.', 'При переводе откладывается файл целиком, поэтому они перестали бы открываться. Сначала разнесите сайты по отдельным файлам.', 'Перевести его нельзя.'], $why);
    }
    $root = rtrim((string) ($s['root'] ?? ''), '/');
    [$kind, $apache, $hint] = adopt_kind($s + ['domain' => $domain]);
    $plan += ['kind' => $kind, 'apache' => $apache, 'root' => $root, 'php_hint' => $hint, 'php_choices' => array_column(php_versions(), 'ver'),
        'www' => in_array("www.$domain", (array) ($s['names'] ?? []), true) || in_array("www.$domain", site_file_mates($sites, $domain), true), 'ssl' => !empty($s['ssl']) && !empty($s['cert']), 'new_root' => SITES_ROOT . "/$domain/public"];
    if ($kind !== 'proxy') {
        if ($root === '' || !is_dir($root)) {
            $plan['blockers'][] = 'Не найден каталог с файлами сайта' . ($root !== '' ? ": $root" : '') . '.';
        } elseif (strpos($root . '/', SITES_ROOT . '/') === 0) {
            $plan['blockers'][] = 'Файлы сайта уже лежат в каталоге панели.';
        } else {
            run(['du', '-sb', '--', $root], $o);
            $size = (int) $o;
            $free = (float) @disk_free_space(is_dir(SITES_ROOT) ? SITES_ROOT : '/var');
            $plan += ['size' => $size, 'free' => (int) $free];
            if ($size > ADOPT_MAX_BYTES) {
                $plan['blockers'][] = 'Сайт занимает ' . adopt_size($size) . '. Кнопкой переводятся сайты до 5 ГБ: копирование большего заняло бы слишком долго.';
            } elseif ($free < $size * 1.2 + 104857600) {
                $plan['blockers'][] = 'Мало места: для копии файлов нужно ' . adopt_size($size) . ', свободно ' . adopt_size((int) $free) . '.';
            }
        }
    }
    if ($kind === 'php' && !$plan['php_choices']) {
        $plan['blockers'][] = 'На сервере нет PHP-FPM, на котором панель могла бы запустить сайт. Поставьте PHP: «Сервер» → «Компоненты».';
    }
    $names = array_values(array_diff((array) ($s['names'] ?? []), [$domain, "www.$domain"]));
    if ($names) {
        $plan['blockers'][] = 'У сайта есть дополнительные имена: ' . implode(', ', array_slice($names, 0, 5)) . '. Панель ведёт сайт под одним именем и его вариантом с www, остальные перестали бы открываться.';
    }
    if (!$plan['blockers']) {
        [$code] = $base = adopt_probe($domain, $s);
        $plan['now'] = $base;
        if ($code < 200 || $code >= 400) {
            $plan['blockers'][] = 'Сайт и сейчас не отвечает как надо (' . ($code ?: 'нет ответа') . '). Переводить можно только работающий сайт: иначе не с чем сравнить результат.';
        }
    }
    // Предупреждения: то, что перевод не переносит. Каждое нужно подтвердить.
    if ($kind === 'php' && $apache && $root !== '' && ($ht = adopt_htaccess($root))) {
        $n = array_sum(array_column($ht, 'count'));
        $plan['warnings'][] = ['key' => 'htaccess', 'title' => 'Правила .htaccess перестанут действовать: ' . $n,
            'text' => 'Сейчас сайт обслуживает Apache, и он выполняет правила из .htaccess. После перевода сайт обслуживает nginx, который этих файлов не читает. Обычная переадресация «всё на index.php» заменяется сама; остальное нужно будет перенести вручную в настройки сайта.',
            'items' => array_map(function ($h) {
                return $h['file'] . ': ' . implode(' · ', $h['rules']) . ($h['count'] > 5 ? ' · и ещё ' . ($h['count'] - 5) : '');
            }, array_slice($ht, 0, 6))];
    }
    $wwwRedirect = false;
    if ($extra = adopt_nginx_extra($s, $domain, $wwwRedirect)) {
        $plan['warnings'][] = ['key' => 'nginx', 'title' => 'Особые правила nginx не перенесутся: ' . count($extra),
            'text' => 'В прежних настройках сайта есть правила сверх обычных. Панель создаст настройки заново, без них. Прежний файл сохранится: правила можно будет перенести в редакторе настроек сайта.', 'items' => $extra];
    }
    if ($kind === 'php') {
        $plan['warnings'][] = ['key' => 'php', 'title' => 'Сайт получит свой пул PHP и своего пользователя',
            'text' => 'Настройки PHP, заданные для сайта в прежней панели (лимиты памяти, размер загрузки, свои модули), не переносятся: будут значения по умолчанию для выбранной версии.'
                . ($apache ? ' Версию PHP выберите ту же, на которой сайт работает сейчас.' : ''), 'items' => []];
    }
    if ($plan['ssl']) {
        $ci = cert_info((string) $s['cert']);
        $days = $ci ? (int) floor(($ci['not_after'] - time()) / 86400) : null;
        if ($days !== null && $days < 0) {
            $plan['blockers'][] = 'Сертификат сайта просрочен. Сначала выпустите действующий в прежней панели или уберите HTTPS у сайта.';
        }
        if (!is_readable((string) $s['key'])) {
            $plan['blockers'][] = 'Не найден ключ сертификата сайта.';
        }
        $plan['notes'][] = 'Сертификат копируется и продолжает работать' . ($days !== null ? " ещё $days дн." : '.') . ' Продлевать его прежняя панель больше не сможет: до конца срока выпустите новый кнопкой в карточке сайта.';
        $plan['notes'][] = 'После перевода запросы по http переадресуются на https: так панель настраивает все сайты с сертификатом.';
    }
    if ($wwwRedirect && $plan['www']) {
        $plan['notes'][] = "Сейчас один из адресов ($domain и www.$domain) переадресует на другой. После перевода сайт открывается по обоим адресам без переадресации.";
    }
    if ($kind !== 'proxy') {
        $plan['notes'][] = 'После перевода сайт работает с копией файлов в ' . $plan['new_root'] . '. Прежние файлы остаются в ' . $root . ': удалите их сами, когда убедитесь, что всё работает.';
        $plan['notes'][] = 'Задания планировщика и FTP-доступ, которые смотрят в прежний каталог, продолжают работать со старой копией. Перенастройте их на новый каталог.';
    }
    if (array_filter((array) ($s['files'] ?? []), function ($f) {
        return stripos((string) $f, 'fastpanel') !== false;
    })) {
        $plan['notes'][] = 'В FASTPANEL сайт останется в списке. Не меняйте его там после перевода: она может заново записать свой файл настроек, и у сайта окажется два описания.';
    }
    $plan['notes'][] = 'База данных не затрагивается: сайт работает с той же базой.';
    $plan['can'] = !$plan['blockers'];
    return $plan;
}

/** Чем ответ «после» хуже ответа «до»: текст причины или пустая строка, если всё в порядке. */
function adopt_diff(array $before, array $after): string
{
    if ($after[0] < 200 || $after[0] >= 400) {
        return 'После переключения сайт ответил ' . ($after[0] ? 'кодом ' . $after[0] : 'молчанием') . " (до него был код {$before[0]}).";
    }
    if ((int) floor($after[0] / 100) !== (int) floor($before[0] / 100)) {
        return "После переключения сайт отвечает иначе: код {$after[0]} вместо {$before[0]}.";
    }
    if ($before[0] === 200 && $before[2] !== '' && $after[2] !== $before[2]) {
        return "После переключения у главной страницы другой заголовок: «{$after[2]}» вместо «{$before[2]}».";
    }
    if ($before[0] === 200 && $before[1] > 2048 && ($after[1] < $before[1] * 0.5 || $after[1] > $before[1] * 2)) {
        return 'После переключения главная страница сильно изменилась в размере: ' . round($after[1] / 1024, 1) . ' КБ вместо ' . round($before[1] / 1024, 1) . ' КБ.';
    }
    return '';
}

function adopt_size(int $b): string
{
    return $b >= 1073741824 ? round($b / 1073741824, 1) . ' ГБ' : ($b >= 1048576 ? round($b / 1048576, 1) . ' МБ' : max(1, (int) round($b / 1024)) . ' КБ');
}

/** Откладывает прежние файлы настроек nginx; возвращает список для возврата или null при неудаче. */
function adopt_set_aside(array $files, string $dir): ?array
{
    $moved = [];
    foreach (array_values(array_unique($files)) as $i => $f) {
        $x = is_link($f) ? ['from' => $f, 'kind' => 'link', 'target' => (string) readlink($f)] : ['from' => $f, 'kind' => 'file', 'saved' => "$dir/$i.conf"];
        $ok = $x['kind'] === 'link' ? @unlink($f) : @rename($f, $x['saved']);
        if (!$ok) {
            site_files_put_back($moved);
            return null;
        }
        $moved[] = $x;
    }
    return $moved;
}

function adopt_run(string $domain, array $in): void
{
    @set_time_limit(0);
    $plan = adopt_plan($domain);
    if (!$plan['can']) {
        fail("Перевести сайт нельзя:\n- " . implode("\n- ", $plan['blockers']));
    }
    $accepted = array_map('strval', (array) ($in['accept'] ?? []));
    foreach ($plan['warnings'] as $w) {
        if (!in_array($w['key'], $accepted, true)) {
            fail('Не подтверждено предупреждение: ' . $w['title'] . '. Ничего не изменено.');
        }
    }
    $sites = load_sites(false);
    $s = $sites[$domain];
    $opt = site_options();
    if (!$opt['conf_dir']) {
        fail('В nginx.conf не найден каталог для дополнительных сайтов. Ничего не изменено.');
    }
    $home = SITES_ROOT . "/$domain";
    $m = ['domain' => $domain, 'www' => $plan['www'], 'type' => $plan['kind'], 'ssl' => $plan['ssl'], 'home' => $home, 'root' => "$home/public", 'user' => 'dw_' . substr(md5($domain), 0, 10),
        'conf' => $opt['conf_dir'] . "/dewiar-$domain.conf", 'listen80' => $opt['listen80'], 'listen443' => $opt['listen443'], 'sock' => SOCK_DIR . "/$domain.sock", 'php_ver' => null, 'proxy_url' => null];
    foreach ((array) ($s['listens'] ?? []) as $l) { // сайт остаётся на тех же адресах, на которых отвечал
        if (preg_match('/^(\d{1,3}(\.\d{1,3}){3}:)?(80|443)$/', (string) $l[0])) {
            $m[$l[1] ? 'listen443' : 'listen80'] = (string) $l[0];
        }
    }
    $php = null;
    if ($m['type'] === 'php') {
        $php = find_php((string) ($in['php_ver'] ?? ''));
        $m['php_ver'] = $php['ver'];
    } elseif ($m['type'] === 'proxy') {
        $m['proxy_url'] = preg_match('~^https?://[a-z0-9.\-\[\]:]+~i', (string) $s['backend'], $pm) ? rtrim($pm[0], '/') : '';
        if (!preg_match('~^https?://[a-z0-9.\-]+(:\d{1,5})?$~i', $m['proxy_url'])) {
            fail('Не удалось разобрать адрес приложения, на которое nginx передаёт запросы: ' . $s['backend'] . '. Ничего не изменено.');
        }
    }
    $before = $plan['now'];
    echo "Сейчас сайт отвечает: код {$before[0]}, " . round($before[1] / 1024, 1) . ' КБ' . ($before[2] !== '' ? ", заголовок «{$before[2]}»" : '') . ".\n";

    // 1. Новое место для сайта: пользователь, каталог, копия файлов. Работающий сайт пока не затронут.
    if (run(['id', $m['user']], $o) !== 0 && run(['useradd', '--system', '--home-dir', $home, '--shell', '/usr/sbin/nologin', $m['user']], $o) !== 0) {
        fail("Не удалось создать пользователя сайта, ничего не изменено:\n$o");
    }
    if ($m['type'] !== 'proxy') {
        if (is_dir($m['root']) && count((array) @scandir($m['root'])) > 2) { // осталась копия от прошлой попытки: не смешиваем, откладываем в сторону
            rename($m['root'], $home . '/public.before-' . date('Ymd-His'));
        }
        @mkdir($m['root'], 0755, true);
        if (run(['cp', '-a', '--', $plan['root'] . '/.', $m['root'] . '/'], $o) !== 0) {
            fail("Не удалось скопировать файлы сайта, прежний сайт работает как раньше:\n" . mb_substr((string) $o, -600));
        }
        run(['chown', '-R', $m['user'] . ':' . $m['user'], $home], $o);
        $m['iso'] = 1;
        site_home_close($m, (string) $opt['web_user']);
        echo 'Файлы скопированы в ' . $m['root'] . ' (' . adopt_size((int) ($plan['size'] ?? 0)) . "), владелец {$m['user']}.\n";
    }
    if ($m['ssl']) {
        if (!is_dir(SSL_DIR)) {
            mkdir(SSL_DIR, 0700, true);
        }
        if (!@copy((string) $s['cert'], SSL_DIR . "/$domain.crt") || !@copy((string) $s['key'], SSL_DIR . "/$domain.key")) {
            fail('Не удалось скопировать сертификат сайта. Прежний сайт работает как раньше.');
        }
        chmod(SSL_DIR . "/$domain.key", 0600);
    }
    if ($php) {
        if (!is_dir(SOCK_DIR)) {
            mkdir(SOCK_DIR, 0755, true);
        }
        $pool = $php['pool_dir'] . "/dewiar-$domain.conf";
        file_put_contents($pool, pool_text($m, (string) $opt['web_user']));
        if (run([$php['bin'], '-t'], $o) !== 0) {
            unlink($pool);
            fail("PHP-FPM {$php['ver']} не принял настройки пула, прежний сайт работает как раньше:\n$o");
        }
        run(['systemctl', 'reload', $php['unit']], $o) === 0 || run(['systemctl', 'restart', $php['unit']], $o);
        for ($i = 0; $i < 20 && !file_exists($m['sock']); $i++) { // пул поднимается не мгновенно
            usleep(250000);
        }
        echo "PHP {$php['ver']}: создан отдельный пул.\n";
    }

    // 2. Переключение: прежние настройки nginx откладываются, новые встают на их место.
    $dir = ADOPT_DIR . '/' . $domain;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        fail('Не удалось создать хранилище для прежних настроек сайта. Прежний сайт работает как раньше.');
    }
    $undo = function (string $why, ?array $moved) use ($m, $php, $dir): void {
        @unlink($m['conf']);
        if ($moved !== null) {
            site_files_put_back($moved);
        }
        nginx_test_reload();
        if ($php) {
            @unlink($php['pool_dir'] . "/dewiar-{$m['domain']}.conf");
            run(['systemctl', 'reload', $php['unit']], $o);
        }
        @rmdir($dir);
        fail("Перевод отменён, сайт работает на прежних настройках.\n$why\nКопия файлов оставлена в {$m['root']}: она ничему не мешает.");
    };
    $moved = adopt_set_aside((array) $s['files'], $dir);
    if ($moved === null) {
        $undo('Не удалось отложить прежние файлы настроек nginx.', null);
    }
    file_put_contents($m['conf'], gen_site_conf($m));
    if (($err = nginx_test_reload()) !== null) {
        $undo("nginx не принял новые настройки:\n$err", $moved);
    }

    // 3. Проверка делом: тот же запрос, что до переключения.
    usleep(400000);
    $after = adopt_probe($domain, ['ssl' => $m['ssl'], 'cert' => $m['ssl'], 'listens' => $s['listens'] ?? []]);
    $why = adopt_diff($before, $after);
    if ($why !== '') {
        $undo($why, $moved);
    }
    file_put_contents(META_DIR . "/$domain.json", json_encode($m, JSON_UNESCAPED_SLASHES));
    file_put_contents("$dir/site.json", json_encode(['domain' => $domain, 'at' => time(), 'old_root' => $plan['root'] ?? '', 'old_backend' => (string) ($s['backend'] ?? ''),
        'apache' => $plan['apache'], 'before' => $before, 'after' => $after, 'files' => $moved], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    echo "После переключения сайт отвечает: код {$after[0]}, " . round($after[1] / 1024, 1) . ' КБ' . ($after[2] !== '' ? ", заголовок «{$after[2]}»" : '') . ".\n\n";
    echo "Сайт $domain переведён под управление панели.\n";
    foreach ($plan['notes'] as $n) {
        echo "- $n\n";
    }
    echo "- Если что-то работает не так, верните прежние настройки: «Сайты» → «Переведённые сайты» → «Вернуть как было».\n";
    exit(0);
}

/** Записи о переведённых сайтах, для которых ещё можно вернуть прежние настройки. */
function adopt_list(): array
{
    $out = [];
    foreach ((array) @scandir(ADOPT_DIR) as $d) {
        if ($d === '.' || $d === '..' || !preg_match(DOMAIN_RE, (string) $d)) {
            continue;
        }
        $r = @json_decode((string) @file_get_contents(ADOPT_DIR . "/$d/site.json"), true);
        if (is_array($r) && ($r['domain'] ?? '') === $d) {
            $out[] = ['domain' => $d, 'at' => (int) ($r['at'] ?? 0), 'old_root' => (string) ($r['old_root'] ?? ''), 'apache' => !empty($r['apache']), 'managed' => site_meta((string) $d) !== null];
        }
    }
    usort($out, function ($a, $b) {
        return $b['at'] <=> $a['at'];
    });
    return $out;
}

/** «Вернуть как было»: прежние настройки nginx на место, настройки панели для сайта убираются. Файлы не удаляются. */
function adopt_undo(string $domain): void
{
    $r = preg_match(DOMAIN_RE, $domain) ? @json_decode((string) @file_get_contents(ADOPT_DIR . "/$domain/site.json"), true) : null;
    if (!is_array($r) || ($r['domain'] ?? '') !== $domain || !is_array($r['files'] ?? null)) {
        fail('Для этого сайта нет сохранённых прежних настроек.');
    }
    $m = site_meta($domain);
    foreach ($r['files'] as $x) {
        if (file_exists($x['from']) || is_link($x['from'])) {
            fail("На месте прежнего файла настроек уже лежит другой файл: {$x['from']}. Ничего не изменено.");
        }
        if ($x['kind'] === 'file' && !is_file($x['saved'])) {
            fail("Сохранённый файл настроек не найден: {$x['saved']}. Ничего не изменено.");
        }
    }
    $conf = $m['conf'] ?? ((string) (site_options()['conf_dir'] ?? '') . "/dewiar-$domain.conf");
    $new = is_file($conf) ? (string) file_get_contents($conf) : null;
    @unlink($conf);
    site_files_put_back($r['files']);
    if (($err = nginx_test_reload()) !== null) { // прежние настройки не встали: оставляем сайт на настройках панели
        foreach (array_reverse($r['files']) as $x) {
            $x['kind'] === 'link' ? @unlink($x['from']) : @rename($x['from'], $x['saved']);
        }
        $new !== null && file_put_contents($conf, $new);
        nginx_test_reload();
        fail("nginx не принял прежние настройки, возврат отменён, сайт работает как до него:\n$err");
    }
    if ($m && $m['type'] === 'php') {
        foreach (php_versions() as $p) {
            if ($p['ver'] === $m['php_ver']) {
                @unlink($p['pool_dir'] . "/dewiar-$domain.conf");
                run(['systemctl', 'reload', $p['unit']], $o);
            }
        }
    }
    @unlink(META_DIR . "/$domain.json");
    @unlink(ADOPT_DIR . "/$domain/site.json");
    @rmdir(ADOPT_DIR . "/$domain");
    echo "Сайт $domain возвращён на прежние настройки: nginx их принял.\n";
    echo 'Копия файлов, сделанная при переводе, оставлена в ' . SITES_ROOT . "/$domain. Изменения, которые сайт внёс в неё после перевода (загруженные файлы), в прежний каталог не попали.\n";
    exit(0);
}

function adopt_dispatch(string $cmd, array $argv): bool
{
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $d = strtolower((string) ($argv[2] ?? ''));
    switch ($cmd) {
        case 'adopt-check':
            echo json_encode(preg_match(DOMAIN_RE, $d) ? adopt_plan($d) : ['domain' => $d, 'can' => false, 'blockers' => ['Некорректное имя сайта'], 'warnings' => [], 'notes' => []], $json);
            return true;
        case 'adopt':
            preg_match(DOMAIN_RE, $d) || fail('Некорректное имя сайта');
            $in = json_decode((string) stream_get_contents(STDIN), true);
            adopt_run($d, is_array($in) ? $in : []);
            return true;
        case 'adopt-undo':
            adopt_undo($d);
            return true;
        case 'adopt-list':
            echo json_encode(adopt_list(), $json);
            return true;
    }
    return false;
}
