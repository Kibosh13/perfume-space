<?php
/**
 * Яндекс Доставка (доставка в другой день, b2b-платформа).
 * Ключ: OAuth-токен из кабинета Яндекс Доставки (Настройки → Оплата и доставка → Яндекс Доставка).
 */

const YANDEX_API = 'https://b2b-authproxy.taxi.yandex.net/api/b2b/platform';

function yandex_call(string $method, string $path, array $o = []): array {
    $o['headers'] = array_merge((array)($o['headers'] ?? []), ['Authorization: Bearer ' . (string)(carrier_cfg('yandex')['token'] ?? ''), 'Accept-Language: ru']);
    $o['timeout'] = $o['timeout'] ?? 40;
    $r = http_call($method, YANDEX_API . $path, $o);
    if ($r['code'] >= 400 || $r['error'] !== '') integ_log('yandex', "$method $path: " . $r['code'] . ' ' . mb_substr($r['body'], 0, 600));
    return $r;
}

function yandex_geo_id(string $city): ?int {
    $key = 'ya_geo_' . md5(mb_strtolower($city));
    if (($c = cache_get($key, 30 * 86400)) !== null) return $c ?: null;
    $r = yandex_call('POST', '/location/detect', ['json' => ['location' => $city]]);
    $id = (int)($r['data']['variants'][0]['geo_id'] ?? 0);
    if ($r['code'] === 200) cache_set($key, $id);
    return $id ?: null;
}

function yandex_test(): array {
    if (empty(carrier_cfg('yandex')['token'])) return ['ok' => false, 'error' => 'Не заполнен токен'];
    $r = yandex_call('POST', '/location/detect', ['json' => ['location' => 'Москва']]);
    if ($r['code'] === 200) return ['ok' => true, 'text' => 'Подключение работает'];
    return ['ok' => false, 'error' => $r['code'] === 401 || $r['code'] === 403 ? 'Яндекс не принял токен' : http_error_text($r)];
}

function yandex_point_row(array $p): array {
    $hours = [];
    foreach ((array)($p['schedule']['restrictions'] ?? []) as $rs) {
        $from = sprintf('%02d:%02d', $rs['time_from']['hours'] ?? 0, $rs['time_from']['minutes'] ?? 0);
        $to = sprintf('%02d:%02d', $rs['time_to']['hours'] ?? 0, $rs['time_to']['minutes'] ?? 0);
        foreach ((array)($rs['days'] ?? []) as $d) $hours[] = [(int)$d, $from, $to];
    }
    $type = (string)($p['type'] ?? '');
    return point_row((string)$p['id'], $type === 'terminal' ? 'Постамат Яндекса' : ((string)($p['name'] ?? '') ?: 'Пункт выдачи'),
        (string)($p['address']['full_address'] ?? ''), $p['position']['latitude'] ?? 0, $p['position']['longitude'] ?? 0, $hours ? hours_compact($hours) : '', $type);
}

function yandex_points(string $city, bool $for_dropoff = false): array {
    $geo = yandex_geo_id($city);
    if (!$geo) return ['ok' => false, 'error' => 'Яндекс не нашёл город «' . $city . '»'];
    $key = 'ya_pts_' . $geo . '_' . (int)$for_dropoff;
    if (($c = cache_get($key, 12 * 3600)) !== null) return ['ok' => true, 'points' => $c];
    $body = ['geo_id' => $geo, 'payment_method' => 'already_paid'];
    if ($for_dropoff) $body['available_for_dropoff'] = true;
    $r = yandex_call('POST', '/pickup-points/list', ['json' => $body]);
    if ($r['code'] !== 200) return ['ok' => false, 'error' => http_error_text($r)];
    $pts = [];
    foreach ((array)($r['data']['points'] ?? []) as $p) {
        if (($p['type'] ?? '') === 'warehouse' && !$for_dropoff) continue;
        $pts[] = yandex_point_row($p);
    }
    cache_set($key, $pts);
    return ['ok' => true, 'points' => $pts];
}

function yandex_body(array $order): array {
    $c = carrier_cfg('yandex');
    $d = (array)($order['delivery_info'] ?? []);
    $dims = parcel_dims($order);
    $n = split_name((string)$order['customer']['name']);
    $barcode = preg_replace('/[^A-Za-z0-9-]/', '', (string)$order['id']) . '-1';
    $items = [];
    $sum = max(1, (int)$order['subtotal']);
    foreach ((array)$order['items'] as $it) {
        // Цена с учётом скидок, в копейках
        $unit = (int)round((int)$it['price'] * max(0, (int)$order['total']) / $sum * 100);
        $items[] = [
            'count' => (int)$it['qty'], 'name' => mb_substr($it['name'] . ' ' . $it['volume'] . ' мл', 0, 250), 'article' => $it['id'] . '-' . $it['volume'],
            'billing_details' => array_filter(['inn' => preg_replace('/\D/', '', sender_cfg()['inn']) ?: null, 'nds' => -1, 'unit_price' => $unit, 'assessed_unit_price' => $unit], fn($v) => $v !== null),
            'physical_dims' => ['dx' => 3, 'dy' => 3, 'dz' => 10], 'place_barcode' => $barcode,
        ];
    }
    return [
        'info' => ['operator_request_id' => (string)$order['id']],
        'source' => ['platform_station' => ['platform_id' => (string)($c['source_station'] ?? '')]],
        'destination' => ['type' => 'platform_station', 'platform_station' => ['platform_id' => (string)($d['point_id'] ?? '')]],
        'items' => $items,
        'places' => [['barcode' => $barcode, 'physical_dims' => ['weight_gross' => $dims['weight'], 'dx' => $dims['length'], 'dy' => $dims['height'], 'dz' => $dims['width']]]],
        'billing_info' => ['payment_method' => 'already_paid', 'delivery_cost' => 0],
        'recipient_info' => array_filter(['first_name' => $n['first'], 'last_name' => $n['last'], 'phone' => '+' . phone_digits((string)$order['customer']['phone']), 'email' => (string)($order['customer']['email'] ?? '')]),
        'last_mile_policy' => 'self_pickup',
    ];
}

function yandex_create(array $order): array {
    if (empty(carrier_cfg('yandex')['source_station'])) return ['ok' => false, 'error' => 'В настройках Яндекс Доставки не выбрана точка, куда вы сдаёте посылки'];
    if (empty($order['delivery_info']['point_id'])) return ['ok' => false, 'error' => 'В заказе не выбран пункт выдачи Яндекса'];
    $r = yandex_call('POST', '/offers/create', ['json' => yandex_body($order), 'query' => ['send_unix' => 'true']]);
    $offers = (array)($r['data']['offers'] ?? []);
    if (!$offers) return ['ok' => false, 'error' => ($r['data']['code'] ?? '') === 'no_delivery_options' ? 'Яндекс: нет вариантов доставки между выбранными пунктами' : http_error_text($r)];
    // Берём самый ранний вариант
    usort($offers, fn($a, $b) => ($a['offer_details']['delivery_interval']['min'] ?? 0) <=> ($b['offer_details']['delivery_interval']['min'] ?? 0));
    $cf = yandex_call('POST', '/offers/confirm', ['json' => ['offer_id' => (string)$offers[0]['offer_id']]]);
    $rid = (string)($cf['data']['request_id'] ?? '');
    if ($rid === '') return ['ok' => false, 'error' => http_error_text($cf)];
    $track = '';
    $url = '';
    for ($i = 0; $i < 2; $i++) {
        $info = yandex_call('GET', '/request/info', ['query' => ['request_id' => $rid]]);
        $track = (string)($info['data']['courier_order_id'] ?? '');
        $url = (string)($info['data']['sharing_url'] ?? '');
        if ($track !== '') break;
        sleep(2);
    }
    return ['ok' => true, 'ext_id' => $rid, 'track' => $track, 'track_url' => $url, 'price' => (string)($offers[0]['offer_details']['pricing_total'] ?? '')];
}

function yandex_status(array $order): array {
    $rid = (string)($order['shipment']['ext_id'] ?? '');
    $r = yandex_call('GET', '/request/info', ['query' => ['request_id' => $rid]]);
    if ($r['code'] !== 200) return ['ok' => false, 'error' => http_error_text($r)];
    $code = (string)($r['data']['state']['status'] ?? '');
    $delivered = in_array($code, ['DELIVERY_DELIVERED', 'PARTICULARLY_DELIVERED', 'FINISHED', 'CONFIRMED_BY_RECIPIENT'], true);
    $accepted = $delivered || (str_starts_with($code, 'SORTING_CENTER') || str_starts_with($code, 'DELIVERY_')) && !in_array($code, ['DELIVERY_PROCESSING_STARTED', 'DELIVERY_TRACK_RECIEVED'], true);
    return ['ok' => true, 'track' => (string)($r['data']['courier_order_id'] ?? ''), 'track_url' => (string)($r['data']['sharing_url'] ?? ''), 'code' => $code,
        'text' => (string)($r['data']['state']['description'] ?? $code), 'accepted' => $accepted, 'delivered' => $delivered,
        'cancelled' => str_starts_with($code, 'CANCELLED'), 'returned' => str_starts_with($code, 'RETURN')];
}

function yandex_label(array $order): array {
    $r = yandex_call('POST', '/request/generate-labels', ['json' => ['request_ids' => [(string)$order['shipment']['ext_id']], 'generate_type' => 'one', 'label_size_mm' => '100x150', 'language' => 'ru'], 'raw' => true, 'accept' => 'application/pdf']);
    if ($r['code'] === 200 && str_starts_with($r['body'], '%PDF')) return ['ok' => true, 'pdf' => $r['body']];
    $r['data'] = json_decode($r['body'], true);
    return ['ok' => false, 'error' => 'Яндекс не отдал ярлык: ' . http_error_text($r)];
}

function yandex_cancel(array $order): array {
    $r = yandex_call('POST', '/request/cancel', ['json' => ['request_id' => (string)$order['shipment']['ext_id']]]);
    $st = (string)($r['data']['status'] ?? '');
    return $r['code'] === 200 && $st !== 'ERROR' ? ['ok' => true] : ['ok' => false, 'error' => (string)($r['data']['description'] ?? http_error_text($r))];
}
