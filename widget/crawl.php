<?php
/**
 * Сканер сайта для ИИ-виджета: обходит страницы сайта и строит поисковый индекс.
 * Запускается от пользователя без прав. Сайт открывается прямо на этом сервере (как при проверке доступности),
 * поэтому сканирование работает и в закрытой сети. Читаются только обычные страницы, доступные любому посетителю.
 *
 * Запуск: php crawl.php <домен>
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$domain = strtolower((string) ($argv[1] ?? ''));
$cfg = w_cfg($domain);
if ($cfg === null) {
    fwrite(STDERR, "Для этого сайта виджет не настроен\n");
    exit(1);
}
$dir = w_site_dir($domain);
$lock = fopen("$dir/scan.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // сканирование уже идёт
}
$started = time();
$status = function (string $state, int $pages, int $chunks, string $error = '') use ($dir, $started): void {
    w_put("$dir/status.json", ['state' => $state, 'pages' => $pages, 'chunks' => $chunks, 'started' => $started, 'time' => time(), 'error' => $error]);
};
$status('running', 0, 0);

$names = array_values(array_filter(array_map('strval', (array) $cfg['names']), function ($n) {
    return (bool) preg_match(W_DOMAIN_RE, $n);
})) ?: [$domain];
$scheme = $cfg['scheme'] === 'http' ? 'http' : 'https';
$port = (int) $cfg['port'];
$ip = filter_var($cfg['ip'], FILTER_VALIDATE_IP) ? (string) $cfg['ip'] : '127.0.0.1';
$base = "$scheme://$domain" . ($port !== ($scheme === 'https' ? 443 : 80) ? ":$port" : ''); // сайт на нестандартном порту
$max = max(5, min(500, (int) $cfg['max_pages']));
$skip = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $cfg['skip']) ?: [])));
$resolve = [];
foreach ($names as $n) { // все имена сайта ведут на этот же сервер
    $resolve[] = 'resolve = "' . $n . ':' . $port . ':' . $ip . '"';
}

/** Загрузка страницы. Возвращает [код, тип содержимого, итоговый адрес, тело]. */
$fetch = function (string $url) use ($resolve): array {
    [$code, $out] = w_http('GET', $url, ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9', 'User-Agent: DewiarPanel-Widget/1.0'], null, '', 15,
        array_merge($resolve, ['location', 'max-redirs = 3', 'max-filesize = 3000000', 'insecure', 'compressed', 'write-out = "\n%{content_type}\t%{url_effective}\n%{http_code}"']));
    $pos = strrpos($out, "\n");
    $meta = $pos === false ? '' : substr($out, $pos + 1);
    $body = $pos === false ? '' : substr($out, 0, $pos);
    [$type, $final] = array_pad(explode("\t", $meta, 2), 2, '');
    return [$code, strtolower($type), $final, $body];
};

/** Приводит ссылку к полному адресу этого сайта или возвращает null, если она ведёт не сюда или не на страницу. */
$normalize = function (string $href, string $from) use ($names, $base, $skip): ?string {
    $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($href === '' || $href[0] === '#' || preg_match('~^(mailto|tel|javascript|data|ftp|whatsapp|viber|tg|skype):~i', $href)) {
        return null;
    }
    if (strpos($href, '//') === 0) {
        $href = 'https:' . $href;
    }
    if (!preg_match('~^https?://~i', $href)) {
        $p = parse_url($from);
        $path = $href[0] === '/' ? $href : preg_replace('~[^/]*$~', '', (string) ($p['path'] ?? '/')) . $href;
        $href = $base . $path;
    }
    $u = parse_url($href);
    if (!$u || !in_array(strtolower((string) ($u['host'] ?? '')), $names, true)) {
        return null;
    }
    $path = (string) ($u['path'] ?? '/');
    $parts = [];
    foreach (explode('/', $path) as $seg) { // убираем ./ и ../
        if ($seg === '..') {
            array_pop($parts);
        } elseif ($seg !== '.' && $seg !== '') {
            $parts[] = $seg;
        }
    }
    $path = '/' . implode('/', $parts) . (substr($path, -1) === '/' && $parts ? '/' : '');
    if (preg_match('~\.(jpe?g|png|gif|webp|svg|ico|bmp|pdf|zip|rar|7z|gz|tar|exe|dmg|apk|mp[34]|avi|mov|webm|ogg|wav|css|js|json|xml|rss|woff2?|ttf|eot|docx?|xlsx?|pptx?|csv|txt)$~i', $path)) {
        return null;
    }
    if (preg_match('~^/(dewiar-ai|wp-admin|wp-login|wp-json|admin|administrator|login|logout|signin|signup|register|cart|checkout|basket|search|feed|cgi-bin|api)(/|$|\.)~i', $path)) {
        return null;
    }
    foreach ($skip as $s) {
        if ($s !== '' && strpos($path, $s) === 0) {
            return null;
        }
    }
    $query = (string) ($u['query'] ?? '');
    if ($query !== '' && (strlen($query) > 60 || substr_count($query, '&') > 1 || preg_match('~(^|&)(sort|order|filter|utm_|session|sid|add|action|replytocom|share|print)~i', $query))) {
        return null; // бесконечные варианты одной и той же страницы
    }
    return $base . $path . ($query !== '' ? '?' . $query : '');
};

/** Текст страницы без разметки: [заголовок, абзацы]. */
$extract = function (string $html, string $type): array {
    $charset = preg_match('~charset=["\']?([a-z0-9_\-]+)~i', $type, $m) || preg_match('~<meta[^>]+charset=["\']?([a-z0-9_\-]+)~i', $html, $m) ? strtolower($m[1]) : 'utf-8';
    if ($charset !== 'utf-8' && $charset !== 'utf8') {
        $conv = @iconv($charset, 'UTF-8//IGNORE', $html);
        $html = $conv !== false ? $conv : $html;
    }
    if (!mb_check_encoding($html, 'UTF-8')) {
        $html = (string) @iconv('windows-1251', 'UTF-8//IGNORE', $html);
    }
    $title = preg_match('~<title[^>]*>(.*?)</title>~si', $html, $m) ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    $desc = preg_match('~<meta[^>]+name=["\']description["\'][^>]*content=["\']([^"\']+)~i', $html, $m) ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    $html = (string) preg_replace('~<(head|script|style|noscript|svg|template|iframe|select|textarea|canvas)\b[^>]*>.*?</\1>~si', ' ', $html);
    $html = (string) preg_replace('~<!--.*?-->~s', ' ', $html);
    $html = (string) preg_replace('~<(br|/p|/div|/li|/h[1-6]|/tr|/section|/article|/header|/footer|/nav|/ul|/ol|/table|/blockquote|/dd|/dt|/figcaption)\b[^>]*>~i', "\n", $html);
    $html = (string) preg_replace('~</t[dh]>~i', ' | ', $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $paras = [];
    foreach (explode("\n", $text) as $line) {
        $line = trim((string) preg_replace('/[ \t\x{00A0}\r]+/u', ' ', $line), " |\t");
        if (mb_strlen($line) >= 3) {
            $paras[] = mb_substr($line, 0, 2000);
        }
    }
    if ($desc !== '') {
        array_unshift($paras, $desc);
    }
    return [mb_substr((string) preg_replace('/\s+/u', ' ', $title), 0, 160), $paras];
};

$queue = [$base . '/'];
$seen = [$base . '/' => true];
// Карта сайта помогает найти страницы, на которые нет ссылок с главной
[$code, , , $sm] = $fetch($base . '/sitemap.xml');
if ($code === 200 && preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~i', $sm, $m)) {
    foreach (array_slice($m[1], 0, $max * 2) as $loc) {
        $u = $normalize($loc, $base . '/');
        if ($u !== null && !isset($seen[$u])) {
            $seen[$u] = true;
            $queue[] = $u;
        }
    }
}

$chunks = [];
$paraSeen = []; // абзац => на скольких страницах встретился: меню и подвал не размножаем
$pages = 0;
$fails = 0;
while ($queue && $pages < $max && time() - $started < 900) {
    $url = array_shift($queue);
    [$code, $type, $final, $body] = $fetch($url);
    if ($code !== 200 || strpos($type, 'html') === false || $body === '') {
        $fails++;
        if ($pages === 0 && !$queue) {
            $status('error', 0, 0, $code === 0 ? 'Сервер не смог открыть сайт ' . $base . '/' : 'Главная страница сайта ответила кодом ' . $code . ($code === 200 ? ', но это не HTML-страница' : ''));
            exit(1);
        }
        continue;
    }
    if ($final !== '' && $normalize($final, $url) === null) {
        continue; // перенаправление за пределы сайта
    }
    $pages++;
    if (preg_match_all('~<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']~i', $body, $m)) {
        foreach ($m[1] as $href) {
            $u = $normalize($href, $final !== '' ? $final : $url);
            if ($u !== null && !isset($seen[$u]) && count($seen) < $max * 6) {
                $seen[$u] = true;
                $queue[] = $u;
            }
        }
    }
    [$title, $paras] = $extract($body, $type);
    $buf = '';
    $flush = function () use (&$buf, &$chunks, $url, $title): void {
        if (mb_strlen($buf) >= 40) {
            $chunks[] = w_chunk($url, $title, trim($buf));
        }
        $buf = '';
    };
    foreach ($paras as $p) {
        $h = md5($p);
        $paraSeen[$h] = ($paraSeen[$h] ?? 0) + 1;
        if ($paraSeen[$h] > 1 && mb_strlen($p) < 400) {
            continue; // повторяющийся блок (меню, подвал): достаточно одного раза
        }
        if (mb_strlen($buf) + mb_strlen($p) > 900) {
            $flush();
        }
        $buf .= ($buf !== '' ? "\n" : '') . $p;
    }
    $flush();
    if ($pages % 5 === 0) {
        $status('running', $pages, count($chunks));
    }
    if (count($chunks) > 6000) {
        break;
    }
    usleep(120000); // не нагружаем сайт
}

// Сведения, которые владелец добавил сам: цены, условия, ответы на частые вопросы
$extra = trim((string) $cfg['extra']);
if ($extra !== '') {
    $buf = '';
    foreach (preg_split('/\n\s*\n/u', $extra) ?: [] as $p) {
        $p = trim($p);
        if ($p === '') {
            continue;
        }
        if (mb_strlen($buf) + mb_strlen($p) > 900 && $buf !== '') {
            $chunks[] = w_chunk('', 'Сведения от владельца сайта', $buf);
            $buf = '';
        }
        $buf .= ($buf !== '' ? "\n\n" : '') . mb_substr($p, 0, 3000);
    }
    if ($buf !== '') {
        $chunks[] = w_chunk('', 'Сведения от владельца сайта', $buf);
    }
}

if (!$chunks) {
    $status('error', $pages, 0, 'На страницах сайта не нашлось текста. Если сайт строит страницы скриптами в браузере, добавьте сведения вручную в поле «Свои материалы».');
    exit(1);
}
$df = [];
$total = 0;
foreach ($chunks as $c) {
    $total += $c['n'];
    foreach ($c['s'] as $term => $_) {
        $df[$term] = ($df[$term] ?? 0) + 1;
    }
}
$home = '';
foreach ($chunks as $c) {
    if ($c['u'] === $base . '/') {
        $home = $c['t'];
        break;
    }
}
w_put("$dir/index.json", ['domain' => $domain, 'time' => time(), 'pages' => $pages, 'avg' => $total / count($chunks), 'title' => $home, 'df' => $df, 'chunks' => $chunks]);
$status('done', $pages, count($chunks), $pages >= $max ? 'Достигнут предел в ' . $max . ' страниц: остальные страницы в индекс не попали. Предел можно поднять в настройках виджета.' : '');
