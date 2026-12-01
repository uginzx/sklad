<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/api_app.php';
require_once dirname(__DIR__) . '/src/api_1c.php';
require_once dirname(__DIR__) . '/src/api_board.php';

// Недостача при сборке (1С уменьшает заказ до собранного, задание на пересчёт) и удаление фото (с очередью для 1С).

const SO = 'b1b2c3d4-0000-0000-0000-0000000000c1';
const SP1 = 'a1b2c3d4-0000-0000-0000-0000000000d1';
const SP2 = 'a1b2c3d4-0000-0000-0000-0000000000d2';
const SP3 = 'a1b2c3d4-0000-0000-0000-0000000000d3';

function s_uuid(): string
{
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
}

function s_setup(): array
{
    t_reset();
    q('INSERT INTO users (name, pin_hash) VALUES ("Кладовщик", "")');
    $u = ['id' => (int)db()->lastInsertId(), 'name' => 'Кладовщик'];
    c1_products(['items' => [
        ['guid' => SP1, 'code' => 'C1', 'sku' => 'S1', 'name' => 'Фонарь'],
        ['guid' => SP2, 'code' => 'C2', 'sku' => 'S2', 'name' => 'Колодки'],
        ['guid' => SP3, 'code' => 'C3', 'sku' => 'S3', 'name' => 'Цепь'],
    ]]);
    s_export([[1, SP1, 3], [2, SP2, 20], [3, SP3, 5]]);
    return $u;
}

function s_export(array $lines): void
{
    c1_orders(['items' => [[
        'guid' => SO, 'number' => 'СА-1', 'date' => '2026-11-27T10:00:00', 'customer' => 'Ромашка', 'state' => 'В работе',
        'lines' => array_map(fn($l) => ['n' => $l[0], 'guid' => $l[1], 'qty' => $l[2], 'unit' => 'шт'], $lines),
    ]]]);
}

function s_ev(array $u, string $type, array $ev): array
{
    $ev += ['uuid' => s_uuid(), 'type' => $type, 'order' => SO];
    return app_events($u, ['events' => [$ev]]);
}

/** Собрать: фонарь 1 из 3, колодки 0 из 20, цепь полностью — и передать в 1С. */
function s_pick_and_send(array $u): void
{
    s_ev($u, 'line', ['guid' => SP1, 'char' => '', 'picked' => 1, 'note' => 'Не хватает']);
    s_ev($u, 'line', ['guid' => SP3, 'char' => '', 'picked' => 5]);
    s_ev($u, 'finish', []);
    q('UPDATE orders SET finished_at = NOW() - INTERVAL 5 MINUTE WHERE guid = ?', [SO]);
    $r = c1_results()['items'];
    t_eq([count($r), $r[0]['complete']], [1, false], '1С получает итог с недостачей');
    c1_ack(['guids' => [SO]]);
}

function test_reduced_order_stays_sent(): void
{
    $u = s_setup();
    s_pick_and_send($u);
    s_export([[1, SP1, 1], [3, SP3, 5]]); // 1С уменьшила заказ до собранного
    $o = sync_orders([SO])[SO];
    t_eq($o['status'], 'sent', 'уменьшенный до собранного заказ не возвращается в сборку');
    t_eq(array_map(fn($l) => [$l['qty'], $l['picked']], $o['lines']), [[1.0, 1.0], [5.0, 5.0]], 'строки = собранному');
}

function test_other_change_still_resets(): void
{
    $u = s_setup();
    s_pick_and_send($u);
    s_export([[1, SP1, 2], [3, SP3, 5]]); // поменяли не так, как собрали
    t_eq(sync_orders([SO])[SO]['status'], 'new', 'другое изменение состава — заказ снова собирать');
}

function test_short_task_once(): void
{
    $u = s_setup();
    s_pick_and_send($u);
    $t = q('SELECT title, kind, to_role, items, descr FROM board_tasks')->fetchAll();
    t_eq(count($t), 1, 'одно задание на пересчёт');
    t_eq([$t[0]['kind'], $t[0]['to_role']], ['count', 'stock'], 'задание складу, «пересчитать»');
    $items = json_decode($t[0]['items'], true);
    t_eq(array_column($items, 'sku'), ['S1', 'S2'], 'в задании — товары с недостачей');
    t_eq($items[0]['hint'], 'не хватило 2 из 3 (Не хватает)', 'подсказка: сколько не хватило');
    q('UPDATE orders SET status = "done", finished_at = NOW() - INTERVAL 5 MINUTE, offered_at = NULL WHERE guid = ?', [SO]);
    c1_results();
    c1_ack(['guids' => [SO]]);
    t_eq((int)q('SELECT COUNT(*) FROM board_tasks')->fetchColumn(), 1, 'повторная передача не дублирует задание');
}

function test_full_pick_no_task(): void
{
    $u = s_setup();
    foreach ([[SP1, 3], [SP2, 20], [SP3, 5]] as [$g, $n]) {
        s_ev($u, 'line', ['guid' => $g, 'char' => '', 'picked' => $n]);
    }
    s_ev($u, 'finish', []);
    q('UPDATE orders SET finished_at = NOW() - INTERVAL 5 MINUTE WHERE guid = ?', [SO]);
    c1_results();
    c1_ack(['guids' => [SO]]);
    t_eq((int)q('SELECT COUNT(*) FROM board_tasks')->fetchColumn(), 0, 'собрано полностью — задания нет');
}

function test_order_photo_delete_after_sent(): void
{
    $u = s_setup();
    q('INSERT INTO order_photos (order_guid, file, user_id, sent_1c) VALUES (?, "x.jpg", ?, 1)', [SO, $u['id']]);
    $id = (int)db()->lastInsertId();
    q('UPDATE orders SET status = "sent" WHERE guid = ?', [SO]);
    $r = s_ev($u, 'photo_del', ['photo' => $id]);
    t_eq($r['rejected'], [], 'фото переданного заказа удаляется');
    $d = c1_photo_dels()['items'];
    t_eq([count($d), $d[0]['kind'], $d[0]['name']], [1, 'order', "Сборка СА-1 ($id)"], '1С получает, какой файл заказа удалить');
    c1_photo_dels_ack(['items' => [['id' => $d[0]['id'], 'ok' => true]]]);
    t_eq(c1_photo_dels()['items'], [], 'после ответа 1С очередь пуста');
}

function test_product_photo_delete(): void
{
    $u = s_setup();
    $file = storage('product_photos') . '/t.jpg';
    $im = imagecreatetruecolor(600, 400);
    imagejpeg($im, $file, 80);
    q('INSERT INTO product_photos (guid, uuid, file, user_id) VALUES (?, ?, "t.jpg", ?)', [SP1, s_uuid(), $u['id']]);
    $a = (int)db()->lastInsertId();
    copy($file, storage('product_photos') . '/t2.jpg');
    q('INSERT INTO product_photos (guid, uuid, file, user_id) VALUES (?, ?, "t2.jpg", ?)', [SP1, s_uuid(), $u['id']]);
    $b = (int)db()->lastInsertId();

    // Первый ушёл в 1С (1.10.0 сообщила имя файла), второй ещё нет.
    c1_product_photos();
    c1_product_photos_ack(['ids' => [$a], 'names' => [$a => 'S1_1']]);
    t_eq(count(product_photos_list(SP1)['items']), 2, 'телефон видит оба снимка');

    $r = product_photo_delete($u, SP1, $b);
    t_eq($r['in_1c'], 'none', 'не переданный в 1С — просто удалён');
    t_eq(array_column(c1_product_photos()['items'], 'id'), [], 'удалённый снимок 1С не отдаётся');

    $r = product_photo_delete($u, SP1, $a);
    t_eq($r['in_1c'], 'queued', 'переданный — в очередь на удаление в 1С');
    $d = c1_photo_dels()['items'];
    t_eq([$d[0]['kind'], $d[0]['owner'], $d[0]['name']], ['product', SP1, 'S1_1'], '1С получает имя файла номенклатуры');
    t_eq(product_photos_list(SP1)['items'], [], 'на телефоне снимков нет');
    t_eq(q('SELECT photo FROM products WHERE guid = ?', [SP1])->fetchColumn(), null, 'миниатюра товара снята');
}

test_reduced_order_stays_sent();
test_other_change_still_resets();
test_short_task_once();
test_full_pick_no_task();
test_order_photo_delete_after_sent();
test_product_photo_delete();
echo 'OK ', $GLOBALS['t_count'], "\n";
