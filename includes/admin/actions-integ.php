<?php
/**
 * Админка: оплата и доставка — сохранение ключей, проверка подключений,
 * ссылки на оплату, отправления. Ожидает $act, $config, $flash.
 */

const INTEG_SECRETS = ['pay.tbank.password', 'delivery.carriers.cdek.password', 'delivery.carriers.pochta.token', 'delivery.carriers.pochta.password',
    'delivery.carriers.yandex.token', 'delivery.carriers.ozon.client_secret', 'delivery.carriers.fivepost.api_key'];

if ($act === 'save_shipping') {
    $clean = function ($v) use (&$clean) {
        if (is_array($v)) return array_map($clean, $v);
        return mb_substr(trim((string)$v), 0, 500);
    };
    $pay = $clean((array)($_POST['pay'] ?? []));
    $del = $clean((array)($_POST['delivery'] ?? []));
    // Флажки: не отмеченный = выключен
    $pay['tbank']['enabled'] = !empty($pay['tbank']['enabled']);
    $pay['tbank']['receipt'] = !empty($pay['tbank']['receipt']);
    foreach (array_keys(CARRIERS) as $k) {
        $del['carriers'][$k]['enabled'] = !empty($del['carriers'][$k]['enabled']);
        if ($k === 'cdek') $del['carriers'][$k]['test'] = !empty($del['carriers'][$k]['test']);
    }
    $new = ['pay' => array_replace_recursive((array)($config['pay'] ?? []), $pay), 'delivery' => array_replace_recursive((array)($config['delivery'] ?? []), $del)];
    // Пустое поле секрета = оставить сохранённый
    $get = fn(array $a, array $keys) => array_reduce($keys, fn($c, $k) => is_array($c) ? ($c[$k] ?? null) : null, $a);
    foreach (INTEG_SECRETS as $path) {
        $keys = explode('.', $path);
        $root = array_shift($keys);
        if ((string)$get($root === 'pay' ? $pay : $del, $keys) !== '') continue;
        $ref = &$new[$root];
        foreach ($keys as $k) { if (!is_array($ref)) $ref = []; $ref = &$ref[$k]; }
        $ref = (string)($get((array)($config[$root] ?? []), $keys) ?? '');
        unset($ref);
    }
    $config['pay'] = $new['pay'];
    $config['delivery'] = $new['delivery'];
    save_site_config($config);
    $on = array_keys(array_filter(CARRIERS, fn($k) => !empty($config['delivery']['carriers'][$k]['enabled']), ARRAY_FILTER_USE_KEY));
    $flash = 'Настройки оплаты и доставки сохранены. Онлайн-оплата: ' . (!empty($config['pay']['tbank']['enabled']) ? 'включена' : 'выключена')
        . '. Службы на сайте: ' . ($on ? implode(', ', array_map(fn($k) => CARRIERS[$k], $on)) : 'нет') . '.';
}

if ($act === 'integ_test') {
    $svc = (string)($_POST['svc'] ?? '');
    $fn = $svc === 'tbank' ? 'tbank_test' : (isset(CARRIERS[$svc]) ? $svc . '_test' : '');
    if ($fn && function_exists($fn)) {
        $r = $fn();
        $name = $svc === 'tbank' ? 'Т-Банк' : CARRIERS[$svc];
        $flash = $r['ok'] ? "✅ $name: " . ($r['text'] ?? 'работает') : "❌ $name: " . $r['error'];
    }
}

if ($act === 'fivepost_warehouse') {
    $w = array_map(fn($v) => mb_substr(trim((string)$v), 0, 200), (array)($_POST['wh'] ?? []));
    $r = fivepost_create_warehouse($w);
    if ($r['ok']) {
        $config['delivery']['carriers']['fivepost']['warehouse_id'] = $r['id'];
        save_site_config($config);
        $flash = '✅ Склад зарегистрирован в 5Post, ID: ' . $r['id'];
    } else {
        $flash = '❌ 5Post: ' . $r['error'];
    }
}

/* ---------- Карточка заказа ---------- */
$oid = (string)($_POST['order_id'] ?? '');

if ($act === 'pay_link') {
    $r = tbank_create_payment($oid, true);
    $flash = $r['ok'] ? 'Ссылка на оплату создана — скопируйте её в блоке «Онлайн-оплата».' : '❌ Т-Банк: ' . $r['error'];
}
if ($act === 'pay_check') {
    $r = tbank_check($oid);
    $flash = $r['ok'] ? 'Т-Банк: ' . $r['text'] : '❌ Т-Банк: ' . $r['error'];
}
if ($act === 'pay_cancel') {
    $r = tbank_cancel($oid);
    $flash = $r['ok'] ? ($r['status'] === 'REFUNDED' ? 'Деньги возвращены покупателю.' : 'Ссылка на оплату отменена.') : '❌ Т-Банк: ' . $r['error'];
}

if ($act === 'ship_save_delivery') {
    $c = (string)($_POST['carrier'] ?? '');
    $data = ['carrier' => isset(CARRIERS[$c]) ? $c : ''];
    foreach (['city', 'index', 'point_id', 'address', 'point_name', 'point_type'] as $k) $data[$k] = mb_substr(trim((string)($_POST[$k] ?? '')), 0, 250);
    $data['type'] = $c === 'pochta' ? 'post' : 'pvz';
    order_update($oid, function (&$o) use ($data) {
        $o['delivery_info'] = array_merge((array)($o['delivery_info'] ?? []), $data);
        if ($data['carrier']) $o['delivery'] = CARRIERS[$data['carrier']];
        $o['address'] = $data['carrier'] === 'pochta' ? trim($data['index'] . ', ' . $data['city'] . ', ' . $data['address'], ', ') : trim($data['city'] . ', ' . $data['point_name'] . ': ' . $data['address'], ', :');
    });
    $flash = 'Доставка сохранена.';
    if (!empty($_POST['then_create'])) {
        $r = shipment_create($oid);
        $flash = $r['ok'] ? 'Отправление создано' . (!empty($r['track']) ? ', трек-номер ' . $r['track'] : '') . '. Распечатайте ярлык.' : '❌ ' . $r['error'];
    }
}
if ($act === 'ship_refresh') {
    $r = shipment_refresh($oid);
    $flash = $r['ok'] ? 'Статус: ' . ($r['text'] ?: 'без изменений') : '❌ ' . $r['error'];
}
if ($act === 'ship_cancel') {
    $r = shipment_cancel($oid);
    $flash = $r['ok'] ? 'Отправление отменено. Можно создать заново.' : '❌ ' . $r['error'];
}
