<?php
// Конфиг для тестов (tests/bootstrap.php копирует его в config.php, если того нет). База sklad_test — только тестовая!
return [
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'sklad_test', 'user' => 'sklad', 'pass' => 'test'],
    // Ключ обмена с 1С (тот же записывается в константу расширения в 1С). Сгенерировать: openssl rand -hex 32
    'sync_key' => '',
    // Каталог для фото товаров (img/), фото коробок (photos/). img/ отдаёт nginx как /img/.
    'storage' => '/tmp/sklad_test_storage',
    // Печать этикеток: размер в мм (как в настройках драйвера принтера) и ключ агента на компьютере с принтером.
    'label' => ['w' => 58, 'h' => 40],
    'print_key' => '',
    // Уведомления владельцу в Телеграм, когда склад выполнил задание. token — бота (тот же, что у Сервиса),
    // chat — id чата владельца с ботом. Пусто — не отправлять.
    // Если api.telegram.org недоступен: proxy — например 'socks5h://user:pass@host:1080',
    // или api — свой шлюз вместо https://api.telegram.org.
    'telegram' => ['token' => '', 'chat' => '', 'proxy' => '', 'api' => ''],
    // Сайт: отгрузка через его плагины доставки (API сайта /sklad/api/, см. docs/site-api.md).
    'site' => ['url' => 'https://shop.example.com', 'key' => '', 'order_regex' => '/^СА-0*100(\d+)$/u'],
    // База магазина для фото товаров: оригиналы лежат в wa-data/protected/shop/products.
    'shop' => [
        'db' => ['host' => '127.0.0.1', 'name' => 'shop', 'user' => 'sklad_ro', 'pass' => ''],
        'data' => '/var/www/shop/wa-data/protected/shop/products',
    ],
];
