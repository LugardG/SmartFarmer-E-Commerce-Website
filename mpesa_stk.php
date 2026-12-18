<?php
// mpesa_stk.php — Daraja STK Push helper

require_once 'db.php';

function mpesa_config() {
    return [
        'env'            => 'sandbox', // switch to 'production' when live
        'consumer_key'   => '6lghbPbFyMHdVLHlI4AQ8axQGLRkkGGT0Srod3VaVrTvnZVq',
        'consumer_secret'=> 'sJo9Q3GQl3j6GGqUQGS7j5WSGSXbURCwFxFLdrAH6G3qUaYq9JsOCugWNoYF2sAr',
        'shortcode'      => '174379',        // Paybill/Till
        'passkey'        => 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919',
        'callback_url'   => 'https://overoffensively-unsaponifiable-victoria.ngrok-free.dev/SmartFarmer/mpesa_callback.php',
    ];
}

function mpesa_base_url() {
    return mpesa_config()['env'] === 'production'
        ? 'https://api.safaricom.co.ke'
        : 'https://sandbox.safaricom.co.ke';
}

function mpesa_access_token() {
    static $cached = null;
    if ($cached !== null) return $cached;

    $c = mpesa_config();
    $ch = curl_init(mpesa_base_url() . '/oauth/v1/generate?grant_type=client_credentials');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $c['consumer_key'] . ':' . $c['consumer_secret'],
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_TIMEOUT        => 15,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);

    $data = json_decode((string)$res, true);
    $cached = $data['access_token'] ?? null;
    return $cached;
}

function mpesa_normalise_phone(string $phone): ?string {
    $phone = preg_replace('/\D/', '', $phone);
    if (str_starts_with($phone, '254') && strlen($phone) === 12) return $phone;
    if (str_starts_with($phone, '0')   && strlen($phone) === 10) return '254' . substr($phone, 1);
    if ((str_starts_with($phone, '7') || str_starts_with($phone, '1')) && strlen($phone) === 9) return '254' . $phone;
    return null;
}

function mpesa_stk_push($phone, $amount, $orderRef, $description = 'SmartFarm order') {
    $c = mpesa_config();
    $token = mpesa_access_token();
    if (!$token) return ['ok' => false, 'error' => 'Could not get M-Pesa token. Check your Consumer Key/Secret.'];

    $normalised = mpesa_normalise_phone((string)$phone);
    if (!$normalised) return ['ok' => false, 'error' => 'Invalid phone number format'];

    $amount = (int)ceil((float)$amount);
    if ($amount <= 0) return ['ok' => false, 'error' => 'Amount must be greater than zero'];

    $timestamp = date('YmdHis');
    $password  = base64_encode($c['shortcode'] . $c['passkey'] . $timestamp);

    $payload = [
        'BusinessShortCode' => $c['shortcode'],
        'Password'          => $password,
        'Timestamp'         => $timestamp,
        'TransactionType'   => 'CustomerPayBillOnline',
        'Amount'            => $amount,
        'PartyA'            => $normalised,
        'PartyB'            => $c['shortcode'],
        'PhoneNumber'       => $normalised,
        'CallBackURL'       => $c['callback_url'],
        'AccountReference'  => substr((string)$orderRef, 0, 12),
        'TransactionDesc'   => substr((string)$description, 0, 100),
    ];

    $ch = curl_init(mpesa_base_url() . '/mpesa/stkpush/v1/processrequest');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT        => 20,
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode((string)$res, true) ?: [];

    if (empty($data['CheckoutRequestID'])) {
        $msg = $data['errorMessage'] ?? $data['ResponseDescription'] ?? ('STK request failed (HTTP ' . $httpCode . ')');
        return ['ok' => false, 'error' => $msg, 'raw' => $data];
    }

    try {
        $existing = db_get_row("SELECT id, payment_status FROM orders WHERE order_id = ? LIMIT 1", [$orderRef]);
        if ($existing) {
            $update = [
                'mpesa_checkout_id' => $data['CheckoutRequestID'],
                'mpesa_merchant_id' => $data['MerchantRequestID'] ?? null,
            ];
            $currentStatus = strtolower((string)($existing['payment_status'] ?? ''));
            if ($currentStatus !== 'paid') {
                $update['payment_status'] = 'submitted';
            }
            db_update('orders', $update, 'id = ?', [$existing['id']]);
        }
    } catch (Exception $e) {}

    return [
        'ok'                  => true,
        'checkout_request_id' => $data['CheckoutRequestID'],
        'merchant_request_id' => $data['MerchantRequestID'] ?? null,
        'message'             => $data['CustomerMessage'] ?? 'STK sent',
        'raw'                 => $data,
    ];
}

function mpesa_stk_query($checkoutRequestId) {
    $c = mpesa_config();
    $token = mpesa_access_token();
    if (!$token) return ['ok' => false, 'error' => 'Could not get M-Pesa token'];

    $timestamp = date('YmdHis');
    $password  = base64_encode($c['shortcode'] . $c['passkey'] . $timestamp);

    $payload = [
        'BusinessShortCode' => $c['shortcode'],
        'Password'          => $password,
        'Timestamp'         => $timestamp,
        'CheckoutRequestID' => $checkoutRequestId,
    ];

    $ch = curl_init(mpesa_base_url() . '/mpesa/stkpushquery/v1/query');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT        => 15,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    $data = json_decode((string)$res, true) ?: [];

    if (empty($data)) return ['ok' => false, 'error' => 'Empty response from Daraja'];

    return [
        'ok'          => true,
        'status'      => $data['ResultDesc'] ?? null,
        'result_code' => $data['ResultCode'] ?? null,
        'result_desc' => $data['ResultDesc'] ?? null,
        'raw'         => $data,
    ];
}