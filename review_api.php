<?php
// review_api.php — Accepts condition + optional photo/video for delivery reviews
session_name('SMARTFARMER_SESSION');
session_start();
require_once 'db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user']) && !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not authenticated']);
    exit;
}
$userId = $_SESSION['user']['id'] ?? $_SESSION['user_id'];
$userRole = $_SESSION['user']['role'] ?? $_SESSION['user_role'] ?? 'buyer';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['ok'=>false,'error'=>'POST only']); exit; }
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
    echo json_encode(['ok'=>false,'error'=>'Invalid CSRF token']); exit;
}

$orderId = (int)($_POST['order_id'] ?? 0);
$condition = $_POST['condition_status'] ?? '';
$comment = trim($_POST['comment'] ?? '');
$stars = (int)($_POST['stars'] ?? 0);

if (!$orderId) { echo json_encode(['ok'=>false,'error'=>'Missing order_id']); exit; }
if (!in_array($condition, ['good','fair','poor','damaged'], true)) { echo json_encode(['ok'=>false,'error'=>'Invalid condition']); exit; }

$order = db_get_row("SELECT * FROM orders WHERE id = ? AND (buyer_id = ? OR seller_id = ?)", [$orderId, $userId, $userId]);
if (!$order) { echo json_encode(['ok'=>false,'error'=>'Order not found or access denied']); exit; }

$assignment = db_get_row("SELECT id FROM delivery_assignments WHERE order_id = ? ORDER BY id DESC LIMIT 1", [$orderId]);
$assignmentId = $assignment['id'] ?? null;

// Handle media upload
$mediaType = 'none'; $mediaPath = null; $mediaMime = null; $mediaSize = null;

if (!empty($_FILES['media']['name']) && $_FILES['media']['error'] === UPLOAD_ERR_OK) {
    $file = $_FILES['media'];
    $maxSize = 20 * 1024 * 1024; // 20MB
    $allowedImg = ['image/jpeg','image/png','image/webp','image/gif'];
    $allowedVid = ['video/mp4','video/quicktime','video/webm','video/x-msvideo'];

    if ($file['size'] > $maxSize) { echo json_encode(['ok'=>false,'error'=>'File too large (max 20MB)']); exit; }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (in_array($mime, $allowedImg, true)) $mediaType = 'image';
    elseif (in_array($mime, $allowedVid, true)) $mediaType = 'video';
    else { echo json_encode(['ok'=>false,'error'=>'Unsupported file type']); exit; }

    $uploadDir = __DIR__ . '/uploads/delivery_reviews';
    if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $filename = 'REV_' . $orderId . '_' . $userId . '_' . time() . '_' . rand(100,999) . '.' . $ext;
    $absolute = $uploadDir . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $absolute)) {
        echo json_encode(['ok'=>false,'error'=>'Could not save file']); exit;
    }
    @chmod($absolute, 0644);
    $mediaPath = 'uploads/delivery_reviews/' . $filename;
    $mediaMime = $mime;
    $mediaSize = (int)$file['size'];
}

// Insert review
try {
    $reviewId = 'RVW' . date('Ymd') . rand(1000, 9999);
    db_insert('delivery_reviews', [
        'review_id' => $reviewId,
        'order_id' => $orderId,
        'assignment_id' => $assignmentId,
        'reviewer_id' => $userId,
        'reviewer_role' => in_array($userRole, ['buyer','seller','driver'], true) ? $userRole : 'buyer',
        'condition_status' => $condition,
        'rating' => $stars > 0 ? $stars : null,
        'comment' => $comment ?: null,
        'media_type' => $mediaType,
        'media_path' => $mediaPath,
        'media_mime' => $mediaMime,
        'media_size' => $mediaSize,
        'created_at' => date('Y-m-d H:i:s'),
    ]);
} catch (Exception $e) {
    echo json_encode(['ok' => false, 'error' => 'Could not save review: ' . $e->getMessage()]);
    exit;
}

// Notify other parties
try {
    $notifMsg = "Order #{$order['order_id']}: {$condition} condition reported by " . ucfirst($userRole);
    if ($condition === 'damaged' || $condition === 'poor') {
        $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin','super_admin')");
        foreach ($admins as $a) {
            db_insert('notifications', [
                'notification_id' => 'NOT' . date('Ymd') . rand(1000,9999),
                'user_id' => $a['id'],
                'type' => 'delivery_review_alert',
                'title' => '⚠️ Poor/damaged condition reported',
                'message' => $notifMsg . "\n\n" . ($comment ?: 'No comment'),
                'is_read' => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }
} catch (Exception $e) {}

echo json_encode([
    'ok' => true,
    'review_id' => $reviewId,
    'condition' => $condition,
    'media_type' => $mediaType,
    'media_url' => $mediaPath,
]);