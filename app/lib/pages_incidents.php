<?php
/**
 * Сайты → Происшествия: что сломалось первым, что за ним, что меняли перед этим и что было в журналах.
 * Сами происшествия восстанавливает помощник (helper_incidents.php) из истории проверок; здесь к ним добавляются
 * действия из журнала панели и собирается вывод обычными словами. ИИ подключается только по кнопке и только советует.
 */

function inc_time(int $t, int $now): string
{
    return $t ? (date('Ymd', $t) === date('Ymd', $now) ? date('H:i', $t) : date('d.m H:i', $t)) : '';
}

function inc_dur(int $sec): string
{
    $m = max(1, (int) round($sec / 60));
    if ($m >= 2880) {
        return floor($m / 1440) . ' дн.';
    }
    return $m < 60 ? "$m мин" : floor($m / 60) . ' ч' . ($m % 60 ? ' ' . ($m % 60) . ' мин' : '');
}

function inc_name(array $s): string
{
    return $s['kind'] === 'site' ? 'сайт ' . $s['name'] : 'проверка «' . $s['name'] . '»';
}

/** Действия, которые чаще всего связаны с отказами, называем по-русски; остальные остаются как в журнале действий. */
const INC_ACTIONS = ['service_restart' => 'Перезапуск службы', 'service_stop' => 'Остановка службы', 'service_start' => 'Запуск службы', 'service_reload' => 'Перечитывание настроек службы', 'reboot' => 'Перезагрузка сервера', 'panel_update' => 'Обновление панели',
    'sec_upgrade' => 'Обновление пакетов системы', 'sec_component' => 'Установка или обновление компонента', 'sec_stack' => 'Установка компонентов', 'sec_php_harden' => 'Усиление настроек PHP',
    'sec_fw_on' => 'Включение файрвола', 'sec_fw_confirm' => 'Подтверждение правил файрвола', 'sec_fw_deny' => 'Запрет в файрволе', 'site_delete' => 'Удаление сайта', 'site_isolate' => 'Изоляция сайта',
    'site_restore' => 'Возврат удалённого сайта', 'ssl_issue' => 'Выпуск сертификата', 'ssl_force' => 'Перевыпуск сертификата', 'git_deploy' => 'Выкладка из Git', 'git_deploy_force' => 'Выкладка из Git',
    'db_restore' => 'Восстановление базы из копии', 'docker_stop' => 'Остановка контейнера', 'docker_restart' => 'Перезапуск контейнера', 'docker_start' => 'Запуск контейнера', 'screen_block' => 'Блокировка адреса'];

/** Действия из журнала панели вокруг происшествия: без входов и без служебных дублей, не больше восьми до отказа. */
function inc_actions(array $auditAll, array $inc): array
{
    $from = ($inc['prev'] ?: $inc['from']) - 1800;
    $to = $inc['ongoing'] ? time() : $inc['end'];
    $rows = array_values(array_filter(array_reverse($auditAll), function ($a) use ($from, $to) {
        return $a[0] >= $from && $a[0] <= $to && !preg_match('/^(Вход|Выход|sitecheck_run|alerts_|panel_check|sec_refresh|site_shot)/u', (string) $a[3]);
    }));
    $out = [];
    foreach ($rows as $i => $a) {
        if (preg_match('/^[a-z_-]+: [a-z_]*$/', (string) $a[3])) { // общая запись «раздел: операция»: пропускаем, если рядом есть понятная запись о том же
            $twin = false;
            foreach ($rows as $j => $b) {
                $twin = $twin || ($j !== $i && abs($b[0] - $a[0]) <= 1 && !preg_match('/^[a-z_-]+: [a-z_]*$/', (string) $b[3]));
            }
            if ($twin) {
                continue;
            }
        }
        $a[3] = INC_ACTIONS[$a[3]] ?? $a[3];
        $a[4] = preg_replace('/\.service$/', '', (string) $a[4]);
        $out[] = $a;
    }
    $before = array_values(array_filter($out, function ($a) use ($inc) {
        return $a[0] <= $inc['from'];
    }));
    $after = array_values(array_filter($out, function ($a) use ($inc) {
        return $a[0] > $inc['from'];
    }));
    return array_merge(array_slice($before, -8), array_slice($after, 0, 8));
}

/** Лента одного происшествия: [время, вид, текст], по порядку. */
function inc_timeline(array $inc, array $audit): array
{
    $ev = [];
    foreach ($audit as $a) {
        $ev[] = [(int) $a[0], 'act', 'В панели: ' . $a[3] . ($a[4] !== '' ? ' — ' . $a[4] : '') . ' (' . $a[1] . ')' . ($a[5] === false ? ', не удалось' : '')];
    }
    foreach ($inc['subjects'] as $i => $s) {
        $ev[] = [$s['from'], 'bad', ($i === 0 ? 'Первым: ' : '') . inc_name($s) . ' — ' . mb_strtolower(mb_substr($s['why'], 0, 1)) . mb_substr($s['why'], 1)
            . ($s['prev'] ? '. Последняя удачная проверка была в ' . date('H:i', $s['prev']) : '') . ($s['times'] > 1 ? '. Потом повторялось: ' . $s['times'] . ' раза' : '')];
        if (!$s['ongoing'] && $s['end']) {
            $ev[] = [$s['end'], 'ok', mb_strtoupper(mb_substr(inc_name($s), 0, 1)) . mb_substr(inc_name($s), 1) . ' снова работает'];
        }
    }
    usort($ev, function ($a, $b) {
        return [$a[0], $a[1] === 'act' ? 0 : 1] <=> [$b[0], $b[1] === 'act' ? 0 : 1];
    });
    return $ev;
}

/** Вывод обычными словами, без ИИ: только то, что следует из данных. */
function inc_summary(array $inc, array $audit, int $now): string
{
    $f = $inc['subjects'][0];
    $t = ($f['kind'] === 'site' ? 'Первым отказал ' : 'Первой отказала ') . inc_name($f) . ': ' . mb_strtolower(mb_substr($f['why'], 0, 1)) . mb_substr($f['why'], 1) . '. ';
    $t .= $f['prev'] ? 'Это случилось между ' . date('H:i', $f['prev']) . ' и ' . date('H:i', $f['from']) . '. ' : 'Замечено в ' . date('H:i', $f['from']) . '. ';
    $others = array_slice($inc['subjects'], 1);
    if ($others) {
        $t .= (end($others)['from'] - $f['from'] < 60 ? 'При той же проверке отказали: ' : 'Следом, в пределах ' . inc_dur(end($others)['from'] - $f['from']) . ': ') . implode(', ', array_map('inc_name', array_slice($others, 0, 6))) . (count($others) > 6 ? ' и ещё ' . (count($others) - 6) : '') . '. ';
    }
    if ($inc['waited']) {
        $t .= 'Из-за этого ждали проверки: ' . implode(', ', array_map(function ($n) {
            return '«' . $n . '»';
        }, $inc['waited'])) . '. ';
    }
    $before = array_values(array_filter($audit, function ($a) use ($f) {
        return $a[0] <= $f['from'];
    }));
    if ($before) {
        $last = end($before);
        $t .= 'Незадолго до отказа, в ' . date('H:i', (int) $last[0]) . ', в панели было действие «' . $last[3] . ($last[4] !== '' ? ': ' . $last[4] : '') . '» — проверьте, не связано ли оно с отказом. ';
    } else {
        $t .= 'За полчаса до отказа в панели ничего не меняли. ';
    }
    return $t . ($inc['ongoing'] ? 'Происшествие ещё идёт: ' . inc_dur($now - $f['from']) . '.' : 'Длилось ' . inc_dur($inc['end'] - $f['from']) . '.');
}

function page_incidents(): void
{
    $res = helper_json(['incidents']);
    ob_start();
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Происшествия', 'incidents', (string) ob_get_clean());
        return;
    }
    $d = $res['data'];
    $now = (int) $d['now'];
    $auditAll = can('admin') ? audit_read(400) : []; // журнал действий видит администратор
    $open = (string) ($_GET['i'] ?? ($d['incidents'][0]['id'] ?? ''));
    $ai = can('admin') && (helper_json_cached(['ai-get'], 60)['data']['configured'] ?? false);
    if (!$d['incidents']) {
        echo '<section class="panel"><h2>За последние сутки происшествий не было</h2><p class="muted">Происшествие — это когда сайт или своя проверка перестали проходить, а до этого работали. '
            . 'Панель заметит это при очередной проверке (они идут раз в 5 минут) и соберёт здесь ленту событий.</p></section>';
    }
    foreach ($d['incidents'] as $inc) {
        $f = $inc['subjects'][0];
        $audit = inc_actions($auditAll, $inc);
        $isOpen = $inc['id'] === $open;
        $n = count($inc['subjects']);
        echo '<section class="panel inc' . ($inc['ongoing'] ? ' inc-on' : '') . ($isOpen ? ' inc-open' : '') . '" id="i-' . e($inc['id']) . '"><header><span class="badge ' . ($inc['ongoing'] ? 'bad">Идёт сейчас' : 'none">Закончилось') . '</span>'
            . '<b>' . e(mb_strtoupper(mb_substr(inc_name($f), 0, 1)) . mb_substr(inc_name($f), 1)) . ($n > 1 ? ' и ещё ' . ($n - 1) : '') . '</b>'
            . '<span class="muted">' . inc_time($f['from'], $now) . ' · ' . ($inc['ongoing'] ? 'уже ' . inc_dur($now - $f['from']) : 'длилось ' . inc_dur($inc['end'] - $f['from'])) . '</span>'
            . ($isOpen ? '' : '<a class="btn" href="?p=incidents&amp;i=' . e($inc['id']) . '#i-' . e($inc['id']) . '">Показать разбор</a>') . '</header>';
        if ($isOpen) {
            $sum = inc_summary($inc, $audit, $now);
            echo '<p class="inc-sum">' . e($sum) . '</p><ol class="inc-line">';
            $tl = inc_timeline($inc, $audit);
            foreach ($tl as $ev) {
                echo '<li class="' . $ev[1] . '"><time>' . inc_time($ev[0], $now) . '</time><span>' . e($ev[2]) . '</span></li>';
            }
            echo '</ol>';
            $logs = helper_json(['incident-logs', $inc['id']])['data'] ?? [];
            $logText = '';
            foreach ($logs as $l) {
                echo '<details class="inc-log"><summary>' . e($l[0]) . ' <span class="muted">строк за эти минуты: ' . (int) $l[2] . '</span></summary><pre class="code">' . e(implode("\n", $l[1])) . '</pre></details>';
                $logText .= $l[0] . ":\n" . implode("\n", array_slice($l[1], 0, 4)) . "\n";
            }
            if (!$logs) {
                echo '<p class="muted">В журналах за эти минуты записей не нашлось.</p>';
            }
            if ($ai) {
                $q = "Разбери происшествие на сервере.\n" . $sum . "\n\nЛента:\n" . implode("\n", array_map(function ($ev) {
                    return date('H:i', $ev[0]) . ' ' . $ev[2];
                }, array_slice($tl, 0, 20))) . ($logText !== '' ? "\n\nСтроки журналов:\n" . mb_substr($logText, 0, 1800) : '')
                    . "\n\nЕсли данных мало, посмотри журналы сам. Ответь коротко, тремя пунктами: 1) причина; 2) что сделать сейчас; 3) как не допустить повторения.";
                echo '<p class="rm-acts"><button type="button" class="btn primary" data-ask="' . e($q) . '">Разобрать с ИИ-помощником</button>'
                    . '<span class="muted">Вопрос с этой лентой подставится в поле помощника. Отправляете его вы сами.</span></p>';
            }
        }
        echo '</section>';
    }
    if ($d['chronic']) {
        echo '<section class="panel"><h2>Не работает всё время наблюдения</h2><p class="muted">У этих сайтов и проверок нет момента отказа в истории за сутки, поэтому разобрать их как происшествие нельзя.</p><ul class="own-list">';
        foreach ($d['chronic'] as $c) {
            echo '<li class="rm-item"><div class="rm-who"><b>' . e($c['name']) . '</b><span class="muted">' . ($c['kind'] === 'site' ? 'сайт' : 'своя проверка') . '</span></div><div class="rm-meta"><span>' . e($c['why']) . '</span></div></li>';
        }
        echo '</ul></section>';
    }
    echo '<p class="muted">Происшествия восстанавливаются из истории проверок за сутки. Проверки идут раз в 5 минут, поэтому время отказа известно с такой же точностью. <a href="?p=help#incidents">Как читать разбор</a></p>'
        ;
    layout('Происшествия', 'incidents', (string) ob_get_clean(), 'Что сломалось первым, что за ним и что было в журналах.');
}
