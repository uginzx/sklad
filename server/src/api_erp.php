<?php
declare(strict_types=1);

/*
 * Обмен с учётной системой lsFusion (экземпляр склада для lsFusion). Ключ — тот же X-Sync-Key.
 * Два запроса вместо десятка /api/1c/*: всё, что пришло с телефонов, — одной выдачей; всё, что учёт отдаёт
 * складу, вместе с подтверждениями принятого — одной посылкой.
 *
 * GET  /api/erp/inbox?wait=N  — что учёту нужно забрать (ждёт до N с, ≤ 25, пока не появится):
 *      {results:[…], moved:[…], cells:[…], dims:[…], product_photos:[…], drafts:[…], inventories:[…], inv_active, ver}
 *      Состав элементов — как у ответов /api/1c/results, cells (items → moved), dims, product_photos, drafts,
 *      inventories (active → inv_active), order_adds (только на сервере с дозаказами), photo_dels — фото, удалённые
 *      на телефоне после передачи в учёт: [{id, kind: order|product, photo_id, owner}] (снимок товара в учёте —
 *      «sklad:<GUID товара>:<photo_id>», фото коробки — номер снимка photo_id у заказа owner),
 *      reprices — новая стоимость доставки заказа [{id, order, amount, old}] (строка доставки в заказе),
 *      charges — доплаты с телефона [{id, op: add|del, order, amount, reason, author}] (строка «Доплата»).
 *      customer_edits — правки покупателей [{id, customer, author, fields, name?, phone?, email?, address?}] (customers.php).
 *      Пустой ответ — ничего нет.
 * GET  /api/erp/photo/<id>, /api/erp/product_photo/<id> — JPEG фото коробки и снимка товара
 * POST /api/erp/push {ack:{…}, pricetypes, customers, orders, products} — каждая часть необязательна:
 *      ack.drafts {items}, ack.results {guids}, ack.cells {items}, ack.dims {items}, ack.product_photos {ids},
 *      ack.inventories {items}, ack.order_adds {items}, ack.photo_dels, ack.reprices, ack.charges, ack.customer_edits {items: [{id, ok, error}]} — те же тела, что у
 *      /api/1c/*_ack; ack.product_photos — без имён файлов: имя снимка в учёте всегда «sklad:<GUID товара>:<id>», сервер ставит его сам;
 *      pricetypes {items} — полный список; customers {items, full}; products {items, full, cells} — как у 1С;
 *      orders {items, full, remove:[guid]} — заказ может нести services [{name, sum}] (доставка и услуги);
 *      full: полный список (чего нет — снять с телефонов), иначе только
 *      изменившиеся, а remove — заказы, которые больше не собирать.
 *      products_remove, customers_remove, orders_remove: [guid] — снятые в учёте (удалены, больше не выгружаются,
 *      заказ больше не собирать); учёт знает их только по GUID, объекта у него может уже не быть.
 *      Порядок: подтверждения → виды цен → покупатели → заказы → товары. Ошибка части — HTTP-ошибка, сделанное до
 *      неё остаётся (каждая часть в своей транзакции), учёт повторяет посылку целиком: всё повторяемо.
 *
 * Учёт шлёт только изменения, поэтому после каждой посылки остатки на сервере свежие на это время (products_at):
 * пересчёт, подтверждённый в этой же посылке, уже учтён в пришедших с ней остатках.
 */

require_once __DIR__ . '/api_1c.php';
require_once __DIR__ . '/api_orders.php';
require_once __DIR__ . '/api_inventory.php';
require_once __DIR__ . '/product_photos.php';

const ERP_WAIT_MAX = 25;

function api_erp(string $method, array $parts): never
{
    require_1c();
    $route = $method . ' ' . ($parts[0] ?? '');
    match ($route) {
        'GET inbox' => json_out(erp_inbox(min(ERP_WAIT_MAX, max(0, (int)($_GET['wait'] ?? 0))))),
        'POST push' => json_out(erp_push(json_in())),
        'GET photo' => c1_photo((int)($parts[1] ?? 0)),
        'GET product_photo' => c1_product_photo((int)($parts[1] ?? 0)),
        default => throw new HttpError(404, 'Нет такого метода обмена'),
    };
}

/** Всё, что ждёт учёт. */
function erp_collect(): array
{
    $cells = c1_cells_out();
    $inv = c1_inventories();
    return [
        'results' => c1_results()['items'],
        'moved' => $cells['items'],
        'dims' => c1_dims_out()['items'],
        'product_photos' => c1_product_photos()['items'],
        'drafts' => c1_drafts()['items'],
        'inventories' => $inv['items'],
        'inv_active' => $inv['active'],
        'cells' => $cells['cells'],
        'photo_dels' => erp_photo_dels(),
        'reprices' => c1_reprices()['items'],
        'charges' => c1_charges()['items'],
        'customer_edits' => c1_customer_edits()['items'],
    ] + (function_exists('c1_order_adds') ? ['order_adds' => c1_order_adds()['items']] : []); // сервер с дозаказами
}

/** Фото, удалённые на телефоне, которые надо убрать и в учёте. В отличие от 1С учёту нужен номер снимка, а не имя файла. */
function erp_photo_dels(): array
{
    $out = [];
    foreach (q('SELECT id, kind, photo_id, owner FROM photo_dels WHERE status = "pending" ORDER BY id LIMIT 100') as $r) {
        $out[] = ['id' => (int)$r['id'], 'kind' => $r['kind'], 'photo_id' => (int)$r['photo_id'], 'owner' => $r['owner']];
    }
    return $out;
}

function erp_empty(array $box): bool
{
    foreach (['results', 'moved', 'dims', 'product_photos', 'drafts', 'inventories', 'order_adds', 'photo_dels', 'reprices', 'charges', 'customer_edits'] as $k) {
        if (!empty($box[$k])) {
            return false;
        }
    }
    return true;
}

/**
 * Длинный опрос: пусто — ждём, пока что-то изменится (журнал changelog получил новую версию), и смотрим снова;
 * раз в 10 с смотрим и без изменений (итог сборки уходит через 2 минуты после «Завершить», без новой версии).
 */
function erp_inbox(int $wait): array
{
    $until = microtime(true) + $wait;
    $ver = (int)q('SELECT COALESCE(MAX(ver), 0) FROM changelog')->fetchColumn();
    $box = erp_collect();
    $looked = microtime(true);
    while (erp_empty($box) && microtime(true) < $until) {
        usleep(500_000);
        $now = (int)q('SELECT COALESCE(MAX(ver), 0) FROM changelog')->fetchColumn();
        if ($now !== $ver || microtime(true) - $looked >= 10) {
            $ver = $now;
            $box = erp_collect();
            $looked = microtime(true);
        }
    }
    return $box + ['ver' => $ver];
}

/** Часть посылки — объект; JSON учёта не пишет пустые массивы, поэтому отсутствующий список = пустой. */
function erp_part(array $in, string $key): ?array
{
    if (!array_key_exists($key, $in) || $in[$key] === null) {
        return null;
    }
    if (!is_array($in[$key])) {
        throw new HttpError(400, "$key должен быть объектом");
    }
    return $in[$key];
}

function erp_push(array $in): array
{
    $out = [];
    $ack = erp_part($in, 'ack') ?? [];
    foreach ([
        'drafts' => 'c1_drafts_ack',
        'results' => 'c1_ack',
        'cells' => 'c1_cells_ack',
        'dims' => 'c1_dims_ack',
        'product_photos' => 'c1_product_photos_ack',
        'inventories' => 'c1_inventories_ack',
        'order_adds' => 'c1_order_adds_ack',
        'photo_dels' => 'c1_photo_dels_ack',
        'reprices' => 'c1_reprices_ack',
        'charges' => 'c1_charges_ack',
        'customer_edits' => 'c1_customer_edits_ack',
    ] as $k => $fn) {
        if (($part = erp_part($ack, $k)) !== null && function_exists($fn)) {
            if ($k === 'product_photos') {
                // Имя снимка в учёте — «sklad:<GUID товара>:<id>»: по нему фото, удалённое потом на телефоне, уйдёт в photo_dels.
                $part['names'] = [];
                foreach ((array)($part['ids'] ?? []) as $id) {
                    $g = q('SELECT guid FROM product_photos WHERE id = ?', [(int)$id])->fetchColumn();
                    if ($g !== false) {
                        $part['names'][(int)$id] = "sklad:$g:" . (int)$id;
                    }
                }
            }
            $out['ack'][$k] = $fn($part);
        }
    }
    if (($part = erp_part($in, 'pricetypes')) !== null && !empty($part['items'])) {
        $out['pricetypes'] = c1_pricetypes($part);
    }
    if (($part = erp_part($in, 'customers')) !== null) {
        $out['customers'] = c1_customers($part + ['items' => []]);
    }
    if ($rm = erp_guids($in, 'customers_remove')) {
        $out['customers_removed'] = erp_remove('customers', 'customer', $rm);
    }
    $part = erp_part($in, 'orders');
    $rm = erp_guids($in, 'orders_remove');
    if ($part !== null || $rm) {
        $part = ($part ?? []) + ['items' => [], 'full' => false];
        $part['remove'] = array_merge((array)($part['remove'] ?? []), $rm);
        $out['orders'] = c1_orders($part);
    }
    if (($part = erp_part($in, 'products')) !== null) {
        $out['products'] = c1_products($part + ['items' => []]);
    }
    if ($rm = erp_guids($in, 'products_remove')) {
        $out['products_removed'] = erp_remove('products', 'product', $rm);
    }
    // Учёт прислал всё, что изменилось к этой минуте, — остатки свежие (см. inv_busy).
    meta_set('products_at', (string)q('SELECT NOW(6)')->fetchColumn());
    return $out;
}

/** Список GUID из посылки (отсутствует — пусто). */
function erp_guids(array $in, string $key): array
{
    if (!isset($in[$key])) {
        return [];
    }
    if (!is_array($in[$key])) {
        throw new HttpError(400, "$key должен быть списком");
    }
    return array_values(array_unique(array_map(fn($g) => need_guid($g, $key), $in[$key])));
}

/** Снять товары или покупателей, которых больше нет в учёте: как при полной выгрузке без них. */
function erp_remove(string $table, string $entity, array $guids): int
{
    $n = 0;
    tx_begin();
    foreach ($guids as $g) {
        if (q("UPDATE $table SET deleted = 1, hash = '' WHERE guid = ? AND deleted = 0", [$g])->rowCount()) {
            touch_entity($entity, $g);
            $n++;
        }
    }
    tx_commit();
    return $n;
}
