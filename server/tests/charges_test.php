<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/api_app.php';
require_once dirname(__DIR__) . '/src/api_1c.php';

// Доплаты к заказу с телефона и услуги (доставка) из учёта.

const CO = 'b1b2c3d4-0000-0000-0000-0000000000e1';
const CP = 'a1b2c3d4-0000-0000-0000-0000000000e2';

function c_uuid(): string
{
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
}

function c_export(?array $services): void
{
    $it = ['guid' => CO, 'number' => 'СА-2', 'date' => '2026-12-01T10:00:00', 'customer' => 'Ромашка', 'state' => 'В работе',
        'lines' => [['n' => 1, 'guid' => CP, 'qty' => 2, 'unit' => 'шт']]];
    if ($services !== null) {
        $it['services'] = $services;
    }
    c1_orders(['items' => [$it]]);
}

function c_setup(): array
{
    t_reset();
    q('INSERT INTO users (name, pin_hash) VALUES ("Кладовщик", "")');
    $u = ['id' => (int)db()->lastInsertId(), 'name' => 'Кладовщик'];
    c1_products(['items' => [['guid' => CP, 'code' => 'C1', 'sku' => 'S1', 'name' => 'Фонарь']]]);
    c_export(null);
    return $u;
}

function c_ev(array $u, string $type, array $ev): array
{
    $ev += ['uuid' => c_uuid(), 'type' => $type, 'order' => CO];
    return app_events($u, ['events' => [$ev]]);
}

function c_order(): array
{
    return sync_orders([CO])[CO];
}

function test_services(): void
{
    c_setup();
    t_eq(c_order()['services'], [], 'старая 1С без услуг — пусто');
    $hash = q('SELECT hash FROM orders WHERE guid = ?', [CO])->fetchColumn();
    c_export(null);
    t_eq(q('SELECT hash FROM orders WHERE guid = ?', [CO])->fetchColumn(), $hash, 'без услуг отпечаток прежний');
    c_export([['name' => 'Доставка заказа', 'sum' => 695], ['name' => ' ', 'sum' => 1]]);
    t_eq(c_order()['services'], [['name' => 'Доставка заказа', 'sum' => 695.0]], 'доставка из учёта на телефоне');
    t_eq(c_order()['status'], 'new', 'услуги не возвращают заказ в сборку');
}

function test_charge_flow(): void
{
    $u = c_setup();
    $r = c_ev($u, 'charge', ['amount' => -5, 'reason' => 'Упаковка']);
    t_eq(count($r['rejected']), 1, 'минус не принимается');
    $r = c_ev($u, 'charge', ['amount' => 300, 'reason' => '']);
    t_eq(count($r['rejected']), 1, 'без причины не принимается');
    $id = c_uuid();
    c_ev($u, 'charge', ['uuid' => $id, 'amount' => '300', 'reason' => ' Упаковка ']);
    $c = c_order()['charges'];
    t_eq([count($c), $c[0]['amount'], $c[0]['reason'], $c[0]['status'], $c[0]['user']], [1, 300.0, 'Упаковка', 'pending', 'Кладовщик'], 'доплата на телефоне ждёт учёт');
    $it = c1_charges()['items'];
    t_eq([$it[0]['op'], $it[0]['order'], $it[0]['amount'], $it[0]['author']], ['add', CO, 300.0, 'Кладовщик'], 'учёт получает, что дописать');
    c1_charges_ack(['items' => [['id' => $it[0]['id'], 'ok' => true]]]);
    t_eq(c_order()['charges'][0]['status'], 'done', 'учёт дописал');
    t_eq(c1_charges()['items'], [], 'очередь пуста');

    c_ev($u, 'charge_del', ['charge' => $id]);
    $it = c1_charges()['items'];
    t_eq([count($it), $it[0]['op']], [1, 'del'], 'убранная на телефоне — убрать и в учёте');
    c1_charges_ack(['items' => [['id' => $it[0]['id'], 'ok' => false, 'error' => 'заказ закрыт']]]);
    t_eq([c_order()['charges'][0]['status'], c_order()['charges'][0]['error']], ['done', 'заказ закрыт'], 'не смог убрать — доплата осталась с ошибкой');
    c_ev($u, 'charge_del', ['charge' => $id]);
    c1_charges_ack(['items' => [['id' => c1_charges()['items'][0]['id'], 'ok' => true]]]);
    t_eq(c_order()['charges'], [], 'убрана');
}

function test_charge_removed_before_ack(): void
{
    $u = c_setup();
    $id = c_uuid();
    c_ev($u, 'charge', ['uuid' => $id, 'amount' => 150, 'reason' => 'Обрешётка']);
    $it = c1_charges()['items']; // учёт забрал «дописать»
    c_ev($u, 'charge_del', ['charge' => $id]); // а на телефоне тут же убрали
    t_eq(c_order()['charges'], [], 'на телефоне сразу не видно');
    c1_charges_ack(['items' => [['id' => $it[0]['id'], 'ok' => true]]]);
    t_eq(array_column(c1_charges()['items'], 'op'), ['del'], 'учёт дописал — теперь убрать');

    $id2 = c_uuid();
    c_ev($u, 'charge', ['uuid' => $id2, 'amount' => 50, 'reason' => 'Другое: скотч']);
    c_ev($u, 'charge_del', ['charge' => $id2]);
    t_eq(array_column(c1_charges()['items'], 'op'), ['del'], 'не дошедшая до учёта просто снята');
}

test_services();
test_charge_flow();
test_charge_removed_before_ack();
echo 'OK ', $GLOBALS['t_count'], "\n";
