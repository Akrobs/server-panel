<?php
declare(strict_types=1);

/**
 * Страницы: сайты, SSL, новый сайт, редактор настроек, анкета сайта, снимки, приложения, Git, DNS.
 */

/* ---------- Сайты: витрина ---------- */

/** Группы сайтов с одним общим сертификатом (например, *.example.com): группа => сайты. */
function cert_groups(array $list): array
{
    $groups = [];
    foreach ($list as $site) {
        if (!empty($site['group']) && (!empty($site['shared']) || !empty($site['cert_wild']))) {
            $groups[$site['group']][] = $site;
        }
    }
    return $groups;
}

function page_domains(): void
{
    $sites = helper_json(['sites']);
    ob_start();
    if (isset($sites['error'])) {
        echo '<p class="alert">' . nl2br(e($sites['error'])) . '</p>';
        layout('Сайты', 'domains', (string) ob_get_clean());
        return;
    }
    $list = $sites['data'];
    if (can_site()) { // владелец сайта видит только свои сайты
        $mine = my_sites();
        $list = array_values(array_filter($list, function ($s) use ($mine) {
            return in_array($s['domain'], $mine, true);
        }));
    }
    usort($list, function ($a, $b) {
        return strcmp($a['domain'], $b['domain']);
    });
    $up = [];
    foreach (helper_json(['sitecheck'])['data'] ?? [] as $x) {
        $up[$x['domain']] = $x;
    }
    echo '<div class="toolbar"><input id="q" type="search" placeholder="Поиск по домену" aria-label="Поиск по домену">'
        . '<span class="muted grow">Всего: ' . count($list) . '</span>' . (can('manager') ? '<a class="btn primary" href="?p=newsite">Новый сайт</a>' : '') . '</div>';
    // Сертификаты, которым нужно внимание: коротко, подробности на вкладке «SSL»
    $soon = [];
    foreach ($list as $site) {
        $st = cert_state($site);
        if (in_array($st[0], ['warn', 'bad'], true)) {
            $soon[$site['group'] ?? $site['domain']] = (int) ($st[2] ?? 0);
        }
    }
    if ($soon && can('viewer')) {
        $min = min($soon);
        echo '<a class="notice ' . ($min <= 7 ? 'bad' : 'warn') . '" href="?p=ssl">' . icon('lock', $min <= 7 ? 'rose' : 'amber', 22) . '<span><b>' . ($min < 0 ? 'Сертификат истёк.' : 'Сертификат истекает через ' . $min . ' дн.')
            . '</b>' . (count($soon) > 1 ? ' Внимания требуют сертификатов: ' . count($soon) . '.' : '') . '</span><span class="go">Перейти к SSL →</span></a>';
    }
    if (can('admin') && !shot_ready()) {
        echo '<div class="notice"><span><b>Снимков сайтов пока нет.</b> Их делает сам сервер, а не ваш браузер: для этого на сервер нужно один раз поставить программу-браузер, которая работает без окна.</span>'
            . action_btn('', 'shot_setup', '', 'Установить браузер для снимков', 'Браузер для снимков сайтов',
                'На сервер будет установлен браузер: в Debian — Chromium из репозитория системы, в Ubuntu — Google Chrome с dl.google.com (около 350 МБ вместе с библиотеками). Он запускается только для снимков, без окна и от пользователя без прав. Занимает 1–3 минуты.') . '</div>';
    }
    echo '<div class="showcase">';
    foreach ($list as $site) {
        $d = $site['domain'];
        $st = cert_state($site);
        $chk = $up[$d] ?? null;
        $handler = !empty($site['php_ver']) ? 'PHP ' . $site['php_ver'] : backend_label($site['backend']);
        echo '<a class="site-tile" href="?p=site&amp;d=' . e(rawurlencode($d)) . '" data-names="' . e(implode(' ', $site['names'])) . '">' . site_thumb($d)
            . '<span class="st-name">' . ($chk ? '<i class="dot ' . e($chk['state']) . '" title="' . e($chk['text']) . '"></i>' : '') . '<b>' . e($d) . '</b></span>'
            . '<span class="st-meta"><span>' . e($handler) . '</span>' . ($st[0] !== 'ok' ? '<span class="badge ' . $st[0] . '">' . e($st[1]) . '</span>' : '') . '</span></a>';
    }
    echo '</div>';
    if (can('manager')) {
        echo sites_adopted_block();
        echo sites_removed_block();
    }
    layout('Сайты', 'domains', (string) ob_get_clean(), 'Все сайты из настроек nginx. Нажмите на сайт, чтобы открыть его страницу: адрес, настройки, доступность, посещения.');
}

/* ---------- SSL-сертификаты ---------- */

function page_ssl(): void
{
    $sites = helper_json(['sites']);
    ob_start();
    if (isset($sites['error'])) {
        echo '<p class="alert">' . nl2br(e($sites['error'])) . '</p>';
        layout('SSL-сертификаты', 'ssl', (string) ob_get_clean());
        return;
    }
    $list = $sites['data'];
    usort($list, function ($a, $b) {
        $da = cert_state($a)[2];
        $db = cert_state($b)[2];
        return ($da ?? 99999) <=> ($db ?? 99999) ?: strcmp($a['domain'], $b['domain']);
    });
    echo '<div class="toolbar"><input id="q" type="search" placeholder="Поиск по домену" aria-label="Поиск по домену"><span class="grow"></span></div>';
    $groups = cert_groups($list);
    if ($groups) {
        echo '<section class="panel shared-certs" id="shared"><h2>Общие сертификаты</h2><p class="muted">Один сертификат работает сразу на нескольких сайтах. Продлевается он один раз, и все сайты получают новый срок.</p>';
        foreach ($groups as $gid => $members) {
            $site = $members[0];
            $st = cert_state($site);
            $d = $site['domain'];
            $doms = array_column($members, 'domain');
            echo '<div class="shared-cert" data-names="' . e(implode(' ', $doms)) . '"><header><h3>' . e(cert_label($site)) . '</h3><span class="badge ' . $st[0] . '">' . e($st[1]) . '</span><span class="muted">сайтов: ' . count($members) . '</span></header>'
                . '<p class="muted">' . e(implode(', ', array_slice($doms, 0, 8))) . (count($doms) > 8 ? ' и ещё ' . (count($doms) - 8) : '') . '</p>';
            if (!empty($site['cert_wild']) || !empty($site['wildcard'])) {
                if (!empty($site['dns_pending'])) {
                    echo '<div class="dns"><b>Шаг 2. Добавьте TXT-записи у регистратора домена</b>';
                    foreach ($site['dns_pending'] as $r) {
                        echo '<div class="rec"><span>Имя</span><code>' . e($r['name']) . '</code><span>Значение</span><code>' . e($r['value']) . '</code></div>';
                    }
                    echo '<p class="muted">Если регистратор сам дописывает домен, в поле «Имя» вводите только часть до домена, например <code>_acme-challenge</code>. Две записи с одним именем нужны обе. После сохранения подождите 5–30 минут.</p></div><p>'
                        . action_btn('primary', 'ssl_dns_finish', $d, 'Записи добавлены — выпустить', 'Выпустить общий сертификат', 'Панель проверит, что TXT-записи видны в DNS, запросит сертификат и установит его сразу на все сайты группы.') . ' '
                        . action_btn('', 'ssl_dns_start', $d, 'Получить новые записи', 'Получить новые TXT-записи', 'Прежние значения перестанут действовать. Используйте, если задание устарело или записи были введены с ошибкой.') . '</p>';
                } else {
                    echo '<p>' . action_btn(in_array($st[0], ['warn', 'bad'], true) ? 'primary' : '', 'ssl_dns_start', $d, 'Продлить: получить TXT-записи', 'Продление общего сертификата, шаг 1',
                        'Let\'s Encrypt выдаст TXT-записи. Их нужно добавить у регистратора домена, затем подтвердить здесь. Сертификат обновится сразу на всех сайтах группы.')
                        . ' <a href="?p=help#shared">Как это работает и можно ли без ручных записей</a></p>';
                }
            } else {
                echo '<p class="muted">Этот сертификат выдан на несколько имён без маски. Продлить его из панели пока нельзя: перевыпустите его тем же способом, каким получали. <a href="?p=help#shared">Подробнее</a></p>';
            }
            echo '</div>';
        }
        echo '</section>';
    }
    $own = 0;
    echo '<h2 class="sub">Сертификаты отдельных сайтов</h2><div class="cards">';
    foreach ($list as $site) {
        $st = cert_state($site);
        $d = $site['domain'];
        if (!empty($site['group']) && isset($groups[$site['group']])) {
            continue; // сертификат этого сайта общий: он в блоке выше
        }
        $own++;
        $inGroup = false;
        $aliases = array_values(array_diff($site['names'], [$d]));
        $ci = $site['cert_info'] ?? null;
        echo '<article class="card" data-names="' . e(implode(' ', $site['names'])) . '">';
        echo '<header><h3><a href="?p=site&amp;d=' . e(rawurlencode($d)) . '">' . e($d) . '</a> <a class="ext" href="' . ($site['ssl'] ? 'https://' : 'http://') . e($d) . '" target="_blank" rel="noopener" title="Открыть сайт в новой вкладке">↗</a>'
            . '</h3><span class="badge ' . $st[0] . '">' . e($st[1]) . '</span></header>';
        echo '<div class="chips">';
        if (!empty($site['managed'])) {
            echo '<span class="own">Создан в панели</span>';
        }
        foreach (array_slice($aliases, 0, 4) as $al) {
            echo '<span>' . e($al) . '</span>';
        }
        if (count($aliases) > 4) {
            echo '<span>+' . (count($aliases) - 4) . '</span>';
        }
        echo '</div><dl>';
        if ($ci) {
            echo '<dt>Сертификат</dt><dd>до ' . date('d.m.Y', (int) $ci['not_after']) . ($ci['issuer'] ? ', ' . e($ci['issuer']) : '') . '</dd>';
        }
        echo '</dl>';

        if ($inGroup) {
            echo '<p class="shared-note">Сертификат общий: <b>' . e(cert_label($site)) . '</b>' . (!empty($site['shared']) ? ', ещё ' . count($site['shared']) . ' сайтов' : '') . '. <a href="#shared">Продлевается вверху страницы</a></p>';
        } elseif (!empty($site['dns_pending'])) {
            echo '<div class="dns"><b>Шаг 2. Добавьте TXT-записи у регистратора домена</b>';
            foreach ($site['dns_pending'] as $r) {
                echo '<div class="rec"><span>Имя</span><code>' . e($r['name']) . '</code><span>Значение</span><code>' . e($r['value']) . '</code></div>';
            }
            echo '<p class="muted">Нажмите на значение, чтобы выделить его целиком. Если регистратор сам дописывает домен, в поле «Имя» вводите только часть до домена, например <code>_acme-challenge</code>. '
                . 'Две записи с одним именем нужны обе. После сохранения подождите 5–30 минут.</p></div>';
        }
        echo '<footer>';
        if ($inGroup) {
            // кнопки сертификата — в блоке «Общие сертификаты»
        } elseif (!empty($site['wildcard'])) {
            if (!empty($site['dns_pending'])) {
                echo action_btn('primary', 'ssl_dns_finish', $d, 'Записи добавлены — выпустить', 'Выпустить wildcard-сертификат',
                    'Панель проверит, что TXT-записи видны в DNS, и только после этого запросит сертификат для ' . $d . '.');
                echo action_btn('', 'ssl_dns_start', $d, 'Получить новые записи', 'Получить новые TXT-записи',
                    'Прежние значения перестанут действовать. Используйте, если задание устарело или записи были введены с ошибкой.');
            } elseif ($site['cert']) {
                echo action_btn('primary', 'ssl_dns_start', $d, 'Wildcard SSL: получить TXT-записи', 'Wildcard-сертификат, шаг 1',
                    'Let\'s Encrypt выдаст TXT-записи для ' . $d . '. Их нужно добавить у регистратора домена, затем подтвердить в панели.');
            }
        } elseif ($site['cert'] || !empty($site['managed'])) {
            echo action_btn('primary', 'ssl_issue', $d, $site['cert'] ? 'Выпустить / продлить SSL' : 'Включить SSL', 'Сертификат для ' . $d,
                'Будет запрошен сертификат Let\'s Encrypt для ' . $d . ' и установлен в nginx. Обычно это занимает до минуты.');
            if ($site['cert']) {
                echo action_btn('', 'ssl_force', $d, 'Перевыпустить', 'Перевыпустить принудительно',
                    'Сертификат для ' . $d . ' будет выпущен заново, даже если текущий ещё действует. Лимит Let\'s Encrypt: не больше 5 одинаковых сертификатов в неделю.');
            }
        }
        echo '</footer></article>';
    }
    echo '</div>' . ($own ? '' : '<p class="muted">У всех сайтов общие сертификаты: они в блоке выше.</p>');
    layout('SSL-сертификаты', 'ssl', (string) ob_get_clean(), 'Сертификаты всех сайтов. Первыми идут те, у которых срок истекает раньше. <a href="?p=help#ssl">Как работает продление</a> · <a href="?p=help#wildcard">Wildcard-сертификаты</a>');
}

function page_newsite(): void
{
    $result = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) {
            $result = [1, 'Сессия устарела, обновите страницу'];
        } else {
            $result = helper(['site-create'], (string) json_encode([
                'domain' => trim((string) ($_POST['domain'] ?? '')), 'www' => !empty($_POST['www']),
                'type' => (string) ($_POST['type'] ?? ''), 'php_ver' => (string) ($_POST['php_ver'] ?? ''),
                'proxy_url' => trim((string) ($_POST['proxy_url'] ?? '')),
            ]));
        }
    }
    $opt = helper_json(['site-options']);
    ob_start();
    echo howto_block('newsite');
    echo '<p><a class="btn" href="?p=domains">← К сайтам</a></p>';
    if ($result) {
        echo '<section class="panel"><p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . ($result[0] === 0 ? 'Сайт создан.' : 'Сайт не создан.') . '</p><pre class="code">' . e($result[1]) . '</pre></section>';
    }
    if (isset($opt['error'])) {
        echo '<p class="alert">' . nl2br(e($opt['error'])) . '</p>';
    } elseif (!$opt['data']['conf_dir']) {
        echo '<p class="alert">В nginx.conf не подключён каталог для дополнительных сайтов. Добавьте в блок http строку <code>include /etc/nginx/conf.d/*.conf;</code>, создайте каталог и обновите страницу.</p>';
    } else {
        $php = $opt['data']['php'];
        $type = (string) ($_POST['type'] ?? ($php ? 'php' : 'static'));
        echo '<form class="panel form" method="post" action="?p=newsite"><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
        echo '<label>Домен<input name="domain" required placeholder="example.com" value="' . e($result && $result[0] !== 0 ? ($_POST['domain'] ?? '') : '') . '"></label>';
        echo '<label class="check"><input type="checkbox" name="www" value="1" checked> Добавить имя с www</label>';
        echo '<fieldset><legend>Тип сайта</legend>';
        echo '<label class="check"><input type="radio" name="type" value="php"' . ($type === 'php' ? ' checked' : '') . ($php ? '' : ' disabled') . '> PHP-сайт'
            . ($php ? '' : ' <span class="muted">(службы PHP-FPM на сервере не найдены)</span>') . '</label>';
        echo '<label class="check"><input type="radio" name="type" value="static"' . ($type === 'static' ? ' checked' : '') . '> Статический сайт (HTML, CSS, JS)</label>';
        echo '<label class="check"><input type="radio" name="type" value="proxy"' . ($type === 'proxy' ? ' checked' : '') . '> Прокси на приложение (Node.js, Python и другие)</label></fieldset>';
        if ($php) {
            echo '<label>Версия PHP<select name="php_ver">';
            foreach ($php as $v) {
                echo '<option>' . e($v['ver']) . '</option>';
            }
            echo '</select><span class="muted">Используется только для PHP-сайта. Версию можно сменить позже.</span></label>';
        }
        echo '<label>Адрес приложения<input name="proxy_url" placeholder="http://127.0.0.1:3000"><span class="muted">Только для прокси.</span></label>';
        echo '<p class="muted">Конфигурация появится в <span class="mono">' . e($opt['data']['conf_dir']) . '</span>, файлы сайта в <span class="mono">/var/www/dewiar/домен/public</span>. Сайт создаётся без SSL, сертификат включается кнопкой в карточке, когда домен направлен на сервер.</p>';
        echo '<button class="btn primary" type="submit">Создать сайт</button></form>';
    }
    layout('Новый сайт', 'domains', (string) ob_get_clean(), 'Панель создаст каталог, отдельного пользователя, настройки nginx и, для PHP-сайта, отдельный пул PHP-FPM. Существующие сайты не затрагиваются.');
}

function page_site(string $domain): void
{
    $result = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!csrf_ok()) {
            $result = [1, 'Сессия устарела, обновите страницу'];
        } elseif (($_POST['op'] ?? '') === 'php') {
            $result = helper(['site-php', $domain, (string) ($_POST['php_ver'] ?? '')]);
        } elseif (($_POST['op'] ?? '') === 'save') {
            $result = helper(['config-save', $domain, (string) ($_POST['file'] ?? '')], (string) ($_POST['content'] ?? ''));
        }
    }
    $res = helper_json(['site-config', $domain]);
    $sites = helper_json(['sites']);
    $site = null;
    foreach ($sites['data'] ?? [] as $s) {
        if ($s['domain'] === $domain) {
            $site = $s;
        }
    }
    ob_start();
    echo '<p><a class="btn" href="?p=domains">← К сайтам</a></p>';
    if ($result) {
        echo '<section class="panel"><p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . ($result[0] === 0 ? 'Выполнено.' : 'Не выполнено.') . '</p><pre class="code">' . e($result[1]) . '</pre></section>';
    }
    if (isset($res['error']) || !$site) {
        echo '<p class="alert">' . nl2br(e($res['error'] ?? 'Сайт не найден')) . '</p>';
        layout('Сайт ' . $domain, 'domains', (string) ob_get_clean());
        return;
    }
    if (!empty($site['managed'])) {
        echo '<section class="panel"><h2>Управление сайтом</h2>';
        if ($site['type'] === 'php') {
            $opt = helper_json(['site-options']);
            echo '<form method="post" action="?p=config&amp;d=' . e(rawurlencode($domain)) . '" class="inline"><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
                . '<input type="hidden" name="op" value="php"><label>Версия PHP <select name="php_ver">';
            foreach ($opt['data']['php'] ?? [] as $v) {
                echo '<option' . ($v['ver'] === $site['php_ver'] ? ' selected' : '') . '>' . e($v['ver']) . '</option>';
            }
            echo '</select></label><button class="btn primary" type="submit">Сменить версию</button></form>';
        }
        echo '<p>' . action_btn('danger', 'site_delete', $domain, 'Удалить сайт', 'Удалить сайт ' . $domain,
            'Сайт будет отключён и убран из nginx. Файлы сайта останутся на сервере, их можно удалить вручную.', '?p=domains') . '</p></section>';
    } else {
        echo '<p class="muted">Этот сайт создан не в панели. Версия PHP и другие параметры меняются в его конфигурации ниже.</p>';
    }
    foreach ($res['data'] as $f) {
        echo '<form class="panel" method="post" action="?p=config&amp;d=' . e(rawurlencode($domain)) . '"><h2>' . ($f['kind'] === 'nginx' ? 'nginx' : 'Apache')
            . ' <span class="mono muted">' . e($f['file']) . '</span></h2><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
            . '<input type="hidden" name="op" value="save"><input type="hidden" name="file" value="' . e($f['file']) . '">'
            . '<textarea name="content" class="editor" spellcheck="false" rows="' . min(34, max(8, substr_count($f['content'], "\n") + 2)) . '" aria-label="Содержимое файла">' . e($f['content']) . '</textarea>'
            . '<div class="form-foot"><span class="muted">Перед применением настройки проверяются. При ошибке прежний файл возвращается автоматически.</span>'
            . '<button class="btn primary" type="submit">Сохранить и применить</button></div></form>';
    }
    layout('Сайт ' . $domain, 'domains', (string) ob_get_clean(), 'Настройки веб-сервера для этого сайта. <a href="?p=help#editor">Как работает редактор и откат</a>');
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

/** Можно ли выпустить или продлить отдельный сертификат сайта одной кнопкой: не общий и не wildcard. */
function site_ssl_ok(array $site): bool
{
    $shared = !empty($site['group']) && (!empty($site['shared']) || !empty($site['cert_wild']));
    return !$shared && ($site['cert'] || !empty($site['managed'])) && empty($site['wildcard']);
}

/** То же по имени сайта: проверка для действия, которое вызывает владелец сайта. */
function site_ssl_self(string $domain): bool
{
    foreach (helper_json(['sites'])['data'] ?? [] as $x) {
        if ($x['domain'] === $domain) {
            return site_ssl_ok($x);
        }
    }
    return false;
}

/**
 * Действия владельца сайта на странице его сайта: FTP-аккаунты. Каждое проверяет, что речь о его сайте:
 * помощник с правами root доверяет панели, поэтому граница проходит здесь.
 */
function site_owner_post(string $domain, array $site): ?array
{
    $op = (string) form_post();
    if ($op === '') { // страницу просто открыли
        return null;
    }
    if ($op === '!csrf') {
        return [1, 'Сессия устарела, обновите страницу'];
    }
    if (!can_site() || !in_array($domain, my_sites(), true)) {
        return [1, 'У вашей роли нет прав на это действие.'];
    }
    $mine = array_column(site_ftp_accounts($site), 'login');
    $login = strtolower(trim((string) ($_POST['login'] ?? '')));
    if ($op === 'ftp_add') {
        $r = helper(['ftp-add'], (string) json_encode(['login' => $login, 'password' => (string) ($_POST['password'] ?? ''), 'domain' => $domain]));
    } elseif ($op === 'ftp_passwd' && in_array($login, $mine, true)) {
        $r = helper(['ftp-passwd'], (string) json_encode(['login' => $login, 'password' => (string) ($_POST['password'] ?? '')]));
    } elseif ($op === 'ftp_delete' && in_array($login, $mine, true)) {
        $r = helper(['ftp-delete', $login]);
    } else {
        return [1, 'Этот FTP-аккаунт не относится к вашему сайту.'];
    }
    audit('Владелец сайта: ' . $op, $domain . ' ' . $login, $r[0] === 0);
    return $r;
}

/** FTP-аккаунты, которые смотрят в каталог этого сайта. Пустой список и null в server — FTP на сервере не настроен. */
function site_ftp_accounts(array $site, ?array &$info = null): array
{
    $info = helper_json(['ftp-info'])['data'] ?? [];
    $root = !empty($site['root']) ? rtrim((string) $site['root'], '/') : '';
    foreach ($info['sites'] ?? [] as $x) { // каталог берём таким, каким его видит помощник: с раскрытыми ссылками аккаунт создаётся именно в нём
        if ($x['domain'] === $site['domain']) {
            $root = rtrim((string) (realpath((string) $x['root']) ?: $x['root']), '/');
        }
    }
    return $root === '' ? [] : array_values(array_filter((array) ($info['accounts'] ?? []), function ($a) use ($root) {
        return rtrim((string) $a['home'], '/') === $root;
    }));
}

/**
 * Кнопка «Удалить сайт» в карточке сайта. Сайт, созданный в панели, удаляется как раньше.
 * Сайт, созданный не в панели, убирается из nginx с сохранением настроек: его можно вернуть.
 * Если убрать кнопкой нельзя (сайт описан в общем файле, вместе с чужими сайтами), вместо кнопки — объяснение.
 */
function site_delete_btn(array $site): string
{
    $domain = (string) $site['domain'];
    if (!empty($site['managed'])) {
        return action_btn('danger', 'site_delete', $domain, 'Удалить сайт', 'Удалить сайт ' . $domain,
            'Сайт будет отключён и убран из nginx. Файлы сайта останутся на сервере, их можно удалить вручную.', '?p=domains');
    }
    $chk = helper_json(['site-remove-check', $domain])['data'] ?? [];
    if (!empty($chk['blocker'])) {
        return '<details class="site-nodel"><summary>Почему нет кнопки «Удалить сайт»</summary><p>' . e((string) $chk['blocker']) . '</p></details>';
    }
    $with = (array) ($chk['with'] ?? []);
    return action_btn('danger', 'site_delete', $domain, 'Удалить сайт', 'Удалить сайт ' . $domain,
        'Сайт перестанет открываться: его настройки будут убраны из nginx.'
        . ($with ? ' Вместе с ним перестанет открываться ' . implode(', ', $with) . ': это тот же файл настроек.' : '')
        . ' Файлы сайта, базы данных, почта и сертификат останутся на месте. Настройки сохранятся, сайт можно вернуть: «Сайты» → «Удалённые сайты».', '?p=domains');
}

/** Сайты, убранные кнопкой «Удалить сайт»: вернуть на место или стереть сохранённые настройки. */
function sites_removed_block(): string
{
    $list = helper_json(['sites-removed'])['data'] ?? [];
    if (!$list) {
        return '';
    }
    $h = '<section class="panel" id="removed"><h2>Удалённые сайты</h2><p class="muted">Эти сайты убраны из nginx и не открываются, но их настройки сохранены. '
        . '«Вернуть» ставит настройки на прежнее место. Каталоги сайтов, базы данных и почта не тронуты.</p><div class="rm-list">';
    foreach ($list as $x) {
        $d = (string) $x['domain'];
        $h .= '<div class="rm-item"><div class="rm-who"><b>' . e($d) . '</b>' . (!empty($x['with']) ? '<span class="muted">и ' . e(implode(', ', (array) $x['with'])) . '</span>' : '') . '</div>'
            . '<div class="rm-meta"><span>удалён ' . e(date('d.m.Y H:i', (int) $x['at'])) . '</span><span class="mono">' . e((string) ($x['root'] ?? '')) . '</span></div><div class="rm-acts">'
            . action_btn('primary', 'site_restore', $d, 'Вернуть', 'Вернуть сайт ' . $d, 'Настройки сайта вернутся на прежнее место, nginx их проверит и перечитает. Если проверка не пройдёт, ничего не изменится.')
            . action_btn('danger', 'site_purge', $d, 'Стереть настройки', 'Стереть настройки ' . $d, 'Сохранённые настройки сайта будут стёрты, вернуть сайт кнопкой станет нельзя. Каталог сайта, базы данных и почта останутся на сервере.')
            . '</div></div>';
    }
    return $h . '</div></section>';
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
    $result = can_site() ? site_owner_post($domain, $site) : null;
    echo form_result($result);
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
        if (site_ssl_ok($site)) { // свой сертификат владелец сайта выпускает и продлевает сам
            echo action_btn('', 'ssl_issue', $domain, $site['cert'] ? 'Продлить SSL' : 'Включить SSL', 'Сертификат для ' . $domain, 'Будет запрошен бесплатный сертификат Let\'s Encrypt для ' . $domain
                . '. Домен должен уже указывать на этот сервер. Обычно это занимает до минуты.');
        }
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
        if (empty($site['managed']) && can('admin')) { // сайт создан не в панели: его можно перевести под её управление
            echo '<a class="btn" href="?p=adopt&amp;d=' . e(rawurlencode((string) $site['domain'])) . '">Перевести под управление панели</a> ';
        }
        echo site_delete_btn($site);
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

    // Журналы сайта: последние строки по запросу, чтобы страница не читала их при каждом открытии
    $kind = ($_GET['log'] ?? '') === 'error' ? 'error' : (($_GET['log'] ?? '') === 'access' ? 'access' : '');
    echo '<section class="panel" id="log"><div class="toolbar"><h2 class="grow">Журналы сайта</h2>'
        . '<a class="btn' . ($kind === 'access' ? ' primary' : '') . '" href="?p=site&amp;d=' . $q . '&amp;log=access#log">Посещения</a>'
        . '<a class="btn' . ($kind === 'error' ? ' primary' : '') . '" href="?p=site&amp;d=' . $q . '&amp;log=error#log">Ошибки</a></div>';
    if ($kind === '') {
        echo '<p class="muted">Последние 200 строк журнала: кто заходил на сайт и какие ошибки отдавал сервер. Пригодится, когда сайт «не открывается» или показывает ошибку 500.</p>';
    } else {
        $lg = helper_json(['site-log', $domain, $kind, can('viewer') ? '' : 'strict']);
        $d = $lg['data'] ?? [];
        if (isset($lg['error'])) {
            echo '<p class="alert">' . nl2br(e($lg['error'])) . '</p>';
        } elseif (($d['note'] ?? '') !== '') {
            echo '<p class="muted">' . e((string) $d['note']) . '</p>';
        } elseif (trim((string) ($d['text'] ?? '')) === '') {
            echo '<p class="muted">Журнал пуст: ' . ($kind === 'error' ? 'ошибок не было.' : 'посещений ещё не было.') . '</p>';
        } else {
            echo '<p class="muted">' . ($kind === 'error' ? 'Ошибки' : 'Посещения') . ', последние строки. Свежие внизу. Обновлён ' . date('d.m.Y H:i', (int) $d['time']) . ', размер ' . e(fmt_bytes((float) $d['size'])) . '.</p>'
                . '<pre class="code site-log" tabindex="0">' . e((string) $d['text']) . '</pre>'
                . ($kind === 'error' ? '<p class="explain">' . ai_explain_btn('В журнале ошибок сайта ' . $domain . " такие последние строки:\n\n" . implode("\n", array_slice(explode("\n", trim((string) $d['text'])), -12))
                    . "\n\nОбъясни простыми словами, что они значат, есть ли среди них важные и что сделать.", 'Объяснить ошибки с ИИ') . '</p>' : '');
        }
    }
    echo '</section>';

    if (can_site()) {
        // Резервные копии файлов этого сайта
        $name = 'site-' . $domain . '.tar.gz';
        $bk = helper_json(['backups']);
        echo '<section class="panel" id="backup"><div class="toolbar"><h2 class="grow">Резервные копии файлов</h2>'
            . (!empty($site['root']) ? action_btn('primary', 'site_backup', $domain, 'Создать копию сейчас', 'Копия файлов сайта', 'Панель упакует все файлы сайта ' . $domain . ' в один архив. Для большого сайта это занимает несколько минут: не закрывайте окно.') : '') . '</div>';
        $rows = '';
        foreach ($bk['data']['sets'] ?? [] as $set) {
            foreach ($set['files'] as $f) {
                if ($f['name'] === $name && $set['done']) {
                    $rows .= '<tr><td>' . date('d.m.Y H:i', (int) $set['time']) . '</td><td>' . e(fmt_bytes((float) $f['size'])) . '</td><td class="right"><a class="btn" href="?p=bdownload&amp;id=' . e($set['id']) . '&amp;f=' . e(rawurlencode($f['name'])) . '">Скачать</a></td></tr>';
                }
            }
        }
        echo ($rows !== '' ? '<table><thead><tr><th>Когда</th><th>Размер</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table>' : '<p class="muted">Копий этого сайта пока нет.</p>')
            . '<p class="muted">Копии лежат на этом же сервере и со временем удаляются: важные скачивайте к себе. Чтобы вернуть файлы, скачайте архив, распакуйте у себя и загрузите нужное через «Файлы». '
            . 'Базу данных выгружайте отдельно: «Базы данных» → «Экспорт».</p></section>';

        // FTP-аккаунты этого сайта
        $acc = site_ftp_accounts($site, $ftp);
        echo '<section class="panel" id="ftp"><h2>FTP-доступ к файлам</h2>';
        if (($ftp['server'] ?? null) !== 'proftpd' || empty($ftp['confd'])) {
            echo '<p class="muted">FTP на этом сервере не настроен. Файлы загружайте через кнопку «Файлы» вверху страницы или попросите администратора включить FTP.</p>';
        } else {
            echo '<p class="muted">Аккаунт видит только каталог этого сайта. Адрес для подключения: <span class="mono">' . e($domain) . '</span>, порт 21. В программе включайте шифрование (FTPS), если она его умеет.</p>';
            $hid = csrf_field();
            if ($acc) {
                echo '<table><thead><tr><th>Логин</th><th>Новый пароль</th><th></th></tr></thead><tbody>';
                foreach ($acc as $a) {
                    echo '<tr><td><b>' . e($a['login']) . '</b></td><td><form method="post" action="?p=site&amp;d=' . $q . '#ftp" class="inline" style="margin:0" autocomplete="off">' . $hid
                        . '<input type="hidden" name="op" value="ftp_passwd"><input type="hidden" name="login" value="' . e($a['login']) . '"><input name="password" type="password" minlength="10" required aria-label="Новый пароль" placeholder="не короче 10 символов" autocomplete="new-password" style="width:220px">'
                        . '<button class="btn" type="submit">Сменить пароль</button></form></td><td class="right"><form method="post" action="?p=site&amp;d=' . $q . '#ftp" style="margin:0" data-confirm="Удалить FTP-аккаунт ' . e($a['login']) . '? Файлы сайта останутся на месте.">'
                        . $hid . '<input type="hidden" name="op" value="ftp_delete"><input type="hidden" name="login" value="' . e($a['login']) . '"><button class="btn danger" type="submit">Удалить</button></form></td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '<details' . ($acc ? '' : ' open') . ' style="margin-top:14px"><summary class="btn">Создать FTP-аккаунт</summary><form class="form" method="post" action="?p=site&amp;d=' . $q . '#ftp" autocomplete="off" style="margin-top:16px">' . $hid
                . '<input type="hidden" name="op" value="ftp_add"><div class="inline"><label>Логин<input name="login" required pattern="[a-z][a-z0-9_\-]{2,31}" placeholder="например, mysite_ftp"></label>'
                . '<label>Пароль<input name="password" type="password" required minlength="10" autocomplete="new-password" placeholder="не короче 10 символов"></label></div>'
                . '<div class="row"><button class="btn primary" type="submit">Создать аккаунт</button></div></form></details>';
        }
        echo '</section>';
    }
    layout($domain, 'domains', (string) ob_get_clean());
}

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

/* ---------- DNS ---------- */

function dns_lookup(string $domain): array
{
    $pick = function (int $type, string $key) use ($domain): array {
        $out = [];
        foreach (@dns_get_record($domain, $type) ?: [] as $r) {
            if (isset($r[$key])) {
                $out[] = (string) $r[$key];
            }
        }
        sort($out);
        return $out;
    };
    $spf = false;
    foreach ($pick(DNS_TXT, 'txt') as $t) {
        $spf = $spf || stripos($t, 'v=spf1') === 0;
    }
    $dmarc = false;
    foreach (@dns_get_record('_dmarc.' . $domain, DNS_TXT) ?: [] as $r) {
        $dmarc = $dmarc || stripos((string) ($r['txt'] ?? ''), 'v=DMARC1') === 0;
    }
    return ['a' => $pick(DNS_A, 'ip'), 'ns' => $pick(DNS_NS, 'target'), 'mx' => $pick(DNS_MX, 'target'), 'spf' => $spf, 'dmarc' => $dmarc];
}

function page_dns(): void
{
    $sites = helper_json(['sites']);
    ob_start();
    if (isset($sites['error'])) {
        echo '<p class="alert">' . nl2br(e($sites['error'])) . '</p>';
        layout('DNS', 'dns', (string) ob_get_clean());
        return;
    }
    $file = cfg()['data_dir'] . '/cache-dns.json';
    if (isset($_GET['refresh'])) {
        @unlink($file);
    }
    $data = (is_file($file) && time() - filemtime($file) < 900) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($data)) {
        @set_time_limit(180);
        session_write_close();
        $data = [];
        foreach ($sites['data'] as $s) {
            $data[$s['domain']] = dns_lookup($s['domain']);
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }
    $count = [];
    foreach ($data as $r) {
        foreach ($r['a'] as $ip) {
            $count[$ip] = ($count[$ip] ?? 0) + 1;
        }
    }
    arsort($count);
    $main = (string) (array_key_first($count) ?? '');
    echo '<div class="toolbar"><span class="muted grow">Проверено: ' . date('d.m.Y H:i', is_file($file) ? (int) filemtime($file) : time())
        . ($main !== '' ? '. Основной адрес ваших доменов: <b>' . e($main) . '</b>' : '') . '</span><a class="btn" href="?p=dns&amp;refresh=1">Проверить заново</a></div>';
    echo '<section class="panel"><table><thead><tr><th>Домен</th><th>Адрес (A)</th><th>Серверы имён</th><th>Почта (MX)</th><th>SPF</th><th>DMARC</th></tr></thead><tbody>';
    foreach ($data as $domain => $r) {
        if (!$r['a']) {
            $st = '<span class="badge bad">Не найден</span>';
        } elseif ($main !== '' && !in_array($main, $r['a'], true)) {
            $st = '<span class="mono">' . e(implode(', ', $r['a'])) . '</span> <span class="badge warn">Другой адрес</span>';
        } else {
            $st = '<span class="mono">' . e(implode(', ', $r['a'])) . '</span>';
        }
        $yn = function (bool $v, bool $need): string {
            return $v ? '<span class="badge ok">Есть</span>' : ($need ? '<span class="badge warn">Нет</span>' : '<span class="muted">—</span>');
        };
        echo '<tr><td><b>' . e($domain) . '</b></td><td>' . $st . '</td><td class="mono">' . e(implode(', ', array_slice($r['ns'], 0, 2)) ?: '—') . '</td><td class="mono">'
            . e(implode(', ', array_slice($r['mx'], 0, 2)) ?: '—') . '</td><td>' . $yn($r['spf'], (bool) $r['mx']) . '</td><td>' . $yn($r['dmarc'], (bool) $r['mx']) . '</td></tr>';
    }
    echo '</tbody></table></section>';
    layout('DNS', 'dns', (string) ob_get_clean(), 'Как ваши домены видны из интернета. Сами записи меняются у регистратора домена, панель их проверяет. <a href="?p=help#dnshelp">Что означают столбцы</a>');
}
