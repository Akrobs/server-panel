<?php
declare(strict_types=1);

/**
 * Страницы: настройки панели и пользователи.
 */

/* ---------- Настройки панели ---------- */

/** Блок «Скорость панели»: какие страницы открывались дольше 3 секунд и что именно их задержало. */
function perf_block(): string
{
    $names = ['session' => 'ожидание другого запроса', 'hub-request' => 'связь с dewiar.pro', 'github' => 'запрос к GitHub', 'sites' => 'чтение настроек сайтов',
        'security' => 'проверка обновлений системы', 'sec-audit' => 'проверка защиты сервера', 'sec-status' => 'проверка защиты сервера', 'panel-update-check' => 'проверка новой версии панели',
        'analytics' => 'разбор журналов посещений', 'sitecheck' => 'история доступности', 'mail' => 'почтовая очередь', 'overview' => 'сбор показателей сервера', 'services' => 'состояние служб'];
    $rows = perf_read(15);
    $h = '<section class="panel" id="speed"><h2>Скорость панели</h2>';
    if (!$rows) {
        return $h . '<p class="muted">За последние две недели ни одна страница не открывалась дольше 3 секунд.</p></section>';
    }
    $titles = [];
    foreach (nav_groups() as $grp) {
        foreach ($grp[3] as $id => $name) {
            $titles[$id] = $grp[0] === $name ? $name : $grp[0] . ' → ' . $name;
        }
    }
    $h .= '<p class="muted">Страницы, которые открывались дольше 3 секунд, и на что ушло время. Если панель тормозит, приложите этот список к сообщению об ошибке: он попадает в диагностику сам.</p>'
        . '<table><thead><tr><th>Когда</th><th>Страница</th><th>Сколько</th><th>На что ушло время</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $parts = [];
        $known = 0.0;
        foreach ((array) $r[4] as $x) {
            $parts[] = e($names[$x[0]] ?? 'помощник: ' . $x[0]) . ' — <b>' . number_format((float) $x[1], 1, ',', ' ') . ' с</b>';
            $known += (float) $x[1];
        }
        if ((float) $r[3] - $known >= 1) {
            $parts[] = 'остальное — ' . number_format((float) $r[3] - $known, 1, ',', ' ') . ' с';
        }
        $h .= '<tr><td style="white-space:nowrap">' . date('d.m H:i', (int) $r[0]) . '</td><td>' . e($titles[(string) $r[1]] ?? (string) $r[1]) . '</td><td style="white-space:nowrap"><b>' . number_format((float) $r[3], 1, ',', ' ') . ' с</b></td><td>'
            . implode('<br>', $parts) . '</td></tr>';
    }
    return $h . '</tbody></table><form method="post" action="?p=settings#speed" style="margin-top:14px">' . csrf_field() . '<input type="hidden" name="op" value="perf_clear"><button class="btn" type="submit">Очистить список</button></form></section>';
}

function page_settings(): void
{
    $result = null;
    $op = form_post();
    $me = current_user();
    $base = ['totp' => $me['totp']];
    $admin = can('admin');
    if (in_array($op, ['domain_set', 'domain_off'], true) && !$admin) {
        $op = null;
    }
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'perf_clear' && can('admin')) {
        @unlink(perf_file());
        $result = [0, 'Журнал медленных страниц очищен.'];
    } elseif (strpos((string) $op, 'license_') === 0 && can('admin')) {
        $result = license_post($op);
    } elseif ($op === 'domain_set') {
        @set_time_limit(600);
        $result = helper(['panel-domain-set', trim((string) ($_POST['domain'] ?? ''))]);
    } elseif ($op === 'domain_off') {
        $result = helper(['panel-domain-off']);
    } elseif ($op === 'totp_start') {
        $_SESSION['totp_new'] = base32_secret();
    } elseif ($op === 'totp_enable') {
        $secret = (string) ($_SESSION['totp_new'] ?? '');
        if ($secret === '' || !totp_verify($secret, (string) ($_POST['code'] ?? ''))) {
            $result = [1, 'Код не подошёл. Проверьте, что ключ введён в приложение без ошибок и время на телефоне установлено автоматически.'];
        } else {
            $result = helper(['user-totp', $me['login']], $secret);
            if ($result[0] === 0) {
                unset($_SESSION['totp_new']);
                $base['totp'] = $secret;
            }
        }
    } elseif ($op === 'totp_off') {
        if (empty($base['totp']) || !totp_verify((string) $base['totp'], (string) ($_POST['code'] ?? ''))) {
            $result = [1, 'Для отключения введите действующий код из приложения.'];
        } else {
            $result = helper(['user-totp', $me['login']], '');
            if ($result[0] === 0) {
                unset($base['totp']);
            }
        }
    }
    $info = helper_json(['panel-info']);
    $domain = (string) ($info['data']['domain'] ?? '');
    $listen = (string) ($info['data']['listen'] ?? '');
    $self = (string) ($info['data']['https'] ?? ''); // HTTPS по адресу сервера со своим сертификатом
    ob_start();
    echo form_result($result);

    if ($admin) {
    $pu = helper_json_cached(['panel-update-check'], 21600);
    $latest = $pu['data']['latest'] ?? null;
    echo '<section class="panel" id="update"><h2>Обновление панели</h2>';
    if (!$latest) {
        echo '<p>Установлена версия <b>' . e(DSP_VERSION) . '</b>. <span class="muted">Узнать последнюю версию не удалось: нет доступа к github.com.</span></p>';
    } elseif (version_compare($latest, DSP_VERSION, '>')) {
        echo '<p>Установлена версия <b>' . e(DSP_VERSION) . '</b>, доступна <b>' . e($latest) . '</b> <span class="badge warn">Есть обновление</span></p>';
    } else {
        echo '<p>Установлена версия <b>' . e(DSP_VERSION) . '</b> <span class="badge ok">Последняя</span> <a href="?p=settings&amp;news=1">Что нового</a></p>';
    }
    $newer = $latest && version_compare($latest, DSP_VERSION, '>');
    $updText = 'Панель загрузит последнюю версию и перезапустится. Сайты не затрагиваются, логин, пароль и настройки сохраняются. Страница обновится сама, когда всё будет готово.';
    if (!feature_allowed('updates')) {
        echo '<p class="muted">Обновления входят в лицензию. Введите ключ ниже, в блоке «Лицензия».</p>';
        $newer = false;
    }
    echo '<p>' . ($newer ? action_btn('primary', 'panel_update', '', 'Обновить панель до ' . $latest, 'Обновление панели', $updText) . ' ' : '')
        . action_btn('', 'panel_check', '', 'Проверить наличие обновлений', 'Проверить обновления панели', 'Панель узнает номер последней версии. Ничего не устанавливается.')
        . '</p><p class="muted">Панель сама проверяет новые версии раз в 6 часов и пишет о них на главной странице. Терминал для обновления не нужен.</p>'
        . ($newer ? '' : '<details><summary class="muted" style="cursor:pointer">Панель работает со сбоями?</summary><p style="margin-top:12px">'
            . action_btn('', 'panel_update', '', 'Установить текущую версию заново', 'Переустановка панели', $updText) . '</p></details>') . '</section>';

    echo license_block('?p=settings');

    echo '<section class="panel" id="domain"><h2>Адрес панели</h2>';
    if ($domain !== '') {
        echo '<p>Панель открывается по адресу <a href="https://' . e($domain) . '"><b>https://' . e($domain) . '</b></a> <span class="badge ok">HTTPS включён</span></p>'
            . '<p class="muted">' . ($self !== '' ? 'По адресу сервера панель тоже открывается с шифрованием: https://' . e($self) . '.' : 'Внутри вашей сети продолжает работать и прежний адрес: http://' . e($listen) . '.') . ' Сертификат продлевается автоматически.</p>'
            . '<form method="post" action="?p=settings">' . csrf_field() . '<input type="hidden" name="op" value="domain_off"><button class="btn danger" type="submit">Отключить доступ по домену</button></form>';
    } elseif ($self !== '') {
        echo '<p>Панель открывается по адресу <b>https://' . e($self) . '</b> <span class="badge ok">Соединение зашифровано</span></p>'
            . '<p class="muted">Сертификат свой, не заверенный: браузер предупреждает о нём при первом входе. Чтобы убедиться, что это ваш сервер, сравните отпечаток сертификата в браузере с этим:</p>'
            . '<pre class="code">' . e((string) ($info['data']['fingerprint'] ?? '')) . '</pre>'
            . '<p class="muted">Предупреждение исчезнет, когда вы подключите свой домен: панель получит для него заверенный сертификат.</p>'
            . '<form method="post" action="?p=settings" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="domain_set">'
            . '<label>Домен для панели <input name="domain" required placeholder="panel.example.com" style="width:300px"></label><button class="btn primary" type="submit">Подключить домен</button></form>';
    } else {
        echo '<p>Сейчас панель открывается по адресу <b>http://' . e($listen) . '</b> <span class="badge warn">Без шифрования</span></p>'
            . '<p class="muted">Чтобы открывать её по своему имени с HTTPS: создайте у регистратора A-запись на внешний адрес сервера, подождите 5–30 минут и введите имя ниже. Панель сама получит сертификат.</p>'
            . '<form method="post" action="?p=settings" class="inline">' . csrf_field() . '<input type="hidden" name="op" value="domain_set">'
            . '<label>Домен для панели <input name="domain" required placeholder="panel.example.com" style="width:300px"></label><button class="btn primary" type="submit">Подключить и включить HTTPS</button></form>'
            . '<p class="muted">Займёт до минуты. Если что-то не получится, настройки вернутся к прежним.</p>'
            . '<p class="muted">Домена нет? Соединение можно зашифровать и без него, своим сертификатом: выполните на сервере команду <span class="mono">dewiar-panel https-on</span>. <a href="?p=help#https-self">Что это даёт</a></p>';
    }
    echo '</section>';

    } // конец блоков администратора

    $theme = ui_theme();
    echo '<section class="panel" id="look"><h2>Оформление</h2><form method="post" action="?p=theme" class="seg theme-seg">' . csrf_field() . '<input type="hidden" name="back" value="?p=settings#look">';
    foreach (THEMES as $id => $label) {
        echo '<button type="submit" name="theme" value="' . $id . '"' . ($id === $theme ? ' class="on" aria-pressed="true"' : ' aria-pressed="false"') . '>' . e($label) . '</button>';
    }
    echo '</form><p class="muted">Выбор запоминается для вашего логина и действует на всех ваших устройствах. «Как в системе» — панель повторяет тему, выбранную на вашем компьютере или телефоне. '
        . 'Переключить тему можно и кнопкой внизу бокового меню.</p></section>';

    echo '<section class="panel" id="totp"><h2>Двухфакторный вход для ' . e($me['login']) . '</h2>';
    if (!empty($base['totp'])) {
        echo '<p>При входе запрашивается код из приложения. <span class="badge ok">Включён</span></p>'
            . '<form method="post" action="?p=settings#totp" class="inline" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="totp_off">'
            . '<label>Код из приложения <input name="code" inputmode="numeric" required placeholder="6 цифр" style="width:140px"></label><button class="btn danger" type="submit">Выключить</button></form>'
            . '<p class="muted">Если телефон потерян: в терминале сервера выполните <span class="mono">dewiar-panel 2fa-off</span></p>';
    } elseif (!empty($_SESSION['totp_new'])) {
        $sec = (string) $_SESSION['totp_new'];
        echo '<ol class="steps"><li>Откройте на телефоне приложение для кодов: Google Authenticator, Яндекс Ключ, Aegis или похожее.</li>'
            . '<li>Выберите «Добавить аккаунт», затем «Ввести ключ вручную». Название — любое, например Dewiar Panel. Тип — по времени.</li>'
            . '<li>Введите ключ:<div class="secret">' . e(implode(' ', str_split($sec, 4))) . '</div></li>'
            . '<li>Введите сюда шесть цифр, которые покажет приложение:</li></ol>'
            . '<form method="post" action="?p=settings#totp" class="inline" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="totp_enable">'
            . '<label>Код из приложения <input name="code" inputmode="numeric" required autofocus placeholder="6 цифр" style="width:140px"></label><button class="btn primary" type="submit">Подтвердить и включить</button></form>';
    } else {
        echo '<p>Сейчас для входа достаточно пароля. <span class="badge ' . ($domain !== '' ? 'bad' : 'warn') . '">Выключен</span></p>'
            . '<p class="muted">С двухфакторным входом, кроме пароля, нужен код из приложения на телефоне. Украденного пароля для входа будет недостаточно.'
            . ($domain !== '' ? ' <b>Панель доступна из интернета, включите его.</b>' : '') . '</p>'
            . '<form method="post" action="?p=settings#totp">' . csrf_field() . '<input type="hidden" name="op" value="totp_start"><button class="btn primary" type="submit">Настроить двухфакторный вход</button></form>';
    }
    echo '</section>';

    if (!$admin) {
        layout('Настройки', 'settings', (string) ob_get_clean(), 'Защита вашего входа в панель.');
        return;
    }
    echo perf_block();

    echo '<section class="panel" id="audit"><h2>Журнал действий</h2>';
    $log = audit_read(100);
    if (!$log) {
        echo '<p class="muted">Записей пока нет.</p>';
    } else {
        echo '<div class="scroll-x"><table><thead><tr><th>Когда</th><th>Кто</th><th>Откуда</th><th>Действие</th><th>Итог</th></tr></thead><tbody>';
        foreach ($log as $r) {
            echo '<tr><td>' . date('d.m.Y H:i', (int) $r[0]) . '</td><td>' . e($r[1]) . '</td><td class="mono">' . e($r[2]) . '</td><td>' . e($r[3]) . ($r[4] !== '' ? ' <span class="muted">' . e($r[4]) . '</span>' : '') . '</td><td>'
                . ($r[5] === null ? '<span class="muted">—</span>' : ($r[5] ? '<span class="badge ok">Выполнено</span>' : '<span class="badge bad">Ошибка</span>')) . '</td></tr>';
        }
        echo '</tbody></table></div><p class="muted" style="margin-top:12px">Показаны последние 100 записей.</p>';
    }
    echo '</section>';
    layout('Настройки', 'settings', (string) ob_get_clean(), 'Адрес панели, защита входа и журнал действий. <a href="?p=help#access">Подробнее</a>');
}

/* ---------- Пользователи ---------- */

/** Роли в том порядке и с теми словами, в которых их выбирают на странице «Пользователи». */
const ROLE_HINTS = [
    'site' => 'Для знакомых и клиентов. Видит только назначенные ему сайты: файлы, базы данных, журналы, копии, сертификат и FTP. Сервер и чужие сайты закрыты.',
    'manager' => 'Помощник по сайтам. Все сайты, сертификаты, приложения, Git, FTP, базы, копии и почта. Без безопасности, служб и настроек панели.',
    'viewer' => 'Только смотрит: состояние сервера, сайты, аналитика. Ничего изменить не может.',
    'admin' => 'Может всё, включая безопасность, службы, пользователей и обновление панели.',
];

function page_users(): void
{
    $result = null;
    $made = null; // только что созданный пользователь: его данные показываем одним блоком, чтобы передать человеку
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'save') {
        $sites = $_POST['sites'] ?? [];
        $sites = is_array($sites) ? array_map('strval', $sites) : (preg_split('/[\s,;]+/', (string) $sites, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $login = strtolower(trim((string) ($_POST['login'] ?? '')));
        $role = (string) ($_POST['role'] ?? '');
        $result = helper(['user-save'], (string) json_encode(['login' => $login, 'password' => (string) ($_POST['password'] ?? ''), 'role' => $role,
            'sites' => array_values(array_filter(array_map('strtolower', array_map('trim', $sites))))]));
        if ($result[0] === 0 && !empty($_POST['new'])) {
            $made = ['login' => $login, 'password' => (string) ($_POST['password'] ?? ''), 'role' => $role];
        }
    }
    $sitesAll = array_column(helper_json_cached(['sites'], 300)['data'] ?? [], 'domain');
    ob_start();
    echo form_result($result);
    if ($made) {
        $url = (is_https() ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? '');
        echo '<section class="panel user-made"><h2>Передайте эти данные человеку</h2><pre class="code">Адрес панели: ' . e($url) . "\nЛогин: " . e($made['login']) . "\nПароль: " . e($made['password']) . '</pre>'
            . '<p class="muted">Пароль показан один раз: панель хранит только его отпечаток. Человек сможет сменить пароль сам в «Настройках» и там же включить двухфакторный вход.'
            . ($made['role'] === 'site' ? ' После входа он увидит только свои сайты.' : '') . '</p></section>';
    }
    echo howto_block('access', !$made && count(users_all()) < 2);

    $sitePick = function (array $cur, bool $show) use ($sitesAll): string {
        $h = '<div class="pick-sites" data-role-sites' . ($show ? '' : ' hidden') . '><span class="pick-title">Сайты этого человека</span>';
        foreach ($sitesAll as $d) {
            $h .= '<label class="check"><input type="checkbox" name="sites[]" value="' . e((string) $d) . '"' . (in_array($d, $cur, true) ? ' checked' : '') . '> ' . e((string) $d) . '</label>';
        }
        return $h . ($sitesAll ? '' : '<span class="muted">Сайтов на сервере пока нет: сначала создайте сайт.</span>') . '</div>';
    };
    $pass = function (string $ph, bool $required): string {
        return '<span class="pass-row"><input name="password" type="password" minlength="10" autocomplete="new-password" placeholder="' . $ph . '"' . ($required ? ' required' : '') . '>'
            . '<button class="btn" type="button" data-gen-pass title="Панель придумает надёжный пароль и покажет его">Придумать</button></span>';
    };

    // Новый пользователь: сначала кто это, потом какие сайты, потом логин и пароль
    echo '<form class="panel form wide" method="post" action="?p=users" autocomplete="off" data-user-form data-new>' . csrf_field() . '<input type="hidden" name="op" value="save"><input type="hidden" name="new" value="1">'
        . '<h2>Новый пользователь</h2><div class="step-title"><i>1</i> Кто это будет</div><div class="role-pick">';
    foreach (ROLE_HINTS as $k => $hint) {
        echo '<label class="role"><input type="radio" name="role" value="' . $k . '" required><b>' . ROLE_NAMES[$k] . '</b><span>' . $hint . '</span></label>';
    }
    echo '</div><div data-role-sites hidden><div class="step-title"><i>2</i> Какими сайтами он управляет</div></div>' . $sitePick([], false)
        . '<div class="step-title"><i data-step-last>2</i> Логин и пароль</div><div class="inline">'
        . '<label>Логин<input name="login" required pattern="[a-z][a-z0-9_.\-]{2,31}" placeholder="например, anna"><span class="muted">Латинские буквы и цифры, от 3 знаков.</span></label>'
        . '<label>Пароль' . $pass('не короче 10 символов', true) . '<span class="muted">Потом человек сменит его сам.</span></label></div>'
        . '<div class="row"><button class="btn primary" type="submit">Создать пользователя</button></div></form>';

    echo '<section class="panel"><h2>Кто имеет доступ</h2><div class="user-list">';
    foreach (users_all() as $login => $u) {
        $tfa = $u['totp'] !== '' ? '<span class="badge ok">Двухфакторный вход</span>' : '<span class="badge none">Без двухфакторного входа</span>';
        if ($u['owner']) {
            echo '<div class="user-row"><div class="user-main"><b>' . e((string) $login) . '</b><span class="badge ok">Владелец панели</span>' . $tfa . '</div>'
                . '<p class="muted">Создан при установке, может всё, удалить его нельзя. Пароль меняется на сервере: <span class="mono">sudo dewiar-panel password</span></p></div>';
            continue;
        }
        $mine = (array) ($u['sites'] ?? []);
        echo '<details class="user-row"><summary><span class="user-main"><b>' . e((string) $login) . '</b><span class="badge none">' . e(ROLE_NAMES[$u['role']] ?? $u['role']) . '</span>' . $tfa
            . ($u['role'] === 'site' ? '<span class="chips">' . implode('', array_map(function ($d) {
                return '<span>' . e((string) $d) . '</span>';
            }, $mine)) . '</span>' : '') . '</span><span class="btn">Изменить</span></summary>'
            . '<form class="form" method="post" action="?p=users" autocomplete="off" data-user-form>' . csrf_field() . '<input type="hidden" name="op" value="save"><input type="hidden" name="login" value="' . e((string) $login) . '">'
            . '<div class="inline"><label>Роль<select name="role">';
        foreach (ROLE_HINTS as $k => $hint) {
            echo '<option value="' . $k . '"' . ($k === $u['role'] ? ' selected' : '') . '>' . ROLE_NAMES[$k] . '</option>';
        }
        echo '</select></label><label>Новый пароль' . $pass('оставьте пустым, чтобы не менять', false) . '</label></div>' . $sitePick($mine, $u['role'] === 'site')
            . '<div class="row"><button class="btn primary" type="submit">Сохранить</button><span class="grow"></span>'
            . action_btn('danger', 'user_delete', (string) $login, 'Удалить пользователя', 'Удалить пользователя ' . $login, 'Пользователь ' . $login . ' потеряет доступ к панели. Сайты и файлы не затрагиваются.') . '</div></form></details>';
    }
    echo '</div></section>';
    echo '<p class="muted">Двухфакторный вход каждый включает себе сам: «Настройки» после входа под своим логином. Подробно о ролях: <a href="?p=help#users">справка</a>.</p>';
    layout('Пользователи', 'users', (string) ob_get_clean(), 'Кто имеет доступ к панели и что ему разрешено.');
}
