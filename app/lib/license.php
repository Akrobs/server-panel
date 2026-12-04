<?php
/**
 * Лицензия. Ключ ничего не блокирует: без ключа или после отзыва сайты и управление ими работают.
 * Ключ открывает то, что автор отнёс к лицензии (см. файл POLICY в репозитории), и подтверждает право
 * на коммерческое использование. Бесплатную лицензию панель получает сама при первом запуске (license_auto);
 * после отказа от лицензии она к dewiar.pro не обращается.
 */
declare(strict_types=1);

function license_file(): string
{
    return cfg()['data_dir'] . '/license.json';
}

function license_state(): array
{
    $l = json_decode((string) @file_get_contents(license_file()), true);
    return (is_array($l) ? $l : []) + ['key' => '', 'status' => '', 'owner' => '', 'expires' => '', 'checked' => 0];
}

function license_save(array $l): void
{
    @file_put_contents(license_file(), json_encode($l, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** Часовой пояс сервера: по нему автор видит страну на карте установок. Адрес сервера не передаётся и не хранится. */
function server_timezone(): string
{
    $tz = trim((string) @file_get_contents('/etc/timezone'));
    if ($tz === '' && is_link('/etc/localtime') && preg_match('~zoneinfo/(.+)$~', (string) @readlink('/etc/localtime'), $m)) {
        $tz = $m[1];
    }
    return preg_match('~^[A-Za-z_]+(/[A-Za-z0-9_+\-]+){0,2}$~', $tz) ? $tz : date_default_timezone_get();
}

/** Что панель сообщает автору: общие сведения, без имён сайтов, адресов и содержимого. */
function license_info(): array
{
    $u = helper_json_cached(['usage-info'], 21600)['data'] ?? [];
    return ['version' => DSP_VERSION, 'os' => preg_match('/^PRETTY_NAME="?([^"\n]+)/m', (string) @file_get_contents('/etc/os-release'), $m) ? $m[1] : PHP_OS,
        'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'tz' => server_timezone(), 'sites' => (int) ($u['sites'] ?? 0), 'ai' => !empty($u['ai']), 'tg' => !empty($u['tg'])]
        + (($p = partner_code()) !== '' ? ['partner' => $p] : []);
}

/** Код партнёра (хостинга, который поставил панель). Задаётся при установке переменной DEWIAR_PARTNER; обычно его нет. */
function partner_code(): string
{
    $p = trim((string) @file_get_contents('/etc/dewiar-panel/partner'));
    return preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/', $p) ? $p : '';
}

function license_off_flag(): string
{
    return cfg()['data_dir'] . '/license-off';
}

/**
 * Получение лицензии без вопросов: панель делает это сама при первом запуске, чтобы всё работало сразу.
 * Если владелец отказался от лицензии, панель к центру больше не обращается.
 */
function license_auto(int $timeout = 8): array
{
    $l = license_state();
    if ($l['key'] !== '' || is_file(license_off_flag())) {
        return $l;
    }
    $stamp = cfg()['data_dir'] . '/license-try';
    if (is_file($stamp) && time() - filemtime($stamp) < 600) { // центр недавно не ответил: не дёргаем его на каждой странице
        return $l;
    }
    @touch($stamp);
    $hub = hub_url();
    $r = $hub !== '' ? hub_call('a=license_request', ['install' => install_id(), 'info' => license_info()], $timeout) : null;
    if (is_array($r) && !empty($r['ok']) && !empty($r['key'])) {
        $l = ['key' => (string) $r['key'], 'status' => (string) $r['status'], 'owner' => (string) ($r['owner'] ?? ''), 'expires' => (string) ($r['expires'] ?? ''), 'checked' => time(), 'error' => '',
            'via' => (string) ($GLOBALS['hub_via'] ?? ''), 'auto' => true];
        license_save($l);
        @unlink($stamp);
    } else {
        @file_put_contents($stamp, (string) ($GLOBALS['http_json_error'] ?? ''));
    }
    return $l;
}

/** Раз в сутки: действует ли ключ. Заодно панель сообщает общие сведения о сервере. Если центр недоступен, прежний ответ остаётся в силе. */
function license_check(bool $force = false): array
{
    $l = license_auto();
    if ($l['key'] === '' || (!$force && (time() - (int) $l['checked'] < 43200 || hub_resting()))) {
        return $l;
    }
    $hub = hub_url();
    $r = $hub !== '' ? hub_call('a=license', ['key' => $l['key'], 'install' => install_id(), 'info' => license_info()], 8) : null;
    $l['checked'] = time();
    if (is_array($r) && !empty($r['ok']) && ($r['status'] ?? '') === 'unknown' && empty($GLOBALS['license_retry'])) {
        // Такого ключа в центре больше нет (запись удалили): получаем лицензию заново, как при первом запуске.
        $GLOBALS['license_retry'] = true;
        @unlink(license_file());
        @unlink(cfg()['data_dir'] . '/license-try');
        $new = license_auto(10);
        if ($new['key'] !== '') {
            return $new;
        }
        license_save($l);
    }
    if (is_array($r) && !empty($r['ok']) && isset($r['status'])) {
        $l['status'] = (string) $r['status'];
        $l['owner'] = (string) ($r['owner'] ?? '');
        $l['expires'] = (string) ($r['expires'] ?? '');
        $l['error'] = '';
        $l['via'] = (string) ($GLOBALS['hub_via'] ?? '');
    } else {
        $l['error'] = 'Нет связи с центром лицензий: ' . (string) ($GLOBALS['http_json_error'] ?? 'нет ответа') . '. Действует прежний ответ.';
    }
    license_save($l);
    return $l;
}

function license_ok(): bool
{
    return license_state()['status'] === 'active';
}

/**
 * Центр ещё ни разу не ответил (сервер в закрытой сети, dewiar.pro недоступен). В этом случае функции
 * работают: лицензия не должна мешать тем, у кого просто нет связи. Отказ от лицензии — другое дело.
 */
function license_unverified(): bool
{
    return license_state()['status'] === '' && !is_file(license_off_flag());
}

/** Что доступно без ключа. Решает автор панели: файл POLICY в репозитории, читается вместе с проверкой версии. */
function license_policy(): array
{
    $default = ['ai' => false, 'alerts' => false, 'updates' => true];
    $f = cfg()['data_dir'] . '/policy-cache.json'; // имя не начинается с cache-: сброс кеша после действий его не трогает
    if (!is_file($f) || time() - filemtime($f) > 21600) {
        @touch($f); // сразу отмечаем попытку: одновременные страницы не пойдут в сеть следом
        $raw = isset(cfg()['policy']) ? json_encode(cfg()['policy']) : github_raw('POLICY');
        $p = json_decode((string) $raw, true);
        if (is_array($p) && is_array($p['free'] ?? null)) {
            @file_put_contents($f, json_encode($p));
        } // иначе GitHub недоступен: остаёмся на прежних правилах
    }
    $p = json_decode((string) @file_get_contents($f), true);
    if (!is_array($p)) {
        $p = json_decode((string) @file_get_contents(__DIR__ . '/../POLICY'), true);
    }
    return (is_array($p['free'] ?? null) ? array_map('boolval', $p['free']) : []) + $default;
}

function feature_allowed(string $name): bool
{
    if (license_ok() || !empty(license_policy()[$name])) {
        return true;
    }
    license_auto(6); // лицензии ещё нет: пробуем получить её прямо сейчас
    return license_ok() || license_unverified();
}

/** Блок «Лицензия» в настройках и на страницах, закрытых без ключа. */
function license_block(string $back): string
{
    $l = license_state();
    $names = ['active' => ['ok', 'Действует'], 'revoked' => ['bad', 'Заблокирована'], 'paused' => ['warn', 'Приостановлена'], 'pending' => ['warn', 'Ждёт одобрения'], 'expired' => ['warn', 'Срок истёк'], 'unknown' => ['bad', 'Ключ не найден']];
    $form = function (string $op, string $inner, string $confirm = '') use ($back): string {
        return '<form class="form" method="post" action="' . $back . '" autocomplete="off"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field() . '<input type="hidden" name="op" value="' . $op . '">' . $inner . '</form>';
    };
    $keyForm = $form('license_key', '<div class="inline-form"><label>Ключ лицензии <input name="license_key" class="mono" placeholder="DWR-XXXXX-XXXXX-XXXXX-XXXXX" style="width:310px" required></label>'
        . '<button class="btn" type="submit">Проверить ключ</button></div>');
    $tells = 'Панель раз в сутки сообщает автору на dewiar.pro: версию панели, систему и версию PHP, часовой пояс, число сайтов, включены ли ИИ-помощник и оповещения, случайный номер установки. '
        . 'Имена сайтов, адреса и содержимое сервера не передаются.';
    $h = '<section class="panel" id="license"><h2>Лицензия</h2>';
    $hasProxy = !empty(helper_json_cached(['ai-get'], 60)['data']['has_proxy']);
    $closed = $hasProxy ? '<p class="muted">Панель пробовала связаться и напрямую, и через прокси из раздела «ИИ-помощник» → «Подключение». Проверьте, что прокси работает.</p>'
        : '<div class="proxy-box"><p><b>Сервер не видит dewiar.pro?</b> Так бывает в закрытой сети или там, где сайт заблокирован. Укажите прокси: панель будет ходить через него, когда напрямую не получается. '
            . 'Этот же прокси будет использовать ИИ-помощник.</p>' . $form('license_proxy', '<div class="inline-form"><label>Прокси <input name="proxy" class="mono" required autocomplete="off" placeholder="http://логин:пароль@адрес:порт или socks5://…" style="width:min(430px, 100%)"></label>'
            . '<button class="btn primary" type="submit">Сохранить и повторить</button></div>') . '</div>';
    if ($l['key'] === '' && license_unverified() && is_file(cfg()['data_dir'] . '/license-try')) {
        $why = trim((string) ($GLOBALS['http_json_error'] ?? @file_get_contents(cfg()['data_dir'] . '/license-try'))) ?: 'центр не ответил';
        $h .= '<p><span class="badge warn">Нет связи с dewiar.pro</span> ИИ-помощник и оповещения работают, панель повторит попытку сама.</p><p class="muted">Причина: ' . e($why) . '</p>'
            . $form('license_request', '<div><button class="btn" type="submit">Повторить сейчас</button></div>') . $closed
            . '<p class="muted">' . $tells . '</p><details><summary class="muted" style="cursor:pointer">У меня уже есть ключ</summary>' . $keyForm . '</details>';
    } elseif ($l['key'] === '') {
        $h .= '<p><span class="badge none">Без лицензии</span> Сайты и управление ими работают и так. Лицензия бесплатна для своих сайтов, выдаётся сразу и открывает ИИ-помощника и оповещения в Telegram.</p>'
            . $form('license_request', '<div><button class="btn primary" type="submit">Получить лицензию</button></div>')
            . '<p class="muted">' . $tells . '</p><details><summary class="muted" style="cursor:pointer">У меня уже есть ключ</summary>' . $keyForm . '</details>';
    } else {
        $st = $names[$l['status']] ?? ['warn', 'Не проверена: нет связи с dewiar.pro'];
        $h .= '<p><span class="badge ' . $st[0] . '">' . $st[1] . '</span> ' . ($l['owner'] !== '' ? 'Владелец: <b>' . e($l['owner']) . '</b> · ' : '')
            . ($l['status'] === 'active' ? ($l['expires'] !== '' ? 'до ' . e(date('d.m.Y', (int) strtotime($l['expires']))) : 'бессрочно') . ' · ' : '')
            . 'ключ <span class="mono">' . e($l['key']) . '</span>' . (($l['via'] ?? '') === 'proxy' ? ' · связь через прокси' : '') . '</p>'
            . (!empty($l['auto']) && $l['status'] === 'active' ? '<p class="muted">Этот ключ панель получила сама, вводить его не требовалось: для своих сайтов лицензия бесплатна и выдаётся сразу. '
                . 'Она открывает ИИ-помощника и оповещения в Telegram. Если лицензия вам не нужна, нажмите «Отказаться от лицензии» ниже.</p>' : '')
            . ($l['status'] === 'pending' ? '<p>Лицензия ждёт одобрения автора. Панель проверит ответ сама; можно проверить и сейчас.</p>' : '')
            . (in_array($l['status'], ['revoked', 'paused'], true) ? '<p>Сайты и управление ими продолжают работать. По вопросам лицензии напишите автору: <a href="https://dewiar.pro" target="_blank" rel="noopener">dewiar.pro</a>.</p>' : '')
            . ($l['status'] === '' ? '<p>ИИ-помощник и оповещения работают. Панель проверит ключ сама, как только появится связь.</p>' : '')
            . (!empty($l['error']) ? '<p class="muted">' . e($l['error']) . '</p>' . $closed : '');
        if ($l['owner'] === '' && $l['status'] !== '') {
            $h .= '<details' . (isset($_GET['hello']) ? ' open' : '') . '><summary style="cursor:pointer"><b>Представиться автору</b> <span class="muted">необязательно: автор сможет ответить вам лично и сообщить о важном</span></summary>'
                . $form('license_profile', '<div class="inline" style="margin-top:12px"><label>Кто вы<input name="name" required minlength="2" maxlength="120" placeholder="Имя или название организации"></label>'
                    . '<label>Как с вами связаться<input name="contact" maxlength="160" placeholder="почта или Telegram"></label></div>'
                    . '<div class="inline"><label>Для чего панель<select name="purpose"><option value="own">Для своих сайтов</option><option value="clients">Оказываю услуги клиентам</option></select></label>'
                    . '<label style="flex:2">Комментарий<input name="comment" maxlength="500" placeholder="чем занимаетесь, чего не хватает в панели"></label></div>'
                    . '<div><button class="btn primary" type="submit">Отправить</button></div>') . '</details>';
        }
        $h .= '<div class="inline-form">' . $form('license_recheck', '<button class="btn" type="submit">Проверить сейчас</button>')
            . $form('license_off', '<button class="btn" type="submit">Отказаться от лицензии</button>', 'Отказаться от лицензии? ИИ-помощник и оповещения в Telegram выключатся. Сайты и управление ими продолжат работать. Вернуть лицензию можно будет одной кнопкой.') . '</div>'
            . '<p class="muted">' . $tells . ' После отказа от лицензии панель к dewiar.pro не обращается.</p>'
            . '<details><summary class="muted" style="cursor:pointer">Ввести другой ключ</summary>' . $keyForm . '</details>';
    }
    return $h . '<p class="muted">Лицензия ничего не блокирует: без неё, после приостановки или если dewiar.pro недоступен, сайты и управление ими работают. <a href="?p=help#license">Условия лицензии</a></p></section>';
}

/** Обработка форм блока «Лицензия». Возвращает [код, текст] или null. */
function license_post(?string $op): ?array
{
    if (!in_array($op, ['license_key', 'license_off', 'license_request', 'license_recheck', 'license_profile', 'license_proxy'], true)) {
        return null;
    }
    $say = function (array $l): array {
        $text = ['active' => 'Лицензия действует' . ($l['owner'] !== '' ? ". Владелец: {$l['owner']}." : '.'), 'revoked' => 'Эта лицензия заблокирована. Обратитесь к автору панели.',
            'paused' => 'Эта лицензия приостановлена. Обратитесь к автору панели.', 'pending' => 'Заявка принята и ждёт одобрения автора. Панель проверит ответ сама.',
            'expired' => 'Срок действия этой лицензии истёк.', 'unknown' => 'Такого ключа нет. Проверьте, что он скопирован целиком.'][$l['status']] ?? 'Ответ центра не распознан.';
        return [in_array($l['status'], ['active', 'pending'], true) ? 0 : 1, $text];
    };
    if ($op === 'license_proxy') { // прокси для связи с центром; заодно его получает ИИ-помощник
        [$rc, $out] = helper(['proxy-save'], (string) json_encode(['proxy' => trim((string) ($_POST['proxy'] ?? '')), 'hub' => hub_url()]));
        cache_clear();
        if ($rc !== 0) {
            return [1, $out];
        }
        @unlink(cfg()['data_dir'] . '/license-try');
        $l = license_state()['key'] === '' ? license_auto(15) : license_check(true);
        return $l['key'] === '' || !empty($l['error']) ? [1, "Прокси сохранён, но связаться с dewiar.pro не удалось.\n" . (string) ($GLOBALS['http_json_error'] ?? '')] : $say($l);
    }
    if ($op === 'license_off') {
        @unlink(license_file());
        @touch(license_off_flag());
        return [0, 'Вы отказались от лицензии. Панель больше не обращается к dewiar.pro. Вернуть лицензию можно кнопкой «Получить лицензию».'];
    }
    if ($op === 'license_profile') {
        $l = license_state();
        $hub = hub_url();
        $r = $hub !== '' && $l['key'] !== '' ? hub_call('a=license_profile', ['key' => $l['key'], 'install' => install_id(), 'name' => trim((string) ($_POST['name'] ?? '')),
            'contact' => trim((string) ($_POST['contact'] ?? '')), 'purpose' => (string) ($_POST['purpose'] ?? 'own'), 'comment' => trim((string) ($_POST['comment'] ?? ''))], 12) : null;
        if (!is_array($r) || empty($r['ok'])) {
            return [1, is_array($r) ? (string) ($r['error'] ?? 'Не удалось сохранить.') : 'Центр лицензий не ответил. Повторите позже.'];
        }
        $l['owner'] = (string) $r['owner'];
        license_save($l);
        return [0, 'Спасибо! Автор панели получил ваше сообщение.'];
    }
    if ($op === 'license_recheck') {
        $l = license_check(true);
        return !empty($l['error']) ? [1, $l['error']] : $say($l);
    }
    if ($op === 'license_request') {
        @unlink(license_off_flag());
        @unlink(cfg()['data_dir'] . '/license-try');
        $l = license_auto(15);
        return $l['key'] === '' ? [1, 'Нет связи с центром лицензий: ' . (string) ($GLOBALS['http_json_error'] ?? 'нет ответа') . '. ИИ-помощник и оповещения пока работают без неё, панель повторит попытку сама.'] : $say($l);
    }
    $key = strtoupper(trim((string) ($_POST['license_key'] ?? '')));
    if (!preg_match('/^DWR(-[A-Z2-9]{5}){4}$/', $key)) {
        return [1, 'Ключ выглядит так: DWR-XXXXX-XXXXX-XXXXX-XXXXX. Скопируйте его целиком.'];
    }
    @unlink(license_off_flag());
    license_save(['key' => $key, 'status' => '', 'owner' => '', 'expires' => '', 'checked' => 0]);
    $l = license_check(true);
    return !empty($l['error']) ? [1, 'Ключ сохранён. ' . $l['error'] . ' ИИ-помощник и оповещения пока работают, панель повторит проверку сама.'] : $say($l);
}
