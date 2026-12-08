<?php
/**
 * СДЭК, API v2. Ключи: Настройки → Оплата и доставка → СДЭК (Account и Secure password
 * из кабинета СДЭК: Интеграция → Ключи API). Флажок «Тестовый режим» — учебная среда СДЭК.
 */

const CDEK_TEST_ACCOUNT = 'wqGwiQx0gg8mLtiEKsUinjVSICCjtTEP';
const CDEK_TEST_SECURE = 'RmAmgvSgSl1yirlz9QupbzOJVqhCxcP5';

function cdek_base(): string {
    return !empty(carrier_cfg('cdek')['test']) ? 'https://api.edu.cdek.ru/v2' : 'https://api.cdek.ru/v2';
}

function cdek_token(bool $fresh = false): array {
    $c = carrier_cfg('cdek');
    $test = !empty($c['test']);
    $acc = $test ? CDEK_TEST_ACCOUNT : (string)($c['account'] ?? '');
    $sec = $test ? CDEK_TEST_SECURE : (string)($c['password'] ?? '');
    if ($acc === '' || $sec === '') return ['ok' => false, 'error' => 'Не заполнены Account и Secure password'];
    $key = 'cdek_token_' . md5($acc . $sec . (int)$test);
    if (!$fresh && ($t = cache_get($key, 3000))) return ['ok' => true, 'token' => $t];
    $r = http_call('POST', cdek_base() . '/oauth/token', ['query' => ['grant_type' => 'client_credentials', 'client_id' => $acc, 'client_secret' => $sec], 'form' => []]);
    if (empty($r['data']['access_token'])) {
        integ_log('cdek', 'token: ' . $r['code'] . ' ' . $r['body']);
        return ['ok' => false, 'error' => ($r['data']['error'] ?? '') === 'invalid_client' ? 'СДЭК не принял Account / Secure password' : http_error_text($r)];
    }
    cache_set($key, $r['data']['access_token']);
    return ['ok' => true, 'token' => $r['data']['access_token']];
}

function cdek_call(string $method, string $path, array $o = []): array {
    $t = cdek_token();
    if (!$t['ok']) return ['code' => -1, 'data' => null, 'body' => '', 'error' => $t['error'], 'type' => ''];
    $o['headers'] = array_merge((array)($o['headers'] ?? []), ['Authorization: Bearer ' . $t['token']]);
    $r = http_call($method, cdek_base() . $path, $o);
    if ($r['code'] === 401) {
        $t = cdek_token(true);
        if ($t['ok']) {
            $o['headers'] = ['Authorization: Bearer ' . $t['token']];
            $r = http_call($method, cdek_base() . $path, $o);
        }
    }
    if ($r['code'] >= 400 || $r['error'] !== '') integ_log('cdek', "$method $path: " . $r['code'] . ' ' . mb_substr($r['body'], 0, 600));
    return $r;
}

function cdek_test(): array {
    $t = cdek_token(true);
    if (!$t['ok']) return $t;
    $r = cdek_call('GET', '/location/cities', ['query' => ['city' => 'Москва', 'size' => 1]]);
    return $r['code'] === 200 ? ['ok' => true, 'text' => 'Подключение работает' . (!empty(carrier_cfg('cdek')['test']) ? ' (учебная среда СДЭК)' : '')] : ['ok' => false, 'error' => http_error_text($r)];
}

/** Код города СДЭК по названию */
function cdek_city_code(string $city): ?int {
    $key = 'cdek_city_' . md5(mb_strtolower($city) . (int)!empty(carrier_cfg('cdek')['test']));
    $c = cache_get($key, 30 * 86400);
    if ($c !== null) return $c ?: null;
    $r = cdek_call('GET', '/location/cities', ['query' => ['city' => $city, 'country_codes' => 'RU', 'size' => 5]]);
    $code = 0;
    foreach ((array)$r['data'] as $row) {
        if (mb_strtolower($row['city'] ?? '') === mb_strtolower($city)) { $code = (int)$row['code']; break; }
    }
    if (!$code && !empty($r['data'][0]['code'])) $code = (int)$r['data'][0]['code'];
    if ($r['code'] === 200) cache_set($key, $code);
    return $code ?: null;
}

function cdek_points(string $city, bool $for_dropoff = false): array {
    $code = cdek_city_code($city);
    if (!$code) return ['ok' => false, 'error' => 'СДЭК не нашёл город «' . $city . '»'];
    $key = 'cdek_pts_' . $code . '_' . (int)$for_dropoff . (int)!empty(carrier_cfg('cdek')['test']);
    if (($c = cache_get($key, 12 * 3600)) !== null) return ['ok' => true, 'points' => $c];
    $q = ['city_code' => $code, 'type' => 'ALL'];
    $q[$for_dropoff ? 'is_reception' : 'is_handout'] = 'true';
    $r = cdek_call('GET', '/deliverypoints', ['query' => $q, 'timeout' => 40]);
    if ($r['code'] !== 200 || !is_array($r['data'])) return ['ok' => false, 'error' => http_error_text($r)];
    $pts = [];
    foreach ($r['data'] as $p) {
        $hours = [];
        foreach ((array)($p['work_time_list'] ?? []) as $w) {
            [$a, $b] = array_pad(explode('/', (string)$w['time']), 2, '');
            $hours[] = [(int)$w['day'], $a, $b];
        }
        $pts[] = point_row((string)$p['code'], ($p['type'] ?? '') === 'POSTAMAT' ? 'Постамат СДЭК' : 'Пункт СДЭК',
            (string)($p['location']['address'] ?? $p['name'] ?? ''), $p['location']['latitude'] ?? 0, $p['location']['longitude'] ?? 0,
            $hours ? hours_compact($hours) : (string)($p['work_time'] ?? ''), (string)($p['type'] ?? 'PVZ'));
    }
    cache_set($key, $pts);
    return ['ok' => true, 'points' => $pts];
}

/** Создать заказ в СДЭК: от пункта сдачи (shipment_point) до выбранного ПВЗ/постамата */
function cdek_create(array $order): array {
    $c = carrier_cfg('cdek');
    $d = (array)($order['delivery_info'] ?? []);
    $from = trim((string)($c['from_point'] ?? ''));
    if ($from === '') return ['ok' => false, 'error' => 'В настройках СДЭК не указан код пункта, куда вы сдаёте посылки'];
    if (empty($d['point_id'])) return ['ok' => false, 'error' => 'В заказе не выбран пункт выдачи СДЭК'];
    $dims = parcel_dims($order);
    $s = sender_cfg();
    $postamat = ($d['point_type'] ?? '') === 'POSTAMAT';
    $items = [];
    foreach ((array)$order['items'] as $i => $it) {
        $items[] = ['name' => mb_substr($it['name'] . ' ' . $it['volume'] . ' мл', 0, 255), 'ware_key' => (string)$it['id'] . '-' . $it['volume'],
            'payment' => ['value' => 0], 'cost' => (int)$it['price'], 'weight' => (int)round(($dims['weight']) / max(1, count($order['items']))), 'amount' => (int)$it['qty']];
    }
    $body = [
        'type' => 1,
        'number' => (string)$order['id'],
        'tariff_code' => (int)($postamat ? ($c['tariff_postamat'] ?? 368) : ($c['tariff_pvz'] ?? 136)),
        'shipment_point' => $from,
        'delivery_point' => (string)$d['point_id'],
        'recipient' => ['name' => (string)$order['customer']['name'], 'phones' => [['number' => '+' . phone_digits((string)$order['customer']['phone'])]], 'email' => (string)($order['customer']['email'] ?? '')],
        'sender' => array_filter(['company' => $s['company'], 'name' => $s['name'] ?: $s['company'], 'phones' => $s['phone'] ? [['number' => '+' . phone_digits($s['phone'])]] : null]),
        'packages' => [['number' => '1', 'weight' => $dims['weight'], 'length' => $dims['length'], 'width' => $dims['width'], 'height' => $dims['height'], 'comment' => 'Парфюмерия', 'items' => $items]],
    ];
    $r = cdek_call('POST', '/orders', ['json' => $body, 'timeout' => 40]);
    $uuid = (string)($r['data']['entity']['uuid'] ?? '');
    if ($uuid === '' || $r['code'] >= 300) return ['ok' => false, 'error' => http_error_text($r)];
    // Номер СДЭК появляется через пару секунд
    $track = '';
    for ($i = 0; $i < 4 && $track === ''; $i++) {
        sleep(2);
        $info = cdek_call('GET', '/orders/' . $uuid);
        $track = (string)($info['data']['entity']['cdek_number'] ?? '');
        $errs = (array)($info['data']['requests'][0]['errors'] ?? []);
        if ($errs && ($info['data']['requests'][0]['state'] ?? '') === 'INVALID') return ['ok' => false, 'error' => 'СДЭК: ' . ($errs[0]['message'] ?? 'заказ отклонён')];
    }
    return ['ok' => true, 'ext_id' => $uuid, 'track' => $track, 'track_url' => $track ? 'https://www.cdek.ru/ru/tracking?order_id=' . $track : ''];
}

const CDEK_DELIVERED = ['DELIVERED'];
const CDEK_ACCEPTED = ['RECEIVED_AT_SHIPMENT_WAREHOUSE', 'READY_TO_SHIP_AT_SENDING_OFFICE', 'TAKEN_BY_TRANSPORTER_FROM_SENDER_CITY', 'SENT_TO_TRANSIT_CITY', 'ACCEPTED_IN_TRANSIT_CITY', 'SENT_TO_RECIPIENT_CITY', 'ACCEPTED_IN_RECIPIENT_CITY', 'ACCEPTED_AT_PICK_UP_POINT', 'TAKEN_BY_COURIER', 'POSTOMAT_POSTED', 'READY_FOR_SHIPMENT_IN_TRANSIT_CITY', 'READY_FOR_SHIPMENT_IN_SENDER_CITY', 'TAKEN_BY_TRANSPORTER_FROM_TRANSIT_CITY', 'ACCEPTED_AT_RECIPIENT_CITY_WAREHOUSE', 'ACCEPTED_AT_TRANSIT_WAREHOUSE', 'POSTOMAT_SEIZED'];

function cdek_status(array $order): array {
    $uuid = (string)($order['shipment']['ext_id'] ?? '');
    if ($uuid === '') return ['ok' => false, 'error' => 'Отправление не создано'];
    $r = cdek_call('GET', '/orders/' . $uuid);
    $e = $r['data']['entity'] ?? null;
    if (!$e) return ['ok' => false, 'error' => http_error_text($r)];
    $st = (array)($e['statuses'] ?? []);
    usort($st, fn($a, $b) => strcmp((string)$b['date_time'], (string)$a['date_time']));
    $code = (string)($st[0]['code'] ?? '');
    return ['ok' => true, 'track' => (string)($e['cdek_number'] ?? ''), 'code' => $code, 'text' => (string)($st[0]['name'] ?? ''),
        'accepted' => in_array($code, CDEK_ACCEPTED, true) || in_array($code, CDEK_DELIVERED, true), 'delivered' => in_array($code, CDEK_DELIVERED, true),
        'cancelled' => in_array($code, ['CANCELLED', 'INVALID'], true), 'returned' => str_contains($code, 'RETURN')];
}

/** Ярлык (PDF): формируем, ждём готовности, скачиваем */
function cdek_label(array $order): array {
    $uuid = (string)($order['shipment']['ext_id'] ?? '');
    $r = cdek_call('POST', '/print/barcodes', ['json' => ['orders' => [['order_uuid' => $uuid]], 'format' => 'A6', 'copy_count' => 1]]);
    $pid = (string)($r['data']['entity']['uuid'] ?? '');
    if ($pid === '') return ['ok' => false, 'error' => http_error_text($r)];
    for ($i = 0; $i < 12; $i++) {
        sleep(2);
        $s = cdek_call('GET', '/print/barcodes/' . $pid);
        $url = (string)($s['data']['entity']['url'] ?? '');
        if ($url !== '') {
            $t = cdek_token();
            $f = http_call('GET', $url, ['headers' => ['Authorization: Bearer ' . $t['token']], 'raw' => true, 'accept' => 'application/pdf']);
            if ($f['code'] === 200 && str_starts_with($f['body'], '%PDF')) return ['ok' => true, 'pdf' => $f['body']];
            return ['ok' => false, 'error' => 'Не удалось скачать ярлык: ' . http_error_text($f)];
        }
    }
    return ['ok' => false, 'error' => 'СДЭК ещё готовит ярлык — попробуйте через минуту'];
}

function cdek_cancel(array $order): array {
    $uuid = (string)($order['shipment']['ext_id'] ?? '');
    $r = cdek_call('DELETE', '/orders/' . $uuid);
    return $r['code'] < 300 ? ['ok' => true] : ['ok' => false, 'error' => http_error_text($r)];
}
