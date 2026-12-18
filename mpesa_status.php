<?php
require_once 'db.php';
header('Content-Type: application/json');

$checkout = trim($_GET['checkout'] ?? '');
if ($checkout === '') {
    echo json_encode(['status' => 'unknown', 'reason' => 'missing checkout id']);
    exit;
}

// Confirm we actually have a pending row for this checkout id.
// This is mostly a safety net — you could skip it, but it prevents
// "paid" results for random guessing.
$p = db_get_row(
    "SELECT id, total_amount FROM pending_payments WHERE checkout_request_id = ? ORDER BY id DESC LIMIT 1",
    [$checkout]
);
if (!$p) {
    echo json_encode(['status' => 'unknown', 'reason' => 'no pending row']);
    exit;
}

require_once 'mpesa_stk.php';
$q    = mpesa_stk_query($checkout);
$code = $q['result_code'] ?? null;

if ($code === '0' || $code === 0) {
    echo json_encode(['status' => 'paid']);
} elseif ($code === null) {
    echo json_encode(['status' => 'pending']);
} else {
    echo json_encode([
        'status' => 'failed',
        'reason' => $q['result_desc'] ?? 'Declined'
    ]);
}