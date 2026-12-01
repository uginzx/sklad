<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/labels.php';
require_once dirname(__DIR__) . '/src/api_print.php';
require_once dirname(__DIR__) . '/src/api_ship.php';
require_once dirname(__DIR__) . '/src/api_1c.php';

// Несколько коробок в отправлении: разбор мест, этикетки всех страниц PDF, задания печати на каждую коробку.

function sp_err(callable $f): string
{
    try {
        $f();
    } catch (HttpError $e) {
        return $e->getMessage();
    }
    return '';
}

/** PDF из N страниц (картинки с номером страницы). */
function sp_pdf(int $pages): string
{
    $file = tempnam(sys_get_temp_dir(), 'sp') . '.pdf';
    $ps = '';
    for ($i = 1; $i <= $pages; $i++) {
        $ps .= "%%Page: $i $i\n/Helvetica findfont 40 scalefont setfont 20 100 moveto (Place $i) show 10 10 moveto 200 10 lineto stroke showpage\n";
    }
    $src = $file . '.ps';
    file_put_contents($src, "%!PS-Adobe-3.0\n<< /PageSize [283 425] >> setpagedevice\n" . $ps);
    exec('gs -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=pdfwrite -sOutputFile=' . escapeshellarg($file) . ' ' . escapeshellarg($src));
    $pdf = (string)file_get_contents($file);
    @unlink($file);
    @unlink($src);
    return $pdf;
}

function test_places_parse(): void
{
    $one = ship_places(['weight' => 2, 'length' => 30, 'width' => 20, 'height' => 10]);
    t_eq(count($one), 1, 'одна коробка — старыми полями');
    $two = ship_places(['places' => [
        ['weight' => '3.5', 'length' => 40, 'width' => 30, 'height' => 20],
        ['weight' => 1, 'length' => 20, 'width' => 20, 'height' => 10],
    ]]);
    t_eq([count($two), $two[0]['weight'], $two[1]['length']], [2, 3.5, 20.0], 'две коробки');
    t_eq(sp_err(fn() => ship_places(['places' => [['weight' => 1, 'length' => 10, 'width' => 10, 'height' => 10], ['weight' => 0, 'length' => 1, 'width' => 1, 'height' => 1]]])),
        'Коробка 2: вес 0–100 кг, стороны 1–300 см', 'ошибка называет коробку');
    t_eq(sp_err(fn() => ship_places(['places' => array_fill(0, 11, ['weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1])])),
        'Не больше 10 коробок в одном отправлении', 'не больше 10');
}

function test_labels_per_place(): void
{
    t_reset();
    q('INSERT INTO users (name, pin_hash) VALUES ("Кладовщик", "")');
    $u = ['id' => (int)db()->lastInsertId(), 'name' => 'Кладовщик'];
    q('INSERT INTO shipments (order_guid, site_order_id, service, tracking, weight, length, width, height, places, plugin) VALUES (?, 45, "СДЭК", "T1", 4.5, 40, 30, 20, ?, "e2bcdek")',
        ['b1b2c3d4-0000-0000-0000-0000000000e1', json_encode([['weight' => 3.5], ['weight' => 1]])]);
    $id = (int)db()->lastInsertId();
    $dir = storage('labels');
    $n = ship_pdf_pages(sp_pdf(2), "$dir/$id", 0, "$dir/$id", 0);
    q('UPDATE shipments SET label = ? WHERE id = ?', [$n, $id]);
    t_eq($n, 2, 'обе страницы PDF — две этикетки');
    $s = q('SELECT * FROM shipments WHERE id = ?', [$id])->fetch();
    t_eq(ship_label_files($s), ["$id-1", "$id-2"], 'этикетки по коробкам');
    ship_enqueue_label($u, $id, 75, 120, 1);
    t_eq(q('SELECT ref FROM print_jobs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), ["$id-1", "$id-2"], 'задание печати на каждую коробку');
    $png = render_label('file', "$id-2", 75, 120);
    t_eq(substr($png, 1, 3), 'PNG', 'этикетка второй коробки рисуется');
    t_eq(sp_err(fn() => render_label('file', '../x', 75, 120)), 'Нет этикетки службы', 'чужой путь не открывается');
    // старое отправление: одна этикетка <id>.png
    q('INSERT INTO shipments (order_guid, site_order_id, service, tracking, weight, length, width, height, label) VALUES ("b1b2c3d4-0000-0000-0000-0000000000e2", 46, "Я", "T2", 1, 1, 1, 1, 1)');
    $old = (int)db()->lastInsertId();
    copy("$dir/$id-1.png", "$dir/$old.png");
    t_eq(ship_label_files(q('SELECT * FROM shipments WHERE id = ?', [$old])->fetch()), [(string)$old], 'старое отправление печатается как раньше');
    foreach (glob("$dir/{$id}*") ?: [] as $f) {
        @unlink($f);
    }
    @unlink("$dir/$old.png");
}

function test_reprice_queue(): void
{
    t_reset();
    q('INSERT INTO order_reprices (order_guid, old_amount, amount) VALUES ("b1b2c3d4-0000-0000-0000-0000000000e1", 695, 1240)');
    $items = c1_reprices()['items'];
    t_eq([count($items), $items[0]['amount'], $items[0]['old']], [1, 1240.0, 695.0], '1С получает новую доставку');
    c1_reprices_ack(['items' => [['id' => $items[0]['id'], 'ok' => true]]]);
    t_eq(c1_reprices()['items'], [], 'после ответа 1С очередь пуста');
}

test_places_parse();
test_labels_per_place();
test_reprice_queue();
echo 'OK ', $GLOBALS['t_count'], "\n";
