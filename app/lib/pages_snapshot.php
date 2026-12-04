<?php
/**
 * Dewiar Server Panel — раздел «Слепок сервера».
 *
 * Слепок — один зашифрованный файл со всем, что создано в панели. Здесь его снимают, скачивают, загружают на новом
 * сервере и разворачивают. Работа идёт в фоне на сервере (помощник, helper_snap.php), страница только показывает ход.
 * Каркас отдаёт PHP, всё живое (список, ход работы, план, отчёт) рисует snapshot.js по ответам этого же раздела.
 */

/** Запросы страницы: состояние, скачивание и действия. Всё только для администратора. */
function route_snapshot(): void
{
    $op = (string) ($_GET['op'] ?? '');
    if ($op === '') {
        page_snapshot();
        return;
    }
    if ($op === 'get') { // скачивание файла слепка
        $f = (string) ($_GET['f'] ?? '');
        if (!preg_match('/^dewiar-slepok-[A-Za-z0-9._-]{1,90}\.dwrs$/', $f)) {
            http_response_code(404);
            return;
        }
        $st = helper_json(['snapshot-status'])['data'] ?? [];
        $size = 0;
        foreach ($st['list'] ?? [] as $x) {
            $size = $x['file'] === $f ? (int) $x['bytes'] : $size;
        }
        if ($size <= 0) {
            http_response_code(404);
            return;
        }
        session_write_close();
        @set_time_limit(0);
        audit('snapshot: download', $f, true);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $f . '"');
        header('Content-Length: ' . $size);
        helper_stream(['snapshot-cat', $f]);
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    $json = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    if ($op === 'status') {
        session_write_close();
        [$rc, $out] = helper(['snapshot-status']);
        echo $rc === 0 && json_decode($out) !== null ? $out : json_encode(['error' => 'Не удалось получить состояние: ' . mb_substr(trim($out), 0, 300)], $json);
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_ok()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'log' => 'Запрос отклонён: обновите страницу и повторите.'], $json);
        return;
    }
    session_write_close();
    @set_time_limit(600);
    $file = (string) ($_POST['file'] ?? '');
    $pass = json_encode(['pass' => (string) ($_POST['pass'] ?? '')]);
    switch ($op) {
        case 'make':
            [$rc, $out] = helper(['snapshot-make'], $pass);
            audit('snapshot: make', '', $rc === 0);
            break;
        case 'inspect': // читает описание и считает план; ничего не меняет
            [$rc, $out] = helper(['snapshot-inspect', $file], $pass);
            if ($rc === 0 && json_decode($out) !== null) {
                echo '{"ok":true,"data":' . $out . '}';
                return;
            }
            break;
        case 'apply':
            [$rc, $out] = helper(['snapshot-apply', $file], $pass);
            audit('snapshot: apply', $file, $rc === 0);
            cache_clear(true);
            break;
        case 'delete':
            [$rc, $out] = helper(['snapshot-delete', $file]);
            audit('snapshot: delete', $file, $rc === 0);
            break;
        case 'put': // очередная часть загружаемого файла
            $tmp = (string) ($_FILES['chunk']['tmp_name'] ?? '');
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                echo json_encode(['ok' => false, 'log' => 'Часть файла не дошла до сервера. Повторите загрузку.'], $json);
                return;
            }
            [$rc, $out] = helper(['snapshot-put', (string) ($_POST['id'] ?? ''), (string) ($_POST['offset'] ?? '')], (string) file_get_contents($tmp));
            break;
        case 'put-done':
            [$rc, $out] = helper(['snapshot-put-done', (string) ($_POST['id'] ?? ''), (string) ($_POST['name'] ?? '')]);
            audit('snapshot: upload', (string) ($_POST['name'] ?? ''), $rc === 0);
            if ($rc === 0 && json_decode($out) !== null) {
                echo '{"ok":true,"data":' . $out . '}';
                return;
            }
            break;
        default:
            $rc = 1;
            $out = 'Неизвестное действие';
    }
    echo json_encode(['ok' => $rc === 0, 'log' => trim($out)], $json);
}

/** «Слепок по расписанию»: панель сама снимает слепок, выгружает в хранилище и убирает старые. */
function snapshot_auto_block(?array $result): string
{
    $a = helper_json(['snapauto-get'])['data'] ?? null;
    if (!is_array($a)) {
        return '';
    }
    $s = (array) ($a['state'] ?? []);
    $days = [1 => 'понедельник', 2 => 'вторник', 3 => 'среда', 4 => 'четверг', 5 => 'пятница', 6 => 'суббота', 7 => 'воскресенье'];
    $h = '<section class="panel form" id="snap-auto"><h2>Слепок по расписанию' . (!empty($a['on']) ? ' <span class="badge ok">включён</span>' : '') . '</h2>'
        . '<p class="muted">Панель сама снимает слепок в назначенный час, выгружает его во внешнее хранилище и убирает старые файлы. Так у вас всегда есть свежая копия всего сервера, которая лежит не на нём.</p>';
    if ($result) {
        $h .= '<p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . nl2br(e(trim($result[1]))) . '</p>';
    }
    if (!empty($a['on'])) { // что было в последний раз и когда следующий
        $last = !empty($s['error']) ? '<span class="bad-text">последний слепок не снят: ' . e((string) $s['error']) . '</span>'
            : (!empty($s['ok']) ? 'последний снят ' . date('d.m.Y H:i', (int) $s['ok']) . ' (' . e(fmt_bytes((float) ($s['bytes'] ?? 0))) . ')'
                . (!empty($s['uploaded']) ? ', выгружен в хранилище' : (!empty($s['upload_error']) ? ', <span class="bad-text">в хранилище не выгружен: ' . e((string) $s['upload_error']) . '</span>' : ', лежит на сервере'))
                : 'ещё ни одного не снято');
        $h .= '<p class="snap-auto-state">Следующий: <b>' . ((int) $a['next'] <= time() ? 'в ближайшие минуты' : date('d.m.Y H:i', (int) $a['next'])) . '</b> · ' . $last . '</p>';
    }
    $h .= '<form method="post" action="?p=snapshot#snap-auto">' . csrf_field() . '<input type="hidden" name="op" value="auto">'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . (!empty($a['on']) ? ' checked' : '') . '> Снимать слепок по расписанию</label>'
        . '<div class="snap-auto-grid"><label>Как часто<select name="every"><option value="week"' . ($a['every'] === 'week' ? ' selected' : '') . '>раз в неделю</option><option value="day"' . ($a['every'] === 'day' ? ' selected' : '') . '>каждый день</option></select></label>'
        . '<label id="snap-auto-day">День недели<select name="weekday">';
    foreach ($days as $n => $name) {
        $h .= '<option value="' . $n . '"' . ((int) $a['weekday'] === $n ? ' selected' : '') . '>' . $name . '</option>';
    }
    $h .= '</select></label><label>Час (по часам сервера)<select name="hour">';
    for ($i = 0; $i < 24; $i++) {
        $h .= '<option value="' . $i . '"' . ((int) $a['hour'] === $i ? ' selected' : '') . '>' . sprintf('%02d:00', $i) . '</option>';
    }
    $h .= '</select></label><label>Хранить на сервере<select name="keep">';
    foreach ([1, 2, 3, 5, 7, 10] as $n) {
        $h .= '<option value="' . $n . '"' . ((int) $a['keep'] === $n ? ' selected' : '') . '>' . $n . ' ' . ($n === 1 ? 'последний' : 'последних') . '</option>';
    }
    $h .= '</select></label></div>'
        . '<label>Пароль для слепков по расписанию<input type="password" name="pass" autocomplete="new-password" minlength="10" placeholder="' . (!empty($a['has_pass']) ? 'задан; оставьте пустым, чтобы не менять' : 'не короче 10 знаков') . '"></label>'
        . '<p class="muted">Этим паролем шифруется каждый слепок расписания. Он хранится на сервере в файле, который читает только root: иначе панель не смогла бы снять слепок без вас. '
        . 'В панели он не показывается. Запишите его у себя: без пароля слепок не развернуть.</p>';
    if (!empty($a['remote_ready'])) {
        $h .= '<label class="check"><input type="checkbox" name="remote" value="1"' . (!empty($a['remote']) ? ' checked' : '') . '> Выгружать в хранилище ' . e((string) $a['remote_where']) . '</label>'
            . '<label class="snap-auto-short">Хранить в хранилище<select name="keep_remote">';
        foreach ([1, 2, 4, 8, 12, 30] as $n) {
            $h .= '<option value="' . $n . '"' . ((int) $a['keep_remote'] === $n ? ' selected' : '') . '>' . $n . ' ' . ($n === 1 ? 'последний' : 'последних') . '</option>';
        }
        $h .= '</select></label>';
    } else {
        $h .= '<p class="snap-auto-hint">Внешнее хранилище не подключено, поэтому слепки будут лежать только на этом сервере. Подключите Яндекс Диск, Nextcloud или другое хранилище с WebDAV: '
            . '<a href="?p=backups#remote">«Данные» → «Резервные копии»</a>. После этого здесь появится отметка «Выгружать в хранилище».</p>';
    }
    return $h . '<p class="muted">Расписание удаляет только те слепки, которые сняло само. Снятые вручную остаются, пока вы не удалите их сами.</p>'
        . '<div class="inline"><button class="btn primary" type="submit">Сохранить расписание</button></div></form></section>';
}

function page_snapshot(): void
{
    $autoResult = null;
    if (($_POST['op'] ?? '') === 'auto') {
        $op = form_post();
        if ($op === '!csrf') {
            $autoResult = [1, 'Сессия устарела, обновите страницу'];
        } else {
            $autoResult = helper(['snapauto-save'], (string) json_encode(['on' => !empty($_POST['on']), 'every' => (string) ($_POST['every'] ?? 'week'), 'weekday' => (int) ($_POST['weekday'] ?? 1),
                'hour' => (int) ($_POST['hour'] ?? 4), 'keep' => (int) ($_POST['keep'] ?? 3), 'remote' => !empty($_POST['remote']), 'keep_remote' => (int) ($_POST['keep_remote'] ?? 4), 'pass' => (string) ($_POST['pass'] ?? '')]));
            audit('snapshot: schedule', !empty($_POST['on']) ? 'включён' : 'выключен', $autoResult[0] === 0);
        }
    }
    ob_start();
    echo '<section class="panel snap-intro"><div class="snap-lead"><h2>Весь сервер в одном файле</h2>'
        . '<p>Слепок — это один зашифрованный файл, в котором лежит всё, что вы создали в панели: сайты с файлами, базы данных, сертификаты, учётные записи и настройки. '
        . 'На новом сервере достаточно поставить панель, загрузить этот файл и нажать «Развернуть»: сайты поднимутся в том же виде.</p>'
        . '<p class="muted">Пригодится для переезда на другой сервер, для копии «на чёрный день» и чтобы быстро поднять второй такой же сервер. '
        . 'Снятие слепка только читает сервер. Разворачивание ничего не перезаписывает: сайт или база, которые уже есть, пропускаются.</p></div>'
        . '<div class="snap-what"><div><h3>Входит в слепок</h3><ul>'
        . '<li>сайты, созданные в панели: файлы, настройки nginx с ручными правками, версия PHP</li>'
        . '<li>базы данных и их пользователи с прежними паролями</li>'
        . '<li>сертификаты и сведения для их автопродления</li>'
        . '<li>FTP-учётные записи и задания планировщика</li>'
        . '<li>настройки оповещений и ИИ-помощника, свои проверки, пользователи панели</li></ul></div>'
        . '<div><h3>Не входит</h3><ul>'
        . '<li>сайты, созданные не в панели: их устройство панель не знает</li>'
        . '<li>почта, DNS-записи, правила файрвола</li>'
        . '<li>расписание резервных копий и сами копии</li>'
        . '<li>лицензия и вход главного администратора: у нового сервера они свои</li></ul></div></div></section>';

    echo '<div id="snap-app" data-max="' . (int) (8 * 1048576) . '">';
    // Ход работы: виден, пока слепок снимается или разворачивается, и остаётся с итогом
    echo '<section class="panel snap-job" id="snap-job" hidden><h2 id="snap-job-title"></h2><div class="snap-bar"><i></i></div><pre class="snap-log" id="snap-log"></pre><div id="snap-report"></div></section>';

    echo '<section class="panel form" id="snap-make"><h2>Снять слепок этого сервера</h2><p class="muted" id="snap-here"></p>'
        . '<label>Пароль слепка<input type="password" id="snap-pass" autocomplete="new-password" minlength="10" placeholder="не короче 10 знаков"></label>'
        . '<label>Пароль ещё раз<input type="password" id="snap-pass2" autocomplete="new-password"></label>'
        . '<p class="muted">Пароль шифрует файл: в слепке пароли баз, ключи сертификатов и токены. Панель пароль не хранит. Без него слепок не прочитать и не развернуть, восстановить его нельзя.</p>'
        . '<div class="inline"><button type="button" class="btn primary" id="snap-make-btn">Снять слепок</button><span class="snap-msg" id="snap-make-msg"></span></div></section>';

    echo '<section class="panel" id="snap-files"><h2>Слепки на этом сервере</h2><div id="snap-list" class="rm-list"><p class="muted">Загрузка…</p></div>'
        . '<div class="snap-upload"><label class="btn" for="snap-file">Загрузить слепок с компьютера</label><input type="file" id="snap-file" accept=".dwrs" hidden>'
        . '<span class="snap-msg" id="snap-up-msg"></span><div class="snap-bar" id="snap-up-bar" hidden><i></i></div></div>'
        . '<p class="muted">Слепки хранятся на сервере в закрытом каталоге. Скачайте файл и держите его в другом месте: копия, которая лежит только на этом сервере, пропадёт вместе с ним.</p></section>';

    echo snapshot_auto_block($autoResult);

    // Разворачивание: появляется после выбора файла
    echo '<section class="panel form" id="snap-deploy" hidden><h2>Развернуть слепок</h2><p class="muted" id="snap-deploy-file"></p>'
        . '<label>Пароль слепка<input type="password" id="snap-dpass" autocomplete="off"></label>'
        . '<div class="inline"><button type="button" class="btn" id="snap-inspect-btn">Проверить и показать план</button><span class="snap-msg" id="snap-deploy-msg"></span></div>'
        . '<div id="snap-plan"></div></section>';
    echo '</div><script src="' . e(asset('snapshot.js')) . '"></script>';
    layout('Слепок сервера', 'snapshot', (string) ob_get_clean(),
        'Перенос всего сервера одним файлом. <a href="?p=help#snapshot">Подробнее в справке</a>.');
}
