<?php
// payment_webhook.php — Paystack server-to-server confirmation
require_once 'db.php';
require_once 'payment_gateway.php';

$cfg  = paystack_config();
$body = file_get_contents('php://input');
$sig  = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';

if ($sig === '' || !hash_equals(hash_hmac('sha512', $body, $cfg['paystack_secret_key']), $sig)) {
    http_response_code(401);
    exit('bad signature');
}

$event = json_decode($body, true);
if (!is_array($event) || ($event['event'] ?? '') !== 'charge.success') {
    http_response_code(200); exit('ignored');
}

$tx        = $event['data'] ?? [];
$reference = $tx['reference'] ?? '';
$txId      = (string)($tx['id'] ?? '');
$amount    = ((float)($tx['amount'] ?? 0)) / 100;

if ($reference === '') { http_response_code(200); exit('no ref'); }

$pp = db_get_row("SELECT * FROM pending_payments WHERE checkout_request_id = ?", [$reference]);
if (!$pp) { http_response_code(200); exit('no pending'); }

$data = json_decode($pp['order_data'], true) ?: [];
$pks  = !empty($data['order_pks']) ? $data['order_pks'] : array_filter([$data['order_pk'] ?? null]);

$now = date('Y-m-d H:i:s');
foreach ($pks as $pk) {
    $order = db_get_row("SELECT * FROM orders WHERE id = ? AND payment_verified = 0", [$pk]);
    if (!$order) continue;

    db_update('orders', [
        'payment_verified'  => 1,
        'payment_status'    => 'paid',
        'mpesa_receipt'     => $txId !== '' ? $txId : $reference,
        'mpesa_amount_paid' => $amount,
        'paid_at'           => $now,
        'status'            => 'payment_held',
    ], 'id = ? AND payment_verified = 0', [$pk]);

    if (!empty($order['product_id'])) {
        try {
            db_query("UPDATE products SET quantity = GREATEST(quantity - ?, 0)
                      WHERE id = ? AND quantity >= ?",
                     [(float)$order['quantity'], (int)$order['product_id'], (float)$order['quantity']]);
        } catch (Exception $e) {}
    }

    notifyUser((int)$order['buyer_id'], 'payment_confirmed', '✅ Payment confirmed',
               "Order #{$order['order_id']} is now in escrow.");
    notifyUser((int)$order['seller_id'], 'new_paid_order', '💰 New paid order',
               "Order #{$order['order_id']} — {$order['product_name']} × {$order['quantity']} paid via card.");
    logAudit((int)$order['buyer_id'], 'card_payment_webhook', 'order', $order['order_id'], "Paystack tx {$txId}");
}

db_query("DELETE FROM pending_payments WHERE id = ?", [$pp['id']]);
if (!empty($data['cart_group'])) {
    db_query("DELETE FROM cart_items WHERE user_id = ?", [(int)$pp['buyer_id']]);
}

http_response_code(200);
echo 'ok';