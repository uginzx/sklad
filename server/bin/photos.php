<?php
declare(strict_types=1);

// Фото товаров для телефона: главное фото товара на сайте → storage/img/<guid>.webp (480 px).
// Пересоздаётся только если на сайте сменилось фото. Запуск: php bin/photos.php [--force]

require dirname(__DIR__) . '/src/lib.php';
require_once dirname(__DIR__) . '/src/product_photos.php';

$force = in_array('--force', $argv, true);
$shopCfg = config()['shop'];
$c = $shopCfg['db'];
$shop = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$site = [];
foreach ($shop->query('SELECT p.id, LOWER(p.id_1c) AS g, i.id AS img, i.ext FROM shop_product p
                       JOIN shop_product_images i ON i.id = p.image_id WHERE p.id_1c IS NOT NULL AND p.id_1c <> ""') as $r) {
    $site[$r['g']] = $r;
}

// Последний снимок с телефона по каждому товару.
$own = [];
foreach (q('SELECT guid, file FROM product_photos ORDER BY id')->fetchAll() as $r) {
    $own[$r['guid']] = $r['file'];
}

$imgDir = storage('img');
$made = $same = $missing = $failed = 0;
foreach (q('SELECT guid, photo FROM products WHERE deleted = 0')->fetchAll() as $p) {
    $s = $site[$p['guid']] ?? null;
    $src = $s ? sprintf('%s/%02d/%02d/%d/images/%d.%s', $shopCfg['data'], $s['id'] % 100, intdiv((int)$s['id'], 100) % 100, $s['id'], $s['img'], $s['ext']) : null;
    if ($src !== null && !is_file($src)) {
        $src = null;
    }
    $ownFile = $own[$p['guid']] ?? null;
    $ownPath = $ownFile !== null && is_file(storage('product_photos') . "/$ownFile") ? storage('product_photos') . "/$ownFile" : null;
    $choice = photo_choice($src, $src !== null && site_is_placeholder($src), $ownPath);
    if ($choice === 'own') {
        $sig = 'p' . substr(md5_file($ownPath), 0, 15);
        if (!$force && $sig === $p['photo'] && is_file("$imgDir/{$p['guid']}.webp")) {
            $same++;
            continue;
        }
        $new = "$imgDir/{$p['guid']}.webp.new";
        if (!thumb($ownPath, $new)) {
            fwrite(STDERR, "не удалось: $ownPath\n");
            $failed++;
            continue;
        }
        if (!photo_claim($p['guid'], $p['photo'], $sig)) {
            @unlink($new);
            $same++;
            continue;
        }
        rename($new, "$imgDir/{$p['guid']}.webp");
        touch_entity('product', $p['guid']);
        $made++;
        continue;
    }
    if ($choice === 'none') {
        if ($p['photo'] !== null && photo_claim($p['guid'], $p['photo'], null)) {
            touch_entity('product', $p['guid']);
            @unlink("$imgDir/{$p['guid']}.webp");
        }
        $missing++;
        continue;
    }
    $sig = substr(md5($s['img'] . '|' . filesize($src) . '|' . filemtime($src) . '|' . THUMB_SIZE), 0, 16);
    if (!$force && $sig === $p['photo'] && is_file("$imgDir/{$p['guid']}.webp")) {
        $same++;
        continue;
    }
    $new = "$imgDir/{$p['guid']}.webp.new";
    if (!thumb($src, $new)) {
        fwrite(STDERR, "не удалось: $src\n");
        $failed++;
        continue;
    }
    if (!photo_claim($p['guid'], $p['photo'], $sig)) {
        @unlink($new);
        $same++;
        continue;
    }
    rename($new, "$imgDir/{$p['guid']}.webp");
    touch_entity('product', $p['guid']);
    $made++;
}
echo "фото: новых/обновлённых $made, без изменений $same, нет фото $missing, ошибок $failed\n";
