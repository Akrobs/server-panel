<?php
/**
 * Лицензия. Ключ ничего не блокирует: без ключа или после отзыва сайты и управление ими работают.
 * Ключ открывает то, что автор отнёс к лицензии (см. файл POLICY в репозитории), и подтверждает право
 * на коммерческое использование. К dewiar.pro панель обращается, только если ключ введён.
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

/** Спрашивает у центра, действует ли ключ. Если центр недоступен, прежний ответ остаётся в силе. */
function license_check(bool $force = false): array
{
    $l = license_state();
    if ($l['key'] === '' || (!$force && time() - (int) $l['checked'] < 43200)) {
        return $l;
    }
    $hub = hub_url();
    $r = $hub !== '' ? http_json($hub . 'api.php?a=license', ['key' => $l['key'], 'install' => install_id(), 'version' => DSP_VERSION], 8) : null;
    $l['checked'] = time();
    if (is_array($r) && !empty($r['ok']) && isset($r['status'])) {
        $l['status'] = (string) $r['status'];
        $l['owner'] = (string) ($r['owner'] ?? '');
        $l['expires'] = (string) ($r['expires'] ?? '');
        $l['error'] = '';
    } else {
        $l['error'] = 'Центр лицензий не ответил, действует прежний ответ.';
    }
    license_save($l);
    return $l;
}

function license_ok(): bool
{
    return license_state()['status'] === 'active';
}

/** Что доступно без ключа. Решает автор панели: файл POLICY в репозитории, читается вместе с проверкой версии. */
function license_policy(): array
{
    $default = ['ai' => false, 'alerts' => false, 'updates' => true];
    $f = cfg()['data_dir'] . '/cache-policy.json';
    if (!is_file($f) || time() - filemtime($f) > 21600) {
        $ctx = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true]]);
        $raw = isset(cfg()['policy']) ? json_encode(cfg()['policy']) : @file_get_contents('https://raw.githubusercontent.com/dwr-git/dewiar-server-panel/main/POLICY', false, $ctx);
        $p = json_decode((string) $raw, true);
        if (is_array($p) && is_array($p['free'] ?? null)) {
            @file_put_contents($f, json_encode($p));
        } else {
            @touch($f); // GitHub недоступен: остаёмся на прежних правилах
        }
    }
    $p = json_decode((string) @file_get_contents($f), true);
    if (!is_array($p)) {
        $p = json_decode((string) @file_get_contents(__DIR__ . '/../POLICY'), true);
    }
    return (is_array($p['free'] ?? null) ? array_map('boolval', $p['free']) : []) + $default;
}

function feature_allowed(string $name): bool
{
    return license_ok() || !empty(license_policy()[$name]);
}

/** Блок «Лицензия» в настройках и на страницах, закрытых без ключа. */
function license_block(string $back): string
{
    $l = license_state();
    $names = ['active' => ['ok', 'Действует'], 'revoked' => ['bad', 'Заблокирована'], 'paused' => ['warn', 'Приостановлена'], 'pending' => ['warn', 'Ждёт одобрения'], 'expired' => ['warn', 'Срок истёк'], 'unknown' => ['bad', 'Ключ не найден']];
    $form = function (string $op, string $inner) use ($back): string {
        return '<form class="form" method="post" action="' . $back . '" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="' . $op . '">' . $inner . '</form>';
    };
    $keyForm = $form('license_key', '<div class="inline-form"><label>Ключ лицензии <input name="license_key" class="mono" placeholder="DWR-XXXXX-XXXXX-XXXXX-XXXXX" style="width:310px" required></label>'
        . '<button class="btn" type="submit">Проверить ключ</button></div>');
    $h = '<section class="panel" id="license"><h2>Лицензия</h2>';
    if ($l['key'] === '') {
        $h .= '<p><span class="badge none">Без лицензии</span> Сайты и управление ими работают без неё. Лицензия открывает ИИ-помощника и оповещения в Telegram и нужна тем, кто оказывает на базе панели услуги другим.</p>'
            . $form('license_request', '<div class="inline"><label>Кто вы<input name="name" required minlength="2" maxlength="120" placeholder="Имя или название организации"></label>'
                . '<label>Как с вами связаться<input name="contact" required minlength="4" maxlength="160" placeholder="почта или Telegram"></label></div>'
                . '<div class="inline"><label>Для чего панель<select name="purpose"><option value="own">Для своих сайтов</option><option value="clients">Оказываю услуги клиентам</option></select></label>'
                . '<label style="flex:2">Комментарий <span class="muted">необязательно</span><input name="comment" maxlength="500" placeholder="сколько сайтов, чем занимаетесь"></label></div>'
                . '<div class="form-foot"><span class="muted">Заявка уйдёт автору панели на dewiar.pro вместе с версией панели и случайным номером установки. Обычно лицензия выдаётся сразу.</span>'
                . '<button class="btn primary" type="submit">Получить лицензию</button></div>')
            . '<details><summary class="muted" style="cursor:pointer">У меня уже есть ключ</summary>' . $keyForm . '</details>';
    } else {
        $st = $names[$l['status']] ?? ['warn', 'Ещё не проверена'];
        $h .= '<p><span class="badge ' . $st[0] . '">' . $st[1] . '</span> ' . ($l['owner'] !== '' ? 'Владелец: <b>' . e($l['owner']) . '</b> · ' : '')
            . ($l['status'] === 'active' ? ($l['expires'] !== '' ? 'до ' . e(date('d.m.Y', (int) strtotime($l['expires']))) : 'бессрочно') . ' · ' : '')
            . 'ключ <span class="mono">' . e($l['key']) . '</span></p>'
            . ($l['status'] === 'pending' ? '<p>Заявка отправлена и ждёт одобрения автора. Панель проверит ответ сама; можно проверить и сейчас.</p>' : '')
            . (in_array($l['status'], ['revoked', 'paused'], true) ? '<p>Сайты и управление ими продолжают работать. По вопросам лицензии напишите автору: <a href="https://dewiar.pro" target="_blank" rel="noopener">dewiar.pro</a>.</p>' : '')
            . (!empty($l['error']) ? '<p class="muted">' . e($l['error']) . '</p>' : '')
            . '<div class="inline-form">' . $form('license_recheck', '<button class="btn" type="submit">Проверить сейчас</button>')
            . $form('license_off', '<button class="btn" type="submit">Убрать ключ из панели</button>') . '</div>'
            . '<details><summary class="muted" style="cursor:pointer">Ввести другой ключ</summary>' . $keyForm . '</details>';
    }
    return $h . '<p class="muted">Ключ ничего не блокирует: без него, после приостановки или если dewiar.pro недоступен, сайты и управление ими работают. '
        . 'Панель с ключом раз в сутки спрашивает у dewiar.pro, действует ли он, и передаёт версию панели и случайный номер установки. <a href="?p=help#license">Условия лицензии</a></p></section>';
}

/** Обработка форм блока «Лицензия». Возвращает [код, текст] или null. */
function license_post(?string $op): ?array
{
    if (!in_array($op, ['license_key', 'license_off', 'license_request', 'license_recheck'], true)) {
        return null;
    }
    $say = function (array $l): array {
        $text = ['active' => 'Лицензия действует' . ($l['owner'] !== '' ? ". Владелец: {$l['owner']}." : '.'), 'revoked' => 'Эта лицензия заблокирована. Обратитесь к автору панели.',
            'paused' => 'Эта лицензия приостановлена. Обратитесь к автору панели.', 'pending' => 'Заявка принята и ждёт одобрения автора. Панель проверит ответ сама.',
            'expired' => 'Срок действия этой лицензии истёк.', 'unknown' => 'Такого ключа нет. Проверьте, что он скопирован целиком.'][$l['status']] ?? 'Ответ центра не распознан.';
        return [in_array($l['status'], ['active', 'pending'], true) ? 0 : 1, $text];
    };
    if ($op === 'license_off') {
        @unlink(license_file());
        return [0, 'Ключ убран из панели.'];
    }
    if ($op === 'license_recheck') {
        $l = license_check(true);
        return !empty($l['error']) ? [1, 'Центр лицензий сейчас не отвечает. Прежний ответ остаётся в силе.'] : $say($l);
    }
    if ($op === 'license_request') {
        $hub = hub_url();
        $r = $hub !== '' ? http_json($hub . 'api.php?a=license_request', ['name' => trim((string) ($_POST['name'] ?? '')), 'contact' => trim((string) ($_POST['contact'] ?? '')),
            'purpose' => (string) ($_POST['purpose'] ?? 'own'), 'comment' => trim((string) ($_POST['comment'] ?? '')), 'install' => install_id(), 'version' => DSP_VERSION], 15) : null;
        if (!is_array($r)) {
            return [1, 'Центр лицензий не ответил. Проверьте, что сервер выходит в интернет, и повторите позже.'];
        }
        if (empty($r['ok']) || empty($r['key'])) {
            return [1, 'Заявка не принята: ' . (string) ($r['error'] ?? 'ошибка')];
        }
        $l = ['key' => (string) $r['key'], 'status' => (string) $r['status'], 'owner' => (string) ($r['owner'] ?? ''), 'expires' => (string) ($r['expires'] ?? ''), 'checked' => time(), 'error' => ''];
        license_save($l);
        return $say($l);
    }
    $key = strtoupper(trim((string) ($_POST['license_key'] ?? '')));
    if (!preg_match('/^DWR(-[A-Z2-9]{5}){4}$/', $key)) {
        return [1, 'Ключ выглядит так: DWR-XXXXX-XXXXX-XXXXX-XXXXX. Скопируйте его целиком.'];
    }
    license_save(['key' => $key, 'status' => '', 'owner' => '', 'expires' => '', 'checked' => 0]);
    $l = license_check(true);
    return !empty($l['error']) ? [1, 'Ключ сохранён, но центр лицензий сейчас не отвечает. Панель повторит проверку сама.'] : $say($l);
}
