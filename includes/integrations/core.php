<?php
/**
 * Интеграции: общие функции (HTTP, кэш, журнал, настройки оплаты и доставки).
 * Ключи хранятся в data/site_config.json → pay / delivery и меняются в админке:
 * Настройки → Оплата и доставка.
 */

define('INTEG_CACHE_DIR', DATA_DIR . '/cache');
define('INTEG_LOG_FILE', DATA_DIR . '/integrations.log');

/** Службы доставки: ключ → название */
const CARRIERS = [
    'cdek'     => 'СДЭК',
    'pochta'   => 'Почта России',
    'yandex'   => 'Яндекс Доставка',
    'ozon'     => 'Ozon Доставка',
    'fivepost' => '5Post',
];

function pay_cfg(): array {
    return (array)(get_site_config()['pay'] ?? []);
}

function delivery_cfg(): array {
    return (array)(get_site_config()['delivery'] ?? []);
}

/** Настройки одной службы доставки */
function carrier_cfg(string $c): array {
    return (array)(delivery_cfg()['carriers'][$c] ?? []);
}

function carrier_enabled(string $c): bool {
    return !empty(carrier_cfg($c)['enabled']);
}

/** Службы, которые показываются покупателю */
function enabled_carriers(): array {
    $out = [];
    foreach (CARRIERS as $k => $name) {
        if (carrier_enabled($k)) $out[$k] = $name;
    }
    return $out;
}

function tbank_enabled(): bool {
    $t = (array)(pay_cfg()['tbank'] ?? []);
    return !empty($t['enabled']) && !empty($t['terminal']) && !empty($t['password']);
}

/** Данные отправителя (магазина) */
function sender_cfg(): array {
    $s = (array)(delivery_cfg()['sender'] ?? []);
    $legal = (array)(get_site_config()['legal'] ?? []);
    $contacts = (array)(get_site_config()['contacts'] ?? []);
    return $s + [
        'name' => '', 'company' => (string)($legal['entity'] ?? 'Perfume Space'),
        'phone' => (string)($contacts['phone'] ?? ''), 'email' => (string)($contacts['email'] ?? ''),
        'city' => '', 'address' => '', 'index' => '', 'inn' => (string)($legal['inn'] ?? ''),
    ];
}

/** Вес и размеры посылки по заказу (граммы, сантиметры) */
function parcel_dims(array $order): array {
    $p = (array)(delivery_cfg()['package'] ?? []);
    $per_item = max(1, (int)($p['item_weight'] ?? 60));
    $base = max(0, (int)($p['base_weight'] ?? 150));
    $qty = 0;
    foreach ((array)($order['items'] ?? []) as $it) $qty += (int)($it['qty'] ?? 1);
    $qty += (int)($order['gift_count'] ?? 0);
    return [
        'weight' => $base + $per_item * max(1, $qty),
        'length' => max(1, (int)($p['length'] ?? 20)),
        'width'  => max(1, (int)($p['width'] ?? 15)),
        'height' => max(1, (int)($p['height'] ?? 10)),
    ];
}

/** Журнал обращений к API (последние ~400 КБ) */
function integ_log(string $svc, string $msg): void {
    $line = date('Y-m-d H:i:s') . " [$svc] " . preg_replace('/\s+/', ' ', mb_substr($msg, 0, 1500)) . "\n";
    if (is_file(INTEG_LOG_FILE) && filesize(INTEG_LOG_FILE) > 400000) {
        $old = (string)file_get_contents(INTEG_LOG_FILE);
        file_put_contents(INTEG_LOG_FILE, substr($old, -200000));
    }
    @file_put_contents(INTEG_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}

/**
 * HTTP-запрос. $o: json (массив → тело JSON), form (массив → x-www-form-urlencoded),
 * body (строка), headers (массив строк), query (массив), timeout, raw (не разбирать JSON).
 * Возвращает ['code' => int, 'data' => array|null, 'body' => string, 'error' => string, 'type' => content-type].
 */
function http_call(string $method, string $url, array $o = []): array {
    if (!empty($o['query'])) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($o['query']);
    $headers = (array)($o['headers'] ?? []);
    $body = null;
    if (array_key_exists('json', $o)) {
        $body = json_encode($o['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json';
    } elseif (array_key_exists('form', $o)) {
        $body = http_build_query((array)$o['form']);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    } elseif (isset($o['body'])) {
        $body = (string)$o['body'];
    }
    $headers[] = 'Accept: ' . ($o['accept'] ?? 'application/json');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => (int)($o['timeout'] ?? 25),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HEADER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => 'PerfumeSpace/1.0',
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $resp = curl_exec($ch);
    $err = $resp === false ? curl_error($ch) : '';
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    $resp = (string)$resp;
    $data = empty($o['raw']) ? json_decode($resp, true) : null;
    return ['code' => $code, 'data' => is_array($data) ? $data : null, 'body' => $resp, 'error' => $err, 'type' => $type];
}

/** Короткий текст ошибки из ответа API */
function http_error_text(array $r): string {
    if ($r['code'] === -1) return $r['error'];
    if ($r['error'] !== '') return 'нет связи: ' . $r['error'];
    $d = $r['data'];
    if (is_array($d)) {
        foreach (['message', 'Message', 'error_description', 'desc', 'error', 'detail', 'Details', 'title'] as $k) {
            if (!empty($d[$k]) && is_string($d[$k])) return 'HTTP ' . $r['code'] . ': ' . $d[$k];
        }
        if (!empty($d['requests'][0]['errors'][0]['message'])) return $d['requests'][0]['errors'][0]['message'];
        if (!empty($d['errors'][0]['message'])) return 'HTTP ' . $r['code'] . ': ' . $d['errors'][0]['message'];
        if (!empty($d['errors']) && is_array($d['errors'])) return 'HTTP ' . $r['code'] . ': ' . mb_substr(json_encode($d['errors'], JSON_UNESCAPED_UNICODE), 0, 300);
    }
    return 'HTTP ' . $r['code'] . ': ' . mb_substr(strip_tags($r['body']), 0, 200);
}

/** Файловый кэш */
function cache_get(string $key, int $ttl) {
    $f = INTEG_CACHE_DIR . '/' . preg_replace('/[^a-z0-9_.-]/i', '_', $key) . '.json';
    if (!is_file($f) || filemtime($f) < time() - $ttl) return null;
    $d = json_decode((string)file_get_contents($f), true);
    return $d === null ? null : $d;
}

function cache_set(string $key, $value): void {
    if (!is_dir(INTEG_CACHE_DIR)) @mkdir(INTEG_CACHE_DIR, 0775, true);
    $f = INTEG_CACHE_DIR . '/' . preg_replace('/[^a-z0-9_.-]/i', '_', $key) . '.json';
    @file_put_contents($f, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** Атомарно изменить заказ по номеру */
function order_update(string $id, callable $fn): ?array {
    $fp = fopen(ORDERS_FILE, 'c+');
    if (!$fp) return null;
    flock($fp, LOCK_EX);
    $orders = json_decode((string)stream_get_contents($fp), true) ?: [];
    $result = null;
    foreach ($orders as &$o) {
        if (($o['id'] ?? '') === $id) {
            $fn($o);
            $result = $o;
            break;
        }
    }
    unset($o);
    if ($result !== null) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode(array_values($orders), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}

function order_find(string $id): ?array {
    foreach (get_orders() as $o) if (($o['id'] ?? '') === $id) return $o;
    return null;
}

/** Запись в историю заказа */
function order_history_add(array &$o, string $text): void {
    $o['history'][] = ['at' => date('d.m.Y H:i'), 'text' => $text];
}

/** Нормализация телефона: 79991234567 */
function phone_digits(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone);
    if (strlen($d) === 11 && $d[0] === '8') $d = '7' . substr($d, 1);
    if (strlen($d) === 10) $d = '7' . $d;
    return $d;
}

/** Разбить «Фамилия Имя Отчество» / «Имя Фамилия» */
function split_name(string $name): array {
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    if (count($parts) >= 2) return ['first' => $parts[1] ?? $parts[0], 'last' => $parts[0], 'full' => trim($name)];
    return ['first' => $parts[0] ?? 'Покупатель', 'last' => $parts[0] ?? 'Покупатель', 'full' => trim($name)];
}

/** Нормализованный пункт выдачи для фронта */
function point_row(string $id, string $name, string $address, $lat, $lng, string $hours = '', string $type = ''): array {
    return ['id' => $id, 'name' => $name, 'address' => $address, 'lat' => (float)$lat, 'lng' => (float)$lng, 'hours' => $hours, 'type' => $type];
}

/** Сокращение рабочего времени: [[day 1..7, '10:00', '20:00']] → «Пн–Пт 10:00–20:00, Сб–Вс 10:00–16:00» */
function hours_compact(array $rows): string {
    $names = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
    $by = [];
    foreach ($rows as [$d, $from, $to]) $by[(int)$d] = substr($from, 0, 5) . '–' . substr($to, 0, 5);
    ksort($by);
    $out = [];
    $start = null; $prev = null; $val = null;
    foreach ($by + [99 => null] as $d => $v) {
        if ($start !== null && ($v !== $val || $d !== $prev + 1)) {
            $out[] = ($start === $prev ? $names[$start] : $names[$start] . '–' . $names[$prev]) . ' ' . $val;
            $start = null;
        }
        if ($v !== null && $start === null) { $start = $d; $val = $v; }
        $prev = $d;
    }
    $s = implode(', ', $out);
    return $s === 'Пн–Вс 00:00–23:59' || $s === 'Пн–Вс 00:00–00:00' ? 'Круглосуточно' : $s;
}

/** Загрузка модулей служб */
require_once __DIR__ . '/tbank.php';
require_once __DIR__ . '/cdek.php';
require_once __DIR__ . '/pochta.php';
require_once __DIR__ . '/yandex.php';
require_once __DIR__ . '/ozon.php';
require_once __DIR__ . '/fivepost.php';
require_once __DIR__ . '/shipping.php';
