<?php
/**
 * Ежедневная сводка в Telegram: что случилось за сутки и что скоро потребует внимания.
 *
 * Сводка собирается из того, что панель уже знает: происшествия, состояние сайтов и своих проверок, сроки
 * сертификатов, соседние серверы, диск, память и нагрузка. Написана обычными словами и без ИИ: только то,
 * что следует из данных.
 *
 * Прогноз по диску. Раз в сутки панель запоминает, сколько места занято. Когда замеров хватает (не меньше трёх
 * за двое суток и больше), по ним проводится прямая: если место убывает, сводка говорит, через сколько дней оно
 * закончится при таком же росте. Это оценка, а не обещание: разовая большая выгрузка её исказит.
 */

const DIGEST_STATE = '/var/lib/dewiar-checks/digest.json';

function digest_state(): array
{
    $s = json_decode((string) @file_get_contents(DIGEST_STATE), true);
    return (is_array($s) ? $s : []) + ['day' => '', 'disk' => []];
}

function digest_state_save(array $s): void
{
    if (!is_dir(dirname(DIGEST_STATE))) {
        mkdir(dirname(DIGEST_STATE), 0700, true);
    }
    file_put_contents(DIGEST_STATE, json_encode($s), LOCK_EX);
    @chmod(DIGEST_STATE, 0600);
}

/** Через сколько суток закончится место: null, если данных мало или место не убывает. */
function digest_disk_days(array $samples, float $free): ?int
{
    $n = count($samples);
    if ($n < 3 || $samples[$n - 1][0] - $samples[0][0] < 2 * 86400) {
        return null;
    }
    $mx = array_sum(array_column($samples, 0)) / $n;
    $my = array_sum(array_column($samples, 1)) / $n;
    $num = 0.0;
    $den = 0.0;
    foreach ($samples as $p) {
        $num += ($p[0] - $mx) * ($p[1] - $my);
        $den += ($p[0] - $mx) ** 2;
    }
    $perDay = $den > 0 ? $num / $den * 86400 : 0; // прирост занятого места, байт в сутки
    if ($perDay < 50 * 1048576) { // меньше 50 МБ в сутки — считать нечего
        return null;
    }
    return (int) floor($free / $perDay);
}

function digest_plural(int $n, string $one, string $few, string $many): string
{
    $m10 = $n % 10;
    $m100 = $n % 100;
    return $m10 === 1 && $m100 !== 11 ? $one : ($m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14) ? $few : $many);
}

function digest_dur(int $sec): string
{
    $m = max(1, (int) round($sec / 60));
    if ($m >= 2880) {
        return floor($m / 1440) . ' дн.';
    }
    return $m < 60 ? "$m мин" : floor($m / 60) . ' ч' . ($m % 60 ? ' ' . ($m % 60) . ' мин' : '');
}

function digest_text(): string
{
    $now = time();
    $t = ['🖥 ' . gethostname() . ' — сводка за сутки'];
    // Происшествия
    $inc = inc_build();
    $list = array_values(array_filter($inc['incidents'], function ($i) use ($now) {
        return $i['ongoing'] || $i['end'] >= $now - 86400;
    }));
    if (!$list) {
        $t[] = '✅ Происшествий не было.';
    } else {
        $t[] = '⚠️ ' . count($list) . ' ' . digest_plural(count($list), 'происшествие', 'происшествия', 'происшествий') . ':';
        foreach (array_slice($list, 0, 5) as $i) {
            $f = $i['subjects'][0];
            $who = ($f['kind'] === 'site' ? 'сайт ' . $f['name'] : 'проверка «' . $f['name'] . '»') . (count($i['subjects']) > 1 ? ' и ещё ' . (count($i['subjects']) - 1) : '');
            $t[] = '• ' . date('H:i', $f['from']) . ' ' . $who . ($i['ongoing'] ? ' — идёт до сих пор' : ', длилось ' . digest_dur($i['end'] - $f['from']));
        }
        if (count($list) > 5) {
            $t[] = '• и ещё ' . (count($list) - 5);
        }
    }
    // Сайты и проверки сейчас
    $sites = sitecheck_report();
    if ($sites) {
        $bad = array_values(array_filter($sites, function ($x) {
            return $x['state'] === 'bad';
        }));
        $t[] = 'Сайты: работают ' . (count($sites) - count($bad)) . ' из ' . count($sites) . ($bad ? '. Не работают: ' . implode(', ', array_slice(array_column($bad, 'domain'), 0, 5)) . (count($bad) > 5 ? ' и ещё ' . (count($bad) - 5) : '') : '') . '.';
    }
    $own = array_values(array_filter(own_report()['checks'], function ($c) {
        return $c['on'];
    }));
    if ($own) {
        $bad = array_values(array_filter($own, function ($c) {
            return in_array($c['state'], ['bad', 'wait'], true);
        }));
        $t[] = 'Свои проверки: проходят ' . (count($own) - count($bad)) . ' из ' . count($own) . ($bad ? '. Не проходят или ждут: ' . implode(', ', array_slice(array_column($bad, 'name'), 0, 5)) : '') . '.';
    }
    $lost = [];
    $nodes = nodes_read();
    foreach (nodes_state() as $id => $s) {
        if (isset($nodes[$id]) && !$s['ok']) {
            $lost[] = $nodes[$id]['name'];
        }
    }
    if ($nodes) {
        $t[] = 'Соседние серверы: на связи ' . (count($nodes) - count($lost)) . ' из ' . count($nodes) . ($lost ? '. Нет связи: ' . implode(', ', $lost) : '') . '.';
    }
    // Что скоро потребует внимания
    $soon = [];
    $seen = [];
    foreach (load_sites(true) as $s) {
        if (!$s['cert_info'] || isset($seen[$s['cert']])) {
            continue;
        }
        $seen[$s['cert']] = true;
        $days = (int) floor(($s['cert_info']['not_after'] - $now) / 86400);
        if ($days <= 14) {
            $soon[] = [$days, 'Сертификат ' . $s['domain'] . ($days < 0 ? ' истёк' : ' истекает через ' . $days . ' ' . digest_plural($days, 'день', 'дня', 'дней'))];
        }
    }
    sort($soon);
    $soon = array_column(array_slice($soon, 0, 5), 1);
    $total = (float) @disk_total_space('/');
    $free = (float) @disk_free_space('/');
    $pct = $total > 0 ? round(100 * ($total - $free) / $total) : 0;
    $days = digest_disk_days(digest_state()['disk'], $free);
    if ($days !== null && $days <= 60) {
        $soon[] = "Диск заполнен на $pct%. При нынешнем росте место закончится примерно через $days " . digest_plural($days, 'день', 'дня', 'дней');
    } elseif ($pct >= 85) {
        $soon[] = "Диск заполнен на $pct%";
    }
    if ($soon) {
        $t[] = 'Скоро потребует внимания:';
        foreach ($soon as $x) {
            $t[] = '• ' . $x;
        }
    } else {
        $t[] = 'Срочного впереди нет: сертификаты действуют, места на диске хватает.';
    }
    // Ресурсы
    $mem = [];
    foreach (@file('/proc/meminfo') ?: [] as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
            $mem[$m[1]] = (int) $m[2];
        }
    }
    $memPct = !empty($mem['MemTotal']) ? round(100 * ($mem['MemTotal'] - ($mem['MemAvailable'] ?? 0)) / $mem['MemTotal']) : 0;
    $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [0, 0, 0]) : [0, 0, 0];
    $cpus = max(1, preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo')));
    $t[] = 'Сейчас: нагрузка ' . number_format($load[1], 2, ',', '') . ' на ' . $cpus . ' ' . digest_plural($cpus, 'ядро', 'ядра', 'ядер') . ", память $memPct%, диск $pct%.";
    return implode("\n", $t);
}

/** Раз в сутки запоминает занятое место (для прогноза) и, если сводка включена и её час настал, отправляет её. */
function digest_tick(): void
{
    $s = digest_state();
    $now = time();
    $last = $s['disk'] ? (int) end($s['disk'])[0] : 0;
    if ($now - $last >= 20 * 3600) {
        $s['disk'][] = [$now, (float) @disk_total_space('/') - (float) @disk_free_space('/')];
        $s['disk'] = array_slice($s['disk'], -30);
        digest_state_save($s);
    }
    $c = alerts_cfg();
    $r = $c['rules']['digest'] ?? ['on' => false, 'value' => 9];
    if (!$c['enabled'] || !$r['on'] || !license_allows('alerts') || (int) date('G') < (int) $r['value'] || $s['day'] === date('Y-m-d')) {
        return;
    }
    [$ok] = alerts_send(digest_text());
    if ($ok) { // не доставлено — попробуем при следующем запуске, через 5 минут
        $s['day'] = date('Y-m-d');
        digest_state_save($s);
    }
}

function digest_dispatch(string $cmd, array $argv): bool
{
    switch ($cmd) {
        case 'alerts-digest': // «Прислать сводку сейчас»: вне расписания, отметку о сегодняшней сводке не трогает
            $text = digest_text();
            [$ok, $res] = alerts_send($text);
            echo $ok ? "Сводка отправлена в Telegram:\n\n" : 'Отправить не удалось (' . (is_string($res) ? $res : 'ошибка') . "). Вот что было бы в сводке:\n\n", $text, "\n";
            exit($ok ? 0 : 1);
        case 'digest-text':
            echo digest_text(), "\n";
            return true;
    }
    return false;
}
