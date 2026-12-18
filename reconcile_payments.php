<?php
require_once 'db.php';
require_once 'mpesa_stk.php';

// Find STK pushes older than 2 minutes that never got a callback
$pending = db_get_rows(
    "SELECT * FROM pending_payments
     WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 MINUTE)
     AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
) ?: [];

foreach ($pending as $p) {
    $result = mpesa_stk_query($p['checkout_request_id']);
    if (!$result['ok']) continue;

    $code = (string)($result['result_code'] ?? '');
    if ($code === '0') {
        // Paid but callback lost — recover manually
        // (Normally you'd also need the receipt number; call Daraja's
        // transaction status API for that. For simplicity, this cron
        // logs it and alerts support.)
        error_log("UNRECOVERED PAID STK: {$p['checkout_request_id']} for buyer {$p['buyer_id']}");
    } elseif (in_array($code, ['1032', '1037', '1'])) {
        // Cancelled / timeout / insufficient balance — safe to delete
        db_query("DELETE FROM pending_payments WHERE id = ?", [$p['id']]);
    }
}