<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/api_erp.php';
require_once dirname(__DIR__) . '/src/api_app.php';

// Обмен lsFusion (/api/erp): только изменения в посылке, снятые заказы, подтверждения в посылке, длинный опрос.

const P1 = 'e0000000-0000-0000-0000-000000000001';
const P2 = 'e0000000-0000-0000-0000-000000000002';
const O1 = 'e0000000-0000-0000-0000-0000000000a1';
const O2 = 'e0000000-0000-0000-0000-0000000000a2';

function e_item(string $g, float $stock, string $cell = ''): array
{
    return ['guid' => $g, 'code' => substr($g, -3), 'sku' => 'S' . substr($g, -1), 'name' => "Товар $g", 'stock' => $stock, 'cell' => $cell];
}

function e_order(string $g, float $qty): array
{
    return ['guid' => $g, 'number' => 'N' . substr($g, -2), 'date' => '2026-11-27 10:00:00', 'customer' => 'Покупатель',
            'lines' => [['n' => 1, 'guid' => P1, 'qty' => $qty]]];
}

function e_active(string $g): int
{
    return (int)q('SELECT active FROM orders WHERE guid = ?', [$g])->fetchColumn();
}

function test_products_delta(): void
{
    t_reset();
    erp_push(['products' => ['full' => true, 'items' => [e_item(P1, 5, '01-1'), e_item(P2, 3)], 'cells' => ['01-1', '01-2']]]);
    t_eq((int)q('SELECT COUNT(*) FROM products WHERE deleted = 0')->fetchColumn(), 2, 'полная выгрузка');
    t_eq((int)q('SELECT COUNT(*) FROM cells')->fetchColumn(), 2, 'ячейки заведены');
    // только изменившийся товар: второй не снимается
    $r = erp_push(['products' => ['items' => [e_item(P1, 7, '01-1')]]]);
    t_eq($r['products']['changed'], 1, 'изменение принято');
    t_eq($r['products']['removed'], 0, 'без full ничего не снимается');
    t_eq((float)q('SELECT stock FROM products WHERE guid = ?', [P1])->fetchColumn(), 7.0, 'остаток обновлён');
    t_eq((int)q('SELECT deleted FROM products WHERE guid = ?', [P2])->fetchColumn(), 0, 'второй товар на месте');
    erp_push(['products' => ['items' => [e_item(P2, 3) + ['deleted' => true]]]]);
    t_eq((int)q('SELECT deleted FROM products WHERE guid = ?', [P2])->fetchColumn(), 1, 'снятый товар помечен');
    t_eq(meta_get('products_at') !== '', true, 'остатки свежие на время посылки');
}

function test_orders_delta_and_remove(): void
{
    t_reset();
    erp_push(['products' => ['full' => true, 'items' => [e_item(P1, 5)]]]);
    erp_push(['orders' => ['full' => true, 'items' => [e_order(O1, 1), e_order(O2, 2)]]]);
    t_eq([e_active(O1), e_active(O2)], [1, 1], 'оба заказа на сборке');
    $r = erp_push(['orders' => ['items' => [e_order(O1, 3)]]]);
    t_eq([$r['orders']['changed'], $r['orders']['removed']], [1, 0], 'изменение без снятия остальных');
    t_eq(e_active(O2), 1, 'второй заказ не снят');
    t_eq((float)q('SELECT qty FROM order_lines WHERE order_guid = ?', [O1])->fetchColumn(), 3.0, 'строка обновлена');
    $r = erp_push(['orders' => ['remove' => [O2]]]);
    t_eq([$r['orders']['removed'], e_active(O2), e_active(O1)], [1, 0, 1], 'снят только названный');
    // 1С по-прежнему шлёт полный список без full
    c1_orders(['items' => [e_order(O2, 2)]]);
    t_eq([e_active(O1), e_active(O2)], [0, 1], 'полный список 1С снимает остальные');
}

function test_inbox_and_ack(): void
{
    t_reset();
    erp_push(['products' => ['full' => true, 'items' => [e_item(P1, 5, '01-1')], 'cells' => ['01-1']]]);
    $box = erp_inbox(0);
    t_eq(erp_empty($box), true, 'пока ничего нет');
    t_eq($box['cells'], ['01-1'], 'коды ячеек приходят всегда');
    // товар переставили на телефоне
    $created = 0;
    $c2 = c1_cell_id('02-1', $created);
    q('UPDATE placements SET is_main = 0 WHERE guid = ?', [P1]);
    q('INSERT INTO placements (cell_id, guid, is_main) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE is_main = 1', [$c2, P1]);
    $box = erp_inbox(0);
    t_eq(count($box['moved']), 1, 'перестановка в выдаче');
    t_eq([$box['moved'][0]['was'], $box['moved'][0]['cell']], ['01-1', '02-1'], 'было и стало');
    $r = erp_push(['ack' => ['cells' => ['items' => [['guid' => P1, 'cell' => '02-1']]]]]);
    t_eq($r['ack']['cells']['acked'], 1, 'подтверждение в посылке');
    t_eq(erp_empty(erp_inbox(0)), true, 'после подтверждения выдача пуста');
}

function test_long_poll_wakes(): void
{
    t_reset();
    $t = microtime(true);
    erp_inbox(1);
    t_eq(microtime(true) - $t >= 0.9, true, 'пустая выдача ждёт');
    t_eq(microtime(true) - $t < 3, true, 'и не дольше заданного');
}

function test_remove_by_guid(): void
{
    t_reset();
    erp_push(['products' => ['full' => true, 'items' => [e_item(P1, 5), e_item(P2, 3)]],
              'customers' => ['full' => true, 'items' => [['guid' => O1, 'name' => 'Покупатель']]],
              'orders' => ['full' => true, 'items' => [e_order(O1, 1), e_order(O2, 2)]]]);
    $r = erp_push(['products_remove' => [P2], 'customers_remove' => [O1], 'orders_remove' => [O2]]);
    t_eq([$r['products_removed'], $r['customers_removed'], $r['orders']['removed']], [1, 1, 1], 'сняты по GUID');
    t_eq((int)q('SELECT deleted FROM products WHERE guid = ?', [P2])->fetchColumn(), 1, 'товар снят');
    t_eq((int)q('SELECT deleted FROM products WHERE guid = ?', [P1])->fetchColumn(), 0, 'другой товар на месте');
    t_eq((int)q('SELECT deleted FROM customers WHERE guid = ?', [O1])->fetchColumn(), 1, 'покупатель снят');
    t_eq([e_active(O1), e_active(O2)], [1, 0], 'снят только названный заказ');
    $r = erp_push(['products_remove' => [P2]]);
    t_eq($r['products_removed'], 0, 'повтор ничего не меняет');
}

function e_user(): array
{
    q('INSERT INTO users (name, pin_hash) VALUES ("Кладовщик", "")');
    return ['id' => (int)db()->lastInsertId(), 'name' => 'Кладовщик'];
}

function test_photo_dels_and_names(): void
{
    t_reset();
    $u = e_user();
    erp_push(['products' => ['full' => true, 'items' => [e_item(P1, 5)]]]);
    is_dir(storage('product_photos')) || mkdir(storage('product_photos'), 0777, true);
    imagejpeg(imagecreatetruecolor(600, 400), storage('product_photos') . '/e.jpg', 80);
    q('INSERT INTO product_photos (guid, uuid, file, user_id) VALUES (?, ?, "e.jpg", ?)', [P1, 'e0000000-0000-4000-8000-0000000000f1', $u['id']]);
    $id = (int)db()->lastInsertId();
    t_eq(array_column(erp_inbox(0)['product_photos'], 'id'), [$id], 'снимок в выдаче');
    erp_push(['ack' => ['product_photos' => ['ids' => [$id]]]]);
    t_eq(q('SELECT c1_name FROM product_photos WHERE id = ?', [$id])->fetchColumn(), 'sklad:' . P1 . ":$id", 'имя снимка в учёте проставлено');
    t_eq(product_photo_delete($u, P1, $id)['in_1c'], 'queued', 'удаление с телефона — в очередь для учёта');
    error_clear_last(); // миниатюры в тесте нет — @unlink её не нашёл
    $d = erp_inbox(0)['photo_dels'];
    t_eq([count($d), $d[0]['kind'], $d[0]['photo_id'], $d[0]['owner']], [1, 'product', $id, P1], 'удаление в выдаче с номером снимка');
    erp_push(['ack' => ['photo_dels' => ['items' => [['id' => $d[0]['id'], 'ok' => true]]]]]);
    t_eq(erp_inbox(0)['photo_dels'], [], 'после подтверждения выдача пуста');
}

function test_order_adds_via_erp(): void
{
    t_reset();
    $u = e_user();
    erp_push(['products' => ['full' => true, 'items' => [e_item(P1, 5), e_item(P2, 3)]],
              'orders' => ['full' => true, 'items' => [e_order(O1, 1)]]]);
    app_events($u, ['events' => [['uuid' => 'e0000000-0000-4000-8000-0000000000a9', 'type' => 'order_add', 'order' => O1, 'guid' => P2, 'qty' => 2]]]);
    $a = erp_inbox(0)['order_adds'];
    t_eq([count($a), $a[0]['guid'], $a[0]['qty']], [1, P2, 2.0], 'дозаказ в выдаче');
    erp_push(['ack' => ['order_adds' => ['items' => [['uuid' => $a[0]['uuid'], 'ok' => true]]]]]);
    t_eq(erp_inbox(0)['order_adds'], [], 'подтверждён');
    t_eq(q('SELECT status FROM order_adds WHERE uuid = ?', [$a[0]['uuid']])->fetchColumn(), 'done', 'дозаказ выполнен');
}

function test_bad_part(): void
{
    t_reset();
    try {
        erp_push(['orders' => 'x']);
        t_eq(true, false, 'ждали ошибку');
    } catch (HttpError $e) {
        t_eq($e->status, 400, 'часть не объект — 400');
    }
}

function test_charges_and_reprices_via_erp(): void
{
    t_reset();
    erp_push(['products' => ['full' => true, 'items' => [e_item(P1, 5)]]]);
    erp_push(['orders' => ['full' => true, 'items' => [e_order(O1, 1) + ['services' => [['name' => 'Доставка заказа', 'sum' => 450]]]]]]);
    t_eq(sync_orders([O1])[O1]['services'], [['name' => 'Доставка заказа', 'sum' => 450.0]], 'доставка из lsFusion на телефоне');
    q('INSERT INTO users (name, pin_hash) VALUES ("Кладовщик", "")');
    $u = ['id' => (int)db()->lastInsertId(), 'name' => 'Кладовщик'];
    app_events($u, ['events' => [['uuid' => 'e0000000-0000-4000-8000-0000000000c1', 'type' => 'charge', 'order' => O1, 'amount' => 200, 'reason' => 'Упаковка']]]);
    q('INSERT INTO order_reprices (order_guid, old_amount, amount) VALUES (?, 450, 600)', [O1]);
    $box = erp_inbox(0);
    t_eq([count($box['charges']), $box['charges'][0]['op'], $box['charges'][0]['reason']], [1, 'add', 'Упаковка'], 'доплата в inbox');
    t_eq([count($box['reprices']), $box['reprices'][0]['amount']], [1, 600.0], 'новая доставка в inbox');
    $r = erp_push(['ack' => ['charges' => ['items' => [['id' => $box['charges'][0]['id'], 'ok' => true]]],
        'reprices' => ['items' => [['id' => $box['reprices'][0]['id'], 'ok' => true]]]]]);
    t_eq([$r['ack']['charges']['acked'], $r['ack']['reprices']['acked']], [1, 1], 'подтверждения приняты');
    t_eq(erp_empty(erp_collect()), true, 'больше нечего забирать');
}

function test_customer_edits_via_erp(): void
{
    t_reset();
    q('INSERT INTO users (name, pin_hash) VALUES ("Кладовщик", "")');
    $u = ['id' => (int)db()->lastInsertId(), 'name' => 'Кладовщик'];
    $c = 'a1b2c3d4-0000-0000-0000-0000000000f1';
    erp_push(['customers' => ['items' => [['guid' => $c, 'name' => 'Иванов', 'phone' => '1', 'inn' => '', 'kind' => 'person']]]]);
    app_events($u, ['events' => [['uuid' => 'a1b2c3d4-0000-4000-8000-0000000000f2', 'type' => 'customer_edit', 'customer' => $c, 'email' => '']]]);
    t_eq(erp_collect()['customer_edits'], [], 'почта и так пустая — правки нет');
    app_events($u, ['events' => [['uuid' => 'a1b2c3d4-0000-4000-8000-0000000000f3', 'type' => 'customer_edit', 'customer' => $c, 'phone' => '2']]]);
    $e = erp_collect()['customer_edits'];
    t_eq([$e[0]['fields'], $e[0]['phone']], ['phone', '2'], 'правка в inbox');
    $r = erp_push(['ack' => ['customer_edits' => ['items' => [['id' => $e[0]['id'], 'ok' => true]]]]]);
    t_eq([$r['ack']['customer_edits']['acked'], erp_collect()['customer_edits']], [1, []], 'подтверждена');
}

test_products_delta();
test_orders_delta_and_remove();
test_inbox_and_ack();
test_long_poll_wakes();
test_remove_by_guid();
test_photo_dels_and_names();
test_order_adds_via_erp();
test_bad_part();
test_charges_and_reprices_via_erp();
test_customer_edits_via_erp();
