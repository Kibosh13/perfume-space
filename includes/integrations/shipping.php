<?php
/**
 * Общая логика отправлений: выбор пунктов, создание, статусы, ярлыки — для всех служб.
 */

function carrier_fn(string $carrier, string $fn): ?string {
    if (!isset(CARRIERS[$carrier])) return null;
    $name = $carrier . '_' . $fn;
    return function_exists($name) ? $name : null;
}

/** Пункты выдачи службы в городе (для оформления заказа) */
function delivery_points(string $carrier, string $city, bool $dropoff = false): array {
    $city = trim(preg_replace('/\s+/u', ' ', $city));
    if (mb_strlen($city) < 2) return ['ok' => false, 'error' => 'Укажите город'];
    if (!carrier_enabled($carrier) && !$dropoff) return ['ok' => false, 'error' => 'Служба недоступна'];
    if ($carrier === 'pochta') return ['ok' => true, 'points' => [], 'post' => true];
    $fn = carrier_fn($carrier, 'points');
    if (!$fn) return ['ok' => false, 'error' => 'Служба недоступна'];
    $r = $dropoff ? $fn($city, true) : $fn($city);
    if ($r['ok']) $r['points'] = array_values(array_filter($r['points'], fn($p) => $p['id'] !== ''));
    return $r;
}

/** Создать отправление в службе по заказу */
function shipment_create(string $order_id): array {
    $o = order_find($order_id);
    if (!$o) return ['ok' => false, 'error' => 'Заказ не найден'];
    $carrier = (string)($o['delivery_info']['carrier'] ?? '');
    if (!$carrier) return ['ok' => false, 'error' => 'В заказе не выбрана служба доставки из списка подключённых — выберите её в блоке «Доставка»'];
    if (!empty($o['shipment']['ext_id']) && empty($o['shipment']['cancelled'])) return ['ok' => false, 'error' => 'Отправление уже создано'];
    $fn = carrier_fn($carrier, 'create');
    $r = $fn($o);
    if (!$r['ok']) {
        integ_log($carrier, 'create ' . $order_id . ': ' . $r['error']);
        return $r;
    }
    order_update($order_id, function (&$x) use ($r, $carrier) {
        $x['shipment'] = [
            'carrier' => $carrier, 'ext_id' => (string)$r['ext_id'], 'track' => (string)($r['track'] ?? ''), 'track_url' => (string)($r['track_url'] ?? ''),
            'posting_id' => (string)($r['posting_id'] ?? ''), 'created_at' => date('d.m.Y H:i'), 'updated' => time(), 'text' => 'Отправление создано', 'code' => '',
        ];
        if (!empty($r['track'])) $x['track'] = (string)$r['track'];
        order_history_add($x, 'Создано отправление ' . CARRIERS[$carrier] . (!empty($r['track']) ? ', трек-номер ' . $r['track'] : ''));
    });
    return $r;
}

/** Обновить статус отправления; переводит заказ в «Отправлен» / «Завершён» */
function shipment_refresh(string $order_id): array {
    $o = order_find($order_id);
    $sh = (array)($o['shipment'] ?? []);
    if (!$o || empty($sh['ext_id'])) return ['ok' => false, 'error' => 'Отправление не создано'];
    $fn = carrier_fn((string)$sh['carrier'], 'status');
    $r = $fn($o);
    if (!$r['ok']) {
        order_update($order_id, function (&$x) { $x['shipment']['updated'] = time(); });
        return $r;
    }
    order_update($order_id, function (&$x) use ($r) {
        $sh = &$x['shipment'];
        $changed = ($sh['code'] ?? '') !== ($r['code'] ?? '') || ($sh['text'] ?? '') !== ($r['text'] ?? '');
        $sh['code'] = (string)($r['code'] ?? '');
        $sh['text'] = (string)($r['text'] ?? '');
        $sh['updated'] = time();
        if (!empty($r['track']) && empty($sh['track'])) { $sh['track'] = (string)$r['track']; $x['track'] = (string)$r['track']; }
        if (!empty($r['track_url'])) $sh['track_url'] = (string)$r['track_url'];
        if (!empty($r['manual'])) $sh['manual'] = true;
        if ($changed && $sh['text'] !== '') order_history_add($x, CARRIERS[$sh['carrier']] . ': ' . $sh['text']);
        $st = order_status($x);
        if (!empty($r['delivered']) && $st !== 'completed' && $st !== 'cancelled') {
            $x['status'] = 'completed';
            order_history_add($x, 'Статус: Завершён (заказ получен)');
        } elseif (!empty($r['accepted']) && in_array($st, ['new', 'confirmed', 'paid'], true)) {
            $x['status'] = 'shipped';
            order_history_add($x, 'Статус: Отправлен');
        }
        unset($sh);
    });
    return $r;
}

function shipment_label(string $order_id): array {
    $o = order_find($order_id);
    if (!$o || empty($o['shipment']['ext_id'])) return ['ok' => false, 'error' => 'Отправление не создано'];
    $fn = carrier_fn((string)$o['shipment']['carrier'], 'label');
    return $fn($o);
}

function shipment_cancel(string $order_id): array {
    $o = order_find($order_id);
    if (!$o || empty($o['shipment']['ext_id'])) return ['ok' => false, 'error' => 'Отправление не создано'];
    $fn = carrier_fn((string)$o['shipment']['carrier'], 'cancel');
    $r = $fn($o);
    if ($r['ok']) {
        order_update($order_id, function (&$x) {
            order_history_add($x, 'Отправление ' . CARRIERS[$x['shipment']['carrier']] . ' отменено');
            $x['shipment_cancelled'][] = $x['shipment'];
            unset($x['shipment']);
            $x['track'] = '';
        });
    }
    return $r;
}

/** Фоновое обновление статусов: не чаще раза в час на заказ, не больше $limit за вызов */
function shipments_auto_refresh(int $limit = 3, array $only_ids = []): int {
    $n = 0;
    foreach (get_orders() as $o) {
        if ($n >= $limit) break;
        if (empty($o['shipment']['ext_id']) || !empty($o['shipment']['manual'])) continue;
        if ($only_ids && !in_array($o['id'], $only_ids, true)) continue;
        if (in_array(order_status($o), ['completed', 'cancelled'], true)) continue;
        if ((int)($o['shipment']['updated'] ?? 0) > time() - 3600) continue;
        shipment_refresh((string)$o['id']);
        $n++;
    }
    return $n;
}

/** Для покупателя: служба, пункт, статус */
function public_delivery(array $o): array {
    $d = (array)($o['delivery_info'] ?? []);
    $sh = (array)($o['shipment'] ?? []);
    return array_filter([
        'carrier' => $d['carrier'] ?? '', 'point' => trim(($d['point_name'] ?? '') . ', ' . ($d['address'] ?? ''), ', '),
        'ship_text' => $sh['text'] ?? '', 'track_url' => $sh['track_url'] ?? '',
    ]);
}
