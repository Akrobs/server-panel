<?php
/**
 * Слепок сервера по расписанию и его выгрузка во внешнее хранилище.
 *
 * Зачем. Слепок, снятый вручную, быстро устаревает, а копия, которая лежит только на этом сервере, пропадёт вместе с ним.
 * По расписанию панель сама снимает слепок, выгружает его в хранилище (то же, что подключено для резервных копий: WebDAV)
 * и следит за числом хранимых файлов.
 *
 * Пароль. Слепок шифруется паролем, а без человека ввести его некому, поэтому для расписания пароль хранится на сервере:
 * в файле, который читает только root. В панель он не возвращается. Файл в хранилище без пароля прочитать нельзя.
 *
 * Чужого расписание не трогает: удаляет оно только те слепки, которые сняло само, и на сервере, и в хранилище
 * (в хранилище у них отдельная папка).
 */

const SNAPAUTO_FILE = '/etc/dewiar-panel/snap-auto.json';
const SNAPAUTO_STATE = '/var/lib/dewiar-checks/snap-auto.json';
const SNAPAUTO_FOLDER = 'slepki';

function snapauto_cfg(): array
{
    $c = json_decode((string) @file_get_contents(SNAPAUTO_FILE), true);
    return (is_array($c) ? $c : []) + ['on' => false, 'every' => 'week', 'weekday' => 1, 'hour' => 4, 'keep' => 3, 'remote' => false, 'keep_remote' => 4, 'pass' => '', 'since' => 0];
}

function snapauto_state(?array $set = null): array
{
    $s = json_decode((string) @file_get_contents(SNAPAUTO_STATE), true);
    $s = (is_array($s) ? $s : []) + ['started' => 0, 'ok' => 0, 'file' => '', 'bytes' => 0, 'error' => '', 'uploaded' => 0, 'upload_error' => ''];
    if ($set !== null) {
        $s = $set + $s;
        if (!is_dir(dirname(SNAPAUTO_STATE))) {
            @mkdir(dirname(SNAPAUTO_STATE), 0755, true);
        }
        @file_put_contents(SNAPAUTO_STATE, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    return $s;
}

/** Хранилище подключено (адрес и пароль есть). Его переключатель «выгружать копии» к слепкам не относится. */
function snapauto_remote_ready(): bool
{
    $r = remote_cfg();
    return $r['url'] !== '' && $r['pass'] !== '';
}

/** Последний назначенный момент не позже $now: [момент, следующий момент]. */
function snapauto_slot(array $c, int $now): array
{
    $t = mktime((int) $c['hour'], 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
    $step = 86400;
    if ($c['every'] === 'week') {
        $t = strtotime('-' . (((int) date('N', $t) - (int) $c['weekday'] + 7) % 7) . ' days', $t);
        $step = 7 * 86400;
    }
    if ($t > $now) {
        $t = strtotime($c['every'] === 'week' ? '-7 days' : '-1 day', $t); // через strtotime: переход на летнее время не сдвигает час
    }
    return [$t, strtotime($c['every'] === 'week' ? '+7 days' : '+1 day', $t)];
}

/** Для панели: настройки без пароля, состояние и время следующего слепка. */
function snapauto_public(): array
{
    $c = snapauto_cfg();
    $s = snapauto_state();
    $now = time();
    [$slot, $next] = snapauto_slot($c, $now);
    $due = $c['on'] && $slot > max((int) $c['since'], (int) $s['started']);
    $pub = array_diff_key($c, ['pass' => 1]);
    $pub['has_pass'] = $c['pass'] !== '';
    $pub['remote_ready'] = snapauto_remote_ready();
    $pub['remote_where'] = $pub['remote_ready'] ? (string) parse_url(remote_cfg()['url'], PHP_URL_HOST) : '';
    $pub['state'] = $s;
    $pub['next'] = $c['on'] ? ($due ? $now : $next) : 0;
    return $pub;
}

function snapauto_save(): void
{
    $in = stdin_json();
    $c = snapauto_cfg();
    $was = $c['on'];
    $c['on'] = !empty($in['on']);
    $c['every'] = ($in['every'] ?? '') === 'day' ? 'day' : 'week';
    $c['weekday'] = max(1, min(7, (int) ($in['weekday'] ?? 1)));
    $c['hour'] = max(0, min(23, (int) ($in['hour'] ?? 4)));
    $c['keep'] = max(1, min(10, (int) ($in['keep'] ?? 3)));
    $c['remote'] = !empty($in['remote']);
    $c['keep_remote'] = max(1, min(30, (int) ($in['keep_remote'] ?? 4)));
    $pass = (string) ($in['pass'] ?? '');
    if ($pass !== '') {
        snap_pass_check($pass);
        $c['pass'] = $pass;
    }
    if ($c['on'] && $c['pass'] === '') {
        fail('Задайте пароль для слепков по расписанию: без него панель не сможет зашифровать файл. Настройки не сохранены.');
    }
    if ($c['on'] && $c['remote'] && !snapauto_remote_ready()) {
        fail('Внешнее хранилище ещё не подключено. Подключите его в «Данные» → «Резервные копии» или снимите отметку «Выгружать в хранилище». Настройки не сохранены.');
    }
    if ($c['on'] && $c['remote'] && ($err = remote_mkdirs(remote_cfg(), SNAPAUTO_FOLDER)) !== null) {
        fail("Хранилище не приняло запрос: $err.\nНастройки не сохранены.");
    }
    if ($c['on']) {
        $c['since'] = time(); // слепок — в ближайший назначенный час, а не сразу после сохранения
    }
    if ($c['on'] && !$was) {
        snapauto_state(['error' => '', 'upload_error' => '']);
    }
    file_put_contents(SNAPAUTO_FILE, json_encode($c, JSON_UNESCAPED_UNICODE));
    chmod(SNAPAUTO_FILE, 0600);
    if (!$c['on']) {
        echo "Слепок по расписанию выключен. Уже снятые слепки остаются на месте.\n";
        exit(0);
    }
    [, $next] = snapauto_slot($c, time());
    echo 'Расписание сохранено. Ближайший слепок: ' . date('d.m.Y H:i', $next) . ' по часам сервера.'
        . ($c['remote'] ? "\nПосле снятия файл будет выгружен в хранилище, в папку dewiar-backups/" . gethostname() . '/' . SNAPAUTO_FOLDER . '.' : "\nФайл останется на этом сервере: выгрузка в хранилище не включена.") . "\n";
    exit(0);
}

/** Раз в пять минут: если назначенный час настал, запускает снятие слепка в фоне. */
function snapauto_tick(): void
{
    $c = snapauto_cfg();
    if (!$c['on'] || $c['pass'] === '') {
        return;
    }
    $now = time();
    $s = snapauto_state();
    [$slot] = snapauto_slot($c, $now);
    if ($slot <= max((int) $c['since'], (int) $s['started']) || snap_busy()) {
        return; // этот слепок уже снят (или снимается), либо идёт другая работа со слепком: попробуем через пять минут
    }
    snapauto_state(['started' => $now]);
    ob_start();
    snap_start('make', ['pass' => $c['pass'], 'auto' => true]);
    ob_end_clean();
}

/** Адрес папки слепков в хранилище. */
function snapauto_remote_dir(array $r): string
{
    return remote_base($r) . '/' . SNAPAUTO_FOLDER;
}

/** Слепки расписания в хранилище: имена файлов, от старых к новым. null — хранилище не ответило. */
function snapauto_remote_list(array $r): ?array
{
    $rc = dav($r, ['-X', 'PROPFIND', '-H', 'Depth: 1', '--max-time', '60', snapauto_remote_dir($r) . '/'], $o);
    if ($rc !== 0 || !in_array(dav_code($o), [207, 200], true)) {
        return null;
    }
    preg_match_all('~(dewiar-slepok-[A-Za-z0-9._-]{1,90}\.dwrs)\s*<~', rawurldecode((string) $o), $m);
    $names = array_values(array_unique($m[1]));
    sort($names); // в имени дата и время: порядок по имени и есть порядок по времени
    return $names;
}

/** После удачного снятия по расписанию: отметка на файле, выгрузка, уборка старых. Возвращает итог для отчёта. */
function snapauto_after(array $report): array
{
    $c = snapauto_cfg();
    $dir = snap_dir();
    $name = (string) $report['file'];
    $card = json_decode((string) @file_get_contents("$dir/$name.json"), true);
    if (is_array($card)) { // отметка «снят расписанием»: только такие файлы расписание потом удаляет
        $card['auto'] = true;
        file_put_contents("$dir/$name.json", json_encode($card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    $res = ['uploaded' => false, 'upload_error' => '', 'removed' => [], 'removed_remote' => []];
    if ($c['remote']) {
        $r = remote_cfg();
        $err = snapauto_remote_ready() ? remote_mkdirs($r, SNAPAUTO_FOLDER) : 'хранилище не подключено';
        if ($err === null) {
            snap_log('Выгрузка в хранилище: ' . snap_mb((int) $report['bytes']) . '…');
            $rc = dav($r, ['-T', "$dir/$name", '--max-time', '21600', snapauto_remote_dir($r) . '/' . rawurlencode($name)], $o);
            $code = dav_code($o);
            if ($rc !== 0 || !in_array($code, [200, 201, 204], true)) {
                $err = $code === 507 ? 'в хранилище закончилось место' : ($code === 0 ? 'связь с хранилищем оборвалась' : "хранилище ответило кодом $code");
            }
        }
        if ($err === null) {
            $res['uploaded'] = true;
            snap_log('Выгружено в хранилище: ' . $name);
            $list = snapauto_remote_list($r);
            foreach (array_slice((array) $list, 0, max(0, count((array) $list) - (int) $c['keep_remote'])) as $old) {
                if ($old !== $name) {
                    dav($r, ['-X', 'DELETE', '--max-time', '120', snapauto_remote_dir($r) . '/' . rawurlencode($old)], $o2);
                    $res['removed_remote'][] = $old;
                    snap_log('В хранилище удалён старый слепок: ' . $old);
                }
            }
        } else {
            $res['upload_error'] = $err;
            snap_log('ОШИБКА  выгрузка в хранилище: ' . $err . '. Слепок остался на сервере.');
        }
    }
    // На сервере: оставляем последние слепки расписания, снятые вручную не трогаем
    $auto = [];
    foreach (scandir($dir) ?: [] as $f) {
        if (preg_match(SNAP_RE, $f) && !empty(json_decode((string) @file_get_contents("$dir/$f.json"), true)['auto'])) {
            $auto[$f] = (int) filemtime("$dir/$f");
        }
    }
    arsort($auto);
    foreach (array_slice(array_keys($auto), (int) $c['keep']) as $old) {
        if ($old !== $name) {
            @unlink("$dir/$old");
            @unlink("$dir/$old.json");
            $res['removed'][] = $old;
            snap_log('На сервере удалён старый слепок расписания: ' . $old);
        }
    }
    snapauto_state(['ok' => time(), 'file' => $name, 'bytes' => (int) $report['bytes'], 'error' => '', 'uploaded' => $res['uploaded'] ? time() : 0, 'upload_error' => $res['upload_error']]);
    return $res;
}

function snapauto_failed(string $why): void
{
    snapauto_state(['error' => mb_substr($why, 0, 400)]);
}

/** Сообщение в Telegram, если слепок по расписанию не снялся или не выгрузился. */
function snapauto_alerts(int $now): array
{
    $c = snapauto_cfg();
    if (!$c['on']) {
        return [];
    }
    $s = snapauto_state();
    if ($s['error'] !== '') {
        return ['snapauto' => ['Слепок по расписанию не снят: ' . $s['error'], 24 * 3600, true]];
    }
    if ($s['upload_error'] !== '') {
        return ['snapauto' => ['Слепок по расписанию снят, но не выгружен в хранилище: ' . $s['upload_error'] . '. Файл лежит только на сервере.', 24 * 3600, true]];
    }
    return [];
}

function snapauto_dispatch(string $cmd, array $argv): bool
{
    switch ($cmd) {
        case 'snapauto-get':
            echo json_encode(snapauto_public(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return true;
        case 'snapauto-save':
            snapauto_save();
            return true;
        case 'snapauto-tick':
            snapauto_tick();
            return true;
    }
    return false;
}
