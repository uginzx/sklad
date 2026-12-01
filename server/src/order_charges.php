<?php
declare(strict_types=1);

/*
 * Доплата к заказу с телефона (упаковка, обрешётка, доставка до ТК…): строка-услуга «Доплата» в заказе учёта.
 * Сайт не трогаем. Телефон шлёт события charge {uuid, order, amount, reason} и charge_del {charge: uuid}.
 *
 * GET  /api/1c/charges                       — что дописать или убрать: [{id, op: add|del, order, amount, reason, author}]
 * POST /api/1c/charges_ack {items:[{id, ok, error}]}
 * Для lsFusion то же самое приходит в inbox (charges) и подтверждается в push (ack.charges).
 */

const CHARGE_MAX = 1000000;

/** Доплата с телефона: заказ в сборке (есть в выгрузке учёта), сумма больше нуля. */
function ev_charge(array $user, array $ev): void
{
    $o = ev_order($ev);
    $amount = $ev['amount'] ?? 0;
    if (!is_numeric($amount) || (float)$amount <= 0 || (float)$amount > CHARGE_MAX) {
        throw new HttpError(400, 'сумма доплаты — больше нуля');
    }
    $reason = trim(preg_replace('/\s+/u', ' ', (string)($ev['reason'] ?? '')));
    if ($reason === '') {
        throw new HttpError(400, 'укажите, за что доплата');
    }
    q('INSERT INTO order_charges (uuid, order_guid, amount, reason, user_id) VALUES (?, ?, ?, ?, ?)',
        [strtolower((string)$ev['uuid']), $o['guid'], round((float)$amount, 2), str_cut($reason, 100), $user['id']]);
    touch_entity('order', $o['guid']);
}

/** Убрать доплату: ещё не в учёте — просто снимается, уже в учёте — строка убирается и там. */
function ev_charge_del(array $ev): void
{
    $uuid = strtolower((string)($ev['charge'] ?? ''));
    $c = q('SELECT id, order_guid, status FROM order_charges WHERE uuid = ? FOR UPDATE', [$uuid])->fetch();
    if (!$c) {
        return;
    }
    $next = match ($c['status']) {
        'pending', 'error' => 'deleted',
        'done' => 'del_pending',
        default => null,
    };
    if ($next) {
        q('UPDATE order_charges SET status = ?, error = "" WHERE id = ?', [$next, $c['id']]);
        touch_entity('order', $c['order_guid']);
    }
}

/** Доплаты заказа для телефона (кроме убранных). */
function charges_out(string $order): array
{
    $out = [];
    foreach (q('SELECT c.uuid, c.amount, c.reason, c.status, c.error, c.created_at, COALESCE(u.name, "") AS user FROM order_charges c
                LEFT JOIN users u ON u.id = c.user_id WHERE c.order_guid = ? AND c.status <> "deleted" ORDER BY c.id', [$order]) as $c) {
        $out[] = ['uuid' => $c['uuid'], 'amount' => (float)$c['amount'], 'reason' => $c['reason'], 'status' => $c['status'],
            'error' => $c['error'], 'user' => $c['user'], 'at' => date('c', strtotime($c['created_at']))];
    }
    return $out;
}

/** Что учёту дописать (add) или убрать (del). */
function c1_charges(): array
{
    $out = [];
    foreach (q('SELECT c.id, c.order_guid, c.amount, c.reason, c.status, COALESCE(u.name, "") AS author FROM order_charges c
                JOIN orders o ON o.guid = c.order_guid LEFT JOIN users u ON u.id = c.user_id
                WHERE c.status IN ("pending", "del_pending") ORDER BY c.id LIMIT 100') as $c) {
        $out[] = ['id' => (int)$c['id'], 'op' => $c['status'] === 'pending' ? 'add' : 'del', 'order' => $c['order_guid'],
            'amount' => (float)$c['amount'], 'reason' => $c['reason'], 'author' => $c['author']];
    }
    return ['items' => $out];
}

/**
 * Ответ учёта. Дописал строку, а на телефоне доплату уже убрали — теперь строку надо убрать (del_pending).
 * Не смог убрать — доплата остаётся в заказе с ошибкой.
 */
function c1_charges_ack(array $in): array
{
    $n = 0;
    foreach ((array)($in['items'] ?? []) as $it) {
        $ok = !empty($it['ok']);
        $err = $ok ? '' : str_cut((string)($it['error'] ?? 'ошибка учёта'), 500);
        tx_begin();
        $c = q('SELECT id, order_guid, status FROM order_charges WHERE id = ? FOR UPDATE', [(int)($it['id'] ?? 0)])->fetch();
        $next = match ($c['status'] ?? '') {
            'pending' => $ok ? 'done' : 'error',
            'deleted' => $ok ? 'del_pending' : null,
            'del_pending' => $ok ? 'deleted' : 'done',
            default => null,
        };
        if ($next) {
            q('UPDATE order_charges SET status = ?, error = ?, done_at = NOW() WHERE id = ?', [$next, $err, $c['id']]);
            touch_entity('order', $c['order_guid']);
            $n++;
        }
        tx_commit();
    }
    return ['acked' => $n];
}

/** Услуги заказа из выгрузки учёта: [{name, sum}], null — учёт их не прислал (старая версия). */
function order_services_in(array $it): ?array
{
    if (!isset($it['services']) || !is_array($it['services'])) {
        return null;
    }
    $out = [];
    foreach ($it['services'] as $s) {
        $name = trim((string)($s['name'] ?? ''));
        if ($name !== '') {
            $out[] = ['name' => str_cut($name, 200), 'sum' => round((float)($s['sum'] ?? 0), 2)];
        }
    }
    return $out;
}
