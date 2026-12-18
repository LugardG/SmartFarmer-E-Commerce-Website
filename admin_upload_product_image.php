<?php
require_once 'db.php';
session_name('SMARTFARMER_SESSION');
session_start();

if (!isset($_SESSION['user']) && !isset($_SESSION['user_id'])) {
    header('Location: login.php'); exit;
}
$role = $_SESSION['user']['role'] ?? 'guest';
if (!in_array($role, ['admin','super_admin'], true)) { header('Location: dashboard.php'); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: super_admin_dashboard.php'); exit; }
if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
    $_SESSION['flash_error'] = 'Security token invalid.';
    header('Location: super_admin_dashboard.php?page=products'); exit;
}

$productId = (int)($_POST['product_id'] ?? 0);
if (!$productId || empty($_FILES['product_image']) || $_FILES['product_image']['error'] !== UPLOAD_ERR_OK) {
    $_SESSION['flash_error'] = 'Please choose a valid image file.';
    header('Location: super_admin_dashboard.php?page=products'); exit;
}

$file = $_FILES['product_image'];
if ($file['size'] > 5 * 1024 * 1024) { $_SESSION['flash_error'] = 'Image exceeds 5MB limit.'; header('Location: super_admin_dashboard.php?page=products'); exit; }

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);
$allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
if (!isset($allowed[$mime])) { $_SESSION['flash_error'] = 'Only JPG/PNG/WebP allowed.'; header('Location: super_admin_dashboard.php?page=products'); exit; }

$product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
if (!$product) { $_SESSION['flash_error'] = 'Product not found.'; header('Location: super_admin_dashboard.php?page=products'); exit; }

$uploadDir = __DIR__ . '/uploads/products/';
$backupDir = __DIR__ . '/uploads/products/_backups/';
if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
if (!is_dir($backupDir)) @mkdir($backupDir, 0755, true);

$ext = $allowed[$mime];
$filename = 'product_' . $productId . '_' . time() . '.' . $ext;
$dest = $uploadDir . $filename;

// Backup the existing image if present
$oldCols = array_column(db_get_rows("SHOW COLUMNS FROM products") ?: [], 'Field');
$imgColumn = null;
foreach (['image_path','image','photo','image_url'] as $c) { if (in_array($c, $oldCols)) { $imgColumn = $c; break; } }
if ($imgColumn && !empty($product[$imgColumn])) {
    $oldRel = $product[$imgColumn];
    $oldAbs = __DIR__ . '/' . ltrim(str_replace(['../','/'], '', $oldRel), '/');
    if (is_file($oldAbs)) {
        @copy($oldAbs, $backupDir . basename($oldAbs) . '.' . date('YmdHis') . '.bak');
    }
}

if (!move_uploaded_file($file['tmp_name'], $dest)) {
    $_SESSION['flash_error'] = 'Failed to save uploaded image.';
    header('Location: super_admin_dashboard.php?page=products'); exit;
}

$relativePath = 'uploads/products/' . $filename;
if (!$imgColumn) {
    // Add a standard column
    try { db_query("ALTER TABLE products ADD COLUMN image_path VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
    $imgColumn = 'image_path';
}
db_update('products', [$imgColumn => $relativePath], 'id = ?', [$productId]);

// Audit
try {
    db_insert('audit_logs', [
        'log_id' => 'LOG'.date('YmdHis').rand(100,999),
        'user_id' => $_SESSION['user']['id'] ?? 0,
        'action' => 'product_image_replaced',
        'target_user_id' => null,
        'details' => "[product#{$productId}] Replaced image with {$relativePath}",
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'created_at' => date('Y-m-d H:i:s')
    ]);
} catch (Exception $e) {}

$_SESSION['flash_success'] = '✅ Product image replaced successfully.';
header('Location: super_admin_dashboard.php?page=products'); exit;