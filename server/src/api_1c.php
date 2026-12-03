<?php
declare(strict_types=1);

/*
 * Обмен с 1С:УНФ. Все запросы с заголовком X-Sync-Key.
 *
 * POST /api/1c/products  {items:[...], full:bool, cells?:[...]} — номенклатура со штрихкодами, остатком, заказано,
 *                         ценой и основной ячейкой (cell); cells — коды всех ячеек склада в 1С
 * POST /api/1c/orders    {items:[...]}             — ВСЕ заказы, которые сейчас нужно собирать (полный список);
 *                         обмен lsFusion (api_erp.php) шлёт full:false — только изменившиеся, и remove:[guid] — снятые
 * GET  /api/1c/results                             — собранные заказы, ещё не забранные 1С
 * POST /api/1c/ack       {guids:[...]}             — 1С записала результат
 * GET  /api/1c/photo/<id>                          — фото коробки для присоединения к заказу
 * GET  /api/1c/product_photos                    — снимки товаров с телефона, ещё не забранные 1С [{id,guid,sku,name}]
 * GET  /api/1c/product_photo/<id>                 — JPEG снимка товара
 * POST /api/1c/product_photos_ack {ids:[...]}     — 1С записала снимки в номенклатуру
 * GET  /api/1c/cells                              — места, переставленные на телефоне, и все коды ячеек приложения
 * POST /api/1c/cells_ack {items:[{guid,cell}]}    — 1С записала эти ячейки товарам
 * GET  /api/1c/dims                               — вес и габариты, введённые на телефоне [{guid,weight,length,width,height,ver,was}]
 * POST /api/1c/dims_ack {items:[{guid,ver,weight,length,width,height}]} — что теперь в 1С у этих товаров
 * GET  /api/1c/order_adds                          — дозаказы с телефона [{uuid,order,guid,qty,author,name}]
 * POST /api/1c/order_adds_ack {items:[{uuid,ok,error}]} — 1С дописала (или не смогла) строки в заказы
 * Доплаты к заказу (charges, charges_ack) — см. order_charges.php; заказ несёт services [{name,sum}] — доставка и услуги
 * Новые заказы из приложения (customers, pricetypes, drafts, drafts_ack) — см. api_orders.php
 * Фото товара (product_photos*) — см. product_photos.php
 * Пересчёты (inventories, inventories_ack) — см. api_inventory.php
 */

require_once __DIR__ . '/product_photos.php';
require_once __DIR__ . '/order_charges.php';

function api_1c(string $method, array $parts): never
{
    require_1c();
    $route = $method . ' ' . ($parts[0] ?? '');
    match ($route) {
        'POST products' => json_out(c1_products(json_in())),
        'POST orders'   => json_out(c1_orders(json_in())),
        'GET results'   => json_out(c1_results()),
        'POST ack'      => json_out(c1_ack(json_in())),
        'GET photo'     => c1_photo((int)($parts[1] ?? 0)),
        'GET product_photos' => json_out(c1_product_photos()),
        'GET product_photo'  => c1_product_photo((int)($parts[1] ?? 0)),
        'POST product_photos_ack' => json_out(c1_product_photos_ack(json_in())),
        'GET photo_dels'  => json_out(c1_photo_dels()),
        'GET reprices'    => json_out(c1_reprices()),
        'POST reprices_ack' => json_out(c1_reprices_ack(json_in())),
        'GET charges'     => json_out(c1_charges()),
        'POST charges_ack' => json_out(c1_charges_ack(json_in())),
        'POST photo_dels_ack' => json_out(c1_photo_dels_ack(json_in())),
        'GET cells'     => json_out(c1_cells_out()),
        'POST cells_ack' => json_out(c1_cells_ack(json_in())),
        'GET dims'      => json_out(c1_dims_out()),
        'POST dims_ack' => json_out(c1_dims_ack(json_in())),
        'GET order_adds' => json_out(c1_order_adds()),
        'POST order_adds_ack' => json_out(c1_order_adds_ack(json_in())),
        'POST customers'  => json_out(c1_customers(json_in())),
        'POST pricetypes' => json_out(c1_pricetypes(json_in())),
        'GET drafts'      => json_out(c1_drafts()),
        'POST drafts_ack' => json_out(c1_drafts_ack(json_in())),
        'GET customer_edits'       => json_out(c1_customer_edits()),
        'POST customer_edits_ack'  => json_out(c1_customer_edits_ack(json_in())),
        'GET inventories'      => json_out(c1_inventories()),
        'POST inventories_ack' => json_out(c1_inventories_ack(json_in())),
        default         => throw new HttpError(404, 'Нет такого метода обмена'),
    };
}

function c1_products(array $in): array
{
    $items = $in['items'] ?? [];
    if (!is_array($items)) {
        throw new HttpError(400, 'items должен быть массивом');
    }
    $known = [];
    foreach (q('SELECT guid, hash FROM products')->fetchAll() as $r) {
        $known[$r['guid']] = $r['hash'];
    }
    $seen = [];
    $changed = 0;
    $up = db()->prepare(
        'INSERT INTO products (guid, code, sku, name, unit, weight, barcodes, deleted, stock, ordered, price, maker, prices, hash)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE code = VALUES(code), sku = VALUES(sku), name = VALUES(name), unit = VALUES(unit),
           barcodes = VALUES(barcodes), deleted = VALUES(deleted),
           stock = VALUES(stock), ordered = VALUES(ordered), price = VALUES(price), maker = VALUES(maker), prices = VALUES(prices), hash = VALUES(hash)',
    );
    // Предохранитель: урезанная выгрузка (сбой запроса в 1С) не должна снять с телефонов весь справочник.
    $alive = (int)q('SELECT COUNT(*) FROM products WHERE deleted = 0')->fetchColumn();
    if (!empty($in['full']) && $alive > 100 && count($items) < $alive * 0.8) {
        error_log('sklad: выгрузка товаров отклонена: пришло ' . count($items) . ' из ' . $alive);
        throw new HttpError(409, 'Выгрузка отклонена: пришло ' . count($items) . ' товаров из ' . $alive);
    }
    tx_begin();
    foreach ($items as $it) {
        $guid = need_guid($it['guid'] ?? '', 'товар');
        $seen[$guid] = true;
        $barcodes = [];
        foreach (($it['barcodes'] ?? []) as $b) {
            $code = str_cut($b['b'] ?? '', 200);
            if ($code === '') {
                continue;
            }
            $barcodes[] = ['b' => $code, 'c' => strtolower(str_cut($b['c'] ?? '', 36)), 'u' => str_cut($b['u'] ?? '', 30)];
        }
        usort($barcodes, fn($a, $b) => [$a['b'], $a['c']] <=> [$b['b'], $b['c']]);
        $row = [
            $guid,
            str_cut($it['code'] ?? '', 20),
            str_cut($it['sku'] ?? '', 100),
            str_cut($it['name'] ?? '', 300),
            str_cut($it['unit'] ?? '', 30),
            round((float)($it['weight'] ?? 0), 3),
            json_encode($barcodes, JSON_UNESCAPED_UNICODE),
            empty($it['deleted']) ? 0 : 1,
            round((float)($it['stock'] ?? 0), 3),   // остаток на складе по 1С
            round((float)($it['ordered'] ?? 0), 3), // из него ждёт отгрузки по заказам покупателей
            round((float)($it['price'] ?? 0), 2),   // цена продажи (вид цен «Цена»)
            str_cut($it['maker'] ?? '', 150),       // производитель
        ];
        // Цены по видам цен {guid вида: цена} — для новых заказов из приложения.
        $prices = [];
        foreach ((is_array($it['prices'] ?? null) ? $it['prices'] : []) as $t => $v) {
            if (is_guid(strtolower((string)$t)) && (float)$v > 0) {
                $prices[strtolower((string)$t)] = round((float)$v, 2);
            }
        }
        ksort($prices);
        // В отпечаток цены входят, только когда они есть: выгрузка без них не меняет ни одного товара.
        $hash = md5(serialize($prices ? [...$row, $prices] : $row));
        if (($known[$guid] ?? '') === $hash) {
            continue;
        }
        $up->execute([...$row, json_encode((object)$prices), $hash]);
        touch_entity('product', $guid);
        $changed++;
    }
    $cells = c1_cells($items, $in['cells'] ?? null);
    $dims = c1_dims_apply($items);
    $removed = 0;
    if (!empty($in['full'])) {
        foreach ($known as $guid => $_) {
            if (!isset($seen[$guid])) {
                q('UPDATE products SET deleted = 1, hash = "" WHERE guid = ? AND deleted = 0', [$guid]);
                touch_entity('product', $guid);
                $removed++;
            }
        }
        // Остатки свежие на это время: пересчёт, проведённый раньше, уже в них (см. inv_busy).
        meta_set('products_at', (string)q('SELECT NOW(6)')->fetchColumn());
    }
    tx_commit();
    return ['received' => count($items), 'changed' => $changed, 'removed' => $removed, 'cells' => $cells, 'dims' => $dims];
}

/*
 * Ячейки из 1С: справочник «Ячейки» и реквизит «Ячейка» товара (основное место).
 * Применяем только изменение в 1С: products.cell_1c помнит, что 1С присылала в прошлый раз.
 * Поэтому место, переставленное на телефоне, не откатывается каждые 5 минут, пока в 1С его не поменяют.
 * Пустая ячейка в 1С адреса в приложении не снимает: там бывают места, которых в 1С нет.
 */
function c1_cells(array $items, mixed $codes): array
{
    $created = 0;
    $moved = 0;
    if (is_array($codes)) {
        foreach ($codes as $code) {
            c1_cell_id((string)$code, $created); // пустые ячейки тоже нужны: на них печатают этикетки
        }
    }
    $last = [];
    foreach (q('SELECT guid, cell_1c FROM products')->fetchAll() as $r) {
        $last[$r['guid']] = $r['cell_1c'];
    }
    foreach ($items as $it) {
        if (!array_key_exists('cell', $it)) {
            continue; // старое расширение ячейку не присылает
        }
        $guid = strtolower((string)($it['guid'] ?? ''));
        $code = mb_strtoupper(trim(str_cut($it['cell'] ?? '', 30)));
        if (!isset($last[$guid]) || $last[$guid] === $code) {
            continue;
        }
        q('UPDATE products SET cell_1c = ? WHERE guid = ?', [$code, $guid]);
        $cell = $code === '' ? null : c1_cell_id($code, $created);
        if ($cell === null) {
            continue;
        }
        if (q('SELECT 1 FROM placements WHERE cell_id = ? AND guid = ? AND is_main = 1', [$cell, $guid])->fetchColumn()) {
            continue;
        }
        // Основное место у товара одно.
        foreach (q('SELECT cell_id FROM placements WHERE guid = ? AND is_main = 1', [$guid])->fetchAll(PDO::FETCH_COLUMN) as $c) {
            q('UPDATE placements SET is_main = 0 WHERE cell_id = ? AND guid = ?', [$c, $guid]);
            touch_entity('placement', "$c:$guid");
        }
        q(
            'INSERT INTO placements (cell_id, guid, is_main) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE is_main = 1',
            [$cell, $guid],
        );
        touch_entity('placement', "$cell:$guid");
        $moved++;
    }
    return ['created' => $created, 'moved' => $moved];
}

/*
 * Вес (кг) и габариты (см) из 1С. Как с ячейками: применяем только изменение в 1С (products.dims_1c — что 1С
 * присылала в прошлый раз), иначе правка с телефона откатывалась бы каждые 5 минут, пока 1С её не запишет.
 * Изменили в 1С — побеждает 1С: незаписанная правка с телефона снимается.
 * Старое расширение габаритов не присылает: для них берём прошлое значение из 1С, сравнивается только вес.
 */
function c1_dims_apply(array $items): array
{
    $prev = [];
    foreach (q('SELECT guid, dims_1c, length, width, height FROM products')->fetchAll() as $r) {
        $prev[$r['guid']] = $r;
    }
    $changed = 0;
    foreach ($items as $it) {
        $guid = strtolower((string)($it['guid'] ?? ''));
        $p = $prev[$guid] ?? null;
        if ($p === null) {
            continue;
        }
        $old = dims_parse($p['dims_1c']);
        $w = (float)($it['weight'] ?? 0);
        if (array_key_exists('length', $it)) {
            [$l, $wi, $h] = [(float)$it['length'], (float)($it['width'] ?? 0), (float)($it['height'] ?? 0)];
        } elseif ($old !== null) {
            [$l, $wi, $h] = [$old['length'], $old['width'], $old['height']];
        } else {
            [$l, $wi, $h] = [(float)$p['length'], (float)$p['width'], (float)$p['height']];
        }
        $key = dims_key($w, $l, $wi, $h);
        if ($p['dims_1c'] === $key) {
            continue;
        }
        q('UPDATE products SET weight = ?, length = ?, width = ?, height = ?, dims_1c = ? WHERE guid = ?',
            [round($w, 3), round($l, 1), round($wi, 1), round($h, 1), $key, $guid]);
        q('DELETE FROM product_dims WHERE guid = ?', [$guid]);
        touch_entity('product', $guid);
        $changed++;
    }
    return ['changed' => $changed];
}

function dims_key(float $w, float $l, float $wi, float $h): string
{
    return sprintf('%.3f|%.1f|%.1f|%.1f', $w, $l, $wi, $h);
}

/** «вес|д|ш|в» → массив; null — 1С ещё ничего не присылала. */
function dims_parse(?string $key): ?array
{
    if ($key === null || substr_count($key, '|') !== 3) {
        return null;
    }
    [$w, $l, $wi, $h] = array_map('floatval', explode('|', $key));
    return ['weight' => $w, 'length' => $l, 'width' => $wi, 'height' => $h];
}

/** Вес и габариты, введённые на телефоне и ещё не записанные в 1С. was — что было в 1С: 1С пишет, только если у неё всё ещё оно. */
function c1_dims_out(): array
{
    $items = [];
    foreach (q('SELECT d.* FROM product_dims d JOIN products p ON p.guid = d.guid WHERE p.deleted = 0 ORDER BY d.updated_at LIMIT 500') as $r) {
        $items[] = [
            'guid' => $r['guid'], 'weight' => (float)$r['weight'], 'length' => (float)$r['length'],
            'width' => (float)$r['width'], 'height' => (float)$r['height'], 'ver' => (int)$r['ver'], 'was' => dims_parse($r['was']),
        ];
    }
    return ['items' => $items];
}

/** 1С отвечает, что у неё теперь у товара. Совпал ver — правка записана (или 1С её не приняла: тогда товар = 1С). */
function c1_dims_ack(array $in): array
{
    $n = 0;
    foreach (($in['items'] ?? []) as $it) {
        $guid = need_guid($it['guid'] ?? '', 'товар');
        $v = [round((float)($it['weight'] ?? 0), 3), round((float)($it['length'] ?? 0), 1), round((float)($it['width'] ?? 0), 1), round((float)($it['height'] ?? 0), 1)];
        $key = dims_key(...$v);
        tx_begin();
        q('UPDATE products SET dims_1c = ? WHERE guid = ?', [$key, $guid]);
        $ver = q('SELECT ver FROM product_dims WHERE guid = ? FOR UPDATE', [$guid])->fetchColumn();
        if ($ver !== false && (int)$ver === (int)($it['ver'] ?? 0)) {
            q('DELETE FROM product_dims WHERE guid = ?', [$guid]);
            q('UPDATE products SET weight = ?, length = ?, width = ?, height = ? WHERE guid = ?', [...$v, $guid]);
            touch_entity('product', $guid);
            $n++;
        } elseif ($ver !== false) {
            q('UPDATE product_dims SET was = ? WHERE guid = ?', [$key, $guid]); // пришла новая правка — ждёт следующего прохода
        }
        tx_commit();
    }
    return ['acked' => $n];
}

/*
 * Дозаказ поверх строк заказа: товар уже есть — растёт его строка, нет — новая строка 100000+id.
 * Строка заказа одна на товар (события line ищут её по guid + char). $prev — собранное до перестройки строк
 * выгрузкой 1С (ключ guid|char): возвращаем его, когда строка снова выросла. $onlyId — наложить один дозаказ.
 */
function order_adds_apply(string $order, ?array $prev = null, ?int $onlyId = null): void
{
    $sql = 'SELECT id, guid, qty FROM order_adds WHERE order_guid = ? AND status = "pending"' . ($onlyId ? ' AND id = ?' : '') . ' ORDER BY id';
    foreach (q($sql, $onlyId ? [$order, $onlyId] : [$order])->fetchAll() as $a) {
        $qty = (float)$a['qty'];
        $was = $prev !== null ? (float)($prev[$a['guid'] . '|']['picked'] ?? 0) : null;
        $line = q('SELECT line_no, qty, picked FROM order_lines WHERE order_guid = ? AND guid = ? AND char_guid = ""', [$order, $a['guid']])->fetch();
        if ($line) {
            $newQty = (float)$line['qty'] + $qty;
            $picked = $was !== null ? min(max($was, (float)$line['picked']), $newQty) : (float)$line['picked'];
            q('UPDATE order_lines SET qty = ?, add_qty = add_qty + ?, picked = ? WHERE order_guid = ? AND line_no = ?',
                [$newQty, $qty, $picked, $order, $line['line_no']]);
        } else {
            $unit = (string)q('SELECT unit FROM products WHERE guid = ?', [$a['guid']])->fetchColumn();
            q('INSERT INTO order_lines (order_guid, line_no, guid, char_guid, char_name, unit, qty, picked, add_qty) VALUES (?, ?, ?, "", "", ?, ?, ?, ?)',
                [$order, 100000 + (int)$a['id'], $a['guid'], $unit, $qty, min($was ?? 0, $qty), $qty]);
        }
    }
}

/** Убрать наложение дозаказа со строк (1С не смогла его записать). */
function order_adds_unapply(array $a): void
{
    $line = q('SELECT line_no, qty FROM order_lines WHERE order_guid = ? AND guid = ? AND char_guid = ""', [$a['order_guid'], $a['guid']])->fetch();
    if (!$line) {
        return;
    }
    $qty = (float)$line['qty'] - (float)$a['qty'];
    if ($qty <= 0) {
        q('DELETE FROM order_lines WHERE order_guid = ? AND line_no = ?', [$a['order_guid'], $line['line_no']]);
    } else {
        q('UPDATE order_lines SET qty = ?, add_qty = GREATEST(0, add_qty - ?), picked = LEAST(picked, ?) WHERE order_guid = ? AND line_no = ?',
            [$qty, $a['qty'], $qty, $a['order_guid'], $line['line_no']]);
    }
}

/** Дозаказы для 1С: заказ ещё в сборке. */
function c1_order_adds(): array
{
    $items = [];
    foreach (q('SELECT a.uuid, a.order_guid, a.guid, a.qty, p.name, COALESCE(u.name, "") AS author FROM order_adds a
                JOIN orders o ON o.guid = a.order_guid AND o.active = 1
                LEFT JOIN products p ON p.guid = a.guid LEFT JOIN users u ON u.id = a.user_id
                WHERE a.status = "pending" ORDER BY a.id LIMIT 100') as $r) {
        $items[] = ['uuid' => $r['uuid'], 'order' => $r['order_guid'], 'guid' => $r['guid'], 'qty' => (float)$r['qty'],
            'author' => $r['author'], 'name' => (string)$r['name']];
    }
    return ['items' => $items];
}

/** ok — 1С дописала строку: пометка «ждёт 1С» снимается, количество остаётся. Иначе — ошибка, наложение снимается. */
function c1_order_adds_ack(array $in): array
{
    $n = 0;
    foreach (($in['items'] ?? []) as $it) {
        $uuid = need_guid($it['uuid'] ?? '', 'дозаказ');
        tx_begin();
        $a = q('SELECT * FROM order_adds WHERE uuid = ? AND status = "pending" FOR UPDATE', [$uuid])->fetch();
        if ($a) {
            if (!empty($it['ok'])) {
                q('UPDATE order_adds SET status = "done", done_at = NOW() WHERE id = ?', [$a['id']]);
                q('UPDATE order_lines SET add_qty = GREATEST(0, add_qty - ?) WHERE order_guid = ? AND guid = ? AND char_guid = ""',
                    [$a['qty'], $a['order_guid'], $a['guid']]);
            } else {
                q('UPDATE order_adds SET status = "error", error = ? WHERE id = ?', [str_cut($it['error'] ?? 'ошибка ' . erp_name(), 500), $a['id']]);
                order_adds_unapply($a);
            }
            touch_entity('order', $a['order_guid']);
            $n++;
        }
        tx_commit();
    }
    return ['acked' => $n];
}

/** id ячейки по коду, при необходимости завести. Код «07-3» = стеллаж 7, полка 3: порядок обхода 703. */
function c1_cell_id(string $code, int &$created): ?int
{
    $code = mb_strtoupper(trim(str_cut($code, 30)));
    if (!preg_match('/^[A-ZА-Я0-9][A-ZА-Я0-9\-\.]*$/u', $code)) {
        return null;
    }
    $row = q('SELECT id, deleted FROM cells WHERE code = ?', [$code])->fetch();
    if ($row && !(int)$row['deleted']) {
        return (int)$row['id'];
    }
    $sort = preg_match('/^(\d{1,3})-(\d{1,2})$/', $code, $m) ? (int)$m[1] * 100 + (int)$m[2] : 0;
    if ($row) {
        q('UPDATE cells SET deleted = 0 WHERE id = ?', [$row['id']]);
        $id = (int)$row['id'];
    } else {
        $barcode = 'C' . preg_replace('/[^A-Z0-9]/', '', strtr($code, ['А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X']));
        if (q('SELECT 1 FROM cells WHERE barcode = ?', [$barcode])->fetchColumn()) {
            error_log("sklad: ячейка $code из 1С не заведена — штрихкод $barcode уже занят");
            return null;
        }
        q('INSERT INTO cells (code, barcode, sort, note) VALUES (?, ?, ?, ?)', [$code, $barcode, $sort, 'из ' . erp_name()]);
        $id = (int)db()->lastInsertId();
    }
    touch_entity('cell', (string)$id);
    $created++;
    return $id;
}

/*
 * Ячейка для 1С по данным приложения: основное место, а если основного нет — первое по обходу из оставшихся.
 * Отдаём только товары, где она разошлась с тем, что 1С знает (cell_1c), то есть переставленные на телефоне.
 * was — что было в 1С: если там тем временем поменяли руками, 1С не перетирает, а её значение придёт с товарами.
 */
function c1_cells_out(): array
{
    $rows = q(
        'SELECT p.guid, p.cell_1c AS was,
           COALESCE((SELECT c.code FROM placements x JOIN cells c ON c.id = x.cell_id
                     WHERE x.guid = p.guid AND c.deleted = 0 ORDER BY x.is_main DESC, c.sort, c.code LIMIT 1), "") AS cell
         FROM products p
         WHERE p.deleted = 0
         HAVING cell <> was
         LIMIT 500',
    )->fetchAll();
    $cells = q('SELECT code FROM cells WHERE deleted = 0 ORDER BY sort, code')->fetchAll(PDO::FETCH_COLUMN);
    return ['items' => $rows, 'cells' => $cells];
}

function c1_cells_ack(array $in): array
{
    $n = 0;
    foreach (($in['items'] ?? []) as $it) {
        $guid = need_guid($it['guid'] ?? '', 'товар');
        $n += q('UPDATE products SET cell_1c = ? WHERE guid = ?', [mb_strtoupper(trim(str_cut($it['cell'] ?? '', 30))), $guid])->rowCount();
    }
    return ['acked' => $n];
}

function c1_orders(array $in): array
{
    $items = $in['items'] ?? null;
    if (!is_array($items)) {
        throw new HttpError(400, 'items должен быть массивом');
    }
    $known = [];
    foreach (q('SELECT guid, hash, lines_hash, status, active, picker_id FROM orders')->fetchAll() as $r) {
        $known[$r['guid']] = $r;
    }
    // Без full — полный список (так шлёт 1С).
    $full = !array_key_exists('full', $in) || !empty($in['full']);
    $remove = [];
    foreach ((array)($in['remove'] ?? []) as $g) {
        $remove[need_guid($g, 'снятый заказ')] = true;
    }
    $seen = [];
    $changed = 0;
    tx_begin();
    foreach ($items as $it) {
        $guid = need_guid($it['guid'] ?? '', 'заказ');
        if (isset($seen[$guid])) {
            continue; // заказ дважды в одном списке (ошибка учёта) — берём первый, а не падаем на всей выгрузке
        }
        $seen[$guid] = true;
        $lines = [];
        foreach (($it['lines'] ?? []) as $l) {
            $lines[] = [
                'n' => (int)($l['n'] ?? 0),
                'guid' => need_guid($l['guid'] ?? '', 'товар в заказе'),
                'char' => strtolower(str_cut($l['char'] ?? '', 36)),
                'char_name' => str_cut($l['char_name'] ?? '', 200),
                'unit' => str_cut($l['unit'] ?? '', 30),
                'qty' => round((float)($l['qty'] ?? 0), 3),
            ];
        }
        $head = [
            str_cut($it['number'] ?? '', 20),
            date('Y-m-d H:i:s', strtotime((string)($it['date'] ?? 'now'))),
            str_cut($it['customer'] ?? '', 200),
            str_cut($it['comment'] ?? '', 2000),
            str_cut($it['state'] ?? '', 50),
            empty($it['urgent']) ? 0 : 1,
        ];
        $services = order_services_in($it);
        $hash = md5(serialize($services === null ? [$head, $lines] : [$head, $lines, $services]));
        // Отдельный отпечаток состава (без номеров строк): правка комментария не должна возвращать заказ в сборку.
        $set = array_map(fn($l) => [$l['guid'], $l['char'], $l['qty']], $lines);
        sort($set);
        $linesHash = md5(serialize($set));
        $old = $known[$guid] ?? null;
        $resetPicked = false;
        if ($old && $old['hash'] === $hash && (int)$old['active'] === 1) {
            continue;
        }
        if (!$old) {
            q(
                'INSERT INTO orders (guid, number, date, customer, comment, state_1c, urgent, hash, lines_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$guid, ...$head, $hash, $linesHash],
            );
            // Заказ создан из приложения — черновик на телефонах больше не нужен.
            if (q('SELECT 1 FROM drafts WHERE uuid = ?', [$guid])->fetchColumn()) {
                touch_entity('draft', $guid);
            }
        } else {
            // Состав заказа поменяли в 1С (или часть отгрузили). Собранный заказ надо собрать заново;
            // у переданного в 1С остаток — это уже другие штуки, поэтому собранное обнуляем.
            // Пустой lines_hash — заказ из версии без этого поля, состав считаем прежним.
            $status = $old['status'];
            $linesChanged = $old['lines_hash'] !== '' && $old['lines_hash'] !== $linesHash;
            // 1С уменьшила собранный заказ до собранного (недостача при сборке, с 1.10.0) — состав тот же, что собрали.
            if ($linesChanged && in_array($status, ['sent', 'done'], true) && order_picked_hash($guid) === $linesHash) {
                $linesChanged = false;
            }
            if ($linesChanged && $status === 'sent') {
                $status = 'new';
                $resetPicked = true;
            } elseif ($linesChanged && $status === 'done') {
                $status = 'picking';
            }
            q(
                'UPDATE orders SET number = ?, date = ?, customer = ?, comment = ?, state_1c = ?, urgent = ?, hash = ?, lines_hash = ?,
                   active = 1, status = ?, sent_at = IF(? IN ("new", "picking"), NULL, sent_at),
                   picker_id = IF(?, NULL, picker_id) WHERE guid = ?',
                [...$head, $hash, $linesHash, $status, $status, $resetPicked ? 1 : 0, $guid],
            );
        }
        if ($services !== null) {
            q('UPDATE orders SET services = ? WHERE guid = ?', [json_encode($services, JSON_UNESCAPED_UNICODE), $guid]);
        }
        // Строки: собранное количество переносим по товару (номер строки в 1С плавает).
        $prev = [];
        if (!$resetPicked) {
            foreach (q('SELECT guid, char_guid, picked, short_note FROM order_lines WHERE order_guid = ?', [$guid]) as $r) {
                $prev[$r['guid'] . '|' . $r['char_guid']] = $r;
            }
        }
        q('DELETE FROM order_lines WHERE order_guid = ?', [$guid]);
        $ins = db()->prepare(
            'INSERT INTO order_lines (order_guid, line_no, guid, char_guid, char_name, unit, qty, picked, short_note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($lines as $l) {
            $p = $prev[$l['guid'] . '|' . $l['char']] ?? null;
            $ins->execute([
                $guid, $l['n'], $l['guid'], $l['char'], $l['char_name'], $l['unit'], $l['qty'],
                $p ? min((float)$p['picked'], $l['qty']) : 0, $p['short_note'] ?? '',
            ]);
        }
        order_adds_apply($guid, $prev); // дозаказы, которые 1С ещё не записала
        touch_entity('order', $guid);
        $changed++;
    }
    // Заказы, которых больше нет в списке 1С (сменили состояние, удалили) — убрать с телефонов.
    $removed = 0;
    foreach ($known as $guid => $r) {
        if (!isset($seen[$guid]) && (int)$r['active'] === 1 && ($full || isset($remove[$guid]))) {
            q('UPDATE orders SET active = 0 WHERE guid = ?', [$guid]);
            touch_entity('order', $guid);
            $removed++;
        }
    }
    tx_commit();
    return ['received' => count($items), 'changed' => $changed, 'removed' => $removed];
}

function c1_results(): array
{
    $out = [];
    $orders = q(
        'SELECT o.guid, o.number, o.finished_at, u.name AS picker
         FROM orders o LEFT JOIN users u ON u.id = o.picker_id
         WHERE (o.status = "done" AND o.finished_at < NOW() - INTERVAL 2 MINUTE)
            OR (o.status = "sent" AND EXISTS (SELECT 1 FROM order_photos p WHERE p.order_guid = o.guid AND p.sent_1c = 0))
         ORDER BY o.finished_at LIMIT 50',
    )->fetchAll();
    // Две минуты после «Завершить» итог не уходит: кладовщик успевает поправить ошибку.
    // Фото, снятые после передачи, уходят отдельно; 1С получает только ещё не переданные.
    foreach ($orders as $o) {
        $lines = q(
            'SELECT line_no AS n, guid, char_guid AS `char`, qty, picked, short_note AS note
             FROM order_lines WHERE order_guid = ? ORDER BY line_no',
            [$o['guid']],
        )->fetchAll();
        foreach ($lines as &$l) {
            $l['n'] = (int)$l['n'];
            $l['qty'] = (float)$l['qty'];
            $l['picked'] = (float)$l['picked'];
        }
        unset($l);
        $photos = array_map('intval', q('SELECT id FROM order_photos WHERE order_guid = ? AND sent_1c = 0 ORDER BY id', [$o['guid']])->fetchAll(PDO::FETCH_COLUMN));
        // Запоминаем, что именно отдали: подтверждение относится только к этому итогу и этим фото.
        q('UPDATE orders SET offered_at = finished_at, offered_photo = ? WHERE guid = ?', [$photos ? max($photos) : 0, $o['guid']]);
        $out[] = [
            'guid' => $o['guid'],
            'number' => $o['number'],
            'picker' => (string)$o['picker'],
            'finished_at' => $o['finished_at'],
            'complete' => !array_filter($lines, fn($l) => $l['picked'] < $l['qty']),
            'lines' => $lines,
            'photos' => $photos,
        ];
    }
    return ['items' => $out];
}

function c1_ack(array $in): array
{
    $n = 0;
    foreach (($in['guids'] ?? []) as $g) {
        $g = need_guid($g, 'заказ');
        // Если после выдачи итога кладовщик снова завершил сборку, finished_at уже другой — заказ уйдёт ещё раз.
        $sent = q('UPDATE orders SET status = "sent", sent_at = NOW() WHERE guid = ? AND status = "done" AND offered_at <=> finished_at', [$g])->rowCount();
        $n += $sent;
        if ($sent) {
            order_short_task($g);
        }
        q('UPDATE order_photos p JOIN orders o ON o.guid = p.order_guid SET p.sent_1c = 1 WHERE o.guid = ? AND p.id <= o.offered_photo', [$g]);
        touch_entity('order', $g);
    }
    return ['acked' => $n];
}

/** Отпечаток состава «как собрали»: количество = собранному, несобранные строки убраны (как lines_hash в c1_orders). */
function order_picked_hash(string $guid): string
{
    $set = [];
    foreach (q('SELECT guid, char_guid, qty, picked FROM order_lines WHERE order_guid = ?', [$guid]) as $r) {
        $qty = round(min((float)$r['qty'], (float)$r['picked']), 3);
        if ($qty > 0) {
            $set[] = [$r['guid'], $r['char_guid'], $qty];
        }
    }
    sort($set);
    return md5(serialize($set));
}

/**
 * Собрали с недостачей — остаток в 1С не совпал с полкой: задание складу «Пересчитать» на доске (одно на заказ).
 * Ставится, когда 1С приняла итог; автор — кладовщик, собиравший заказ.
 */
function order_short_task(string $guid): void
{
    $o = q('SELECT number, picker_id, short_task FROM orders WHERE guid = ?', [$guid])->fetch();
    if (!$o || $o['short_task']) {
        return;
    }
    $short = q(
        'SELECT l.qty, l.picked, l.short_note, COALESCE(p.sku, "") AS sku, COALESCE(p.name, "") AS name
         FROM order_lines l LEFT JOIN products p ON p.guid = l.guid WHERE l.order_guid = ? AND l.picked < l.qty ORDER BY l.line_no',
        [$guid],
    )->fetchAll();
    if (!$short) {
        return;
    }
    $user = ['id' => (int)($o['picker_id'] ?: q('SELECT id FROM users WHERE role = "owner" ORDER BY id LIMIT 1')->fetchColumn())];
    $id = 'short-' . substr(md5($guid), 0, 20);
    $items = [];
    $lines = [];
    foreach ($short as $s) {
        $miss = (float)$s['qty'] - (float)$s['picked'];
        $hint = 'не хватило ' . fmt_num($miss) . ' из ' . fmt_num((float)$s['qty']) . ($s['short_note'] !== '' ? " ({$s['short_note']})" : '');
        if ($s['sku'] !== '') {
            $items[] = ['sku' => $s['sku'], 'hint' => $hint];
        }
        $lines[] = '— ' . ($s['name'] !== '' ? $s['name'] : $s['sku']) . ': ' . $hint;
    }
    board_apply($user, [
        'type' => 'task.create', 'id' => $id, 'to' => 'stock', 'kind' => 'count',
        'title' => "Пересчитать: недостача при сборке {$o['number']}",
        'desc' => 'По ' . erp_name() . " товар был, на полке не нашли.\n" . implode("\n", $lines),
        'items' => $items,
    ]);
    q('UPDATE orders SET short_task = ? WHERE guid = ?', [$id, $guid]);
}

function fmt_num(float $x): string
{
    return rtrim(rtrim(number_format($x, 3, ',', ''), '0'), ',');
}

/** GET /api/1c/reprices — опт: новая стоимость доставки для строки «Доставка заказа»: [{id, order, amount, old}]. */
function c1_reprices(): array
{
    $out = [];
    foreach (q('SELECT r.id, r.order_guid, r.amount, r.old_amount FROM order_reprices r WHERE r.status = "pending" ORDER BY r.id LIMIT 50') as $r) {
        $out[] = ['id' => (int)$r['id'], 'order' => $r['order_guid'], 'amount' => (float)$r['amount'], 'old' => (float)$r['old_amount']];
    }
    return ['items' => $out];
}

/** POST /api/1c/reprices_ack {items: [{id, ok, error}]}. */
function c1_reprices_ack(array $in): array
{
    $n = 0;
    foreach ((array)($in['items'] ?? []) as $it) {
        $ok = !empty($it['ok']);
        $n += q('UPDATE order_reprices SET status = ?, error = ?, done_at = NOW() WHERE id = ? AND status = "pending"',
            [$ok ? 'done' : 'error', $ok ? '' : str_cut((string)($it['error'] ?? 'ошибка'), 500), (int)($it['id'] ?? 0)])->rowCount();
    }
    return ['acked' => $n];
}

function c1_photo(int $id): never
{
    $file = q('SELECT file FROM order_photos WHERE id = ?', [$id])->fetchColumn();
    $path = $file ? storage('photos') . '/' . $file : '';
    if (!$file || !is_file($path)) {
        throw new HttpError(404, 'Нет фото');
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
