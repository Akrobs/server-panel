<?php
declare(strict_types=1);

/**
 * Самопроверка перед выпуском: php tools/check.php
 *
 * Ничего не меняет и не требует установленной панели. Проверяет то, что легко сломать незаметно:
 * синтаксис, согласованность карты разделов, существование команд помощника и правило «все цвета — через переменные».
 * Завершается с кодом 1, если есть хоть одна ошибка.
 */

$root = dirname(__DIR__);
$errors = [];
$notes = [];
$fail = function (string $msg) use (&$errors): void {
    $errors[] = $msg;
};

/* ---------- 1. Синтаксис ---------- */

$php = array_merge(glob("$root/app/lib/*.php"), glob("$root/app/public/*.php"), glob("$root/helper/*.php"), glob("$root/widget/*.php"), glob("$root/hub/*.php"), glob("$root/hub/lib/*.php"), glob("$root/tools/*.php"));
foreach ($php as $f) {
    exec('php -l ' . escapeshellarg($f) . ' 2>&1', $out, $rc);
    if ($rc !== 0) {
        $fail('PHP: ' . implode(' ', array_slice($out, -2)));
    }
    $out = [];
}
foreach (["$root/install.sh", "$root/get.sh"] as $f) {
    exec('bash -n ' . escapeshellarg($f) . ' 2>&1', $out, $rc);
    if ($rc !== 0) {
        $fail('Bash: ' . basename($f) . ': ' . implode(' ', $out));
    }
    $out = [];
}
// Помощник состоит из нескольких файлов. Установщик обязан копировать их все: забытый файл оставляет панель без помощника.
$installSrc = (string) file_get_contents("$root/install.sh");
if (strpos($installSrc, 'for f in "$SRC"/helper/*.php') === false) {
    $fail('install.sh: файлы помощника должны копироваться циклом по helper/*.php, а не списком');
}
$geoBin = "$root/helper/geo-ip4.bin"; // встроенная гео-база: должна быть в поставке, целой, и установщик обязан её копировать
if (!is_file($geoBin) || filesize($geoBin) < 1000000 || filesize($geoBin) % 10 !== 0) {
    $fail('helper/geo-ip4.bin: встроенной гео-базы нет или она повреждена (размер должен быть кратен 10 байтам)');
}
if (strpos($installSrc, 'helper/geo-ip4.bin') === false) {
    $fail('install.sh: встроенная гео-база helper/geo-ip4.bin не копируется');
}
// Каждая функция, которую вызывает разбор команд помощника, должна существовать: потерянная функция видна только при вызове
$helperAll = '';
foreach (glob("$root/helper/*.php") as $hf) {
    $helperAll .= file_get_contents($hf);
}
preg_match_all('~^\\s+([a-z_0-9]+)\\(~m', $helperAll, $calls);
preg_match_all('~^function ([a-z_0-9]+)\\(~m', $helperAll, $defs);
$known = array_flip(array_merge($defs[1], get_defined_functions()['internal']));
foreach (array_unique($calls[1]) as $fnName) {
    if (!isset($known[$fnName]) && !in_array($fnName, ['if', 'while', 'for', 'foreach', 'switch', 'match', 'array', 'isset', 'empty', 'unset', 'list', 'exit', 'die', 'echo', 'print', 'return', 'function', 'fn', 'catch', 'elseif', 'require', 'include', 'declare'], true)) {
        $fail("помощник вызывает функцию $fnName(), которой нет ни в одном его файле");
    }
}
preg_match_all("~require __DIR__ \\. '/([a-z_]+\\.php)'~", (string) file_get_contents("$root/helper/helper.php"), $reqs);
foreach ($reqs[1] as $rf) {
    if (!is_file("$root/helper/$rf")) {
        $fail("helper.php подключает $rf, но такого файла в helper/ нет");
    }
}
if (count($reqs[1]) < 5) {
    $fail('helper.php: не удалось найти подключения файлов помощника (изменился способ подключения?)');
}
$js = array_merge(glob("$root/app/public/assets/*.js"), glob("$root/widget/*.js"), glob("$root/hub/*.js"));
if (trim((string) shell_exec('command -v node')) !== '') {
    foreach ($js as $f) {
        exec('node --check ' . escapeshellarg($f) . ' 2>&1', $out, $rc);
        if ($rc !== 0) {
            $fail('JS: ' . basename($f) . ': ' . implode(' ', array_slice($out, 0, 3)));
        }
        $out = [];
    }
} else {
    $notes[] = 'node не найден: синтаксис скриптов не проверялся';
}

/* ---------- 2. Карта разделов ---------- */

preg_match("/foreach \(\[(.*?)\] as \\\$lib\)/s", (string) file_get_contents("$root/app/public/index.php"), $m) || $fail('index.php: не найден список библиотек');
$libs = array_map(fn ($s) => trim($s, " '"), explode(',', $m[1] ?? ''));
foreach ($libs as $lib) {
    require "$root/app/lib/$lib.php";
}
$onDisk = array_map(fn ($f) => basename($f, '.php'), glob("$root/app/lib/*.php"));
$standalone = ['collect', 'dbtool_proxy', 'fm_worker']; // запускаются отдельно, в index.php не подключаются
foreach (array_diff($onDisk, $libs, $standalone) as $lost) {
    $fail("lib/$lost.php лежит в каталоге, но не подключён в index.php");
}
$routes = routes();
foreach ($routes as $page => $fn) {
    function_exists($fn) || $fail("Раздел «{$page}»: нет функции $fn()");
}
foreach (array_diff(array_keys(PAGE_ROLE), array_keys($routes)) as $page) {
    $fail("PAGE_ROLE: раздел «{$page}» не существует в routes()");
}
foreach (PAGE_ROLE as $page => $role) {
    isset(ROLE_LEVEL[$role]) || $fail("PAGE_ROLE: у раздела «{$page}» неизвестная роль «{$role}»");
}
$help = (string) file_get_contents("$root/app/lib/help.php");
foreach (array_unique(PAGE_HELP) as $page => $id) {
    strpos($help, '<section class="panel help" id="' . $id . '">') !== false || $fail("PAGE_HELP: для «{$page}» нет статьи справки «{$id}»");
}
$_SESSION = ['user' => '']; // поиск строится для вошедшего пользователя; здесь нужны только адреса
foreach (nav_groups() as $grp) {
    foreach (array_keys($grp[3]) as $tab) {
        $page = explode('-', (string) $tab)[0] === 'security' ? 'security' : (string) $tab;
        isset($routes[$page]) || $page === 'overview' || $fail("Меню: вкладка «{$tab}» ведёт в несуществующий раздел");
    }
}

/* ---------- 3. Действия страниц и команды помощника ---------- */

$helperSrc = '';
foreach (glob("$root/helper/*.php") as $f) {
    $helperSrc .= file_get_contents($f);
}
preg_match_all("/case '([a-z0-9-]+)'/", $helperSrc, $m);
$commands = array_flip($m[1]);
foreach (api_actions('x') as $action => $cmd) {
    isset($commands[$cmd[0]]) || $fail("Действие «{$action}» вызывает команду помощника «{$cmd[0]}», которой нет");
    preg_match(API_ADMIN_ONLY, $action) || preg_match('/^[a-z0-9_]+$/', $action) || $fail("Действие «{$action}»: недопустимое имя");
}
$appSrc = '';
foreach (glob("$root/app/lib/*.php") as $f) {
    $appSrc .= file_get_contents($f);
}
preg_match_all("/helper(?:_json|_json_cached|_stream)?\(\['([a-z0-9-]+)'/", $appSrc, $m);
foreach (array_unique($m[1]) as $cmd) {
    isset($commands[$cmd]) || $fail("Панель вызывает команду помощника «{$cmd}», которой нет");
}
preg_match_all("/action_btn\('[^']*', '([a-z0-9_]+)'/", $appSrc, $m);
foreach (array_unique($m[1]) as $action) {
    isset(api_actions('x')[$action]) || $fail("Кнопка отправляет действие «{$action}», которого нет в api_actions()");
}

/* ---------- 4. Оформление: все цвета через переменные ---------- */

$css = (string) file_get_contents("$root/app/public/assets/style.css");
// Фигурные скобки должны сходиться: лишняя закрывающая молча выключает следующее за ней правило
$depth = 0;
$cssNoComments = (string) preg_replace('~/\*.*?\*/~s', '', (string) $css);
foreach (str_split((string) preg_replace('/[^{}]/', '', $cssNoComments)) as $brace) {
    $depth += $brace === '{' ? 1 : -1;
    if ($depth < 0) {
        break;
    }
}
if ($depth !== 0) {
    $fail('style.css: фигурные скобки не сходятся (' . ($depth < 0 ? 'лишняя закрывающая' : 'не закрыто блоков: ' . $depth) . ')');
}
$body = preg_replace('/:root(\[[^\]]*\])?\s*\{.*?\n\}/s', '', $css);
if (preg_match_all('/#[0-9a-fA-F]{3,8}\b|rgba?\([^)]*\)/', (string) $body, $m)) {
    $fail('style.css: цвета прописаны напрямую, а не через переменные: ' . implode(', ', array_slice(array_unique($m[0]), 0, 8)));
}
preg_match_all('/var\(--([a-z0-9-]+)/', $css, $used);
preg_match_all('/(?:^|[;{\s])--([a-z0-9-]+)\s*:/m', $css, $defined);
foreach (array_diff(array_unique($used[1]), $defined[1]) as $v) {
    $fail("style.css: переменная --$v используется, но не объявлена");
}
preg_match('/:root\[data-theme="dark"\]\s*\{(.*?)\n\}/s', $css, $dark) || $fail('style.css: нет блока тёмной темы');
preg_match_all('/--([a-z0-9-]+)\s*:/', $dark[1] ?? '', $darkVars);
foreach (['bg', 'hi', 'lo', 'text', 'muted', 'accent', 'accent-ink', 'line', 'ok', 'ok-bg', 'warn', 'warn-bg', 'bad', 'bad-bg', 'none', 'none-bg', 'chart-1', 'chart-2'] as $must) {
    in_array($must, $darkVars[1], true) || $fail("style.css: в тёмной теме не задана переменная --$must");
}
foreach (array_diff(array_unique($darkVars[1]), $defined[1]) as $v) {
    $fail("style.css: тёмная тема задаёт --$v, которой нет в светлой");
}

/* ---------- 5. «Что нового» ---------- */

$version = trim((string) file_get_contents("$root/VERSION"));
isset(CHANGELOG[$version]) || $fail("«Что нового»: нет записи о версии $version в app/lib/changelog.php");
array_key_first(CHANGELOG) === $version || $fail('«Что нового»: запись о текущей версии должна стоять первой');
foreach (CHANGELOG as $ver => $entry) {
    foreach ($entry[1] as $item) {
        isset(ICONS[$item[0]], ICON_HUES[$item[1]]) || $fail("«Что нового», версия $ver: неизвестный значок или цвет «{$item[0]}», «{$item[1]}»");
    }
}

/* ---------- Итог ---------- */

foreach ($notes as $n) {
    echo "Замечание: $n\n";
}
if ($errors) {
    echo 'Найдено ошибок: ' . count($errors) . "\n - " . implode("\n - ", $errors) . "\n";
    exit(1);
}
echo 'Самопроверка пройдена: файлов PHP ' . count($php) . ', разделов ' . count($routes) . ', действий ' . count(api_actions('x')) . ', команд помощника ' . count($commands) . ".\n";
