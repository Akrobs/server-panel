<?php
/**
 * Сервер → Мои серверы: этот сервер и другие панели на одном экране.
 * Данные чужих серверов забирает помощник (helper_nodes.php) по их API состояния; ключи до панели не доходят.
 * Страница сама обновляет карточки раз в 30 секунд (nodes.js подменяет блок #nodes свежей разметкой).
 */

/** Полоса-измеритель: подпись, значение и заполнение. */
function node_meter(string $label, float $pct, string $text): string
{
    $pct = max(0, min(100, $pct));
    return '<div class="node-meter"><span>' . e($label) . '</span><div class="node-bar ' . ($pct >= 95 ? 'bad' : ($pct >= 85 ? 'warn' : '')) . '"><i style="width:' . round($pct) . '%"></i></div><b>' . e($text) . '</b></div>';
}

/** Карточка сервера. $d — данные вида nodes_pick(); $n — запись списка (у этого сервера её нет). */
function node_card(string $name, ?array $d, ?array $n): string
{
    $lost = $n !== null && $n['ok'] === false;
    $state = $lost ? 'lost' : ($d['state'] ?? 'new');
    $badge = ['ok' => ['ok', 'Всё в порядке'], 'warn' => ['warn', 'Есть замечания'], 'bad' => ['bad', 'Что-то не работает'], 'lost' => ['bad', 'Нет связи'], 'new' => ['none', 'Ещё не опрошен']][$state];
    $h = '<article class="panel node node-' . $state . '"><header><h2>' . e($name) . '</h2><span class="badge ' . $badge[0] . '">' . $badge[1] . '</span></header>';
    $sub = [];
    if ($d) {
        if ($n !== null) {
            $sub[] = $d['host'];
        }
        $sub[] = 'панель ' . $d['version'];
        if ($d['uptime'] > 0) {
            $sub[] = 'работает ' . ($d['uptime'] >= 172800 ? floor($d['uptime'] / 86400) . ' дн.' : max(1, (int) floor($d['uptime'] / 3600)) . ' ч');
        }
    }
    $h .= '<p class="node-sub">' . ($n === null ? 'этот сервер' . ($sub ? ' · ' : '') : '') . e(implode(' · ', $sub)) . '</p>';
    if ($lost) {
        $h .= '<p class="node-why">' . e($n['error']) . '.' . ($n['seen'] ? ' Последний раз отвечал ' . date('d.m.Y H:i', $n['seen']) . '.' : ' Ещё ни разу не отвечал.') . '</p>';
    }
    if ($d) {
        $h .= '<div class="node-meters' . ($lost ? ' stale' : '') . '">' . node_meter('Нагрузка', 100 * $d['load'] / max(1, $d['cpus']), number_format($d['load'], 2, ',', '') . ' на ' . $d['cpus'] . ' яд.')
            . node_meter('Память', $d['mem'], round($d['mem']) . '%') . node_meter('Диск', $d['disk'], round($d['disk']) . '%') . '</div>';
        $cnt = [];
        foreach (['sites' => 'Сайты', 'checks' => 'Проверки', 'services' => 'Службы'] as $k => $label) {
            if ($d[$k][1] > 0) {
                $cnt[] = '<span class="' . ($d[$k][0] < $d[$k][1] && $k !== 'services' ? 'some' : '') . '">' . $label . ': <b>' . $d[$k][0] . '</b> из ' . $d[$k][1] . '</span>';
            }
        }
        $h .= '<p class="node-counts' . ($lost ? ' stale' : '') . '">' . implode('', $cnt) . '</p>';
        if (!$lost && $d['problems']) {
            $h .= '<ul class="node-problems">';
            foreach (array_slice($d['problems'], 0, 3) as $p) {
                $h .= '<li class="' . $p['state'] . '">' . e($p['text']) . '</li>';
            }
            $h .= (count($d['problems']) > 3 ? '<li class="more">и ещё ' . (count($d['problems']) - 3) . '</li>' : '') . '</ul>';
        }
    }
    $h .= '<footer>';
    if ($n !== null) {
        $h .= '<span class="muted">' . ($n['checked'] ? 'опрошен в ' . date('H:i:s', $n['checked']) : 'ждёт первого опроса') . '</span><span class="rm-acts"><a class="btn" href="' . e($n['url']) . '" target="_blank" rel="noopener noreferrer">Открыть панель</a>'
            . '<a class="btn" href="?p=servers&amp;edit=' . e($n['id']) . '#node-form">Изменить</a>'
            . action_btn('danger', 'nodes_delete', $n['id'], 'Убрать', 'Убрать сервер из списка', 'Сервер «' . $n['name'] . '» исчезнет из списка. На нём самом ничего не изменится.') . '</span>';
    } else {
        $h .= '<span class="muted">данные этого сервера, без запросов по сети</span><span class="rm-acts"><a class="btn" href="?p=overview">Главная</a></span>';
    }
    return $h . '</footer></article>';
}

/** Блок карточек: этот сервер и все из списка. Его же отдаём отдельно для обновления без перезагрузки. */
function nodes_cards(array $nodes): string
{
    $st = api_status();
    $cnt = function (array $l, callable $ok): array {
        return [count(array_filter($l, $ok)), count($l)];
    };
    $me = ['state' => $st['state'], 'problems' => $st['problems'], 'host' => $st['panel']['host'], 'version' => $st['panel']['version'], 'cpus' => $st['server']['cpus'], 'load' => (float) $st['server']['load'][0],
        'mem' => (float) $st['server']['mem_used_pct'], 'disk' => (float) $st['server']['disk_used_pct'], 'uptime' => (int) $st['server']['uptime'],
        'sites' => $cnt($st['sites'], function ($x) {
            return $x['state'] !== 'bad';
        }),
        'checks' => $cnt($st['checks'], function ($x) {
            return in_array($x['state'], ['ok', 'warn'], true);
        }),
        'services' => $cnt($st['services'], function ($x) {
            return $x['active'];
        })];
    $h = node_card($me['host'], $me, null);
    foreach ($nodes as $n) {
        $h .= node_card($n['name'], $n['data'], $n);
    }
    return $h;
}

function page_servers(): void
{
    $msg = null;
    $op = form_post();
    if ($op === '!csrf') {
        $msg = [1, 'Сессия устарела, обновите страницу'];
    } elseif ($op === 'save') {
        $in = ['id' => (string) ($_POST['id'] ?? ''), 'name' => (string) ($_POST['name'] ?? ''), 'url' => (string) ($_POST['url'] ?? ''), 'key' => (string) ($_POST['key'] ?? ''),
            'insecure' => !empty($_POST['insecure']), 'notify' => !empty($_POST['notify'])];
        $msg = helper(['nodes-save'], (string) json_encode($in));
        audit('Мои серверы: ' . ($in['id'] !== '' ? 'изменение' : 'добавление'), trim($in['name']), $msg[0] === 0);
        if ($msg[0] === 0) {
            $_SESSION['flash'] = $msg;
            header('Location: ?p=servers');
            exit;
        }
    }
    $res = helper_json(['nodes-list', 'fresh']);
    $nodes = $res['data']['nodes'] ?? [];
    if (($_GET['op'] ?? '') === 'cards') { // обновление карточек без перезагрузки страницы
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo isset($res['error']) ? '' : nodes_cards($nodes);
        return;
    }
    if (!$msg && isset($_SESSION['flash'])) {
        $msg = $_SESSION['flash'];
        unset($_SESSION['flash']);
    }
    ob_start();
    if ($msg) {
        echo '<p class="' . ($msg[0] === 0 ? 'ok-msg' : 'alert') . '">' . nl2br(e(trim($msg[1]))) . '</p>';
    }
    if (isset($res['error'])) {
        echo '<p class="alert">' . nl2br(e($res['error'])) . '</p>';
        layout('Мои серверы', 'servers', (string) ob_get_clean());
        return;
    }
    echo '<div class="nodes" id="nodes" data-url="?p=servers&amp;op=cards">' . nodes_cards($nodes) . '</div>';

    $edit = null;
    foreach ($nodes as $n) {
        $edit = $n['id'] === (string) ($_GET['edit'] ?? '') ? $n : $edit;
    }
    $keep = $op === 'save' && $msg && $msg[0] !== 0;
    $f = ['id' => '', 'name' => '', 'url' => '', 'insecure' => false, 'notify' => true, 'key_tail' => ''];
    if ($keep) {
        $f = ['id' => (string) ($_POST['id'] ?? ''), 'name' => (string) ($_POST['name'] ?? ''), 'url' => (string) ($_POST['url'] ?? ''), 'insecure' => !empty($_POST['insecure']), 'notify' => !empty($_POST['notify']), 'key_tail' => ''];
        foreach ($nodes as $n) {
            $f['key_tail'] = $n['id'] === $f['id'] ? $n['key_tail'] : $f['key_tail'];
        }
    } elseif ($edit) {
        $f = array_intersect_key($edit, $f) + $f;
    }
    $isEdit = $f['id'] !== '';
    echo '<section class="panel" id="node-form"><h2>' . ($isEdit ? 'Изменить сервер «' . e($f['name']) . '»' : 'Добавить сервер') . '</h2>'
        . '<p class="node-lead">На другом сервере с Dewiar Server Panel откройте «Настройки» → «API», создайте ключ и вставьте его сюда вместе с адресом той панели. '
        . 'Ключ даёт только чтение: управлять тем сервером отсюда нельзя. Чтобы серверы присматривали друг за другом, добавьте их в списки друг друга. '
        . '<a href="?p=help#servers">Подробнее в справке</a>.</p>'
        . '<form class="form wide" method="post" action="?p=servers' . ($isEdit ? '&amp;edit=' . e($f['id']) : '') . '#node-form">' . csrf_field() . '<input type="hidden" name="op" value="save"><input type="hidden" name="id" value="' . e($f['id']) . '">'
        . '<div class="inline"><label>Название<input name="name" required maxlength="40" placeholder="Например: магазин, Франкфурт" value="' . e($f['name']) . '"></label>'
        . '<label class="own-url">Адрес панели<input name="url" required class="mono" maxlength="200" placeholder="https://panel.example.com" value="' . e($f['url']) . '"></label></div>'
        . '<label>Ключ API того сервера<input name="key" class="mono" autocomplete="off"' . ($isEdit ? '' : ' required') . ' placeholder="' . ($f['key_tail'] !== '' ? 'сохранён dwr_…' . e($f['key_tail']) . ': оставьте пустым, чтобы не менять' : 'dwr_…') . '"></label>'
        . '<label class="check"><input type="checkbox" name="notify" value="1"' . ($f['notify'] ? ' checked' : '') . '> Сообщать в Telegram, если сервер не ответил два раза подряд, и когда связь вернётся</label>'
        . '<label class="check"><input type="checkbox" name="insecure" value="1"' . ($f['insecure'] ? ' checked' : '') . '> Не проверять сертификат: панель открывается по IP или со своим сертификатом</label>'
        . '<div class="form-foot"><span class="muted">Серверы опрашиваются раз в 5 минут, а пока открыта эта страница — раз в 30 секунд.</span><span class="rm-acts">'
        . ($isEdit ? '<a class="btn" href="?p=servers">Отмена</a>' : '') . '<button class="btn primary" type="submit">' . ($isEdit ? 'Сохранить' : 'Добавить сервер') . '</button></span></div></form></section>'
        . '<script src="' . e(asset('nodes.js')) . '" defer></script>';
    layout('Мои серверы', 'servers', (string) ob_get_clean(), 'Этот сервер и другие ваши панели на одном экране.');
}
