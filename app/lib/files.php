<?php
/**
 * Файловый менеджер сайта. Страница только показывает и отправляет команды: сами операции выполняет
 * отдельная программа от системного пользователя сайта (см. fm_worker.php и helper_tools.php).
 */
declare(strict_types=1);

/** Одна операция с файлами сайта. Возвращает ответ исполнителя: ['ok' => bool, ...]. */
function fm_call(string $domain, array $args, ?string $stdin = null): array
{
    [$rc, $out] = helper(['fm', $domain, base64_encode((string) json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE))], $stdin);
    $d = json_decode($out, true);
    return is_array($d) ? $d : ['ok' => false, 'error' => $out !== '' ? mb_substr($out, 0, 500) : 'Файловый менеджер не ответил'];
}

/** Путь внутри сайта в виде, пригодном для адреса: без ведущей и повторных косых черт. */
function fm_clean(string $path): string
{
    return implode('/', array_filter(explode('/', str_replace("\0", '', $path)), function ($s) {
        return $s !== '' && $s !== '.';
    }));
}

function fm_url(string $domain, string $path = '', string $extra = ''): string
{
    return '?p=files&amp;d=' . e(rawurlencode($domain)) . ($path !== '' ? '&amp;path=' . e(rawurlencode($path)) : '') . $extra;
}

const FM_TEXT = ['txt', 'php', 'phtml', 'html', 'htm', 'css', 'scss', 'less', 'js', 'mjs', 'ts', 'jsx', 'tsx', 'vue', 'json', 'xml', 'md', 'ini', 'conf', 'cfg', 'htaccess', 'htpasswd', 'env', 'yml', 'yaml', 'sql',
    'svg', 'log', 'sh', 'py', 'rb', 'pl', 'twig', 'tpl', 'blade', 'csv', 'lock', 'gitignore', 'toml', 'map', 'robots', 'example', 'dist'];

function page_files(): void
{
    $domain = strtolower((string) ($_GET['d'] ?? ''));
    if (!site_access($domain, 'manager')) {
        http_response_code(403);
        layout('Нет доступа', 'domains', '<p class="alert">У вас нет доступа к файлам этого сайта.</p>');
        return;
    }
    $path = fm_clean((string) ($_GET['path'] ?? ''));

    /* --- загрузка файла: тело запроса и есть файл --- */
    if (($_GET['do'] ?? '') === 'upload') {
        header('Content-Type: application/json; charset=utf-8');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_ok() || !can('manager') && !can_site()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Запрос отклонён: обновите страницу и повторите']);
            return;
        }
        session_write_close();
        @set_time_limit(300);
        $name = (string) ($_GET['name'] ?? '');
        $body = (string) file_get_contents('php://input');
        if ($body === '' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            echo json_encode(['ok' => false, 'error' => 'Файл больше 30 МБ. Большие файлы загружайте по FTP.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $r = fm_call($domain, ['op' => 'put', 'path' => $path, 'name' => $name], $body);
        audit('files: upload', $domain . ' /' . $path . '/' . mb_substr($name, 0, 80), !empty($r['ok']));
        echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return;
    }

    /* --- скачивание --- */
    if (isset($_GET['dl'])) {
        $f = fm_clean((string) $_GET['dl']);
        $st = fm_call($domain, ['op' => 'stat', 'path' => $f]);
        if (empty($st['ok']) || empty($st['file']) || empty($st['readable'])) {
            http_response_code(404);
            layout('Файл не найден', 'domains', '<p class="alert">' . e((string) ($st['error'] ?? 'Файл не найден или у пользователя сайта нет прав его прочитать.')) . '</p>');
            return;
        }
        session_write_close();
        @set_time_limit(0);
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (int) $st['size']);
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode((string) $st['name']));
        header('X-Content-Type-Options: nosniff');
        helper_stream(['fm', $domain, base64_encode((string) json_encode(['op' => 'get', 'path' => $f]))]);
        return;
    }

    /* --- действия --- */
    $op = form_post();
    $result = null;
    $back = '?p=files&d=' . rawurlencode($domain) . ($path !== '' ? '&path=' . rawurlencode($path) : '');
    if ($op === '!csrf') {
        $result = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op !== null) {
        $target = fm_clean((string) ($_POST['target'] ?? ''));
        $value = trim((string) ($_POST['value'] ?? ''));
        $names = array_values(array_filter(array_map('strval', (array) ($_POST['sel'] ?? []))));
        $in = function (string $n) use ($path): string {
            return ($path !== '' ? $path . '/' : '') . $n;
        };
        $r = null;
        $okText = 'Готово.';
        if ($op === 'mkdir' || $op === 'newfile') {
            $r = fm_call($domain, ['op' => $op, 'path' => $path, 'name' => $value]);
            $okText = $op === 'mkdir' ? 'Папка создана.' : 'Файл создан.';
        } elseif ($op === 'rename') {
            $r = fm_call($domain, ['op' => 'rename', 'path' => $target, 'to' => strpos($value, '/') !== false ? fm_clean($value) : fm_clean(dirname('/' . $target) . '/' . $value)]);
            $okText = 'Переименовано.';
        } elseif ($op === 'chmod') {
            $r = fm_call($domain, ['op' => 'chmod', 'path' => $target, 'mode' => $value]);
            $okText = 'Права изменены.';
        } elseif ($op === 'delete') {
            $r = fm_call($domain, ['op' => 'delete', 'paths' => $target !== '' ? [$target] : array_map($in, $names)]);
            $okText = 'Удалено: ' . (int) ($r['count'] ?? 0) . '.';
        } elseif ($op === 'extract') {
            @set_time_limit(300);
            $r = fm_call($domain, ['op' => 'extract', 'path' => $target]);
            $okText = 'Архив распакован в эту же папку.';
        } elseif ($op === 'pack') {
            @set_time_limit(300);
            $r = fm_call($domain, ['op' => 'pack', 'path' => $path, 'names' => $names]);
            $okText = 'Архив создан: ' . (string) ($r['name'] ?? '') . '.';
        } elseif ($op === 'save') {
            $r = fm_call($domain, ['op' => 'write', 'path' => $target], str_replace("\r\n", "\n", (string) ($_POST['content'] ?? '')));
            $okText = 'Файл сохранён.';
            $back .= '&edit=' . rawurlencode($target);
        }
        if ($r !== null) {
            $_SESSION['flash'] = !empty($r['ok']) ? [0, $okText] : [1, (string) ($r['error'] ?? 'Не получилось')];
            header('Location: ' . $back);
            exit;
        }
    }
    if (isset($_SESSION['flash'])) {
        $result = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    session_write_close();
    $write = can('manager') || can_site();
    ob_start();
    echo '<p><a class="btn" href="?p=site&amp;d=' . e(rawurlencode($domain)) . '">← Страница сайта</a></p>';
    if ($result) {
        echo '<p class="' . ($result[0] === 0 ? 'ok-msg' : 'alert') . '">' . nl2br(e((string) $result[1])) . '</p>';
    }

    /* --- редактор текстового файла --- */
    if (isset($_GET['edit'])) {
        $f = fm_clean((string) $_GET['edit']);
        $r = fm_call($domain, ['op' => 'read', 'path' => $f]);
        $dir = fm_clean(dirname('/' . $f));
        echo '<p><a class="btn" href="' . fm_url($domain, $dir) . '">← В папку</a> <a class="btn" href="' . fm_url($domain, $dir, '&amp;dl=' . e(rawurlencode($f))) . '">Скачать</a></p>';
        if (empty($r['ok'])) {
            echo '<p class="alert">' . e((string) ($r['error'] ?? 'Не удалось открыть файл')) . '</p>';
        } else {
            echo '<form class="panel fm-edit" method="post" action="' . fm_url($domain, $dir) . '">' . csrf_field() . '<input type="hidden" name="op" value="save"><input type="hidden" name="target" value="' . e($f) . '">'
                . '<div class="fm-edit-head"><b class="mono">/' . e($f) . '</b><span class="muted">' . e(fmt_bytes((float) $r['size'])) . '</span>'
                . ($write && !empty($r['writable']) ? '<button class="btn primary" type="submit">Сохранить</button>' : '<span class="badge none">только чтение</span>') . '</div>'
                . '<textarea name="content" spellcheck="false" wrap="off"' . ($write && !empty($r['writable']) ? '' : ' readonly') . '>' . e((string) $r['content']) . '</textarea></form>';
        }
        layout('Файлы: ' . $domain, 'domains', (string) ob_get_clean());
        return;
    }

    /* --- список --- */
    $r = fm_call($domain, ['op' => 'list', 'path' => $path]);
    if (empty($r['ok'])) {
        echo '<p class="alert">' . e((string) ($r['error'] ?? 'Не удалось открыть папку')) . '</p>' . ($path !== '' ? '<p><a class="btn" href="' . fm_url($domain) . '">В начало</a></p>' : '');
        layout('Файлы: ' . $domain, 'domains', (string) ob_get_clean());
        return;
    }
    $crumbs = '<a href="' . fm_url($domain) . '">' . e($domain) . '</a>';
    $acc = '';
    foreach ($path !== '' ? explode('/', $path) : [] as $seg) {
        $acc .= ($acc !== '' ? '/' : '') . $seg;
        $crumbs .= '<span>/</span><a href="' . fm_url($domain, $acc) . '">' . e($seg) . '</a>';
    }
    $can = $write && !empty($r['writable']);
    echo '<section class="panel fm" data-upload="?p=files&amp;do=upload&amp;d=' . e(rawurlencode($domain)) . '&amp;path=' . e(rawurlencode($path)) . '">'
        . '<div class="fm-bar"><nav class="fm-crumbs" aria-label="Путь">' . $crumbs . '</nav><span class="grow"></span>';
    if ($can) {
        echo '<label class="btn primary fm-upload">Загрузить файлы<input type="file" id="fm-file" multiple hidden></label>'
            . '<button class="btn" type="button" data-fm="mkdir" data-title="Новая папка" data-label="Имя папки">Папка</button>'
            . '<button class="btn" type="button" data-fm="newfile" data-title="Новый файл" data-label="Имя файла, например index.html">Файл</button>';
    } elseif ($write) {
        echo '<span class="badge none">в эту папку пользователь сайта писать не может</span>';
    }
    echo '</div><p class="fm-progress" id="fm-progress" hidden></p>';
    echo '<form method="post" action="' . fm_url($domain, $path) . '" id="fm-form">' . csrf_field() . '<input type="hidden" name="op" id="fm-op" value=""><input type="hidden" name="target" id="fm-target" value=""><input type="hidden" name="value" id="fm-value" value="">';
    if (!$r['items']) {
        echo '<p class="muted fm-empty">Папка пуста.' . ($can ? ' Перетащите сюда файлы или нажмите «Загрузить файлы».' : '') . '</p>';
    } else {
        echo '<table class="fm-table"><thead><tr><th class="c">' . ($can ? '<input type="checkbox" id="fm-all" aria-label="Отметить всё">' : '') . '</th><th>Имя</th><th>Размер</th><th>Изменён</th><th>Права</th><th></th></tr></thead><tbody>';
        if ($path !== '') {
            echo '<tr><td></td><td colspan="5"><a class="fm-name" href="' . fm_url($domain, fm_clean(dirname('/' . $path))) . '">' . icon('folder', 'amber', 22) . '<span>..</span></a></td></tr>';
        }
        foreach ($r['items'] as $it) {
            $full = ($path !== '' ? $path . '/' : '') . $it['n'];
            $ext = strtolower(strpos($it['n'], '.') !== false ? (string) substr((string) strrchr($it['n'], '.'), 1) : $it['n']);
            $isDir = $it['t'] === 'd';
            $text = !$isDir && $it['t'] === 'f' && $it['s'] <= 1500000 && (in_array($ext, FM_TEXT, true) || strpos($it['n'], '.') === false || $it['n'][0] === '.');
            $archive = $it['t'] === 'f' && preg_match('/\.(zip|tar\.gz|tgz|tar)$/i', $it['n']);
            $href = $isDir ? fm_url($domain, $full) : ($text ? fm_url($domain, $path, '&amp;edit=' . e(rawurlencode($full))) : fm_url($domain, $path, '&amp;dl=' . e(rawurlencode($full))));
            echo '<tr><td class="c">' . ($can ? '<input type="checkbox" name="sel[]" value="' . e($it['n']) . '" aria-label="Отметить ' . e($it['n']) . '">' : '') . '</td>'
                . '<td><a class="fm-name" href="' . $href . '">' . icon($isDir ? 'folder' : 'file', $isDir ? 'amber' : ($text ? 'blue' : 'teal'), 22) . '<span>' . e($it['n']) . '</span></a>'
                . ($it['t'] === 'l' ? ' <span class="muted">→ ' . e($it['to']) . '</span>' : '') . '</td>'
                . '<td class="nw">' . ($isDir ? '' : e(fmt_bytes((float) $it['s']))) . '</td><td class="nw muted">' . date('d.m.Y H:i', (int) $it['m']) . '</td><td class="mono muted">' . e(substr($it['p'], -3)) . '</td><td class="fm-acts">';
            if (!$isDir && $it['t'] === 'f') {
                echo '<a class="btn small" href="' . fm_url($domain, $path, '&amp;dl=' . e(rawurlencode($full))) . '" title="Скачать">Скачать</a>';
            }
            if ($can) {
                echo ($archive ? '<button class="btn small" type="button" data-fm="extract" data-target="' . e($full) . '" data-confirm="Распаковать ' . e($it['n']) . ' в эту папку? Файлы с такими же именами будут заменены.">Распаковать</button>' : '')
                    . '<button class="btn small" type="button" data-fm="rename" data-target="' . e($full) . '" data-value="' . e($it['n']) . '" data-title="Переименовать" data-label="Новое имя">Имя</button>'
                    . '<button class="btn small" type="button" data-fm="chmod" data-target="' . e($full) . '" data-value="' . e(substr($it['p'], -3)) . '" data-title="Права на ' . e($it['n']) . '" data-label="Три цифры: 644 для файла, 755 для папки">Права</button>'
                    . '<button class="btn small danger" type="button" data-fm="delete" data-target="' . e($full) . '" data-confirm="Удалить ' . e($it['n']) . ($isDir ? ' вместе со всем содержимым' : '') . '? Вернуть будет нельзя.">Удалить</button>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>' . (!empty($r['more']) ? '<p class="muted">Показаны первые 5000 записей.</p>' : '');
        if ($can) {
            echo '<div class="fm-bulk" id="fm-bulk" hidden><span id="fm-count"></span><button class="btn small" type="button" data-fm="pack">В архив</button>'
                . '<button class="btn small danger" type="button" data-fm="delete" data-confirm="Удалить отмеченное? Вернуть будет нельзя.">Удалить отмеченное</button></div>';
        }
    }
    echo '</form><p class="muted fm-note">Действия выполняются от пользователя сайта <span class="mono">' . e((string) $r['user']) . '</span>, как если бы он зашёл по FTP. Файл до 30 МБ загружается здесь, больше — по FTP. '
        . 'Текстовые файлы до 1,5 МБ открываются для правки по нажатию.</p></section>';
    echo '<dialog id="fm-dlg" class="fm-dlg"><form method="dialog"><h2 id="fm-dlg-title"></h2><label><span id="fm-dlg-label"></span><input id="fm-dlg-input" autocomplete="off" required></label>'
        . '<div class="row"><button class="btn" value="cancel" type="submit" formnovalidate>Отмена</button><button class="btn primary" value="ok" type="submit">Готово</button></div></form></dialog>';
    echo '<script src="' . asset('files.js') . '"></script>';
    layout('Файлы: ' . $domain, 'domains', (string) ob_get_clean());
}
