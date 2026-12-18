<?php
// get_document.php — Securely serve identity verification documents
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
require_once 'db.php';

// ---------- AUTH ----------
if (!isset($_SESSION['user']) && !isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit('Unauthorized');
}
$viewerId = $_SESSION['user']['id'] ?? $_SESSION['user_id'];
$viewerRole = $_SESSION['user']['role'] ?? $_SESSION['user_role'] ?? '';

// Re-validate against DB so a deactivated admin loses access immediately
$dbUser = db_get_row("SELECT role, is_active FROM users WHERE id = ?", [$viewerId]);
if (!$dbUser || !$dbUser['is_active']) {
    http_response_code(401);
    exit('Session invalid');
}
$viewerRole = $dbUser['role'];

// ---------- LOOKUP REQUEST ----------
$requestId = $_GET['request_id'] ?? '';
$mode = strtolower(trim($_GET['mode'] ?? 'view'));

// Strict: anything other than "download" is treated as "view"
if ($mode !== 'download') $mode = 'view';

if (empty($requestId)) {
    http_response_code(400);
    exit('Missing request_id');
}

$req = db_get_row("SELECT * FROM identity_change_requests WHERE request_id = ?", [$requestId]);
if (!$req || empty($req['document_path'])) {
    http_response_code(404);
    exit('Document not found');
}

// ---------- PERMISSION ----------
$isAdmin = in_array($viewerRole, ['admin', 'super_admin'], true);
$isOwner = ((int)$req['user_id'] === (int)$viewerId);

if (!$isAdmin && !$isOwner) {
    http_response_code(403);
    exit('Forbidden');
}

// ---------- RESOLVE FILE ----------
// DB stores paths like: /uploads/identity_docs/IDC_6_1790760995_8168.pdf
$storedPath = ltrim($req['document_path'], '/\\');
$filename   = basename($storedPath);

$candidates = [
    __DIR__ . '/' . $storedPath,
    __DIR__ . '/../' . $storedPath,
    __DIR__ . '/uploads/identity_docs/' . $filename,
    __DIR__ . '/../uploads/identity_docs/' . $filename,
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/' . $storedPath,
];

$realBase = realpath(__DIR__ . '/uploads/identity_docs');

// Normalize for Windows backslash safety
$normBase = $realBase !== false ? str_replace('\\', '/', $realBase) : false;

$realFile = false;
foreach ($candidates as $candidate) {
    $resolved = realpath($candidate);
    if ($resolved === false) continue;
    if ($normBase === false) continue;

    $normResolved = str_replace('\\', '/', $resolved);
    if (strpos($normResolved, $normBase . '/') !== 0) continue;
    if (!is_file($resolved)) continue;

    $realFile = $resolved;
    break;
}

if ($realFile === false) {
    error_log("get_document: no valid file. request_id={$requestId} stored={$req['document_path']} tried=" . implode(' | ', $candidates));
    http_response_code(404);
    exit('Document unavailable on server');
}

// ---------- CONTENT TYPE ----------
$ext = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
$mimeTypes = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
    'pdf'  => 'application/pdf',
];
$contentType = $mimeTypes[$ext] ?? 'application/octet-stream';

// ---------- AUDIT LOG ----------
try {
    db_insert('audit_logs', [
        'log_id'      => 'LOG' . date('YmdHis') . rand(100, 999),
        'user_id'     => $viewerId,
        'action'      => $mode === 'download' ? 'identity_doc_downloaded' : 'identity_doc_viewed',
        'entity_type' => 'identity_change_request',
        'entity_id'   => $requestId,
        'details'     => "Served {$filename}",
        'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'created_at'  => date('Y-m-d H:i:s')
    ]);
} catch (Exception $e) {}

// ---------- SEND ----------
// Clear any accidental output (BOM, whitespace, warnings) so headers + bytes are clean
while (ob_get_level() > 0) ob_end_clean();

// Kill every form of caching so the browser can't reuse a previous download response
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

header('Content-Type: ' . $contentType);
header('Content-Length: ' . filesize($realFile));
header('X-Content-Type-Options: nosniff');

// PDFs benefit from range requests (in-browser pagination & fast first paint)
if ($ext === 'pdf') {
    header('Accept-Ranges: bytes');
}

if ($mode === 'download') {
    header('Content-Disposition: attachment; filename="' . $filename . '"');
} else {
    header('Content-Disposition: inline; filename="' . $filename . '"');
}

readfile($realFile);
exit;