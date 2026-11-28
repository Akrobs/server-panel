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
    $default = ['ai' => false, 'updates' => true];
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
    $names = ['active' => ['ok', 'Действует'], 'revoked' => ['bad', 'Отозвана'], 'expired' => ['warn', 'Срок истёк'], 'unknown' => ['bad', 'Ключ не найден']];
    $h = '<section class="panel" id="license"><h2>Лицензия</h2>';
    if ($l['key'] === '') {
        $h .= '<p><span class="badge none">Без ключа</span> Панель бесплатна для собственных сайтов. Сдавать её клиентам, продавать и строить на ней услуги можно только с лицензией.</p>';
    } else {
        $st = $names[$l['status']] ?? ['warn', 'Ещё не проверена'];
        $h .= '<p><span class="badge ' . $st[0] . '">' . $st[1] . '</span> ' . ($l['owner'] !== '' ? 'Владелец: <b>' . e($l['owner']) . '</b> · ' : '')
            . ($l['status'] === 'active' ? ($l['expires'] !== '' ? 'до ' . e(date('d.m.Y', (int) strtotime($l['expires']))) : 'бессрочно') . ' · ' : '')
            . 'ключ <span class="mono">' . e(substr($l['key'], 0, 9)) . '…</span></p>'
            . (!empty($l['error']) ? '<p class="muted">' . e($l['error']) . '</p>' : '');
    }
    $h .= '<form class="inline-form" method="post" action="' . $back . '" autocomplete="off">' . csrf_field() . '<input type="hidden" name="op" value="license_key">'
        . '<label>Ключ лицензии <input name="license_key" class="mono" placeholder="DWR-XXXXX-XXXXX-XXXXX-XXXXX" style="width:310px" required></label><button class="btn primary" type="submit">Проверить ключ</button></form>'
        . '<p class="muted">Ключ выдаёт автор панели: <a href="https://dewiar.pro" target="_blank" rel="noopener">dewiar.pro</a>. Без ключа и после его отзыва сайты и управление ими продолжают работать: ключ ничего не блокирует. '
        . 'Раз в сутки панель с ключом спрашивает у dewiar.pro, действует ли он, и передаёт версию панели и случайный номер установки.'
        . '</p>'
        . ($l['key'] !== '' ? '<form method="post" action="' . $back . '">' . csrf_field() . '<input type="hidden" name="op" value="license_off"><button class="btn" type="submit">Убрать ключ из панели</button></form>' : '') . '</section>';
    return $h;
}

/** Обработка формы с ключом. Возвращает [код, текст] или null. */
function license_post(?string $op): ?array
{
    if ($op !== 'license_key' && $op !== 'license_off') {
        return null;
    }
    if ($op === 'license_off') {
        @unlink(license_file());
        return [0, 'Ключ убран из панели.'];
    }
    $key = strtoupper(trim((string) ($_POST['license_key'] ?? '')));
    if (!preg_match('/^DWR(-[A-Z2-9]{5}){4}$/', $key)) {
        return [1, 'Ключ выглядит так: DWR-XXXXX-XXXXX-XXXXX-XXXXX. Скопируйте его целиком.'];
    }
    license_save(['key' => $key, 'status' => '', 'owner' => '', 'expires' => '', 'checked' => 0]);
    $l = license_check(true);
    if (!empty($l['error'])) {
        return [1, 'Ключ сохранён, но центр лицензий сейчас не отвечает. Панель повторит проверку сама.'];
    }
    $text = ['active' => 'Лицензия действует' . ($l['owner'] !== '' ? ". Владелец: {$l['owner']}." : '.'), 'revoked' => 'Эта лицензия отозвана. Обратитесь к автору панели.',
        'expired' => 'Срок действия этой лицензии истёк.', 'unknown' => 'Такого ключа нет. Проверьте, что он скопирован целиком.'][$l['status']] ?? 'Ответ центра не распознан.';
    return [$l['status'] === 'active' ? 0 : 1, $text];
}
