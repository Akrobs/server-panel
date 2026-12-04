<?php
/**
 * Сайты → Перевод сайта под управление панели: для сайтов, созданных FASTPANEL или настроенных вручную.
 * Страница показывает план (что будет сделано, что помешает, о чём предупредить), а сам перевод выполняет помощник
 * (helper_adopt.php): копия файлов, свой пользователь и пул PHP, новые настройки nginx, проверка ответа сайта до и после.
 */

function page_adopt(): void
{
    $domain = strtolower(trim((string) ($_GET['d'] ?? '')));
    $result = null;
    $op = form_post();
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'adopt' && $domain !== '') {
        @set_time_limit(0);
        $result = helper(['adopt', $domain], (string) json_encode(['php_ver' => (string) ($_POST['php_ver'] ?? ''), 'accept' => array_values(array_map('strval', (array) ($_POST['accept'] ?? [])))]));
        audit('Перевод сайта под управление панели', $domain, $result[0] === 0);
        cache_clear();
    }
    ob_start();
    if ($result) {
        echo '<section class="panel"><p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . ($result[0] === 0 ? 'Сайт переведён.' : 'Сайт не переведён.') . '</p><pre class="code">' . e(trim($result[1])) . '</pre>'
            . ($result[0] === 0 ? '<p class="rm-acts"><a class="btn primary" href="?p=site&amp;d=' . e(rawurlencode($domain)) . '">Открыть сайт в панели</a><a class="btn" href="?p=domains#adopted">К списку переведённых</a></p>'
                : '<p class="explain">' . ai_explain_btn("Перевод сайта $domain под управление Dewiar Server Panel не удался. Вот что ответила панель:\n\n" . mb_substr(trim($result[1]), -1800) . "\n\nОбъясни простыми словами, в чём причина и что сделать.") . '</p>')
            . '</section>';
        if ($result[0] === 0) {
            layout('Перевод сайта', 'domains', (string) ob_get_clean());
            return;
        }
    }
    $plan = $domain !== '' ? (helper_json(['adopt-check', $domain])['data'] ?? null) : null;
    if (!$plan) {
        echo '<p class="alert">Не указан сайт. Откройте страницу сайта и нажмите «Перевести под управление панели».</p>';
        layout('Перевод сайта', 'domains', (string) ob_get_clean());
        return;
    }
    $kinds = ['static' => 'статический: nginx сам отдаёт готовые файлы', 'php' => 'на PHP' . (!empty($plan['apache']) ? ', сейчас его обслуживает Apache за nginx' : ''), 'proxy' => 'приложение, на которое nginx передаёт запросы'];
    echo '<section class="panel"><h2>' . e($domain) . '</h2><p class="adopt-lead">Сейчас панель этот сайт только показывает. После перевода он станет обычным сайтом панели: попадёт в слепок сервера, '
        . 'получит своего пользователя и будет отделён от соседей, а версию PHP и сертификат можно будет менять кнопками. <a href="?p=help#adopt">Как устроен перевод</a></p>';
    if (isset($plan['kind'])) {
        echo '<dl class="adopt-facts"><dt>Сайт</dt><dd>' . e($kinds[$plan['kind']] ?? $plan['kind']) . '</dd>'
            . (($plan['root'] ?? '') !== '' && $plan['kind'] !== 'proxy' ? '<dt>Файлы сейчас</dt><dd class="mono">' . e($plan['root']) . (isset($plan['size']) ? ' <span class="muted">· ' . e(fmt_bytes((float) $plan['size'])) . '</span>' : '') . '</dd>' : '')
            . (isset($plan['now']) ? '<dt>Отвечает сейчас</dt><dd>код ' . (int) $plan['now'][0] . ($plan['now'][2] !== '' ? ', «' . e($plan['now'][2]) . '»' : '') . '</dd>' : '') . '</dl>';
    }
    if ($plan['blockers']) {
        echo '<p class="alert">Перевести этот сайт кнопкой нельзя.</p><ul class="adopt-list bad">';
        foreach ($plan['blockers'] as $b) {
            echo '<li>' . e($b) . '</li>';
        }
        echo '</ul><p class="muted">Сайт продолжает работать как раньше: панель ничего не меняла.</p></section>';
        layout('Перевод сайта', 'domains', (string) ob_get_clean(), 'Сайт, созданный не в панели, становится обычным сайтом панели.');
        return;
    }
    echo '<h3>Что будет сделано</h3><ol class="adopt-steps">'
        . ($plan['kind'] !== 'proxy' ? '<li>Файлы сайта <b>копируются</b> в новый каталог. Прежние остаются на месте.</li>' : '')
        . '<li>Для сайта создаются свой пользователь' . ($plan['kind'] === 'php' ? ' и свой пул PHP' : '') . '.</li>'
        . '<li>Панель запрашивает главную страницу сайта и запоминает ответ.</li>'
        . '<li>Прежние настройки nginx откладываются, вместо них встают настройки панели.</li>'
        . '<li>Панель запрашивает главную страницу ещё раз. Если ответ стал хуже, прежние настройки возвращаются сами.</li></ol>';
    echo '<form class="form wide" method="post" action="?p=adopt&amp;d=' . e(rawurlencode($domain)) . '">' . csrf_field() . '<input type="hidden" name="op" value="adopt"><input type="hidden" name="domain" value="' . e($domain) . '">';
    if ($plan['kind'] === 'php') {
        echo '<label class="snap-auto-short">Версия PHP для сайта<select name="php_ver">';
        foreach ($plan['php_choices'] as $v) {
            echo '<option' . ($v === ($plan['php_hint'] ?? '') ? ' selected' : '') . '>' . e($v) . '</option>';
        }
        echo '</select></label><p class="muted">' . (($plan['php_hint'] ?? '') !== '' && in_array($plan['php_hint'], $plan['php_choices'], true) ? 'Сейчас сайт, судя по настройкам, работает на PHP ' . e($plan['php_hint']) . ': она и выбрана.'
            : 'Панель не смогла определить, на какой версии PHP сайт работает сейчас. Выберите ту же, что была в прежней панели: на другой версии сайт может не запуститься.') . '</p>';
    }
    if ($plan['warnings']) {
        echo '<h3>Что перевод не перенесёт</h3><p class="muted">Отметьте каждый пункт: так панель убедится, что вы о нём знаете.</p>';
        foreach ($plan['warnings'] as $w) {
            echo '<div class="adopt-warn"><label class="check"><input type="checkbox" name="accept[]" value="' . e($w['key']) . '" required> <b>' . e($w['title']) . '</b></label><p>' . e($w['text']) . '</p>';
            if ($w['items']) {
                echo '<ul class="adopt-list mono">';
                foreach ($w['items'] as $it) {
                    echo '<li>' . e($it) . '</li>';
                }
                echo '</ul>';
            }
            echo '</div>';
        }
    }
    echo '<h3>Что нужно знать</h3><ul class="adopt-list">';
    foreach ($plan['notes'] as $n) {
        echo '<li>' . e($n) . '</li>';
    }
    echo '</ul><div class="form-foot"><span class="muted">Перевод занимает от нескольких секунд до нескольких минут: зависит от размера сайта. Не закрывайте страницу.</span>'
        . '<span class="rm-acts"><a class="btn" href="?p=site&amp;d=' . e(rawurlencode($domain)) . '">Отмена</a><button class="btn primary" type="submit">Перевести под управление панели</button></span></div></form></section>';
    layout('Перевод сайта', 'domains', (string) ob_get_clean(), 'Сайт, созданный не в панели, становится обычным сайтом панели.');
}

/** «Переведённые сайты» на странице «Сайты»: для каждого — кнопка «Вернуть как было». */
function sites_adopted_block(): string
{
    $list = helper_json(['adopt-list'])['data'] ?? [];
    if (!$list) {
        return '';
    }
    $h = '<section class="panel" id="adopted"><h2>Переведённые сайты</h2><p class="muted">Эти сайты были созданы не в панели и переведены под её управление. Прежние настройки и файлы сохранены: '
        . 'пока вы их не убрали, сайт можно вернуть как было.</p><ul class="own-list">';
    foreach ($list as $a) {
        $h .= '<li class="rm-item"><div class="rm-who"><b><a href="?p=site&amp;d=' . e(rawurlencode($a['domain'])) . '">' . e($a['domain']) . '</a></b><span class="muted">переведён ' . date('d.m.Y H:i', (int) $a['at']) . '</span></div>'
            . '<div class="rm-meta"><span>прежние файлы: <span class="mono">' . e($a['old_root'] !== '' ? $a['old_root'] : '—') . '</span></span></div><div class="rm-acts">'
            . (can('admin') ? action_btn('', 'site_adopt_undo', $a['domain'], 'Вернуть как было', 'Вернуть ' . $a['domain'] . ' на прежние настройки',
                'Прежние настройки nginx встанут на место, настройки панели для сайта будут убраны. Файлы не удаляются. Всё, что сайт записал в новую копию после перевода (загруженные файлы), в прежний каталог не попадёт.', '?p=domains') : '')
            . '</div></li>';
    }
    return $h . '</ul></section>';
}
