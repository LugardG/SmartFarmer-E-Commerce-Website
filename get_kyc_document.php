<?php
// get_kyc_document.php
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// 1. Start the exact same session as your admin panel
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

require_once 'db.php';

// 2. Check if user is logged in
if (!isset($_SESSION['user']['id'])) {
    http_response_code(403);
    exit("Unauthorized: Please log in.");
}

// 3. Fetch the user's role directly from the database to verify they are an admin
$userId = (int)$_SESSION['user']['id'];
$user = db_get_row("SELECT role FROM users WHERE id = ? AND is_active = 1", [$userId]);

if (!$user || !in_array($user['role'], ['admin', 'super_admin'])) {
    http_response_code(403);
    exit("Unauthorized: Admin access only.");
}

// 4. Get the requested document details
$id = (int)($_GET['id'] ?? 0);
$type = $_GET['type'] ?? 'front';

$request = db_get_row("SELECT * FROM kyc_requests WHERE id = ?", [$id]);

if (!$request) {
    http_response_code(404);
    exit("Request not found.");
}

if ($type === 'selfie') {
    $dbPath = $request['selfie_path'] ?? null;
} else {
    $column = 'document_' . $type . '_path';
    $dbPath = $request[$column] ?? null;
}

if (!$dbPath) {
    http_response_code(404);
    exit("No document uploaded for this type.");
}

// 5. Build the absolute path. 
// $dbPath is now something like "uploads/kyc/front/front_123.jpg"
$absolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dbPath);

if (!file_exists($absolutePath)) {
    http_response_code(404);
    echo json_encode(["error" => "Document file not found on disk. Looked in: " . $absolutePath]);
    exit;
}

// 6. Output the file securely
$mime = mime_content_type($absolutePath);
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($absolutePath));
readfile($absolutePath);
exit;