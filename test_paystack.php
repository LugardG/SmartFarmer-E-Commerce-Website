<?php
require 'payment_gateway.php';

echo "<h1>Testing Paystack API...</h1>";

$checkout = createCardCheckout([
    'order_id'     => 'TEST123',
    'buyer_id'     => 1,
    'total_amount' => 10
], 'buyer@example.com');

echo "<pre>";
print_r($checkout);
echo "</pre>";

if (isset($checkout['ok']) && $checkout['ok'] === true) {
    echo "<h2 style='color:green'>SUCCESS! Your keys are working.</h2>";
    echo "<a href='" . $checkout['link'] . "' target='_blank'>Click here to test the checkout link</a>";
} else {
    echo "<h2 style='color:red'>ERROR: " . htmlspecialchars($checkout['error'] ?? 'Unknown error') . "</h2>";
}
?>