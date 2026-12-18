<?php
// payment_callback.php — user returns here from Paystack
require_once 'db.php';
require_once 'payment_gateway.php';

$reference = $_GET['reference'] ?? $_GET['trxref'] ?? '';
if ($reference === '') {
    header('Location: dashboard.php?section=orders&msg=' . urlencode('Missing payment reference.'));
    exit;
}

$verify = verifyCardTransaction($reference);

if (!$verify['ok'] || $verify['status'] !== 'success') {
    $reason = $verify['error'] ?? ($verify['status'] ?? 'unknown');
    header('Location: dashboard.php?section=orders&msg=' . urlencode('Payment not completed: ' . $reason));
    exit;
}

$pp = db_get_row("SELECT * FROM pending_payments WHERE checkout_request_id = ?", [$reference]);
if (!$pp) {
    // Already processed by webhook.
    header('Location: dashboard.php?section=orders&msg=' . urlencode('✅ Payment already confirmed.'));
    exit;
}

if (abs((float)$verify['amount'] - (float)$pp['total_amount']) > 1.0) {
    header('Location: dashboard.php?section=orders&msg=' . urlencode('Amount mismatch — contact support.'));
    exit;
}

$data = json_decode($pp['order_data'], true) ?: [];
$pks  = !empty($data['order_pks']) ? $data['order_pks'] : array_filter([$data['order_pk'] ?? null]);

$txRef = $verify['tx_id'] !== '' ? $verify['tx_id'] : $reference;
$now   = date('Y-m-d H:i:s');

foreach ($pks as $pk) {
    $order = db_get_row("SELECT * FROM orders WHERE id = ?", [$pk]);
    if (!$order) continue;

    db_update('orders', [
        'payment_verified'  => 1,
        'payment_status'    => 'paid',
        'mpesa_receipt'     => $txRef,
        'mpesa_amount_paid' => $verify['amount'],
        'paid_at'           => $now,
        'status'            => 'payment_held',
    ], 'id = ? AND payment_verified = 0', [$pk]);

    if (!empty($order['product_id'])) {
        try {
            db_query(
                "UPDATE products SET quantity = GREATEST(quantity - ?, 0)
                 WHERE id = ? AND quantity >= ?",
                [(float)$order['quantity'], (int)$order['product_id'], (float)$order['quantity']]
            );
        } catch (Exception $e) {}
    }

    notifyUser(
        (int)$order['buyer_id'],
        'payment_confirmed',
        '✅ Payment confirmed',
        "Order #{$order['order_id']} is now in escrow (KES " . number_format($verify['amount'], 0) . ")."
    );
    notifyUser(
        (int)$order['seller_id'],
        'new_paid_order',
        '💰 New paid order',
        "Order #{$order['order_id']} — {$order['product_name']} × {$order['quantity']} paid via card."
    );

    logAudit((int)$order['buyer_id'], 'card_payment_confirmed', 'order', $order['order_id'], "Paystack tx {$txRef}");
}

db_query("DELETE FROM pending_payments WHERE id = ?", [$pp['id']]);

if (!empty($data['cart_group'])) {
    db_query("DELETE FROM cart_items WHERE user_id = ?", [(int)$pp['buyer_id']]);
}

header('Location: dashboard.php?section=orders&msg=' . urlencode('✅ Card payment confirmed! Order is now in escrow.'));
exit;