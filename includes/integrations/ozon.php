<?php
/**
 * Ozon Доставка (бывший Ozon Rocket), xapi.ozon.ru.
 * Ключи: Client ID и Client Secret из кабинета Ozon Доставки (Настройки → Оплата и доставка → Ozon).
 */

const OZON_HOST = 'https://xapi.ozon.ru';
const OZON_API = OZON_HOST . '/principal-integration-api/v1';

function ozon_token(bool $fresh = false): array {
    $c = carrier_cfg('ozon');
    if (empty($c['client_id']) || empty($c['client_secret'])) return ['ok' => false, 'error' => 'Не заполнены Client ID и Client Secret'];
    $key = 'ozon_token_' . md5($c['client_id'] . $c['client_secret']);
    if (!$fresh && ($t = cache_get($key, 1500))) return ['ok' => true, 'token' => $t];
    $r = http_call('POST', OZON_HOST . '/principal-auth-api/connect/token', ['form' => ['grant_type' => 'client_credentials', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret']]]);
    if (empty($r['data']['access_token'])) {
        integ_log('ozon', 'token: ' . $r['code'] . ' ' . mb_substr($r['body'], 0, 400) . ' ' . $r['error']);
        return ['ok' => false, 'error' => ($r['data']['error'] ?? '') === 'invalid_client' ? 'Ozon не принял Client ID / Client Secret' : http_error_text($r)];
    }
    cache_set($key, $r['data']['access_token']);
    return ['ok' => true, 'token' => $r['data']['access_token']];
}

function ozon_call(string $method, string $path, array $o = []): array {
    $t = ozon_token();
    if (!$t['ok']) return ['code' => -1, 'data' => null, 'body' => '', 'error' => $t['error'], 'type' => ''];
    $o['headers'] = array_merge((array)($o['headers'] ?? []), ['Authorization: Bearer ' . $t['token']]);
    $o['timeout'] = $o['timeout'] ?? 40;
    $r = http_call($method, OZON_API . $path, $o);
    if ($r['code'] === 401 && ($t = ozon_token(true))['ok']) {
        $o['headers'] = ['Authorization: Bearer ' . $t['token']];
        $r = http_call($method, OZON_API . $path, $o);
    }
    if ($r['code'] >= 400 || $r['error'] !== '') integ_log('ozon', "$method $path: " . $r['code'] . ' ' . mb_substr($r['body'], 0, 600));
    return $r;
}

/** Достаём список из ответа Ozon: data / Data / items / places */
function ozon_list($d): array {
    if (!is_array($d)) return [];
    foreach (['data', 'Data', 'items', 'places', 'variants', 'deliveryVariants'] as $k) if (isset($d[$k]) && is_array($d[$k])) return $d[$k];
    return array_is_list($d) ? $d : [];
}

function ozon_test(): array {
    $t = ozon_token(true);
    if (!$t['ok']) return $t;
    $r = ozon_call('GET', '/delivery/from_places');
    if ($r['code'] === 200) {
        $n = count(ozon_list($r['data']));
        return ['ok' => true, 'text' => 'Подключение работает' . ($n ? ", доступно мест сдачи: $n" : '')];
    }
    return ['ok' => false, 'error' => http_error_text($r)];
}

/** Места, куда магазин сдаёт посылки (для настройки) */
function ozon_from_places(): array {
    $r = ozon_call('GET', '/delivery/from_places');
    if ($r['code'] !== 200) return ['ok' => false, 'error' => http_error_text($r)];
    $pts = [];
    foreach (ozon_list($r['data']) as $p) {
        $pts[] = point_row((string)($p['id'] ?? ''), (string)($p['name'] ?? 'Место сдачи'), (string)($p['address'] ?? ($p['city'] ?? '')), $p['lat'] ?? 0, $p['long'] ?? ($p['lon'] ?? 0), '', 'from');
    }
    return ['ok' => true, 'points' => $pts];
}

function ozon_points(string $city): array {
    $key = 'ozon_pts_' . md5(mb_strtolower($city));
    if (($c = cache_get($key, 12 * 3600)) !== null) return ['ok' => true, 'points' => $c];
    $pts = [];
    $token = '';
    for ($page = 0; $page < 20; $page++) {
        $q = ['cityName' => $city, 'payloadIncludes.includeWorkingHours' => 'true', 'pagination.size' => 1000];
        if ($token !== '') $q['pagination.token'] = $token;
        $r = ozon_call('GET', '/delivery/variants', ['query' => $q]);
        if ($r['code'] !== 200) return $pts ? ['ok' => true, 'points' => $pts] : ['ok' => false, 'error' => http_error_text($r)];
        foreach (ozon_list($r['data']) as $p) {
            $type = (string)($p['objectTypeName'] ?? $p['objectTypeId'] ?? '');
            if (stripos($type, 'курьер') !== false || stripos($type, 'courier') !== false) continue;
            $hours = [];
            foreach ((array)($p['workingHours'] ?? []) as $w) {
                $day = (int)date('N', strtotime((string)($w['date'] ?? 'now')));
                foreach ((array)($w['periods'] ?? []) as $per) {
                    $from = sprintf('%02d:%02d', $per['min']['hours'] ?? 0, $per['min']['minutes'] ?? 0);
                    $to = sprintf('%02d:%02d', $per['max']['hours'] ?? 0, $per['max']['minutes'] ?? 0);
                    $hours[$day] = [$day, $from, $to];
                }
            }
            $pts[] = point_row((string)($p['id'] ?? ''), stripos($type, 'постамат') !== false ? 'Постамат Ozon' : 'Пункт выдачи Ozon',
                (string)($p['address'] ?? ''), $p['lat'] ?? 0, $p['long'] ?? 0, $hours ? hours_compact(array_values($hours)) : '', $type);
        }
        $token = (string)($r['data']['nextPageToken'] ?? '');
        if ($token === '') break;
    }
    if ($pts) cache_set($key, $pts);
    return $pts ? ['ok' => true, 'points' => $pts] : ['ok' => false, 'error' => 'Ozon не вернул пунктов выдачи в городе «' . $city . '»'];
}

function ozon_create(array $order): array {
    $c = carrier_cfg('ozon');
    $d = (array)($order['delivery_info'] ?? []);
    if (empty($c['from_place_id'])) return ['ok' => false, 'error' => 'В настройках Ozon не выбрано место сдачи посылок'];
    if (empty($d['point_id'])) return ['ok' => false, 'error' => 'В заказе не выбран пункт выдачи Ozon'];
    $dims = parcel_dims($order);
    $total = max(0, (int)$order['total']);
    $sum = max(1, (int)$order['subtotal']);
    $lines = [];
    foreach ((array)$order['items'] as $i => $it) {
        $price = round((int)$it['price'] * $total / $sum, 2);
        $lines[] = ['lineNumber' => $i + 1, 'articleNumber' => $it['id'] . '-' . $it['volume'], 'name' => mb_substr($it['name'] . ' ' . $it['volume'] . ' мл', 0, 200),
            'weight' => (int)round($dims['weight'] / max(1, count($order['items']))), 'sellingPrice' => $price, 'estimatedPrice' => $price,
            'quantity' => (int)$it['qty'], 'resideInPackages' => ['1']];
    }
    $person = ['name' => (string)$order['customer']['name'], 'phone' => '+' . phone_digits((string)$order['customer']['phone']), 'email' => (string)($order['customer']['email'] ?? ''), 'type' => 'NaturalPerson'];
    $body = [
        'orderNumber' => (string)$order['id'],
        'buyer' => $person,
        'recipient' => $person,
        'firstMileTransfer' => ['type' => 'DropOff', 'fromPlaceId' => (string)$c['from_place_id']],
        'payment' => ['type' => 'FullPrepayment', 'prepaymentAmount' => $total, 'recipientPaymentAmount' => 0, 'deliveryPrice' => 0, 'deliveryVat' => ['rate' => 0, 'sum' => 0]],
        'deliveryInformation' => ['deliveryVariantId' => (string)$d['point_id'], 'address' => (string)($d['address'] ?? '')],
        'packages' => [['packageNumber' => '1', 'dimensions' => ['weight' => $dims['weight'], 'length' => $dims['length'] * 10, 'width' => $dims['width'] * 10, 'height' => $dims['height'] * 10]]],
        'orderLines' => $lines,
        'allowPartialDelivery' => false,
        'allowUncovering' => false,
    ];
    $r = ozon_call('POST', '/order', ['json' => $body]);
    $id = (string)($r['data']['id'] ?? '');
    if ($r['code'] >= 300 || $id === '') return ['ok' => false, 'error' => http_error_text($r)];
    $track = (string)($r['data']['logisticOrderNumber'] ?? $r['data']['postingNumber'] ?? ($r['data']['postings'][0]['postingNumber'] ?? ''));
    $posting = (string)($r['data']['postings'][0]['id'] ?? '');
    return ['ok' => true, 'ext_id' => $id, 'track' => $track, 'posting_id' => $posting, 'track_url' => $track ? 'https://www.ozon.ru/my/trackpost?track=' . rawurlencode($track) : ''];
}

function ozon_status(array $order): array {
    $id = (string)($order['shipment']['ext_id'] ?? '');
    $r = ozon_call('GET', '/tracking/byorderid', ['query' => ['orderId' => $id]]);
    if ($r['code'] !== 200) {
        $track = (string)($order['shipment']['track'] ?? '');
        if ($track !== '') $r = ozon_call('GET', '/tracking/bypostingnumber', ['query' => ['postingNumber' => $track]]);
    }
    if ($r['code'] !== 200) return ['ok' => false, 'error' => http_error_text($r)];
    $events = ozon_list($r['data']);
    if (!$events && isset($r['data']['events'])) $events = (array)$r['data']['events'];
    $last = $events ? end($events) : (array)$r['data'];
    $code = (string)($last['event'] ?? $last['status'] ?? $last['eventId'] ?? '');
    $text = (string)($last['eventName'] ?? $last['description'] ?? $last['name'] ?? $code);
    $low = mb_strtolower($text . ' ' . $code);
    $delivered = str_contains($low, 'вручен') || str_contains($low, 'получен покупател') || str_contains($low, 'delivered');
    return ['ok' => true, 'code' => $code, 'text' => $text, 'track' => (string)($order['shipment']['track'] ?? ''), 'delivered' => $delivered,
        'accepted' => $delivered || str_contains($low, 'принят') || str_contains($low, 'в пути') || str_contains($low, 'доставляется') || str_contains($low, 'пункт'),
        'cancelled' => str_contains($low, 'отмен'), 'returned' => str_contains($low, 'возврат')];
}

function ozon_label(array $order): array {
    $pid = (string)($order['shipment']['posting_id'] ?? '');
    if ($pid === '') return ['ok' => false, 'error' => 'Ozon ещё не присвоил отправлению номер — попробуйте позже'];
    $r = ozon_call('GET', '/posting/ticket', ['query' => ['postingId' => $pid], 'raw' => true, 'accept' => 'application/pdf']);
    if ($r['code'] === 200 && str_starts_with($r['body'], '%PDF')) return ['ok' => true, 'pdf' => $r['body']];
    $r['data'] = json_decode($r['body'], true);
    return ['ok' => false, 'error' => 'Ozon не отдал ярлык: ' . http_error_text($r)];
}

function ozon_cancel(array $order): array {
    $r = ozon_call('DELETE', '/order/' . rawurlencode((string)$order['shipment']['ext_id']));
    return $r['code'] < 300 ? ['ok' => true] : ['ok' => false, 'error' => http_error_text($r)];
}
