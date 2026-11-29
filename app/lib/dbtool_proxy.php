<?php
/**
 * Работа с базами данных (Adminer) за входом в панель.
 *
 * Сам Adminer — отдельная служба от пользователя без прав на 127.0.0.1: снаружи к ней нет адреса.
 * Этот файл пропускает к ней только вошедшего в панель пользователя и передаёт запрос как есть.
 * Сессию панели Adminer не получает; пароль от базы человек вводит в нём сам.
 */
declare(strict_types=1);

require __DIR__ . '/app.php';
session_boot();
$me = current_user();
if ($me === null) {
    header('Location: /?p=login');
    exit;
}
if (!can('manager') && !can_site()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('У вашей роли нет доступа к базам данных.');
}
session_write_close();
@set_time_limit(600);

const DBTOOL_BACKEND = 'http://127.0.0.1:18894/dbtool.php';
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$headers = [];
foreach (['HTTP_ACCEPT' => 'Accept', 'HTTP_ACCEPT_LANGUAGE' => 'Accept-Language', 'HTTP_USER_AGENT' => 'User-Agent', 'HTTP_X_REQUESTED_WITH' => 'X-Requested-With'] as $k => $name) {
    if (isset($_SERVER[$k]) && !preg_match('/[\r\n]/', (string) $_SERVER[$k])) {
        $headers[] = $name . ': ' . $_SERVER[$k];
    }
}
// Свои куки Adminer передаём, куку входа в панель — нет
$cookies = [];
foreach ($_COOKIE as $k => $v) {
    if (is_string($v) && strpos((string) $k, 'adminer') === 0) {
        $cookies[] = $k . '=' . rawurlencode($v);
    }
}
if ($cookies) {
    $headers[] = 'Cookie: ' . implode('; ', $cookies);
}
$body = null;
if ($method === 'POST') {
    $type = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if (stripos($type, 'multipart/form-data') === 0) { // загрузка файла: PHP уже разобрал форму, собираем её заново
        $boundary = '----dewiar' . bin2hex(random_bytes(12));
        $body = '';
        $flat = function ($data, string $prefix = '') use (&$flat): array {
            $out = [];
            foreach ((array) $data as $k => $v) {
                $name = $prefix === '' ? (string) $k : $prefix . '[' . $k . ']';
                if (is_array($v)) {
                    $out = array_merge($out, $flat($v, $name));
                } else {
                    $out[] = [$name, (string) $v];
                }
            }
            return $out;
        };
        foreach ($flat($_POST) as [$name, $value]) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"" . str_replace(['"', "\r", "\n"], ['%22', '', ''], $name) . "\"\r\n\r\n$value\r\n";
        }
        $addFile = function (string $name, array $f) use (&$body, $boundary): void {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"\"\r\nContent-Type: application/octet-stream\r\n\r\n\r\n";
                return;
            }
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"" . str_replace(['"', "\r", "\n"], ['%22', '', ''], (string) $f['name']) . "\"\r\nContent-Type: application/octet-stream\r\n\r\n"
                . file_get_contents((string) $f['tmp_name']) . "\r\n";
        };
        foreach ($_FILES as $field => $f) {
            $field = str_replace(['"', "\r", "\n"], '', (string) $field);
            if (is_array($f['name'])) { // несколько файлов в одном поле: sql_file[]
                foreach ($f['name'] as $i => $_) {
                    $addFile($field . '[]', ['name' => $f['name'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i]]);
                }
            } else {
                $addFile($field, $f);
            }
        }
        $body .= "--$boundary--\r\n";
        $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
    } else {
        $body = (string) file_get_contents('php://input');
        $headers[] = 'Content-Type: ' . ($type !== '' && !preg_match('/[\r\n]/', $type) ? $type : 'application/x-www-form-urlencoded');
    }
}
$query = (string) ($_SERVER['QUERY_STRING'] ?? '');
$ctx = stream_context_create(['http' => ['method' => $method === 'POST' ? 'POST' : 'GET', 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 600]]);
$fp = @fopen(DBTOOL_BACKEND . ($query !== '' ? '?' . $query : ''), 'rb', false, $ctx);
if (!$fp) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Базы данных</title><body style="font:16px/1.5 system-ui,sans-serif;max-width:560px;margin:60px auto;padding:0 20px;color:#1f2a3a">'
        . '<h1 style="font-size:1.4rem">Работа с базами данных не включена</h1><p>Её включает администратор панели: «Данные» → «Базы данных» → «Включить работу с таблицами».</p><p><a href="/?p=databases">Вернуться в панель</a></p>';
    exit;
}
foreach ($http_response_header ?? [] as $i => $line) {
    if ($i === 0) {
        http_response_code(preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) ? (int) $m[1] : 200);
        continue;
    }
    if (preg_match('/^(Content-Type|Set-Cookie|Location|Content-Disposition|Cache-Control|Expires|Pragma|Content-Security-Policy|X-Frame-Options|X-Content-Type-Options|Referrer-Policy|X-XSS-Protection):/i', $line)) {
        header($line, stripos($line, 'Set-Cookie:') !== 0);
    }
}
fpassthru($fp);
fclose($fp);
