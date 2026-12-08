<?php
/**
 * 5Post (Пятёрочка, постаматы и пункты в магазинах X5).
 * Ключ: API-key (consumer key) — Настройки → Оплата и доставка → 5Post.
 * Списка пунктов по городу у 5Post нет: пункты (~26 тыс.) скачиваются целиком
 * и раскладываются по городам в data/cache. Обновляются раз в неделю.
 */

const FIVEPOST_API = 'https://api-omni.x5.ru';
const FIVEPOST_STATUSES = [
    'NEW' => 'Новый', 'CREATED' => 'Создан', 'APPROVED' => 'Подтверждён', 'REJECTED' => 'Отклонён', 'IN_PROCESS' => 'В пути', 'DONE' => 'Выдан',
    'INTERRUPTED' => 'Доставка прервана', 'CANCELLED' => 'Отменён', 'UNCLAIMED' => 'Не востребован', 'PROBLEM' => 'Проблема',
    'RECEIVED_IN_WAREHOUSE_BY_PLACES' => 'Принят на складе', 'RECEIVED_IN_WAREHOUSE_IN_DETAILS' => 'Принят на складе', 'PRESORTED' => 'Сортировка',
    'SORTED_IN_WAREHOUSE' => 'Сортировка на складе', 'PLACED_IN_CONSOLIDATION_CELL_IN_WAREHOUSE' => 'На складе', 'COMPLECTED_IN_WAREHOUSE' => 'Собран на складе',
    'READY_TO_BE_SHIPPED_FROM_WAREHOUSE' => 'Готов к отправке со склада', 'PLACED_IN_POSTAMAT' => 'Ждёт в пункте выдачи', 'PICKED_UP' => 'Выдан',
    'READY_FOR_WITHDRAW_FROM_PICKUP_POINT' => 'Срок хранения истёк', 'WITHDRAWN_FROM_PICKUP_POINT' => 'Изъят из пункта выдачи', 'WAITING_FOR_REPICKUP' => 'Ожидает повторной выдачи',
    'LOST' => 'Утерян', 'UTILIZED' => 'Утилизирован', 'RETURNED_TO_PARTNER' => 'Возвращён магазину',
];

function fivepost_jwt(bool $fresh = false): array {
    $key = (string)(carrier_cfg('fivepost')['api_key'] ?? '');
    if ($key === '') return ['ok' => false, 'error' => 'Не заполнен API-ключ'];
    $ck = 'fivepost_jwt_' . md5($key);
    if (!$fresh && ($t = cache_get($ck, 3000))) return ['ok' => true, 'token' => $t];
    $r = http_call('POST', FIVEPOST_API . '/jwt-generate-claims/rs256/1', ['query' => ['apikey' => $key], 'form' => ['subject' => 'OpenAPI', 'audience' => 'A122019!']]);
    if (empty($r['data']['jwt'])) {
        integ_log('fivepost', 'jwt: ' . $r['code'] . ' ' . mb_substr($r['body'], 0, 300));
        return ['ok' => false, 'error' => $r['code'] === 401 || $r['code'] === 403 ? '5Post не принял API-ключ' : http_error_text($r)];
    }
    cache_set($ck, $r['data']['jwt']);
    return ['ok' => true, 'token' => $r['data']['jwt']];
}

function fivepost_call(string $method, string $path, array $o = []): array {
    $t = fivepost_jwt();
    if (!$t['ok']) return ['code' => -1, 'data' => null, 'body' => '', 'error' => $t['error'], 'type' => ''];
    $o['headers'] = array_merge((array)($o['headers'] ?? []), ['Authorization: Bearer ' . $t['token']]);
    $o['timeout'] = $o['timeout'] ?? 40;
    $r = http_call($method, FIVEPOST_API . $path, $o);
    if ($r['code'] === 401 && ($t = fivepost_jwt(true))['ok']) {
        $o['headers'] = ['Authorization: Bearer ' . $t['token']];
        $r = http_call($method, FIVEPOST_API . $path, $o);
    }
    if ($r['code'] >= 400 || $r['error'] !== '') integ_log('fivepost', "$method $path: " . $r['code'] . ' ' . mb_substr($r['body'], 0, 600));
    return $r;
}

function fivepost_test(): array {
    $t = fivepost_jwt(true);
    if (!$t['ok']) return $t;
    $r = fivepost_call('POST', '/api/v1/pickuppoints/query', ['json' => ['pageSize' => 1, 'pageNumber' => 0]]);
    if ($r['code'] !== 200) return ['ok' => false, 'error' => http_error_text($r)];
    $meta = cache_get('fivepost_meta', 365 * 86400);
    return ['ok' => true, 'text' => 'Подключение работает, пунктов у 5Post: ' . (int)($r['data']['totalElements'] ?? 0)
        . ($meta ? ', загружены на сайт ' . date('d.m.Y', (int)$meta['at']) : ', на сайт ещё не загружены — нажмите «Загрузить пункты 5Post»')];
}

/** Город без типа: «Зеленодольск г» → «зеленодольск» */
function fivepost_city_key(string $city): string {
    $c = mb_strtolower(trim($city));
    $c = preg_replace('/^(г|гор|город|пгт|рп|с|п|пос|д|ст-ца|ст)\.?\s+/u', '', $c);
    $c = preg_replace('/\s+(г|гор|пгт|рп|с|п|пос|д|ст-ца|ст)\.?$/u', '', $c);
    return str_replace('ё', 'е', trim($c));
}

/**
 * Пошаговая загрузка всех пунктов (вызывается повторно, пока не вернёт done=true).
 * За один вызов скачивает несколько страниц, не дольше $budget секунд.
 */
function fivepost_sync_step(int $budget = 20): array {
    $state = cache_get('fivepost_sync', 3600) ?: ['page' => 0, 'pages' => 0, 'rows' => []];
    $t0 = time();
    while (time() - $t0 < $budget) {
        $r = fivepost_call('POST', '/api/v1/pickuppoints/query', ['json' => ['pageSize' => 1000, 'pageNumber' => $state['page']], 'timeout' => 60]);
        if ($r['code'] !== 200) return ['ok' => false, 'error' => http_error_text($r)];
        $state['pages'] = (int)($r['data']['totalPages'] ?? 0);
        foreach ((array)($r['data']['content'] ?? []) as $p) {
            if (($p['extStatus'] ?? 'ACTIVE') !== 'ACTIVE') continue;
            $hours = [];
            $map = ['MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6, 'SUN' => 7];
            foreach ((array)($p['workHours'] ?? []) as $w) $hours[] = [$map[$w['day']] ?? 1, (string)$w['opensAt'], (string)$w['closesAt']];
            $type = (string)($p['type'] ?? '');
            $state['rows'][] = [
                'c' => fivepost_city_key((string)($p['address']['city'] ?? '')),
                'p' => point_row((string)$p['id'], $type === 'POSTAMAT' ? 'Постамат 5Post' : 'Пункт 5Post' . (!empty($p['additional']) ? ' — ' . mb_substr((string)$p['additional'], 0, 60) : ''),
                    (string)($p['fullAddress'] ?? ''), $p['address']['lat'] ?? 0, $p['address']['lng'] ?? 0, $hours ? hours_compact($hours) : '', $type),
            ];
        }
        $state['page']++;
        if ($state['page'] >= $state['pages'] || !empty($r['data']['last'])) {
            $by = [];
            foreach ($state['rows'] as $row) $by[$row['c']][] = $row['p'];
            foreach ($by as $city => $pts) cache_set('fivepost_city_' . md5($city), $pts);
            cache_set('fivepost_meta', ['at' => time(), 'count' => count($state['rows']), 'cities' => count($by)]);
            cache_set('fivepost_sync', ['page' => 0, 'pages' => 0, 'rows' => [], 'done' => time()]);
            return ['ok' => true, 'done' => true, 'count' => count($state['rows']), 'cities' => count($by)];
        }
    }
    cache_set('fivepost_sync', $state);
    return ['ok' => true, 'done' => false, 'page' => $state['page'], 'pages' => $state['pages']];
}

function fivepost_points(string $city): array {
    $meta = cache_get('fivepost_meta', 365 * 86400);
    if (!$meta) return ['ok' => false, 'error' => 'Пункты 5Post ещё не загружены на сайт'];
    $pts = cache_get('fivepost_city_' . md5(fivepost_city_key($city)), 365 * 86400);
    return $pts ? ['ok' => true, 'points' => $pts] : ['ok' => false, 'error' => 'В городе «' . $city . '» нет пунктов 5Post'];
}

/** Зарегистрировать склад магазина в 5Post (откуда 5Post забирает посылки) */
function fivepost_create_warehouse(array $w): array {
    $id = 'PS-' . substr(md5((string)($w['address'] ?? '') . time()), 0, 8);
    $days = [];
    foreach (['MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN'] as $d) $days[] = ['dayNumber' => array_search($d, ['', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN'], true), 'timeFrom' => '09:00:00', 'timeTill' => '18:00:00'];
    $body = [[
        'name' => 'Perfume Space', 'partnerLocationId' => $id, 'countryId' => 'RU',
        'regionCode' => (int)($w['region_code'] ?? 77), 'federalDistrict' => (string)($w['federal_district'] ?? ''), 'region' => (string)($w['region'] ?? ''),
        'index' => (string)($w['index'] ?? ''), 'city' => (string)($w['city'] ?? ''), 'street' => (string)($w['street'] ?? ''), 'houseNumber' => (string)($w['house'] ?? ''),
        'coordinates' => (string)($w['coordinates'] ?? ''), 'contactPhoneNumber' => '+' . phone_digits((string)($w['phone'] ?? '')), 'timeZone' => (string)($w['time_zone'] ?? '+03:00'),
        'workingTime' => $days,
    ]];
    $r = fivepost_call('POST', '/api/v1/warehouse', ['json' => $body]);
    if ($r['code'] >= 300) return ['ok' => false, 'error' => http_error_text($r)];
    return ['ok' => true, 'id' => $id];
}

function fivepost_create(array $order): array {
    $c = carrier_cfg('fivepost');
    $d = (array)($order['delivery_info'] ?? []);
    if (empty($c['warehouse_id'])) return ['ok' => false, 'error' => 'В настройках 5Post не указан ID склада'];
    if (empty($d['point_id'])) return ['ok' => false, 'error' => 'В заказе не выбран пункт 5Post'];
    $dims = parcel_dims($order);
    $total = max(0, (int)$order['total']);
    $sum = max(1, (int)$order['subtotal']);
    $products = [];
    foreach ((array)$order['items'] as $it) {
        $products[] = ['name' => mb_substr($it['name'] . ' ' . $it['volume'] . ' мл', 0, 200), 'value' => (int)$it['qty'], 'price' => round((int)$it['price'] * $total / $sum, 2), 'vat' => 0, 'currency' => 'RUB', 'vendorCode' => $it['id'] . '-' . $it['volume']];
    }
    $barcode = preg_replace('/\D/', '', (string)$order['id']);
    $n = split_name((string)$order['customer']['name']);
    $body = ['partnerOrders' => [[
        'senderOrderId' => (string)$order['id'],
        'brandName' => 'Perfume Space',
        'clientOrderId' => (string)$order['id'],
        'clientName' => $n['full'],
        'clientPhone' => '+' . phone_digits((string)$order['customer']['phone']),
        'clientEmail' => (string)($order['customer']['email'] ?? ''),
        'receiverLocation' => (string)$d['point_id'],
        'senderLocation' => (string)$c['warehouse_id'],
        'undeliverableOption' => 'RETURN',
        'shipmentDate' => gmdate('Y-m-d\TH:i:s\Z', strtotime('tomorrow 12:00')),
        'cost' => ['paymentValue' => 0, 'paymentCurrency' => 'RUB', 'paymentType' => 'PREPAYMENT', 'price' => $total, 'priceCurrency' => 'RUB', 'deliveryCost' => 0, 'deliveryCostCurrency' => 'RUB'],
        'cargoes' => [[
            'senderCargoId' => (string)$order['id'] . '-1', 'barcodes' => [['value' => $barcode]], 'price' => $total, 'currency' => 'RUB', 'vat' => 0,
            'height' => $dims['height'] * 10, 'length' => $dims['length'] * 10, 'width' => $dims['width'] * 10, 'weight' => $dims['weight'] * 1000,
            'productValues' => $products,
        ]],
    ]]];
    $r = fivepost_call('POST', '/api/v3/orders', ['json' => $body]);
    $row = $r['data'][0] ?? null;
    if ($r['code'] >= 300 || !$row || empty($row['orderId'])) {
        $msg = (string)($r['data']['errorMsg'] ?? ($row['errors'][0]['message'] ?? ''));
        return ['ok' => false, 'error' => $msg !== '' ? '5Post: ' . $msg : http_error_text($r)];
    }
    return ['ok' => true, 'ext_id' => (string)$row['orderId'], 'track' => (string)($row['cargoes'][0]['barcode'] ?? $barcode), 'track_url' => 'https://fivepost.ru/tracking/?id=' . rawurlencode((string)$order['id'])];
}

function fivepost_status(array $order): array {
    $r = fivepost_call('POST', '/api/v1/getOrderStatus', ['json' => [['senderOrderId' => (string)$order['id']]]]);
    $row = $r['data'][0] ?? null;
    if (!$row) return ['ok' => false, 'error' => http_error_text($r)];
    $exec = (string)($row['executionStatus'] ?? '');
    $code = trim(explode(':', $exec)[0]);
    $main = (string)($row['status'] ?? '');
    $text = FIVEPOST_STATUSES[$code] ?? (FIVEPOST_STATUSES[$main] ?? $exec);
    if ($main === 'REJECTED' && str_contains($exec, ':')) $text = 'Отклонён: ' . trim(explode(':', $exec, 2)[1]);
    return ['ok' => true, 'code' => $code ?: $main, 'text' => $text, 'track' => (string)($order['shipment']['track'] ?? ''),
        'accepted' => in_array($main, ['IN_PROCESS', 'DONE'], true) && $code !== 'APPROVED', 'delivered' => $main === 'DONE' || $code === 'PICKED_UP',
        'cancelled' => in_array($main, ['CANCELLED', 'REJECTED'], true), 'returned' => in_array($main, ['UNCLAIMED', 'INTERRUPTED'], true)];
}

function fivepost_label(array $order): array {
    $r = fivepost_call('POST', '/api/v1/orderLabels/bySenderOrderId', ['query' => ['format' => 'PDF'], 'json' => ['senderOrderIds' => [(string)$order['id']]], 'raw' => true, 'accept' => 'application/pdf, application/octet-stream']);
    if ($r['code'] === 200 && str_starts_with($r['body'], '%PDF')) return ['ok' => true, 'pdf' => $r['body']];
    $r['data'] = json_decode($r['body'], true);
    return ['ok' => false, 'error' => '5Post не отдал этикетку: ' . http_error_text($r)];
}

function fivepost_cancel(array $order): array {
    $r = fivepost_call('DELETE', '/api/v1/cancelOrder/bySenderOrderId/' . rawurlencode((string)$order['id']));
    if ($r['code'] >= 300) $r = fivepost_call('DELETE', '/api/v1/cancelOrder/' . rawurlencode((string)$order['shipment']['ext_id']));
    return $r['code'] < 300 ? ['ok' => true] : ['ok' => false, 'error' => http_error_text($r)];
}
