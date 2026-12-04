<?php
declare(strict_types=1);

/**
 * Страницы: защита сервера — оценка, уязвимости, брандмауэр, блокировки, проверка файлов.
 */

/* ---------- Безопасность ---------- */

function sec_card(string $name, string $version, string $cls, string $state, array $lines, string $buttons = ''): string
{
    $h = '<article class="card"><header><h3>' . e($name) . ' <span class="mono muted">' . e($version) . '</span></h3><span class="badge ' . $cls . '">' . e($state) . '</span></header><ul class="plain">';
    foreach ($lines as $l) {
        $h .= '<li>' . $l . '</li>';
    }
    if ($cls === 'bad' || $cls === 'warn') {
        $buttons .= ($buttons !== '' ? ' ' : '') . ai_ask_btn('На сервере установлен ' . $name . ' ' . $version . '. Панель показывает для него состояние «' . $state . '»: ' . strip_tags(implode(' ', $lines))
            . ' Проверь на сервере, используется ли он сайтами и насколько это опасно именно здесь, и предложи по шагам, что сделать: обновить, отключить или снизить риск. Менять что-либо только после моего подтверждения.');
    }
    return $h . '</ul>' . ($buttons !== '' ? '<footer>' . $buttons . '</footer>' : '') . '</article>';
}

function origin_line(array $c): string
{
    if (empty($c['pkg'])) {
        return 'Установлен не из пакета: обновляется вручную.';
    }
    $o = (string) ($c['origin'] ?? '');
    $warn = stripos($o, 'fastpanel') !== false ? ' <b>Это репозиторий FastPanel: обновлений в нём может больше не быть.</b>' : '';
    return 'Пакет <span class="mono">' . e($c['pkg']) . '</span>, источник: ' . e($o !== '' ? $o : 'не определён') . '.' . $warn;
}

function sec_tabs(string $on): string
{
    return ''; // вкладки раздела выводит общий макет
}

function page_security(): void
{
    $t = (string) ($_GET['t'] ?? '');
    if ($t === 'vuln') {
        page_security_vuln();
    } elseif ($t === 'fw') {
        page_security_fw();
    } elseif ($t === 'bans') {
        page_security_bans();
    } elseif ($t === 'iso') {
        page_security_iso();
    } else {
        page_security_check();
    }
}

/** Сколько сайтов делят пользователя с другими; сколько открытых каталогов можно закрыть кнопкой; сколько открытых у чужих сайтов. */
function iso_counts(array $iso): array
{
    $shared = 0;
    foreach ($iso['groups'] ?? [] as $g) {
        $shared += count($g['sites']);
    }
    $own = 0;
    $other = 0;
    foreach ($iso['sites'] ?? [] as $s) {
        if (!empty($s['open'])) {
            iso_fixable($s) ? $own++ : $other++;
        }
    }
    return [$shared, $own, $other];
}

/** Каталог этого сайта панель может закрыть сама: сайт создан в ней и его отдаёт nginx. */
function iso_fixable(array $s): bool
{
    return !empty($s['managed']) && in_array($s['type'] ?? '', ['php', 'static'], true);
}

function plural_ru(int $n, string $one, string $few, string $many): string
{
    $a = $n % 100;
    $b = $n % 10;
    return ($a > 10 && $a < 20) ? $many : ($b === 1 ? $one : ($b >= 2 && $b <= 4 ? $few : $many));
}

/** «Песочница PHP»: вторая ступень изоляции. PHP сайта не запускает программы и не видит общую /tmp. */
function sandbox_block(): string
{
    $r = helper_json(['sandbox-list'])['data'] ?? null;
    if (!is_array($r) || empty($r['sites'])) {
        return '';
    }
    $on = count(array_filter($r['sites'], function ($s) {
        return !empty($s['on']);
    }));
    $h = '<section class="panel" id="sandbox"><h2>Песочница PHP <span class="badge' . ($on ? ' ok' : '') . '">' . $on . ' из ' . count($r['sites']) . '</span></h2>'
        . '<p class="muted sandbox-lead">Взломав сайт через дыру в плагине, первым делом запускают на сервере свои программы: оболочку, майнер, рассылку. Песочница запрещает PHP сайта запускать программы '
        . 'и оставляет ему только собственный каталог. Обычным сайтам это не мешает. При включении панель проверяет сайт настоящим запросом до и после; если ответ стал хуже, прежние настройки возвращаются сами. '
        . '<a href="?p=help#sandbox">Что именно меняется</a></p><div class="rm-list">';
    foreach ($r['sites'] as $s) {
        $d = (string) $s['domain'];
        $h .= '<div class="rm-item"><div class="rm-who"><b><a href="?p=site&amp;d=' . e(urlencode($d)) . '">' . e($d) . '</a></b><span class="muted">PHP ' . e((string) $s['php_ver']) . '</span></div><div class="rm-meta">'
            . (!empty($s['on']) ? '<span class="badge ok">в песочнице</span>' . (!empty($s['since']) ? '<span>с ' . date('d.m.Y', (int) $s['since']) . '</span>' : '')
                : '<span class="muted">' . (!empty($s['ready']) ? 'может запускать программы' : e((string) $s['why'])) . '</span>') . '</div><div class="rm-acts">';
        if (can('admin')) {
            if (!empty($s['on'])) {
                $h .= action_btn('', 'site_sandbox_off', $d, 'Выключить', 'Выключить песочницу у ' . $d,
                    'PHP сайта снова сможет запускать программы на сервере и работать с общей /tmp. Выключайте, если сайту это действительно нужно.', '?p=security&t=iso#sandbox');
            } elseif (!empty($s['ready'])) {
                $h .= action_btn('primary', 'site_sandbox_on', $d, 'Включить', 'Включить песочницу у ' . $d,
                    'PHP сайта не сможет запускать программы на сервере и будет видеть только каталог сайта. Перестанет работать то, что вызывает программы: например, обработка картинок через ImageMagick командой '
                    . 'или плагин резервных копий, который зовёт tar. До и после панель проверит главную страницу; если ответ станет хуже, она сама вернёт прежние настройки. Остальные страницы проверьте сами.', '?p=security&t=iso#sandbox');
            }
        }
        $h .= '</div></div>';
    }
    return $h . '</div><p class="muted">Запрещённые функции: <span class="mono">' . e(implode(', ', (array) ($r['funcs'] ?? []))) . '</span>. На задания планировщика и команды из терминала (WP-CLI, Composer) песочница не действует.</p></section>';
}

/** «Изоляция сайтов»: кто с кем делит пользователя и чьи каталоги открыты соседям. Только показывает; менять — кнопкой. */
function page_security_iso(): void
{
    $r = helper_json(['iso']);
    ob_start();
    echo sec_tabs('iso');
    if (isset($r['error'])) {
        echo '<p class="alert">' . nl2br(e($r['error'])) . '</p>';
        layout('Безопасность', 'security-iso', (string) ob_get_clean());
        return;
    }
    $iso = $r['data'];
    $sites = $iso['sites'] ?? [];
    if (!$sites) {
        echo '<section class="panel"><p class="muted">Сайтов со своими файлами на этом сервере нет: проверять нечего.</p></section>';
        layout('Безопасность', 'security-iso', (string) ob_get_clean());
        return;
    }
    [$shared, $openOwn, $openOther] = iso_counts($iso);
    $inGroup = [];
    foreach ($iso['groups'] as $g) {
        foreach ($g['sites'] as $d) {
            $inGroup[$d] = true;
        }
    }
    $open = array_values(array_filter($sites, function ($s) {
        return !empty($s['open']);
    }));
    $fine = array_values(array_filter($sites, function ($s) use ($inGroup) {
        return empty($s['open']) && !isset($inGroup[$s['domain']]);
    }));
    $cls = ($shared || $openOwn) ? 'warn' : 'ok';
    echo '<section class="panel iso-sum"><div class="iso-nums">'
        . '<div><b>' . count($sites) . '</b><span>' . plural_ru(count($sites), 'сайт', 'сайта', 'сайтов') . ' со своими файлами</span></div>'
        . '<div class="' . ($shared ? 'warn' : 'ok') . '"><b>' . $shared . '</b><span>делят пользователя с другими</span></div>'
        . '<div class="' . ($open ? 'warn' : 'ok') . '"><b>' . count($open) . '</b><span>' . plural_ru(count($open), 'каталог открыт', 'каталога открыты', 'каталогов открыто') . ' соседям</span></div>'
        . '<div class="ok"><b>' . count($fine) . '</b><span>отделены полностью</span></div></div>'
        . '<p class="muted">Сайты сервера работают в одной системе и отделены друг от друга правами пользователей. Если один сайт взломают, эти права решают, доберутся ли до остальных. '
        . 'Страница только показывает картину; права меняются только кнопкой «Закрыть» и только у сайтов, созданных в панели.</p></section>';

    if ($iso['groups']) {
        echo '<section class="panel"><h2>Сайты с общим пользователем</h2><p class="muted">Файлы этих сайтов принадлежат одному пользователю системы. Между ними стены нет: '
            . 'взлом любого сайта группы открывает файлы всех остальных. Кнопкой это не исправить: чтобы развести сайты по разным пользователям, нужно менять владельцев файлов и настройки каждого сайта.</p><div class="rm-list">';
        foreach ($iso['groups'] as $g) {
            $n = count($g['sites']);
            echo '<div class="rm-item"><div class="rm-who"><b class="mono">' . e($g['user']) . '</b><span class="muted">' . $n . ' ' . plural_ru($n, 'сайт', 'сайта', 'сайтов') . '</span></div><div class="iso-chips">';
            foreach ($g['sites'] as $d) {
                echo '<a href="?p=site&amp;d=' . e(urlencode($d)) . '">' . e($d) . '</a>';
            }
            echo '</div></div>';
        }
        echo '</div></section>';
    }

    if ($open) {
        echo '<section class="panel"><h2>Каталоги, открытые соседним сайтам</h2><p class="muted">Пользователь другого сайта может прочитать файлы из этих каталогов системной командой, включая файлы с паролями от баз. '
            . 'Ограничение PHP своим каталогом здесь не помогает: на команды оно не действует.</p><div class="rm-list">';
        foreach ($open as $s) {
            $d = (string) $s['domain'];
            echo '<div class="rm-item"><div class="rm-who"><b>' . e($d) . '</b><span class="muted">пользователь ' . e($s['user']) . '</span></div><div class="rm-meta"><span class="mono">' . e($s['dir']) . '</span></div><div class="rm-acts">';
            if (iso_fixable($s)) {
                echo action_btn('primary', 'site_isolate', $d, 'Закрыть', 'Закрыть каталог сайта ' . $d,
                    'Каталог сайта станет доступен только самому сайту и веб-серверу, а временные файлы и загрузки PHP переедут из общей /tmp в свою папку. '
                    . 'До изменений панель проверит сайт настоящим запросом; если проверка не пройдёт, она ничего не тронет. После изменений проверит снова и при неудаче вернёт всё как было.');
            } else {
                echo '<span class="muted iso-note">' . (!empty($s['managed']) ? 'Сайт-прокси: приложение работает от своего пользователя, панель его каталог не закрывает.'
                    : 'Создан не в панели: права на его файлы панель не меняет.') . '</span>';
            }
            echo '</div></div>';
        }
        echo '</div></section>';
    }

    if ($fine) {
        echo '<section class="panel"><h2>Отделены полностью</h2><p class="muted">Свой пользователь, каталог закрыт от соседей.</p><div class="iso-chips">';
        foreach ($fine as $s) {
            echo '<a href="?p=site&amp;d=' . e(urlencode($s['domain'])) . '">' . e($s['domain']) . '</a>';
        }
        echo '</div></section>';
    }
    echo sandbox_block();
    layout('Безопасность', 'security-iso', (string) ob_get_clean(),
        'Насколько сайты отделены друг от друга на случай взлома одного из них. <a href="?p=help#isolation">Подробнее в справке</a>.');
}

function page_security_vuln(): void
{
    $res = helper_json(['security']);
    ob_start();
    echo sec_tabs('vuln');
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Безопасность', 'security-vuln', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    echo '<div class="cards">';

    if ($n = $d['nginx']) {
        $v = $n['version'];
        $old = version_compare($v, '1.9.5', '>=') && (version_compare($v, '1.30.7', '<') || (version_compare($v, '1.31.0', '>=') && version_compare($v, '1.31.9', '<')));
        $lines = ['Уязвимости от 18.11.2026 (NGINX2Root, главная — CVE-2026-123007 в HTTP/2). Исправлены в 1.30.7 и 1.31.9.', origin_line($n)];
        $btn = '';
        if (!$old || $n['backport']) {
            $st = ['ok', 'Исправлена'];
            $lines[] = $n['backport'] ? 'Исправление перенесено в пакет дистрибутива (есть в журнале изменений).' : 'Версия не ниже исправленной.';
        } elseif ($n['http2']) {
            $st = ['bad', 'Уязвима'];
            $lines[] = '<b>HTTP/2 включён</b>: уязвимость доступна из интернета без авторизации.';
            $btn = action_btn('primary', 'sec_http2_off', '', 'Выключить HTTP/2', 'Выключить HTTP/2 в nginx',
                'HTTP/2 будет убран из всех конфигов nginx. Сайты продолжат работать по HTTP/1.1. Прежние файлы сохраняются, при ошибке изменения отменяются.');
        } else {
            $st = ['warn', 'Риск снижен'];
            $lines[] = 'Версия старая, но HTTP/2 выключен: главная уязвимость не срабатывает. Обновите nginx при первой возможности.';
        }
        if ($n['keep_conn']) {
            $lines[] = 'В конфигурации включён <span class="mono">fastcgi_keep_conn on</span>: это условие для атаки на PHP-FPM (CVE-2026-129289). Уберите его в редакторе конфигурации.';
        }
        echo sec_card('nginx', $v, $st[0], $st[1], $lines, $btn);
    }

    if ($a = $d['apache']) {
        $v = $a['version'];
        $old = version_compare($v, '2.4.55', '>=') && version_compare($v, '2.4.71', '<');
        $lines = ['Уязвимость CVE-2026-119618 в модуле HTTP/2, исправлена в 2.4.71 от 11.11.2026. Сообщалось об атаках.', origin_line($a)];
        $btn = '';
        if (!$old || $a['backport']) {
            $st = ['ok', 'Исправлена'];
            $lines[] = $a['backport'] ? 'Исправление перенесено в пакет дистрибутива (есть в журнале изменений).' : 'Версия вне уязвимого диапазона 2.4.55–2.4.70.';
        } elseif ($a['http2']) {
            $st = ['bad', 'Уязвима'];
            $lines[] = '<b>Модуль HTTP/2 загружен.</b> Если Apache стоит за nginx и слушает только локальный адрес, снаружи он недоступен, но модуль лучше отключить.';
            $btn = action_btn('primary', 'sec_apache_http2_off', '', 'Отключить модуль HTTP/2', 'Отключить HTTP/2 в Apache',
                'Модуль http2 будет отключён, Apache перезапущен. Сайты за nginx этого не заметят.');
        } else {
            $st = ['warn', 'Риск снижен'];
            $lines[] = 'Версия старая, но модуль HTTP/2 не загружен: уязвимость не срабатывает.';
        }
        echo sec_card('Apache', $v, $st[0], $st[1], $lines, $btn);
    }

    foreach ($d['php'] as $p) {
        $v = $p['version'];
        $st = php_state($p);
        $lines = ['Выпуск исправлений от 19.11.2026: 8.2.36, 8.3.37, 8.4.28, 8.5.13. Критические ошибки в сессиях и PHP-FPM.', origin_line($p), $st[2]];
        $btn = '';
        $used = !isset($p['used']) || $p['used'];
        if (!$used && $p['unit']) {
            $btn = !empty($p['enabled'])
                ? action_btn('primary', 'sec_php_off', (string) $p['unit'], 'Отключить автозапуск', 'Отключить PHP ' . $v, 'Служба ' . $p['unit'] . ' перестанет запускаться при загрузке сервера. Сайтов на ней нет, пакет не удаляется: включить можно обратно.')
                : action_btn('', 'sec_php_on', (string) $p['unit'], 'Включить снова', 'Включить PHP ' . $v, 'Автозапуск службы ' . $p['unit'] . ' будет включён. Нужно, только если вы собираетесь перевести на эту версию сайт.');
        } elseif ($st[0] !== 'ok' && $p['upload_progress'] && $p['unit']) {
            $btn = action_btn('primary', 'sec_php_harden', (string) $p['unit'], 'Выключить upload_progress', 'Защитная настройка PHP ' . $v,
                'Панель выключит session.upload_progress.enabled для PHP ' . $v . ' и перечитает настройки службы без остановки сайтов. Отслеживание хода загрузки файлов через сессию перестанет работать; обычную загрузку файлов на сайтах это не затрагивает.');
        }
        if ($used && $st[0] !== 'ok' && $p['upload_progress']) {
            $lines[] = 'Включён <span class="mono">session.upload_progress.enabled</span>, через него работает одна из атак на сессии. Выключите в php.ini, если сайты его не используют.';
        }
        echo sec_card('PHP' . ($p['unit'] ? ' FPM' : ''), $v, $st[0], $st[1], $lines, $btn);
    }
    echo '</div>';

    echo '<p class="muted" style="margin-top:26px">Обновление самой панели находится в разделе <a href="?p=settings#update">Настройки</a>.</p>';

    echo '<section class="panel"><h2>Обновления пакетов</h2>';
    if (!$d['updates']) {
        echo '<p class="muted">На этом сервере нет apt. Обновления проверяются по SSH средствами системы (yum или dnf).</p>';
    } else {
        $u = $d['updates'];
        echo '<p>Доступно обновлений в системе: <b>' . (int) $u['total'] . '</b>, из них для веб-сервера и PHP: <b>' . count($u['web']) . '</b>. '
            . '<span class="muted">Списки пакетов обновлялись ' . ($u['checked'] ? date('d.m.Y H:i', (int) $u['checked']) : 'неизвестно когда') . '.</span></p>';
        if ($u['web']) {
            echo '<table><thead><tr><th>Пакет</th><th>Установлена</th><th>Доступна</th></tr></thead><tbody>';
            foreach ($u['web'] as $w) {
                echo '<tr><td><b>' . e($w['pkg']) . '</b></td><td class="mono">' . e($w['old']) . '</td><td class="mono">' . e($w['new']) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<p style="margin-top:16px">' . action_btn('', 'sec_refresh', '', 'Проверить обновления', 'Проверить обновления',
            'Сервер заново загрузит списки пакетов из репозиториев. Ничего не устанавливается.');
        if ($u['web']) {
            echo ' ' . action_btn('primary', 'sec_upgrade', '', 'Установить обновления веб-сервера и PHP', 'Установить обновления',
                'Будут обновлены только пакеты nginx, Apache, PHP и OpenSSL из таблицы. Файлы конфигурации сохраняются. Службы перезапустятся, сайты могут быть недоступны несколько секунд. Перед обновлением сделайте дампы баз.');
        }
        echo '</p>';
    }
    echo '</section><p class="muted">Сведения об уязвимостях актуальны на 24.11.2026 и обновляются вместе с панелью.</p>';
    layout('Безопасность', 'security-vuln', (string) ob_get_clean(), 'Версии nginx, Apache и PHP, сверка с ноябрьскими исправлениями 2026 года и доступные обновления. <a href="?p=help#vuln">Что означают состояния и кнопки</a>');
}

/* ---------- Безопасность: проверка защиты ---------- */

/** Пункты проверки: [состояние, заголовок, пояснение, кнопка или ссылка (HTML), метка]. */
function sec_checks(array $a, array $vuln, array $iso = []): array
{
    $c = [];
    [$vb, $vw] = $vuln ? security_counts($vuln) : [0, 0];
    $c[] = [$vb ? 'bad' : ($vw ? 'warn' : 'ok'), 'Уязвимости nginx, Apache и PHP',
        $vb ? "Уязвимых компонентов: $vb. Обновите их или примените защитные меры." : ($vw ? "Компонентов, требующих проверки: $vw." : 'Известных уязвимостей в установленных версиях нет.'),
        ($vb || $vw) ? '<a class="btn" href="?p=security&amp;t=vuln">Посмотреть</a>' : '', 'vuln'];
    $c[] = [$a['sec_updates'] > 0 ? 'bad' : 'ok', 'Обновления безопасности системы',
        $a['sec_updates'] > 0 ? 'Ждут установки: ' . (int) $a['sec_updates'] . '. В них исправления известных уязвимостей.' : 'Все обновления безопасности установлены.',
        $a['sec_updates'] > 0 ? '<a class="btn" href="?p=security&amp;t=vuln">К обновлениям</a>' : '', 'upd'];
    $c[] = [$a['autoupd'] ? 'ok' : 'warn', 'Автоустановка обновлений безопасности',
        $a['autoupd'] ? 'Система сама ставит исправления безопасности раз в сутки.' : 'Выключена: исправления появляются на сервере только когда вы ставите их вручную.',
        (!$a['autoupd'] && $a['apt']) ? action_btn('primary', 'sec_autoupd_on', '', 'Включить', 'Включить автоустановку', 'Система будет сама ставить обновления безопасности раз в сутки. Обычные обновления останутся ручными.') : '', 'auto'];
    $risky = $a['plan']['close'];
    $fwOn = $a['fw']['active'];
    $c[] = [$fwOn ? 'ok' : ($risky ? 'bad' : 'warn'), 'Файрвол',
        $fwOn ? 'Включён: снаружи доступны только разрешённые порты.' : 'Выключен: снаружи доступен любой порт, который слушает сервер.',
        $fwOn ? '' : '<a class="btn primary" href="?p=security&amp;t=fw">Настроить</a>', 'fw'];
    if ($risky) {
        $names = implode(', ', array_map(function ($p) {
            return $p['name'] . ' (' . $p['port'] . ')';
        }, $risky));
        $c[] = [$fwOn ? 'ok' : 'bad', 'Базы данных не видны снаружи',
            $fwOn ? "Файрвол закрывает: $names." : "Принимают подключения с любых адресов: $names. Базам данных доступ из интернета не нужен, их подбирают и взламывают в первую очередь.",
            $fwOn ? '' : '<a class="btn" href="?p=security&amp;t=fw">Закрыть файрволом</a>', 'db'];
    }
    $fails = (int) $a['ssh_fail']['count'];
    $cs = $a['cs'] ?? ['active' => false, 'bouncer' => false]; // CrowdSec засчитывается наравне с fail2ban
    $bansLink = '<a class="btn" href="?p=security&amp;t=bans">Блокировки</a>';
    if ($a['f2b']['active']) {
        $c[] = ['ok', 'Защита от подбора паролей', 'fail2ban работает: адреса, подбирающие пароль, блокируются.', $bansLink, 'f2b'];
    } elseif ($cs['active'] && $cs['bouncer']) {
        $c[] = ['ok', 'Защита от подбора паролей', 'CrowdSec работает: адреса, подбирающие пароль, блокируются.', $bansLink, 'f2b'];
    } elseif ($cs['active']) {
        $c[] = ['warn', 'Защита от подбора паролей', 'CrowdSec замечает атаки, но его блокировщик (служба crowdsec-firewall-bouncer) не запущен: адреса не блокируются. За сутки неудачных попыток входа по SSH: ' . $fails . '.', $bansLink, 'f2b'];
    } else {
        $c[] = [$fails > 100 ? 'bad' : 'warn', 'Защита от подбора паролей', 'Не установлена. За сутки неудачных попыток входа по SSH: ' . $fails . '.',
            $a['apt'] ? action_btn('primary', 'sec_f2b_on', '', 'Включить', 'Включить защиту от подбора', 'Будет установлен fail2ban. После 5 неудачных попыток входа по SSH за 10 минут адрес блокируется на час.') : '', 'f2b'];
    }
    if ($a['ssh']['installed']) {
        $rootPw = $a['ssh']['root'] === 'yes' && $a['ssh']['password'] !== 'no';
        $c[] = [$rootPw ? 'warn' : 'ok', 'Вход root по SSH',
            $rootPw ? 'Разрешён вход root по паролю: это главная цель подбора. Создайте ключ SSH и укажите в /etc/ssh/sshd_config строку PermitRootLogin prohibit-password, затем выполните systemctl reload ssh. Сначала убедитесь, что вход по ключу работает.'
                : 'Вход root по паролю запрещён' . ($a['ssh']['root'] === 'no' ? ' полностью.' : ', допускается только по ключу.'), '', 'sshroot'];
        $c[] = [$a['ssh']['password'] === 'no' ? 'ok' : 'none', 'Вход по SSH только по ключам',
            $a['ssh']['password'] === 'no' ? 'Парольный вход выключен, подобрать пароль невозможно.' : 'Парольный вход разрешён. Это допустимо при включённой защите от подбора, но ключи надёжнее.', '', 'sshpw'];
    }
    if ($a['uid0'] || $a['nopass']) {
        $c[] = ['bad', 'Подозрительные учётные записи',
            ($a['uid0'] ? 'Права администратора, кроме root, имеют: ' . implode(', ', $a['uid0']) . '. ' : '') . ($a['nopass'] ? 'Без пароля: ' . implode(', ', $a['nopass']) . '. ' : '') . 'Если вы не создавали их сами, сервер мог быть взломан.', '', 'users'];
    } else {
        $c[] = ['ok', 'Учётные записи', 'Лишних администраторов и записей без пароля нет.', '', 'users'];
    }
    $c[] = [$a['reboot'] ? 'warn' : 'ok', 'Перезагрузка после обновлений',
        $a['reboot'] ? 'Установлено обновление ядра или системных библиотек. Оно начнёт действовать после перезагрузки сервера.' : 'Не требуется.',
        $a['reboot'] ? '<a class="btn" href="?p=services">К перезагрузке</a>' : '', 'reboot'];
    if (!empty($iso['sites'])) { // насколько сайты отделены друг от друга
        [$shared, $openOwn, $openOther] = iso_counts($iso);
        $more = '<a class="btn" href="?p=security&amp;t=iso">Подробнее</a>';
        if ($shared || $openOwn) {
            $c[] = ['warn', 'Сайты отделены друг от друга',
                ($shared ? 'Одного пользователя системы делят ' . $shared . ' ' . plural_ru($shared, 'сайт', 'сайта', 'сайтов') . ': взлом одного открывает файлы остальных. ' : '')
                . ($openOwn ? 'Каталог открыт соседним сайтам: ' . $openOwn . ' ' . plural_ru($openOwn, 'сайт', 'сайта', 'сайтов') . ', это закрывается кнопкой.' : ''), $more, 'iso'];
        } elseif ($openOther) {
            $c[] = ['none', 'Сайты отделены друг от друга', 'У каждого сайта свой пользователь. Каталоги ' . $openOther . ' ' . plural_ru($openOther, 'сайта', 'сайтов', 'сайтов')
                . ', созданных не в панели, открыты на чтение соседям.', $more, 'iso'];
        } else {
            $c[] = ['ok', 'Сайты отделены друг от друга', 'У каждого сайта свой пользователь, каталоги закрыты от соседей.', '', 'iso'];
        }
    }
    if ($a['panel_https']) {
        $c[] = [$a['panel_2fa'] ? 'ok' : 'bad', 'Вход в панель', $a['panel_2fa'] ? 'Панель работает по HTTPS, включён двухфакторный вход.' : 'Панель доступна из интернета, но защищена только паролем.',
            $a['panel_2fa'] ? '' : '<a class="btn primary" href="?p=settings#totp">Включить 2FA</a>', 'panel'];
    } else {
        $c[] = [$a['panel_2fa'] ? 'ok' : 'none', 'Вход в панель', $a['panel_2fa'] ? 'Включён двухфакторный вход.' : 'Панель открывается по HTTP и рассчитана на локальную сеть. Для доступа из интернета подключите домен с HTTPS и двухфакторный вход.',
            $a['panel_2fa'] ? '' : '<a class="btn" href="?p=settings">Настройки</a>', 'panel'];
    }
    return $c;
}

function page_security_check(): void
{
    $aud = helper_json(['sec-audit']);
    $vuln = helper_json_cached(['security'], 600);
    ob_start();
    echo sec_tabs('');
    if (isset($aud['error'])) {
        echo '<p class="alert">' . nl2br(e($aud['error'])) . '</p>';
        layout('Безопасность', 'security', (string) ob_get_clean());
        return;
    }
    $a = $aud['data'];
    $checks = sec_checks($a, $vuln['data'] ?? [], helper_json_cached(['iso'], 120)['data'] ?? []);
    $cnt = ['ok' => 0, 'warn' => 0, 'bad' => 0, 'none' => 0];
    foreach ($checks as $ch) {
        $cnt[$ch[0]]++;
    }
    $scored = $cnt['ok'] + $cnt['warn'] + $cnt['bad'];
    $ratio = $scored ? ($cnt['ok'] + 0.5 * $cnt['warn']) / $scored : 0;
    $pct = (int) round($ratio * 100);
    $cls = $cnt['bad'] ? 'bad' : ($cnt['warn'] ? 'warn' : 'ok');
    $verdict = $cnt['bad'] ? 'Есть серьёзные пробелы' : ($cnt['warn'] ? 'Защита неполная' : 'Сервер защищён');
    $len = 2 * M_PI * 52;
    echo '<section class="panel score"><svg viewBox="0 0 130 130" aria-hidden="true"><circle class="track" cx="65" cy="65" r="52"/><circle class="arc ' . $cls . '" cx="65" cy="65" r="52" stroke-dasharray="'
        . round($len * $ratio, 1) . ' ' . round($len, 1) . '" transform="rotate(-90 65 65)"/><text x="65" y="73" text-anchor="middle">' . $pct . '</text></svg>'
        . '<div><h2>' . $verdict . '</h2><p>Оценка защиты: <b>' . $pct . ' из 100</b>. В порядке: <b>' . $cnt['ok'] . '</b>, стоит улучшить: <b>' . $cnt['warn'] . '</b>, требует действий: <b>' . $cnt['bad'] . '</b>.</p>'
        . '<p class="muted">Панель проверяет обновления, файрвол, открытые порты, защиту от подбора паролей, вход по SSH и учётные записи. Начните с пунктов, отмеченных красным.</p></div></section>';
    $order = ['bad' => 0, 'warn' => 1, 'none' => 2, 'ok' => 3];
    usort($checks, function ($x, $y) use ($order) {
        return $order[$x[0]] <=> $order[$y[0]];
    });
    $labels = ['ok' => 'В порядке', 'warn' => 'Стоит улучшить', 'bad' => 'Требует действий', 'none' => 'К сведению'];
    echo '<section class="panel"><ul class="checks">';
    foreach ($checks as $ch) {
        echo '<li><span class="badge ' . $ch[0] . '">' . $labels[$ch[0]] . '</span><div><b>' . e($ch[1]) . '</b><p>' . e($ch[2]) . '</p></div><div class="check-act">' . $ch[3] . (in_array($ch[0], ['bad', 'warn'], true) ? ' ' . ai_ask_btn('Проверка защиты в панели показывает пункт «' . $ch[1] . '»: ' . $ch[2]
            . ' Проверь на сервере, как обстоят дела на самом деле, объясни простыми словами, чем это грозит, и предложи по шагам, как исправить. Менять что-либо только после моего подтверждения.') : '') . '</div></li>';
    }
    echo '</ul></section>';
    $f = $a['ssh_fail'];
    echo '<section class="panel"><h2>Попытки подбора пароля по SSH за сутки: ' . number_format((float) $f['count'], 0, ',', ' ') . '</h2>';
    if ($f['top']) {
        echo '<table class="bars"><tbody>';
        $max = max(1, max(array_column($f['top'], 1)));
        foreach ($f['top'] as $r) {
            echo '<tr><td class="mono">' . e($r[0]) . '</td><td class="num">' . (int) $r[1] . '</td><td class="barcell"><div class="sizebar wide"><i style="width:' . max(2, (int) round($r[1] / $max * 100)) . '%"></i></div></td></tr>';
        }
        echo '</tbody></table><p class="muted" style="margin-top:12px">Такие попытки идут на любой сервер в интернете. Опасны они только при слабом пароле и без защиты от подбора.</p>';
    } else {
        echo '<p class="muted">Попыток не зафиксировано.</p>';
    }
    echo '</section>';
    layout('Безопасность', 'security', (string) ob_get_clean(), 'Насколько сервер защищён и что стоит сделать в первую очередь. <a href="?p=help#protect">Что проверяется</a>');
}

function page_security_fw(): void
{
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'allow') {
        $result = helper(['sec-fw-allow', preg_replace('/\s+/', '', (string) ($_POST['port'] ?? '')) . '/' . (($_POST['proto'] ?? '') === 'udp' ? 'udp' : 'tcp')]);
    }
    $aud = helper_json(['sec-audit']);
    ob_start();
    echo sec_tabs('fw') . form_result($result);
    if (isset($aud['error'])) {
        echo '<p class="alert">' . nl2br(e($aud['error'])) . '</p>';
        layout('Безопасность', 'security-fw', (string) ob_get_clean());
        return;
    }
    $a = $aud['data'];
    $fw = $a['fw'];
    $fmt = function (array $ps): string {
        return implode(', ', array_map(function ($p) {
            return $p['port'] . '/' . $p['proto'] . ($p['proc'] !== '' ? ' (' . $p['proc'] . ')' : '');
        }, $ps));
    };
    if ($fw['active'] && $fw['pending']) {
        echo '<section class="panel advice warn"><h2>Подтвердите, что всё работает</h2><p>Файрвол включён. Проверьте, что сайты открываются и вы по-прежнему подключаетесь по SSH. Если не подтвердить в течение 3 минут, файрвол выключится сам.</p><p>'
            . action_btn('primary', 'sec_fw_confirm', '', 'Подтвердить, всё работает', 'Оставить файрвол включённым', 'Автоматическое выключение будет отменено, файрвол останется включённым.') . '</p></section>';
    }
    echo '<section class="panel"><h2>Файрвол <span class="badge ' . ($fw['active'] ? 'ok">Включён' : 'warn">Выключен') . '</span></h2>';
    if (!$fw['active']) {
        if (!$fw['tool'] && !$a['apt']) {
            echo '<p>На этом сервере не найден ufw, и панель не может установить его сама. Установите ufw средствами системы и обновите страницу.</p>';
        } else {
            echo '<p>При включении панель оставит открытыми порты, которые сейчас используются, и закроет всё остальное.</p><dl class="plan"><dt>Останутся открыты</dt><dd class="mono">' . e($fmt($a['plan']['allow'])) . '</dd>';
            if ($a['plan']['close']) {
                echo '<dt>Будут закрыты снаружи</dt><dd class="mono">' . e(implode(', ', array_map(function ($p) {
                    return $p['port'] . ' (' . $p['name'] . ')';
                }, $a['plan']['close']))) . '</dd>';
            }
            echo '</dl><p>' . action_btn('primary', 'sec_fw_on', '', 'Включить файрвол', 'Включить файрвол', 'Панель откроет используемые порты и закроет остальные. После включения у вас будет 3 минуты, чтобы подтвердить, что всё работает. Без подтверждения файрвол выключится сам, доступ к серверу вы не потеряете.')
                . '</p><p class="muted">Сайты на самом сервере продолжат обращаться к базам данных: закрывается только доступ снаружи.</p>';
        }
    } else {
        echo '<table><thead><tr><th>Порт или служба</th><th>Правило</th><th>Откуда</th><th></th></tr></thead><tbody>';
        foreach ($fw['rules'] as $r) {
            $simple = preg_match('~^\d{1,5}/(tcp|udp)$~', $r['to']) && $r['action'] === 'ALLOW' && stripos($r['from'], 'Anywhere') === 0 && strpos($r['from'], 'v6') === false;
            echo '<tr><td class="mono">' . e($r['to']) . '</td><td><span class="badge ' . ($r['action'] === 'ALLOW' ? 'ok">Разрешён' : 'none">Закрыт') . '</span></td><td>' . e(str_replace('Anywhere', 'отовсюду', $r['from'])) . '</td><td class="right">'
                . ($simple ? action_btn('', 'sec_fw_delete', $r['to'], 'Закрыть', 'Закрыть порт ' . $r['to'], 'Разрешение для порта ' . $r['to'] . ' будет удалено, снаружи он станет недоступен.') : '') . '</td></tr>';
        }
        echo '</tbody></table><form method="post" action="?p=security&amp;t=fw" class="inline" style="margin-top:18px">' . csrf_field() . '<input type="hidden" name="op" value="allow">'
            . '<label>Открыть порт <input name="port" inputmode="numeric" pattern="[0-9]{1,5}" required placeholder="8080" style="width:110px"></label><label>Протокол <select name="proto"><option>tcp</option><option>udp</option></select></label>'
            . '<button class="btn primary" type="submit">Открыть</button></form><p>'
            . action_btn('danger', 'sec_fw_off', '', 'Выключить файрвол', 'Выключить файрвол', 'Все порты сервера снова станут доступны снаружи. Правила сохранятся и вернутся при включении.') . '</p>';
    }
    echo '</section><section class="panel"><h2>Что сервер слушает</h2><table><thead><tr><th>Порт</th><th>Программа</th><th>Принимает с</th><th>Оценка</th></tr></thead><tbody>';
    foreach ($a['ports'] as $p) {
        $risk = $p['proto'] === 'tcp' && in_array($p['port'], [3306, 5432, 6379, 11211, 27017, 9200, 2375, 5984], true);
        echo '<tr><td class="mono">' . (int) $p['port'] . '/' . e($p['proto']) . '</td><td>' . e($p['proc'] !== '' ? $p['proc'] : '—') . '</td><td>' . e($p['addr']) . '</td><td>'
            . ($risk ? ($fw['active'] ? '<span class="badge ok">Закрыт файрволом</span>' : '<span class="badge bad">Не должен быть открыт</span> ' . ai_ask_btn('На сервере порт ' . (int) $p['port'] . ' (' . $p['proc'] . ') принимает подключения с адреса «' . $p['addr'] . '», файрвол выключен. Проверь, действительно ли он доступен не только самому серверу, кому он нужен, и предложи, как закрыть его безопасно: настройкой самой программы или файрволом. Менять что-либо только после моего подтверждения.', 'small')) : '<span class="muted">обычный</span>') . '</td></tr>';
    }
    echo '</tbody></table><p class="muted" style="margin-top:12px">Показаны порты, доступные не только самому серверу. Если сервер стоит за роутером, снаружи видны лишь те из них, что проброшены на роутере.</p></section>';
    layout('Безопасность', 'security-fw', (string) ob_get_clean(), 'Файрвол закрывает снаружи всё, кроме нужных портов. <a href="?p=help#protect">Как это работает и чем страхуется</a>');
}

function page_security_bans(): void
{
    $aud = helper_json(['sec-audit']);
    ob_start();
    echo sec_tabs('bans');
    if (isset($aud['error'])) {
        echo '<p class="alert">' . nl2br(e($aud['error'])) . '</p>';
        layout('Безопасность', 'security-bans', (string) ob_get_clean());
        return;
    }
    $f = $aud['data']['f2b'];
    $cs = $aud['data']['cs'] ?? ['active' => false, 'bouncer' => false, 'bans' => [], 'count' => 0];
    if ($cs['active']) { // защиту ведёт CrowdSec: показываем его блокировки, fail2ban поверх не предлагаем
        echo '<section class="panel"><h2>CrowdSec <span class="badge ' . ($cs['bouncer'] ? 'ok">Защищает' : 'warn">Не блокирует') . '</span></h2>'
            . ($cs['bouncer'] ? '<p>CrowdSec следит за журналами и блокирует адреса, с которых подбирают пароли или ищут уязвимости. Заблокировано им на этом сервере сейчас: <b>' . (int) $cs['count'] . '</b>. Адреса из общего списка CrowdSec сюда не входят.</p>'
                : '<p class="alert">CrowdSec замечает атаки, но служба <span class="mono">crowdsec-firewall-bouncer</span> не запущена, поэтому адреса не блокируются. Запустите её в разделе <a href="?p=services">«Службы»</a> или поставьте пакет <span class="mono">crowdsec-firewall-bouncer-nftables</span> (для iptables: <span class="mono">-iptables</span>).</p>');
        if ($cs['bans']) {
            echo '<table><thead><tr><th>Адрес</th><th>За что</th><th>Осталось</th><th></th></tr></thead><tbody>';
            foreach ($cs['bans'] as $x) {
                $single = filter_var($x['ip'], FILTER_VALIDATE_IP) !== false; // подсети снимаются в самом CrowdSec
                echo '<tr><td class="mono">' . e($x['ip']) . '</td><td class="mono muted">' . e($x['why']) . '</td><td class="muted">' . e($x['left']) . '</td><td class="right">'
                    . ($single ? action_btn('', 'sec_cs_unban', $x['ip'], 'Разблокировать', 'Разблокировать ' . $x['ip'], 'Адрес ' . $x['ip'] . ' снова сможет подключаться к серверу.') : '') . '</td></tr>';
            }
            echo '</tbody></table>';
        } elseif ($cs['bouncer']) {
            echo '<p class="muted">Заблокированных адресов сейчас нет.</p>';
        }
        echo '</section>';
    }
    if (!$f['active'] && $cs['active']) {
        echo '<p class="muted">fail2ban на этом сервере не нужен: защиту от подбора паролей ведёт CrowdSec. Два механизма блокировки сразу дублировали бы правила файрвола.</p>';
    } elseif (!$f['active']) {
        echo '<section class="panel"><h2>Защита от подбора паролей <span class="badge warn">' . ($f['installed'] ? 'Остановлена' : 'Не установлена') . '</span></h2>'
            . '<p>fail2ban следит за журналом входов и на час блокирует адрес, с которого 5 раз подряд ввели неверный пароль SSH.</p><p>'
            . ($aud['data']['apt'] ? action_btn('primary', 'sec_f2b_on', '', 'Включить защиту', 'Включить защиту от подбора', 'Будет установлен и запущен fail2ban с защитой входа по SSH.') : 'Установите пакет fail2ban средствами системы.') . '</p></section>';
    } else {
        foreach ($f['jails'] as $j) {
            echo '<section class="panel"><h2>' . e($j['name'] === 'sshd' ? 'Вход по SSH' : $j['name']) . ' <span class="badge ok">Защищён</span></h2><p>Заблокировано сейчас: <b>' . (int) $j['banned'] . '</b>, всего за время работы: <b>' . (int) $j['total'] . '</b>.</p>';
            if ($j['ips']) {
                echo '<table><tbody>';
                foreach ($j['ips'] as $ip) {
                    echo '<tr><td class="mono">' . e($ip) . '</td><td class="right">' . action_btn('', 'sec_f2b_unban', $ip, 'Разблокировать', 'Разблокировать ' . $ip, 'Адрес ' . $ip . ' снова сможет подключаться к серверу.') . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="muted">Заблокированных адресов сейчас нет.</p>';
            }
            echo '</section>';
        }
        echo '<p class="muted">Если вы сами несколько раз ошиблись паролем и не можете подключиться по SSH, найдите здесь свой адрес и разблокируйте его.</p>';
    }
    layout('Безопасность', 'security-bans', (string) ob_get_clean(), 'Адреса, заблокированные за подбор пароля. <a href="?p=help#protect">Подробнее</a>');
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
