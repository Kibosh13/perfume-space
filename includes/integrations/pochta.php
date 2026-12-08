<?php
/**
 * Почта России, API «Отправка» (otpravka-api.pochta.ru).
 * Нужны: токен приложения и логин/пароль от кабинета otpravka.pochta.ru
 * (Настройки → Оплата и доставка → Почта России).
 */

const POCHTA_API = 'https://otpravka-api.pochta.ru';

function pochta_call(string $method, string $path, array $o = []): array {
    $c = carrier_cfg('pochta');
    $o['headers'] = array_merge((array)($o['headers'] ?? []), [
        'Authorization: AccessToken ' . (string)($c['token'] ?? ''),
        'X-User-Authorization: Basic ' . base64_encode((string)($c['login'] ?? '') . ':' . (string)($c['password'] ?? '')),
    ]);
    $o['accept'] = $o['accept'] ?? 'application/json;charset=UTF-8';
    $r = http_call($method, POCHTA_API . $path, $o);
    if ($r['code'] >= 400 || $r['error'] !== '') integ_log('pochta', "$method $path: " . $r['code'] . ' ' . mb_substr($r['body'], 0, 600));
    return $r;
}

function pochta_test(): array {
    $c = carrier_cfg('pochta');
    if (empty($c['token'])) return ['ok' => false, 'error' => 'Не заполнен токен'];
    if (empty($c['login']) || empty($c['password'])) return ['ok' => false, 'error' => 'Нужны логин и пароль от кабинета otpravka.pochta.ru — без них Почта не пускает в API'];
    $r = pochta_call('GET', '/1.0/settings');
    if ($r['code'] === 200) return ['ok' => true, 'text' => 'Подключение работает'];
    if (($r['data']['code'] ?? '') === '1011' || $r['code'] === 401) return ['ok' => false, 'error' => 'Почта не приняла токен или логин/пароль'];
    return ['ok' => false, 'error' => http_error_text($r)];
}

/** Нормализация адреса через сервис Почты */
function pochta_clean_address(string $address): ?array {
    $r = pochta_call('PUT', '/1.0/clean/address', ['json' => [['id' => '1', 'original-address' => $address]]]);
    $a = $r['data'][0] ?? null;
    if (!$a || in_array($a['quality-code'] ?? '', ['UNDEF_01', 'UNDEF_02', 'UNDEF_03', 'UNDEF_04', 'UNDEF_05', 'UNDEF_06', 'UNDEF_07'], true)) return null;
    return $a;
}

/** Создать отправление: посылка до почтового отделения по индексу получателя */
function pochta_create(array $order): array {
    $c = carrier_cfg('pochta');
    $d = (array)($order['delivery_info'] ?? []);
    $index = preg_replace('/\D/', '', (string)($d['index'] ?? ''));
    if (strlen($index) !== 6) return ['ok' => false, 'error' => 'В заказе нет индекса получателя'];
    $from = preg_replace('/\D/', '', (string)($c['from_index'] ?? sender_cfg()['index'] ?? ''));
    if (strlen($from) !== 6) return ['ok' => false, 'error' => 'В настройках Почты не указан индекс отделения, где вы сдаёте посылки'];
    $full = trim($index . ', ' . ($d['city'] ?? '') . ', ' . ($d['address'] ?? ''), ', ');
    $a = pochta_clean_address($full) ?? [];
    $n = split_name((string)$order['customer']['name']);
    $dims = parcel_dims($order);
    $body = [[
        'address-type-to' => 'DEFAULT',
        'given-name' => $n['first'], 'surname' => $n['last'], 'recipient-name' => $n['full'],
        'index-to' => (int)$index,
        'region-to' => (string)($a['region'] ?? ($d['city'] ?? '')),
        'place-to' => (string)($a['place'] ?? ($d['city'] ?? '')),
        'street-to' => (string)($a['street'] ?? ($d['address'] ?? '')),
        'house-to' => (string)($a['house'] ?? ''),
        'room-to' => (string)($a['room'] ?? ''),
        'mail-category' => 'ORDINARY',
        'mail-direct' => 643,
        'mail-type' => (string)($c['mail_type'] ?? 'POSTAL_PARCEL'),
        'mass' => $dims['weight'],
        'dimension' => ['length' => $dims['length'], 'width' => $dims['width'], 'height' => $dims['height']],
        'order-num' => (string)$order['id'],
        'postoffice-code' => $from,
        'tel-address' => (int)phone_digits((string)$order['customer']['phone']),
        'fragile' => true,
        'transport-type' => 'SURFACE',
    ]];
    $r = pochta_call('PUT', '/1.0/user/backlog', ['json' => $body]);
    $id = $r['data']['result-ids'][0] ?? null;
    if (!$id) {
        $err = $r['data']['errors'][0]['error-codes'][0]['description'] ?? '';
        return ['ok' => false, 'error' => $err !== '' ? 'Почта: ' . $err : http_error_text($r)];
    }
    // Переносим в партию — так Почта присваивает трек-номер (ШПИ)
    pochta_call('POST', '/1.0/user/shipment', ['json' => [$id]]);
    $track = '';
    $s = pochta_call('GET', '/1.0/shipment/search', ['query' => ['query' => (string)$order['id']]]);
    foreach ((array)$s['data'] as $row) {
        if ((string)($row['id'] ?? '') === (string)$id && !empty($row['barcode'])) $track = (string)$row['barcode'];
    }
    if ($track === '') {
        $b = pochta_call('GET', '/1.0/backlog/' . $id);
        $track = (string)($b['data']['barcode'] ?? '');
    }
    return ['ok' => true, 'ext_id' => (string)$id, 'track' => $track, 'track_url' => $track ? 'https://www.pochta.ru/tracking?barcode=' . $track : ''];
}

/** У Почты статусы доставки отдаёт отдельный сервис отслеживания — показываем ссылку */
function pochta_status(array $order): array {
    $track = (string)($order['shipment']['track'] ?? '');
    if ($track === '' && !empty($order['shipment']['ext_id'])) {
        $s = pochta_call('GET', '/1.0/shipment/search', ['query' => ['query' => (string)$order['id']]]);
        foreach ((array)$s['data'] as $row) if (!empty($row['barcode'])) $track = (string)$row['barcode'];
    }
    return ['ok' => true, 'track' => $track, 'code' => '', 'text' => $track ? 'Отслеживание на pochta.ru' : 'Ожидает присвоения трек-номера', 'accepted' => false, 'delivered' => false, 'cancelled' => false, 'returned' => false, 'manual' => true];
}

function pochta_label(array $order): array {
    $id = (string)($order['shipment']['ext_id'] ?? '');
    $r = pochta_call('GET', '/1.0/forms/' . $id . '/f7pdf', ['raw' => true, 'accept' => 'application/pdf']);
    if ($r['code'] === 200 && str_starts_with($r['body'], '%PDF')) return ['ok' => true, 'pdf' => $r['body']];
    return ['ok' => false, 'error' => 'Почта не отдала ярлык: ' . http_error_text($r)];
}

function pochta_cancel(array $order): array {
    $id = (string)($order['shipment']['ext_id'] ?? '');
    $r = pochta_call('DELETE', '/1.0/shipment', ['json' => [(int)$id]]);
    if ($r['code'] >= 300) $r = pochta_call('DELETE', '/1.0/backlog', ['json' => [(int)$id]]);
    return $r['code'] < 300 ? ['ok' => true] : ['ok' => false, 'error' => http_error_text($r)];
}
