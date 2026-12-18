<?php
session_name('SMARTFARMER_SESSION'); session_start();
require_once 'db.php';
$role = $_SESSION['user']['role'] ?? ($_SESSION['user_role'] ?? '');
if (!in_array($role, ['admin','super_admin'])) { http_response_code(403); exit; }
$driverId = (int)($_GET['driver_id'] ?? 0);
$messages = db_get_rows("SELECT * FROM driver_messages WHERE driver_id = ? ORDER BY created_at ASC LIMIT 200", [$driverId]);
db_query("UPDATE driver_messages SET is_read = 1 WHERE driver_id = ? AND sender_role = 'driver'", [$driverId]);
header('Content-Type: application/json');
echo json_encode(['messages' => $messages]);