<?php
// Маршрутизатор встроенного сервера PHP: статика из /assets, всё остальное — в index.php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (strpos($path, '/assets/') === 0 && strpos($path, '..') === false && is_file(__DIR__ . $path)) {
    return false;
}
if ($path === '/dbtool.php') { // работа с базами данных: только для вошедших, см. lib/dbtool_proxy.php
    require __DIR__ . '/../lib/dbtool_proxy.php';
    return;
}
require __DIR__ . '/index.php';
