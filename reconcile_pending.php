<?php
// reconcile_pending.php — run via cron every 2 minutes
require_once 'db.php';
require_once 'mpesa_stk.php';

// The hostname MUST be your live ngrok URL. Update on restart unless
// you have a static ngrok domain (recommended — see below).
const CALLBACK_URL = 'https://overoffensively-unsaponifiable-victoria.ngrok-free.dev/SmartFarmer/mpesa_callback.php';

// Only pick up rows that are old enough that the callback should have arrived.
// Increase from 3 to 5 minutes to reduce race with a legitimately slow callback.
$stale = db_get_rows(
    "SELECT * FROM pending_payments WHERE created_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)"
);

if (empty($stale)) {
    // nothing to do — exit quietly so cron logs stay clean
    exit(0);
}

foreach ($stale as $p) {
    $r = mpesa_stk_query($p['checkout_request_id']);

    // If the query itself failed (network, token, etc.), log and retry next run
    if (!$r['ok']) {
        file_put_contents(__DIR__ . '/mpesa_orphans.log',
            date('c') . " QUERY FAILED for {$p['checkout_request_id']}: "
            . ($r['error'] ?? 'unknown') . "\n", FILE_APPEND);
        continue;
    }

    $code = (string)($r['result_code'] ?? '');
    $desc = (string)($r['result_desc'] ?? '');

    // ---- STILL PENDING: 1037 / 500.001.1001 / empty ----
    // 1037  = prompt sent, no PIN yet
    // 500.001.1001 = transaction is being processed
    if ($code === '1037' || $code === '500.001.1001' || $code === '') {
        // Do nothing — leave the pending row. Try again next run.
        continue;
    }

    // ---- SUCCESS ----
    if ($code === '0') {
        $receipt = $r['raw']['MpesaReceiptNumber']
                ?? $r['raw']['ReceiptNumber']
                ?? 'RECONCILED';

        $payload = [
            'Body' => ['stkCallback' => [
                'CheckoutRequestID' => $p['checkout_request_id'],
                'ResultCode'        => 0,
                'ResultDesc'        => 'Reconciled via STK Query',
                'CallbackMetadata'  => ['Item' => [
                    ['Name'=>'Amount',            'Value'=>$p['total_amount']],
                    ['Name'=>'MpesaReceiptNumber','Value'=>$receipt],
                ]],
            ]],
        ];

        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => 'Content-Type: application/json',
            'content' => json_encode($payload),
            'timeout' => 10,
        ]]);
        $resp = @file_get_contents(CALLBACK_URL, false, $ctx);
        $httpStatus = $http_response_header[0] ?? 'NO-RESPONSE';

        if ($resp === false) {
            file_put_contents(__DIR__ . '/mpesa_orphans.log',
                date('c') . " RECONCILE POST FAILED for {$p['checkout_request_id']}"
                . " receipt=$receipt status=$httpStatus\n", FILE_APPEND);
        } else {
            // Success — the callback replayed and created the order
            file_put_contents(__DIR__ . '/mpesa_orphans.log',
                date('c') . " RECONCILED {$p['checkout_request_id']} receipt=$receipt\n",
                FILE_APPEND);
        }
        continue;
    }

    // ---- TERMINAL FAILURE ----
    // Any other code (1, 1025, 1032, etc.) is final — the buyer did not pay.
    // Safe to drop the pending row.
    db_query("DELETE FROM pending_payments WHERE id = ?", [$p['id']]);
    file_put_contents(__DIR__ . '/mpesa_orphans.log',
        date('c') . " PENDING EXPIRED {$p['checkout_request_id']} — {$code} {$desc}\n",
        FILE_APPEND);
}