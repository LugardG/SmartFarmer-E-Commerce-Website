<?php
// payment_gateway.php — Paystack hosted checkout wrapper (hardened)

function paystack_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/config_payments.php';
    }
    return $cfg;
}

function paystack_log(string $msg, array $ctx = []): void {
    $cfg = paystack_config();
    if (empty($cfg['log_file'])) return;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg;
    if ($ctx) $line .= ' ' . json_encode($ctx, JSON_UNESCAPED_SLASHES);
    @file_put_contents($cfg['log_file'], $line . PHP_EOL, FILE_APPEND);
}

/**
 * Create a Paystack checkout session.
 */
function createCardCheckout(array $orderData, string $email, string $phone = '', string $name = ''): array {
    $cfg = paystack_config();
    $reference = 'CARD-' . $orderData['order_id'] . '-' . bin2hex(random_bytes(4));

    $amountMinor = (int) round(((float)$orderData['total_amount']) * 100);
    if ($amountMinor <= 0) {
        paystack_log('createCardCheckout: invalid amount', ['amount'=>$orderData['total_amount'] ?? null]);
        return ['ok' => false, 'error' => 'Invalid amount'];
    }

    $payload = [
        'email'        => $email !== '' ? $email : 'buyer+noemail@smartfarmer.local',
        'amount'       => $amountMinor,
        'currency'     => $cfg['currency'],
        'reference'    => $reference,
        'callback_url' => $cfg['callback_url'],
        'channels'     => ['card', 'bank', 'bank_transfer', 'ussd', 'mobile_money'],
        'metadata'     => [
            'order_id'      => $orderData['order_id'],
            'buyer_id'      => (int)($orderData['buyer_id'] ?? 0),
            'custom_fields' => [
                ['display_name' => 'Customer Name', 'variable_name' => 'customer_name', 'value' => $name],
                ['display_name' => 'Phone',         'variable_name' => 'phone',         'value' => $phone],
            ],
        ],
    ];

    $resp = paystack_http('POST', '/transaction/initialize', $payload);
    if (!$resp['ok']) {
        paystack_log('createCardCheckout failed', $resp);
        return ['ok' => false, 'error' => $resp['error']];
    }

    $data = $resp['data'];
    if (empty($data['status']) || empty($data['data']['authorization_url'])) {
        paystack_log('createCardCheckout: no authorization_url', ['body'=>$data]);
        return ['ok' => false, 'error' => $data['message'] ?? 'Gateway rejected request'];
    }

    return [
        'ok'        => true,
        'link'      => $data['data']['authorization_url'],
        'reference' => $reference,
        'access_code' => $data['data']['access_code'] ?? '',
    ];
}

/**
 * Verify a transaction by reference.
 */
function verifyCardTransaction(string $reference): array {
    $resp = paystack_http('GET', '/transaction/verify/' . urlencode($reference));
    if (!$resp['ok']) {
        return ['ok' => false, 'status' => 'failed', 'error' => $resp['error']];
    }
    $data = $resp['data'];
    if (empty($data['status'])) {
        return ['ok' => false, 'status' => 'failed', 'error' => 'Invalid gateway response'];
    }
    $tx = $data['data'] ?? [];
    return [
        'ok'        => true,
        'status'    => $tx['status'] ?? 'pending',
        'amount'    => ((float)($tx['amount'] ?? 0)) / 100,
        'reference' => $tx['reference'] ?? $reference,
        'tx_id'     => (string)($tx['id'] ?? ''),
        'gateway_response' => $tx['gateway_response'] ?? '',
        'channel'   => $tx['channel'] ?? '',
        'card_last4' => $tx['authorization']['last4'] ?? '',
        'card_brand' => $tx['authorization']['brand'] ?? '',
        'raw'       => $tx,
    ];
}

/**
 * Low-level HTTP helper.
 */
function paystack_http(string $method, string $path, ?array $body = null): array {
    $cfg = paystack_config();
    $url = rtrim($cfg['paystack_base'], '/') . $path;

    $ch = curl_init($url);
    $headers = [
        'Authorization: Bearer ' . $cfg['paystack_secret_key'],
        'Content-Type: application/json',
    ];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CUSTOMREQUEST  => $method,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $resp = curl_exec($ch);
    $errno = curl_errno($ch);
    $err   = curl_error($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno) {
        return ['ok' => false, 'error' => 'Network: ' . $err, 'http_code' => $code];
    }
    $data = json_decode($resp, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Non-JSON response (HTTP ' . $code . ')', 'raw' => substr($resp, 0, 200)];
    }
    if ($code >= 400) {
        return ['ok' => false, 'error' => $data['message'] ?? 'HTTP ' . $code, 'data' => $data];
    }
    return ['ok' => true, 'data' => $data, 'http_code' => $code];
}