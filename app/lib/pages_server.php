<?php
declare(strict_types=1);

/**
 * Страницы: службы, процессы, расписание, FTP, почта, Docker, посещаемость, доступность сайтов, оповещения.
 */

/* ---------- Службы ---------- */

function page_services(): void
{
    $services = helper_json(['services']);
    ob_start();
    if (isset($services['error'])) {
        echo '<p class="alert">' . nl2br(e($services['error'])) . '</p>';
    } else {
        echo '<section class="panel"><table class="svc-table"><thead><tr><th>Служба</th><th>Состояние</th><th>Автозапуск</th><th></th></tr></thead><tbody>';
        foreach ($services['data'] as $sv) {
            $ss = svc_state($sv);
            $name = (string) preg_replace('/\.service$/', '', $sv['unit']);
            echo '<tr><td><b>' . e($name) . '</b></td><td><span class="badge ' . $ss[0] . '">' . $ss[1] . '</span></td><td>' . ($sv['enabled'] === 'enabled' ? 'Включён' : e($sv['enabled'])) . '</td><td class="right">';
            if (preg_match('/^(nginx|apache2|httpd|(fp2-)?php[0-9.]*-?fpm)$/', $name)) {
                echo action_btn('', 'service_reload', $sv['unit'], 'Перечитать конфиг', 'Перечитать конфигурацию ' . $name,
                    'Служба ' . $name . ' применит новые настройки без остановки. Сайты не прерываются.') . ' ';
            }
            if ($ss[0] === 'bad') { // остановлена, хотя должна запускаться: даём разобраться и, для PHP, убрать из автозапуска
                if (preg_match('/^(fp2-)?php[0-9.]*-?fpm$/', $name)) {
                    echo action_btn('', 'sec_php_off', $sv['unit'], 'Отключить автозапуск', 'Отключить ' . $name, 'Служба ' . $name . ' перестанет запускаться при загрузке сервера. Если на ней работают сайты, панель откажет. Пакет не удаляется: включить можно обратно.') . ' ';
                }
                echo ai_ask_btn('Служба ' . $name . ' на сервере остановлена, хотя её автозапуск включён. Посмотри её состояние и журнал, выясни причину и скажи, нужна ли она: какие сайты или программы ей пользуются. Предложи, что сделать. Менять что-либо только после моего подтверждения.') . ' ';
            }
            echo action_btn('', 'service_restart', $sv['unit'], 'Перезапустить', 'Перезапустить ' . $name,
                'Служба ' . $name . ' будет перезапущена. Для nginx сначала проверяется конфигурация.') . ' ';
            if (!can('admin')) { // остановка и запуск служб — только администратору
            } elseif ($sv['active'] === 'active') {
                $what = $name === 'nginx' ? 'Все сайты на сервере перестанут открываться.' : (preg_match('/php/', $name) ? 'Сайты на этой версии PHP перестанут открываться.'
                    : (preg_match('/^(mariadb|mysql|mysqld)$/', $name) ? 'Сайты, которым нужна база данных, перестанут работать.' : 'То, что зависит от этой службы, перестанет работать.'));
                echo action_btn('danger', 'service_stop', $sv['unit'], 'Остановить', 'Остановить ' . $name,
                    $what . ' Служба будет стоять, пока вы не нажмёте «Запустить» или пока сервер не перезагрузится. Автозапуск не меняется.');
            } else {
                echo action_btn('', 'service_start', $sv['unit'], 'Запустить', 'Запустить ' . $name, 'Служба ' . $name . ' будет запущена. Для nginx сначала проверяется конфигурация.');
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></section>';
    }
    echo '<section class="panel"><h2>Сервер</h2><p class="muted">Полная перезагрузка сервера. Все сайты будут недоступны 1–3 минуты.</p>'
        . action_btn('danger', 'reboot', '', 'Перезагрузить сервер', 'Перезагрузить сервер',
            'Сервер будет перезагружен целиком. Сайты, почта и панель будут недоступны 1–3 минуты.') . '</section>';
    layout('Службы и сервер', 'services', (string) ob_get_clean(), '«Перечитать конфиг» применяет новые настройки без остановки сайтов. «Перезапустить» останавливает службу на несколько секунд. <a href="?p=help#services">Когда что выбирать</a>');
}

/* ---------- Процессы ---------- */

function page_processes(): void
{
    $sort = ($_GET['s'] ?? '') === 'mem' ? 'mem' : 'cpu';
    $list = proc_list($sort);
    $gpus = gpu_stats();
    ob_start();
    echo '<div class="toolbar"><span class="muted grow">Первые 30 процессов. Процессор показан как средняя загрузка одного ядра за время работы процесса.</span><div class="seg" role="group" aria-label="Сортировка">'
        . '<a href="?p=processes&amp;s=cpu"' . ($sort === 'cpu' ? ' class="on" aria-current="true"' : '') . '>По процессору</a>'
        . '<a href="?p=processes&amp;s=mem"' . ($sort === 'mem' ? ' class="on" aria-current="true"' : '') . '>По памяти</a></div><a class="btn" href="?p=processes&amp;s=' . $sort . '">Обновить</a></div>';
    if ($gpus) {
        echo '<div class="stats">';
        foreach ($gpus as $i => $g) {
            echo gauge('Видеокарта' . (count($gpus) > 1 ? ' ' . ($i + 1) : '') . ': ' . $g['name'], $g['util'] / 100, 'видеопамять ' . fmt_bytes($g['mem_used']) . ' из ' . fmt_bytes($g['mem_total']),
                trim(($g['temp'] !== null ? $g['temp'] . ' °C' : '') . ($g['power'] !== null ? ' · ' . round($g['power']) . ' Вт' : ''), ' ·'));
        }
        echo '</div>';
    }
    echo '<section class="panel">';
    if (!$list) {
        echo '<p class="muted">Список процессов получить не удалось.</p>';
    } else {
        echo '<table class="bars"><thead><tr><th>Процесс</th><th>Пользователь</th><th class="num">Процессор</th><th class="num">Память</th><th class="num">Занимает</th><th class="num">Работает</th></tr></thead><tbody>';
        foreach ($list as $p) {
            echo '<tr><td><span class="mono cmd" title="' . e($p['cmd']) . '">' . e(mb_strimwidth($p['cmd'], 0, 90, '…')) . '</span><div class="muted">PID ' . $p['pid'] . '</div></td><td>' . e($p['user']) . '</td>'
                . '<td class="num">' . number_format($p['cpu'], 1, ',', '') . '%</td><td class="num">' . number_format($p['mem'], 1, ',', '') . '%</td><td class="num">' . e(fmt_bytes($p['rss'])) . '</td><td class="num">' . e(fmt_uptime($p['time'])) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    layout('Процессы', 'processes', (string) ob_get_clean(), 'Какие программы сейчас нагружают процессор и занимают память.');
}

/* ---------- Планировщик ---------- */

function page_cron(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'add') {
        $result = helper(['cron-add'], (string) json_encode(['schedule' => (string) ($_POST['schedule'] ?? ''), 'user' => (string) ($_POST['user'] ?? ''),
            'command' => (string) ($_POST['command'] ?? ''), 'comment' => (string) ($_POST['comment'] ?? '')]));
    }
    $res = helper_json(['cron-list']);
    ob_start();
    echo form_result($result);
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Планировщик', 'cron', (string) ob_get_clean());
        return;
    }
    $keep = $result && $result[0] !== 0;
    echo '<form class="panel form wide" method="post" action="?p=cron">' . csrf_field() . '<input type="hidden" name="op" value="add"><h2>Новое задание</h2>';
    echo '<div class="inline"><label>Расписание<input name="schedule" id="cron-schedule" required placeholder="*/5 * * * *" class="mono" value="' . e($keep ? ($_POST['schedule'] ?? '') : '') . '"></label>'
        . '<label>Готовые варианты<select data-fill="cron-schedule"><option value="">выбрать…</option><option value="*/5 * * * *">каждые 5 минут</option><option value="0 * * * *">каждый час</option>'
        . '<option value="0 3 * * *">каждый день в 03:00</option><option value="0 9 * * 1">по понедельникам в 09:00</option><option value="0 0 1 * *">первого числа месяца</option></select></label>'
        . '<label>От имени<select name="user">';
    foreach ($res['data']['users'] as $u) {
        echo '<option>' . e($u) . '</option>';
    }
    echo '</select></label></div>';
    echo '<label>Команда<input name="command" required class="mono" placeholder="/usr/bin/php /var/www/site/cron.php" value="' . e($keep ? ($_POST['command'] ?? '') : '') . '"></label>';
    echo '<label>Пометка для себя<input name="comment" maxlength="120" placeholder="Например: рассылка писем" value="' . e($keep ? ($_POST['comment'] ?? '') : '') . '"></label>';
    echo '<div class="form-foot"><span class="muted">Пять полей: минута, час, день месяца, месяц, день недели.</span><button class="btn primary" type="submit">Добавить задание</button></div></form>';

    echo '<section class="panel"><h2>Задания панели</h2>';
    if (!$res['data']['own']) {
        echo '<p class="muted">Заданий пока нет.</p>';
    } else {
        echo '<table><thead><tr><th>Расписание</th><th>От имени</th><th>Команда</th><th></th></tr></thead><tbody>';
        foreach ($res['data']['own'] as $j) {
            echo '<tr><td class="mono">' . e($j['schedule']) . '</td><td>' . e($j['user']) . '</td><td><span class="mono">' . e($j['command']) . '</span>'
                . ($j['comment'] !== '' ? '<div class="muted">' . e($j['comment']) . '</div>' : '') . '</td><td class="right">'
                . action_btn('', 'cron_delete', $j['id'], 'Удалить', 'Удалить задание', 'Задание «' . $j['command'] . '» больше не будет запускаться.') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    if ($res['data']['other']) {
        echo '<details class="panel"><summary><b>Другие задания на сервере</b> <span class="muted">' . count($res['data']['other']) . ', только просмотр</span></summary><table><tbody>';
        foreach ($res['data']['other'] as $o) {
            echo '<tr><td class="mono muted">' . e($o['source']) . '</td><td class="mono">' . e($o['line']) . '</td></tr>';
        }
        echo '</tbody></table></details>';
    }
    layout('Планировщик', 'cron', (string) ob_get_clean(), 'Задания, которые сервер выполняет по расписанию: обновление данных, рассылки, очистка. <a href="?p=help#cron">Как записывать расписание</a>');
}

/* ---------- FTP ---------- */

function page_ftp(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'add') {
        $result = helper(['ftp-add'], (string) json_encode(['login' => (string) ($_POST['login'] ?? ''), 'password' => (string) ($_POST['password'] ?? ''), 'domain' => (string) ($_POST['domain'] ?? '')]));
    } elseif ($op === 'passwd') {
        $result = helper(['ftp-passwd'], (string) json_encode(['login' => (string) ($_POST['login'] ?? ''), 'password' => (string) ($_POST['password'] ?? '')]));
    }
    $res = helper_json(['ftp-info']);
    ob_start();
    echo form_result($result);
    echo howto_block('ftp', empty($res['data']['accounts']));
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('FTP', 'ftp', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    if ($d['server'] !== 'proftpd') {
        echo '<section class="panel"><p>' . ($d['server'] ? 'На сервере установлен FTP-сервер <b>' . e($d['server']) . '</b>. Управление аккаунтами из панели пока поддерживается только для ProFTPD.'
            : 'FTP-сервер на этом сервере не найден. Файлы можно загружать через «Файлы» на странице сайта или по SFTP: он работает через SSH и не требует настройки.'
                . (can('admin') ? ' FTP-сервер ставится кнопкой: <a href="?p=components">«Сервер» → «Компоненты»</a>.' : '')) . '</p></section>';
    } elseif (!$d['confd']) {
        echo '<p class="alert">В настройках ProFTPD не подключён каталог /etc/proftpd/conf.d. Добавьте в proftpd.conf строку <code>Include /etc/proftpd/conf.d/</code> и обновите страницу.</p>';
    } else {
        echo '<form class="panel form" method="post" action="?p=ftp" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="add"><h2>Новый аккаунт</h2>';
        echo '<label>Логин<input name="login" required pattern="[a-z][a-z0-9_\-]{2,31}" placeholder="site_ftp"></label>';
        echo '<label>Пароль<input name="password" type="password" required minlength="10" autocomplete="new-password"><span class="muted">Не короче 10 символов.</span></label>';
        echo '<label>Сайт<select name="domain">';
        foreach ($d['sites'] as $s) {
            echo '<option value="' . e($s['domain']) . '">' . e($s['domain']) . '</option>';
        }
        echo '</select><span class="muted">Аккаунт будет видеть только каталог этого сайта.</span></label><button class="btn primary" type="submit">Создать аккаунт</button></form>';
        echo '<section class="panel"><h2>Аккаунты панели</h2>';
        if (!$d['accounts']) {
            echo '<p class="muted">Аккаунтов пока нет.</p>';
        } else {
            echo '<table><thead><tr><th>Логин</th><th>Каталог</th><th>Новый пароль</th><th></th></tr></thead><tbody>';
            foreach ($d['accounts'] as $a) {
                echo '<tr><td><b>' . e($a['login']) . '</b></td><td class="mono">' . e($a['home']) . '</td><td><form method="post" action="?p=ftp" class="inline" style="margin:0" autocomplete="off">' . csrf_field()
                    . '<input type="hidden" name="op" value="passwd"><input type="hidden" name="login" value="' . e($a['login']) . '"><input name="password" type="password" minlength="10" required aria-label="Новый пароль" autocomplete="new-password" style="width:170px">'
                    . '<button class="btn" type="submit">Сменить</button></form></td><td class="right">'
                    . action_btn('', 'ftp_delete', $a['login'], 'Удалить', 'Удалить FTP-аккаунт', 'Аккаунт ' . $a['login'] . ' потеряет доступ. Файлы сайта не удаляются.') . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';
    }
    layout('FTP', 'ftp', (string) ob_get_clean(), 'Доступ к файлам сайта по FTP. Каждый аккаунт привязан к одному сайту. <a href="?p=help#ftp">Подробнее</a>');
}

/* ---------- Почта ---------- */

function page_mail(): void
{
    $res = helper_json(['mail-info']);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Почта', 'mail', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    if (!$d['mta']) {
        echo '<section class="panel"><p>Почтовый сервер (Exim или Postfix) на этом сервере не найден.</p></section>';
        layout('Почта', 'mail', (string) ob_get_clean());
        return;
    }
    $q = (int) $d['queue'];
    $qs = $q >= 200 ? ['bad', 'Очередь переполнена'] : ($q >= 30 ? ['warn', 'Очередь растёт'] : ['ok', 'В норме']);
    echo '<div class="stats"><div class="stat"><div class="stat-label">Почтовый сервер</div><div class="stat-value">' . ($d['mta'] === 'exim' ? 'Exim' : 'Postfix') . ($d['dovecot'] ? ' + Dovecot' : '') . '</div></div>'
        . '<div class="stat"><div class="stat-label">Писем в очереди</div><div class="stat-value">' . $q . '</div><span class="badge ' . $qs[0] . '">' . $qs[1] . '</span></div>'
        . '<div class="stat"><div class="stat-label">Замороженных</div><div class="stat-value">' . (int) $d['frozen'] . '</div><div class="muted">сервер не смог их доставить</div></div>'
        . '<div class="stat"><div class="stat-label">Почтовых ящиков</div><div class="stat-value">' . ($d['mailboxes'] === null ? '—' : count($d['mailboxes'])) . '</div></div></div>';
    echo '<section class="panel"><h2>Очередь писем</h2>';
    if ($q === 0) {
        echo '<p class="muted">Очередь пуста, все письма отправлены.</p>';
    } else {
        $kind = (string) ($d['kind'] ?? 'other');
        if ($kind === 'local') {
            echo '<div class="advice"><p><b>Что это.</b> Почти все письма адресованы локальным пользователям сервера, а не людям. Это служебные сообщения: '
                . (!empty($d['cron']) ? 'отчёты заданий по расписанию (cron)' : 'отчёты заданий и уведомления системы') . '. Доставить их некуда, поэтому они копятся. <b>Это не спам и не взлом</b>, на ваши почтовые ящики они не влияют.</p>'
                . '<p><b>Что сделать.</b></p><ol><li>Нажмите «Удалить замороженные»: очередь очистится.</li><li>Включите автоочистку, чтобы такие письма удалялись сами.</li>'
                . '<li>Чтобы они перестали появляться, допишите в конец команды задания <span class="mono">&gt;/dev/null 2&gt;&amp;1</span>. Какое это задание, видно по теме письма ниже.</li></ol></div>';
        } elseif ($kind === 'spam') {
            echo '<div class="advice bad"><p><b>Похоже на рассылку спама.</b> В очереди сотни писем разным внешним адресатам. Обычно это означает взломанный сайт или украденный пароль почтового ящика. '
                . 'Посмотрите ниже, от кого письма, смените пароль этого ящика и проверьте сайт. Очередь можно очистить кнопкой «Удалить замороженные» после устранения причины.</p></div>';
        } else {
            echo '<div class="advice"><p>Несколько писем в очереди — обычное дело: сервер повторяет отправку, если почта получателя временно недоступна. Тревожный признак — сотни писем или быстрый рост.</p></div>';
        }
        echo '<div class="two">' . bar_table('Кому адресованы', $d['top_rcpt'] ?? [], 'Нет данных.') . bar_table('От кого', $d['top_from'] ?? [], 'Нет данных.') . '</div>';
        if (!empty($d['subjects'])) {
            echo '<h3 style="margin:22px 0 8px">Темы писем (пример)</h3><ul class="plain">';
            foreach ($d['subjects'] as $sj) {
                echo '<li class="mono">' . e($sj) . '</li>';
            }
            echo '</ul>';
        }
        echo '<p style="margin-top:18px">';
        if ($d['frozen'] > 0) {
            echo action_btn('primary', 'mail_clear_frozen', '', 'Удалить замороженные', 'Удалить замороженные письма', 'Письма, которые сервер не смог доставить (' . (int) $d['frozen'] . '), будут удалены из очереди без возможности восстановления. На почтовые ящики это не влияет.') . ' ';
        }
        if ($d['mta'] === 'exim') {
            echo !empty($d['autoclean'])
                ? action_btn('', 'mail_autoclean_off', '', 'Выключить автоочистку', 'Выключить автоочистку', 'Замороженные письма перестанут удаляться автоматически.') . ' <span class="badge ok">Автоочистка включена</span> '
                : action_btn('', 'mail_autoclean_on', '', 'Включить автоочистку', 'Включить автоочистку', 'Каждый день в 04:30 панель будет удалять письма, которые заморожены дольше двух дней. Задание появится в «Планировщике».') . ' ';
        }
        echo action_btn('', 'mail_flush', '', 'Повторить отправку', 'Повторить отправку', 'Сервер заново попробует доставить все письма из очереди.') . '</p>';
        echo '<details style="margin-top:18px"><summary class="muted" style="cursor:pointer">Показать первые письма очереди как есть</summary><pre class="code" style="margin-top:10px">' . e(implode("\n", $d['lines'])) . '</pre></details>';
    }
    echo '</section><section class="panel"><h2>Почтовые ящики</h2>';
    if ($d['mailboxes'] === null) {
        echo '<p class="muted">Список ящиков получить не удалось: Dovecot не установлен или не отдаёт список пользователей.</p>';
    } elseif (!$d['mailboxes']) {
        echo '<p class="muted">Ящиков нет.</p>';
    } else {
        echo '<div class="chips big">';
        foreach ($d['mailboxes'] as $m) {
            echo '<span>' . e($m) . '</span>';
        }
        echo '</div>';
    }
    echo '<p class="muted" style="margin-top:14px">Создание, удаление ящиков и смена паролей появятся в следующих версиях. Существующие ящики работают как раньше.</p></section>';
    layout('Почта', 'mail', (string) ob_get_clean(), 'Состояние почтового сервера, очередь писем и список ящиков. Записи SPF и DMARC проверяются на странице <a href="?p=dns">DNS</a>. <a href="?p=help#mail">Подробнее</a>');
}

/* ---------- Docker ---------- */

function page_docker(): void
{
    ob_start();
    $logs = (string) ($_GET['logs'] ?? '');
    if ($logs !== '') {
        [$rc, $out] = helper(['docker-logs', $logs]);
        echo '<p><a class="btn" href="?p=docker">← Контейнеры</a></p><section class="panel"><h2>Последние 200 строк журнала</h2><pre class="code">' . e($out !== '' ? $out : 'Журнал пуст.') . '</pre></section>';
        layout('Docker', 'docker', (string) ob_get_clean());
        return;
    }
    $res = helper_json(['docker-list']);
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
    } elseif (!$res['data']['installed']) {
        echo '<section class="panel"><p>Docker на этом сервере не установлен. Раздел покажет контейнеры, как только он появится.</p>' . (can('admin') ? '<p><a class="btn" href="?p=components">Установить в «Компонентах»</a></p>' : '') . '</section>';
    } elseif (!empty($res['data']['error'])) {
        echo '<p class="alert">Docker установлен, но не отвечает:</p><pre class="code">' . e($res['data']['error']) . '</pre>';
    } elseif (!$res['data']['containers']) {
        echo '<section class="panel"><p class="muted">Контейнеров нет.</p></section>';
    } else {
        echo '<section class="panel"><table><thead><tr><th>Контейнер</th><th>Состояние</th><th>Порты</th><th>Процессор</th><th>Память</th><th></th></tr></thead><tbody>';
        foreach ($res['data']['containers'] as $c) {
            $on = $c['state'] === 'running';
            echo '<tr><td><b>' . e($c['name']) . '</b><div class="muted mono">' . e($c['image']) . '</div></td><td><span class="badge ' . ($on ? 'ok">Работает' : 'none">Остановлен') . '</span><div class="muted">' . e($c['status']) . '</div></td>'
                . '<td class="mono">' . e($c['ports'] !== '' ? $c['ports'] : '—') . '</td><td>' . e($c['cpu'] !== '' ? $c['cpu'] : '—') . '</td><td>' . e($c['mem'] !== '' ? $c['mem'] : '—') . '</td><td class="right">'
                . ($on ? action_btn('', 'docker_restart', $c['id'], 'Перезапустить', 'Перезапустить ' . $c['name'], 'Контейнер ' . $c['name'] . ' будет перезапущен.') . ' '
                    . action_btn('', 'docker_stop', $c['id'], 'Остановить', 'Остановить ' . $c['name'], 'Контейнер ' . $c['name'] . ' будет остановлен. Приложение в нём перестанет отвечать.')
                    : action_btn('primary', 'docker_start', $c['id'], 'Запустить', 'Запустить ' . $c['name'], 'Контейнер ' . $c['name'] . ' будет запущен.'))
                . ' <a class="btn" href="?p=docker&amp;logs=' . e($c['id']) . '">Журнал</a></td></tr>';
        }
        echo '</tbody></table></section>';
    }
    layout('Docker', 'docker', (string) ob_get_clean(), 'Контейнеры на сервере: состояние, запуск, остановка, журнал.');
}

function page_analytics(): void
{
    $hours = ($_GET['r'] ?? '') === '7d' ? 168 : 24;
    $domain = (string) ($_GET['d'] ?? '');
    $rk = $hours === 168 ? '7d' : '24h';
    @set_time_limit(180);
    $res = helper_json_cached(['analytics', $domain !== '' ? $domain : '*', (string) $hours], 300);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Аналитика', 'analytics', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    $t = $d['totals'];
    echo '<div class="toolbar">' . ($domain !== '' ? '<a class="btn" href="?p=analytics&amp;r=' . $rk . '">← Все сайты</a><h2 class="grow">' . e($domain) . '</h2>' : '<span class="muted grow">Данные из журналов nginx, обновляются раз в 5 минут</span>')
        . '<div class="seg" role="group" aria-label="Период">';
    foreach (['24h' => '24 часа', '7d' => '7 дней'] as $k => $label) {
        echo '<a href="?p=analytics&amp;r=' . $k . ($domain !== '' ? '&amp;d=' . e(rawurlencode($domain)) : '') . '"' . ($k === $rk ? ' class="on" aria-current="true"' : '') . '>' . $label . '</a>';
    }
    echo '</div></div>';
    if ($d['bad_sample'] !== '') {
        echo '<p class="alert">Часть журналов записана в формате, который панель пока не понимает (' . (int) $d['bad_count'] . ' строк). Пришлите разработчику этот пример строки:</p><pre class="code">' . e($d['bad_sample']) . '</pre>';
    }
    $hits = max(1, (int) $t['hits']);
    $tile = function (string $label, string $value, string $note = '') {
        return '<div class="stat"><div class="stat-label">' . e($label) . '</div><div class="stat-big">' . e($value) . '</div><div class="muted">' . e($note) . '</div></div>';
    };
    echo '<div class="stats">'
        . $tile('Запросов', number_format((float) $t['hits'], 0, ',', ' '), 'в среднем ' . number_format($t['hits'] / $hours, 0, ',', ' ') . ' в час')
        . $tile('Посетителей', number_format((float) $t['visitors'], 0, ',', ' '), 'уникальных адресов')
        . $tile('Трафик', fmt_bytes((float) $t['bytes']), 'отдано посетителям')
        . $tile('Ошибки сервера', number_format((float) $t['e5'], 0, ',', ' '), 'ответы 5xx, ' . number_format(100 * $t['e5'] / $hits, 1, ',', '') . '% запросов')
        . $tile('Боты', number_format(100 * $t['bots'] / $hits, 0, ',', '') . '%', 'роботы и сканеры')
        . '</div>';
    echo '<div class="charts one">' . chart_card('Запросы по часам', $d['series'], [['col' => 1, 'label' => 'Запросы', 'color' => CHART_C1], ['col' => 2, 'label' => 'Ошибки 5xx', 'color' => CHART_C2]], 'int', $hours * 3600, $hours) . '</div>';

    if ($domain === '') {
        echo '<section class="panel"><h2>Сайты по посещаемости</h2><table class="bars"><thead><tr><th>Сайт</th><th class="num">Запросов</th><th></th><th class="num">Посетителей</th><th class="num">Трафик</th><th class="num">404 и др.</th><th class="num">5xx</th></tr></thead><tbody>';
        $max = max(1, max(array_column($d['sites'], 'hits') ?: [1]));
        foreach ($d['sites'] as $s) {
            echo '<tr><td><a href="?p=analytics&amp;r=' . $rk . '&amp;d=' . e(rawurlencode($s['domain'])) . '"><b>' . e($s['domain']) . '</b></a></td>';
            if (!$s['log']) {
                echo '<td colspan="6" class="muted">журнал посещений не найден или отключён</td></tr>';
                continue;
            }
            echo '<td class="num">' . number_format((float) $s['hits'], 0, ',', ' ') . '</td><td class="barcell"><div class="sizebar wide"><i style="width:' . ($s['hits'] ? max(2, (int) round($s['hits'] / $max * 100)) : 0) . '%"></i></div></td>'
                . '<td class="num">' . number_format((float) $s['visitors'], 0, ',', ' ') . '</td><td class="num">' . e(fmt_bytes((float) $s['bytes'])) . '</td><td class="num">' . number_format((float) $s['e4'], 0, ',', ' ') . '</td>'
                . '<td class="num">' . ($s['e5'] > 0 ? '<span class="badge ' . ($s['e5'] / max(1, $s['hits']) > 0.02 ? 'bad' : 'warn') . '">' . number_format((float) $s['e5'], 0, ',', ' ') . '</span>' : '0') . '</td></tr>';
        }
        echo '</tbody></table></section>';
    } elseif (!$d['log']) {
        echo '<section class="panel"><p>Для этого сайта журнал посещений не найден: в настройках nginx он отключён или записывается в необычное место.</p></section>';
    } else {
        $st = $d['status'];
        $names = ['2' => ['ok', 'Успешно (2xx)'], '3' => ['none', 'Перенаправления (3xx)'], '4' => ['warn', 'Ошибки запроса (4xx)'], '5' => ['bad', 'Ошибки сервера (5xx)']];
        echo '<section class="panel"><h2>Ответы сервера</h2><div class="dist" role="img" aria-label="Распределение ответов по кодам">';
        foreach ($names as $k => $n) {
            if (($st[$k] ?? 0) > 0) {
                echo '<i class="' . $n[0] . '" style="flex:' . (int) $st[$k] . '" title="' . $n[1] . ': ' . (int) $st[$k] . '"></i>';
            }
        }
        echo '</div><div class="legend">';
        foreach ($names as $k => $n) {
            echo '<span><i class="sw ' . $n[0] . '"></i>' . $n[1] . ': <b>' . number_format((float) ($st[$k] ?? 0), 0, ',', ' ') . '</b></span>';
        }
        echo '</div></section><div class="two">';
        echo bar_table('Популярные страницы', $d['top_urls'], 'Запросов за период не было.');
        echo bar_table('Откуда приходят', $d['top_refs'], 'Переходов с других сайтов не было.');
        echo bar_table('Самые активные адреса', $d['top_ips'], 'Запросов за период не было.');
        echo bar_table('Не найдено (404)', $d['top_404'], 'Запросов несуществующих страниц не было.');
        echo '</div>';
        if ($d['top_5xx']) {
            echo '<div style="margin-top:24px">' . bar_table('Страницы с ошибками сервера (5xx)', $d['top_5xx'], '') . '</div>';
        }
    }
    layout('Аналитика', 'analytics', (string) ob_get_clean(), 'Посещаемость сайтов по журналам nginx: без счётчиков и сторонних сервисов. <a href="?p=help#analytics">Как читать эти цифры</a>');
}

function page_checks(): void
{
    $ownMsg = null;
    $op = form_post();
    if ($op === '!csrf') {
        $ownMsg = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'own_save' && can('admin')) {
        $in = [];
        foreach (['id', 'name', 'kind', 'url', 'method', 'body', 'codes', 'text', 'header', 'host', 'port', 'timeout'] as $k) {
            $in[$k] = (string) ($_POST[$k] ?? '');
        }
        foreach (['header_drop', 'insecure', 'notify', 'on'] as $k) {
            $in[$k] = !empty($_POST[$k]);
        }
        $in['after'] = array_values(array_map('strval', (array) ($_POST['after'] ?? [])));
        $ownMsg = helper(['own-save'], (string) json_encode($in));
        audit('Своя проверка: ' . ($in['id'] !== '' ? 'изменение' : 'добавление'), $in['name'], $ownMsg[0] === 0);
        if ($ownMsg[0] === 0) { // после сохранения открываем страницу заново, чтобы обновление не повторяло отправку
            $_SESSION['flash'] = $ownMsg;
            header('Location: ?p=checks#own');
            exit;
        }
    }
    if (!$ownMsg && isset($_SESSION['flash'])) {
        $ownMsg = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    $res = helper_json(['sitecheck']);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Доступность', 'checks', (string) ob_get_clean());
        return;
    }
    $list = $res['data'];
    $cnt = ['ok' => 0, 'warn' => 0, 'bad' => 0];
    foreach ($list as $x) {
        $cnt[$x['state']]++;
    }
    echo '<div class="toolbar"><span class="grow">' . ($list ? 'Работают: <b>' . $cnt['ok'] . '</b>, с замечаниями: <b>' . $cnt['warn'] . '</b>, не работают: <b>' . $cnt['bad'] . '</b>' : '') . '</span>'
        . (can('manager') ? action_btn('', 'sitecheck_run', '', 'Проверить сейчас', 'Проверить сайты', 'Панель запросит главную страницу каждого сайта и выполнит свои проверки. Занимает до минуты.') : '') . '</div>';
    if (!$list) {
        echo '<section class="panel"><p class="muted">Первая проверка пройдёт в течение 5 минут после установки. Можно не ждать и нажать «Проверить сейчас».</p></section>';
    } else {
        echo '<section class="panel"><table class="bars"><thead><tr><th>Сайт</th><th>Состояние</th><th class="num">Ответ</th><th>За последние часы</th><th class="num">В среднем</th><th class="num">Работал за сутки</th></tr></thead><tbody>';
        foreach ($list as $x) {
            echo '<tr><td><a href="?p=analytics&amp;d=' . e(rawurlencode($x['domain'])) . '"><b>' . e($x['domain']) . '</b></a></td><td><span class="badge ' . $x['state'] . '">' . e($x['text']) . '</span></td>'
                . '<td class="num">' . ($x['code'] ? number_format((float) $x['ms'], 0, ',', ' ') . ' мс' : '—') . '</td><td>' . spark($x['spark']) . '</td><td class="num">' . number_format((float) $x['avg'], 0, ',', ' ') . ' мс</td>'
                . '<td class="num">' . ($x['uptime'] >= 99.95 ? '100' : number_format((float) $x['uptime'], 1, ',', '')) . '%</td></tr>';
        }
        echo '</tbody></table></section>';
    }
    echo own_checks_block($ownMsg, $op === 'own_save' && $ownMsg && $ownMsg[0] !== 0);
    echo '<p class="muted">Проверка идёт каждые 5 минут прямо с сервера: она показывает, что nginx, PHP и база отвечают, и замечает просроченный сертификат. Обрыв связи между интернетом и сервером она не увидит. '
        . 'Красные отметки на графике — неудачные проверки. Оповещение о падении сайта включается в «Оповещениях».</p>';
    layout('Доступность', 'checks', (string) ob_get_clean(), 'Отвечают ли сайты и как быстро.');
}

/** «Свои проверки» на странице «Доступность»: цепочки служб с ожидаемым ответом. $keep — форма не прошла, показываем введённое. */
function own_checks_block(?array $msg, bool $keep): string
{
    $res = helper_json(['own-list']);
    $h = '<section class="panel" id="own"><h2>Свои проверки</h2>';
    if ($msg) {
        $h .= '<p class="' . ($msg[0] === 0 ? 'ok-msg' : 'alert') . '">' . nl2br(e(trim($msg[1]))) . '</p>';
    }
    if (isset($res['error'])) {
        return $h . '<p class="alert">' . nl2br(e($res['error'])) . '</p></section>';
    }
    $list = $res['data']['checks'];
    $admin = can('admin');
    $badge = ['ok' => ['ok', 'Проходит'], 'warn' => ['warn', 'Замечание'], 'bad' => ['bad', 'Не проходит'], 'wait' => ['none', 'Ждёт'], 'off' => ['none', 'Выключена'], 'new' => ['none', 'Новая']];
    $cnt = ['ok' => 0, 'warn' => 0, 'bad' => 0, 'wait' => 0, 'off' => 0, 'new' => 0];
    foreach ($list as $x) {
        $cnt[$x['state']]++;
    }
    $h .= '<p class="muted own-lead">Для служб без сайта и для случаев, когда «сайт открывается» ещё не значит «работает»: n8n, Qdrant, Neo4j, своя модель, база, очередь. '
        . 'Задайте адрес и ожидаемый ответ, а зависимости свяжут проверки в цепочку: если не отвечает база, всё, что стоит на ней, показывает «ждёт», и оповещение приходит одно, о первопричине. '
        . '<a href="?p=help#own-checks">Подробнее в справке</a>.</p>';
    if ($list) {
        $h .= '<p>Проходят: <b>' . ($cnt['ok'] + $cnt['warn']) . '</b>, не проходят: <b>' . $cnt['bad'] . '</b>, ждут: <b>' . $cnt['wait'] . '</b>'
            . ($cnt['off'] ? ', выключены: <b>' . $cnt['off'] . '</b>' : '') . '</p><ul class="own-list">';
        foreach ($list as $x) {
            [$cls, $word] = $badge[$x['state']];
            $nums = $x['time'] ? ($x['state'] === 'bad' || $x['state'] === 'wait' ? '' : number_format((float) $x['ms'], 0, ',', ' ') . ' мс') : '';
            $up = $x['uptime'] === null ? '' : ($x['uptime'] >= 99.95 ? '100' : number_format((float) $x['uptime'], 1, ',', '')) . '% за сутки';
            $h .= '<li class="rm-item own-item own-d' . (int) $x['depth'] . '"><div class="rm-who"><b>' . e($x['name']) . '</b><span class="mono own-target">' . e($x['target']) . '</span>'
                . ($x['after_names'] ? '<span class="muted">после: ' . e(implode(', ', $x['after_names'])) . '</span>' : '') . '</div>'
                . '<div class="own-state"><span class="badge ' . $cls . '">' . $word . '</span>' . (in_array($x['state'], ['off', 'new'], true) ? '' : '<span>' . e($x['state'] === 'wait' ? str_replace('Ждёт: ', 'пока не проходит ', $x['state_text']) : $x['state_text']) . '</span>') . '</div>'
                . '<div class="own-nums">' . spark($x['spark']) . '<span>' . e(implode(' · ', array_filter([$nums, $up]))) . '</span></div>';
            if ($admin) {
                $h .= '<div class="rm-acts"><a class="btn" href="?p=checks&amp;edit=' . e($x['id']) . '#own-form">Изменить</a>'
                    . action_btn('danger', 'own_delete', $x['id'], 'Удалить', 'Удалить проверку', 'Проверка «' . $x['name'] . '» и её история будут удалены. У проверок, которые от неё зависели, эта зависимость снимется.') . '</div>';
            }
            $h .= '</li>';
        }
        $h .= '</ul>';
    } else {
        $h .= '<p class="muted">Своих проверок пока нет.' . ($admin ? '' : ' Добавить их может администратор.') . '</p>';
    }
    if (!$admin) {
        return $h . '</section>';
    }
    // Форма: новая проверка, изменение существующей или возврат введённого после ошибки
    $edit = null;
    foreach ($list as $x) {
        if ($x['id'] === (string) ($_GET['edit'] ?? '')) {
            $edit = $x;
        }
    }
    $f = ['id' => '', 'name' => '', 'kind' => 'http', 'url' => '', 'method' => 'GET', 'body' => '', 'codes' => '', 'text' => '', 'host' => '', 'port' => '', 'timeout' => 10,
        'insecure' => false, 'notify' => true, 'on' => true, 'after' => [], 'header_name' => ''];
    if ($keep) {
        foreach ($f as $k => $v) {
            $f[$k] = is_bool($v) ? !empty($_POST[$k]) : (is_array($v) ? array_map('strval', (array) ($_POST[$k] ?? [])) : (string) ($_POST[$k] ?? ''));
        }
        foreach ($list as $x) {
            $f['header_name'] = $x['id'] === $f['id'] ? $x['header_name'] : $f['header_name'];
        }
    } elseif ($edit) {
        $f = array_intersect_key($edit, $f) + $f;
        $f['port'] = $edit['kind'] === 'tcp' ? (string) $edit['port'] : '';
    }
    $isEdit = $f['id'] !== '';
    $open = $isEdit || $keep || !$list;
    $v = function (string $k) use ($f): string {
        return e((string) $f[$k]);
    };
    $chk = function (string $k) use ($f): string {
        return $f[$k] ? ' checked' : '';
    };
    $h .= '<details class="own-form" id="own-form"' . ($open ? ' open' : '') . '><summary>' . ($isEdit ? 'Изменить проверку «' . e($f['name']) . '»' : 'Добавить проверку') . '</summary>'
        . '<form class="form wide" method="post" action="?p=checks' . ($isEdit ? '&amp;edit=' . e($f['id']) : '') . '#own-form">' . csrf_field() . '<input type="hidden" name="op" value="own_save"><input type="hidden" name="id" value="' . $v('id') . '">'
        . '<div class="inline"><label>Название<input name="name" required maxlength="60" placeholder="Например: Qdrant" value="' . $v('name') . '"></label>'
        . '<label>Что проверять<select name="kind" id="own-kind"><option value="http"' . ($f['kind'] === 'http' ? ' selected' : '') . '>Адрес HTTP: код и текст ответа</option>'
        . '<option value="tcp"' . ($f['kind'] === 'tcp' ? ' selected' : '') . '>Порт: открыт или нет</option></select></label>'
        . ($isEdit ? '' : '<label>Готовые варианты<select id="own-preset"><option value="">выбрать…</option></select></label>') . '</div>'
        . '<div data-own="http"><div class="inline"><label class="own-url">Адрес<input name="url" class="mono" maxlength="300" placeholder="http://127.0.0.1:6333/readyz" value="' . $v('url') . '"></label>'
        . '<label class="own-method">Метод<select name="method" id="own-method"><option' . ($f['method'] === 'GET' ? ' selected' : '') . '>GET</option><option' . ($f['method'] === 'POST' ? ' selected' : '') . '>POST</option></select></label></div>'
        . '<label data-own-post>Тело запроса, JSON<textarea name="body" class="mono" rows="3" maxlength="4000" placeholder=\'{"model":"имя модели","messages":[{"role":"user","content":"ping"}]}\'>' . $v('body') . '</textarea></label>'
        . '<div class="inline"><label>Ожидаемый код ответа<input name="codes" class="mono" placeholder="200-299" value="' . $v('codes') . '"></label>'
        . '<label>Текст, который должен быть в ответе<input name="text" maxlength="200" placeholder="необязательно" value="' . $v('text') . '"></label></div>'
        . '<label>Заголовок с ключом<input name="header" class="mono" autocomplete="off" placeholder="' . ($f['header_name'] !== '' ? 'сохранён «' . e($f['header_name']) . '»: оставьте пустым, чтобы не менять' : 'необязательно, например api-key: ваш-ключ') . '"></label>'
        . ($f['header_name'] !== '' ? '<label class="check"><input type="checkbox" name="header_drop" value="1"> Убрать сохранённый заголовок</label>' : '')
        . '<label class="check"><input type="checkbox" name="insecure" value="1"' . $chk('insecure') . '> Не проверять сертификат: для https со своим, самоподписанным сертификатом</label></div>'
        . '<div data-own="tcp" class="inline"><label>Узел<input name="host" class="mono" placeholder="127.0.0.1" value="' . $v('host') . '"></label>'
        . '<label>Порт<input name="port" class="mono" inputmode="numeric" placeholder="5432" value="' . $v('port') . '"></label></div>'
        . '<div class="inline"><label class="own-short">Ждать ответа, секунд<input name="timeout" inputmode="numeric" value="' . $v('timeout') . '"></label></div>';
    $others = array_filter($list, function ($x) use ($f) {
        return $x['id'] !== $f['id'];
    });
    if ($others) {
        $h .= '<fieldset class="own-after"><legend>Зависит от</legend>';
        foreach ($others as $x) {
            $h .= '<label class="check"><input type="checkbox" name="after[]" value="' . e($x['id']) . '"' . (in_array($x['id'], $f['after'], true) ? ' checked' : '') . '> ' . e($x['name']) . '</label>';
        }
        $h .= '<small class="muted">Пока хотя бы одна из отмеченных не проходит, эта проверка показывает «ждёт» и своих оповещений не шлёт.</small></fieldset>';
    }
    $h .= '<label class="check"><input type="checkbox" name="notify" value="1"' . $chk('notify') . '> Сообщать в Telegram, если не проходит два раза подряд, и когда восстановится</label>'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . $chk('on') . '> Проверка включена</label>'
        . '<div class="form-foot"><span class="muted">Проверки идут каждые 5 минут. Ответ службы никуда не сохраняется: панель запоминает только код, время и нашёлся ли текст.</span><span class="rm-acts">'
        . ($isEdit ? '<a class="btn" href="?p=checks#own">Отмена</a>' : '') . '<button class="btn primary" type="submit">' . ($isEdit ? 'Сохранить' : 'Добавить проверку') . '</button></span></div></form></details>'
        . '<script src="' . asset('checks.js') . '" defer></script>';
    return $h . '</section>';
}

/* ---------- Оповещения ---------- */

function page_alerts(): void
{
    if (!feature_allowed('alerts')) { // оповещения входят в лицензию; проверки доступности сайтов продолжают работать
        $res = license_post(form_post());
        if ($res && feature_allowed('alerts')) {
            header('Location: ?p=alerts');
            exit;
        }
        layout('Оповещения', 'alerts', ($res ? '<p class="' . ($res[0] === 0 ? 'ok-msg' : 'alert') . '">' . e($res[1]) . '</p>' : '')
            . '<section class="panel"><h2>Оповещения в Telegram входят в лицензию</h2><p>Панель сообщает в Telegram об истекающих сертификатах, нехватке места и памяти, перегрузке, упавших службах и сайтах. '
            . 'Лицензия бесплатна для своих сайтов и выдаётся сразу, одной кнопкой.</p></section>' . license_block('?p=alerts'));
        return;
    }
    $labels = [
        'cert' => ['Истекает сертификат', 'три сообщения: за 3 дня, за 1 день и когда сертификат истёк', ''],
        'disk' => ['Заканчивается место на диске', 'порог заполнения', '%'],
        'mem' => ['Заканчивается оперативная память', 'порог заполнения, два замера подряд', '%'],
        'load' => ['Сервер перегружен', 'нагрузка выше числа ядер во столько раз', '×'],
        'site' => ['Сайт не работает', 'две неудачные проверки подряд; сообщение и о восстановлении', ''],
        'service' => ['Упала служба', 'служба работала и остановилась: nginx, Apache, PHP, база данных, почта', ''],
        'queue' => ['Растёт почтовая очередь', 'писем в очереди', 'шт.'],
        'errors' => ['Сайты отдают ошибки', 'ответов 5xx за 5 минут', 'шт.'],
        'traffic' => ['Аномальная активность', 'запросов больше обычного во столько раз', '×'],
        'login' => ['Подбор пароля к панели', 'пять неверных попыток входа подряд', ''],
        'update' => ['Вышла новая версия панели', 'проверка раз в сутки', ''],
        'digest' => ['Ежедневная сводка', 'раз в день: что случилось за сутки и что скоро потребует внимания; число — час отправки по часам сервера', 'ч'],
    ];
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'api' && can('admin')) {
        $result = helper(['alerts-api'], (string) json_encode(['api' => trim((string) ($_POST['api'] ?? ''))]));
    } elseif (($op === 'recover_on' || $op === 'recover_off') && !empty(current_user()['owner'])) { // чат как второй ключ от панели: решает только владелец
        $result = helper(['alerts-recover'], (string) json_encode(['on' => $op === 'recover_on', 'login' => (string) current_user()['login'], 'password' => (string) ($_POST['password'] ?? '')]));
        audit('Восстановление пароля через Telegram', $op === 'recover_on' ? 'включено' : 'выключено', $result[0] === 0);
    } elseif ($op === 'connect') {
        $result = helper(['alerts-connect'], (string) json_encode(['token' => trim((string) ($_POST['token'] ?? ''))]));
    } elseif ($op === 'save') {
        $rules = [];
        foreach ($labels as $k => $l) {
            $rules[$k] = ['on' => !empty($_POST['on'][$k]), 'value' => (int) ($_POST['value'][$k] ?? 0)];
        }
        $result = helper(['alerts-save'], (string) json_encode(['enabled' => !empty($_POST['enabled']), 'rules' => $rules,
            'mailboxes' => array_values(array_map('strval', (array) ($_POST['mailboxes'] ?? [])))]));
    }
    if ($result) { // после действия открываем страницу заново, чтобы обновление страницы не повторяло отправку формы
        $_SESSION['flash'] = $result;
        header('Location: ?p=alerts');
        exit;
    }
    if (isset($_SESSION['flash'])) {
        $result = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    $res = helper_json(['alerts-get']);
    ob_start();
    echo form_result($result);
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Оповещения', 'alerts', (string) ob_get_clean());
        return;
    }
    $c = $res['data'];
    $ready = $c['has_token'] && $c['chat_id'] !== '';
    echo howto_block('telegram', !$ready);
    $bot = $c['bot'] !== '' ? '@' . $c['bot'] : 'своего бота';
    $connect = function (string $label, bool $withToken) {
        return '<form class="form" method="post" action="?p=alerts" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="connect">'
            . ($withToken ? '<label>Токен бота<input name="token" type="text" class="masked" required autocomplete="off" spellcheck="false" data-lpignore="true" placeholder="123456789:AAH…" style="max-width:520px"></label>' : '')
            . '<div><button class="btn primary" type="submit">' . $label . '</button></div></form>';
    };
    echo '<section class="panel tg">';
    if ($ready) {
        echo '<div class="tg-head"><span class="badge ' . ($c['enabled'] ? 'ok' : 'none') . '">' . ($c['enabled'] ? 'Подключено' : 'Подключено, оповещения выключены') . '</span><span>' . ($c['bot'] !== '' ? 'Бот <b>' . e($bot) . '</b> пишет в чат <b>' : 'Сообщения приходят в чат <b>')
            . e($c['chat_name'] !== '' ? $c['chat_name'] : $c['chat_id']) . '</b></span></div><p>'
            . action_btn('', 'alerts_test', '', 'Проверочное сообщение', 'Отправить проверочное сообщение', 'В ваш Telegram придёт короткое сообщение от панели.') . ' '
            . action_btn('', 'alerts_digest', '', 'Прислать сводку сейчас', 'Прислать сводку сейчас', 'В ваш Telegram придёт сводка за последние сутки: происшествия, сайты, проверки, сертификаты и диск. На ежедневную сводку это не влияет.') . ' '
            . action_btn('', 'alerts_run', '', 'Проверить сервер сейчас', 'Проверить сейчас', 'Панель выполнит все включённые проверки и отправит оповещения о новых проблемах.') . '</p>'
            . '<details><summary class="muted">Сменить бота или отключить Telegram</summary><div class="tg-more">' . $connect('Подключить другого бота', true) . '<p>'
            . action_btn('danger', 'alerts_disconnect', '', 'Отключить Telegram', 'Отключить Telegram', 'Панель забудет токен и чат. Правила оповещений сохранятся.') . '</p></div></details>';
    } elseif ($c['has_token']) {
        echo '<h2>Остался один шаг</h2><ol class="steps"><li>Откройте ' . ($c['bot'] !== '' ? '<a href="https://t.me/' . e($c['bot']) . '" target="_blank" rel="noopener"><b>' . e($bot) . '</b></a>' : 'своего бота') . ' в Telegram и нажмите <b>«Запустить»</b> (или напишите ему любое слово).</li>'
            . '<li>Вернитесь сюда и нажмите кнопку ниже. В Telegram придёт проверочное сообщение.</li></ol>' . $connect('Готово, я нажал «Запустить»', false)
            . '<details><summary class="muted">Вставить другой токен</summary><div class="tg-more">' . $connect('Подключить', true) . '</div></details>';
    } else {
        echo '<h2>Подключить Telegram</h2><ol class="steps"><li>В Telegram откройте <a href="https://t.me/BotFather" target="_blank" rel="noopener"><b>@BotFather</b></a>, отправьте <span class="mono">/newbot</span> и придумайте боту имя. В ответ придёт токен.</li>'
            . '<li>Откройте созданного бота и нажмите <b>«Запустить»</b>.</li><li>Вставьте токен сюда и нажмите «Подключить».</li></ol>' . $connect('Подключить', true);
    }
    if (can('admin')) {
        $api = (string) ($c['api'] ?? '');
        echo '<details class="tg-api"' . ($api !== '' ? ' open' : '') . '><summary class="muted">Telegram недоступен с сервера' . ($api !== '' ? ' · используется посредник' : '') . '</summary>'
            . '<form method="post" action="?p=alerts" class="form" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="api">'
            . '<p class="muted">У части хостингов адрес api.telegram.org закрыт. Тогда укажите адрес сервера-посредника, который передаёт запросы в Telegram: свой обратный прокси или готовый сервис. '
            . 'Панель будет обращаться к нему теми же запросами: <span class="mono">адрес/bot&lt;токен&gt;/sendMessage</span>. Посредник видит токен бота и тексты оповещений, поэтому используйте только тот, которому доверяете.</p>'
            . '<label>Адрес API Telegram<input name="api" type="text" value="' . e($api) . '" placeholder="https://api.telegram.org" spellcheck="false" style="max-width:420px"></label>'
            . '<div class="row"><button class="btn" type="submit">Сохранить адрес</button><span class="muted">Пустое поле — обращаться к Telegram напрямую.</span></div></form></details>';
    }
    echo '</section>';

    if (!empty(current_user()['owner'])) {
        $on = !empty($c['recover']);
        $block = (string) ($c['recover_block'] ?? '');
        echo '<section class="panel" id="recover"><h2>Восстановление пароля <span class="badge ' . ($on ? 'ok">Включено' : 'none">Выключено') . '</span></h2>'
            . '<p>Если вы забудете пароль от панели, на странице входа можно будет нажать «Забыли пароль?» и получить одноразовый код в этот чат Telegram. '
            . 'Без этого пароль меняется только на сервере, командой <span class="mono">sudo dewiar-panel password</span>.</p>';
        if ($on) {
            echo '<p class="muted">Берегите доступ к чату и к самому Telegram: тот, кто читает чат, сможет сменить пароль панели. Код действует 10 минут и один раз, не больше трёх кодов в час. Двухфакторный вход код не обходит.</p>'
                . '<form method="post" action="?p=alerts#recover">' . csrf_field() . '<input type="hidden" name="op" value="recover_off"><button class="btn" type="submit">Выключить</button></form>';
        } elseif ($block !== '') {
            echo '<p class="alert">' . e($block) . '</p>';
        } else {
            echo '<p class="muted"><b>Чат станет вторым ключом от панели:</b> тот, кто его читает, сможет сменить пароль и войти. Включайте, только если Telegram на вашем телефоне защищён, а чат с ботом личный. '
                . 'Код действует 10 минут и один раз, не больше трёх кодов в час. Если включён двухфакторный вход, код из приложения понадобится и здесь.</p>'
                . '<form class="form" method="post" action="?p=alerts#recover" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="recover_on">'
                . '<div class="inline"><label>Ваш пароль от панели <span class="muted">подтверждает, что включаете именно вы</span><input name="password" type="password" autocomplete="current-password" required style="max-width:320px"></label></div>'
                . '<div class="row"><button class="btn primary" type="submit">Включить восстановление через Telegram</button></div></form>';
        }
        echo '</section>';
    }

    echo '<form class="panel form wide" method="post" action="?p=alerts" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="save"><h2>О чём сообщать</h2>';
    echo '<label class="check"><input type="checkbox" name="enabled" value="1"' . ($c['enabled'] || !$ready ? ' checked' : '') . ($ready ? '' : ' disabled') . '> <b>Оповещения включены</b>'
        . ($ready ? '' : ' <span class="muted">включатся сами, когда подключите Telegram</span>') . '</label>' . ($ready ? '' : '<input type="hidden" name="enabled" value="1">');
    echo '<table class="rules"><thead><tr><th>Событие</th><th>Порог</th></tr></thead><tbody>';
    foreach ($labels as $k => $l) {
        $r = $c['rules'][$k];
        echo '<tr><td><label class="check"><input type="checkbox" name="on[' . $k . ']" value="1"' . ($r['on'] ? ' checked' : '') . '> <span><b>' . e($l[0]) . '</b><small class="muted">' . e($l[1]) . '</small></span></label></td><td>';
        if (isset($r['value'])) {
            echo '<input type="number" name="value[' . $k . ']" value="' . (int) $r['value'] . '" aria-label="' . e($l[0] . ': ' . $l[1]) . '" style="width:100px"> <span class="muted">' . e($l[2]) . '</span>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    if ($c['all_mailboxes']) {
        echo '<fieldset><legend>Сообщать о новых письмах в ящиках</legend>';
        foreach ($c['all_mailboxes'] as $mb) {
            echo '<label class="check"><input type="checkbox" name="mailboxes[]" value="' . e($mb) . '"' . (in_array($mb, $c['mailboxes'], true) ? ' checked' : '') . '> ' . e($mb) . '</label>';
        }
        echo '<span class="muted">В Telegram приходит отправитель и тема письма, без текста. Проверка раз в 5 минут. Отмечайте только ящики, владельцы которых об этом знают.</span></fieldset>';
    }
    echo '<div class="form-foot"><span class="muted">Проверки выполняются каждые 5 минут.'
        . ($c['last'] ? ' Последняя: ' . date('d.m.Y H:i', (int) $c['last']) . '.' : '') . '</span><button class="btn primary" type="submit">Сохранить</button></div></form>';

    if ($c['last_error'] !== '') {
        echo '<p class="alert">Последнее оповещение не доставлено: ' . e($c['last_error']) . '</p>';
    }
    if ($c['active']) {
        echo '<section class="panel"><h2>Сейчас требует внимания</h2><ul class="list">';
        foreach ($c['active'] as $a) {
            echo '<li><span>' . e($a) . '</span><span class="badge warn">Сообщено</span></li>';
        }
        echo '</ul></section>';
    }
    layout('Оповещения', 'alerts', (string) ob_get_clean(), 'Сообщения в Telegram о проблемах на сервере: истекающие сертификаты, перегрузка, нехватка места, упавшие службы. <a href="?p=help#alerts">Подробнее</a>');
}
