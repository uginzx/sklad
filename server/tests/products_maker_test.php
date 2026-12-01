<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/api_1c.php';
require_once dirname(__DIR__) . '/src/api_app.php';


function test_maker_saved_and_synced(): void
{
    t_reset();
    $g = 'a1b2c3d4-0000-0000-0000-000000000001';
    $mk = fn(string $m) => ['guid' => $g, 'code' => 'C1', 'name' => 'Товар', 'maker' => $m];

    c1_products(['items' => [$mk('Gineyea')]]);
    t_eq(q('SELECT maker FROM products WHERE guid = ?', [$g])->fetchColumn(), 'Gineyea', 'maker сохранён');
    t_eq(sync_products([$g])[$g]['maker'], 'Gineyea', 'maker в sync_products');

    $r = c1_products(['items' => [$mk('SMWIKO')]]);
    t_eq($r['changed'], 1, 'смена maker считается изменением');
    t_eq(q('SELECT maker FROM products WHERE guid = ?', [$g])->fetchColumn(), 'SMWIKO', 'maker обновлён');

    $r = c1_products(['items' => [$mk('SMWIKO')]]);
    t_eq($r['changed'], 0, 'без изменений — не трогаем');
}

test_maker_saved_and_synced();
