<?php
// get_kyc_document.php — Securely serves KYC documents to authorized admins only.
// Supports single document requests (type=front|back|selfie) and JSON listings (type=all&format=json).

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

require_once 'db.php';

// ============ AUTHENTICATION GUARD ============
// Only admins and super_admins can view KYC documents.
$isLoggedIn = (isset($_SESSION['user']) || isset($_SESSION['user_id']));
if (!$isLoggedIn) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Authentication required.']);
    exit;
}

// Resolve current role
$role = 'guest';
if (isset($_SESSION['user']['role'])) {
    $role = $_SESSION['user']['role'];
} elseif (isset($_SESSION['user_id'])) {
    $dbUser = db_get_row("SELECT role FROM users WHERE id = ?", [$_SESSION['user_id']]);
    if ($dbUser) $role = $dbUser['role'];
}

if (!in_array($role, ['admin', 'super_admin'], true)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Access denied. Admin privileges required.']);
    exit;
}

// ============ INPUT VALIDATION ============
$requestId = $_GET['id'] ?? null;
$type = $_GET['type'] ?? 'all';
$format = $_GET['format'] ?? 'file';

if (!$requestId || !is_numeric($requestId)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid request ID.']);
    exit;
}

// ============ FETCH KYC REQUEST ============
$kyc = db_get_row("SELECT * FROM kyc_requests WHERE id = ?", [(int)$requestId]);
if (!$kyc) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'KYC request not found.']);
    exit;
}

// ============ RESOLVE DOCUMENT PATH ============
$baseDir = __DIR__ . '/uploads/kyc/';
$allowedTypes = ['front', 'back', 'selfie'];
$typeToColumn = [
    'front' => 'document_front_path',
    'back'  => 'document_back_path',
    'selfie' => 'selfie_path',
];

// Helper: sanitize path and ensure it stays within base directory
function safeResolvePath($baseDir, $relativePath) {
    if (empty($relativePath)) return null;
    // Remove any directory traversal
    $relativePath = str_replace(['..', "\0"], '', $relativePath);
    $relativePath = ltrim($relativePath, '/\\');
    $fullPath = realpath($baseDir . $relativePath);
    $realBase = realpath($baseDir);
    if ($fullPath === false || $realBase === false) return null;
    if (strpos($fullPath, $realBase) !== 0) return null;
    if (!is_file($fullPath)) return null;
    return $fullPath;
}

// ============ JSON MODE (type=all&format=json) ============
if ($type === 'all' && $format === 'json') {
    $documents = [];
    foreach ($allowedTypes as $t) {
        $column = $typeToColumn[$t];
        $path = $kyc[$column] ?? null;
        if (!empty($path)) {
            $documents[] = [
                'type' => $t,
                'url'  => 'get_kyc_document.php?id=' . (int)$requestId . '&type=' . $t,
                'exists' => true,
            ];
        }
    }
    header('Content-Type: application/json');
    echo json_encode(['documents' => $documents]);
    exit;
}

// ============ SINGLE DOCUMENT MODE ============
if (!in_array($type, $allowedTypes, true)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid document type. Use: front, back, selfie, or all.']);
    exit;
}

$column = $typeToColumn[$type];
$relativePath = $kyc[$column] ?? null;

if (empty($relativePath)) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => "No {$type} document uploaded for this KYC request."]);
    exit;
}

$fullPath = safeResolvePath($baseDir, $relativePath);
if (!$fullPath) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Document file not found on disk.']);
    exit;
}

// ============ LOG ACCESS (AUDIT) ============
try {
    $adminId = $_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0;
    db_insert('audit_logs', [
        'log_id' => 'LOG'.date('YmdHis').rand(100,999),
        'user_id' => (int)$adminId,
        'action' => 'kyc_document_viewed',
        'target_user_id' => (int)($kyc['user_id'] ?? 0),
        'details' => "Admin viewed KYC doc type={$type} for request #{$requestId}",
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'created_at' => date('Y-m-d H:i:s')
    ]);
} catch (Exception $e) {
    // Logging failure shouldn't block document serving
}

// ============ SERVE FILE ============
$mimeTypes = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
    'pdf'  => 'application/pdf',
];
$ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
$mime = $mimeTypes[$ext] ?? 'application/octet-stream';

// Force download if `mode=download`, inline view otherwise.
$disposition = ($_GET['mode'] ?? 'view') === 'download' ? 'attachment' : 'inline';
$filename = "kyc_{$requestId}_{$type}.{$ext}";

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

readfile($fullPath);
exit;