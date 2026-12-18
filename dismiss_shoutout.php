<?php
session_name('SMARTFARMER_SESSION');
session_start();

// Unset the flag so it doesn't reappear on refresh
unset($_SESSION['show_login_shoutout']);

// Redirect back to the dashboard
$referer = $_SERVER['HTTP_REFERER'] ?? 'dashboard.php';
header('Location: ' . $referer);
exit;