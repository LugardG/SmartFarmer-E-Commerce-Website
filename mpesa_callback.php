<?php
// mpesa_callback.php — hardened, idempotent, cart-aware
require_once 'db.php';
require_once 'mpesa_stk.php';

// Always return 200 so Safaricom stops retrying
http_response_code(200);
header('Content-Type: application/json');

$raw = file_get_contents('php://input');
file_put_contents(__DIR__ . '/mpesa_callbacks.log', date('c') . ' ' . $raw . PHP_EOL, FILE_APPEND);

$body = json_decode($raw, true);
$stk  = $body['Body']['stkCallback'] ?? null;

if (!$stk) {
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'No stkCallback']);
    exit;
}

$checkoutId = $stk['CheckoutRequestID'] ?? null;
$resultCode = (int)($stk['ResultCode'] ?? -1);
$resultDesc = $stk['ResultDesc'] ?? '';

if (!$checkoutId) {
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Missing checkout ID']);
    exit;
}

// Idempotency — has this callback already been processed?
try {
    $already = db_get_row("SELECT id FROM processed_callbacks WHERE checkout_request_id = ?", [$checkoutId]);
    if ($already) {
        echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Already processed']);
        exit;
    }
} catch (Exception $e) {
    // processed_callbacks table may not exist yet — create it
    try {
        db_query("CREATE TABLE IF NOT EXISTS processed_callbacks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            checkout_request_id VARCHAR(64) NOT NULL UNIQUE,
            result_code INT,
            receipt VARCHAR(32),
            processed_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    } catch (Exception $e2) {}
}

$pending = db_get_row("SELECT * FROM pending_payments WHERE checkout_request_id = ?", [$checkoutId]);

if (!$pending) {
    // Callback arrived but we have no matching pending payment.
    // Log it so you can manually reconcile with Safaricom later.
    file_put_contents(__DIR__ . '/mpesa_orphans.log',
        date('c') . " ORPHAN CALLBACK — no pending row for {$checkoutId}. Raw: {$raw}\n",
        FILE_APPEND);
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Orphan logged']);
    exit;
}

// ---- FAILURE PATH ----
if ($resultCode !== 0) {
    $failReason = 'Payment failed';
    if ($resultCode === 1)    $failReason = 'Insufficient funds in your M-Pesa account.';
    elseif ($resultCode === 1032) $failReason = 'You cancelled the STK prompt.';
    elseif ($resultCode === 1037) $failReason = 'The prompt timed out (no PIN entered).';
    elseif ($resultCode === 1025) $failReason = 'System error, please try again.';

    try { notifyUser($pending['buyer_id'], 'payment_failed', '❌ Payment Failed', $failReason); } catch (Exception $e) {}
    try { db_query("DELETE FROM pending_payments WHERE id = ?", [$pending['id']]); } catch (Exception $e) {}
    try { db_insert('processed_callbacks', ['checkout_request_id'=>$checkoutId,'result_code'=>$resultCode]); } catch (Exception $e) {}

    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Failure recorded']);
    exit;
}

// ---- SUCCESS PATH ----
$items = $stk['CallbackMetadata']['Item'] ?? [];
$get = function($k) use ($items) {
    foreach ($items as $i) if (($i['Name'] ?? '') === $k) return $i['Value'] ?? null;
    return null;
};
$receipt = $get('MpesaReceiptNumber');
$amount  = (float)($get('Amount') ?? 0);
$phone   = $get('PhoneNumber');

if ($amount < $pending['total_amount']) {
    // Underpayment — do NOT create the order, flag for manual review
    try {
        db_insert('payment_anomalies', [
            'checkout_request_id' => $checkoutId,
            'receipt'             => $receipt,
            'expected'            => $pending['total_amount'],
            'paid'                => $amount,
            'buyer_id'            => $pending['buyer_id'],
            'reason'              => 'underpayment',
            'created_at'          => date('Y-m-d H:i:s')
        ]);
    } catch (Exception $e) {}
    try { notifyUser($pending['buyer_id'], 'payment_anomaly', '⚠️ Payment mismatch', "You paid KES {$amount} but the total was KES {$pending['total_amount']}. Support has been notified."); } catch (Exception $e) {}
    try { db_query("DELETE FROM pending_payments WHERE id = ?", [$pending['id']]); } catch (Exception $e) {}
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Anomaly recorded']);
    exit;
}

$orderData = json_decode($pending['order_data'], true);
if (!$orderData) {
    file_put_contents(__DIR__ . '/mpesa_orphans.log',
        date('c') . " CORRUPT ORDER DATA for {$checkoutId}. Raw: {$raw}\n", FILE_APPEND);
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Bad order data']);
    exit;
}

// Normalize: single-product vs cart
$isCart  = isset($orderData['items']) && is_array($orderData['items']);
$orderList = $isCart ? $orderData['items'] : [$orderData];

$createdOrders = [];
$errors = [];

foreach ($orderList as $od) {
    $od['mpesa_checkout_id'] = $checkoutId;
    $od['mpesa_receipt']     = $receipt;
    $od['mpesa_amount_paid'] = $amount;
    $od['payment_status']    = 'paid';
    $od['status']            = 'payment_held';
    $od['paid_at']           = date('Y-m-d H:i:s');
    $od['ordered_at']        = date('Y-m-d H:i:s');
    if ($isCart && !empty($orderData['cart_group'])) {
        $od['cart_group_id'] = $orderData['cart_group'];
    }

    // ============================================================
    // ★ NEW GUARD: Prevent duplicate insert errors if callback is replayed
    // ============================================================
    $exists = db_get_value("SELECT id FROM orders WHERE order_id = ?", [$od['order_id']]);
    if ($exists) {
        file_put_contents(__DIR__ . '/mpesa_orphans.log',
            date('c') . " SKIP DUPLICATE {$od['order_id']} — order already exists in database\n", FILE_APPEND);
        continue; // Skip this order and move to the next one
    }
    // ============================================================

    try {
        db_insert('orders', $od);
        $pk = db_get_value("SELECT id FROM orders WHERE order_id = ?", [$od['order_id']]);
        if (!$pk) throw new Exception("Order insert succeeded but lookup failed for {$od['order_id']}");
        $createdOrders[] = $od;

        // Reduce stock atomically
        db_query("UPDATE products SET quantity = GREATEST(quantity - ?, 0) WHERE id = ?",
                 [$od['quantity'], $od['product_id']]);

        notifyUser($od['buyer_id'], 'payment_success', '✅ Payment received',
            "Order #{$od['order_id']} paid via M-Pesa. Receipt: {$receipt}");
        notifyUser($od['seller_id'], 'new_order', '🛒 New Paid Order',
            "{$od['buyer_name']} paid for {$od['quantity']} of {$od['product_name']}. Order: {$od['order_id']}.");
    } catch (Exception $e) {
        $errors[] = $od['order_id'] . ': ' . $e->getMessage();
        file_put_contents(__DIR__ . '/mpesa_errors.log',
            date('c') . " ORDER INSERT FAILED {$od['order_id']} — " . $e->getMessage() . "\n",
            FILE_APPEND);
    }
}

// Notify admins once
try {
    $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin','super_admin')") ?: [];
    $count = count($createdOrders);
    if ($count > 0) {
        foreach ($admins as $a) {
            notifyUser($a['id'], 'payment_to_verify', '💳 Payment received',
                "{$count} order(s) paid — KES " . number_format($amount,0) . ". Receipt {$receipt}.");
        }
    }
} catch (Exception $e) {}

// Clean up
try { db_query("DELETE FROM pending_payments WHERE id = ?", [$pending['id']]); } catch (Exception $e) {}
try { db_insert('processed_callbacks', ['checkout_request_id'=>$checkoutId,'result_code'=>0,'receipt'=>$receipt]); } catch (Exception $e) {}

if (!empty($errors)) {
    file_put_contents(__DIR__ . '/mpesa_orphans.log',
        date('c') . " PARTIAL FAILURE for {$checkoutId} — receipt {$receipt} — errors: " . implode('; ', $errors) . "\n",
        FILE_APPEND);
}

echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
exit;