<?php
// mpesa_b2c.php
require_once 'db.php';
require_once 'mpesa_stk.php'; // To reuse the OAuth token function

function mpesa_b2c_payout($phone, $amount, $remarks = 'SmartFarm Payout') {
    $c = mpesa_config();
    
    // IMPORTANT: B2C requires different credentials (Initiator Name & Security Credential)
    // You must generate the Security Credential in the Daraja portal.
    $initiatorName = "testapi"; // Replace with your actual initiator name
    $securityCredential = "L7hCoEYeGI4UbFvNSkp69afDSDa6cYnjF9g9Gqv9m+zXtQkYKF+EeGsOonkXUX+d0PdngUG75DDHVm8z8nSOB6NckWtw5stinECUvMyJmzwuYctCHE0tEvdDnCwJd4xsB+7Zy7giY3d/pnXhZqDDwA6vCjO4Ja2+3lXK867oxCRA24/0k+43kdyj1yZk5mSim56dpE1MUO2NsCEx/WfXPgSXYdc7m1A7rMY1s+rrLXDOcafq6AvWJq8NQAhbII3pQQOmF7Qu8WmjjOgtb7HdF7FBMTRVJhejypjDwsohc0wMs5TCIqupc0SxDV6n0Jkj/M78g7UYcFnn0ktZO+t72A=="; // Replace with your actual credential
    $commandId = "BusinessPayment"; 
    
    $token = mpesa_access_token();
    if (!$token) return ['ok' => false, 'error' => 'Could not get M-Pesa token'];

    $normalised = mpesa_normalise_phone((string)$phone);
    if (!$normalised) return ['ok' => false, 'error' => 'Invalid phone number format'];

    $amount = (int)ceil((float)$amount);
    if ($amount <= 0) return ['ok' => false, 'error' => 'Amount must be greater than zero'];

    $payload = [
        'InitiatorName'      => $initiatorName,
        'SecurityCredential' => $securityCredential,
        'CommandID'          => $commandId,
        'Amount'             => $amount,
        'PartyA'             => $c['shortcode'], // Your Paybill
        'PartyB'             => $normalised,     // Seller's phone
        'Remarks'            => substr($remarks, 0, 100),
        'QueueTimeOutURL'    => 'https://overoffensively-unsaponifiable-victoria.ngrok-free.dev/SmartFarmer/mpesa_b2c_timeout.php',
        'ResultURL'          => 'https://overoffensively-unsaponifiable-victoria.ngrok-free.dev/SmartFarmer/mpesa_b2c_callback.php',
        'Occasion'           => 'Payout'
    ];

    $ch = curl_init(mpesa_base_url() . '/mpesa/b2c/v1/paymentrequest');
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
    curl_close($ch);

    $data = json_decode((string)$res, true) ?: [];

    if (isset($data['ResponseCode']) && $data['ResponseCode'] === '0') {
        return ['ok' => true, 'conversation_id' => $data['ConversationID'], 'raw' => $data];
    }
    
    return ['ok' => false, 'error' => $data['errorMessage'] ?? 'B2C payout failed', 'raw' => $data];
}