<?php
session_name('SMARTFARMER_SESSION'); session_start();
require_once 'db.php';
$role = $_SESSION['user']['role'] ?? ($_SESSION['user_role'] ?? '');
if (!in_array($role, ['admin','super_admin'])) { http_response_code(403); exit; }
$aid = (int)($_GET['assignment_id'] ?? 0);
$sig = db_get_rows("SELECT s.*, u.name AS signer_name FROM signatures s LEFT JOIN users u ON s.signer_user_id = u.id WHERE s.assignment_id = ? ORDER BY s.signed_at ASC", [$aid]);
header('Content-Type: application/json');
echo json_encode(['signatures' => $sig]);