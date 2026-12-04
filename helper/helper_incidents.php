<?php
/**
 * Разбор происшествий: что сломалось первым, что за ним и что было в журналах в эту минуту.
 *
 * Новых измерений нет. Происшествия восстанавливаются из истории, которую панель и так ведёт: проверки сайтов
 * и свои проверки (раз в 5 минут, за последние сутки). Подряд идущие неудачи одного сайта или проверки — отрезок;
 * отрезки, которые перекрываются по времени, складываются в одно происшествие. Первым считается тот, кто отказал раньше.
 *
 * Точность — 5 минут: известно, что отказ случился между двумя соседними проверками, а не в какую секунду.
 * То, что не работает всё время наблюдения, происшествием не считается и показывается отдельно: у него нет начала.
 *
 * К происшествию прикладываются строки журналов за те же минуты (журнал ошибок сайта, журналы nginx, PHP и базы
 * из systemd). Пароли, токены и почтовые адреса в них вычищаются так же, как в диагностическом пакете.
 */

const INC_GAP = 600;   // отрезки ближе 10 минут друг к другу — одно происшествие
const INC_FRESH = 900; // последняя неудача свежее 15 минут — происшествие ещё идёт

/** Отрезки неудач в одной истории. $bad($row) → причина или null. Возвращает [[от, до, идёт ли, причина, когда ещё работало, с начала ли истории]]. */
function inc_spans(array $rows, callable $bad, int $now): array
{
    $out = [];
    $cur = null;
    $prevOk = 0;
    foreach (array_values($rows) as $i => $r) {
        $why = $bad($r);
        if ($why !== null) {
            if ($cur === null) {
                $cur = ['from' => (int) $r[0], 'to' => (int) $r[0], 'why' => $why, 'prev' => $prevOk, 'chronic' => $i === 0, 'end' => 0];
            }
            $cur['to'] = (int) $r[0];
        } else {
            if ($cur !== null) {
                $cur['end'] = (int) $r[0];
                $out[] = $cur + ['ongoing' => false];
                $cur = null;
            }
            $prevOk = (int) $r[0];
        }
    }
    if ($cur !== null) {
        $out[] = $cur + ['ongoing' => $now - $cur['to'] < INC_FRESH];
    }
    return $out;
}

function inc_build(): array
{
    $now = time();
    $subjects = [];
    foreach (checks_read() as $d => $rows) {
        foreach (inc_spans($rows, function ($r) {
            $st = check_state($r);
            return $st[0] === 'bad' ? $st[1] : null;
        }, $now) as $sp) {
            $subjects[] = $sp + ['kind' => 'site', 'name' => (string) $d, 'key' => 'site:' . $d];
        }
    }
    $own = own_read();
    $waits = []; // кто ждал какую проверку
    foreach (own_history() as $id => $rows) {
        if (!isset($own[$id])) {
            continue;
        }
        foreach (inc_spans($rows, function ($r) {
            return $r[1] === 'bad' ? (string) $r[4] : null;
        }, $now) as $sp) {
            $subjects[] = $sp + ['kind' => 'check', 'name' => $own[$id]['name'], 'key' => 'check:' . $id];
        }
        foreach ($rows as $r) {
            if ($r[1] === 'wait' && preg_match('/^Ждёт: «(.*)»$/u', (string) $r[4], $m)) {
                $waits[$m[1]][$own[$id]['name']] = true;
            }
        }
    }
    $chronic = [];
    $spans = [];
    foreach ($subjects as $s) {
        if ($s['chronic'] && ($s['ongoing'] || $s['end'] === 0)) {
            $chronic[] = ['kind' => $s['kind'], 'name' => $s['name'], 'why' => $s['why'], 'since' => $s['from']];
        } else {
            $spans[] = $s;
        }
    }
    usort($spans, function ($a, $b) {
        return [$a['from'], $a['kind'] === 'check' ? 0 : 1] <=> [$b['from'], $b['kind'] === 'check' ? 0 : 1]; // при равном времени первой считаем службу, а не сайт
    });
    $list = [];
    foreach ($spans as $s) {
        $last = count($list) - 1;
        $edge = $last >= 0 ? ($list[$last]['ongoing'] ? $now : $list[$last]['end']) : 0;
        if ($last >= 0 && $s['from'] <= $edge + INC_GAP) {
            $list[$last]['subjects'][] = $s;
            $list[$last]['ongoing'] = $list[$last]['ongoing'] || $s['ongoing'];
            $list[$last]['end'] = max($list[$last]['end'], $s['end'] ?: $s['to']);
        } else {
            $list[] = ['from' => $s['from'], 'prev' => $s['prev'], 'end' => $s['end'] ?: $s['to'], 'ongoing' => $s['ongoing'], 'subjects' => [$s]];
        }
    }
    foreach ($list as $i => $inc) {
        $first = $inc['subjects'][0];
        $list[$i]['id'] = substr(md5($first['key'] . ':' . $first['from']), 0, 10);
        $list[$i]['first'] = ['kind' => $first['kind'], 'name' => $first['name'], 'why' => $first['why']];
        $w = [];
        foreach ($inc['subjects'] as $s) {
            if ($s['kind'] === 'check') {
                $w += $waits[$s['name']] ?? [];
            }
        }
        $list[$i]['waited'] = array_keys($w);
        $seen = []; // один и тот же сайт мог отказать несколько раз подряд: показываем его один раз, с числом повторов
        foreach ($inc['subjects'] as $s) {
            $k = $s['key'];
            if (!isset($seen[$k])) {
                $seen[$k] = ['kind' => $s['kind'], 'name' => $s['name'], 'why' => $s['why'], 'from' => $s['from'], 'prev' => $s['prev'], 'end' => $s['end'], 'ongoing' => $s['ongoing'], 'times' => 1];
            } else {
                $seen[$k]['times']++;
                $seen[$k]['end'] = $s['end'];
                $seen[$k]['ongoing'] = $s['ongoing'];
            }
        }
        $list[$i]['subjects'] = array_values($seen);
    }
    usort($list, function ($a, $b) {
        return [$b['ongoing'], $b['from']] <=> [$a['ongoing'], $a['from']];
    });
    return ['incidents' => array_slice($list, 0, 30), 'chronic' => $chronic, 'now' => $now, 'step' => 300];
}

/** Строки журналов за минуты вокруг начала происшествия: [[источник, [строки]]]. */
function inc_logs(string $id): array
{
    $inc = null;
    foreach (inc_build()['incidents'] as $x) {
        $inc = $x['id'] === $id ? $x : $inc;
    }
    if (!$inc) {
        return [];
    }
    $a = ($inc['prev'] ?: $inc['from'] - 300) - 120;
    $b = $inc['from'] + 600;
    $out = [];
    $clean = function (string $l): string {
        return mb_substr(scrub(preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', ' ', $l) ?? ''), 0, 320);
    };
    $sites = load_sites(false);
    $n = 0;
    run(['date', '+%z'], $tz); // в журнале ошибок nginx время местное и без пояса: берём пояс системы, а не настройку PHP
    $tz = preg_match('/^[+-]\d{4}$/', trim((string) $tz)) ? trim((string) $tz) : '+0000';
    foreach ($inc['subjects'] as $s) {
        $log = $s['kind'] === 'site' ? (string) ($sites[$s['name']]['error_log'] ?? '') : '';
        if ($log === '' || !is_file($log) || $n++ >= 3) {
            continue;
        }
        $lines = [];
        $fh = @fopen($log, 'rb');
        if ($fh) {
            fseek($fh, max(0, filesize($log) - 1048576)); // хвост журнала: происшествия не старше суток
            fgets($fh);
            while (($l = fgets($fh)) !== false) {
                if (preg_match('~^(\d{4}/\d\d/\d\d \d\d:\d\d:\d\d) ~', $l, $m)) {
                    $t = strtotime(str_replace('/', '-', $m[1]) . ' ' . $tz);
                    if ($t >= $a && $t <= $b) {
                        $lines[] = $clean(rtrim($l));
                    }
                }
            }
            fclose($fh);
        }
        if ($lines) {
            $out[] = ['Журнал ошибок сайта ' . $s['name'], array_slice($lines, 0, 8), count($lines)];
        }
    }
    if (which(['journalctl'])) {
        foreach (list_services() as $sv) {
            if (!preg_match('~^(nginx|apache2|httpd|php[\d.]*-fpm|mariadb|mysql|mysqld|postgresql)\.service$~', (string) $sv['unit'])) {
                continue;
            }
            if (run(['journalctl', '-u', $sv['unit'], '--since', '@' . $a, '--until', '@' . $b, '-p', 'warning', '-n', '8', '--no-pager', '-o', 'short'], $o) !== 0) {
                continue;
            }
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", (string) $o)), function ($l) {
                return $l !== '' && strpos($l, '-- ') !== 0 && stripos($l, 'No journal files') === false;
            }));
            if ($lines) {
                $out[] = ['Журнал службы ' . preg_replace('/\.service$/', '', $sv['unit']), array_map($clean, $lines), count($lines)];
            }
        }
    }
    return $out;
}

function incidents_dispatch(string $cmd, array $argv): bool
{
    $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    switch ($cmd) {
        case 'incidents':
            echo json_encode(inc_build(), $json);
            return true;
        case 'incident-logs':
            echo json_encode(inc_logs(preg_match('/^[a-f0-9]{10}$/', (string) ($argv[2] ?? '')) ? (string) $argv[2] : ''), $json);
            return true;
    }
    return false;
}
