<?php
/**
 * Уведомления Т-Банка об оплате (NotificationURL). Т-Банк шлёт JSON при каждом
 * изменении статуса платежа и ждёт в ответ «OK». Работает и когда сайт закрыт.
 */
require_once __DIR__ . '/includes/functions.php';

$raw = (string)file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) $in = $_POST;
header('Content-Type: text/plain; charset=UTF-8');

$c = tbank_cfg();
if (empty($c['terminal']) || empty($c['password']) || ($in['TerminalKey'] ?? '') !== $c['terminal']) {
    http_response_code(400);
    integ_log('tbank', 'notify: чужой или пустой терминал');
    exit('ERROR');
}
// Подпись: все поля, кроме Token и вложенных, + пароль
if (!hash_equals(tbank_token($in, (string)$c['password']), (string)($in['Token'] ?? ''))) {
    http_response_code(400);
    integ_log('tbank', 'notify: неверная подпись ' . mb_substr($raw, 0, 300));
    exit('ERROR');
}

$tb_order = (string)($in['OrderId'] ?? '');
// Повторная ссылка имеет суффикс попытки: PS-261208-0001-2 → PS-261208-0001
$order_id = order_find($tb_order) ? $tb_order : preg_replace('/-\d{1,2}$/', '', $tb_order);
if (order_find($order_id)) {
    tbank_apply_status($order_id, (string)($in['PaymentId'] ?? ''), (string)($in['Status'] ?? ''), (int)($in['Amount'] ?? 0));
}
integ_log('tbank', 'notify ' . $tb_order . ': ' . ($in['Status'] ?? '') . (empty($in['Success']) ? ' (ошибка ' . ($in['ErrorCode'] ?? '') . ')' : ''));
echo 'OK';
