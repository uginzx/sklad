<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/src/api_1c.php';
require_once dirname(__DIR__) . '/src/api_app.php';
require_once dirname(__DIR__) . '/src/api_orders.php';

// Покупатели: новый (физлицо, организация, ИП), дубли по ИНН, выгрузка учёта с новыми полями, правка с телефона, DaData.
// В DaData тесты не ходят: запрос подменяется через $GLOBALS['dadata_http'].

const CU_P = 'a1b2c3d4-0000-0000-0000-0000000000c1';
const CU_T = 'a1b2c3d4-0000-0000-0000-0000000000c2';
const CU_A = 'a1b2c3d4-0000-0000-0000-0000000000c3';
const CU_B = 'a1b2c3d4-0000-0000-0000-0000000000c4';
const INN_ORG = '7707083893';    // контрольные цифры верные
const INN_IP = '500100732259';

function cu_uuid(): string
{
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
}

function cu_setup(): array
{
    t_reset();
    q('INSERT INTO users (name, pin_hash) VALUES ("Кладовщик", "")');
    c1_products(['items' => [['guid' => CU_P, 'code' => 'C1', 'sku' => 'S1', 'name' => 'Товар']]]);
    c1_pricetypes(['items' => [['guid' => CU_T, 'name' => 'Опт']]]);
    c1_customers(['items' => [
        ['guid' => CU_A, 'name' => 'Иванов', 'phone' => '+7 912 000-00-01', 'inn' => '', 'kind' => 'person',
            'email' => 'i@example.com', 'address' => 'Москва, Тверская 1', 'price_type' => strtoupper(CU_T), 'last' => '2026-12-01T10:00:00'],
        ['guid' => CU_B, 'name' => 'ООО Ромашка', 'phone' => '', 'inn' => INN_ORG, 'kpp' => '773601001', 'kind' => 'company'],
    ], 'full' => true]);
    return ['id' => (int)q('SELECT id FROM users')->fetchColumn(), 'name' => 'Кладовщик'];
}

function cu_ev(array $u, string $type, array $ev): array
{
    $ev += ['uuid' => cu_uuid(), 'type' => $type];
    return app_events($u, ['events' => [$ev]]);
}

function cu_order(array $u, array $new): array
{
    return cu_ev($u, 'order_new', ['customer' => cu_uuid(), 'customer_new' => $new, 'price_type' => CU_T,
        'comment' => '', 'lines' => [['guid' => CU_P, 'qty' => 1, 'price' => 100]]]);
}

function test_inn(): void
{
    t_eq(inn_valid(INN_ORG), true, 'ИНН организации');
    t_eq(inn_valid(INN_IP), true, 'ИНН ИП');
    t_eq(inn_valid('7707083894'), false, 'неверная контрольная цифра');
    t_eq(inn_valid('77070838'), false, 'короткий');
    t_eq(phone_key('8 (912) 000-00-01'), phone_key('+79120000001'), 'телефон 8… и +7… — один');
}

function test_export_fields(): void
{
    cu_setup();
    $c = sync_customers([CU_A])[CU_A];
    t_eq([$c['kind'], $c['email'], $c['address'], $c['price_type'], $c['last']],
        ['person', 'i@example.com', 'Москва, Тверская 1', CU_T, '2026-12-01'], 'новые поля доходят до телефона');
    t_eq(sync_customers([CU_B])[CU_B]['kpp'], '773601001', 'КПП');
    $v = (int)q('SELECT MAX(ver) FROM changelog')->fetchColumn();
    c1_customers(['items' => [['guid' => CU_B, 'name' => 'ООО Ромашка', 'phone' => '', 'inn' => INN_ORG, 'kpp' => '773601001', 'kind' => 'company']]]);
    t_eq((int)q('SELECT MAX(ver) FROM changelog')->fetchColumn(), $v, 'без изменений — телефонам не шлём');
}

function test_new_company(): void
{
    $u = cu_setup();
    $r = cu_order($u, ['kind' => 'company', 'name' => 'ООО Лютик', 'inn' => '7736050003', 'kpp' => '773601001', 'phone' => '8 900 1',
        'email' => 'buh@example.com', 'address' => 'Склад: Химки', 'legal_address' => 'Москва', 'ogrn' => '1027700070518']);
    t_eq($r['rejected'], [], 'организация с верным ИНН принята');
    $d = c1_drafts()['items'][0]['customer_new'];
    t_eq([$d['kind'], $d['inn'], $d['kpp'], $d['full_name'], $d['email'], $d['address']],
        ['company', '7736050003', '773601001', 'ООО Лютик', 'buh@example.com', 'Склад: Химки'], 'учёт получает все поля');

    $r = cu_order($u, ['kind' => 'company', 'name' => 'Ромашка-2', 'inn' => INN_ORG, 'kpp' => '773601001']);
    t_eq(str_contains($r['rejected'][0]['error'] ?? '', 'ООО Ромашка'), true, 'ИНН уже есть — отказ с именем');
    $r = cu_order($u, ['kind' => 'company', 'name' => 'Ромашка филиал', 'inn' => INN_ORG, 'kpp' => '503401001']);
    t_eq($r['rejected'], [], 'тот же ИНН, другой КПП — филиал, можно');

    t_eq(str_contains(cu_order($u, ['kind' => 'company', 'name' => 'Без ИНН'])['rejected'][0]['error'] ?? '', 'ИНН'), true, 'организация без ИНН');
    t_eq(str_contains(cu_order($u, ['kind' => 'company', 'name' => 'Плохой', 'inn' => '7707083894'])['rejected'][0]['error'] ?? '', 'неверный ИНН'), true, 'контрольная цифра');
    t_eq(str_contains(cu_order($u, ['kind' => 'ip', 'name' => 'ИП 10 цифр', 'inn' => '7736050003'])['rejected'][0]['error'] ?? '', 'неверный ИНН'), true, 'у ИП ИНН из 12 цифр');
    t_eq(str_contains(cu_order($u, ['kind' => 'person', 'name' => 'Петров', 'email' => 'не почта'])['rejected'][0]['error'] ?? '', 'почта'), true, 'почта проверяется');
}

function test_new_person_and_ip(): void
{
    $u = cu_setup();
    t_eq(cu_order($u, ['name' => 'Петров', 'phone' => '+7 912 000-00-01'])['rejected'], [], 'физлицо, даже с телефоном как у Иванова (телефон бывает общий)');
    t_eq(cu_order($u, ['kind' => 'ip', 'name' => 'ИП Сидоров', 'inn' => INN_IP, 'kpp' => '123456789'])['rejected'], [], 'ИП');
    $by = array_column(array_column(c1_drafts()['items'], 'customer_new'), null, 'name');
    t_eq([$by['Петров']['kind'], $by['Петров']['inn']], ['person', ''], 'вид по умолчанию — физлицо');
    t_eq($by['ИП Сидоров']['kpp'], '', 'у ИП КПП нет');
}

function test_edit(): void
{
    $u = cu_setup();
    $r = cu_ev($u, 'customer_edit', ['customer' => CU_A, 'name' => 'Иванов', 'phone' => '+7 912 000-00-02', 'email' => 'i@example.com', 'address' => 'Химки']);
    t_eq($r['rejected'], [], 'правка принята');
    $c = sync_customers([CU_A])[CU_A];
    t_eq([$c['phone'], $c['address']], ['+7 912 000-00-02', 'Химки'], 'на телефонах — сразу');
    $e = c1_customer_edits()['items'];
    t_eq(count($e), 1, 'одна правка для учёта');
    t_eq(array_diff_key($e[0], ['id' => 1]), ['customer' => CU_A, 'author' => 'Кладовщик', 'fields' => 'phone,address', 'phone' => '+7 912 000-00-02', 'address' => 'Химки'],
        'учёту — только изменённые поля');
    t_eq(q('SELECT hash FROM customers WHERE guid = ?', [CU_A])->fetchColumn(), '', 'следующая выгрузка учёта перепишет строку');

    cu_ev($u, 'customer_edit', ['customer' => CU_A, 'phone' => '+7 912 000-00-02']);
    t_eq(count(c1_customer_edits()['items']), 1, 'без изменений — правки нет');
    t_eq(str_contains(cu_ev($u, 'customer_edit', ['customer' => CU_A, 'email' => 'плохо'])['rejected'][0]['error'] ?? '', 'почта'), true, 'плохая почта');
    t_eq(cu_ev($u, 'customer_edit', ['customer' => cu_uuid(), 'name' => 'Кто-то'])['rejected'] !== [], true, 'неизвестный покупатель');

    t_eq(c1_customer_edits_ack(['items' => [['id' => $e[0]['id'], 'ok' => true]]])['acked'], 1, 'подтверждение');
    t_eq(c1_customer_edits()['items'], [], 'больше не ждёт');
}

function test_dadata(): void
{
    $calls = [];
    $GLOBALS['dadata_http'] = function (string $path, array $body) use (&$calls) {
        $calls[] = [$path, $body['query']];
        return ['suggestions' => [[
            'value' => 'ПАО СБЕРБАНК',
            'data' => ['type' => 'LEGAL', 'inn' => INN_ORG, 'kpp' => '773601001', 'ogrn' => '1027700132195',
                'name' => ['short_with_opf' => 'ПАО Сбербанк', 'full_with_opf' => 'ПАО «Сбербанк России»'],
                'address' => ['value' => 'г Москва, ул Вавилова, д 19', 'unrestricted_value' => '117312, г Москва, ул Вавилова, д 19'],
                'state' => ['status' => 'ACTIVE'], 'management' => ['name' => 'Греф Герман Оскарович']],
        ]]];
    };
    $r = dadata_party(INN_ORG)['items'][0];
    t_eq([$r['kind'], $r['name'], $r['kpp'], $r['address'], $r['status']],
        ['company', 'ПАО Сбербанк', '773601001', '117312, г Москва, ул Вавилова, д 19', 'ACTIVE'], 'организация по ИНН');
    dadata_party('сбер');
    t_eq($calls, [['findById/party', INN_ORG], ['suggest/party', 'сбер']], 'ИНН — точный поиск, название — подсказки');
    t_eq(dadata_party('сб')['items'], [], 'короткий запрос не отправляем');

    $GLOBALS['dadata_http'] = fn() => ['suggestions' => [['value' => 'г Москва, ул Тверская', 'unrestricted_value' => '125009, г Москва, ул Тверская']]];
    t_eq(dadata_address('москва тверская')['items'], [['value' => '125009, г Москва, ул Тверская']], 'адрес');

    unset($GLOBALS['dadata_http']);
    try {
        dadata_party(INN_ORG);
        t_eq('ушёл запрос', 'отказ', 'без ключа в DaData не ходим');
    } catch (HttpError $e) {
        t_eq($e->status . ' ' . str_contains($e->getMessage(), 'не настроены'), '503 1', 'без ключа — понятная ошибка');
    }
}

test_inn();
test_export_fields();
test_new_company();
test_new_person_and_ip();
test_edit();
test_dadata();
