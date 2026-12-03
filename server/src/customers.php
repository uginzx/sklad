<?php
declare(strict_types=1);

/*
 * Покупатели: новый покупатель в заказе (физлицо, организация, ИП), правка покупателя с телефона,
 * подсказки DaData (организация по ИНН или названию, адрес).
 *
 * Телефон:
 *   событие customer_edit {customer, name?, phone?, email?, address?} — правка карточки в учёте;
 *   GET /api/dadata/party?q=ИНН или название   → {items:[{kind,name,full_name,inn,kpp,ogrn,address,status,manager}]}
 *   GET /api/dadata/address?q=строка           → {items:[{value}]}
 * Учёт (1С: /api/1c/…, lsFusion: inbox/push):
 *   GET  customer_edits                        → {items:[{id, customer, author, fields, name?, phone?, email?, address?}]}
 *        fields — изменённые поля через запятую (пустое значение поля = очистить)
 *   POST customer_edits_ack {items:[{id, ok, error}]}
 *
 * Ключ DaData — в config.php ('dadata' => ['key' => …]); в git его нет.
 */

const CUSTOMER_KINDS = ['person', 'company', 'ip'];
const CUSTOMER_EDIT_FIELDS = ['name' => 200, 'phone' => 50, 'email' => 100, 'address' => 500];

/** Только цифры. */
function digits(string $s): string
{
    return preg_replace('/\D+/', '', $s);
}

/** Телефон для сравнения: последние 10 цифр (8 912… и +7 912… — один номер). Короче 10 — как есть. */
function phone_key(string $phone): string
{
    $d = digits($phone);
    return strlen($d) >= 10 ? substr($d, -10) : $d;
}

/** Контрольные цифры ИНН (10 — организация, 12 — ИП и физлицо). */
function inn_valid(string $inn): bool
{
    $sum = fn(array $k) => array_sum(array_map(fn($c, $i) => $c * (int)$inn[$i], $k, array_keys($k))) % 11 % 10;
    if (preg_match('/^\d{10}$/', $inn)) {
        return $sum([2, 4, 10, 3, 5, 9, 4, 6, 8]) === (int)$inn[9];
    }
    if (preg_match('/^\d{12}$/', $inn)) {
        return $sum([7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) === (int)$inn[10]
            && $sum([3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) === (int)$inn[11];
    }
    return false;
}

function email_check(string $email): string
{
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new HttpError(400, "неверная почта: $email");
    }
    return $email;
}

/** Покупатель с таким ИНН (и КПП, если оба указаны) уже есть в учёте: строка или null. */
function customer_by_inn(string $inn, string $kpp = ''): ?array
{
    if ($inn === '') {
        return null;
    }
    foreach (q('SELECT guid, name, kpp FROM customers WHERE deleted = 0 AND inn = ?', [$inn])->fetchAll() as $c) {
        if ($kpp === '' || $c['kpp'] === '' || $c['kpp'] === $kpp) {
            return $c;
        }
    }
    return null;
}

/**
 * Новый покупатель из заказа: {kind, name, full_name, phone, email, address, inn, kpp, ogrn, legal_address}.
 * Организация — ИНН 10 цифр, ИП — 12, у физлица ИНН необязателен. ИНН, который уже есть в учёте, — отказ:
 * выберите покупателя из списка.
 */
function customer_new_in(array $c): array
{
    $kind = (string)($c['kind'] ?? 'person');
    if (!in_array($kind, CUSTOMER_KINDS, true)) {
        throw new HttpError(400, 'неизвестный вид покупателя');
    }
    $new = [
        'kind' => $kind,
        'name' => trim(str_cut($c['name'] ?? '', 200)),
        'full_name' => trim(str_cut($c['full_name'] ?? '', 500)),
        'phone' => trim(str_cut($c['phone'] ?? '', 50)),
        'email' => email_check(trim(str_cut($c['email'] ?? '', 100))),
        'address' => trim(str_cut($c['address'] ?? '', 500)),
        'inn' => digits((string)($c['inn'] ?? '')),
        'kpp' => digits((string)($c['kpp'] ?? '')),
        'ogrn' => digits((string)($c['ogrn'] ?? '')),
        'legal_address' => trim(str_cut($c['legal_address'] ?? '', 500)),
    ];
    if (mb_strlen($new['name']) < 2) {
        throw new HttpError(400, 'не указано имя нового покупателя');
    }
    $need = ['company' => 10, 'ip' => 12, 'person' => 12][$kind];
    if ($kind !== 'person' && $new['inn'] === '') {
        throw new HttpError(400, 'не указан ИНН');
    }
    if ($new['inn'] !== '' && (strlen($new['inn']) !== $need || !inn_valid($new['inn']))) {
        throw new HttpError(400, "неверный ИНН {$new['inn']}");
    }
    if ($kind !== 'company') {
        $new['kpp'] = '';
    } elseif ($new['kpp'] !== '' && strlen($new['kpp']) !== 9) {
        throw new HttpError(400, 'КПП — 9 цифр');
    }
    if ($new['full_name'] === '') {
        $new['full_name'] = $new['name'];
    }
    if ($dup = customer_by_inn($new['inn'], $new['kpp'])) {
        throw new HttpError(409, "покупатель с ИНН {$new['inn']} уже есть: «{$dup['name']}» — выберите его из списка");
    }
    return $new;
}

/** Поля покупателя из выгрузки учёта (к guid, name, phone, inn). */
function customer_extra_in(array $it): array
{
    $kind = (string)($it['kind'] ?? '');
    $type = strtolower((string)($it['price_type'] ?? ''));
    $last = (string)($it['last'] ?? '');
    return [
        in_array($kind, CUSTOMER_KINDS, true) ? $kind : '',
        str_cut($it['kpp'] ?? '', 20),
        str_cut($it['email'] ?? '', 100),
        str_cut($it['address'] ?? '', 500),
        is_guid($type) ? $type : '',
        preg_match('/^\d{4}-\d\d-\d\d/', $last) ? substr($last, 0, 10) : null,
    ];
}

/** Правка покупателя с телефона: меняются только присланные поля, отличающиеся от нынешних. */
function ev_customer_edit(array $user, array $ev): void
{
    $guid = need_guid($ev['customer'] ?? '', 'покупатель');
    $c = q('SELECT * FROM customers WHERE guid = ? AND deleted = 0 FOR UPDATE', [$guid])->fetch();
    if (!$c) {
        throw new HttpError(404, 'покупателя нет в учёте');
    }
    $set = [];
    foreach (CUSTOMER_EDIT_FIELDS as $f => $len) {
        if (!array_key_exists($f, $ev)) {
            continue;
        }
        $v = trim(str_cut($ev[$f] ?? '', $len));
        if ($f === 'name' && mb_strlen($v) < 2) {
            throw new HttpError(400, 'имя покупателя — хотя бы 2 буквы');
        }
        if ($f === 'email') {
            email_check($v);
        }
        if ($v !== $c[$f]) {
            $set[$f] = $v;
        }
    }
    if (!$set) {
        return;
    }
    q('INSERT INTO customer_edits (uuid, customer, payload, user_id) VALUES (?, ?, ?, ?)',
        [strtolower((string)$ev['uuid']), $guid, json_encode($set, JSON_UNESCAPED_UNICODE), $user['id']]);
    $cols = implode(', ', array_map(fn($f) => "$f = ?", array_keys($set)));
    q("UPDATE customers SET $cols, hash = '' WHERE guid = ?", [...array_values($set), $guid]);
    touch_entity('customer', $guid);
}

/** Правки, ждущие учёт. */
function c1_customer_edits(): array
{
    $out = [];
    foreach (q('SELECT e.id, e.customer, e.payload, COALESCE(u.name, "") AS author FROM customer_edits e
                LEFT JOIN users u ON u.id = e.user_id WHERE e.status = "pending" ORDER BY e.id LIMIT 50') as $e) {
        $set = json_decode($e['payload'], true);
        $out[] = ['id' => (int)$e['id'], 'customer' => $e['customer'], 'author' => $e['author'], 'fields' => implode(',', array_keys($set))] + $set;
    }
    return ['items' => $out];
}

function c1_customer_edits_ack(array $in): array
{
    $n = 0;
    foreach ((array)($in['items'] ?? []) as $it) {
        $ok = !empty($it['ok']);
        $n += q('UPDATE customer_edits SET status = ?, error = ?, done_at = NOW() WHERE id = ? AND status = "pending"', [
            $ok ? 'done' : 'error', $ok ? '' : str_cut((string)($it['error'] ?? 'ошибка учёта'), 500), (int)($it['id'] ?? 0),
        ])->rowCount();
    }
    return ['acked' => $n];
}

// ---------- DaData ----------

/** Запрос к подсказкам DaData. В тестах подменяется через $GLOBALS['dadata_http'] = fn($path, $body) => [...]. */
function dadata_call(string $path, array $body): array
{
    if (isset($GLOBALS['dadata_http'])) {
        return ($GLOBALS['dadata_http'])($path, $body);
    }
    $key = (string)(config()['dadata']['key'] ?? '');
    if ($key === '') {
        throw new HttpError(503, 'Подсказки DaData не настроены: нет ключа в config.php');
    }
    $ch = curl_init('https://suggestions.dadata.ru/suggestions/api/4_1/rs/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Token ' . $key],
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($res === false || $code !== 200) {
        throw new HttpError(502, 'DaData не ответила' . ($code ? " ($code)" : ''));
    }
    $json = json_decode((string)$res, true);
    return is_array($json) ? $json : [];
}

/** Организация или ИП: q — ИНН/ОГРН (точный поиск) или часть названия (подсказки). */
function dadata_party(string $q): array
{
    $q = trim(str_cut($q, 300));
    if (mb_strlen($q) < 3) {
        return ['items' => []];
    }
    $byId = preg_match('/^\d{10}$|^\d{12}$|^\d{13}$|^\d{15}$/', $q) === 1;
    $res = dadata_call($byId ? 'findById/party' : 'suggest/party', ['query' => $q, 'count' => 7]);
    $out = [];
    foreach (($res['suggestions'] ?? []) as $s) {
        $d = $s['data'] ?? [];
        $ip = ($d['type'] ?? '') === 'INDIVIDUAL';
        $out[] = [
            'kind' => $ip ? 'ip' : 'company',
            'name' => (string)($d['name']['short_with_opf'] ?? $s['value'] ?? ''),
            'full_name' => (string)($d['name']['full_with_opf'] ?? $s['value'] ?? ''),
            'inn' => (string)($d['inn'] ?? ''),
            'kpp' => $ip ? '' : (string)($d['kpp'] ?? ''),
            'ogrn' => (string)($d['ogrn'] ?? ''),
            'address' => (string)($d['address']['unrestricted_value'] ?? $d['address']['value'] ?? ''),
            'status' => (string)($d['state']['status'] ?? ''),   // ACTIVE, LIQUIDATING, LIQUIDATED, BANKRUPT, REORGANIZING
            'manager' => (string)($d['management']['name'] ?? ''),
        ];
    }
    return ['items' => $out];
}

function dadata_address(string $q): array
{
    $q = trim(str_cut($q, 300));
    if (mb_strlen($q) < 3) {
        return ['items' => []];
    }
    $res = dadata_call('suggest/address', ['query' => $q, 'count' => 7]);
    $out = [];
    foreach (($res['suggestions'] ?? []) as $s) {
        $out[] = ['value' => (string)($s['unrestricted_value'] ?? $s['value'] ?? '')];
    }
    return ['items' => $out];
}
