<?php
declare(strict_types=1);

/*
 * Отгрузка заказа через службы доставки сайта (СДЭК, Ozon, Яндекс Доставка).
 * Отправление создаёт сайт своим плагином службы (API сайта /sklad/api/, см. docs/site-api.md, ключ config['site']['key']);
 * склад передаёт вес и габариты коробки, забирает трек и этикетку и печатает её на принтер этикеток.
 *
 *   GET  /api/orders/<guid>/shipping                 — заказ сайта, служба, куда, получатель, трек, подсказка по весу
 *   POST /api/orders/<guid>/ship {weight, length, width, height, w, h, dry_run}
 *                                или {places: [{weight, length, width, height}, …], w, h, dry_run} — несколько коробок
 *                                                    — создать отправление; w×h — размер этикетки для печати (0 — не печатать)
 *   POST /api/orders/<guid>/label {w, h, copies}      — напечатать этикетку службы ещё раз
 *   POST /api/orders/<guid>/rate {places}             — доставка по фактическим коробкам (сайт считает плагином службы)
 *   POST /api/orders/<guid>/reprice {amount, places}  — опт: новая доставка в заказ сайта (+ письмо) и в заказ 1С
 *   GET  /api/boxes, POST /api/boxes {length, width, height}, POST /api/boxes/<id>/delete — размеры коробок
 *
 * Номер заказа сайта берётся из номера заказа в учёте по config['site']['order_regex']; проверяем ещё и время
 * создания, чтобы не перепутать.
 */

function api_ship(array $user, string $method, string $guid, string $action): never
{
    match ($method . ' ' . $action) {
        'GET shipping' => json_out(ship_info($guid)),
        'POST ship' => json_out(ship_create($user, $guid, json_in())),
        'POST label' => json_out(ship_label_print($user, $guid, json_in())),
        'POST rate' => json_out(ship_rate($guid, json_in())),
        'POST reprice' => json_out(ship_reprice($user, $guid, json_in())),
        default => throw new HttpError(404, 'Нет такого метода'),
    };
}

function api_boxes(string $method, array $parts): never
{
    $sub = $parts[0] ?? '';
    match (true) {
        $method === 'GET' && $sub === '' => json_out(boxes_list()),
        $method === 'POST' && $sub === '' => json_out(box_add(json_in())),
        $method === 'POST' && ($parts[1] ?? '') === 'delete' => json_out(box_delete((int)$sub)),
        default => throw new HttpError(404, 'Нет такого метода'),
    };
}

// ---------- сайт ----------

function site_call(string $method, string $path, array $post = []): array
{
    $site = config()['site'] ?? [];
    if (empty($site['key'])) {
        throw new HttpError(503, 'Отгрузка не настроена: нет ключа сайта в config.php');
    }
    $ch = curl_init(rtrim((string)$site['url'], '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90, // СДЭК формирует этикетку до ~15 секунд
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $site['key']],
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    if ($body === false) {
        throw new HttpError(502, 'Сайт не отвечает: ' . $err);
    }
    if (str_starts_with($type, 'application/pdf')) {
        return ['pdf' => $body];
    }
    $json = json_decode((string)$body, true);
    if (!is_array($json)) {
        throw new HttpError(502, "Сайт ответил не JSON ($code)");
    }
    if (empty($json['ok'])) {
        throw new HttpError($code >= 400 && $code < 500 ? 409 : 502, (string)($json['message'] ?? 'Ошибка на сайте'));
    }
    return $json;
}

/**
 * Номер заказа сайта по заказу склада или null (заказ не с сайта).
 * Shop-Script по умолчанию показывает заказ №15 как «#10015» (формат «#100{id}»); если учёт хранит номер иначе
 * (например, 1С: «СА-010015»), шаблон задаётся в config['site']['order_regex'] — первая группа = id заказа на сайте.
 */
function site_order_id(array $o): ?int
{
    $re = (string)(config()['site']['order_regex'] ?? '') ?: '/^#?100(\d+)$/u';
    if (!preg_match($re, $o['number'], $m)) {
        return null;
    }
    return (int)$m[1];
}

function ship_order(string $guid): array
{
    $o = q('SELECT * FROM orders WHERE guid = ?', [need_guid($guid, 'заказ')])->fetch();
    if (!$o) {
        throw new HttpError(404, 'Нет заказа');
    }
    return $o;
}

function ship_info(string $guid): array
{
    $o = ship_order($guid);
    $weight = (float)q(
        'SELECT COALESCE(SUM(p.weight * l.picked), 0) FROM order_lines l JOIN products p ON p.guid = l.guid WHERE l.order_guid = ?',
        [$o['guid']],
    )->fetchColumn();
    $last = q('SELECT * FROM shipments WHERE order_guid = ? ORDER BY id DESC LIMIT 1', [$o['guid']])->fetch() ?: null;
    $out = [
        'site' => null,
        'reason' => null,
        'weight_hint' => round($weight, 3), // сумма весов товаров из 1С, без коробки
        'boxes' => boxes_list()['items'],
        'shipment' => $last ? shipment_out($last) : null,
    ];
    $siteId = site_order_id($o);
    if ($siteId === null) {
        $out['reason'] = 'Заказ не с сайта — отправление создаётся вручную в личном кабинете службы';
        return $out;
    }
    $info = site_call('GET', '/sklad/api/info/?order=' . $siteId)['order'];
    if (abs(strtotime($info['created']) - strtotime($o['date'])) > 600) {
        $out['reason'] = "Заказ сайта №$siteId создан в другое время — это не тот заказ, отгрузите вручную";
        return $out;
    }
    $out['site'] = $info;
    // Отправление уже есть на сайте, а у нас записи нет (ответ не дошёл или «Отправлен» нажали в админке) — подхватываем,
    // иначе этикетку с телефона не напечатать.
    if (!$last && $info['shippable'] && $info['tracking'] !== '') {
        $p = $info['package'] ?? [];
        q(
            'INSERT INTO shipments (order_guid, site_order_id, service, tracking, weight, length, width, height) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$o['guid'], $siteId, str_cut($info['service'], 200), str_cut($info['tracking'], 60),
                (float)($p['weight'] ?? 0), (float)($p['length'] ?? 0), (float)($p['width'] ?? 0), (float)($p['height'] ?? 0)],
        );
        $out['shipment'] = shipment_out(q('SELECT * FROM shipments WHERE id = ?', [(int)db()->lastInsertId()])->fetch());
        touch_entity('order', $o['guid']);
    }
    if (!$info['shippable']) {
        $out['reason'] = 'Служба «' . $info['service'] . '» не создаёт отправления автоматически';
    }
    return $out;
}

function ship_create(array $user, string $guid, array $in): array
{
    $o = ship_order($guid);
    if (!(int)$o['active'] || !in_array($o['status'], ['done', 'sent'], true)) {
        throw new HttpError(409, 'Сначала завершите сборку заказа');
    }
    // Одно отправление на заказ: второе нажатие, пока первое ещё создаётся, не должно дойти до службы.
    if (!q('SELECT GET_LOCK(?, 0)', ['sklad_ship_' . $o['guid']])->fetchColumn()) {
        throw new HttpError(409, 'Отправление уже создаётся, подождите');
    }
    $siteId = site_order_id($o);
    $info = ship_info($guid);
    if ($siteId === null || !$info['site'] || $info['reason']) {
        throw new HttpError(409, $info['reason'] ?? 'Заказ сайта не найден');
    }
    if ($info['shipment']) {
        throw new HttpError(409, 'Отправление уже создано, трек ' . $info['shipment']['tracking']);
    }
    $places = ship_places($in);
    $box = $places[0];
    $post = ['order' => $siteId, 'dry_run' => empty($in['dry_run']) ? 0 : 1];
    $post += count($places) > 1 ? ['places' => json_encode($places)] : $box;
    $r = site_call('POST', '/sklad/api/ship/', $post);
    if (!empty($in['dry_run'])) {
        return ['dry_run' => true, 'site' => $r['order']];
    }
    $s = $r['order'];
    q(
        'INSERT INTO shipments (order_guid, site_order_id, service, tracking, weight, length, width, height, places, plugin, user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$o['guid'], $siteId, str_cut($s['service'], 200), str_cut($s['tracking'], 60), array_sum(array_column($places, 'weight')),
            $box['length'], $box['width'], $box['height'], count($places) > 1 ? json_encode($places) : null,
            str_cut((string)($s['plugin'] ?? ''), 30), $user['id']],
    );
    $id = (int)db()->lastInsertId();
    touch_entity('order', $o['guid']);
    $printed = false;
    $error = null;
    try {
        ship_fetch_label($id, $siteId);
        if ((int)($in['w'] ?? 0) > 0) {
            ship_enqueue_label($user, $id, (int)$in['w'], (int)$in['h'], 1);
            $printed = true;
        }
    } catch (HttpError $e) {
        $error = $e->getMessage(); // отправление уже создано — этикетку можно допечатать позже
    }
    return ['shipment' => shipment_out(q('SELECT * FROM shipments WHERE id = ?', [$id])->fetch()), 'printed' => $printed, 'label_error' => $error];
}

function ship_label_print(array $user, string $guid, array $in): array
{
    $o = ship_order($guid);
    $s = q('SELECT * FROM shipments WHERE order_guid = ? ORDER BY id DESC LIMIT 1', [$o['guid']])->fetch();
    if (!$s) {
        throw new HttpError(404, 'Отправления ещё нет');
    }
    if (ship_label_files($s) === []) {
        ship_fetch_label((int)$s['id'], (int)$s['site_order_id']);
    }
    ship_enqueue_label($user, (int)$s['id'], (int)($in['w'] ?? 100), (int)($in['h'] ?? 150), max(1, min(10, (int)($in['copies'] ?? 1))));
    return ['ok' => true] + print_status();
}

/**
 * Коробки из запроса: places [{weight, length, width, height}, …] (до 10) или одна коробка полями weight/length/width/height.
 * @return array<int, array{weight: float, length: float, width: float, height: float}>
 */
function ship_places(array $in): array
{
    $list = is_array($in['places'] ?? null) && $in['places'] ? array_values($in['places']) : [$in];
    if (count($list) > 10) {
        throw new HttpError(400, 'Не больше 10 коробок в одном отправлении');
    }
    $out = [];
    foreach ($list as $i => $p) {
        $box = [];
        foreach (['weight', 'length', 'width', 'height'] as $f) {
            $box[$f] = round((float)(is_array($p) ? ($p[$f] ?? 0) : 0), 3);
        }
        if ($box['weight'] <= 0 || $box['weight'] > 100 || min($box['length'], $box['width'], $box['height']) <= 0
            || max($box['length'], $box['width'], $box['height']) > 300) {
            throw new HttpError(400, (count($list) > 1 ? 'Коробка ' . ($i + 1) . ': в' : 'В') . 'ес 0–100 кг, стороны 1–300 см');
        }
        $out[] = $box;
    }
    return $out;
}

/** Заказ сайта для расчёта/пересчёта доставки: тот же, что для отгрузки (номер и время совпадают). */
function ship_site_order(string $guid): array
{
    $o = ship_order($guid);
    $siteId = site_order_id($o);
    $info = ship_info($guid);
    if ($siteId === null || !$info['site']) {
        throw new HttpError(409, $info['reason'] ?? 'Заказ сайта не найден');
    }
    return [$o, $siteId, $info];
}

/** Стоимость доставки по фактическим коробкам: {rate, current, places, wholesale, paid}. */
function ship_rate(string $guid, array $in): array
{
    [, $siteId] = ship_site_order($guid);
    $places = ship_places($in);
    $r = site_call('POST', '/sklad/api/rate/', ['order' => $siteId, 'places' => json_encode($places)]);
    unset($r['ok']);
    return $r;
}

/**
 * Опт: новая стоимость доставки. Сайт меняет заказ и пишет покупателю; затем 1С правит строку «Доставка заказа»
 * (очередь order_reprices, GET /api/1c/reprices).
 */
function ship_reprice(array $user, string $guid, array $in): array
{
    [$o, $siteId] = ship_site_order($guid);
    $amount = round((float)($in['amount'] ?? -1), 2);
    if ($amount < 0) {
        throw new HttpError(400, 'Стоимость доставки — от 0 ₽');
    }
    $places = isset($in['places']) ? ship_places($in) : [];
    $r = site_call('POST', '/sklad/api/reprice/', ['order' => $siteId, 'amount' => $amount, 'places' => json_encode($places)]);
    if (!empty($r['changed'])) {
        q('INSERT INTO order_reprices (order_guid, old_amount, amount, user_id) VALUES (?, ?, ?, ?)', [$o['guid'], (float)$r['old'], $amount, $user['id']]);
    }
    unset($r['ok']);
    return $r;
}

/** Подготовленные этикетки отправления: ссылки для печати «<id>-<N>» (старые отправления — «<id>»). */
function ship_label_files(array $s): array
{
    $dir = storage('labels');
    $refs = [];
    for ($n = 1; $n <= max(1, (int)$s['label']); $n++) {
        if (is_file("$dir/{$s['id']}-$n.png")) {
            $refs[] = $s['id'] . '-' . $n;
        }
    }
    if (!$refs && is_file("$dir/{$s['id']}.png")) {
        $refs[] = (string)$s['id'];
    }
    return $refs;
}

/**
 * Этикетки службы: PDF с сайта → PNG 203 dpi в storage/labels/<id>-<N>.png, по одной на коробку.
 * СДЭК и Яндекс отдают один PDF с этикеткой на каждое место (берём все страницы); у Ozon у каждой коробки своё
 * отправление — этикетку каждой берём отдельно (?place=N, первая страница).
 */
function ship_fetch_label(int $shipmentId, int $siteId): void
{
    $s = q('SELECT * FROM shipments WHERE id = ?', [$shipmentId])->fetch();
    $places = $s && $s['places'] ? count((array)json_decode((string)$s['places'], true)) : 1;
    $dir = storage('labels');
    $n = 0;
    if ($s && str_contains($s['plugin'], 'ozon') && $places > 1) {
        for ($p = 1; $p <= $places; $p++) {
            $r = site_call('GET', '/sklad/api/label/?order=' . $siteId . '&place=' . $p);
            $n += ship_pdf_pages($r['pdf'] ?? '', "$dir/$shipmentId-p$p", 1, "$dir/$shipmentId", $n);
        }
    } else {
        $r = site_call('GET', '/sklad/api/label/?order=' . $siteId);
        $n = ship_pdf_pages($r['pdf'] ?? '', "$dir/$shipmentId", $places > 1 ? 0 : 1, "$dir/$shipmentId", 0);
    }
    q('UPDATE shipments SET label = ? WHERE id = ?', [$n, $shipmentId]);
}

/**
 * PDF → PNG 203 dpi: страницы (все или первые $max) в <$out>-<номер>.png, номера продолжают $from.
 * @return int сколько страниц легло
 */
function ship_pdf_pages(string $pdfBody, string $pdfBase, int $max, string $out, int $from): int
{
    if ($pdfBody === '') {
        throw new HttpError(502, 'Сайт не отдал этикетку');
    }
    $pdf = "$pdfBase.pdf";
    file_put_contents($pdf, $pdfBody);
    $tmp = "$pdfBase-tmp-%d.png";
    $cmd = 'gs -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=pnggray -r203 ' . ($max > 0 ? "-dFirstPage=1 -dLastPage=$max " : '')
        . '-dTextAlphaBits=1 -dGraphicsAlphaBits=1 -sOutputFile=' . escapeshellarg($tmp) . ' ' . escapeshellarg($pdf) . ' 2>&1';
    exec($cmd, $lines, $code);
    $n = 0;
    while (is_file(sprintf($tmp, $n + 1))) {
        rename(sprintf($tmp, $n + 1), "$out-" . ($from + $n + 1) . '.png');
        $n++;
    }
    if ($code !== 0 || $n === 0) {
        throw new HttpError(502, 'Не удалось подготовить этикетку к печати: ' . implode(' ', $lines));
    }
    return $n;
}

/** Этикетки отправления — в очередь печати: по заданию на каждую коробку. */
function ship_enqueue_label(array $user, int $shipmentId, int $w, int $h, int $copies): void
{
    if (!label_size_ok($w, $h)) {
        throw new HttpError(400, 'Размер этикетки — от 15 до 210×300 мм');
    }
    $s = q('SELECT * FROM shipments WHERE id = ?', [$shipmentId])->fetch();
    foreach (ship_label_files($s ?: ['id' => $shipmentId, 'label' => 1]) as $ref) {
        q('INSERT INTO print_jobs (kind, ref, copies, user_id, w, h) VALUES ("file", ?, ?, ?, ?, ?)', [$ref, $copies, $user['id'], $w, $h]);
    }
}

function shipment_out(array $s): array
{
    return [
        'id' => (int)$s['id'], 'service' => $s['service'], 'tracking' => $s['tracking'], 'weight' => (float)$s['weight'],
        'length' => (float)$s['length'], 'width' => (float)$s['width'], 'height' => (float)$s['height'],
        'label' => (bool)$s['label'], 'created_at' => date('c', strtotime($s['created_at'])),
        'places' => $s['places'] ? json_decode((string)$s['places'], true) : [],
    ];
}

// ---------- коробки ----------

function boxes_list(): array
{
    return ['items' => array_map(
        fn($r) => ['id' => (int)$r['id'], 'length' => (int)$r['length'], 'width' => (int)$r['width'], 'height' => (int)$r['height']],
        q('SELECT id, length, width, height FROM box_sizes WHERE deleted = 0 ORDER BY length * width * height')->fetchAll(),
    )];
}

function box_add(array $in): array
{
    $d = [];
    foreach (['length', 'width', 'height'] as $f) {
        $d[$f] = (int)($in[$f] ?? 0);
        if ($d[$f] < 1 || $d[$f] > 300) {
            throw new HttpError(400, 'Стороны коробки — от 1 до 300 см');
        }
    }
    q('INSERT INTO box_sizes (length, width, height) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE deleted = 0', [$d['length'], $d['width'], $d['height']]);
    return boxes_list();
}

function box_delete(int $id): array
{
    q('UPDATE box_sizes SET deleted = 1 WHERE id = ?', [$id]);
    return boxes_list();
}
