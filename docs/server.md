# Сервер

PHP 8.5 без фреймворка и MariaDB 11. Для печати этикеток служб нужен ещё Ghostscript (`gs`). Один сервер обслуживает один склад и одну учётную систему. Чтобы рядом работал второй экземпляр (например, «Склад lsF»), заведите ему отдельную папку, отдельную базу и свой `config.php` с `'instance' => 'lsf'`.

## Установка

```bash
# код — в папку сайта, корень сайта — server/public
sudo mkdir -p /var/www/sklad && sudo cp -r server /var/www/sklad/app
cd /var/www/sklad/app
cp config.example.php config.php        # заполнить: url, db, sync_key, storage, print_key…
php bin/migrate.php                      # создать или обновить таблицы (повторять после каждого обновления кода)
php bin/user.php add "Владелец" 12345678 && php bin/user.php owner "Владелец"
```

- **Ключ обмена.** `sync_key` — общий секрет с учётной системой, его можно создать командой `openssl rand -hex 32`. Тот же ключ задаётся в настройках расширения 1С (`Ключ`) или в форме lsFusion «Обмен со складом».
- **Папка хранения.** `storage` — папка для фото товаров (`img/`), фото коробок (`photos/`), этикеток (`labels/`), файлов доски (`board/`) и APK (`app/`). Пользователь сайта должен иметь право в неё писать.
- **Кладовщики.** Их проще заводить на доске заданий, во вкладке «Сотрудники». Из консоли:

  ```bash
  php bin/user.php add "Имя" 123456
  ```

  `bin/user.php` также меняет PIN, назначает роль владельца или склада, отключает и показывает список сотрудников. PIN — 6–8 цифр.

## nginx

```nginx
server {
    server_name sklad.example.com;
    root /var/www/sklad/app/public;
    client_max_body_size 50m;            # фото и файлы доски

    location /img/ { alias /var/www/sklad/storage/img/; expires 7d; }
    location / { try_files $uri /index.php$is_args$args; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_read_timeout 60s;        # длинный опрос lsFusion держит запрос до 25 с
    }
}
```

Нужен HTTPS: приложение не ходит на сервер по HTTP.

## Фото товаров с сайта (необязательно)

Если товары продаются в магазине на Shop-Script, синхронизированном с учётом, главное фото товара показывается на телефоне. Связь идёт по полю `shop_product.id_1c`: это ключ товара учёта, его заполняет обмен магазина с 1С.

- **Доступ к базе магазина.** Заведите пользователю MariaDB право только на чтение таблиц `shop_product` и `shop_product_images` и пропишите его в `config.php` → `shop`.
- **Запуск.** Раз в час из cron:

  ```bash
  php bin/photos.php
  ```

  Он делает превью 480 px в `storage/img/<guid>.webp` и обрабатывает только сменившиеся фото.
- **Заглушка «нет фото».** Если магазин ставит её товарам без фото, задайте её в `shop.placeholder`, тогда она не будет считаться фото.

## Уведомления в Телеграм (необязательно)

`config.php` → `telegram`: токен бота и id чата владельца. Бот пишет, когда склад выполнил задание с доски. Если `api.telegram.org` недоступен с сервера, задайте прокси или свой шлюз.

## Обновление

Скопируйте новый код поверх старого, не трогая `config.php`, и запустите `php bin/migrate.php`. Схема обновляется командами `CREATE TABLE IF NOT EXISTS` и `ALTER TABLE … ADD COLUMN IF NOT EXISTS`, поэтому повторный запуск безопасен.

Старое приложение и старое расширение 1С работают с новым сервером, просто без новых функций. Обычный порядок обновления: сервер → расширение или модули учёта → приложение.

## Тесты

Тесты работают только с базой `sklad_test`. Скопируйте `tests/config.example.php` в `tests/config.php` и пропишите в нём доступ к ней. Запуск:

```bash
bash tests/run.sh
```

Тесты сами создают схему и очищают таблицы перед каждым набором.
