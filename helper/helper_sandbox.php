<?php
/**
 * Песочница PHP для сайта, созданного в панели.
 *
 * Зачем. Если сайт взломают (обычно через дыру в плагине), взломщик первым делом запускает на сервере свои программы:
 * оболочку, майнер, рассылку. Всё это делается функциями PHP, которые запускают команды системы. Обычному сайту
 * они почти никогда не нужны. Песочница их отключает и запирает PHP сайта в его собственном каталоге.
 *
 * Что именно меняется (только в пуле PHP-FPM этого сайта):
 *  - запрещены функции запуска программ (список SANDBOX_FUNCS);
 *  - из разрешённых каталогов убрана общая /tmp: остаётся каталог сайта со своей временной папкой.
 *
 * Как и изоляция, включается с проверкой делом: до и после панель запрашивает главную страницу и свой проверочный файл.
 * Ответ стал хуже или запрет не подействовал — прежние настройки возвращаются сами. Выключается одной кнопкой.
 * Команды из планировщика и из терминала (WP-CLI, Composer) песочница не затрагивает: она действует на PHP, который отвечает на запросы сайта.
 */

const SANDBOX_FUNCS = 'exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,dl';

/** Запрос главной страницы сайта панели: [код, размер, заголовок]. */
function sandbox_probe(array $m): array
{
    return adopt_probe($m['domain'], ['ssl' => !empty($m['ssl']), 'cert' => !empty($m['ssl']), 'listens' => [[(string) $m['listen443'], true], [(string) $m['listen80'], false]]]);
}

/**
 * Проверочный файл в каталоге сайта: может ли PHP сайта запустить программу и создать временный файл.
 * Возвращает [ответил ли, запуск программ возможен, временный файл создаётся].
 */
function sandbox_selftest(array $m): array
{
    $tag = bin2hex(random_bytes(8));
    $name = "dewiar-check-$tag.php";
    $file = $m['root'] . '/' . $name;
    $body = "<?php \$r = ''; try { \$r = (string) @exec('echo dwr-run'); } catch (\\Throwable \$e) { \$r = ''; }\n"
        . "\$t = @tempnam(sys_get_temp_dir(), 'dw'); if (\$t) { @unlink(\$t); }\n"
        . "echo '$tag:' . (\$r === 'dwr-run' ? 'run-on' : 'run-off') . ':' . (\$t ? 'tmp-ok' : 'tmp-fail');\n";
    if (@file_put_contents($file, $body) === false) {
        return [false, false, false];
    }
    @chown($file, $m['user']);
    @chgrp($file, $m['user']);
    @chmod($file, 0644);
    $ssl = !empty($m['ssl']);
    $listen = (string) ($ssl ? $m['listen443'] : $m['listen80']);
    $port = preg_match('/(\d+)\D*$/', $listen, $mp) ? $mp[1] : ($ssl ? '443' : '80');
    $ip = preg_match('/^(\d+\.\d+\.\d+\.\d+):/', $listen, $mi) && $mi[1] !== '0.0.0.0' ? $mi[1] : '127.0.0.1';
    run(['curl', '-sk', '--max-time', '10', '--noproxy', '*', '--resolve', "{$m['domain']}:$port:$ip", ($ssl ? 'https' : 'http') . "://{$m['domain']}:$port/$name"], $out);
    @unlink($file);
    if (!preg_match("/$tag:(run-on|run-off):(tmp-ok|tmp-fail)/", (string) $out, $x)) {
        return [false, false, false];
    }
    return [true, $x[1] === 'run-on', $x[2] === 'tmp-ok'];
}

/** Сайты, которым песочница применима, и её состояние. */
function sandbox_list(): array
{
    $out = [];
    foreach (glob(META_DIR . '/*.json') ?: [] as $f) {
        $m = json_decode((string) @file_get_contents($f), true);
        if (!is_array($m) || ($m['type'] ?? '') !== 'php') {
            continue;
        }
        $out[] = ['domain' => (string) $m['domain'], 'php_ver' => (string) $m['php_ver'], 'on' => !empty($m['sandbox']), 'since' => (int) ($m['sandbox_at'] ?? 0),
            'ready' => !empty($m['iso']), 'why' => empty($m['iso']) ? 'Сначала закройте каталог сайта от соседей: это первая ступень, она даёт сайту свою временную папку.' : ''];
    }
    usort($out, function ($a, $b) {
        return strcmp($a['domain'], $b['domain']);
    });
    return ['sites' => $out, 'funcs' => explode(',', SANDBOX_FUNCS)];
}

function sandbox_set(string $domain, bool $on): void
{
    $m = preg_match(DOMAIN_RE, $domain) ? site_meta($domain) : null;
    if (!$m || ($m['type'] ?? '') !== 'php') {
        fail('Песочница включается для сайтов на PHP, созданных в панели или переведённых под её управление.');
    }
    if ($on === !empty($m['sandbox'])) {
        echo $on ? "Песочница у сайта $domain уже включена.\n" : "Песочница у сайта $domain и так выключена.\n";
        exit(0);
    }
    $php = null;
    foreach (php_versions() as $p) {
        if ($p['ver'] === $m['php_ver']) {
            $php = $p;
        }
    }
    if (!$php) {
        fail("PHP-FPM {$m['php_ver']} на сервере не найден. Ничего не изменено.");
    }
    $web = (string) site_options()['web_user'];
    $poolFile = $php['pool_dir'] . "/dewiar-$domain.conf";
    $poolOld = (string) @file_get_contents($poolFile);
    $reload = function () use ($php): void {
        run(['systemctl', 'reload', $php['unit']], $o) === 0 || run(['systemctl', 'restart', $php['unit']], $o);
        usleep(900000); // PHP-FPM перечитывает пулы не мгновенно
    };
    $new = $m;
    if (!$on) { // выключение: просто прежний пул
        unset($new['sandbox'], $new['sandbox_at']);
        file_put_contents($poolFile, pool_text($new, $web));
        if (run([$php['bin'], '-t'], $t) !== 0) {
            file_put_contents($poolFile, $poolOld);
            fail("PHP-FPM не принял настройки, ничего не изменено:\n$t");
        }
        $reload();
        file_put_contents(META_DIR . "/$domain.json", json_encode($new, JSON_UNESCAPED_SLASHES));
        echo "Песочница у сайта $domain выключена: PHP сайта снова может запускать программы и работать с общей /tmp.\n";
        exit(0);
    }
    if (empty($m['iso']) || !site_tmp_ready($m)) {
        fail('Сначала закройте каталог сайта от соседей: «Безопасность» → «Изоляция сайтов» → «Закрыть». Это даёт сайту свою временную папку, без неё песочница не включается. Ничего не изменено.');
    }
    $before = sandbox_probe($m);
    if ($before[0] < 200 || $before[0] >= 400) {
        fail('Сайт и сейчас не отвечает как надо (' . ($before[0] ?: 'нет ответа') . '). Песочница включается только на работающем сайте: иначе не с чем сравнить результат. Ничего не изменено.');
    }
    [$answered, $ran] = sandbox_selftest($m);
    if (!$answered) {
        fail('Проверить сайт запросом не получилось: он не отдал проверочный файл. Без проверки панель настройки не меняет. Ничего не изменено.');
    }
    $new['sandbox'] = 1;
    $new['sandbox_at'] = time();
    file_put_contents($poolFile, pool_text($new, $web));
    $undo = function (string $why) use ($poolFile, $poolOld, $reload): void {
        file_put_contents($poolFile, $poolOld);
        $reload();
        fail("Песочница не включена, прежние настройки возвращены, сайт работает как раньше.\n$why");
    };
    if (run([$php['bin'], '-t'], $t) !== 0) {
        file_put_contents($poolFile, $poolOld);
        fail("PHP-FPM не принял настройки песочницы, ничего не изменено:\n$t");
    }
    $reload();
    [$answered, $runs, $tmp] = sandbox_selftest($new);
    if (!$answered) { // пул мог ещё не подняться
        sleep(2);
        [$answered, $runs, $tmp] = sandbox_selftest($new);
    }
    if (!$answered) {
        $undo('После включения сайт не отдал проверочный файл.');
    }
    if ($runs) {
        $undo('Запрет не подействовал: PHP сайта по-прежнему запускает программы. Возможно, эта сборка PHP-FPM не принимает такой запрет в настройках пула.');
    }
    if (!$tmp) {
        $undo('После включения PHP сайта не может создать временный файл.');
    }
    $after = sandbox_probe($new);
    if (($why = adopt_diff($before, $after)) !== '') {
        $undo($why . ' Похоже, сайту нужны запуск программ или общая /tmp.');
    }
    file_put_contents(META_DIR . "/$domain.json", json_encode($new, JSON_UNESCAPED_SLASHES));
    echo "Песочница у сайта $domain включена.\n"
        . '- PHP сайта больше не может запускать программы на сервере' . ($ran ? ' (до включения мог)' : '') . ".\n"
        . "- PHP сайта видит только каталог сайта: общая /tmp для него закрыта, временные файлы лежат в {$m['home']}/tmp.\n"
        . "- Главная страница отвечает как раньше: код {$after[0]}" . ($after[2] !== '' ? ", «{$after[2]}»" : '') . ".\n"
        . "Панель проверила главную страницу. Пройдите по сайту сами: загрузку картинок, формы, оплату, админку. Если что-то перестало работать, выключите песочницу той же кнопкой.\n";
    exit(0);
}

function sandbox_dispatch(string $cmd, array $argv): bool
{
    $d = strtolower((string) ($argv[2] ?? ''));
    switch ($cmd) {
        case 'sandbox-list':
            echo json_encode(sandbox_list(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return true;
        case 'sandbox-on':
            sandbox_set($d, true);
            return true;
        case 'sandbox-off':
            sandbox_set($d, false);
            return true;
    }
    return false;
}
