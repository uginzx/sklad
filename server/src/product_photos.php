<?php
declare(strict_types=1);

// Фото товара, снятое на телефон: оригинал → storage/product_photos, миниатюра 480 px → storage/img/<guid>.webp
// (её же берёт bin/photos.php). 1С забирает оригиналы и кладёт их в номенклатуру (c1_product_photos*).

const THUMB_SIZE = 480;

function product_photo_save(array $user, string $guid, string $uuid, string $body): array
{
    $uuid = strtolower($uuid);
    if (!is_guid($uuid)) {
        throw new HttpError(400, 'Нужен заголовок X-Photo-Uuid');
    }
    $photo = q('SELECT photo FROM products WHERE guid = ? AND deleted = 0', [$guid])->fetch();
    if (!$photo) {
        throw new HttpError(404, 'Нет товара');
    }
    $known = q('SELECT id FROM product_photos WHERE uuid = ?', [$uuid])->fetchColumn();
    if ($known) {
        return ['ok' => true, 'id' => (int)$known, 'photo' => (string)$photo['photo']];
    }
    if (strlen($body) < 1000 || strlen($body) > 15_000_000 || !str_starts_with($body, "\xFF\xD8")) {
        throw new HttpError(400, 'Ожидается JPEG до 15 МБ');
    }
    $file = "$guid-$uuid.jpg";
    $path = storage('product_photos') . '/' . $file;
    // Сбой записи на сервере — 5xx: телефон повторит отправку и не удалит снимок. 400 — только битое изображение.
    if (@file_put_contents($path, $body) !== strlen($body)) {
        @unlink($path);
        throw new HttpError(503, 'Не удалось сохранить фото на сервере');
    }
    $sig = product_photo_thumb($path, $guid, $err);
    if ($sig === '') {
        @unlink($path);
        if ($err === 'decode') {
            throw new HttpError(400, 'Не удалось прочитать изображение');
        }
        throw new HttpError(503, 'Не удалось сохранить миниатюру на сервере');
    }
    q('INSERT IGNORE INTO product_photos (guid, uuid, file, user_id) VALUES (?, ?, ?, ?)', [$guid, $uuid, $file, $user['id']]);
    $id = (int)q('SELECT id FROM product_photos WHERE uuid = ?', [$uuid])->fetchColumn();
    q('UPDATE products SET photo = ? WHERE guid = ?', [$sig, $guid]);
    touch_entity('product', $guid);
    return ['ok' => true, 'id' => $id, 'photo' => $sig];
}

// Делает миниатюру товара из JPEG; возвращает отпечаток для products.photo или '' при ошибке ($err как у thumb).
function product_photo_thumb(string $jpegPath, string $guid, ?string &$err = null): string
{
    if (!thumb($jpegPath, storage('img') . "/$guid.webp", $err)) {
        return '';
    }
    return 'p' . substr(md5_file($jpegPath), 0, 15);
}

// $err при неудаче: 'read' — не прочитать исходник, 'decode' — не изображение, 'write' — не записать webp.
function thumb(string $src, string $dst, ?string &$err = null): bool
{
    $err = null;
    $data = @file_get_contents($src);
    if ($data === false) {
        $err = 'read';
        return false;
    }
    $im = @imagecreatefromstring($data);
    if (!$im) {
        $err = 'decode';
        return false;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $k = min(1, THUMB_SIZE / max($w, $h));
    $nw = max(1, (int)round($w * $k));
    $nh = max(1, (int)round($h * $k));
    // Белый фон: у части фото прозрачность, на тёмной теме телефона товар иначе теряется.
    $out = imagecreatetruecolor($nw, $nh);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $tmp = $dst . '.tmp';
    if (!@imagewebp($out, $tmp, 72) || !@rename($tmp, $dst)) {
        @unlink($tmp);
        $err = 'write';
        return false;
    }
    return true;
}

// Заглушка сайта «нет фото» (картинка, которую магазин ставит товару без фото): config['shop']['placeholder'] =
// ['size' => байт, 'w' => ширина, 'h' => высота]. Не задана — заглушек нет.
function site_is_placeholder(string $path): bool
{
    $ph = config()['shop']['placeholder'] ?? null;
    if (!$ph || !is_file($path) || filesize($path) !== (int)$ph['size']) {
        return false;
    }
    $i = @getimagesize($path);
    return $i !== false && $i[0] === (int)$ph['w'] && $i[1] === (int)$ph['h'];
}

// Что показывать на телефоне: фото с сайта (если не заглушка), иначе снимок с телефона, иначе ничего.
function photo_choice(?string $sitePath, bool $sitePlaceholder, ?string $ownPath): string
{
    if ($sitePath !== null && !$sitePlaceholder) {
        return 'site';
    }
    return $ownPath !== null ? 'own' : 'none';
}

// bin/photos.php читает products.photo в начале прогона; телефон мог прислать фото за это время.
// Поэтому photo меняем только если оно всё ещё равно прочитанному, иначе товар не трогаем.
function photo_claim(string $guid, ?string $old, ?string $new): bool
{
    if ($new === $old) {
        return (bool)q('SELECT 1 FROM products WHERE guid = ? AND photo <=> ?', [$guid, $old])->fetchColumn();
    }
    return q('UPDATE products SET photo = ? WHERE guid = ? AND photo <=> ?', [$new, $guid, $old])->rowCount() > 0;
}

function c1_product_photos(): array
{
    $rows = q('SELECT p.id, p.guid, g.sku, g.name FROM product_photos p JOIN products g ON g.guid = p.guid
               WHERE p.sent_1c = 0 AND p.deleted_at IS NULL ORDER BY p.id LIMIT 50')->fetchAll();
    $items = [];
    foreach ($rows as $r) {
        $items[] = ['id' => (int)$r['id'], 'guid' => $r['guid'], 'sku' => $r['sku'], 'name' => $r['name']];
    }
    if ($items) {
        $ids = array_column($items, 'id');
        q('UPDATE product_photos SET offered_at = NOW() WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
    }
    return ['items' => $items];
}

function c1_product_photo(int $id): never
{
    $file = q('SELECT file FROM product_photos WHERE id = ?', [$id])->fetchColumn();
    $path = $file ? storage('product_photos') . '/' . $file : '';
    if (!$file || !is_file($path)) {
        throw new HttpError(404, 'Нет фото');
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

function c1_product_photos_ack(array $in): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])), fn($i) => $i > 0)));
    if (!$ids) {
        return ['acked' => 0];
    }
    $st = q('UPDATE product_photos SET sent_1c = 1 WHERE sent_1c = 0 AND offered_at IS NOT NULL AND id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
    // С 1.10.0 1С сообщает имя файла в номенклатуре — по нему потом удаляется файл, если фото удалят с телефона.
    foreach ((array)($in['names'] ?? []) as $id => $name) {
        q('UPDATE product_photos SET c1_name = ? WHERE id = ?', [str_cut((string)$name, 200), (int)$id]);
        // Фото успели удалить с телефона, пока 1С его записывала, — файл в 1С тоже убрать.
        $p = q('SELECT id, guid, deleted_at FROM product_photos WHERE id = ?', [(int)$id])->fetch();
        if ($p && $p['deleted_at'] !== null && (string)$name !== '') {
            photo_del_queue('product', (int)$p['id'], $p['guid'], (string)$name, null);
        }
    }
    return ['acked' => $st->rowCount()];
}

// ---------- фото товара на телефоне: список, файл, удаление ----------

/** Снимки товара с телефонов (не удалённые), новые сверху. */
function product_photos_list(string $guid): array
{
    $out = [];
    foreach (q('SELECT p.id, p.created_at, p.sent_1c, p.c1_name, COALESCE(u.name, "") AS user FROM product_photos p
                LEFT JOIN users u ON u.id = p.user_id WHERE p.guid = ? AND p.deleted_at IS NULL ORDER BY p.id DESC', [$guid]) as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'at' => date('c', strtotime($r['created_at'])), 'user' => $r['user'],
            'in_1c' => (bool)$r['sent_1c'], 'name' => $r['c1_name'],
        ];
    }
    return ['items' => $out];
}

function product_photo_file(string $guid, int $id): never
{
    $file = q('SELECT file FROM product_photos WHERE id = ? AND guid = ? AND deleted_at IS NULL', [$id, $guid])->fetchColumn();
    $path = $file ? storage('product_photos') . '/' . $file : '';
    if (!$file || !is_file($path)) {
        throw new HttpError(404, 'Нет фото');
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;
}

/**
 * Удалить снимок товара. Ещё не в 1С — 1С его уже не получит. Уже в 1С — файл номенклатуры помечается на удаление
 * (очередь photo_dels), если 1С сообщила его имя (с 1.10.0); у снимков, переданных раньше, имени нет — в 1С вручную.
 * Миниатюра товара пересобирается из оставшихся снимков; не осталось — снимается (вернётся фото с сайта, если есть).
 */
function product_photo_delete(array $user, string $guid, int $id): array
{
    $p = q('SELECT * FROM product_photos WHERE id = ? AND guid = ?', [$id, $guid])->fetch();
    if (!$p || $p['deleted_at'] !== null) {
        return ['ok' => true, 'in_1c' => 'none'];
    }
    tx_begin();
    q('UPDATE product_photos SET deleted_at = NOW() WHERE id = ?', [$id]);
    $in1c = 'none';
    if ((int)$p['sent_1c'] === 1) {
        $in1c = $p['c1_name'] !== '' ? 'queued' : 'manual';
        if ($p['c1_name'] !== '') {
            photo_del_queue('product', $id, $guid, $p['c1_name'], (int)$user['id']);
        }
    }
    $left = q('SELECT file FROM product_photos WHERE guid = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1', [$guid])->fetchColumn();
    $sig = '';
    if ($left && is_file(storage('product_photos') . "/$left")) {
        $sig = product_photo_thumb(storage('product_photos') . "/$left", $guid);
    } else {
        @unlink(storage('img') . "/$guid.webp");
    }
    q('UPDATE products SET photo = ? WHERE guid = ?', [$sig === '' ? null : $sig, $guid]);
    touch_entity('product', $guid);
    tx_commit();
    @unlink(storage('product_photos') . '/' . $p['file']);
    return ['ok' => true, 'in_1c' => $in1c, 'name' => $p['c1_name']];
}

// ---------- удаление файлов в 1С ----------

function photo_del_queue(string $kind, int $photoId, string $owner, string $name, ?int $userId): void
{
    q('INSERT IGNORE INTO photo_dels (kind, photo_id, owner, name, user_id) VALUES (?, ?, ?, ?, ?)', [$kind, $photoId, $owner, $name, $userId]);
}

/** GET /api/1c/photo_dels — какие файлы пометить на удаление: [{id, kind: order|product, owner, name}]. */
function c1_photo_dels(): array
{
    $out = [];
    foreach (q('SELECT id, kind, owner, name FROM photo_dels WHERE status = "pending" ORDER BY id LIMIT 100') as $r) {
        $out[] = ['id' => (int)$r['id'], 'kind' => $r['kind'], 'owner' => $r['owner'], 'name' => $r['name']];
    }
    return ['items' => $out];
}

/** POST /api/1c/photo_dels_ack {items: [{id, ok, error}]}. Файла в 1С уже нет — тоже ok. */
function c1_photo_dels_ack(array $in): array
{
    $n = 0;
    foreach ((array)($in['items'] ?? []) as $it) {
        $ok = !empty($it['ok']);
        $n += q('UPDATE photo_dels SET status = ?, error = ?, done_at = NOW() WHERE id = ? AND status = "pending"',
            [$ok ? 'done' : 'error', $ok ? '' : str_cut((string)($it['error'] ?? 'ошибка'), 500), (int)($it['id'] ?? 0)])->rowCount();
    }
    return ['acked' => $n];
}
