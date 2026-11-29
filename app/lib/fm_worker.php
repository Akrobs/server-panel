<?php
/**
 * Файловый менеджер: исполнитель операций. Запускается помощником панели от системного пользователя сайта,
 * а не от root: выйти за пределы того, что разрешено этому пользователю, не даст сама система.
 * Дополнительно каждая операция проверяет, что путь лежит внутри папки сайта.
 *
 * Запуск: php fm_worker.php <base64 от JSON с параметрами>. Содержимое файла (загрузка, сохранение) идёт через stdin,
 * скачиваемый файл — через stdout.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => 'Файловый менеджер не работает от root']));
    exit(1);
}
$a = json_decode((string) base64_decode((string) ($argv[1] ?? ''), true), true);
if (!is_array($a)) {
    exit(1);
}
$json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
$fail = function (string $msg) use ($json): void {
    echo json_encode(['ok' => false, 'error' => $msg], $json);
    exit(1);
};
$ok = function (array $d = []) use ($json): void {
    echo json_encode(['ok' => true] + $d, $json);
    exit(0);
};
$base = rtrim((string) ($a['base'] ?? ''), '/');
$realBase = $base !== '' ? realpath($base) : false;
if ($realBase === false || !is_dir($realBase) || substr_count($realBase, '/') < 2) {
    $fail('Папка сайта не найдена');
}

/** Полный путь внутри папки сайта. Всё, что указывает наружу, отклоняется. */
$path = function ($rel, bool $mustExist = true, bool $follow = true) use ($realBase, $fail): string {
    $rel = is_string($rel) ? $rel : '';
    if (strpos($rel, "\0") !== false || strlen($rel) > 4000) {
        $fail('Недопустимый путь');
    }
    $parts = [];
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '..') {
            if (!$parts) {
                $fail('Путь выходит за пределы папки сайта');
            }
            array_pop($parts);
        } elseif ($seg !== '' && $seg !== '.') {
            $parts[] = $seg;
        }
    }
    $full = $realBase . ($parts ? '/' . implode('/', $parts) : '');
    // Ссылка внутри сайта может вести наружу: проверяем настоящее расположение ближайшей существующей папки
    $probe = $full;
    while (!file_exists($probe) && !is_link($probe) && $probe !== $realBase) {
        $probe = dirname($probe);
    }
    $real = is_link($probe) ? realpath(dirname($probe)) : realpath($probe);
    if ($real === false || ($real !== $realBase && strpos($real, $realBase . '/') !== 0)) {
        $fail('Путь выходит за пределы папки сайта');
    }
    if ($mustExist && !file_exists($full) && !is_link($full)) {
        $fail('Файл или папка не найдены');
    }
    if ($follow && is_link($full)) { // сама ссылка лежит в сайте, но открывать то, на что она указывает снаружи, нельзя
        $target = realpath($full);
        if ($target === false || ($target !== $realBase && strpos($target, $realBase . '/') !== 0)) {
            $fail('Это ссылка на место за пределами папки сайта');
        }
    }
    return $full;
};
$name = function ($n) use ($fail): string {
    $n = is_string($n) ? trim($n) : '';
    if ($n === '' || $n === '.' || $n === '..' || strlen($n) > 255 || preg_match('~[/\x00-\x1F]~', $n)) {
        $fail('Недопустимое имя. В имени не должно быть косой черты.');
    }
    return $n;
};
$rel = function (string $full) use ($realBase): string {
    return ltrim(substr($full, strlen($realBase)), '/');
};
$err = function (string $what): string {
    $e = error_get_last();
    $m = (string) preg_replace('~^.*?\):\s*~', '', (string) ($e['message'] ?? ''));
    return $what . (stripos($m, 'permission denied') !== false ? ': у пользователя сайта нет прав на это' : ($m !== '' ? ': ' . $m : ''));
};
$rm = function (string $p) use (&$rm): bool { // удаление без перехода по ссылкам
    if (is_link($p) || !is_dir($p)) {
        return @unlink($p);
    }
    foreach (scandir($p) ?: [] as $x) {
        if ($x !== '.' && $x !== '..' && !$rm("$p/$x")) {
            return false;
        }
    }
    return @rmdir($p);
};
$run = function (array $cmd, string $cwd): array {
    $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    if (!is_resource($p)) {
        return [127, 'не удалось запустить ' . $cmd[0]];
    }
    $out = (string) stream_get_contents($pipes[1]);
    return [proc_close($p), trim($out)];
};
$has = function (string $bin): bool {
    foreach (['/usr/bin/', '/bin/', '/usr/local/bin/'] as $d) {
        if (is_executable($d . $bin)) {
            return true;
        }
    }
    return false;
};

switch ((string) ($a['op'] ?? '')) {
    case 'list':
        $dir = $path($a['path'] ?? '');
        if (!is_dir($dir)) {
            $fail('Это не папка');
        }
        $names = @scandir($dir);
        if ($names === false) {
            $fail($err('Не удалось открыть папку'));
        }
        $items = [];
        foreach ($names as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $st = @lstat("$dir/$n");
            if (!$st) {
                continue;
            }
            $link = is_link("$dir/$n");
            $items[] = ['n' => $n, 't' => $link ? 'l' : (is_dir("$dir/$n") ? 'd' : 'f'), 's' => (int) $st['size'], 'm' => (int) $st['mtime'], 'p' => substr(sprintf('%o', $st['mode']), -4),
                'to' => $link ? (string) @readlink("$dir/$n") : ''];
            if (count($items) >= 5000) {
                break;
            }
        }
        usort($items, function ($x, $y) {
            return [$x['t'] !== 'd', mb_strtolower($x['n'])] <=> [$y['t'] !== 'd', mb_strtolower($y['n'])];
        });
        $u = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        $ok(['path' => $rel($dir), 'items' => $items, 'writable' => is_writable($dir), 'user' => $u, 'more' => count($names) - 2 > count($items),
            'tools' => ['zip' => $has('zip'), 'unzip' => $has('unzip'), 'tar' => $has('tar')]]);
        // no break
    case 'stat':
        $f = $path($a['path'] ?? '');
        $ok(['name' => basename($f), 'file' => is_file($f), 'size' => is_file($f) ? (int) filesize($f) : 0, 'readable' => is_readable($f)]);
        // no break
    case 'get':
        $f = $path($a['path'] ?? '');
        if (!is_file($f) || !is_readable($f)) {
            exit(1);
        }
        readfile($f);
        exit(0);
    case 'read':
        $f = $path($a['path'] ?? '');
        if (!is_file($f)) {
            $fail('Это не файл');
        }
        if (filesize($f) > 1500000) {
            $fail('Файл больше 1,5 МБ: в панели он не редактируется. Скачайте его, измените и загрузите обратно.');
        }
        $c = @file_get_contents($f);
        if ($c === false) {
            $fail($err('Не удалось прочитать файл'));
        }
        if (!mb_check_encoding($c, 'UTF-8')) {
            $fail('Файл не похож на текстовый (или он не в кодировке UTF-8). Скачайте его, чтобы открыть на своём компьютере.');
        }
        $ok(['content' => $c, 'writable' => is_writable($f), 'size' => strlen($c)]);
        // no break
    case 'write':
        $f = $path($a['path'] ?? '', false);
        $c = (string) stream_get_contents(STDIN, 3000001);
        if (strlen($c) > 3000000) {
            $fail('Текст больше 3 МБ');
        }
        if (is_dir($f)) {
            $fail('Это папка');
        }
        if (@file_put_contents($f, $c) === false) {
            $fail($err('Не удалось сохранить файл'));
        }
        $ok();
        // no break
    case 'put':
        $dir = $path($a['path'] ?? '');
        $n = $name($a['name'] ?? '');
        if (!is_dir($dir)) {
            $fail('Это не папка');
        }
        $tmp = "$dir/.upload-" . bin2hex(random_bytes(5));
        $out = @fopen($tmp, 'wb');
        if (!$out) {
            $fail($err('Не удалось записать файл в эту папку'));
        }
        $bytes = stream_copy_to_stream(STDIN, $out);
        fclose($out);
        if ($bytes === false || is_dir("$dir/$n") || !@rename($tmp, "$dir/$n")) {
            @unlink($tmp);
            $fail(is_dir("$dir/$n") ? 'Папка с таким именем уже есть' : $err('Не удалось сохранить файл'));
        }
        $ok(['size' => (int) $bytes]);
        // no break
    case 'mkdir':
    case 'newfile':
        $dir = $path($a['path'] ?? '');
        $n = $name($a['name'] ?? '');
        if (file_exists("$dir/$n") || is_link("$dir/$n")) {
            $fail('Такое имя уже занято');
        }
        if (!($a['op'] === 'mkdir' ? @mkdir("$dir/$n", 0755) : @touch("$dir/$n"))) {
            $fail($err($a['op'] === 'mkdir' ? 'Не удалось создать папку' : 'Не удалось создать файл'));
        }
        $ok();
        // no break
    case 'rename':
        $from = $path($a['path'] ?? '', true, false);
        $to = $path($a['to'] ?? '', false, false);
        if ($from === $realBase) {
            $fail('Папку сайта переименовать нельзя');
        }
        $name(basename($to));
        if (file_exists($to) || is_link($to)) {
            $fail('Такое имя уже занято');
        }
        if (!is_dir(dirname($to))) {
            $fail('Папки назначения нет');
        }
        if (!@rename($from, $to)) {
            $fail($err('Не удалось переименовать'));
        }
        $ok();
        // no break
    case 'delete':
        $n = 0;
        foreach (array_slice((array) ($a['paths'] ?? []), 0, 500) as $p) {
            $f = $path($p, true, false);
            if ($f === $realBase) {
                $fail('Папку сайта целиком удалить нельзя');
            }
            if (!$rm($f)) {
                $fail($err('Не удалось удалить ' . basename($f)) . ($n ? ". Удалено до этого: $n" : ''));
            }
            $n++;
        }
        $ok(['count' => $n]);
        // no break
    case 'chmod':
        $f = $path($a['path'] ?? '');
        $mode = (string) ($a['mode'] ?? '');
        if (!preg_match('/^[0-7]{3}$/', $mode)) {
            $fail('Права задаются тремя цифрами от 0 до 7, например 644 для файла и 755 для папки');
        }
        if (is_link($f) || !@chmod($f, (int) octdec($mode))) {
            $fail($err('Не удалось сменить права'));
        }
        $ok();
        // no break
    case 'extract':
        $f = $path($a['path'] ?? '');
        $dir = dirname($f);
        if (!is_file($f) || !is_writable($dir)) {
            $fail('Архив не найден или в папку нельзя писать');
        }
        if (preg_match('/\.zip$/i', $f)) {
            if (!$has('unzip')) {
                $fail('На сервере нет программы unzip. Администратор ставит её кнопкой: «Сервер» → «Компоненты», строка «zip и unzip».');
            }
            [$rc, $out] = $run(['unzip', '-o', '-q', $f, '-d', $dir], $dir);
        } elseif (preg_match('/\.(tar\.gz|tgz|tar)$/i', $f)) {
            [$rc, $out] = $run(['tar', '--no-same-owner', '-xf', $f, '-C', $dir], $dir);
        } else {
            $fail('Распаковываются архивы .zip, .tar.gz, .tgz и .tar');
        }
        if ($rc !== 0) {
            $fail('Архив не распаковался: ' . mb_substr($out, -300));
        }
        $ok();
        // no break
    case 'pack':
        $dir = $path($a['path'] ?? '');
        $names = [];
        foreach (array_slice((array) ($a['names'] ?? []), 0, 500) as $n) {
            $n = $name($n);
            if (file_exists("$dir/$n")) {
                $names[] = './' . $n; // «./» не даёт имени, начинающемуся с дефиса, стать ключом программы
            }
        }
        if (!$names) {
            $fail('Отметьте файлы или папки для архива');
        }
        $zip = $has('zip');
        $out = 'archive-' . date('Ymd-His') . ($zip ? '.zip' : '.tar.gz');
        [$rc, $log] = $zip ? $run(array_merge(['zip', '-r', '-q', '-y', $out], $names), $dir) : $run(array_merge(['tar', '-czf', $out], $names), $dir);
        if ($rc !== 0) {
            @unlink("$dir/$out");
            $fail('Архив не создан: ' . mb_substr($log, -300));
        }
        $ok(['name' => $out]);
}
$fail('Неизвестная операция');
