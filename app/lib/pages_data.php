<?php
declare(strict_types=1);

/**
 * Страницы: базы данных и резервные копии.
 */

/* ---------- Базы данных ---------- */

/** Блок «Таблицы и данные»: включение Adminer и вход в него. */
function dbtool_block(): void
{
    $dt = helper_json(['dbtool-state'])['data'] ?? ['on' => false];
    echo '<section class="panel" id="dbtool"><h2>Таблицы и данные</h2>';
    if (!empty($dt['on'])) {
        echo '<p>Просмотр и правка таблиц, запросы SQL, импорт и экспорт. Откроется в новой вкладке; имя и пароль пользователя базы вводятся там.</p>'
            . (empty($dt['alive']) ? '<p class="alert">Служба не отвечает. Нажмите «Обновить Adminer»: она будет установлена заново.</p>' : '')
            . (!empty($dt['newer']) ? '<p class="alert">Вышел Adminer ' . e((string) $dt['latest']) . ', у вас ' . e((string) $dt['version']) . '. Обновите: в новых версиях закрывают уязвимости.</p>' : '')
            . '<div class="fb-actions"><a class="btn primary" href="/dbtool.php" target="_blank" rel="noopener">Открыть базы данных ↗</a>';
        if (can('admin')) {
            echo action_btn('', 'dbtool_setup', '', 'Обновить Adminer', 'Обновление Adminer', 'Панель скачает последнюю версию Adminer с GitHub и перезапустит его службу. Базы данных не затрагиваются.')
                . action_btn('', 'dbtool_off', '', 'Выключить', 'Выключить работу с таблицами', 'Служба Adminer будет остановлена, программа удалена с сервера. Базы данных не затрагиваются.');
        }
        echo '<span class="muted">Adminer ' . e((string) ($dt['version'] ?? '')) . '</span></div>';
    } else {
        echo '<p>Просмотр и правка таблиц, запросы SQL, импорт и экспорт через Adminer — аналог phpMyAdmin в одном файле.</p>'
            . '<p class="muted">Adminer работает отдельной службой от пользователя без прав и открывается только после входа в панель: снаружи его адреса не существует.</p>'
            . (can('admin') ? '<p>' . action_btn('primary', 'dbtool_setup', '', 'Включить работу с таблицами', 'Работа с таблицами (Adminer)',
                'Панель скачает последнюю версию Adminer с GitHub (сборка только для MySQL и MariaDB, около 400 КБ) и запустит его отдельной службой без прав. Если у PHP нет модуля MySQL, он будет установлен. Занимает до минуты.') . '</p>'
                : '<p class="muted">Включить может администратор панели.</p>');
    }
    echo '</section>';
}

function page_databases(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'create') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $result = helper(['db-create'], (string) json_encode(['name' => $name, 'user' => trim((string) ($_POST['user'] ?? '')) ?: $name, 'pass' => (string) ($_POST['pass'] ?? '')]));
    }
    $dbs = helper_json(['databases']);
    $dumps = helper_json(['dumps']);
    ob_start();
    echo form_result($result);
    echo stack_block();
    dbtool_block();
    echo '<section class="panel"><h2>Базы данных</h2>';
    if (isset($dbs['error'])) {
        echo '<p class="alert">' . nl2br(e($dbs['error'])) . '</p>';
    } elseif (!$dbs['data']) {
        echo '<p class="muted">Пользовательских баз данных нет.</p>';
    } else {
        $max = max(1.0, max(array_column($dbs['data'], 'size')));
        echo '<table><thead><tr><th>База</th><th>Таблиц</th><th>Размер</th><th></th></tr></thead><tbody>';
        foreach ($dbs['data'] as $db) {
            echo '<tr><td><b>' . e($db['name']) . '</b></td><td>' . (int) $db['tables'] . '</td><td><div class="sizebar"><i style="width:' . max(2, (int) round($db['size'] / $max * 100)) . '%"></i></div>' . e(fmt_bytes((float) $db['size'])) . '</td>'
                . '<td class="right">' . action_btn('primary', 'db_dump', $db['name'], 'Сделать дамп', 'Дамп базы ' . $db['name'],
                    'Будет создана сжатая копия базы ' . $db['name'] . '. Сайт при этом продолжает работать. Для больших баз это может занять несколько минут.') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    if (can('manager')) {
        echo '<details class="panel" id="create"><summary><b>Создать базу данных</b> <span class="muted">с отдельным пользователем</span></summary>'
            . '<form method="post" action="?p=databases" class="form" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="create">'
            . '<label>Имя базы<input name="name" required pattern="[a-z][a-z0-9_]{0,47}" placeholder="shop"><span class="muted">Латинские буквы в нижнем регистре, цифры и подчёркивание.</span></label>'
            . '<label>Пользователь базы<input name="user" pattern="[a-z][a-z0-9_]{0,31}" placeholder="как имя базы"></label>'
            . '<label>Пароль<input name="pass" type="text" class="masked" autocomplete="off" placeholder="оставьте пустым — панель создаст надёжный"></label>'
            . '<div class="form-foot"><span class="muted">Пароль будет показан один раз после создания.</span><button class="btn primary" type="submit">Создать базу</button></div></form></details>';
    }
    echo '<section class="panel"><h2>Сохранённые дампы</h2>';
    if (isset($dumps['error'])) {
        echo '<p class="alert">' . nl2br(e($dumps['error'])) . '</p>';
    } elseif (!$dumps['data']) {
        echo '<p class="muted">Дампов пока нет.</p>';
    } else {
        echo '<table><thead><tr><th>Файл</th><th>Создан</th><th>Размер</th><th></th></tr></thead><tbody>';
        foreach ($dumps['data'] as $d) {
            echo '<tr><td class="mono">' . e($d['file']) . '</td><td>' . date('d.m.Y H:i', (int) $d['time']) . '</td><td>' . e(fmt_bytes((float) $d['size'])) . '</td>'
                . '<td class="right"><a class="btn" href="?p=download&amp;f=' . e(rawurlencode($d['file'])) . '">Скачать</a> '
                . action_btn('', 'db_restore', 'dump:' . $d['file'], 'Восстановить', 'Восстановить базу из дампа',
                    'Содержимое базы будет заменено данными из файла ' . $d['file'] . '. Текущее состояние перед этим сохранится отдельным дампом.') . ' '
                . action_btn('', 'dump_delete', $d['file'], 'Удалить', 'Удалить дамп', 'Файл ' . $d['file'] . ' будет удалён с сервера. Восстановить его будет нельзя.') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section>';
    layout('Базы данных', 'databases', (string) ob_get_clean(), 'Дамп — это полная копия базы в одном сжатом файле. Сделайте его перед обновлением сайта или переносом. <a href="?p=help#db">Как восстановить базу из дампа</a>');
}

function download_dump(string $file): void
{
    $dumps = helper_json(['dumps']);
    foreach ($dumps['data'] ?? [] as $d) {
        if ($d['file'] === $file) {
            session_write_close();
            @set_time_limit(0);
            header('Content-Type: application/gzip');
            header('Content-Length: ' . (int) $d['size']);
            header('Content-Disposition: attachment; filename="' . $d['file'] . '"');
            helper_stream(['dump-read', $file]);
            return;
        }
    }
    http_response_code(404);
    layout('Файл не найден', 'databases', '<p class="alert">Такого дампа на сервере нет.</p><p><a class="btn" href="?p=databases">К базам данных</a></p>');
}

/* ---------- Резервные копии ---------- */

function page_backups(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'remote') {
        @set_time_limit(120);
        $result = helper(['backup-remote-save'], (string) json_encode(['on' => !empty($_POST['on']), 'url' => trim((string) ($_POST['url'] ?? '')), 'user' => trim((string) ($_POST['user'] ?? '')), 'pass' => (string) ($_POST['pass'] ?? '')]));
    } elseif ($op === 'config') {
        $result = helper(['backup-config'], (string) json_encode(['enabled' => !empty($_POST['enabled']), 'hour' => (int) ($_POST['hour'] ?? 3),
            'keep_days' => (int) ($_POST['keep_days'] ?? 7), 'files' => !empty($_POST['files']), 'db' => !empty($_POST['db'])]));
    }
    $res = helper_json(['backups']);
    ob_start();
    echo form_result($result);
    echo howto_block('backup', empty($res['data']['sets']));
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Резервные копии', 'backups', (string) ob_get_clean());
        return;
    }
    $c = $res['data']['cfg'];
    echo '<form class="panel form" method="post" action="?p=backups">' . csrf_field() . '<input type="hidden" name="op" value="config"><h2>Расписание</h2>';
    echo '<label class="check"><input type="checkbox" name="enabled" value="1"' . ($c['enabled'] ? ' checked' : '') . '> Создавать копию каждый день</label>';
    echo '<div class="inline"><label>Час запуска <select name="hour">';
    for ($h = 0; $h < 24; $h++) {
        echo '<option value="' . $h . '"' . ($h === (int) $c['hour'] ? ' selected' : '') . '>' . sprintf('%02d:10', $h) . '</option>';
    }
    echo '</select></label><label>Хранить, дней <input type="number" name="keep_days" min="1" max="90" value="' . (int) $c['keep_days'] . '" style="width:90px"></label></div>';
    echo '<label class="check"><input type="checkbox" name="files" value="1"' . ($c['files'] ? ' checked' : '') . '> Файлы сайтов</label>';
    echo '<label class="check"><input type="checkbox" name="db" value="1"' . ($c['db'] ? ' checked' : '') . '> Базы данных</label>';
    echo '<div class="form-foot"><span class="muted">Свободно на диске: ' . e(fmt_bytes((float) $res['data']['free'])) . '</span><button class="btn primary" type="submit">Сохранить расписание</button></div></form>';

    $rem = helper_json(['backup-remote']);
    $r = $rem['data'] ?? ['on' => false, 'url' => '', 'user' => '', 'has_pass' => false];
    echo '<details class="panel" id="remote"' . ($r['url'] === '' ? '' : ' open') . '><summary><b>Копии во внешнее хранилище</b> ' . ($r['on'] ? '<span class="badge ok">Выгрузка включена</span>' : '<span class="muted">Яндекс Диск, Nextcloud, Облако Mail.ru</span>') . '</summary>'
        . '<form method="post" action="?p=backups#remote" class="form wide" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="remote">'
        . '<div class="inline"><label style="flex:2">Адрес хранилища (WebDAV)<input name="url" id="dav-url" required placeholder="https://webdav.yandex.ru" value="' . e($r['url']) . '"></label>'
        . '<label>Готовые адреса<select data-fill="dav-url"><option value="">выбрать…</option><option value="https://webdav.yandex.ru">Яндекс Диск</option><option value="https://webdav.cloud.mail.ru">Облако Mail.ru</option>'
        . '<option value="https://ВАШ-NEXTCLOUD/remote.php/dav/files/ЛОГИН">Nextcloud</option></select></label></div>'
        . '<div class="inline"><label>Логин<input name="user" required value="' . e($r['user']) . '" placeholder="имя@yandex.ru"></label>'
        . '<label>Пароль приложения<input name="pass" type="text" class="masked" autocomplete="off" placeholder="' . ($r['has_pass'] ? 'сохранён, оставьте пустым' : 'не основной пароль от почты') . '"></label></div>'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($r['on'] || $r['url'] === '' ? ' checked' : '') . '> Выгружать туда каждую новую копию</label>'
        . '<div class="form-foot"><span class="muted">Копии складываются в папку dewiar-backups. Старые удаляются по тому же сроку хранения.</span><button class="btn primary" type="submit">Проверить и сохранить</button></div></form>'
        . '<p class="muted"><b>Яндекс Диск:</b> пароль приложения создаётся в Яндекс ID → Безопасность → Пароли приложений → «Файлы (WebDAV)». Большие архивы Яндекс принимает медленно. '
        . '<b>Google Диск</b> не поддерживает этот способ подключения, для него нужна отдельная авторизация: появится позже.</p>'
        . ($r['url'] !== '' ? '<p>' . action_btn('danger', 'backup_remote_off', '', 'Отключить хранилище', 'Отключить внешнее хранилище', 'Выгрузка прекратится, сохранённый пароль будет удалён. Уже выгруженные копии останутся в хранилище.') . '</p>' : '') . '</details>';

    echo '<div class="toolbar"><h2 class="grow">Готовые копии</h2>'
        . ($res['data']['running'] ? '<span class="badge warn">Копия создаётся</span>' : action_btn('primary', 'backup_start', '', 'Создать копию сейчас', 'Создать резервную копию',
            'Копия файлов сайтов и баз будет создаваться в фоне. Для больших сайтов это занимает несколько минут.')) . '</div>';
    if (!$res['data']['sets']) {
        echo '<p class="muted">Копий пока нет.</p>';
    }
    foreach ($res['data']['sets'] as $set) {
        $state = !$set['done'] ? ['warn', 'Создаётся'] : ($set['errors'] ? ['bad', 'С ошибками: ' . $set['errors']] : ['ok', 'Готова']);
        echo '<details class="panel"><summary><b>' . date('d.m.Y H:i', (int) $set['time']) . '</b> <span class="muted">' . count($set['files']) . ' файлов, ' . e(fmt_bytes((float) $set['size']))
            . '</span> <span class="badge ' . $state[0] . '">' . e($state[1]) . '</span></summary><table><tbody>';
        foreach ($set['files'] as $f) {
            $isDb = strpos($f['name'], 'db-') === 0;
            echo '<tr><td>' . ($isDb ? 'База' : 'Сайт') . '</td><td class="mono">' . e($f['name']) . '</td><td>' . e(fmt_bytes((float) $f['size'])) . '</td><td class="right">'
                . '<a class="btn" href="?p=bdownload&amp;id=' . e($set['id']) . '&amp;f=' . e(rawurlencode($f['name'])) . '">Скачать</a>'
                . ($isDb ? ' ' . action_btn('', 'db_restore', 'auto:' . $set['id'] . '/' . $f['name'], 'Восстановить', 'Восстановить базу из копии',
                    'Содержимое базы будет заменено данными из копии от ' . date('d.m.Y H:i', (int) $set['time']) . '. Текущее состояние перед этим сохранится отдельным дампом.') : '') . '</td></tr>';
        }
        echo '</tbody></table><p style="margin-top:14px">' . action_btn('danger', 'backup_delete', $set['id'], 'Удалить копию', 'Удалить резервную копию',
            'Копия от ' . date('d.m.Y H:i', (int) $set['time']) . ' будет удалена с сервера. Восстановить её будет нельзя.') . '</p></details>';
    }
    layout('Резервные копии', 'backups', (string) ob_get_clean(), 'Ежедневные копии файлов сайтов и баз данных. Копии лежат на этом же сервере, важные скачивайте к себе. <a href="?p=help#backups">Как это работает</a>');
}

function download_backup(string $id, string $file): void
{
    // Владелец сайта скачивает только архивы файлов своих сайтов; дампы баз и чужие архивы ему не отдаются
    if (!can('manager') && !(can_site() && preg_match('/^site-(.+)\.tar\.gz$/', $file, $m) && in_array($m[1], my_sites(), true))) {
        http_response_code(403);
        echo 'У вашей роли нет доступа к этой копии.';
        return;
    }
    $res = helper_json(['backups']);
    foreach ($res['data']['sets'] ?? [] as $set) {
        foreach ($set['id'] === $id ? $set['files'] : [] as $f) {
            if ($f['name'] === $file) {
                session_write_close();
                @set_time_limit(0);
                header('Content-Type: application/gzip');
                header('Content-Length: ' . (int) $f['size']);
                header('Content-Disposition: attachment; filename="' . $id . '-' . $file . '"');
                helper_stream(['backup-read', $id, $file]);
                return;
            }
        }
    }
    http_response_code(404);
    layout('Файл не найден', 'backups', '<p class="alert">Такого файла в резервных копиях нет.</p>');
}
