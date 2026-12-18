<?php
session_start();

// Update last activity time
$_SESSION['last_activity'] = time();

// Return success
header('Content-Type: application/json');
echo json_encode([
    'status' => 'ok',
    'timestamp' => time(),
    'session_active' => true
]);