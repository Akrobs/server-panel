<?php
/**
 * Раздел «ИИ-виджет»: помощник на сайте, который отвечает посетителям по материалам этого сайта.
 * Здесь только настройки. На вопросы отвечает отдельная служба от пользователя без прав (папка widget),
 * а всё, чему нужны права, делает помощник панели (helper_widget.php).
 */
declare(strict_types=1);

function widget_helper(string $cmd, string $domain, ?array $in = null): array
{
    [$rc, $out] = helper([$cmd, $domain], $in === null ? null : (string) json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    cache_clear(false);
    return [$rc === 0 ? 0 : 1, $out];
}

/** Короткая инструкция прямо в разделе: что это и как включить. */
function widget_howto(): string
{
    return '<section class="panel widget-how"><h2>Как это работает</h2><ol class="steps">'
        . '<li><b>Подключите ИИ</b> в разделе «ИИ-помощник» → «Подключение», если ещё не подключили. Виджет отвечает той же моделью: по ключу поставщика или вашей собственной, например vLLM в локальной сети.</li>'
        . '<li><b>Выберите сайт и нажмите «Включить виджет».</b> Панель добавит сайту один адрес <span class="mono">/dewiar-ai/</span> и просканирует его страницы. Остальные настройки сайта не меняются; если nginx не примет изменение, оно отменится само.</li>'
        . '<li><b>Проверьте ответы</b> на пробной странице: ссылка появится после сканирования. Посетители её не видят.</li>'
        . '<li><b>Вставьте одну строку кода</b> на страницы сайта, где нужен виджет. Пока строки нет, посетители виджет не видят.</li></ol>'
        . '<p class="muted">Виджет отвечает только по страницам сайта и сведениям, которые вы добавили сами. К серверу, панели и файлам сайта у него доступа нет: это отдельная служба без прав, не связанная с ИИ-помощником панели. '
        . '<a href="?p=help#widget">Подробнее в справке</a></p></section>';
}

/**
 * Блок «Образ помощника» в настройках виджета. Картинку в точки превращает браузер (widget-avatar.js), в форму
 * попадает только строка с расположением точек. Предпросмотр рисует тот же движок, что работает на сайте.
 */
function widget_avatar_block(string $code): string
{
    return '<div class="wa" id="wa"><div class="wa-stage" id="wa-stage"><canvas id="wa-canvas" aria-label="Предпросмотр образа"></canvas>'
        . '<span class="wa-none" id="wa-none">образа<br>нет</span></div>'
        . '<div class="wa-side"><b>Образ помощника</b> <span class="muted">необязательно</span>'
        . '<p class="muted">Загрузите логотип или рисованного персонажа — из картинки соберётся образ из точек. В окне виджета он «слушает», пока посетитель печатает, '
        . 'и показывает работу, пока ИИ ищет ответ. Лучше всего подходит картинка на однотонном или прозрачном фоне. Сама картинка на сервер не отправляется: '
        . 'сохраняется только расположение точек.</p>'
        . '<div class="fb-actions"><input type="file" id="wa-file" accept="image/png,image/jpeg,image/webp,image/svg+xml,image/gif" hidden>'
        . '<button type="button" class="btn" id="wa-pick">Выбрать картинку</button>'
        . '<button type="button" class="btn" id="wa-clear" hidden>Убрать образ</button></div>'
        . '<div class="wa-states" id="wa-states" hidden><span class="muted">Посмотреть:</span>'
        . '<button type="button" data-wa="idle" class="on">покой</button><button type="button" data-wa="listen">слушает</button>'
        . '<button type="button" data-wa="think">думает</button><button type="button" data-wa="speak">отвечает</button></div>'
        . '<p class="muted" id="wa-info" aria-live="polite"></p>'
        . '<p class="muted">Не ставьте фотографию человека: посетитель может решить, что с ним говорит этот человек, а не ИИ.</p></div>'
        . '<input type="hidden" name="avatar" id="wa-code" value="' . e($code) . '"></div>'
        . '<script src="?p=wavatar"></script><script src="' . e(asset('widget-avatar.js')) . '"></script>';
}

/** Движок образа для предпросмотра в панели: тот же файл, который служба виджета отдаёт сайтам. */
function route_wavatar(): void
{
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: private, max-age=300');
    foreach ([dirname(__DIR__) . '/widget/avatar.js', dirname(__DIR__, 2) . '/widget/avatar.js'] as $f) { // на сервере и в исходниках папка widget лежит на разной глубине
        if (is_file($f)) {
            echo 'window.DewiarAvatar=(function(){', file_get_contents($f), ';return DewiarAvatar;})();';
            return;
        }
    }
    echo '/* движок образа не найден */';
}

function page_widget(): void
{
    if (!feature_allowed('ai')) {
        $res = license_post(form_post());
        if ($res && feature_allowed('ai')) {
            header('Location: ?p=widget');
            exit;
        }
        layout('ИИ-виджет', 'widget', ($res ? '<p class="' . ($res[0] === 0 ? 'ok-msg' : 'alert') . '">' . e($res[1]) . '</p>' : '')
            . '<section class="panel"><h2>Помощник на вашем сайте</h2><p>Виджет отвечает посетителям сайта на вопросы по его страницам. <b>ИИ-виджет входит в лицензию</b>, как и ИИ-помощник.</p></section>' . license_block('?p=widget'));
        return;
    }
    $domain = strtolower((string) ($_GET['d'] ?? ''));
    $back = '?p=widget' . ($domain !== '' ? '&d=' . rawurlencode($domain) : '');
    $op = form_post();
    $result = null;
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op !== null && $domain !== '') {
        if ($op === 'save') {
            $result = widget_helper('widget-save', $domain, ['title' => $_POST['title'] ?? '', 'greeting' => $_POST['greeting'] ?? '', 'color' => $_POST['color'] ?? '', 'side' => $_POST['side'] ?? '', 'avatar' => $_POST['avatar'] ?? '',
                'limit_day' => $_POST['limit_day'] ?? 300, 'max_pages' => $_POST['max_pages'] ?? 150, 'contact' => $_POST['contact'] ?? '', 'skip' => $_POST['skip'] ?? '', 'extra' => $_POST['extra'] ?? '']);
        } elseif (in_array($op, ['on', 'off', 'scan'], true)) {
            @set_time_limit(180);
            $result = widget_helper('widget-' . $op, $domain);
        }
        if ($result) {
            $_SESSION['flash'] = $result;
            header('Location: ' . $back);
            exit;
        }
    }
    if (isset($_SESSION['flash'])) {
        $result = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    session_write_close();
    ob_start();
    if ($result) {
        echo '<p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . nl2br(e((string) $result[1])) . '</p>';
    }

    /* ---------- список сайтов ---------- */
    if ($domain === '') {
        $res = helper_json(['widget-list']);
        if (isset($res['error'])) {
            echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
            layout('ИИ-виджет', 'widget', (string) ob_get_clean());
            return;
        }
        $d = $res['data'];
        if (!$d['ai']) {
            echo '<div class="notice warn"><span><b>ИИ ещё не подключён.</b> Виджет отвечает той же моделью, что и ИИ-помощник панели.</span><a class="btn" href="?p=ai&amp;t=setup">Подключить ИИ</a></div>';
        }
        echo widget_howto();
        echo '<section class="panel"><h2>Сайты</h2>' . ($d['ai'] ? '<p class="muted">Отвечает модель <span class="mono">' . e($d['model']) . '</span>.</p>' : '') . '<ul class="fb-list widget-list">';
        usort($d['sites'], function ($a, $b) {
            return [$b['on'], $a['domain']] <=> [$a['on'], $b['domain']];
        });
        foreach ($d['sites'] as $s) {
            $badge = !$s['on'] ? ['none', 'Выключен'] : ($s['state'] === 'running' ? ['warn', 'Сканируется'] : ($s['error'] !== '' ? ['bad', 'Есть ошибка'] : ($s['indexed'] ? ['ok', 'Работает'] : ['warn', 'Нет индекса'])));
            echo '<li><a href="?p=widget&amp;d=' . e(rawurlencode($s['domain'])) . '">' . icon('ai', $s['on'] ? 'violet' : 'teal', 24) . '<span class="t">' . e($s['domain']) . '</span><span class="muted">'
                . ($s['on'] ? 'страниц: ' . (int) $s['pages'] . ' · вопросов сегодня: ' . (int) $s['today'] : '') . '</span><span class="badge ' . $badge[0] . '">' . $badge[1] . '</span></a></li>';
        }
        echo '</ul></section>';
        layout('ИИ-виджет', 'widget', (string) ob_get_clean(), 'Помощник на вашем сайте: отвечает посетителям на вопросы по страницам сайта.');
        return;
    }

    /* ---------- один сайт ---------- */
    $res = helper_json(['widget-get', $domain]);
    echo '<p><a class="btn" href="?p=widget">← Все сайты</a></p>';
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('ИИ-виджет', 'widget', (string) ob_get_clean());
        return;
    }
    $w = $res['data'];
    $c = $w['cfg'];
    $domain = (string) $w['domain'];
    $q = e(rawurlencode($domain));
    $on = !empty($c['on']);
    $st = $w['status'] ?? null;
    $running = ($st['state'] ?? '') === 'running';
    $form = function (string $op, string $label, string $cls = '', string $confirm = '') use ($q): string {
        return '<form method="post" action="?p=widget&amp;d=' . $q . '" style="display:inline"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
            . '<input type="hidden" name="op" value="' . $op . '"><button class="btn ' . $cls . '" type="submit">' . $label . '</button></form>';
    };
    $site = ($w['ssl'] ? 'https://' : 'http://') . $domain;

    echo '<section class="panel"><div class="fb-meta">' . icon('ai', 'violet', 28) . '<b>' . e($domain) . '</b><span class="badge ' . ($on ? 'ok' : 'none') . '">' . ($on ? 'Виджет включён' : 'Виджет выключен') . '</span></div>';
    if (!$w['ai']) {
        echo '<p class="alert">ИИ не подключён. Сначала выберите поставщика и модель: <a href="?p=ai&amp;t=setup">«ИИ-помощник» → «Подключение»</a>.</p>';
    }
    if (!$on) {
        echo '<p>При включении панель добавит сайту адрес <span class="mono">/dewiar-ai/</span> и просканирует его страницы. Больше в настройках сайта ничего не меняется, а посетители увидят виджет только после того, как вы вставите код на страницы.</p>'
            . '<p>' . ($w['ai'] ? $form('on', 'Включить виджет', 'primary') : '') . '</p>';
    } else {
        if ($w['service'] === false) {
            echo '<p class="alert">Служба виджета не отвечает. Выключите и включите виджет заново; если не поможет, сообщите об ошибке кнопкой с жучком.</p>';
        }
        if ($w['error'] !== '') {
            echo '<p class="alert">' . date('d.m H:i', (int) $w['error_time']) . ': ' . e($w['error']) . '</p>';
        }
        echo '<dl class="kv"><dt>Индекс сайта</dt><dd>';
        if ($running) {
            echo '<span class="badge warn">Сканируется</span> страниц пройдено: ' . (int) $st['pages'] . '. <a href="' . e($back) . '">Обновить</a>';
        } elseif (($st['state'] ?? '') === 'error') {
            echo '<span class="badge bad">Не получилось</span> ' . e((string) $st['error']);
        } elseif ($w['indexed']) {
            echo 'страниц: <b>' . (int) ($st['pages'] ?? 0) . '</b>, фрагментов текста: ' . (int) ($st['chunks'] ?? 0) . ', обновлён ' . date('d.m.Y H:i', (int) $w['indexed'])
                . (($st['error'] ?? '') !== '' ? '<br><span class="muted">' . e((string) $st['error']) . '</span>' : '');
        } else {
            echo '<span class="muted">ещё не построен</span>';
        }
        echo '</dd><dt>Вопросов сегодня</dt><dd><b>' . (int) $w['today'] . '</b> из ' . (int) $c['limit_day'] . '</dd><dt>Отвечает модель</dt><dd class="mono">' . e((string) $w['model']) . '</dd></dl>';
        echo '<div class="fb-actions">' . ($w['indexed'] ? '<a class="btn primary" href="' . e($site) . '/dewiar-ai/demo" target="_blank" rel="noopener">Открыть пробную страницу ↗</a>' : '')
            . ($running ? '' : $form('scan', 'Пересканировать сайт')) . $form('off', 'Выключить виджет', '', 'Выключить виджет на ' . $domain . '? Адрес /dewiar-ai/ будет убран, настройки и индекс сохранятся.') . '</div>';
    }
    echo '</section>';

    if ($on) {
        echo '<section class="panel"><h2>Код для сайта</h2><p>Вставьте эту строку перед <span class="mono">&lt;/body&gt;</span> на страницах, где нужен виджет. Обычно это общий шаблон или подвал сайта.</p>'
            . '<pre class="code" id="widget-code">' . e('<script src="/dewiar-ai/widget.js" async></script>') . '</pre>'
            . '<p class="muted">В WordPress: «Внешний вид» → «Редактор тем» → файл footer.php, либо любой плагин для вставки кода в подвал. Строка одинаковая для всех страниц. Чтобы убрать виджет, удалите строку или выключите виджет здесь.</p></section>';
    }

    echo '<form class="panel form wide" method="post" action="?p=widget&amp;d=' . $q . '">' . csrf_field() . '<input type="hidden" name="op" value="save"><h2>Настройки</h2>'
        . '<div class="inline-form" style="margin:0"><label style="flex:2;min-width:220px">Заголовок окна<input name="title" maxlength="60" value="' . e((string) $c['title']) . '"></label>'
        . '<label>Цвет<input type="color" name="color" value="' . e((string) $c['color']) . '" style="height:44px;padding:4px"></label>'
        . '<label>Угол экрана<select name="side"><option value="right"' . ($c['side'] === 'right' ? ' selected' : '') . '>правый нижний</option><option value="left"' . ($c['side'] === 'left' ? ' selected' : '') . '>левый нижний</option></select></label></div>'
        . '<label>Приветствие<input name="greeting" maxlength="300" value="' . e((string) $c['greeting']) . '"></label>'
        . widget_avatar_block((string) ($c['avatar'] ?? ''))
        . '<label>Куда направлять, если ответа на сайте нет <span class="muted">телефон, почта или страница контактов</span><input name="contact" maxlength="200" value="' . e((string) $c['contact']) . '" placeholder="+375 29 000-00-00, info@example.com"></label>'
        . '<div class="inline-form" style="margin:0"><label>Вопросов в сутки, не больше <span class="muted">защита от перерасхода</span><input type="number" name="limit_day" min="10" max="100000" value="' . (int) $c['limit_day'] . '"></label>'
        . '<label>Страниц сканировать, не больше<input type="number" name="max_pages" min="5" max="500" value="' . (int) $c['max_pages'] . '"></label></div>'
        . '<label>Не сканировать адреса, начинающиеся с <span class="muted">через пробел, например /blog/archive /private</span><input name="skip" maxlength="500" value="' . e((string) $c['skip']) . '"></label>'
        . '<label>Свои материалы <span class="muted">то, чего нет на страницах: цены, сроки, условия, ответы на частые вопросы. Абзацы разделяйте пустой строкой</span>'
        . '<textarea name="extra" rows="8" maxlength="60000">' . e((string) $c['extra']) . '</textarea></label>'
        . '<div class="form-foot"><span class="muted">Один посетитель может задать не больше 10 вопросов за 10 минут и 40 за сутки.</span><button class="btn primary" type="submit">Сохранить</button></div></form>';

    if ($on && $w['log']) {
        echo '<section class="panel"><h2>О чём спрашивают посетители</h2><p class="muted">Последние вопросы и начало ответа. Адреса посетителей не сохраняются. Вопрос без найденных страниц — подсказка, чего не хватает на сайте или в «Своих материалах».</p>';
        foreach (array_slice($w['log'], 0, 15) as $r) {
            echo '<div class="bubble me"><small>' . date('d.m H:i', (int) $r[0]) . ((int) ($r[3] ?? 1) === 0 ? ' · <span class="badge warn">на сайте не найдено</span>' : '') . '</small>' . e((string) $r[1]) . '</div>'
                . '<div class="bubble dev">' . e((string) $r[2]) . (mb_strlen((string) $r[2]) >= 400 ? '…' : '') . '</div>';
        }
        echo '</section>';
    }
    layout('ИИ-виджет: ' . $domain, 'widget', (string) ob_get_clean());
}
