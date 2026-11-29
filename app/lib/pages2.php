<?php
/**
 * Страницы: приложения, Git, доступность сайтов, проверка файлов, Docker, пользователи.
 * Подключается из index.php и использует его функции (layout, action_btn, form_post и другие).
 */
declare(strict_types=1);

/* ---------- Приложения ---------- */

function page_apps(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'wordpress') {
        @set_time_limit(900);
        $result = helper(['app-install'], (string) json_encode(['app' => 'wordpress', 'domain' => trim((string) ($_POST['domain'] ?? '')), 'www' => !empty($_POST['www']),
            'php_ver' => (string) ($_POST['php_ver'] ?? ''), 'lang' => (string) ($_POST['lang'] ?? 'ru')]));
    }
    $opt = helper_json(['site-options']);
    ob_start();
    echo form_result($result);
    $php = $opt['data']['php'] ?? [];
    echo '<section class="panel app"><header><h2>WordPress</h2><span class="muted">сайт, блог или магазин</span></header>';
    if (isset($opt['error'])) {
        echo '<p class="alert">' . nl2br(e($opt['error'])) . '</p>';
    } elseif (empty($opt['data']['conf_dir'])) {
        echo '<p class="alert">В nginx.conf не подключён каталог для дополнительных сайтов. Добавьте в блок http строку <code>include /etc/nginx/conf.d/*.conf;</code>, создайте каталог и обновите страницу.</p>';
    } elseif (!$php) {
        echo '<div class="notice warn"><span><b>На сервере нет PHP для сайтов.</b> WordPress без него не работает.</span><a class="btn" href="?p=components">К компонентам</a></div>';
    } else {
        $keep = $result && $result[0] !== 0;
        echo '<p>Панель создаст сайт, базу данных, загрузит последнюю версию WordPress и свяжет их. Вам останется придумать название сайта и пароль администратора.</p>'
            . '<form method="post" action="?p=apps" class="form">' . csrf_field() . '<input type="hidden" name="op" value="wordpress">'
            . '<label>Домен нового сайта<input name="domain" required placeholder="blog.example.com" value="' . e($keep ? ($_POST['domain'] ?? '') : '') . '"></label>'
            . '<label class="check"><input type="checkbox" name="www" value="1"> Добавить имя с www</label><div class="inline"><label>Версия PHP<select name="php_ver">';
        foreach ($php as $v) {
            echo '<option>' . e($v['ver']) . '</option>';
        }
        echo '</select></label><label>Язык<select name="lang"><option value="ru">Русский</option><option value="en">English</option></select></label></div>'
            . '<div class="form-foot"><span class="muted">Установка занимает до минуты.</span><button class="btn primary" type="submit">Установить WordPress</button></div></form>';
    }
    echo '</section><p class="muted">Каталог приложений будет пополняться. Любой другой сайт можно развернуть из репозитория на вкладке «Git».</p>';
    layout('Приложения', 'apps', (string) ob_get_clean(), 'Установка готовых приложений на новый сайт одной кнопкой.');
}

/* ---------- Git ---------- */

function page_git(): void
{
    $domain = (string) ($_GET['d'] ?? '');
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'setup') {
        $domain = (string) ($_POST['domain'] ?? $domain);
        $result = helper(['git-setup'], (string) json_encode(['domain' => $domain, 'repo' => trim((string) ($_POST['repo'] ?? '')), 'branch' => trim((string) ($_POST['branch'] ?? 'main'))]));
    }
    ob_start();
    echo form_result($result);
    if ($domain !== '') {
        $info = helper_json(['git-info', $domain]);
        echo '<p><a class="btn" href="?p=git">← Все сайты</a></p>';
        if (isset($info['error'])) {
            echo '<p class="alert">' . nl2br(e($info['error'])) . '</p>';
            layout('Git: ' . $domain, 'git', (string) ob_get_clean());
            return;
        }
        $g = $info['data'];
        echo '<form class="panel form wide" method="post" action="?p=git&amp;d=' . e(rawurlencode($domain)) . '">' . csrf_field() . '<input type="hidden" name="op" value="setup"><input type="hidden" name="domain" value="' . e($domain) . '">'
            . '<h2>Репозиторий</h2><div class="inline"><label style="flex:3">Адрес репозитория<input name="repo" required class="mono" placeholder="git@github.com:имя/репозиторий.git" value="' . e($g['configured'] ? $g['repo'] : '') . '"></label>'
            . '<label>Ветка<input name="branch" required value="' . e($g['branch']) . '"></label></div>'
            . '<div class="form-foot"><span class="muted">Файлы выкладываются в <span class="mono">' . e($g['root']) . '</span> от имени пользователя ' . e($g['user']) . '.</span>'
            . '<button class="btn primary" type="submit">' . ($g['configured'] ? 'Сохранить' : 'Привязать репозиторий') . '</button></div></form>';
        if ($g['configured']) {
            echo '<section class="panel"><h2>Ключ доступа для закрытого репозитория</h2><p>Добавьте этот ключ в настройках репозитория. GitHub: Settings → Deploy keys → Add deploy key. GitLab: Settings → Repository → Deploy keys. Права на запись не нужны.</p>'
                . '<div class="secret small">' . e($g['pubkey']) . '</div><p class="muted">Ключ даёт доступ только на чтение и только к этому репозиторию. Для открытых репозиториев он не нужен.</p></section>';
            $last = $g['last'];
            echo '<section class="panel"><h2>Развёртывание' . ($last ? ' <span class="badge ' . ($last['ok'] ? 'ok">Последнее успешно' : 'bad">Последнее с ошибкой') . '</span>' : '') . '</h2>';
            if ($last) {
                echo '<p>' . date('d.m.Y H:i', (int) $last['time']) . ($last['commit'] !== '' ? ' · <span class="mono">' . e($last['commit']) . '</span>' : '') . '</p>';
                if (!$last['ok'] && $last['log'] !== '') {
                    echo '<pre class="code">' . e($last['log']) . '</pre>';
                }
            } else {
                echo '<p class="muted">Ещё не выполнялось.</p>';
            }
            echo '<p style="margin-top:14px">' . action_btn('primary', 'git_deploy', $domain, 'Развернуть', 'Развернуть из репозитория', 'Панель получит последнюю версию ветки ' . $g['branch'] . ' и обновит файлы сайта. Файлы, которых нет в репозитории, останутся на месте.') . ' '
                . action_btn('', 'git_deploy_force', $domain, 'Развернуть с заменой', 'Первое развёртывание в каталог с файлами', 'Используйте, если в каталоге сайта уже есть файлы. Панель сначала сохранит их архив, затем заменит те, что есть в репозитории.') . '</p></section>';
            $hook = (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . '/?p=hook&d=' . rawurlencode($domain) . '&t=' . $g['token'];
            echo '<details class="panel"><summary><b>Автоматически при каждой отправке изменений</b> <span class="muted">веб-хук</span></summary>'
                . '<p>Укажите этот адрес в настройках репозитория (Webhooks), событие — push. После каждой отправки изменений сайт обновится сам.</p><div class="secret small">' . e($hook) . '</div>'
                . '<p class="muted">Работает, только если панель доступна из интернета. Для этого подключите к панели домен с HTTPS в «Настройках». Адрес содержит секрет: не публикуйте его.</p></details>';
            echo '<p>' . action_btn('danger', 'git_remove', $domain, 'Отвязать репозиторий', 'Отвязать репозиторий', 'Связь сайта с репозиторием и ключ доступа будут удалены. Файлы сайта останутся на месте.', '?p=git') . '</p>';
        }
        layout('Git: ' . $domain, 'git', (string) ob_get_clean(), 'Выкладка сайта из репозитория GitHub, GitLab или любого другого Git-сервера.');
        return;
    }
    $list = helper_json(['git-list']);
    $sites = helper_json_cached(['sites'], 300);
    $bound = $list['data'] ?? [];
    echo '<section class="panel"><h2>Сайты с привязанным репозиторием</h2>';
    if (!$bound) {
        echo '<p class="muted">Пока ни одного. Выберите сайт ниже.</p>';
    } else {
        echo '<table><thead><tr><th>Сайт</th><th>Репозиторий</th><th>Ветка</th><th>Последнее развёртывание</th><th></th></tr></thead><tbody>';
        foreach ($bound as $d => $b) {
            $last = $b['last'];
            echo '<tr><td><a href="?p=git&amp;d=' . e(rawurlencode((string) $d)) . '"><b>' . e($d) . '</b></a></td><td class="mono">' . e($b['repo']) . '</td><td>' . e($b['branch']) . '</td><td>'
                . ($last ? '<span class="badge ' . ($last['ok'] ? 'ok">Успешно' : 'bad">Ошибка') . '</span> <span class="muted">' . date('d.m.Y H:i', (int) $last['time']) . '</span>' : '<span class="muted">не выполнялось</span>')
                . '</td><td class="right">' . action_btn('', 'git_deploy', (string) $d, 'Развернуть', 'Развернуть ' . $d, 'Панель получит последнюю версию ветки ' . $b['branch'] . ' и обновит файлы сайта.') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</section><form class="panel form" method="get" action=""><input type="hidden" name="p" value="git"><h2>Привязать репозиторий к сайту</h2><div class="inline"><label>Сайт<select name="d">';
    foreach ($sites['data'] ?? [] as $s) {
        if (!isset($bound[$s['domain']]) && !empty($s['root'])) {
            echo '<option>' . e($s['domain']) . '</option>';
        }
    }
    echo '</select></label><button class="btn primary" type="submit">Далее</button></div></form>';
    layout('Git', 'git', (string) ob_get_clean(), 'Выкладка сайтов из репозиториев GitHub, GitLab и других Git-серверов: кнопкой или автоматически при отправке изменений. <a href="?p=help#git">Как это устроено</a>');
}

/* ---------- Доступность сайтов ---------- */

function spark(array $pts): string
{
    if (count($pts) < 2) {
        return '';
    }
    $max = max(1, max(array_column($pts, 0)));
    $w = 120;
    $h = 26;
    $n = count($pts);
    $d = '';
    $fails = '';
    foreach ($pts as $i => $p) {
        $x = round($i / ($n - 1) * $w, 1);
        $y = round($h - 2 - min(1, $p[0] / $max) * ($h - 6), 1);
        if (!$p[1]) { // неудачная проверка: красная отметка, в линию времени ответа не входит
            $fails .= '<line x1="' . $x . '" x2="' . $x . '" y1="3" y2="' . ($h - 1) . '" stroke="#c9382c" stroke-width="2" stroke-linecap="round"/>';
            continue;
        }
        $d .= ($d === '' ? 'M' : 'L') . $x . ' ' . $y;
    }
    return '<svg class="spark" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" aria-hidden="true">' . $fails
        . ($d === '' ? '' : '<path d="' . $d . '" fill="none" stroke="' . CHART_C1 . '" stroke-width="1.6" stroke-linejoin="round"/>') . '</svg>';
}

function page_checks(): void
{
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
        . (can('manager') ? action_btn('', 'sitecheck_run', '', 'Проверить сейчас', 'Проверить сайты', 'Панель запросит главную страницу каждого сайта. Занимает до минуты.') : '') . '</div>';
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
    echo '<p class="muted">Проверка идёт каждые 5 минут прямо с сервера: она показывает, что nginx, PHP и база отвечают, и замечает просроченный сертификат. Обрыв связи между интернетом и сервером она не увидит. '
        . 'Красные отметки на графике — неудачные проверки. Оповещение о падении сайта включается в «Оповещениях».</p>';
    layout('Доступность', 'checks', (string) ob_get_clean(), 'Отвечают ли сайты и как быстро.');
}

/* ---------- Проверка файлов сайтов ---------- */

function page_scan(): void
{
    $res = helper_json(['scan-report']);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Безопасность', 'scan', (string) ob_get_clean());
        return;
    }
    $rep = $res['data']['report'];
    $prog = $res['data']['progress'];
    echo '<section class="panel"><h2>Поиск вредоносного кода в файлах сайтов</h2>';
    if ($prog) {
        echo '<p><span class="badge warn">Проверка идёт</span> Сайт ' . e($prog['site']) . ' (' . (int) $prog['done'] . ' из ' . (int) $prog['total'] . '), проверено файлов: ' . number_format((float) $prog['files'], 0, ',', ' ')
            . ', найдено: ' . (int) $prog['found'] . '.</p><p><a class="btn" href="?p=scan">Обновить</a></p>';
    } else {
        echo '<p>Панель просматривает PHP-файлы и картинки всех сайтов и ищет признаки взлома: скрытый зашифрованный код, выполнение команд из запроса, известные программы для управления взломанным сайтом, PHP-файлы там, где их быть не должно.</p><p>'
            . action_btn('primary', 'scan_start', '', $rep ? 'Проверить заново' : 'Проверить сайты', 'Проверить файлы сайтов', 'Проверка идёт в фоне с низким приоритетом и не мешает сайтам. На больших сайтах занимает несколько минут.')
            . ($rep ? ' <span class="muted">Последняя проверка: ' . date('d.m.Y H:i', (int) $rep['finished']) . ', файлов: ' . number_format((float) $rep['files'], 0, ',', ' ') . '</span>' : '') . '</p>';
    }
    echo '</section>';
    if ($rep) {
        if (!$rep['found']) {
            echo '<section class="panel"><p class="ok-msg">Подозрительных файлов не найдено.</p></section>';
        } else {
            $hi = count(array_filter($rep['found'], function ($x) {
                return $x['level'] === 2;
            }));
            echo '<p>Найдено: <b>' . count($rep['found']) . '</b>, из них с явными признаками вредоносного кода: <b>' . $hi . '</b>.</p>';
            foreach ($rep['found'] as $x) {
                echo '<section class="panel finding"><header><span class="badge ' . ($x['level'] === 2 ? 'bad">Опасно' : 'warn">Подозрительно') . '</span><b>' . e($x['why']) . '</b></header>'
                    . '<p class="mono">' . e($x['path']) . '</p><p class="muted">Сайт ' . e($x['domain']) . ' · изменён ' . date('d.m.Y H:i', (int) $x['mtime']) . ' · ' . e(fmt_bytes((float) $x['size'])) . '</p>'
                    . ($x['snippet'] !== '' ? '<pre class="code">' . e($x['snippet']) . '</pre>' : '')
                    . '<p style="margin-top:12px">' . action_btn($x['level'] === 2 ? 'primary' : '', 'scan_quarantine', $x['id'], 'В карантин', 'Убрать файл в карантин', 'Файл будет перемещён из каталога сайта в закрытое хранилище и перестанет выполняться. Если после этого сайт сломается, файл можно вернуть.') . '</p></section>';
            }
            echo '<p class="muted">Проверка ищет типичные признаки и может ошибаться в обе стороны: пометить безобидный файл или пропустить новый вид заражения. «Подозрительно» означает «посмотрите сами». '
                . 'Если заражение подтвердилось, смените пароли сайта и базы, обновите CMS и расширения: карантин убирает последствие, а не дыру, через которую вошли.</p>';
        }
    }
    if ($res['data']['quarantine']) {
        echo '<section class="panel"><h2>Карантин</h2><table><tbody>';
        foreach ($res['data']['quarantine'] as $q) {
            echo '<tr><td><span class="mono">' . e($q['path']) . '</span><div class="muted">' . e($q['why']) . ' · ' . date('d.m.Y H:i', (int) $q['time']) . '</div></td><td class="right">'
                . action_btn('', 'scan_restore', $q['id'], 'Вернуть', 'Вернуть файл на место', 'Файл вернётся в каталог сайта с прежними правами.') . ' '
                . action_btn('danger', 'scan_purge', $q['id'], 'Удалить', 'Удалить файл окончательно', 'Файл будет удалён из карантина без возможности восстановления.') . '</td></tr>';
        }
        echo '</tbody></table></section>';
    }
    layout('Безопасность', 'scan', (string) ob_get_clean(), 'Поиск признаков взлома в файлах сайтов. <a href="?p=help#scan">Как читать результаты</a>');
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

/* ---------- Пользователи ---------- */

function page_users(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'save') {
        $result = helper(['user-save'], (string) json_encode(['login' => trim((string) ($_POST['login'] ?? '')), 'password' => (string) ($_POST['password'] ?? ''), 'role' => (string) ($_POST['role'] ?? ''),
            'sites' => preg_split('/[\s,;]+/', strtolower(trim((string) ($_POST['sites'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY)]));
    }
    ob_start();
    echo form_result($result);
    $roleSelect = function (string $cur): string {
        $h = '<select name="role" aria-label="Роль">';
        foreach (ROLE_NAMES as $k => $n) {
            $h .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . $n . '</option>';
        }
        return $h . '</select>';
    };
    echo '<section class="panel"><table><thead><tr><th>Логин</th><th>Роль</th><th>Двухфакторный вход</th><th>Новый пароль</th><th></th></tr></thead><tbody>';
    foreach (users_all() as $login => $u) {
        echo '<tr><td><b>' . e($login) . '</b>' . ($u['owner'] ? '<div class="muted">владелец панели</div>' : '') . '</td>';
        if ($u['owner']) {
            echo '<td>Администратор</td><td>' . ($u['totp'] !== '' ? '<span class="badge ok">Включён</span>' : '<span class="badge warn">Выключен</span>')
                . '</td><td colspan="2" class="muted">Пароль владельца меняется в терминале сервера: <span class="mono">dewiar-panel password</span></td></tr>';
            continue;
        }
        echo '<td colspan="3"><form method="post" action="?p=users" class="inline" style="margin:0" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="save"><input type="hidden" name="login" value="' . e($login) . '">'
            . $roleSelect($u['role']) . '<input name="sites" value="' . e(implode(' ', (array) ($u['sites'] ?? []))) . '" placeholder="сайты владельца" aria-label="Сайты владельца" list="site-names" style="width:220px">'
            . ($u['totp'] !== '' ? '<span class="badge ok">2FA включён</span>' : '<span class="badge none">2FA выключен</span>')
            . '<input name="password" type="password" minlength="10" placeholder="оставьте пустым" aria-label="Новый пароль" autocomplete="new-password" style="width:170px"><button class="btn" type="submit">Сохранить</button></form></td><td class="right">'
            . action_btn('', 'user_delete', (string) $login, 'Удалить', 'Удалить пользователя ' . $login, 'Пользователь ' . $login . ' потеряет доступ к панели.') . '</td></tr>';
    }
    echo '</tbody></table></section>';
    echo '<form class="panel form" method="post" action="?p=users" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="save"><h2>Новый пользователь</h2>'
        . '<label>Логин<input name="login" required pattern="[a-z][a-z0-9_.\-]{2,31}" placeholder="anna"></label>'
        . '<label>Пароль<input name="password" type="password" required minlength="10" autocomplete="new-password"><span class="muted">Не короче 10 символов.</span></label>'
        . '<label>Роль' . $roleSelect('manager') . '</label>'
        . '<label>Сайты <span class="muted">только для роли «Владелец сайта»: домены через пробел</span><input name="sites" placeholder="example.com shop.example.com" list="site-names"></label>'
        . '<button class="btn primary" type="submit">Создать пользователя</button></form>';
    echo '<datalist id="site-names">';
    foreach (helper_json_cached(['sites'], 300)['data'] ?? [] as $s) {
        echo '<option value="' . e((string) $s['domain']) . '">';
    }
    echo '</datalist>';
    echo '<section class="panel help"><h2>Что может каждая роль</h2><ul>'
        . '<li><b>Администратор</b> — всё, включая безопасность, службы, оповещения, пользователей и настройки панели.</li>'
        . '<li><b>Менеджер</b> — сайты, сертификаты, приложения, Git, FTP, базы данных, резервные копии, почтовая очередь. Без доступа к безопасности, службам, планировщику и настройкам.</li>'
        . '<li><b>Наблюдатель</b> — только просмотр: состояние сервера, сайты, аналитика, доступность. Ничего изменить не может.</li>'
        . '<li><b>Владелец сайта</b> — видит только перечисленные сайты: страницу сайта, его файлы и базы данных (со своим паролем от базы). Сервер, другие сайты, настройки nginx, ИИ-помощник и всё остальное ему закрыто.</li></ul>'
        . '<p class="muted">Двухфакторный вход каждый пользователь включает сам в разделе «Настройки» после входа под своим логином.</p></section>';
    layout('Пользователи', 'users', (string) ob_get_clean(), 'Кто имеет доступ к панели и что ему разрешено.');
}


/* ---------- Страница одного сайта: всё о нём на одном экране ---------- */

function shot_file(string $domain): ?string
{
    $f = cfg()['data_dir'] . '/shots/' . $domain . '.png';
    return preg_match('/^[a-z0-9.\-]+$/', $domain) && is_file($f) ? $f : null;
}

/** Картинка-превью сайта: снимок, если он есть, иначе плитка с первой буквой. */
/** Есть ли на сервере браузер для снимков (или уже сделанные снимки). */
function shot_ready(): bool
{
    foreach (['/usr/bin/google-chrome-stable', '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/local/bin/chromium', '/snap/bin/chromium'] as $b) {
        if (@is_executable($b)) {
            return true;
        }
    }
    return (bool) glob(cfg()['data_dir'] . '/shots/*.png');
}

function site_thumb(string $domain, string $cls = ''): string
{
    $f = shot_file($domain);
    return '<span class="thumb ' . $cls . '">' . ($f ? '<img loading="lazy" src="?p=shot&amp;d=' . e(rawurlencode($domain)) . '&amp;v=' . filemtime($f) . '" alt="">'
        : '<b aria-hidden="true">' . e(mb_strtoupper(mb_substr($domain, 0, 1))) . '</b>') . '</span>';
}

function page_shot(): void
{
    $d = strtolower((string) ($_GET['d'] ?? ''));
    $f = site_access($d, 'viewer') ? shot_file($d) : null;
    if (!$f) {
        http_response_code(404);
        return;
    }
    header('Content-Type: image/png');
    header('Cache-Control: private, max-age=604800');
    readfile($f);
}

function page_site_view(): void
{
    $domain = strtolower((string) ($_GET['d'] ?? ''));
    $sites = helper_json(['sites']);
    $site = null;
    foreach ($sites['data'] ?? [] as $x) {
        if ($x['domain'] === $domain) {
            $site = $x;
        }
    }
    if ($site && !site_access($domain, 'viewer')) { // чужой сайт для владельца сайта выглядит как несуществующий
        $site = null;
        $sites = ['data' => []];
    }
    ob_start();
    if (!$site) {
        echo '<p class="alert">' . (isset($sites['error']) ? nl2br(e($sites['error'])) : 'Такого сайта нет в настройках nginx.') . '</p><p><a class="btn" href="?p=domains">← Все сайты</a></p>';
        layout('Сайт', 'domains', (string) ob_get_clean());
        return;
    }
    $st = cert_state($site);
    $q = e(rawurlencode($domain));
    $ci = $site['cert_info'] ?? null;
    $aliases = array_values(array_diff($site['names'], [$domain]));
    $shared = !empty($site['group']) && (!empty($site['shared']) || !empty($site['cert_wild']));
    $url = ($site['ssl'] ? 'https://' : 'http://') . $domain;

    echo '<p><a class="btn" href="?p=domains">← Все сайты</a></p>';
    echo '<section class="panel site-head">' . site_thumb($domain, 'big') . '<div class="site-facts"><div class="site-title"><a href="' . e($url) . '" target="_blank" rel="noopener">' . e($url) . ' ↗</a>'
        . '<span class="badge ' . $st[0] . '">' . e($st[1]) . '</span>' . (!empty($site['managed']) ? '<span class="badge none">Создан в панели</span>' : '') . '</div>';
    if ($aliases) {
        echo '<div class="chips">' . implode('', array_map(function ($a) {
            return '<span>' . e($a) . '</span>';
        }, array_slice($aliases, 0, 8))) . (count($aliases) > 8 ? '<span>+' . (count($aliases) - 8) . '</span>' : '') . '</div>';
    }
    echo '<dl><dt>Обработчик</dt><dd>' . e(!empty($site['php_ver']) ? 'PHP ' . $site['php_ver'] : backend_label($site['backend'])) . '</dd>'
        . '<dt>Каталог</dt><dd class="mono">' . e($site['root'] ?? '—') . '</dd>'
        . '<dt>Сертификат</dt><dd>' . ($ci ? 'до ' . date('d.m.Y', (int) $ci['not_after']) . ($ci['issuer'] ? ', ' . e($ci['issuer']) : '')
            . ($shared ? ' · общий: <a href="?p=ssl#shared">' . e(cert_label($site)) . '</a>' : '') : 'нет') . '</dd>'
        . '<dt>Файлы настроек</dt><dd class="mono">' . e(implode(', ', array_map('basename', (array) ($site['files'] ?? [])))) . '</dd></dl>';
    echo '<div class="site-actions">';
    if (site_access($domain) && !empty($site['root'])) {
        echo '<a class="btn primary" href="?p=files&amp;d=' . $q . '">Файлы</a>';
    }
    if (can_site()) {
        echo '<a class="btn" href="/dbtool.php" target="_blank" rel="noopener">Базы данных ↗</a>';
    }
    if (can('manager')) {
        echo '<a class="btn" href="?p=config&amp;d=' . $q . '">Настройки и версия PHP</a>';
        if (!$shared && ($site['cert'] || !empty($site['managed'])) && empty($site['wildcard'])) {
            echo action_btn('', 'ssl_issue', $domain, $site['cert'] ? 'Продлить SSL' : 'Включить SSL', 'Сертификат для ' . $domain, 'Будет запрошен сертификат Let\'s Encrypt для ' . $domain . ' и установлен в nginx. Обычно это занимает до минуты.');
        }
        if ($shared) {
            echo '<a class="btn" href="?p=ssl#shared">SSL: общий сертификат</a>';
        }
        echo '<a class="btn" href="?p=git&amp;d=' . $q . '">Git</a>';
        if (can('admin')) {
            echo '<a class="btn" href="?p=widget&amp;d=' . $q . '">ИИ-виджет</a>';
        }
        echo action_btn('', 'site_shot', $domain, shot_file($domain) ? 'Обновить снимок' : 'Сделать снимок', 'Снимок сайта', 'Панель откроет главную страницу сайта в браузере на сервере и сохранит её изображение. Занимает до минуты.');
    }
    echo '</div></div></section>';

    echo '<div class="two">';
    // Доступность
    $chk = null;
    foreach (helper_json(['sitecheck'])['data'] ?? [] as $x) {
        if ($x['domain'] === $domain) {
            $chk = $x;
        }
    }
    echo '<section class="panel"><h2>Доступность</h2>';
    if ($chk) {
        echo '<p><span class="badge ' . e($chk['state']) . '">' . e($chk['text']) . '</span> ' . ($chk['code'] ? 'ответ за <b>' . number_format((float) $chk['ms'], 0, ',', ' ') . ' мс</b>' : '') . '</p>'
            . '<p>' . spark($chk['spark']) . '</p><p class="muted">В среднем ' . number_format((float) $chk['avg'], 0, ',', ' ') . ' мс · в работе '
            . ($chk['uptime'] >= 99.95 ? '100' : number_format((float) $chk['uptime'], 1, ',', '')) . '% времени.' . (can('viewer') ? ' <a href="?p=checks">Все сайты</a>' : '') . '</p>';
    } else {
        echo '<p class="muted">Проверок пока не было. Первая пройдёт в течение 5 минут.</p>';
    }
    echo '</section>';
    // Посещения
    $an = helper_json_cached(['analytics', $domain, '24'], 300);
    echo '<section class="panel"><h2>Посещения за сутки</h2>';
    if (isset($an['data']['totals'])) {
        $t = $an['data']['totals'];
        echo '<div class="site-nums"><div><b>' . number_format((float) $t['hits'], 0, ',', ' ') . '</b><span>запросов</span></div><div><b>' . number_format((float) $t['visitors'], 0, ',', ' ') . '</b><span>посетителей</span></div>'
            . '<div><b>' . e(fmt_bytes((float) $t['bytes'])) . '</b><span>трафик</span></div><div><b>' . number_format((float) $t['e5'], 0, ',', ' ') . '</b><span>ошибок сервера</span></div></div>'
            . (can('viewer') ? '<p><a class="btn" href="?p=analytics&amp;d=' . $q . '">Подробная аналитика</a></p>' : '');
    } else {
        echo '<p class="muted">Журнал посещений этого сайта не найден или пуст.</p>';
    }
    echo '</section></div>';
    layout($domain, 'domains', (string) ob_get_clean());
}
