<?php
/**
 * Интернет-эквайринг Т-Банка (API v2).
 * Ключи: Настройки → Оплата и доставка → Т-Банк (Terminal key и пароль терминала).
 */

const TBANK_API = 'https://securepay.tinkoff.ru/v2/';

const TBANK_STATUSES = [
    'NEW' => 'Ссылка создана', 'FORM_SHOWED' => 'Покупатель открыл форму оплаты', 'AUTHORIZING' => 'Проверка платежа',
    'AUTHORIZED' => 'Деньги заблокированы', 'CONFIRMING' => 'Подтверждение', 'CONFIRMED' => 'Оплачено',
    'REJECTED' => 'Платёж отклонён', 'CANCELED' => 'Платёж отменён', 'REVERSED' => 'Платёж отменён',
    'PARTIAL_REFUNDED' => 'Частичный возврат', 'REFUNDED' => 'Возврат', 'DEADLINE_EXPIRED' => 'Ссылка истекла',
    'AUTH_FAIL' => 'Ошибка оплаты', '3DS_CHECKING' => 'Проверка 3-D Secure',
];

function tbank_cfg(): array {
    return (array)(pay_cfg()['tbank'] ?? []);
}

/** Подпись запроса: значения корневых полей + Password, отсортированные по ключу, SHA-256 */
function tbank_token(array $params, string $password): string {
    $p = [];
    foreach ($params as $k => $v) {
        if ($k === 'Token' || is_array($v)) continue;
        $p[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string)$v;
    }
    $p['Password'] = $password;
    ksort($p);
    return hash('sha256', implode('', $p));
}

function tbank_call(string $method, array $params): array {
    $c = tbank_cfg();
    $params = ['TerminalKey' => (string)($c['terminal'] ?? '')] + $params;
    $params['Token'] = tbank_token($params, (string)($c['password'] ?? ''));
    $r = http_call('POST', TBANK_API . $method, ['json' => $params, 'timeout' => 30]);
    $d = $r['data'] ?? [];
    $ok = $r['code'] === 200 && !empty($d['Success']);
    if (!$ok) integ_log('tbank', "$method: " . ($r['error'] ?: ($r['code'] . ' ' . mb_substr($r['body'], 0, 400))));
    $err = $ok ? '' : ($r['error'] !== '' ? 'нет связи с Т-Банком: ' . $r['error']
        : trim(($d['Message'] ?? 'Ошибка') . (!empty($d['Details']) ? ': ' . $d['Details'] : '') . (isset($d['ErrorCode']) ? ' (код ' . $d['ErrorCode'] . ')' : '')));
    return ['ok' => $ok, 'data' => $d, 'error' => $err];
}

/** Позиции чека: скидки распределяются по позициям, сумма = к оплате */
function tbank_receipt(array $order, int $amount_kop): array {
    $c = tbank_cfg();
    $tax = (string)($c['receipt_vat'] ?? 'none');
    $lines = [];
    $sum = 0;
    foreach ((array)$order['items'] as $it) {
        $line = (int)$it['price'] * (int)$it['qty'] * 100;
        // Название в чеке: «Атомайзер Tom Ford Lost Cherry 5 мл»
        $prefix = trim((string)($c['receipt_prefix'] ?? 'Атомайзер'));
        $lines[] = ['name' => mb_substr(trim($prefix . ' ' . $it['name'] . ' ' . $it['volume'] . ' мл'), 0, 128), 'qty' => (int)$it['qty'], 'amount' => $line];
        $sum += $line;
    }
    // Пропорционально уменьшаем позиции до суммы к оплате, остаток копеек — на последнюю
    $left = $amount_kop;
    $items = [];
    foreach ($lines as $i => $l) {
        $a = $i === count($lines) - 1 ? $left : (int)floor($l['amount'] * $amount_kop / max(1, $sum));
        $left -= $a;
        // Цена × количество должна точно давать сумму: остаток копеек — отдельной строкой в 1 шт.
        $q = max(1, $l['qty']);
        $unit = intdiv($a, $q);
        $rem = $a - $unit * $q;
        $row = fn($qty, $price) => ['Name' => $l['name'], 'Quantity' => $qty, 'Price' => $price, 'Amount' => $qty * $price,
            'Tax' => $tax, 'PaymentMethod' => 'full_prepayment', 'PaymentObject' => 'commodity'];
        if ($rem === 0) $items[] = $row($q, $unit);
        else {
            if ($q > 1) $items[] = $row($q - 1, $unit);
            $items[] = $row(1, $unit + $rem);
        }
    }
    $r = ['Items' => $items, 'Taxation' => (string)($c['receipt_taxation'] ?? 'usn_income')];
    $email = (string)($order['customer']['email'] ?? '');
    $phone = phone_digits((string)($order['customer']['phone'] ?? ''));
    if ($email !== '') $r['Email'] = $email;
    if ($phone !== '') $r['Phone'] = '+' . $phone;
    return $r;
}

/**
 * Создать ссылку на оплату заказа. Возвращает ['ok', 'url', 'payment_id', 'error'].
 * Повторный вызов для того же заказа отдаёт действующую ссылку.
 */
function tbank_create_payment(string $order_id, bool $force_new = false): array {
    if (!tbank_enabled()) return ['ok' => false, 'error' => 'Оплата Т-Банком не настроена'];
    $order = order_find($order_id);
    if (!$order) return ['ok' => false, 'error' => 'Заказ не найден'];
    if (order_status($order) === 'paid' || ($order['payment_info']['status'] ?? '') === 'CONFIRMED') return ['ok' => false, 'error' => 'Заказ уже оплачен'];
    $pi = (array)($order['payment_info'] ?? []);
    if (!$force_new && !empty($pi['url']) && in_array($pi['status'] ?? '', ['NEW', 'FORM_SHOWED'], true) && (int)($pi['expires'] ?? 0) > time() + 600) {
        return ['ok' => true, 'url' => $pi['url'], 'payment_id' => $pi['payment_id']];
    }
    $amount = (int)$order['total'] * 100;
    if ($amount <= 0) return ['ok' => false, 'error' => 'Сумма заказа 0 ₽'];
    $site = site_url_base();
    $attempt = (int)($pi['attempt'] ?? 0) + 1;
    $ttl = 72 * 3600;
    $params = [
        'Amount' => $amount,
        'OrderId' => $order_id . ($attempt > 1 ? '-' . $attempt : ''),
        'Description' => 'Заказ ' . $order_id . ' в Perfume Space',
        'SuccessURL' => $site . '/?payment=success&order=' . rawurlencode($order_id),
        'FailURL' => $site . '/?payment=fail&order=' . rawurlencode($order_id),
        'NotificationURL' => $site . '/pay-notify.php',
        'RedirectDueDate' => gmdate('Y-m-d\TH:i:s\Z', time() + $ttl),
        'DATA' => array_filter(['Email' => (string)($order['customer']['email'] ?? ''), 'Phone' => '+' . phone_digits((string)($order['customer']['phone'] ?? ''))]),
    ];
    if (!array_key_exists('receipt', tbank_cfg()) || !empty(tbank_cfg()['receipt'])) $params['Receipt'] = tbank_receipt($order, $amount);
    $r = tbank_call('Init', $params);
    if (!$r['ok'] && (string)($r['data']['ErrorCode'] ?? '') === '309' && empty($params['Receipt'])) {
        return ['ok' => false, 'error' => 'Терминал требует чек: включите «Передавать состав заказа для чека» в Настройки → Оплата и доставка'];
    }
    if (!$r['ok']) return ['ok' => false, 'error' => $r['error']];
    $d = $r['data'];
    order_update($order_id, function (&$o) use ($d, $attempt, $ttl) {
        $o['payment_info'] = [
            'provider' => 'tbank', 'payment_id' => (string)$d['PaymentId'], 'url' => (string)$d['PaymentURL'],
            'status' => (string)($d['Status'] ?? 'NEW'), 'attempt' => $attempt, 'created' => time(), 'expires' => time() + $ttl,
        ];
        order_history_add($o, 'Создана ссылка на оплату Т-Банка');
    });
    return ['ok' => true, 'url' => (string)$d['PaymentURL'], 'payment_id' => (string)$d['PaymentId']];
}

/** Применить статус платежа к заказу (из уведомления или проверки) */
function tbank_apply_status(string $order_id, string $payment_id, string $status, int $amount_kop = 0): void {
    $became_paid = false;
    $o2 = order_update($order_id, function (&$o) use ($payment_id, $status, $amount_kop, &$became_paid) {
        $pi = (array)($o['payment_info'] ?? []);
        if (($pi['payment_id'] ?? '') !== '' && $pi['payment_id'] !== $payment_id && $status !== 'CONFIRMED') return;
        $prev = $pi['status'] ?? '';
        $pi['payment_id'] = $payment_id;
        $pi['status'] = $status;
        $pi['provider'] = 'tbank';
        if ($status === 'CONFIRMED') {
            if ($prev !== 'CONFIRMED') {
                $pi['paid_at'] = date('d.m.Y H:i');
                $pi['paid_amount'] = $amount_kop ? intdiv($amount_kop, 100) : (int)$o['total'];
                order_history_add($o, 'Оплачено онлайн через Т-Банк: ' . format_price($pi['paid_amount']));
                if (in_array(order_status($o), ['new', 'confirmed'], true)) $o['status'] = 'paid';
                $became_paid = true;
            }
        } elseif ($prev !== $status && in_array($status, ['REJECTED', 'CANCELED', 'REVERSED', 'REFUNDED', 'PARTIAL_REFUNDED', 'DEADLINE_EXPIRED'], true)) {
            order_history_add($o, 'Т-Банк: ' . (TBANK_STATUSES[$status] ?? $status));
        }
        $o['payment_info'] = $pi;
    });
    if ($became_paid && $o2) {
        $cfg = get_site_config();
        $entry = $o2;
        $entry['comment'] = 'ОПЛАЧЕН ОНЛАЙН (Т-Банк). ' . ($o2['comment'] ?? '');
        send_lead_notifications($entry, $cfg);
    }
}

/** Проверить платёж вручную (кнопка в админке) */
function tbank_check(string $order_id): array {
    $o = order_find($order_id);
    $pid = (string)($o['payment_info']['payment_id'] ?? '');
    if ($pid === '') return ['ok' => false, 'error' => 'По заказу не создавалась ссылка на оплату'];
    $r = tbank_call('GetState', ['PaymentId' => $pid]);
    if (!$r['ok']) return ['ok' => false, 'error' => $r['error']];
    $st = (string)($r['data']['Status'] ?? '');
    tbank_apply_status($order_id, $pid, $st, (int)($r['data']['Amount'] ?? 0));
    return ['ok' => true, 'status' => $st, 'text' => TBANK_STATUSES[$st] ?? $st];
}

/** Отменить неоплаченную ссылку / вернуть оплату полностью */
function tbank_cancel(string $order_id): array {
    $o = order_find($order_id);
    $pid = (string)($o['payment_info']['payment_id'] ?? '');
    if ($pid === '') return ['ok' => false, 'error' => 'Платежа по заказу нет'];
    $r = tbank_call('Cancel', ['PaymentId' => $pid]);
    if (!$r['ok']) return ['ok' => false, 'error' => $r['error']];
    $st = (string)($r['data']['Status'] ?? 'CANCELED');
    order_update($order_id, function (&$o) use ($st) {
        $o['payment_info']['status'] = $st;
        $o['payment_info']['url'] = '';
        order_history_add($o, $st === 'REFUNDED' ? 'Деньги возвращены покупателю (Т-Банк)' : 'Ссылка на оплату отменена');
    });
    return ['ok' => true, 'status' => $st];
}

/** Проверка ключей: создаём платёж на 1 ₽ и сразу отменяем его (деньги не списываются) */
function tbank_test(): array {
    $c = tbank_cfg();
    if (empty($c['terminal']) || empty($c['password'])) return ['ok' => false, 'error' => 'Не заполнены Terminal key и пароль'];
    $params = ['Amount' => 100, 'OrderId' => 'TEST-' . time(), 'Description' => 'Проверка подключения'];
    $with_receipt = !array_key_exists('receipt', $c) || !empty($c['receipt']);
    if ($with_receipt) {
        // Пробный чек на 1 ₽ — терминалы с Т-Чеком без чека платёж не принимают
        $s = sender_cfg();
        $contacts = (array)(get_site_config()['contacts'] ?? []);
        $email = (string)($s['email'] ?: ($contacts['email'] ?? ''));
        $fake = ['items' => [['name' => 'Проверка подключения', 'volume' => '5', 'price' => 1, 'qty' => 1]],
            'customer' => ['email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '', 'phone' => (string)($s['phone'] ?: ($contacts['phone'] ?? ''))]];
        // Чеку нужен e-mail или телефон: если в настройках их нет, подставляем служебный телефон
        if ($fake['customer']['email'] === '' && strlen(phone_digits($fake['customer']['phone'])) !== 11) $fake['customer']['phone'] = '79990000000';
        $params['Receipt'] = tbank_receipt($fake, 100);
    }
    $r = tbank_call('Init', $params);
    if (!$r['ok']) {
        if ((string)($r['data']['ErrorCode'] ?? '') === '309' && !$with_receipt) {
            return ['ok' => false, 'error' => 'Терминал требует чек (подключён Т-Чек) — включите галочку «Передавать состав заказа для чека» и сохраните'];
        }
        return ['ok' => false, 'error' => $r['error']];
    }
    tbank_call('Cancel', ['PaymentId' => (string)$r['data']['PaymentId']]);
    $demo = str_ends_with((string)$c['terminal'], 'DEMO');
    return ['ok' => true, 'text' => 'Ключи верные, тестовый платёж на 1 ₽' . ($with_receipt ? ' с чеком' : '') . ' создан и сразу отменён (деньги не списывались)' . ($demo ? ', тестовый терминал DEMO' : ', боевой терминал')];
}

/** Адрес сайта для ссылок возврата и уведомлений */
function site_url_base(): string {
    $d = (string)(get_site_config()['domain'] ?? '');
    if ($d !== '') return rtrim($d, '/');
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'perfume-space.ru');
}
