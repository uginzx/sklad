<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/api_1c.php';
require_once dirname(__DIR__) . '/src/api_app.php';

// Дозаказ (order_add → 1С) и удаление заказов из списка (order_hide / order_unhide).

const O = 'b1b2c3d4-0000-0000-0000-0000000000a1';
const P1 = 'a1b2c3d4-0000-0000-0000-0000000000b1';
const P2 = 'a1b2c3d4-0000-0000-0000-0000000000b2';

function a_user(string $name = 'Кладовщик'): array
{
    q('INSERT INTO users (name, pin_hash) VALUES (?, "")', [$name]);
    return ['id' => (int)db()->lastInsertId(), 'name' => $name];
}

function a_setup(): array
{
    t_reset();
    $u = a_user();
    c1_products(['items' => [
        ['guid' => P1, 'code' => 'C1', 'sku' => 'S1', 'name' => 'Товар 1'],
        ['guid' => P2, 'code' => 'C2', 'sku' => 'S2', 'name' => 'Товар 2'],
    ]]);
    a_export([[1, P1, 2]]);
    return $u;
}

/** Выгрузка заказов из 1С: строки [n, guid, qty]. */
function a_export(array $lines): void
{
    c1_orders(['items' => [[
        'guid' => O, 'number' => 'СА-1', 'date' => '2026-11-26T10:00:00', 'customer' => 'Покупатель', 'state' => 'В работе',
        'lines' => array_map(fn($l) => ['n' => $l[0], 'guid' => $l[1], 'qty' => $l[2], 'unit' => 'шт'], $lines),
    ]]]);
}

function a_ev(array $u, string $type, array $ev): array
{
    $ev += ['uuid' => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff)), 'type' => $type, 'order' => O];
    $r = app_events($u, ['events' => [$ev]]);
    return $r + ['uuid' => $ev['uuid']];
}

/** Строки заказа как их видит телефон: [guid => [qty, picked, add]]. */
function a_lines(): array
{
    $out = [];
    foreach (sync_orders([O])[O]['lines'] as $l) {
        $out[$l['guid']] = [$l['qty'], $l['picked'], $l['add']];
    }
    return $out;
}

function test_add_new_product_line(): void
{
    $u = a_setup();
    $r = a_ev($u, 'order_add', ['guid' => P2, 'qty' => 3]);
    t_eq($r['rejected'], [], 'дозаказ принят');
    t_eq(a_lines()[P2], [3.0, 0.0, 3.0], 'новая строка с пометкой дозаказа');
    $adds = sync_orders([O])[O]['adds'];
    t_eq([count($adds), $adds[0]['status']], [1, 'pending'], 'дозаказ ждёт 1С');
    $out = c1_order_adds()['items'];
    t_eq([count($out), $out[0]['guid'], $out[0]['qty'], $out[0]['author']], [1, P2, 3.0, 'Кладовщик'], '1С получает дозаказ');
}

function test_add_existing_merges(): void
{
    $u = a_setup();
    a_ev($u, 'order_add', ['guid' => P1, 'qty' => 1]);
    $l = a_lines();
    t_eq(count($l), 1, 'строка одна');
    t_eq($l[P1], [3.0, 0.0, 1.0], 'количество выросло, дозаказ отмечен');
}

function test_export_keeps_pending_add(): void
{
    $u = a_setup();
    a_ev($u, 'order_add', ['guid' => P2, 'qty' => 3]);
    a_ev($u, 'line', ['guid' => P2, 'char' => '', 'picked' => 2]);
    a_export([[1, P1, 2]]); // 1С ещё не записала дозаказ
    t_eq(a_lines()[P2], [3.0, 2.0, 3.0], 'выгрузка 1С не потеряла дозаказ и собранное');
}

function test_ack_then_export_no_double(): void
{
    $u = a_setup();
    a_ev($u, 'order_add', ['guid' => P1, 'qty' => 1]);
    a_ev($u, 'line', ['guid' => P1, 'char' => '', 'picked' => 3]);
    $uuid = c1_order_adds()['items'][0]['uuid'];
    c1_order_adds_ack(['items' => [['uuid' => $uuid, 'ok' => true]]]);
    a_export([[1, P1, 3]]); // в 1С количество уже 3
    t_eq(a_lines()[P1], [3.0, 3.0, 0.0], 'без удвоения, собранное на месте');
    t_eq(sync_orders([O])[O]['adds'], [], 'выполненный дозаказ не показывается');
    t_eq(c1_order_adds()['items'], [], '1С больше не получает');
}

function test_error_removes_overlay(): void
{
    $u = a_setup();
    $r = a_ev($u, 'order_add', ['guid' => P2, 'qty' => 3]);
    c1_order_adds_ack(['items' => [['uuid' => $r['uuid'], 'ok' => false, 'error' => 'Заказ закрыт']]]);
    t_eq(isset(a_lines()[P2]), false, 'ошибка 1С снимает строку');
    $adds = sync_orders([O])[O]['adds'];
    t_eq([$adds[0]['status'], $adds[0]['error']], ['error', 'Заказ закрыт'], 'ошибка видна');
    a_ev($u, 'order_add_drop', ['add' => $r['uuid']]);
    t_eq(sync_orders([O])[O]['adds'], [], '«Убрать» скрывает ошибку');
}

function test_add_sent_rejected(): void
{
    $u = a_setup();
    q('UPDATE orders SET status = "sent" WHERE guid = ?', [O]);
    $r = a_ev($u, 'order_add', ['guid' => P2, 'qty' => 1]);
    t_eq(count($r['rejected']), 1, 'в переданный заказ нельзя');
    $r = a_ev($u, 'order_add', ['guid' => P2, 'qty' => 0, 'order' => O]);
    t_eq(count($r['rejected']), 1, 'нулевое количество — нельзя');
}

function test_add_done_returns_to_picking(): void
{
    $u = a_setup();
    q('UPDATE orders SET status = "done" WHERE guid = ?', [O]);
    a_ev($u, 'order_add', ['guid' => P2, 'qty' => 1]);
    t_eq(sync_orders([O])[O]['status'], 'picking', 'собранный заказ снова в сборке');
}

function test_hidden_survives_export(): void
{
    $u = a_setup();
    a_ev($u, 'order_hide', []);
    $h = sync_orders([O])[O]['hidden'];
    t_eq($h['by'], 'Кладовщик', 'скрыт, видно кем');
    a_export([[1, P1, 5]]); // заказ поменяли в 1С
    t_eq(sync_orders([O])[O]['hidden'] !== null, true, 'изменение в 1С не возвращает');
    a_ev($u, 'order_unhide', []);
    t_eq(sync_orders([O])[O]['hidden'], null, 'вернули');
}

test_add_new_product_line();
test_add_existing_merges();
test_export_keeps_pending_add();
test_ack_then_export_no_double();
test_error_removes_overlay();
test_add_sent_rejected();
test_add_done_returns_to_picking();
test_hidden_survives_export();
