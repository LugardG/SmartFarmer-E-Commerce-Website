<?php
session_name('SMARTFARMER_SESSION');
session_start();
require_once 'db.php';

if (empty($_SESSION['user']['id'])) {
    die('Not logged in. <a href="login.php">Login first</a>.');
}

$userId = (int)$_SESSION['user']['id'];

echo "<h2>Debug: Shoutout State</h2>";
echo "<p><strong>Current user ID:</strong> $userId</p>";
echo "<p><strong>Session flag 'sf_shoutout_seen_this_login':</strong> ";
var_dump($_SESSION['sf_shoutout_seen_this_login'] ?? 'NOT SET');
echo "</p>";

$row = db_get_row("SELECT setting_value FROM system_settings WHERE setting_key = 'active_global_shoutout'");
if (!$row) {
    die("<p style='color:red'><strong>❌ NO ROW in system_settings.</strong> Admin must save a shoutout first.</p>");
}

echo "<p><strong>Raw setting_value:</strong><br><pre>" . htmlspecialchars($row['setting_value']) . "</pre></p>";

$decoded = json_decode($row['setting_value'], true);
if (!$decoded) {
    die("<p style='color:red'><strong>❌ JSON is invalid.</strong></p>");
}

echo "<p><strong>Decoded:</strong><pre>" . print_r($decoded, true) . "</pre></p>";

echo "<ul>";
echo "<li>message: " . (empty($decoded['message']) ? "<span style='color:red'>MISSING</span>" : "✅ " . htmlspecialchars($decoded['message'])) . "</li>";
echo "<li>created_at: " . (empty($decoded['created_at']) ? "<span style='color:red'>MISSING</span>" : "✅ " . htmlspecialchars($decoded['created_at']) . " (age: " . round((time() - strtotime($decoded['created_at'])) / 3600, 1) . " hours)") . "</li>";
echo "<li>user_id: " . (empty($decoded['user_id']) ? "<span style='color:orange'>MISSING (fallback mode)</span>" : "✅ " . htmlspecialchars((string)$decoded['user_id'])) . "</li>";
echo "<li>user_name: " . (empty($decoded['user_name']) ? "<span style='color:orange'>MISSING</span>" : "✅ " . htmlspecialchars($decoded['user_name'])) . "</li>";
echo "<li>within 24h? " . (isset($decoded['created_at']) && strtotime($decoded['created_at']) >= strtotime('-24 hours') ? "✅ YES" : "<span style='color:red'>❌ NO</span>") . "</li>";
echo "</ul>";

echo "<p><a href='dashboard.php?section=dashboard&force_shoutout=1'>→ Open dashboard with ?force_shoutout=1</a></p>";