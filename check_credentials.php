<?php
require_once 'mpesa_stk.php';

echo "<h3>Checking M-Pesa Configuration</h3>";
$c = mpesa_config();

echo "Environment: <b>" . $c['env'] . "</b><br>";
echo "Shortcode: <b>" . $c['shortcode'] . "</b><br>";
echo "Callback URL: <b>" . $c['callback_url'] . "</b><br>";
echo "Consumer Key: <b>" . (empty($c['consumer_key']) ? "EMPTY (Error!)" : "Loaded") . "</b><br>";
echo "Consumer Secret: <b>" . (empty($c['consumer_secret']) ? "EMPTY (Error!)" : "Loaded") . "</b><br>";
echo "Passkey: <b>" . (empty($c['passkey']) ? "EMPTY (Error!)" : "Loaded") . "</b><br>";
echo "<hr>";

echo "<h3>Testing Access Token Generation</h3>";
$token = mpesa_access_token();

if (!$token) {
    echo "<h2 style='color:red;'>❌ FAILED: Could not get an access token from Safaricom.</h2>";
    echo "This means your Consumer Key or Consumer Secret in the .env file is wrong.";
} else {
    echo "<h2 style='color:green;'>✅ SUCCESS: Access token generated successfully.</h2>";
    echo "Token starts with: " . substr($token, 0, 10) . "...";
}