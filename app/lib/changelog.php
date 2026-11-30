<?php
declare(strict_types=1);

/**
 * «Что нового»: короткий рассказ о каждой версии для того, кто пользуется панелью.
 * После обновления панель один раз показывает окно с версиями, которых человек ещё не видел.
 *
 * При выпуске версии сюда добавляется запись сверху: tools/check.php не пропустит выпуск без неё.
 * Запись: версия => [дата, [[значок, цвет значка, заголовок, пояснение], ...]]. Пишем о том, что заметит пользователь.
 */
const CHANGELOG = [
    '0.28.1' => ['30.11.2026', [
        ['bulb', 'amber', 'Окно «Что нового»', 'После обновления панель один раз рассказывает, что изменилось. Открыть его снова можно в «Настройках», рядом с номером версии.'],
    ]],
    '0.28.0' => ['30.11.2026', [
        ['moon', 'violet', 'Тёмная тема', 'Переключается кнопкой с луной внизу бокового меню или в «Настройках», блок «Оформление». Есть режим «как в системе». Каждый пользователь панели выбирает тему для себя.'],
        ['gauge', 'teal', 'Обновление без старых стилей', 'После обновления браузер сразу берёт новое оформление: страница больше не может показаться «поломанной» из-за старого файла в его памяти.'],
    ]],
    '0.27.1' => ['30.11.2026', [
        ['shield', 'green', 'Установка на Ubuntu 25.10 и 26.04', 'В новых Ubuntu другая реализация sudo, из-за неё установка обрывалась. Теперь панель ставится и там.'],
        ['lock', 'blue', 'Пароль не теряется при сбое установки', 'Если установка прервалась, повторный запуск продолжит её и покажет пароль. Сбой больше не проходит молча: видно, на каком шаге он случился.'],
    ]],
    '0.27.0' => ['30.11.2026', [
        ['lock', 'green', 'Сертификаты на серверах с IPv6', 'Домен панели и сайты, созданные в панели, принимают подключения и по IPv6. Раньше у доменов с записью AAAA Let\'s Encrypt не выдавал сертификат.'],
        ['search', 'teal', 'Проверка DNS перед выпуском сертификата', 'В журнале видно, куда ведёт домен. Если запись AAAA указывает на чужой адрес, панель называет это причиной отказа.'],
    ]],
    '0.26.0' => ['29.11.2026', [
        ['server', 'orange', 'Чистый сервер без терминала', 'Блок «Первые шаги» ставит PHP и базу данных кнопкой, раздел «Сервер» → «Компоненты» показывает, чего не хватает разделам панели.'],
    ]],
];

/** Записи новее той версии, которую человек уже видел: [версия => запись], от новых к старым. */
function news_since(string $seen, int $limit = 3): array
{
    $out = [];
    foreach (CHANGELOG as $ver => $entry) {
        if (version_compare((string) $ver, DSP_VERSION, '<=') && ($seen === '' || version_compare((string) $ver, $seen, '>'))) {
            $out[$ver] = $entry;
        }
    }
    return array_slice($out, 0, $seen === '' ? 2 : $limit, true);
}

/**
 * Что показать текущему пользователю после обновления. Пусто, если он всё видел.
 * На только что установленной панели окно не показывается: человеку нечего сравнивать, версия просто запоминается.
 */
function news_pending(): array
{
    $login = (string) ($_SESSION['user'] ?? '');
    if ($login === '') {
        return [];
    }
    $seen = (string) (ui_prefs()[$login]['seen'] ?? '');
    if ($seen !== '' && version_compare($seen, DSP_VERSION, '>=')) {
        return [];
    }
    $born = (int) @filemtime(cfg()['data_dir'] . '/install-id');
    if ($seen === '' && ($born === 0 || time() - $born < 7200)) {
        ui_pref_save('seen', DSP_VERSION);
        return [];
    }
    $news = news_since($seen);
    if (!$news) { // версия без заметных изменений: запоминаем молча
        ui_pref_save('seen', DSP_VERSION);
    }
    return $news;
}

/** Окно «Что нового». $manual — открыто по кнопке из настроек: показывает последние версии, даже если их уже видели. */
function news_dialog(bool $manual = false): string
{
    $news = $manual ? array_slice(CHANGELOG, 0, 4, true) : news_pending();
    if (!$news) {
        return '';
    }
    $h = '<dialog id="news" aria-label="Что нового в панели"' . ($manual ? ' data-manual="1"' : '') . '><div class="news-head">' . icon('bulb', 'amber', 40)
        . '<div><h2>Что нового</h2><p class="muted">Панель обновлена до версии ' . e(DSP_VERSION) . '</p></div></div><div class="news-body">';
    foreach ($news as $ver => [$date, $items]) {
        $h .= '<section><h3><span class="badge ok">' . e((string) $ver) . '</span> <small class="muted">' . e($date) . '</small></h3><ul>';
        foreach ($items as [$ico, $hue, $title, $text]) {
            $h .= '<li>' . icon($ico, $hue, 30) . '<div><b>' . e($title) . '</b><p>' . e($text) . '</p></div></li>';
        }
        $h .= '</ul></section>';
    }
    return $h . '</div><div class="dlg-actions"><a class="btn" href="https://github.com/dwr-git/dewiar-server-panel/commits/main" target="_blank" rel="noopener">Вся история изменений</a>'
        . '<button class="btn primary" id="news-close" type="button" autofocus>Понятно</button></div></dialog>';
}
