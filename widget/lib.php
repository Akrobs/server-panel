<?php
/**
 * ИИ-виджет для сайтов: общие функции службы ответов и сканера.
 *
 * Этот код работает от отдельного пользователя без прав (dewiar-widget). У него нет доступа ни к панели,
 * ни к помощнику панели, ни к файлам сайтов: только к своей папке с индексами и к копии настроек ИИ.
 * Модель здесь ничего не выполняет и ничего не читает с сервера: она получает только текст страниц сайта.
 */
declare(strict_types=1);

const W_DATA = '/var/lib/dewiar-widget';
const W_DOMAIN_RE = '/^(?=.{1,253}$)[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)+$/';

function w_site_dir(string $domain): string
{
    return W_DATA . '/sites/' . $domain;
}

function w_json(string $file): ?array
{
    $d = json_decode((string) @file_get_contents($file), true);
    return is_array($d) ? $d : null;
}

function w_put(string $file, array $d): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    @chmod($tmp, 0640);
    rename($tmp, $file);
}

/** Настройки виджета сайта с подставленными значениями по умолчанию. */
function w_cfg(string $domain): ?array
{
    if (!preg_match(W_DOMAIN_RE, $domain)) {
        return null;
    }
    $c = w_json(w_site_dir($domain) . '/config.json');
    if ($c === null) {
        return null;
    }
    return $c + ['on' => false, 'title' => 'Помощник сайта', 'greeting' => 'Здравствуйте! Задайте вопрос о сайте, я отвечу по его материалам.', 'color' => '#0c7c72', 'side' => 'right',
        'limit_day' => 300, 'contact' => '', 'extra' => '', 'max_pages' => 150, 'skip' => '', 'avatar' => '', 'names' => [$domain], 'scheme' => 'https', 'ip' => '127.0.0.1', 'port' => 443];
}

/* ---------- Слова и поиск ---------- */

/**
 * Основы слов текста. Грубо, но без словарей: у слова отбрасывается одно частое окончание, остаток
 * обрезается до 5 букв. Поэтому «срок», «сроки» и «срокам», «доставка» и «доставить» дают одну основу.
 */
function w_stems(string $text): array
{
    static $stop = null;
    if ($stop === null) {
        $stop = array_flip(['и', 'в', 'во', 'на', 'не', 'но', 'что', 'как', 'это', 'то', 'за', 'по', 'из', 'от', 'до', 'для', 'при', 'или', 'ли', 'же', 'бы', 'мы', 'вы', 'он', 'она', 'они', 'оно', 'его', 'ее', 'её', 'их',
            'так', 'все', 'всё', 'этот', 'эта', 'эти', 'тот', 'если', 'есть', 'был', 'была', 'были', 'быть', 'у', 'о', 'об', 'со', 'к', 'ко', 'с', 'а', 'я', 'ты', 'мне', 'меня', 'вас', 'вам', 'нас', 'нам', 'где', 'когда',
            'можно', 'нужно', 'какой', 'какая', 'какие', 'сколько', 'ваш', 'ваша', 'ваши', 'the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'for', 'is', 'are', 'was', 'be', 'it', 'this', 'that', 'with', 'as', 'at',
            'by', 'from', 'you', 'your', 'we', 'our', 'do', 'does', 'can', 'how', 'what', 'i']);
    }
    $out = [];
    if (!preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $m)) {
        return $out;
    }
    foreach ($m[0] as $w) {
        if (isset($stop[$w])) {
            continue;
        }
        $len = mb_strlen($w);
        if (preg_match('/^[a-z]+$/', $w)) { // латиница: отбрасываем частые окончания
            $w = $len > 4 ? rtrim((string) preg_replace('/(ing|ed|es|s)$/', '', $w), 'e') : $w;
            $out[] = substr($w, 0, 7);
        } elseif (ctype_digit($w)) {
            $out[] = $w;
        } elseif ($len >= 2) {
            if ($len >= 4 && preg_match('/^(.{3,}?)(иями|ями|ами|ыми|ими|его|ого|ему|ому|ее|ие|ые|ое|ей|ий|ый|ой|ем|им|ым|ом|ах|ях|ам|ям|ую|юю|ая|яя|ов|ев|ть|а|я|ы|и|у|ю|о|е|ь)$/u', $w, $mm)) {
                $w = $mm[1];
            }
            $out[] = mb_substr($w, 0, 5);
        }
    }
    return $out;
}

/** Запись индекса для одного фрагмента текста. */
function w_chunk(string $url, string $title, string $text): array
{
    $tf = array_count_values(w_stems($text));
    foreach (array_unique(w_stems($title)) as $s) { // слова заголовка страницы весят больше
        $tf[$s] = ($tf[$s] ?? 0) + 2;
    }
    return ['u' => $url, 't' => $title, 'x' => $text, 's' => $tf, 'n' => array_sum($tf)];
}

/** Поиск фрагментов по вопросу (BM25). Возвращает лучшие фрагменты, самые подходящие первыми. */
function w_search(array $index, string $query, int $limit = 6): array
{
    $chunks = (array) ($index['chunks'] ?? []);
    $q = array_unique(w_stems($query));
    if (!$chunks || !$q) {
        return [];
    }
    $n = count($chunks);
    $avg = max(1, (float) ($index['avg'] ?? 100));
    $df = (array) ($index['df'] ?? []);
    $scores = [];
    foreach ($chunks as $i => $c) {
        $score = 0.0;
        foreach ($q as $term) {
            $tf = (int) ($c['s'][$term] ?? 0);
            if ($tf > 0) {
                $idf = log(1 + ($n - (int) ($df[$term] ?? 1) + 0.5) / ((int) ($df[$term] ?? 1) + 0.5));
                $score += $idf * $tf * 2.5 / ($tf + 1.5 * (0.25 + 0.75 * (int) $c['n'] / $avg));
            }
        }
        if ($score > 0) {
            $scores[$i] = $score;
        }
    }
    arsort($scores);
    $out = [];
    $best = $scores ? (float) reset($scores) : 0;
    foreach ($scores as $i => $score) {
        if (count($out) >= $limit || $score < $best * 0.25) { // слабые совпадения только путают модель
            break;
        }
        $out[] = $chunks[$i];
    }
    return $out;
}

/* ---------- Запросы наружу ---------- */

/** Запрос через программу curl. Возвращает [код ответа, тело, ошибка]. Ключ и прокси передаются через закрытый файл, а не в командной строке. */
function w_http(string $method, string $url, array $headers, ?string $body, string $proxy, int $timeout, array $extra = []): array
{
    $q = function (string $s): string {
        return '"' . addcslashes($s, "\\\"") . '"';
    };
    $conf = (string) tempnam(sys_get_temp_dir(), 'dwg');
    chmod($conf, 0600);
    $lines = array_merge(['url = ' . $q($url), 'request = ' . $q($method), 'silent', 'show-error', 'max-time = ' . $timeout, 'connect-timeout = ' . min(10, $timeout), 'write-out = "\n%{http_code}"'], $extra);
    foreach ($headers as $h) {
        $lines[] = 'header = ' . $q($h);
    }
    if ($proxy !== '') {
        $lines[] = 'proxy = ' . $q($proxy);
    }
    $bodyFile = null;
    if ($body !== null) {
        $bodyFile = (string) tempnam(sys_get_temp_dir(), 'dwg');
        chmod($bodyFile, 0600);
        file_put_contents($bodyFile, $body);
        $lines[] = 'data-binary = ' . $q('@' . $bodyFile);
    }
    file_put_contents($conf, implode("\n", $lines) . "\n");
    $p = @proc_open(['curl', '-q', '-K', $conf], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        @unlink($conf);
        return [0, '', 'не удалось запустить curl'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = trim((string) stream_get_contents($pipes[2]));
    proc_close($p);
    @unlink($conf);
    if ($bodyFile) {
        @unlink($bodyFile);
    }
    $pos = strrpos($out, "\n");
    $code = $pos === false ? 0 : (int) substr($out, $pos + 1);
    return [$code, $pos === false ? '' : substr($out, 0, $pos), $code === 0 ? ($err !== '' ? $err : 'нет ответа') : ''];
}

/**
 * Вопрос к подключённому ИИ. $ai — копия настроек из панели: вид поставщика, адрес, ключ, модель, прокси.
 * Возвращает [текст ответа, ошибка].
 */
function w_ask(array $ai, string $system, array $messages): array
{
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $headers = ['Content-Type: application/json'];
    if (($ai['type'] ?? '') === 'anthropic') {
        $url = $ai['base'] . '/messages';
        $body = ['model' => $ai['model'], 'max_tokens' => 900, 'system' => $system, 'messages' => $messages];
        if (($ai['key'] ?? '') !== '') {
            array_push($headers, 'x-api-key: ' . $ai['key'], 'anthropic-version: 2023-06-01');
            if (!empty($ai['own'])) { // посредники ждут ключ то в x-api-key, то в Authorization, как его шлёт Claude Code
                $headers[] = 'Authorization: Bearer ' . $ai['key'];
            }
        }
    } else {
        $url = $ai['base'] . '/chat/completions';
        $body = ['model' => $ai['model'], 'messages' => array_merge([['role' => 'system', 'content' => $system]], $messages), 'stream' => false];
        if (($ai['key'] ?? '') !== '') {
            $headers[] = 'Authorization: Bearer ' . $ai['key'];
        }
    }
    if (is_array($ai['extra'] ?? null)) { // параметры запроса из названия модели: «модель@параметр=значение»
        $body = array_merge($body, array_diff_key($ai['extra'], array_flip(['model', 'messages', 'system', 'stream'])));
    }
    if (stripos((string) parse_url((string) $ai['base'], PHP_URL_HOST), 'opencode.ai') !== false) { // OpenCode просит один номер на разговор: берём его по первому сообщению
        $headers[] = 'x-opencode-session: ses_' . substr(hash('sha256', json_encode($messages[0] ?? '') . '|' . ($ai['key'] ?? '')), 0, 24);
    }
    [$code, $resp, $err] = w_http('POST', $url, $headers, (string) json_encode($body, $json), (string) ($ai['proxy'] ?? ''), 90, ['location']);
    $d = json_decode($resp, true);
    if ($err !== '' || $code !== 200 || !is_array($d)) {
        $msg = is_array($d) ? ($d['error']['message'] ?? ($d['message'] ?? '')) : '';
        return ['', $err !== '' ? $err : 'поставщик ИИ ответил кодом ' . $code . (is_string($msg) && $msg !== '' ? ': ' . mb_substr($msg, 0, 200) : '')];
    }
    $text = '';
    if (isset($d['content']) && is_array($d['content'])) {
        foreach ($d['content'] as $part) {
            $text .= ($part['type'] ?? '') === 'text' ? (string) ($part['text'] ?? '') : '';
        }
    } else {
        $c = $d['choices'][0]['message']['content'] ?? '';
        if (is_array($c)) {
            foreach ($c as $part) {
                $text .= is_array($part) ? (string) ($part['text'] ?? '') : '';
            }
        } else {
            $text = (string) $c;
        }
    }
    $text = trim((string) preg_replace('~<think>.*?</think>~su', '', $text)); // рассуждения модели посетителю не показываем
    return $text !== '' ? [$text, ''] : ['', 'модель вернула пустой ответ'];
}
