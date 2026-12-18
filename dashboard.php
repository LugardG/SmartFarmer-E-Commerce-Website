<?php
// dashboard.php — Complete production build with driver logistics, STK Push, Product Photos & Cart

session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

require_once 'db.php';
require_once 'maintenance_gate.php';

// Ensure copy/original tracking columns exist on both note tables
try {
    foreach (['delivery_notes' => true, 'goods_received_notes' => true] as $tbl => $_) {
        $cols = array_column(db_get_rows("SHOW COLUMNS FROM {$tbl}") ?: [], 'Field');
        if (!in_array('generated_by_role', $cols, true)) {
            db_query("ALTER TABLE {$tbl} ADD COLUMN generated_by_role VARCHAR(20) DEFAULT 'driver'");
        }
        if (!in_array('is_copy', $cols, true)) {
            db_query("ALTER TABLE {$tbl} ADD COLUMN is_copy TINYINT(1) DEFAULT 0");
        }
        if (!in_array('original_id', $cols, true)) {
            db_query("ALTER TABLE {$tbl} ADD COLUMN original_id INT DEFAULT NULL");
        }
    }
} catch (Exception $e) {
    error_log("Note-table migration failed: " . $e->getMessage());
}

// ============================================================
// SESSION IDENTITY GUARD & INACTIVITY TIMEOUT
// ============================================================
$timeout = 240; // 4 minutes inactivity timeout
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout)) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?msg=' . urlencode('Session expired due to inactivity. Please login again.'));
    exit;
}
$_SESSION['last_activity'] = time();

if (isset($_SESSION['user']['id'])) {
    $userId = (int)$_SESSION['user']['id'];
    
    // We add is_active = 1 to the query to ensure they aren't deleted/banned
    $dbUser = db_get_row("SELECT id, name, role, location, phone, email, is_active FROM users WHERE id = ? AND is_active = 1", [$userId]);

    if (!$dbUser) {
        // The user was deleted or deactivated! Destroy their session immediately.
        $_SESSION = []; 
        session_destroy();
        header('Location: login.php?msg=' . urlencode('Your account has been deleted or deactivated.'));
        exit;
    }
    
    // Update their session with fresh data from the DB
    $_SESSION['user'] = [
        'id' => (int)$dbUser['id'],
        'name' => $dbUser['name'],
        'role' => $dbUser['role'],
        'location' => $dbUser['location'] ?? 'Nairobi',
        'phone' => $dbUser['phone'] ?? '',
        'email' => $dbUser['email'] ?? ''
    ];
    
    $userId = (int)$dbUser['id'];
    $role = $dbUser['role'];
    $userName = $dbUser['name'];
    $userLocation = $dbUser['location'] ?? 'Nairobi';
    $userPhone = $dbUser['phone'] ?? '';
    $userEmail = $dbUser['email'] ?? '';
    $isLoggedIn = true;
}

if (isset($_SESSION['user']['id'], $_SESSION['user_id']) && (int)$_SESSION['user']['id'] === (int)$_SESSION['user_id']) {
    unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['user_name'], $_SESSION['user_location'], $_SESSION['user_phone']);
}

// ============ OSRM DISTANCE (FREE, NO API KEY) ============
function getRealDrivingDistance($originLat, $originLng, $destLat, $destLng) {
    if (!$originLat || !$originLng || !$destLat || !$destLng) return 0;
    $cacheKey = 'osrm_' . md5(round($originLat,4) . round($originLng,4) . round($destLat,4) . round($destLng,4));
    try {
        $cached = db_get_row("SELECT setting_value, updated_at FROM system_settings WHERE setting_key = ?", [$cacheKey]);
        if ($cached && strtotime($cached['updated_at']) > time() - 86400) return (float)$cached['setting_value'];
    } catch (Exception $e) {}

    $url = "http://router.project-osrm.org/route/v1/driving/{$originLng},{$originLat};{$destLng},{$destLat}?overview=false";
    $ctx = stream_context_create(['http' => ['timeout' => 4]]);
    $response = @file_get_contents($url, false, $ctx);
    $km = 0;

    if ($response) {
        $data = json_decode($response, true);
        if (isset($data['routes'][0]['distance'])) $km = round($data['routes'][0]['distance'] / 1000, 2);
    }

    if ($km <= 0) {
        $R = 6371; $dLat = deg2rad($destLat - $originLat); $dLng = deg2rad($destLng - $originLng);
        $a = sin($dLat/2)**2 + cos(deg2rad($originLat)) * cos(deg2rad($destLat)) * sin($dLng/2)**2;
        $km = round($R * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2) * 1.3;
    }

    if ($km > 0) {
        try {
            $exists = db_get_row("SELECT id FROM system_settings WHERE setting_key = ?", [$cacheKey]);
            if ($exists) db_update('system_settings', ['setting_value' => $km, 'updated_at' => date('Y-m-d H:i:s')], 'setting_key = ?', [$cacheKey]);
            else db_insert('system_settings', ['setting_key' => $cacheKey, 'setting_value' => $km, 'updated_at' => date('Y-m-d H:i:s')]);
        } catch (Exception $e) {}
    }
    return $km;
}

// ============ SESSION SECURITY ============
function generateCSRFToken() { if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); return $_SESSION['csrf_token']; }
function verifyCSRFToken($token) { return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token); }
function setSessionFingerprint() { $_SESSION['fingerprint'] = ['user_agent'=>$_SERVER['HTTP_USER_AGENT'] ?? '','accept_language'=>$_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '']; }
function verifySessionFingerprint() {
    if (!isset($_SESSION['fingerprint'])) return true;
    $current = ['user_agent'=>$_SERVER['HTTP_USER_AGENT'] ?? '','accept_language'=>$_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''];
    return ($_SESSION['fingerprint']['user_agent'] === $current['user_agent'] && $_SESSION['fingerprint']['accept_language'] === $current['accept_language']);
}

// ============================================================
// CANONICAL AUTH
// ============================================================
$isLoggedIn = false; $currentUser = null; $role = 'guest'; $userId = null; $userName = 'Guest'; $userLocation = 'Nairobi'; $userPhone = ''; $userEmail = '';

if (isset($_SESSION['user']['id'])) {
    $userId = (int)$_SESSION['user']['id'];
    
    // CRITICAL FIX: Ensure the user actually exists in the database!
    $dbUser = db_get_row("SELECT id, name, role, location, phone, email, is_active, complaint_count, deactivated_until, permanent_ban, verification_status FROM users WHERE id = ?", [$userId]);

    if (!$dbUser) {
        // The user was deleted from the database. Destroy the session and kick them out!
        $_SESSION = []; 
        session_destroy();
        header('Location: login.php?msg=' . urlencode('Your account has been permanently deleted.'));
        exit;
    }

    if ((int)$dbUser['is_active'] === 1) {
        $_SESSION['user'] = ['id'=>(int)$dbUser['id'],'name'=>$dbUser['name'],'role'=>$dbUser['role'],'location'=>$dbUser['location'] ?? 'Nairobi','phone'=>$dbUser['phone'] ?? '','email'=>$dbUser['email'] ?? ''];
        $currentUser = $dbUser; $role = $dbUser['role']; $userName = $dbUser['name']; $userLocation = $dbUser['location'] ?? 'Nairobi'; $userPhone = $dbUser['phone'] ?? ''; $userEmail = $dbUser['email'] ?? ''; $isLoggedIn = true;
    } elseif ($dbUser && (int)$dbUser['permanent_ban'] === 0 && !empty($dbUser['deactivated_until']) && strtotime($dbUser['deactivated_until']) <= time()) {
        db_update('users', ['is_active' => 1], 'id = ?', [$userId]);
        $dbUser['is_active'] = 1;
        $_SESSION['user'] = ['id'=>(int)$dbUser['id'],'name'=>$dbUser['name'],'role'=>$dbUser['role'],'location'=>$dbUser['location'] ?? 'Nairobi','phone'=>$dbUser['phone'] ?? '','email'=>$dbUser['email'] ?? ''];
        $currentUser = $dbUser; $role = $dbUser['role']; $userName = $dbUser['name']; $userLocation = $dbUser['location'] ?? 'Nairobi'; $userPhone = $dbUser['phone'] ?? ''; $userEmail = $dbUser['email'] ?? ''; $isLoggedIn = true;
        if (function_exists('notifyUser')) notifyUser($userId, 'account_reactivated', '✅ Account reactivated', "Your suspension has ended.");
    } else {
        $_SESSION = []; session_regenerate_id(true);
        header('Location: login.php?msg=' . urlencode('Your account has been deactivated.')); exit;
    }
}

if (!$isLoggedIn) {
    header('Location: login.php?msg=' . urlencode('Please login to access your dashboard.'));
    exit;
}

if ($isLoggedIn && !verifySessionFingerprint()) {
    $_SESSION = []; session_regenerate_id(true);
    header('Location: login.php?msg=' . urlencode('Session security check failed. Please login again.')); exit;
}
if ($isLoggedIn && ($role === 'admin' || $role === 'super_admin')) { header('Location: super_admin_dashboard.php'); exit; }

if (isset($_GET['logout'])) {
    $_SESSION = []; session_regenerate_id(true);
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
    }
    session_destroy(); header('Location: login.php'); exit;
}

$csrf_token = generateCSRFToken();

// ============ SAFE COLUMN DETECTION ============
function hasColumn($table, $column) {
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    try { $exists = (bool)db_get_value("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?", [$table, $column]); }
    catch (Exception $e) { $exists = false; }
    return $cache[$key] = $exists;
}

function isSellerRole($role) { return in_array($role, ['farmer','input_seller','seller'], true); }

// ============ HELPERS ============
if (!function_exists('getPaymentMethodLabel')) {
    function getPaymentMethodLabel($method) { $labels = ['mpesa' => '📱 M-Pesa', 'airtel' => '📱 Airtel Money', 'bank' => '🏦 Bank Transfer', 'cash' => '💵 Cash']; return $labels[$method] ?? '💰 Multiple'; }
}
if (!function_exists('getServiceFee')) {
    function getServiceFee($amount, $discountPct = 0) {
        // TESTING BYPASS: Make service fee 0 for amounts between 0 and 100
        if ($amount >= 0 && $amount <= 100) {
            return 0;
        }

        $fees = [[0,999,97],[1000,9999,185],[10000,19999,360],[20000,29999,712],[30000,39999,1412],[40000,49999,2746],[50000,59999,4800],[60000,69999,5600],[70000,79999,7970],[80000,89999,9986],[90000,99999,12659],[100000,124999,15850],[125000,149999,18010],[150000,199999,20063],[200000,274999,22948],[275000,349999,25070],[350000,499999,27289],[500000,749999,29399],[750000,999999,32021],[1000000,4999999,33329],[5000000,19999999,35698],[20000000,99999999,38030],[100000000,PHP_INT_MAX,41000]];
        $fee = 41000;
        foreach($fees as $f) if($amount>=$f[0]&&$amount<=$f[1]) { $fee = $f[2]; break; }
        return $discountPct > 0 ? round($fee * (1 - $discountPct/100), 2) : $fee;
    }
}
if (!function_exists('notifyUser')) {
    function notifyUser($userId, $type, $title, $message) { try { db_insert('notifications', ['notification_id'=>'NOT'.date('Ymd').rand(1000,9999),'user_id'=>$userId,'type'=>$type,'title'=>$title,'message'=>$message,'is_read'=>0,'created_at'=>date('Y-m-d H:i:s')]); } catch (Exception $e) {} }
}
if (!function_exists('getUnreadNotifications')) {
    function getUnreadNotifications($userId, $limit = 10) { try { return db_get_rows("SELECT * FROM notifications WHERE user_id=? AND is_read=0 ORDER BY created_at DESC LIMIT ?", [$userId, $limit]) ?: []; } catch (Exception $e) { return []; } }
}
if (!function_exists('getAllNotifications')) {
    function getAllNotifications($userId, $limit = 50) { try { return db_get_rows("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT ?", [$userId, $limit]) ?: []; } catch (Exception $e) { return []; } }
}
if (!function_exists('getUnreadCount')) {
    function getUnreadCount($userId) { try { return (int)db_get_value("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0", [$userId]); } catch (Exception $e) { return 0; } }
}
if (!function_exists('markAllNotificationsRead')) {
    function markAllNotificationsRead($userId) { try { db_query("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0", [$userId]); return true; } catch (Exception $e) { return false; } }
}
if (!function_exists('getUnreadMessageCount')) {
    function getUnreadMessageCount($userId) { try { return (int)db_get_value("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0", [$userId]); } catch (Exception $e) { return 0; } }
}
if (!function_exists('getUserConversations')) {
    function getUserConversations($userId) {
        try { return db_get_rows("SELECT c.*, p.name as product_name, p.price as product_price, p.id as product_id, u1.name as buyer_name, u2.name as seller_name, u1.phone as buyer_phone, u2.phone as seller_phone, (SELECT COUNT(*) FROM messages WHERE conversation_id = c.id AND receiver_id = ? AND is_read = 0) as unread_count, (SELECT message FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) as last_message, (SELECT created_at FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) as last_message_time, (SELECT sender_id FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) as last_sender_id FROM conversations c JOIN products p ON c.product_id = p.id JOIN users u1 ON c.buyer_id = u1.id JOIN users u2 ON c.seller_id = u2.id WHERE c.buyer_id = ? OR c.seller_id = ? ORDER BY last_message_time DESC", [$userId, $userId, $userId]) ?: []; }
        catch (Exception $e) { return []; }
    }
}
if (!function_exists('getConversationMessages')) {
    function getConversationMessages($conversationId, $userId) {
        try { db_query("UPDATE messages SET is_read = 1 WHERE conversation_id = ? AND receiver_id = ?", [$conversationId, $userId]); return db_get_rows("SELECT m.*, u.name as sender_name FROM messages m JOIN users u ON m.sender_id = u.id WHERE m.conversation_id = ? ORDER BY m.created_at ASC", [$conversationId]) ?: []; }
        catch (Exception $e) { return []; }
    }
}
if (!function_exists('getOrCreateConversation')) {
    function getOrCreateConversation($productId, $buyerId, $sellerId) {
        try {
            $existing = db_get_row("SELECT id FROM conversations WHERE product_id = ? AND buyer_id = ? AND seller_id = ?", [$productId, $buyerId, $sellerId]);
            if ($existing && isset($existing['id'])) return (int)$existing['id'];
            $result = db_insert('conversations', ['product_id'=>$productId,'buyer_id'=>$buyerId,'seller_id'=>$sellerId,'last_message_at'=>date('Y-m-d H:i:s'),'is_active'=>1,'created_at'=>date('Y-m-d H:i:s')]);
            if (is_numeric($result) && $result > 0) return (int)$result;
            $newId = (int)db_get_value("SELECT id FROM conversations WHERE product_id = ? AND buyer_id = ? AND seller_id = ? ORDER BY id DESC LIMIT 1", [$productId, $buyerId, $sellerId]);
            return $newId;
        } catch (Exception $e) { return 0; }
    }
}
if (!function_exists('sendMessage')) {
    function sendMessage($conversationId, $senderId, $receiverId, $message, $messageType = 'normal') {
        try {
            db_insert('messages', ['conversation_id'=>$conversationId,'sender_id'=>$senderId,'receiver_id'=>$receiverId,'message'=>$message,'message_type'=>$messageType,'is_read'=>0,'created_at'=>date('Y-m-d H:i:s')]);
            db_query("UPDATE conversations SET last_message_at = NOW() WHERE id = ?", [$conversationId]);
            $conversation = db_get_row("SELECT c.*, p.name as product_name FROM conversations c JOIN products p ON c.product_id = p.id WHERE c.id = ?", [$conversationId]);
            if ($conversation) {
                $sender = db_get_row("SELECT name FROM users WHERE id = ?", [$senderId]);
                notifyUser($receiverId, 'new_message', '💬 New Message', "{$sender['name']} sent you a message about \"{$conversation['product_name']}\"");
            }
            return true;
        } catch (Exception $e) { return false; }
    }
}
if (!function_exists('logAudit')) {
    function logAudit($userId, $action, $entityType, $entityId, $details = '') {
        try { db_insert('audit_logs', ['log_id'=>'LOG'.date('YmdHis').rand(100,999),'user_id'=>$userId,'action'=>$action,'entity_type'=>$entityType,'entity_id'=>$entityId,'details'=>$details,'ip_address'=>$_SERVER['REMOTE_ADDR']??'127.0.0.1','created_at'=>date('Y-m-d H:i:s')]); } catch (Exception $e) {}
    }
}
if (!function_exists('getStatusLabel')) {
    function getStatusLabel($status) { $labels = ['pending_payment'=>'⏳ Pending Payment','payment_held'=>'🔒 In Escrow','confirmed'=>'✅ Verified','dispatched'=>'🚚 In Transit','completed'=>'💰 Complete','refund_requested'=>'🔴 Disputed','refunded'=>'↩️ Refunded']; return $labels[$status] ?? $status; }
}
if (!function_exists('getStatusClass')) {
    function getStatusClass($status) { $classes = ['pending_payment'=>'warning','payment_held'=>'warning','confirmed'=>'info','dispatched'=>'info','completed'=>'success','refund_requested'=>'danger','refunded'=>'danger']; return $classes[$status] ?? 'warning'; }
}
if (!function_exists('getSellerStatusLabel')) {
    function getSellerStatusLabel($status) { $labels = ['pending_payment'=>'⏳ Awaiting Payment','payment_held'=>'🔒 In Escrow','confirmed'=>'✅ Ready','dispatched'=>'🚚 In Transit','completed'=>'💰 Paid','refund_requested'=>'🔴 Disputed','refunded'=>'↩️ Refunded']; return $labels[$status] ?? $status; }
}
if (!function_exists('trendDelta')) {
    function trendDelta($current, $previous) { if ($previous == 0 && $current == 0) return ['pct'=>0,'dir'=>'flat']; if ($previous == 0) return ['pct'=>100,'dir'=>'up']; $pct = round((($current-$previous)/$previous)*100, 1); return ['pct'=>abs($pct),'dir'=>$pct>0?'up':($pct<0?'down':'flat')]; }
}
if (!function_exists('timeAgo')) {
    function timeAgo($datetime) { if (!$datetime) return ''; $diff = time() - strtotime($datetime); if ($diff < 60) return 'Just now'; if ($diff < 3600) return floor($diff/60).'m ago'; if ($diff < 86400) return floor($diff/3600).'h ago'; if ($diff < 604800) return floor($diff/86400).'d ago'; return date('M d', strtotime($datetime)); }
}

// ★ PHOTO UPLOAD — safe handler for optional product image
if (!function_exists('handleProductImageUpload')) {
    function handleProductImageUpload($fileKey, $pidPrefix = 'PRD') {
        if (empty($_FILES[$fileKey]['name']) || ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok'=>true,'path'=>null,'mime'=>null,'size'=>null];
        }
        $upload = $_FILES[$fileKey];
        $maxBytes = 5 * 1024 * 1024;
        $allowedMimes = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];

        if ($upload['error'] !== UPLOAD_ERR_OK) return ['ok'=>false,'error'=>"Upload failed (code {$upload['error']}). Try a smaller image."];
        if ($upload['size'] > $maxBytes) return ['ok'=>false,'error'=>"Image is too large. Maximum size is 5 MB."];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($upload['tmp_name']) ?: '';
        if (!isset($allowedMimes[$mime])) return ['ok'=>false,'error'=>"Invalid image type. Use JPG, PNG, WEBP or GIF."];
        if (!@getimagesize($upload['tmp_name'])) return ['ok'=>false,'error'=>"File is not a valid image."];
        $ext = $allowedMimes[$mime];
        $uploadDir = __DIR__ . '/uploads/products/';
        if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
        $filename = $pidPrefix . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $destPath = $uploadDir . $filename;
        if (!move_uploaded_file($upload['tmp_name'], $destPath)) return ['ok'=>false,'error'=>"Could not save image. Check uploads/ folder permissions."];

        if (function_exists('imagecreatefromjpeg')) {
            $info = @getimagesize($destPath);
            if ($info && ($info[0] > 1600 || $info[1] > 1600)) {
                $ratio = min(1600 / $info[0], 1600 / $info[1]);
                $nw = (int)($info[0] * $ratio);
                $nh = (int)($info[1] * $ratio);
                $src = null;
                switch ($mime) {
                    case 'image/jpeg': $src = @imagecreatefromjpeg($destPath); break;
                    case 'image/png':  $src = @imagecreatefrompng($destPath);  break;
                    case 'image/webp': $src = @imagecreatefromwebp($destPath); break;
                    case 'image/gif':  $src = @imagecreatefromgif($destPath);  break;
                }
                if ($src) {
                    $dst = imagecreatetruecolor($nw, $nh);
                    if ($mime === 'image/png' || $mime === 'image/gif') { imagealphablending($dst, false); imagesavealpha($dst, true); }
                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $info[0], $info[1]);
                    switch ($mime) {
                        case 'image/jpeg': imagejpeg($dst, $destPath, 85); break;
                        case 'image/png':  imagepng($dst, $destPath, 8);   break;
                        case 'image/webp': imagewebp($dst, $destPath, 85); break;
                        case 'image/gif':  imagegif($dst, $destPath);      break;
                    }
                    imagedestroy($src);
                    imagedestroy($dst);
                }
            }
        }

        return ['ok'=>true,'path'=>'uploads/products/' . $filename,'mime'=>$mime,'size'=>(int)filesize($destPath)];
    }
}

// ============ ORDER SORTING ============
if (!function_exists('sortOrdersByStatusThenDate')) {
    function sortOrdersByStatusThenDate(array &$orders): void {
        $priority = ['pending_payment'=>0,'payment_held'=>1,'confirmed'=>2,'dispatched'=>3,'refund_requested'=>4,'completed'=>5,'refunded'=>6];
        usort($orders, function ($a, $b) use ($priority) {
            $pa = $priority[$a['status'] ?? ''] ?? 99; $pb = $priority[$b['status'] ?? ''] ?? 99;
            if ($pa !== $pb) return $pa <=> $pb;
            return strtotime($b['ordered_at'] ?? $b['created_at'] ?? '1970-01-01') <=> strtotime($a['ordered_at'] ?? $a['created_at'] ?? '1970-01-01');
        });
    }
}

// ============ DELIVERY NOTES & GRN ============
if (!function_exists('getUserDeliveryNotes')) {
    function getUserDeliveryNotes($userId, $limit = 100) {
        if (!$userId) return [];
        try { return db_get_rows("SELECT dn.*, o.order_id AS order_num FROM delivery_notes dn LEFT JOIN orders o ON dn.order_id = o.id WHERE dn.seller_id = ? OR dn.buyer_id = ? OR dn.driver_user_id = ? ORDER BY dn.generated_at DESC LIMIT ?", [(int)$userId, (int)$userId, (int)$userId, (int)$limit]) ?: []; }
        catch (\Throwable $e) { return []; }
    }
}
if (!function_exists('getUserReceiptNotes')) {
    function getUserReceiptNotes($userId, $limit = 100) {
        if (!$userId) return [];
        try { return db_get_rows("SELECT grn.*, o.order_id AS order_num FROM goods_received_notes grn LEFT JOIN orders o ON grn.order_id = o.id WHERE grn.seller_id = ? OR grn.buyer_id = ? OR grn.driver_user_id = ? ORDER BY grn.generated_at DESC LIMIT ?", [(int)$userId, (int)$userId, (int)$userId, (int)$limit]) ?: []; }
        catch (\Throwable $e) { return []; }
    }
}

// ============ ESCROW STAGE ============
function escrowStage($order) {
    if (!$order) return 1;
    $status = $order['status'] ?? '';
    if ($status === 'completed' || !empty($order['funds_released'])) return 6;
    if ($status === 'refunded' || $status === 'refund_requested' || !empty($order['dispute'])) return 0;
    if (!empty($order['receipt_note_id']) || $status === 'confirmed') return 5;
    if (!empty($order['delivery_note_id']) || !empty($order['dispatched']) || $status === 'dispatched') return 4;
    if (!empty($order['payment_verified']) || $status === 'payment_held') return 3;
    if ($status === 'pending_payment' && !empty($order['payment_status']) && in_array(strtolower($order['payment_status']), ['paid','pending_verification','submitted'], true)) return 2;
    return 1;
}
function renderEscrowBar($order = null) {
    $stage = $order ? escrowStage($order) : 1;
    $isRefund = ($stage === 0);
    $steps = [1=>['Pay','fa-credit-card'],2=>['Verify','fa-user-shield'],3=>['Escrow','fa-lock'],4=>['Dispatch','fa-truck'],5=>['Confirm','fa-signature'],6=>['Released','fa-check-double']];
    $html = '<div class="escrow-flow">';
    if ($isRefund) {
        $html .= '<strong style="margin-right:.4rem">🔴 ESCROW:</strong> <span class="escrow-step" style="background:#FFD6D6;color:#A4161A;border-color:#A4161A;font-weight:700">DISPUTED / REFUNDED</span>';
    } else {
        $html .= '<strong style="margin-right:.4rem">🔒 ESCROW:</strong> ';
        $i = 0;
        foreach ($steps as $n => $s) {
            if ($i > 0) $html .= '<span class="escrow-arrow">→</span>';
            $cls = ($n < $stage) ? 'done' : (($n === $stage) ? 'active' : '');
            $html .= '<span class="escrow-step ' . $cls . '"><i class="fas ' . $s[1] . '"></i> ' . $n . '. ' . $s[0] . '</span>';
            $i++;
        }
    }
    return $html . '</div>';
}

// ============ REVIEWS & VEHICLES ============
function recalcUserRewards($userId) {
    try {
        $row = db_get_row("SELECT COUNT(*) AS cnt, COALESCE(AVG(rating),0) AS avg_rating FROM user_ratings WHERE rated_user_id = ?", [$userId]) ?: ['cnt'=>0,'avg_rating'=>0];
        $cnt = (int)$row['cnt']; $avg = round((float)$row['avg_rating'], 2);
        $tier = 'bronze'; $discount = 0;
        if ($cnt >= 50 && $avg >= 4.7) { $tier = 'platinum'; $discount = 10; }
        elseif ($cnt >= 25 && $avg >= 4.5) { $tier = 'gold'; $discount = 7; }
        elseif ($cnt >= 10 && $avg >= 4.2) { $tier = 'silver'; $discount = 4; }
        elseif ($cnt >= 3) { $tier = 'bronze'; $discount = 2; }
        db_query("INSERT INTO user_rewards (user_id, review_count, total_reviews, avg_rating, discount_pct, tier) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE review_count = VALUES(review_count), total_reviews = VALUES(total_reviews), avg_rating = VALUES(avg_rating), discount_pct = VALUES(discount_pct), tier = VALUES(tier)", [$userId, $cnt, $cnt, $avg, $discount, $tier]);
        return ['tier'=>$tier, 'discount_pct'=>$discount, 'reviews'=>$cnt, 'avg'=>$avg];
    } catch (Exception $e) { return ['tier'=>'bronze','discount_pct'=>0,'reviews'=>0,'avg'=>0]; }
}
function getUserRewards($userId) {
    try { $r = db_get_row("SELECT * FROM user_rewards WHERE user_id = ?", [$userId]); if ($r) return $r; } catch (Exception $e) {}
    return ['tier'=>'bronze','discount_pct'=>0,'review_count'=>0,'avg_rating'=>0];
}
function getVehicleFuelDefaults($vehicleType) {
    $specs = ['motorcycle'=>['kmpl'=>45.0,'tank'=>12,'fuel'=>180.00,'label'=>'Motorcycle (boda)'],'tuk_tuk'=>['kmpl'=>30.0,'tank'=>8,'fuel'=>180.00,'label'=>'Tuk-tuk'],'car'=>['kmpl'=>15.0,'tank'=>45,'fuel'=>185.00,'label'=>'Car / Saloon'],'pickup'=>['kmpl'=>10.0,'tank'=>65,'fuel'=>185.00,'label'=>'Pickup truck'],'van'=>['kmpl'=>12.0,'tank'=>70,'fuel'=>185.00,'label'=>'Van'],'truck'=>['kmpl'=>5.5,'tank'=>150,'fuel'=>185.00,'label'=>'Lorry / Truck'],'bicycle'=>['kmpl'=>9999,'tank'=>0,'fuel'=>0.00,'label'=>'Bicycle']];
    return $specs[$vehicleType] ?? $specs['van'];
}
function calculateDeliveryCost($driver, $distanceKm, $vehicleTypeOverride = null) {
    $vehicleType = $vehicleTypeOverride ?? $driver['vehicle_type'] ?? 'van';
    $specs = getVehicleFuelDefaults($vehicleType);
    $kmpl  = (float)($driver['fuel_consumption_kmpl'] ?? $specs['kmpl']); if ($kmpl <= 0) $kmpl = $specs['kmpl'];
    $fuelP = (float)($driver['fuel_price_per_litre'] ?? $specs['fuel']);
    $fuelLitres = $distanceKm > 0 ? ($distanceKm / $kmpl) : 0;
    $fuelCost   = round($fuelLitres * $fuelP, 2);
    $baseFee     = (float)($driver['base_fee'] ?? 50);
    $perKmRate   = (float)($driver['fuel_rate_per_km'] ?? 25);
    $distanceFee = round($distanceKm * $perKmRate, 2);
    $gross       = $baseFee + $distanceFee;
    $minEarning  = round($fuelCost * 1.40, 2);
    $driverEarning = max($gross, $minEarning);
    return ['distance_km'=>$distanceKm,'vehicle_type'=>$vehicleType,'vehicle_label'=>$specs['label'],'kmpl'=>$kmpl,'fuel_price_per_litre'=>$fuelP,'fuel_litres'=>round($fuelLitres,3),'fuel_cost'=>$fuelCost,'base_fee'=>$baseFee,'per_km_rate'=>$perKmRate,'distance_fee'=>$distanceFee,'driver_earning'=>round($driverEarning,2),'platform_fee'=>round($driverEarning*0.12,2)];
}

// ============ DRIVER HELPERS ============
function haversineKm($lat1, $lng1, $lat2, $lng2) { if (!$lat1 || !$lng1 || !$lat2 || !$lng2) return 0; $R=6371; $dLat=deg2rad($lat2-$lat1); $dLng=deg2rad($lng2-$lng1); $a=sin($dLat/2)**2+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLng/2)**2; return round($R*2*atan2(sqrt($a), sqrt(1-$a)), 2); }
function calcDriverEarnings($distanceKm, $driver, $route = null) { $baseFee = $route['base_fee'] ?? $driver['base_fee'] ?? 50; $perKm = $route['per_km_rate'] ?? $driver['fuel_rate_per_km'] ?? 25; $distFee = $distanceKm * $perKm; return ['base_fee'=>round($baseFee,2),'distance_fee'=>round($distFee,2),'total'=>round($baseFee+$distFee,2)]; }

function computeDeliveryEconomics($assignmentId, $driverData) {
    $a = db_get_row("SELECT da.*, o.id AS order_pk, o.order_id AS order_num, o.product_name, o.quantity, o.pickup_lat, o.pickup_lng, o.pickup_address, o.dropoff_lat, o.dropoff_lng, o.dropoff_address, o.buyer_id, o.seller_id, us.name AS seller_name, us.location AS seller_location, ub.name AS buyer_name, ub.location AS buyer_location, d.current_lat AS drv_lat, d.current_lng AS drv_lng FROM delivery_assignments da JOIN orders o ON da.order_id = o.id LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id LEFT JOIN drivers d ON da.driver_id = d.id WHERE da.id = ?", [$assignmentId]);
    if (!$a) return null;
    $mainKm = getRealDrivingDistance((float)$a['pickup_lat'], (float)$a['pickup_lng'], (float)$a['dropoff_lat'], (float)$a['dropoff_lng']);
    $drvToPickup = 0;
    if ($a['drv_lat'] && $a['drv_lng'] && $a['pickup_lat']) { $drvToPickup = getRealDrivingDistance((float)$a['drv_lat'], (float)$a['drv_lng'], (float)$a['pickup_lat'], (float)$a['pickup_lng']); }
    $cost = calculateDeliveryCost($driverData, $mainKm);
    $safeCols = ['pickup_to_dropoff_km','driver_to_pickup_km','planned_distance_km','fuel_litres_est','fuel_cost_est','driver_wage_est'];
    $existing = [];
    try { $cols = array_column(db_get_rows("SHOW COLUMNS FROM delivery_assignments") ?: [], 'Field'); foreach ($safeCols as $c) if (in_array($c, $cols)) $existing[$c] = true; } catch (Exception $e) {}
    $payload = [];
    if (isset($existing['pickup_to_dropoff_km'])) $payload['pickup_to_dropoff_km'] = $mainKm;
    if (isset($existing['driver_to_pickup_km']))  $payload['driver_to_pickup_km']  = $drvToPickup;
    if (isset($existing['planned_distance_km']))  $payload['planned_distance_km']  = $mainKm;
    if (isset($existing['fuel_litres_est']))      $payload['fuel_litres_est']      = $cost['fuel_litres'];
    if (isset($existing['fuel_cost_est']))        $payload['fuel_cost_est']        = $cost['fuel_cost'];
    if (isset($existing['driver_wage_est']))      $payload['driver_wage_est']      = $cost['driver_earning'];
    if (!empty($payload)) { try { db_update('delivery_assignments', $payload, 'id = ?', [$assignmentId]); } catch (Exception $e) {} }
    return ['main_km'=>$mainKm,'driver_to_pickup'=>$drvToPickup,'product_name'=>$a['product_name'],'quantity'=>$a['quantity'],'unit'=>$a['unit'] ?? 'unit','seller_name'=>$a['seller_name'],'seller_location'=>$a['seller_location'],'pickup_address'=>$a['pickup_address'],'pickup_lat'=>$a['pickup_lat'],'pickup_lng'=>$a['pickup_lng'],'buyer_name'=>$a['buyer_name'],'buyer_location'=>$a['buyer_location'],'dropoff_address'=>$a['dropoff_address'],'dropoff_lat'=>$a['dropoff_lat'],'dropoff_lng'=>$a['dropoff_lng'],'fuel_litres'=>$cost['fuel_litres'],'fuel_cost'=>$cost['fuel_cost'],'driver_wage'=>$cost['driver_earning'],'kmpl'=>$cost['kmpl'],'vehicle_label'=>$cost['vehicle_label']];
}

function getDriverActiveAssignment($driverId) {
    $hasUnit = hasColumn('orders','unit') ? "o.unit" : "NULL AS unit";
    $row = db_get_row("SELECT da.*, o.order_id AS order_num, o.product_name, o.quantity, {$hasUnit}, o.buyer_name, o.buyer_id, o.seller_id, o.pickup_code, o.buyer_collect_code, o.pickup_lat AS order_pickup_lat, o.pickup_lng AS order_pickup_lng, o.dropoff_lat AS order_dropoff_lat, o.dropoff_lng AS order_dropoff_lng, o.pickup_address AS order_pickup_address, o.dropoff_address AS order_dropoff_address, us.name AS seller_name, us.location AS seller_location, us.phone AS seller_phone, ub.name AS buyer_name_full, ub.location AS buyer_location, ub.phone AS buyer_phone FROM delivery_assignments da JOIN orders o ON da.order_id = o.id LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE da.driver_id = ? AND da.status IN ('accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery','on_hold') ORDER BY FIELD(da.status,'accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery','on_hold'), COALESCE(da.accepted_at, da.assigned_at) DESC LIMIT 1", [$driverId]);
    return $row ?: null;
}
function getDriverPendingAssignments($driverId) {
    $hasUnit = hasColumn('orders','unit') ? "o.unit" : "NULL AS unit";
    return db_get_rows("SELECT da.*, o.order_id AS order_num, o.product_name, o.quantity, {$hasUnit}, o.buyer_name, o.pickup_lat, o.pickup_lng, o.pickup_address, o.dropoff_lat, o.dropoff_lng, o.dropoff_address, us.name AS seller_name, us.location AS seller_location, ub.location AS buyer_location FROM delivery_assignments da JOIN orders o ON da.order_id = o.id LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE da.driver_id = ? AND da.status = 'pending' ORDER BY COALESCE(da.assigned_at, NOW()) DESC", [$driverId]) ?: [];
}
function getDriverAllAssignments($driverId) {
    $hasUnit = hasColumn('orders','unit') ? "o.unit" : "NULL AS unit";
    return db_get_rows("SELECT da.*, o.order_id AS order_num, o.product_name, o.quantity, {$hasUnit}, o.pickup_lat, o.pickup_lng, o.pickup_address, o.dropoff_lat, o.dropoff_lng, o.dropoff_address, us.name AS seller_name, us.location AS seller_location, ub.location AS buyer_location FROM delivery_assignments da JOIN orders o ON da.order_id = o.id LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE da.driver_id = ? ORDER BY FIELD(da.status, 'accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery','on_hold','cancel_requested','pending','delivered','cancelled','rejected','failed'), da.assigned_at DESC", [$driverId]) ?: [];
}
function getDriverHistory($driverId, $limit = 20) {
    return db_get_rows("SELECT da.*, o.order_id AS order_num, o.product_name FROM delivery_assignments da JOIN orders o ON da.order_id = o.id WHERE da.driver_id = ? AND da.status IN ('delivered','failed','cancelled') ORDER BY COALESCE(da.delivered_at, da.assigned_at) DESC LIMIT ?", [$driverId, $limit]) ?: [];
}
function getDriverStats($driverId) {
    $today = db_get_row("SELECT COUNT(*) AS count, COALESCE(SUM(actual_distance_km),0) AS km, COALESCE(SUM(total_earnings),0) AS earnings, COALESCE(SUM(expenses),0) AS expenses FROM delivery_assignments WHERE driver_id = ? AND DATE(COALESCE(delivered_at, assigned_at)) = CURDATE()", [$driverId]) ?: ['count'=>0,'km'=>0,'earnings'=>0,'expenses'=>0];
    $week = db_get_row("SELECT COUNT(*) AS count, COALESCE(SUM(actual_distance_km),0) AS km, COALESCE(SUM(total_earnings),0) AS earnings, COALESCE(SUM(expenses),0) AS expenses FROM delivery_assignments WHERE driver_id = ? AND YEARWEEK(COALESCE(delivered_at, assigned_at),1) = YEARWEEK(CURDATE(),1)", [$driverId]) ?: ['count'=>0,'km'=>0,'earnings'=>0,'expenses'=>0];
    $month = db_get_row("SELECT COUNT(*) AS count, COALESCE(SUM(actual_distance_km),0) AS km, COALESCE(SUM(total_earnings),0) AS earnings, COALESCE(SUM(expenses),0) AS expenses FROM delivery_assignments WHERE driver_id = ? AND MONTH(COALESCE(delivered_at, assigned_at)) = MONTH(CURDATE()) AND YEAR(COALESCE(delivered_at, assigned_at)) = YEAR(CURDATE())", [$driverId]) ?: ['count'=>0,'km'=>0,'earnings'=>0,'expenses'=>0];
    return ['today'=>$today,'week'=>$week,'month'=>$month];
}
function getDriverMessages($driverId, $limit = 60) { return db_get_rows("SELECT * FROM driver_messages WHERE driver_id = ? ORDER BY created_at ASC LIMIT ?", [$driverId, $limit]) ?: []; }

// ============ ORDER CHAT ============
function getOrderChatParticipants($orderId) {
    $o = db_get_row("SELECT buyer_id, seller_id FROM orders WHERE id = ?", [$orderId]);
    if (!$o) return [];
    $da = db_get_row("SELECT d.user_id AS driver_user_id FROM delivery_assignments da JOIN drivers d ON da.driver_id = d.id WHERE da.order_id = ? ORDER BY da.id DESC LIMIT 1", [$orderId]);
    $ids = [(int)$o['buyer_id'], (int)$o['seller_id']];
    if ($da && $da['driver_user_id']) $ids[] = (int)$da['driver_user_id'];
    return array_unique($ids);
}
function userCanAccessOrderChat($userId, $orderId) { return in_array((int)$userId, getOrderChatParticipants($orderId), true); }
function getOrderMessages($orderId, $limit = 200) { return db_get_rows("SELECT om.*, u.name AS sender_name, u.role AS sender_role FROM order_messages om JOIN users u ON om.sender_user_id = u.id WHERE om.order_id = ? ORDER BY om.created_at ASC LIMIT ?", [$orderId, $limit]) ?: []; }
function sendOrderMessage($orderId, $senderId, $senderRole, $message) {
    try {
        db_insert('order_messages', ['order_id'=>$orderId,'sender_user_id'=>$senderId,'sender_role'=>$senderRole,'message'=>$message,'is_read'=>0,'created_at'=>date('Y-m-d H:i:s')]);
        $participants = getOrderChatParticipants($orderId);
        $sender = db_get_row("SELECT name FROM users WHERE id = ?", [$senderId]);
        $o = db_get_row("SELECT order_id FROM orders WHERE id = ?", [$orderId]);
        foreach ($participants as $p) { if ((int)$p === (int)$senderId) continue; notifyUser($p, 'order_chat', '💬 New message on Order #' . ($o['order_id'] ?? ''), "{$sender['name']}: " . substr($message, 0, 120)); }
        return true;
    } catch (Exception $e) { return false; }
}

// ============ DELIVERY NOTE + GRN ============
function generateDeliveryNote($orderId, $assignmentId, $driverUserId, $conditionSeller, $conditionDriver) {
    $o = db_get_row("SELECT o.*, us.name AS seller_name, ub.name AS buyer_name FROM orders o LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE o.id = ?", [$orderId]);
    if (!$o) return ['error' => 'Order not found'];
    $drv = db_get_row("SELECT u.name AS driver_name, u.phone AS driver_phone, d.vehicle_type, d.vehicle_plate FROM drivers d JOIN users u ON d.user_id = u.id WHERE d.user_id = ?", [$driverUserId]);
    $noteNumber = 'DN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $hash = hash('sha256', $noteNumber . $orderId . $driverUserId . date('Y-m-d H:i:s'));
       $vehicle = getVehicleFuelDefaults($drv['vehicle_type'] ?? 'van');
    // Schema guaranteed by the "Ensure copy/original tracking columns exist"
    // migration block that runs at the top of this file.
    $payload = ['note_number'=>$noteNumber,'order_id'=>$orderId,'assignment_id'=>$assignmentId,'seller_id'=>(int)$o['seller_id'],'buyer_id'=>(int)$o['buyer_id'],'driver_user_id'=>(int)$driverUserId,'seller_name'=>$o['seller_name']??null,'buyer_name'=>$o['buyer_name']??null,'driver_name'=>$drv['driver_name']??null,'driver_phone'=>$drv['driver_phone']??null,'vehicle_label'=>$vehicle['label'],'vehicle_plate'=>$drv['vehicle_plate']??null,'product_name'=>$o['product_name']??null,'quantity'=>$o['quantity']??0,'unit'=>$o['unit']??null,'pickup_address'=>$o['pickup_address']??null,'dropoff_address'=>$o['dropoff_address']??null,'condition_seller'=>$conditionSeller,'condition_driver'=>$conditionDriver,'verification_hash'=>$hash,'generated_at'=>date('Y-m-d H:i:s')];
    try { $insert = db_insert('delivery_notes', $payload); } catch (Exception $e) { return ['error' => $e->getMessage()]; }
    $noteId = is_numeric($insert) && $insert > 0 ? (int)$insert : (int)db_get_value("SELECT id FROM delivery_notes WHERE note_number = ?", [$noteNumber]);
    if (!$noteId) return ['error' => 'Could not resolve note id'];
    db_update('orders', ['delivery_note_id' => $noteId], 'id = ?', [$orderId]);
    return ['id'=>$noteId, 'note_number'=>$noteNumber, 'hash'=>$hash];
}
function generateGoodsReceivedNote($orderId, $assignmentId, $driverUserId, $conditionBuyer, $conditionDriver) {
    $o = db_get_row("SELECT o.*, us.name AS seller_name, ub.name AS buyer_name FROM orders o LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE o.id = ?", [$orderId]);
    if (!$o) return ['error' => 'Order not found'];
    $drv = db_get_row("SELECT u.name AS driver_name, u.phone AS driver_phone, d.vehicle_type, d.vehicle_plate FROM drivers d JOIN users u ON d.user_id = u.id WHERE d.user_id = ?", [$driverUserId]);
    $noteNumber = 'GRN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $hash = hash('sha256', $noteNumber . $orderId . $driverUserId . date('Y-m-d H:i:s'));
    $vehicle = getVehicleFuelDefaults($drv['vehicle_type'] ?? 'van');
    // Schema guaranteed by the "Ensure copy/original tracking columns exist"
    // migration block that runs at the top of this file.
    $payload = ['note_number'=>$noteNumber,'order_id'=>$orderId,'assignment_id'=>$assignmentId,'seller_id'=>(int)$o['seller_id'],'buyer_id'=>(int)$o['buyer_id'],'driver_user_id'=>(int)$driverUserId,'seller_name'=>$o['seller_name']??null,'buyer_name'=>$o['buyer_name']??null,'driver_name'=>$drv['driver_name']??null,'driver_phone'=>$drv['driver_phone']??null,'vehicle_label'=>$vehicle['label'],'vehicle_plate'=>$drv['vehicle_plate']??null,'product_name'=>$o['product_name']??null,'quantity'=>$o['quantity']??0,'unit'=>$o['unit']??null,'pickup_address'=>$o['pickup_address']??null,'dropoff_address'=>$o['dropoff_address']??null,'condition_buyer'=>$conditionBuyer,'condition_driver'=>$conditionDriver,'verification_hash'=>$hash,'generated_at'=>date('Y-m-d H:i:s')];
    try { $insert = db_insert('goods_received_notes', $payload); } catch (Exception $e) { return ['error' => $e->getMessage()]; }
    $noteId = is_numeric($insert) && $insert > 0
        ? (int)$insert
        : (int)db_get_value("SELECT id FROM goods_received_notes WHERE note_number = ?", [$noteNumber]);
    if (!$noteId) return ['error' => 'Could not resolve note id'];
    db_update('orders', ['receipt_note_id' => $noteId], 'id = ?', [$orderId]);
    return ['id'=>$noteId, 'note_number'=>$noteNumber, 'hash'=>$hash];
}

// ============ DRIVER BOOTSTRAP ============
$driverData = null; $driverId = null;
if ($isLoggedIn && $role === 'driver') {
    $driverData = db_get_row("SELECT * FROM drivers WHERE user_id = ?", [$userId]);
    if (!$driverData) {
        try { db_insert('drivers', ['user_id'=>$userId,'vehicle_type'=>'van','is_available'=>1,'commission_rate'=>12.00,'fuel_rate_per_km'=>25.00,'base_fee'=>50.00,'created_at'=>date('Y-m-d H:i:s')]); } catch (Exception $e) {}
        $driverData = db_get_row("SELECT * FROM drivers WHERE user_id = ?", [$userId]);
    }
    if ($driverData) {
        try {
            $dcols = array_column(db_get_rows("SHOW COLUMNS FROM drivers") ?: [], 'Field');
            foreach (['vehicle_make'=>"VARCHAR(60)",'vehicle_model'=>"VARCHAR(60)",'vehicle_year'=>"INT",'fuel_consumption_kmpl'=>"DECIMAL(5,2) DEFAULT 45.00",'fuel_price_per_litre'=>"DECIMAL(8,2) DEFAULT 185.00",'license_number'=>"VARCHAR(50)",'rating'=>"DECIMAL(3,2) DEFAULT 5.00",'rating_count'=>"INT DEFAULT 0",'total_trips'=>"INT DEFAULT 0",'current_lat'=>"DECIMAL(10,7)",'current_lng'=>"DECIMAL(10,7)",'last_location_update'=>"DATETIME"] as $col => $spec) {
                if (!in_array($col, $dcols)) db_query("ALTER TABLE drivers ADD COLUMN {$col} {$spec} DEFAULT NULL");
            }
            $acols = array_column(db_get_rows("SHOW COLUMNS FROM delivery_assignments") ?: [], 'Field');
            foreach (['handover_condition'=>"VARCHAR(20)",'held_at'=>"DATETIME",'cancelled_at'=>"DATETIME",'cancel_reason'=>"TEXT",'cancel_requested_at'=>"DATETIME",'pickup_to_dropoff_km'=>"DECIMAL(10,2) DEFAULT 0",'driver_to_pickup_km'=>"DECIMAL(10,2) DEFAULT 0",'planned_distance_km'=>"DECIMAL(10,2) DEFAULT 0",'actual_distance_km'=>"DECIMAL(10,2) DEFAULT 0",'fuel_litres_est'=>"DECIMAL(10,3) DEFAULT 0",'fuel_cost_est'=>"DECIMAL(10,2) DEFAULT 0",'driver_wage_est'=>"DECIMAL(10,2) DEFAULT 0",'total_earnings'=>"DECIMAL(10,2) DEFAULT 0",'expenses'=>"DECIMAL(10,2) DEFAULT 0",'expense_notes'=>"TEXT"] as $col => $spec) {
                if (!in_array($col, $acols)) db_query("ALTER TABLE delivery_assignments ADD COLUMN {$col} {$spec} DEFAULT NULL");
            }
            $ocols = array_column(db_get_rows("SHOW COLUMNS FROM orders") ?: [], 'Field');
            foreach (['delivery_note_id'=>"INT",'receipt_note_id'=>"INT",'dispatched'=>"TINYINT(1) DEFAULT 0",'dispatched_at'=>"DATETIME",'delivered_at'=>"DATETIME",'buyer_collect_code'=>"VARCHAR(20)",'mpesa_checkout_id'=>"VARCHAR(64)",'mpesa_merchant_id'=>"VARCHAR(64)",'mpesa_receipt'=>"VARCHAR(32)",'mpesa_amount_paid'=>"DECIMAL(12,2)",'mpesa_error'=>"VARCHAR(255)",'paid_at'=>"DATETIME",'cart_group_id'=>"VARCHAR(40)"] as $col => $spec) {
                if (!in_array($col, $ocols)) db_query("ALTER TABLE orders ADD COLUMN {$col} {$spec} DEFAULT NULL");
            }
            $driverData = db_get_row("SELECT * FROM drivers WHERE user_id = ?", [$userId]);
        } catch (Exception $e) {}
    }
    $driverId = $driverData['id'] ?? null;
}

// ★ PHOTO UPLOAD — ensure product image columns exist
try {
    $pcols = array_column(db_get_rows("SHOW COLUMNS FROM products") ?: [], 'Field');
    foreach (['image_path'=>"VARCHAR(255)",'image_mime'=>"VARCHAR(50)",'image_size'=>"INT"] as $col => $spec) {
        if (!in_array($col, $pcols)) db_query("ALTER TABLE products ADD COLUMN {$col} {$spec} DEFAULT NULL");
    }
} catch (Exception $e) {}

// ============ CART TABLE (auto-create) ============
try {
    db_query("CREATE TABLE IF NOT EXISTS cart_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        product_id INT NOT NULL,
        quantity DECIMAL(12,2) NOT NULL DEFAULT 1,
        added_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_user_product (user_id, product_id),
        INDEX idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Exception $e) {}

$success = $error = '';
$showPaymentInstructions = false;
$paymentInstructionsHtml = '';
$orderReference = '';

// ============ HANDLE POST ============
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $error = "❌ Security validation failed. Please try again.";
    } else {
        $action = $_POST['action'] ?? '';

        // ---- Polling ----
        if ($action === 'get_latest_updates' && $isLoggedIn) {
            $lastCheck = $_POST['last_check'] ?? date('Y-m-d H:i:s', strtotime('-5 seconds'));
            $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 20;
            $newNotifications = db_get_rows("SELECT * FROM notifications WHERE user_id = ? AND created_at > ? ORDER BY created_at DESC LIMIT ?", [$userId, $lastCheck, $limit]) ?: [];
            $newMessages = db_get_rows("SELECT m.*, u.name as sender_name, c.product_id, p.name as product_name FROM messages m JOIN users u ON m.sender_id = u.id JOIN conversations c ON m.conversation_id = c.id JOIN products p ON c.product_id = p.id WHERE m.receiver_id = ? AND m.created_at > ? ORDER BY m.created_at DESC LIMIT ?", [$userId, $lastCheck, $limit]) ?: [];
            $orderUpdates = db_get_rows("SELECT * FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND updated_at > ? ORDER BY updated_at DESC LIMIT ?", [$userId, $userId, $lastCheck, $limit]) ?: [];
            $orderChats = db_get_rows("SELECT om.*, u.name AS sender_name FROM order_messages om JOIN users u ON om.sender_user_id = u.id WHERE om.created_at > ? AND om.order_id IN (SELECT id FROM orders WHERE buyer_id = ? OR seller_id = ?) AND om.sender_user_id != ? ORDER BY om.created_at DESC LIMIT ?", [$lastCheck, $userId, $userId, $userId, $limit]) ?: [];
            $driverMsgs = [];
            if ($role === 'driver' && $driverId) $driverMsgs = db_get_rows("SELECT * FROM driver_messages WHERE driver_id = ? AND sender_role = 'admin' AND created_at > ? ORDER BY created_at DESC LIMIT ?", [$driverId, $lastCheck, $limit]) ?: [];
            header('Content-Type: application/json');
            echo json_encode(['success'=>true,'notifications'=>$newNotifications,'messages'=>$newMessages,'orders'=>$orderUpdates,'order_chats'=>$orderChats,'driver_messages'=>$driverMsgs,'unread_count'=>getUnreadCount($userId),'unread_messages'=>getUnreadMessageCount($userId),'timestamp'=>date('Y-m-d H:i:s')]);
            exit;
        }

                    // ---- Account actions ----
        if ($action === 'request_account_deletion' && $isLoggedIn) {
            $reason = trim($_POST['reason'] ?? 'No reason provided.');
            
            // 1. Save the request to the database
            $requestId = 'ADEL-' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
            try {
                db_insert('account_deletion_requests', [
                    'request_id' => $requestId,
                    'user_id' => $userId,
                    'reason' => $reason,
                    'status' => 'pending',
                    'requested_at' => date('Y-m-d H:i:s')
                ]);
                $success = "✅ Account deletion request submitted to admin.";
            } catch (Exception $e) {
                $error = "❌ Database Error: " . $e->getMessage();
            }

            // 2. Notify Admins (Only if successful)
            if (!$error) {
                $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin', 'super_admin')") ?: [];
                foreach ($admins as $admin) notifyUser($admin['id'], 'account_deletion_request', '⚠️ Account Deletion Request', "User {$userName} (ID: {$userId}) requested deletion.\nReason: {$reason}");
                logAudit($userId, 'account_deletion_requested', 'user', $userId, "Reason: {$reason}");
            }
        }

                if ($action === 'request_data_removal' && $isLoggedIn) {
            $reason = trim($_POST['reason'] ?? 'No reason provided.');
            $dataType = $_POST['data_type'] ?? 'all'; // We still grab this, but we won't save it if the column doesn't exist
            
            // 1. Save the request to the database (Removed data_type)
            $requestId = 'DDEL-' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
            try {
                db_insert('data_deletion_requests', [
                    'request_id' => $requestId,
                    'user_id' => $userId,
                    'reason' => $reason . " (Requested Type: " . $dataType . ")", // Append type to reason just in case
                    'status' => 'pending',
                    'requested_at' => date('Y-m-d H:i:s')
                ]);
                $success = "✅ Data removal request submitted to admin.";
            } catch (Exception $e) {
                $error = "❌ Database Error: " . $e->getMessage();
            }

            // 2. Notify Admins (Only if successful)
            if (!$error) {
                $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin', 'super_admin')") ?: [];
                foreach ($admins as $admin) notifyUser($admin['id'], 'data_removal_request', '🗑️ Data Removal Request', "User {$userName} requested removal.\nReason: {$reason}");
                logAudit($userId, 'data_removal_requested', 'user', $userId, "Reason: {$reason}");
            }
        }        if ($action === 'report_dispute' && $isLoggedIn) {
            $orderId = trim($_POST['order_id']);
            $disputeReason = trim($_POST['dispute_reason'] ?? 'No reason provided.');
            $order = db_get_row("SELECT * FROM orders WHERE order_id = ? AND (buyer_id = ? OR seller_id = ?)", [$orderId, $userId, $userId]);
            if ($order) {
                db_update('orders', ['dispute'=>1,'dispute_reason'=>$disputeReason,'status'=>'refund_requested','dispute_at'=>date('Y-m-d H:i:s')], 'id = ?', [$order['id']]);
                $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin', 'super_admin')") ?: [];
                foreach ($admins as $admin) notifyUser($admin['id'], 'dispute_reported', '🔴 New Dispute', "Order #{$order['order_id']}\nReason: {$disputeReason}");
                $success = "🔴 Dispute reported!";
            } else $error = "❌ Order not found.";
        }

        // ---- Messages ----
        if ($action === 'send_message' && $isLoggedIn) {
            $conversationId = intval($_POST['conversation_id']);
            $message = trim($_POST['message']);
            $conversation = db_get_row("SELECT * FROM conversations WHERE id = ?", [$conversationId]);
            if ($conversation) {
                $receiverId = ($conversation['buyer_id'] == $userId) ? $conversation['seller_id'] : $conversation['buyer_id'];
                if (strlen($message) >= 3) { if (sendMessage($conversationId, $userId, $receiverId, $message)) $success = "✅ Message sent!"; else $error = "❌ Failed."; }
                else $error = "❌ Message too short.";
            } else $error = "❌ Conversation not found.";
        }
        if ($action === 'start_conversation' && $isLoggedIn) {
            $productId = intval($_POST['product_id']);
            $sellerId = intval($_POST['seller_id']);
            $initialMessage = trim($_POST['initial_message'] ?? 'Hello, I\'m interested in your product.');
            if (strlen($initialMessage) < 3) $error = "❌ Message too short.";
            else {
                $conversationId = getOrCreateConversation($productId, $userId, $sellerId);
                if ($conversationId) { sendMessage($conversationId, $userId, $sellerId, $initialMessage); header('Location: dashboard.php?section=messages&conversation=' . $conversationId); exit; }
                else $error = "❌ Failed to start conversation.";
            }
        }

        // ---- Order chat ----
        if ($action === 'send_order_message' && $isLoggedIn) {
            $orderId = (int)($_POST['order_id'] ?? 0);
            $message = trim($_POST['message'] ?? '');
            if (!userCanAccessOrderChat($userId, $orderId)) $error = "❌ No access.";
            elseif (strlen($message) < 2) $error = "❌ Message too short.";
            else {
                if (sendOrderMessage($orderId, $userId, $role, $message)) {
                    if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])) { header('Content-Type: application/json'); echo json_encode(['ok'=>true,'message'=>$message,'sender'=>$userName,'created_at'=>date('Y-m-d H:i:s')]); exit; }
                    $success = "✅ Message sent to order chat.";
                } else $error = "❌ Failed to send.";
            }
        }

        // ---- Buyer purchase (STK PUSH) ----
        if ($action === 'initiate_stk_payment' && $isLoggedIn) {
            require_once 'mpesa_stk.php';
            $product = db_get_row("SELECT p.*, u.name AS seller_name FROM products p JOIN users u ON p.seller_id = u.id WHERE p.id = ? AND p.is_available = 1 AND p.quantity > 0", [$_POST['product_id']]);
            $qty   = (float)($_POST['quantity'] ?? 0);
            $phone = trim($_POST['phone'] ?? '');

            if (!$product || $product['seller_id'] == $userId) $error = "❌ Invalid product.";
            elseif ($qty <= 0 || $qty > $product['quantity']) $error = "❌ Invalid quantity.";
            elseif (!preg_match('/^(?:\+?254|0)?(7[0-9]{8}|1[0-9]{8})$/', $phone)) $error = "❌ Enter a valid Safaricom number (e.g., 0712345678 or 0112345678).";
            else {
                $sub = $product['price'] * $qty;
                $buyerRewards = getUserRewards($userId);
                $sf  = getServiceFee($sub, (float)($buyerRewards['discount_pct'] ?? 0));
                $tot = $sub + $sf;
                $oid = 'ORD' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
                $code = strtoupper(substr(md5(uniqid()), 0, 6));

                $orderData = [
                    'order_id'        => $oid,
                    'buyer_id'        => $userId,
                    'buyer_name'      => $userName,
                    'seller_id'       => $product['seller_id'],
                    'product_id'      => $product['id'],
                    'product_name'    => $product['name'],
                    'quantity'        => $qty,
                    'unit_price'      => $product['price'],
                    'subtotal'        => $sub,
                    'service_fee'     => $sf,
                    'total_amount'    => $tot,
                    'pickup_code'     => $code,
                    'payment_method'  => 'mpesa',
                    'payment_verified'=> 0,
                    'funds_released'  => 0,
                    'dispatched'      => 0,
                    'dispute'         => 0,
                    'pickup_lat'      => $product['pickup_lat'] ?? null,
                    'pickup_lng'      => $product['pickup_lng'] ?? null,
                    'pickup_address'  => trim(($product['village'] ?? '') . ', ' . ($product['ward'] ?? '') . ', ' . ($product['sub_county'] ?? '') . ', ' . ($product['county'] ?? ''), ', '),
                ];

                $stk = mpesa_stk_push($phone, $tot, $oid, 'Order ' . $oid);
                $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';

                if ($stk['ok']) {
                    db_insert('pending_payments', [
                        'checkout_request_id' => $stk['checkout_request_id'],
                        'buyer_id'            => $userId,
                        'total_amount'        => $tot,
                        'order_data'          => json_encode($orderData),
                        'created_at'          => date('Y-m-d H:i:s')
                    ]);

                    if ($isAjax) {
                        header('Content-Type: application/json');
                        echo json_encode([
                            'ok'                  => true,
                            'checkout_request_id' => $stk['checkout_request_id'],
                            'order_id'            => $oid,
                            'total_amount'        => $tot,
                            'phone'               => $phone,
                        ]);
                        exit;
                    }

                    $success = "📱 STK prompt sent to {$phone}. Enter your M-Pesa PIN to pay KES " . number_format($tot,0) . ".\nOrder #{$oid} — do not close this page.";
                } else {
                    if ($isAjax) {
                        header('Content-Type: application/json');
                        echo json_encode([
                            'ok'    => false,
                            'error' => $stk['error'] ?? 'M-Pesa prompt failed.',
                        ]);
                        exit;
                    }
                    $error = "❌ M-Pesa prompt failed: " . htmlspecialchars($stk['error'] ?? 'unknown') . ". Try again.";
                }
            }
        }

// ---- Buyer purchase via CARD (Paystack) ----
if ($action === 'initiate_card_payment' && $isLoggedIn) {
    require_once 'payment_gateway.php';

    $product = db_get_row(
        "SELECT p.*, u.name AS seller_name
         FROM products p JOIN users u ON p.seller_id = u.id
         WHERE p.id = ? AND p.is_available = 1 AND p.quantity > 0",
        [$_POST['product_id'] ?? 0]
    );
    $qty = (float)($_POST['quantity'] ?? 0);

    if (!$product || (int)$product['seller_id'] === (int)$userId) {
        $error = "❌ Invalid product.";
    } elseif ($qty <= 0 || $qty > (float)$product['quantity']) {
        $error = "❌ Invalid quantity.";
    } else {
        $sub = (float)$product['price'] * $qty;
        $buyerRewards = getUserRewards($userId);
        $sf  = getServiceFee($sub, (float)($buyerRewards['discount_pct'] ?? 0));
        $tot = $sub + $sf;
        $oid = 'ORD' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
        $code = strtoupper(substr(md5(uniqid()), 0, 6));

        $orderRow = [
            'order_id'         => $oid,
            'buyer_id'         => $userId,
            'buyer_name'       => $userName,
            'seller_id'        => $product['seller_id'],
            'product_id'       => $product['id'],
            'product_name'     => $product['name'],
            'quantity'         => $qty,
            'unit_price'       => $product['price'],
            'subtotal'         => $sub,
            'service_fee'      => $sf,
            'total_amount'     => $tot,
            'pickup_code'      => $code,
            'payment_method'   => 'card',
            'payment_status'   => 'pending',
            'payment_verified' => 0,
            'funds_released'   => 0,
            'dispatched'       => 0,
            'dispute'          => 0,
            'status'           => 'pending_payment',
            'ordered_at'       => date('Y-m-d H:i:s'),
            'pickup_lat'       => $product['pickup_lat'] ?? null,
            'pickup_lng'       => $product['pickup_lng'] ?? null,
            'pickup_address'   => trim(($product['village'] ?? '') . ', ' . ($product['ward'] ?? '') . ', ' . ($product['sub_county'] ?? '') . ', ' . ($product['county'] ?? ''), ', '),
        ];

        $checkout = createCardCheckout([
            'order_id'     => $oid,
            'buyer_id'     => $userId,
            'total_amount' => $tot,
        ], $userEmail, $userPhone, $userName);

        if (!$checkout['ok']) {
            $error = "❌ Card checkout failed: " . htmlspecialchars($checkout['error']);
        } else {
            $orderPk = db_insert('orders', $orderRow);

            db_insert('pending_payments', [
                'checkout_request_id' => $checkout['reference'],
                'buyer_id'            => $userId,
                'total_amount'        => $tot,
                'order_data'          => json_encode([
                    'order_pk' => (int)$orderPk,
                    'order_id' => $oid,
                ]),
                'created_at'          => date('Y-m-d H:i:s'),
            ]);

            logAudit($userId, 'card_checkout_initiated', 'order', $oid, $checkout['reference']);

            $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'redirect' => $checkout['link'], 'reference' => $checkout['reference']]);
                exit;
            }
            header('Location: ' . $checkout['link']);
            exit;
        }
    }
}

        // ---- Cart actions ----
        if ($action === 'add_to_cart' && $isLoggedIn) {
            $pid = (int)($_POST['product_id'] ?? 0);
            $qty = (float)($_POST['quantity'] ?? 1);
            $product = db_get_row("SELECT * FROM products WHERE id = ? AND is_available = 1 AND quantity > 0", [$pid]);
            if (!$product) $error = "❌ Product not available.";
            elseif ($product['seller_id'] == $userId) $error = "❌ You cannot add your own product.";
            elseif ($qty <= 0 || $qty > $product['quantity']) $error = "❌ Invalid quantity.";
            else {
                try {
                    $existing = db_get_row("SELECT * FROM cart_items WHERE user_id = ? AND product_id = ?", [$userId, $pid]);
                    if ($existing) {
                        $newQty = min((float)$existing['quantity'] + $qty, (float)$product['quantity']);
                        db_update('cart_items', ['quantity' => $newQty], 'id = ?', [$existing['id']]);
                    } else {
                        db_insert('cart_items', ['user_id' => $userId, 'product_id' => $pid, 'quantity' => $qty, 'added_at' => date('Y-m-d H:i:s')]);
                    }
                    $success = "🛒 Added to cart!";
                } catch (Exception $e) { $error = "❌ Failed to add to cart."; }
            }
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                $cartItems = [];
                if (!$error) {
                    $cartItems = db_get_rows(
                        "SELECT ci.id, ci.product_id, ci.quantity, p.name, p.price, p.quantity AS stock,
                                p.unit, p.image_path, u.name AS seller_name
                         FROM cart_items ci
                         JOIN products p ON ci.product_id = p.id
                         JOIN users u ON p.seller_id = u.id
                         WHERE ci.user_id = ? AND p.is_available = 1 AND p.quantity > 0
                         ORDER BY ci.added_at DESC",
                        [$userId]
                    ) ?: [];
                }
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => !$error,
                    'error' => $error,
                    'cart_count' => count($cartItems),
                    'items' => $cartItems,
                ]);
                exit;
            }
        }

        if ($action === 'update_cart_item' && $isLoggedIn) {
            $cid = (int)($_POST['cart_id'] ?? 0);
            $qty = (float)($_POST['quantity'] ?? 0);
            $item = db_get_row("SELECT ci.*, p.quantity AS stock FROM cart_items ci JOIN products p ON ci.product_id = p.id WHERE ci.id = ? AND ci.user_id = ?", [$cid, $userId]);
            if (!$item) $error = "❌ Item not found.";
            elseif ($qty <= 0) { db_query("DELETE FROM cart_items WHERE id = ? AND user_id = ?", [$cid, $userId]); $success = "🗑️ Removed from cart."; }
            elseif ($qty > (float)$item['stock']) $error = "❌ Only {$item['stock']} in stock.";
            else { db_update('cart_items', ['quantity' => $qty], 'id = ?', [$cid]); $success = "✅ Cart updated."; }
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])) { header('Content-Type: application/json'); echo json_encode(['ok' => !$error, 'error' => $error]); exit; }
        }

        if ($action === 'remove_cart_item' && $isLoggedIn) {
            $cid = (int)($_POST['cart_id'] ?? 0);
            db_query("DELETE FROM cart_items WHERE id = ? AND user_id = ?", [$cid, $userId]);
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])) { header('Content-Type: application/json'); echo json_encode(['ok' => true]); exit; }
            $success = "🗑️ Item removed.";
        }

        if ($action === 'clear_cart' && $isLoggedIn) {
            db_query("DELETE FROM cart_items WHERE user_id = ?", [$userId]);
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])) { header('Content-Type: application/json'); echo json_encode(['ok' => true]); exit; }
            $success = "🛒 Cart cleared.";
        }

        // ---- Cart checkout: ONE STK push for all items ----
        if ($action === 'initiate_cart_stk_payment' && $isLoggedIn) {
            require_once 'mpesa_stk.php';
            $phone = trim($_POST['phone'] ?? '');
            if (!preg_match('/^(?:\+?254|0)?(7[0-9]{8}|1[0-9]{8})$/', $phone)) {
                $error = "❌ Enter a valid Safaricom number.";
            } else {
                $cart = db_get_rows(
                    "SELECT ci.*, p.name, p.price, p.quantity AS stock, p.seller_id,
                            p.pickup_lat, p.pickup_lng, p.village, p.ward, p.sub_county, p.county,
                            u.name AS seller_name
                     FROM cart_items ci
                     JOIN products p ON ci.product_id = p.id
                     JOIN users u ON p.seller_id = u.id
                     WHERE ci.user_id = ? AND p.is_available = 1 AND p.quantity > 0",
                    [$userId]
                ) ?: [];

                $stockError = '';
                foreach ($cart as $c) {
                    if ((float)$c['quantity'] > (float)$c['stock']) { $stockError = "❌ \"{$c['name']}\" only has {$c['stock']} in stock."; break; }
                }

                if (empty($cart)) $error = "🛒 Your cart is empty.";
                elseif ($stockError) $error = $stockError;
                else {
                    $subtotal = 0;
                    $sf = 0;
                    $buyerRewards = getUserRewards($userId);
                    $discount = (float)($buyerRewards['discount_pct'] ?? 0);

                    foreach ($cart as $c) {
                        $lineTotal = (float)$c['price'] * (float)$c['quantity'];
                        $subtotal += $lineTotal;

                        if ($lineTotal > 0) {
                            $lineFee = getServiceFee($lineTotal, $discount);
                            $sf += $lineFee;
                        }
                    }
                    $tot = $subtotal + $sf;
                    $cartGroup = 'CART' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
                    $masterOid = 'ORD' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
                    $orderDataList = [];
                    $i = 0;
                    foreach ($cart as $c) {
                        $lineSub = (float)$c['price'] * (float)$c['quantity'];
                        $lineSf  = $lineSub > 0 ? getServiceFee($lineSub, $discount) : 0;
                        $lineTotal = $lineSub + $lineSf;

                        $oid = 'ORD' . date('Ymd') . strtoupper(bin2hex(random_bytes(3))) . $i;
                        $orderDataList[] = [
                            'order_id'        => $oid,
                            'buyer_id'        => $userId,
                            'buyer_name'      => $userName,
                            'seller_id'       => $c['seller_id'],
                            'product_id'      => $c['product_id'],
                            'product_name'    => $c['name'],
                            'quantity'        => (float)$c['quantity'],
                            'unit_price'      => (float)$c['price'],
                            'subtotal'        => $lineSub,
                            'service_fee'     => $lineSf,
                            'total_amount'    => $lineTotal,
                            'pickup_code'     => strtoupper(substr(md5(uniqid()), 0, 6)),
                            'payment_method'  => 'mpesa',
                            'payment_verified'=> 0,
                            'funds_released'  => 0,
                            'dispatched'      => 0,
                            'dispute'         => 0,
                            'cart_group_id'   => $cartGroup,
                            'pickup_lat'      => $c['pickup_lat'] ?? null,
                            'pickup_lng'      => $c['pickup_lng'] ?? null,
                            'pickup_address'  => trim(($c['village'] ?? '') . ', ' . ($c['ward'] ?? '') . ', ' . ($c['sub_county'] ?? '') . ', ' . ($c['county'] ?? ''), ', '),
                        ];
                        $i++;
                    }
                    $stk = mpesa_stk_push($phone, $tot, $masterOid, 'Cart ' . $masterOid . ' (' . count($cart) . ' items)');
                    $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';

                    if ($stk['ok']) {
                        db_insert('pending_payments', [
                            'checkout_request_id' => $stk['checkout_request_id'],
                            'buyer_id'            => $userId,
                            'total_amount'        => $tot,
                            'order_data'          => json_encode(['cart_group' => $cartGroup, 'items' => $orderDataList]),
                            'created_at'          => date('Y-m-d H:i:s')
                        ]);

                        if ($isAjax) {
                            header('Content-Type: application/json');
                            echo json_encode([
                                'ok'                  => true,
                                'checkout_request_id' => $stk['checkout_request_id'],
                                'order_id'            => $masterOid,
                                'cart_group'          => $cartGroup,
                                'total_amount'        => $tot,
                                'phone'               => $phone,
                                'item_count'          => count($cart),
                            ]);
                            exit;
                        }

                        $success = "📱 STK prompt sent to {$phone} for KES " . number_format($tot, 0) . " (" . count($cart) . " items).\nEnter your M-Pesa PIN — do not close this page.";
                    } else {
                        if ($isAjax) {
                            header('Content-Type: application/json');
                            echo json_encode([
                                'ok'    => false,
                                'error' => $stk['error'] ?? 'M-Pesa prompt failed.',
                            ]);
                            exit;
                        }
                        $error = "❌ M-Pesa prompt failed: " . htmlspecialchars($stk['error'] ?? 'unknown');
                    }
                }
            }
        }

        // ---- Cart checkout via card (Paystack) ----
        if ($action === 'initiate_cart_card_payment' && $isLoggedIn) {
            require_once 'payment_gateway.php';

            $cart = db_get_rows(
                "SELECT ci.*, p.name, p.price, p.quantity AS stock, p.seller_id,
                        p.pickup_lat, p.pickup_lng, p.village, p.ward, p.sub_county, p.county
                 FROM cart_items ci
                 JOIN products p ON ci.product_id = p.id
                 WHERE ci.user_id = ? AND p.is_available = 1 AND p.quantity > 0",
                [$userId]
            ) ?: [];

            $stockError = '';
            foreach ($cart as $item) {
                if ((int)$item['seller_id'] === (int)$userId) {
                    $stockError = '❌ Your cart contains one of your own products. Remove it before checkout.';
                    break;
                }
                if ((float)$item['quantity'] > (float)$item['stock']) {
                    $stockError = "❌ \"{$item['name']}\" only has {$item['stock']} in stock.";
                    break;
                }
            }

            if (empty($cart)) {
                $error = "🛒 Your cart is empty.";
            } elseif ($stockError !== '') {
                $error = $stockError;
            } else {
                $buyerRewards = getUserRewards($userId);
                $discount = (float)($buyerRewards['discount_pct'] ?? 0);
                $total = 0;
                foreach ($cart as $item) {
                    $lineSubtotal = (float)$item['price'] * (float)$item['quantity'];
                    $total += $lineSubtotal + getServiceFee($lineSubtotal, $discount);
                }

                $cartGroup = 'CART' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
                $masterOrderId = 'ORD' . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
                $orderRows = [];
                foreach ($cart as $index => $item) {
                    $lineSubtotal = (float)$item['price'] * (float)$item['quantity'];
                    $lineFee = getServiceFee($lineSubtotal, $discount);
                    $orderRows[] = [
                        'order_id' => 'ORD' . date('Ymd') . strtoupper(bin2hex(random_bytes(3))) . $index,
                        'buyer_id' => $userId,
                        'buyer_name' => $userName,
                        'seller_id' => $item['seller_id'],
                        'product_id' => $item['product_id'],
                        'product_name' => $item['name'],
                        'quantity' => (float)$item['quantity'],
                        'unit_price' => (float)$item['price'],
                        'subtotal' => $lineSubtotal,
                        'service_fee' => $lineFee,
                        'total_amount' => $lineSubtotal + $lineFee,
                        'pickup_code' => strtoupper(substr(md5(uniqid()), 0, 6)),
                        'payment_method' => 'card',
                        'payment_status' => 'pending',
                        'payment_verified' => 0,
                        'funds_released' => 0,
                        'dispatched' => 0,
                        'dispute' => 0,
                        'status' => 'pending_payment',
                        'ordered_at' => date('Y-m-d H:i:s'),
                        'cart_group_id' => $cartGroup,
                        'pickup_lat' => $item['pickup_lat'] ?? null,
                        'pickup_lng' => $item['pickup_lng'] ?? null,
                        'pickup_address' => trim(($item['village'] ?? '') . ', ' . ($item['ward'] ?? '') . ', ' . ($item['sub_county'] ?? '') . ', ' . ($item['county'] ?? ''), ', '),
                    ];
                }

                $checkout = createCardCheckout([
                    'order_id' => $masterOrderId,
                    'buyer_id' => $userId,
                    'total_amount' => $total,
                ], $userEmail, $userPhone, $userName);

                if (!$checkout['ok']) {
                    $error = "❌ Card checkout failed: " . htmlspecialchars($checkout['error']);
                } else {
                    $orderPks = [];
                    foreach ($orderRows as $orderRow) {
                        $orderPks[] = (int)db_insert('orders', $orderRow);
                    }
                    db_insert('pending_payments', [
                        'checkout_request_id' => $checkout['reference'],
                        'buyer_id' => $userId,
                        'total_amount' => $total,
                        'order_data' => json_encode(['cart_group' => $cartGroup, 'order_pks' => $orderPks]),
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                    logAudit($userId, 'card_cart_checkout_initiated', 'payment', $cartGroup, $checkout['reference']);

                    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
                        header('Content-Type: application/json');
                        echo json_encode(['ok' => true, 'redirect' => $checkout['link'], 'reference' => $checkout['reference']]);
                        exit;
                    }
                    header('Location: ' . $checkout['link']);
                    exit;
                }
            }
        }

        // ---- Product management ----
        if ($action === 'edit_product' && $isLoggedIn) {
            $productId = $_POST['product_id'];
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product && ($product['seller_id'] == $userId)) {
                $updates = ['price'=>floatval($_POST['new_price']),'quantity'=>floatval($_POST['new_quantity'])];
                if (!empty($_POST['new_name'])) $updates['name'] = $_POST['new_name'];
                if (isset($_POST['new_description'])) $updates['description'] = $_POST['new_description'];
                $newImg = handleProductImageUpload('new_image', 'PRD');
                if (!$newImg['ok']) $error = "❌ " . $newImg['error'];
                else {
                    if ($newImg['path']) {
                        $updates['image_path'] = $newImg['path'];
                        $updates['image_mime'] = $newImg['mime'];
                        $updates['image_size'] = $newImg['size'];
                        if (!empty($product['image_path']) && is_file(__DIR__ . '/' . $product['image_path'])) @unlink(__DIR__ . '/' . $product['image_path']);
                    }
                    db_update('products', $updates, 'id = ?', [$productId]);
                    $success = "✅ Product updated!";
                }
            } else $error = "❌ Permission denied!";
        }
        if ($action === 'delete_product' && $isLoggedIn) {
            $productId = $_POST['product_id'];
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product && ($product['seller_id'] == $userId)) { db_update('products', ['is_available'=>0,'quantity'=>0], 'id = ?', [$productId]); $success = "✅ Product removed!"; }
            else $error = "❌ Permission denied!";
        }
        if ($action === 'toggle_availability' && $isLoggedIn) {
            $productId = $_POST['product_id'];
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product && ($product['seller_id'] == $userId)) { $newStatus = ($product['is_available'] ?? 1) ? 0 : 1; db_update('products', ['is_available' => $newStatus], 'id = ?', [$productId]); $success = "✅ Product " . ($newStatus ? 'visible' : 'hidden') . "!"; }
            else $error = "❌ Permission denied!";
        }
        if ($action === 'add_product' && $isLoggedIn) {
            $existingProduct = db_get_row("SELECT id, name FROM products WHERE seller_id = ? AND name = ? AND is_available = 1", [$userId, $_POST['name']]);
            if ($existingProduct) $error = "❌ You already have a product named \"" . htmlspecialchars($_POST['name']) . "\".";
            else {
                $pid = 'PRD'.date('Ymd').rand(1000,9999);
                $paymentMethods = implode(',', $_POST['payment_methods'] ?? ['mpesa']);
                $newImg = handleProductImageUpload('product_image', $pid);
                if (!$newImg['ok']) $error = "❌ " . $newImg['error'];
                else {
                    db_insert('products',[
                        'product_id'=>$pid,'seller_id'=>$userId,'name'=>$_POST['name'],'category'=>$_POST['category'],
                        'price'=>$_POST['price'],'quantity'=>$_POST['quantity'],'unit'=>$_POST['unit'],
                        'description'=>$_POST['description']??'','location'=>$userLocation,'payment_methods'=>$paymentMethods,
                        'is_available'=>1,'is_verified'=>1,'verified_at'=>date('Y-m-d H:i:s'),'verified_by'=>0,
                        'created_at'=>date('Y-m-d H:i:s'),
                        'image_path'=>$newImg['path'],'image_mime'=>$newImg['mime'],'image_size'=>$newImg['size'],
                    ]);
                    $success = "✅ Product listed!" . ($newImg['path'] ? " Photo uploaded." : "");
                }
            }
        }

        // ---- Buyer releases escrow funds to seller (BUYER ONLY) ----
if ($action === 'release_funds' && $isLoggedIn) {
    $orderId = (int)($_POST['order_id'] ?? 0);
    $order = db_get_row("SELECT * FROM orders WHERE id = ?", [$orderId]);

    if (!$order) {
        $error = "❌ Order not found.";
    } elseif ((int)$order['buyer_id'] !== (int)$userId) {
        $error = "❌ Only the buyer can release funds for this order.";
        logAudit($userId, 'release_funds_denied', 'order', $order['order_id'], "Non-buyer tried: role={$role}");
    } elseif (!empty($order['funds_released'])) {
        $error = "❌ Funds have already been released for this order.";
    } elseif (empty($order['payment_verified']) || (int)$order['payment_verified'] !== 1) {
        $error = "❌ Payment has not been verified yet.";
    } elseif (!in_array($order['status'], ['confirmed', 'dispatched'], true)) {
        $error = "❌ You can only release funds after the goods have been confirmed delivered.";
    } else {
        // 1. Generate a 6-character Release Code for the driver
        $releaseCode = strtoupper(substr(md5(uniqid('rel', true)), 0, 6));

        // 2. Release funds and save the code
        db_update('orders', [
            'funds_released'    => 1,
            'funds_released_at' => date('Y-m-d H:i:s'),
            'status'            => 'completed',
            'completed_at'      => date('Y-m-d H:i:s'),
            'release_code'      => $releaseCode // Make sure this column exists in your DB
        ], 'id = ? AND funds_released = 0', [$order['id']]);

        // 2b. Recalculate trust scores — this is a genuine completion
        require_once 'trust_engine.php';
        calculateUserTrustScore((int)$order['buyer_id']);
        calculateUserTrustScore((int)$order['seller_id']);

        // 3. Credit the seller's wallet
        try {
            $sellerId = (int)$order['seller_id'];
            $amount   = (float)$order['subtotal'];
            db_query(
                "INSERT INTO seller_payouts (seller_id, order_id, amount, status, created_at)
                 VALUES (?, ?, ?, 'pending', NOW())
                 ON DUPLICATE KEY UPDATE amount = VALUES(amount)",
                [$sellerId, (int)$order['id'], $amount]
            );
        } catch (Exception $e) {
            error_log("seller_payouts insert failed: " . $e->getMessage());
        }

        notifyUser((int)$order['seller_id'], 'funds_released', '💰 Funds released', "Order #{$order['order_id']}: buyer released KES " . number_format((float)$order['subtotal'], 0) . " to your wallet.");
        notifyUser((int)$order['buyer_id'], 'funds_released', '✅ Escrow released', "You released funds for Order #{$order['order_id']}.\n\nGive this Release Code to the driver to generate your receipt: <strong>{$releaseCode}</strong>");
        
        // Notify the driver if one is assigned
        $da = db_get_row("SELECT d.user_id FROM delivery_assignments da JOIN drivers d ON da.driver_id = d.id WHERE da.order_id = ? AND da.status IN ('picked_up','en_route_delivery','delivered') ORDER BY da.id DESC LIMIT 1", [$order['id']]);
        if ($da) {
            notifyUser((int)$da['user_id'], 'release_code_ready', '🔑 Release Code Ready', "Buyer released funds for Order #{$order['order_id']}. Ask buyer for the Release Code to generate the GRN.");
        }

        logAudit((int)$userId, 'funds_released', 'order', $order['order_id'], "Released KES {$order['subtotal']} to seller #{$order['seller_id']}. Code: {$releaseCode}");
        $success = "💰 Funds released! Give this Release Code to the driver: <strong>{$releaseCode}</strong>";
    }
}

if ($action === 'request_refund' && $isLoggedIn) {
    $orderId = (int)($_POST['order_id'] ?? 0);
    $reason = trim($_POST['dispute_reason'] ?? 'No reason provided');
    
    $order = db_get_row("SELECT * FROM orders WHERE id = ?", [$orderId]);

    if (!$order) {
        $error = "❌ Order not found.";
    } elseif ((int)$order['buyer_id'] !== (int)$userId) {
        $error = "❌ Only the buyer can request a refund.";
    } elseif (!empty($order['funds_released'])) {
        $error = "❌ Funds have already been released. You cannot request a refund.";
    } else {
        // Mark the order as disputed/refund requested
        db_update('orders', [
            'dispute'        => 1,
            'dispute_reason' => $reason,
            'status'         => 'refund_requested',
            'dispute_at'     => date('Y-m-d H:i:s')
        ], 'id = ?', [$orderId]);

        // Notify all admins
        $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin', 'super_admin')") ?: [];
        foreach ($admins as $admin) {
            notifyUser($admin['id'], 'refund_request', '🔴 Refund Requested', "Buyer requested a refund for Order #{$order['order_id']}.\nReason: {$reason}");
        }

        // Optional: Notify the seller
        notifyUser($order['seller_id'], 'refund_requested', '⚠️ Refund Requested', "Buyer requested a refund for Order #{$order['order_id']}.\nReason: {$reason}");

        logAudit($userId, 'refund_requested', 'order', $order['order_id'], $reason);
        $success = "✅ Refund request sent to admin. Please wait for approval.";
    }
}

        // ---- Order actions ----
        if ($action === 'dispatch_product' && $isLoggedIn) {
            $order = db_get_row("SELECT * FROM orders WHERE id=? AND seller_id=?",[$_POST['order_id'],$userId]);
            if($order && $order['payment_verified'] && !$order['dispatched'] && $order['status'] === 'payment_held'){
                db_update('orders',['dispatched'=>1,'dispatched_at'=>date('Y-m-d H:i:s'),'status'=>'dispatched'],'id=?',[$_POST['order_id']]);
                notifyUser($order['buyer_id'],'product_dispatched','🚚 Dispatched!',"Order #{$order['order_id']}: {$order['product_name']} dispatched!\n\nYour collect code will appear after the driver picks up the goods.");
                $success = "🚚 Dispatched! Give this pickup code to the driver: <strong>{$order['pickup_code']}</strong>";
            } else $error = "❌ Order not ready or payment not verified.";
        }
        if ($action === 'confirm_receipt' && $isLoggedIn) {
    $order = db_get_row("SELECT * FROM orders WHERE id=? AND buyer_id=?", [$_POST['order_id'], $userId]);
    if ($order && $order['dispatched'] && !$order['received'] && $order['status'] === 'dispatched') {
        db_update('orders', [
            'received'          => 1,
            'received_at'       => date('Y-m-d H:i:s'),
            'status'            => 'completed',
            'completed_at'      => date('Y-m-d H:i:s'),
            'funds_released'    => 1,
            'funds_released_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$_POST['order_id']]);

        // ✅ Recalculate trust scores
        require_once 'trust_engine.php';
        calculateUserTrustScore((int)$order['buyer_id']);
        calculateUserTrustScore((int)$order['seller_id']);

        notifyUser($order['seller_id'], 'product_received', '✅ Receipt confirmed', "Order #{$order['order_id']}: {$order['product_name']} was received by buyer.");
        $success = "✅ Receipt confirmed!";
    } else $error = "❌ Receipt cannot be confirmed yet.";
}

        // ---- Articles & Comments ----
        if ($action === 'post_article' && $isLoggedIn && $role === 'specialist') {
            $articleId = 'ART' . date('Ymd') . rand(1000, 9999);
            $slug = strtolower(str_replace(' ', '-', $_POST['title'])) . '-' . rand(100, 999);
            db_insert('articles', ['article_id'=>$articleId,'title'=>$_POST['title'],'slug'=>$slug,'category'=>$_POST['category'] ?? 'general','content'=>$_POST['content'],'excerpt'=>substr(strip_tags($_POST['content']), 0, 200),'author_id'=>$userId,'is_published'=>1,'published_at'=>date('Y-m-d H:i:s'),'created_at'=>date('Y-m-d H:i:s'),'views_count'=>0]);
            $success = "✅ Article published!";
        }
        if ($action === 'delete_article' && $isLoggedIn && $role === 'specialist') {
            $articleId = $_POST['article_id'];
            $article = db_get_row("SELECT * FROM articles WHERE id = ? AND author_id = ?", [$articleId, $userId]);
            if ($article) { db_query("DELETE FROM articles WHERE id = ?", [$articleId]); $success = "✅ Article deleted!"; }
        }
        if ($action === 'post_comment' && $isLoggedIn) {
            $articleId = intval($_POST['article_id']);
            $comment = trim($_POST['comment']);
            if (strlen($comment) >= 3) { db_insert('comments', ['comment_id'=>'CMT'.date('YmdHis').rand(10,99),'article_id'=>$articleId,'user_id'=>$userId,'comment'=>$comment,'created_at'=>date('Y-m-d H:i:s')]); $success = "✅ Comment posted!"; }
            else $error = "❌ Comment too short.";
        }
        if ($action === 'delete_comment' && $isLoggedIn && $role === 'specialist') {
            $commentId = intval($_POST['comment_id']);
            $comment = db_get_row("SELECT c.*, a.author_id FROM comments c JOIN articles a ON c.article_id = a.id WHERE c.id = ?", [$commentId]);
            if ($comment && $comment['author_id'] == $userId) { db_query("DELETE FROM comments WHERE id = ?", [$commentId]); $success = "🗑️ Comment deleted!"; }
        }

        // ---- Notifications ----
        if ($action === 'mark_all_read' && $isLoggedIn) {
            markAllNotificationsRead($userId);
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') { header('Content-Type: application/json'); echo json_encode(['success'=>true]); exit; }
            $success = "✅ All marked as read!";
        }
        if ($action === 'get_notifications' && $isLoggedIn) {
            $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 50;
            header('Content-Type: application/json');
            echo json_encode(['notifications'=>getAllNotifications($userId, $limit),'unread_count'=>getUnreadCount($userId),'unread_messages'=>getUnreadMessageCount($userId)]);
            exit;
        }
        if ($action === 'mark_read' && $isLoggedIn) { db_update('notifications',['is_read'=>1],'id=? AND user_id=?',[$_POST['notif_id'],$userId]); }
        if ($action === 'extend_session') { $_SESSION['last_activity'] = time(); header('Content-Type: application/json'); echo json_encode(['success'=>true]); exit; }

        // ============ DRIVER ACTIONS ============
        if ($role === 'driver' && $driverData) {
            if ($action === 'toggle_driver_availability') {
                $new = $driverData['is_available'] ? 0 : 1;
                db_update('drivers', ['is_available' => $new], 'id = ?', [$driverId]);
                $success = $new ? "🟢 You are now Available" : "⚪ You are now Offline";
            }
            if ($action === 'accept_delivery') {
                $aid = (int)$_POST['assignment_id'];
                $row = db_get_row("SELECT * FROM delivery_assignments WHERE id=? AND driver_id=? AND status='pending'", [$aid, $driverId]);
                if ($row) {
                    $active = db_get_row("SELECT id FROM delivery_assignments WHERE driver_id=? AND status IN ('accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery')", [$driverId]);
                    if ($active) $error = "❌ You already have an active delivery. Complete or hold it first.";
                    else {
                        db_update('delivery_assignments', ['status'=>'accepted','accepted_at'=>date('Y-m-d H:i:s')], 'id = ?', [$aid]);
                        computeDeliveryEconomics($aid, $driverData);
                        if ($row['assigned_by']) notifyUser($row['assigned_by'], 'delivery_accepted', '✅ Driver accepted', "{$userName} accepted order #{$row['order_id']}");
                        $success = "✅ Delivery accepted! Route & wages auto-computed.";
                    }
                } else $error = "❌ Assignment not found or already taken.";
            }
            if ($action === 'reject_delivery') {
                $aid = (int)$_POST['assignment_id'];
                $row = db_get_row("SELECT * FROM delivery_assignments WHERE id=? AND driver_id=? AND status='pending'", [$aid, $driverId]);
                if ($row) { db_update('delivery_assignments', ['status'=>'rejected','driver_notes'=>$_POST['reason'] ?? 'Declined'], 'id = ?', [$aid]); if ($row['assigned_by']) notifyUser($row['assigned_by'], 'delivery_rejected', '⚠️ Driver declined', "{$userName} declined order #{$row['order_id']}"); $success = "Assignment declined."; }
            }
            if ($action === 'driver_hold_assignment') {
                $aid = (int)$_POST['assignment_id'];
                $row = db_get_row("SELECT * FROM delivery_assignments WHERE id=? AND driver_id=?", [$aid, $driverId]);
                if ($row && in_array($row['status'], ['accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery'], true)) {
                    $payload = ['status' => 'on_hold'];
                    if (hasColumn('delivery_assignments','held_at')) $payload['held_at'] = date('Y-m-d H:i:s');
                    db_update('delivery_assignments', $payload, 'id = ?', [$aid]);
                    $success = "⏸️ Assignment placed on hold.";
                } else $error = "❌ Cannot hold this assignment.";
            }
            if ($action === 'driver_resume_assignment') {
                $aid = (int)$_POST['assignment_id'];
                $row = db_get_row("SELECT * FROM delivery_assignments WHERE id=? AND driver_id=? AND status='on_hold'", [$aid, $driverId]);
                if ($row) {
                    $active = db_get_row("SELECT id FROM delivery_assignments WHERE driver_id=? AND status IN ('accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery')", [$driverId]);
                    if ($active) $error = "❌ You already have an active assignment.";
                    else { db_update('delivery_assignments', ['status'=>'accepted'], 'id = ?', [$aid]); $success = "▶️ Assignment resumed."; }
                } else $error = "❌ Assignment not found or not on hold.";
            }
            if ($action === 'driver_cancel_request') {
                $aid = (int)($_POST['assignment_id'] ?? 0);
                $reason = trim($_POST['reason'] ?? 'Driver requested cancellation');
                $row = db_get_row("SELECT * FROM delivery_assignments WHERE id=? AND driver_id=?", [$aid, $driverId]);
                if ($row && in_array($row['status'], ['pending','accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery','on_hold'], true)) {
                    $payload = ['status' => 'cancel_requested'];
                    if (hasColumn('delivery_assignments','cancel_reason')) $payload['cancel_reason'] = $reason;
                    if (hasColumn('delivery_assignments','cancel_requested_at')) $payload['cancel_requested_at'] = date('Y-m-d H:i:s');
                    db_update('delivery_assignments', $payload, 'id = ?', [$aid]);
                    $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin','super_admin')") ?: [];
                    foreach ($admins as $a) notifyUser($a['id'], 'cancel_request', '⚠️ Driver Cancellation Request', "{$userName} (Order #{$row['order_id']}) requested cancellation.\nReason: {$reason}");
                    logAudit($userId, 'cancel_requested', 'delivery_assignment', $aid, $reason);
                    $success = "⚠️ Cancellation request sent to admin.";
                } else $error = "❌ Cannot request cancellation for this assignment.";
            }
            if ($action === 'driver_update_status') {
                $aid = (int)$_POST['assignment_id']; $status = $_POST['status'];
                $allowed = ['en_route_pickup','at_pickup','en_route_delivery','failed'];
                if (in_array($status, $allowed, true)) {
                    $row = db_get_row("SELECT * FROM delivery_assignments WHERE id=? AND driver_id=?", [$aid, $driverId]);
                    if ($row) {
                        db_update('delivery_assignments', ['status' => $status], 'id = ?', [$aid]);
                        if ($status === 'at_pickup') computeDeliveryEconomics($aid, $driverData);
                        $success = "Status updated → " . str_replace('_',' ',$status);
                    }
                } else $error = "❌ Invalid status transition.";
            }
            
                        if ($action === 'verify_pickup_code') {
                header('Content-Type: application/json');
                $aid = (int)($_POST['assignment_id'] ?? 0);
                $code = strtoupper(trim($_POST['code'] ?? ''));
                $condSeller = in_array($_POST['condition_seller'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_seller'] : 'good';
                $condDriver = in_array($_POST['condition_driver'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_driver'] : 'good';
                $row = db_get_row("SELECT da.*, o.id AS order_pk, o.order_id AS order_num, o.pickup_code, o.buyer_collect_code, o.buyer_id, o.seller_id FROM delivery_assignments da JOIN orders o ON da.order_id = o.id WHERE da.id = ? AND da.driver_id = ?", [$aid, $driverId]);
                if (!$row) { echo json_encode(['ok'=>false,'error'=>'Assignment not found']); exit; }
                if (strtoupper($row['pickup_code']) !== $code) { echo json_encode(['ok'=>false,'error'=>'Wrong seller pickup code']); exit; }

                // ── COPY / ORIGINAL DETECTION (mirrors admin handler) ──
                $existingDn = null;
                try {
                    $existingDn = db_get_row(
                        "SELECT id, generated_by_role FROM delivery_notes WHERE order_id = ? ORDER BY id ASC LIMIT 1",
                        [$row['order_pk']]
                    );
                } catch (Exception $e) {}
                $isCopy     = $existingDn ? 1 : 0;
                $originalId = $existingDn ? (int)$existingDn['id'] : null;

                $note = generateDeliveryNote($row['order_pk'], $aid, $userId, $condSeller, $condDriver);
                if (!$note || !empty($note['error'])) {
                    echo json_encode(['ok'=>false,'error'=>'Could not generate delivery note','detail'=>$note['error'] ?? 'unknown']);
                    exit;
                }

                // Persist copy/original metadata on the new note
                try {
                    $dnCols = array_column(db_get_rows("SHOW COLUMNS FROM delivery_notes") ?: [], 'Field');
                    $payload = ['generated_by_role' => 'driver'];
                    if (in_array('is_copy', $dnCols))     $payload['is_copy']     = $isCopy;
                    if (in_array('original_id', $dnCols)) $payload['original_id'] = $originalId;
                    db_update('delivery_notes', $payload, 'id = ?', [$note['id']]);
                } catch (Exception $e) {
                    error_log("DN copy-flag update failed: " . $e->getMessage());
                }

                $buyerCode = strtoupper(substr(md5(uniqid('bc', true)), 0, 6));
                try { db_update('orders', ['buyer_collect_code' => $buyerCode, 'delivery_note_id' => $note['id'], 'dispatched' => 1, 'dispatched_at' => date('Y-m-d H:i:s'), 'status' => 'dispatched'], 'id = ?', [$row['order_pk']]); } catch (Exception $e) {}
                db_update('delivery_assignments', ['status'=>'picked_up','pickup_at'=>date('Y-m-d H:i:s')], 'id = ?', [$aid]);
                notifyUser($row['seller_id'], 'delivery_note_ready', '📄 Delivery note generated', "Order #{$row['order_num']} — Delivery Note {$note['note_number']} is ready.");
                notifyUser($row['buyer_id'], 'driver_en_route', '🚚 Driver picked up your order', "Order #{$row['order_num']}: The driver is on the way.\n\n🔑 Your collect code: {$buyerCode}\n\nGive this code to the driver ONLY after you have confirmed the goods are in good condition.");
                logAudit($userId, 'delivery_note_generated', 'order', $row['order_num'], "Note {$note['note_number']}, buyer code {$buyerCode}" . ($isCopy ? " [COPY of #{$originalId}]" : ""));
                echo json_encode([
                    'ok'          => true,
                    'note_number' => $note['note_number'],
                    'is_copy'     => $isCopy,
                    'note_url'    => 'note.php?type=delivery&id='.$note['id'].'&hash='.$note['hash']
                ]);
                exit;
            }

if ($action === 'verify_buyer_code') { // We keep the action name so the driver UI doesn't break, but change the logic
    header('Content-Type: application/json');
    $aid = (int)($_POST['assignment_id'] ?? 0);
    $code = strtoupper(trim($_POST['code'] ?? ''));
    $condBuyer = in_array($_POST['condition_buyer'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_buyer'] : 'good';
    $condDriver = in_array($_POST['condition_driver'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_driver'] : 'good';
    
    // Fetch the assignment and order
    $row = db_get_row("SELECT da.*, o.id AS order_pk, o.order_id AS order_num, o.release_code, o.funds_released, o.buyer_id, o.seller_id FROM delivery_assignments da JOIN orders o ON da.order_id = o.id WHERE da.id = ? AND da.driver_id = ?", [$aid, $driverId]);
    
    if (!$row) { echo json_encode(['ok'=>false,'error'=>'Assignment not found']); exit; }
    
    // CRITICAL: Check if buyer has actually released funds first
    if (empty($row['funds_released'])) {
        echo json_encode(['ok'=>false,'error'=>'Cannot generate GRN. Buyer has not released funds yet.']); exit;
    }
    
    // Check the code against the release_code, NOT the old buyer_collect_code
    if (strtoupper($row['release_code']) !== $code) { 
        echo json_encode(['ok'=>false,'error'=>'Wrong Release Code. Ask the buyer for the new code generated after they released funds.']); 
        exit; 
    }

    // ── COPY / ORIGINAL DETECTION ──
    $existingGrn = null;
    try {
        $existingGrn = db_get_row("SELECT id, generated_by_role FROM goods_received_notes WHERE order_id = ? ORDER BY id ASC LIMIT 1", [$row['order_pk']]);
    } catch (Exception $e) {}
    $isCopy     = $existingGrn ? 1 : 0;
    $originalId = $existingGrn ? (int)$existingGrn['id'] : null;

    // Generate the GRN
    $note = generateGoodsReceivedNote($row['order_pk'], $aid, $userId, $condBuyer, $condDriver);
    if (!$note || !empty($note['error'])) {
        echo json_encode(['ok'=>false,'error'=>'Could not generate GRN','detail'=>$note['error'] ?? 'unknown']);
        exit;
    }

    // Persist copy/original metadata
    try {
        $grnCols = array_column(db_get_rows("SHOW COLUMNS FROM goods_received_notes") ?: [], 'Field');
        $payload = ['generated_by_role' => 'driver'];
        if (in_array('is_copy', $grnCols))     $payload['is_copy']     = $isCopy;
        if (in_array('original_id', $grnCols)) $payload['original_id'] = $originalId;
        db_update('goods_received_notes', $payload, 'id = ?', [$note['id']]);
    } catch (Exception $e) {}

    // Finalize the delivery assignment
    $finalKm = (float)($row['actual_distance_km'] ?: $row['pickup_to_dropoff_km']);
    $finalCost = calculateDeliveryCost($driverData, $finalKm);
    db_update('delivery_assignments', ['status'=>'delivered','delivered_at'=>date('Y-m-d H:i:s'),'actual_distance_km'=>$finalKm,'fuel_litres_est'=>$finalCost['fuel_litres'],'fuel_cost_est'=>$finalCost['fuel_cost'],'driver_wage_est'=>$finalCost['driver_earning'],'total_earnings'=>$finalCost['driver_earning']], 'id = ?', [$aid]);
    
    // Update order with GRN
    try { db_update('orders', ['receipt_note_id' => $note['id'], 'status' => 'completed', 'delivered_at' => date('Y-m-d H:i:s')], 'id = ?', [$row['order_pk']]); } catch (Exception $e) {}
    
    notifyUser($row['buyer_id'], 'receipt_ready', '✅ Goods Received Note generated', "Order #{$row['order_num']} — GRN {$note['note_number']} is ready. The transaction is complete.");
    notifyUser($row['seller_id'], 'receipt_ready', '📦 Delivered & GRN Generated', "Order #{$row['order_num']} reached the buyer and GRN {$note['note_number']} was generated.");
    
    logAudit($userId, 'grn_generated', 'order', $row['order_num'], "GRN {$note['note_number']}" . ($isCopy ? " [COPY of #{$originalId}]" : ""));
    
    echo json_encode([
        'ok'          => true,
        'note_number' => $note['note_number'],
        'is_copy'     => $isCopy,
        'note_url'    => 'note.php?type=receipt&id='.$note['id'].'&hash='.$note['hash']
    ]);
    exit;
}
            if ($action === 'driver_log_location') {
                $lat = (float)$_POST['lat']; $lng = (float)$_POST['lng']; $acc = (int)($_POST['accuracy'] ?? 0);
                $aid = !empty($_POST['assignment_id']) ? (int)$_POST['assignment_id'] : null;
                $prev = db_get_row("SELECT lat, lng FROM driver_location_logs WHERE driver_id=? ORDER BY id DESC LIMIT 1", [$driverId]);
                $incremental = 0;
                if ($prev && $prev['lat'] && $prev['lng']) { $d = haversineKm($prev['lat'], $prev['lng'], $lat, $lng); if ($d > 0.005 && $d < 5) $incremental = $d; }
                try { db_insert('driver_location_logs', ['driver_id'=>$driverId,'assignment_id'=>$aid,'lat'=>$lat,'lng'=>$lng,'accuracy_m'=>$acc,'recorded_at'=>date('Y-m-d H:i:s')]); } catch (Exception $e) {}
                db_update('drivers', ['current_lat'=>$lat,'current_lng'=>$lng,'last_location_update'=>date('Y-m-d H:i:s')], 'id=?', [$driverId]);
                if ($aid && $incremental > 0) { try { db_query("UPDATE delivery_assignments SET actual_distance_km = actual_distance_km + ? WHERE id=? AND driver_id=?", [$incremental, $aid, $driverId]); } catch (Exception $e) {} }
                header('Content-Type: application/json'); echo json_encode(['ok'=>true, 'delta_km'=>$incremental]); exit;
            }
            if ($action === 'driver_log_expense') {
                $aid = (int)$_POST['assignment_id']; $amt = (float)$_POST['amount']; $note = trim($_POST['notes'] ?? '');
                if ($amt > 0 && $aid) { try { db_query("UPDATE delivery_assignments SET expenses = expenses + ?, expense_notes = CONCAT(COALESCE(expense_notes,''), '\n', ?) WHERE id=? AND driver_id=?", [$amt, date('M d H:i').': '.$note, $aid, $driverId]); $success = "💰 Expense of KES " . number_format($amt,0) . " logged."; } catch (Exception $e) {} }
            }
            if ($action === 'driver_message_admin') {
                $msg = trim($_POST['message']); $aid = !empty($_POST['assignment_id']) ? (int)$_POST['assignment_id'] : null;
                if (strlen($msg) >= 2) {
                    db_insert('driver_messages', ['driver_id'=>$driverId,'admin_id'=>null,'assignment_id'=>$aid,'sender_role'=>'driver','message'=>$msg,'created_at'=>date('Y-m-d H:i:s')]);
                    $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin','super_admin')") ?: [];
                    foreach ($admins as $a) notifyUser($a['id'], 'driver_message', '🚚 Driver Message', "{$userName}: " . substr($msg, 0, 120));
                    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') { header('Content-Type: application/json'); echo json_encode(['success'=>true]); exit; }
                    $success = "📨 Message sent.";
                }
            }
            if ($action === 'driver_report_dispute') {
                $aid = (int)($_POST['assignment_id'] ?? 0); $cat = trim($_POST['category'] ?? 'other'); $subj = trim($_POST['subject'] ?? ''); $desc = trim($_POST['description'] ?? '');
                if (strlen($subj) < 5 || strlen($desc) < 15) $error = "❌ Subject and description too short.";
                else {
                    $assignment = $aid ? db_get_row("SELECT * FROM delivery_assignments WHERE id=? AND driver_id=?", [$aid, $driverId]) : null;
                    $disputeId = 'DSP' . date('Ymd') . rand(1000, 9999);
                    $orderId = $assignment['order_id'] ?? null;
                    db_insert('disputes', ['dispute_id'=>$disputeId,'raised_by'=>$userId,'raised_by_role'=>'driver','reported_user'=>0,'order_id'=>$orderId,'assignment_id'=>$aid ?: null,'category'=>$cat,'subject'=>$subj,'description'=>$desc,'reason'=>$desc,'status'=>'open','created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')]);
                    $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin','super_admin')") ?: [];
                    foreach ($admins as $a) notifyUser($a['id'], 'driver_dispute', '🚨 Driver Dispute', "{$userName} filed {$disputeId}: {$subj}");
                    logAudit($userId, 'driver_dispute_filed', 'dispute', $disputeId, $subj);
                    $success = "✅ Dispute {$disputeId} filed.";
                }
            }
        }
    }
}

// ============ FETCH DATA ============
$availableProducts = db_get_rows("SELECT p.*, u.name as seller_name, u.phone as seller_phone, u.location as seller_location FROM products p JOIN users u ON p.seller_id=u.id WHERE p.is_available=1 AND p.quantity>0 ORDER BY p.created_at DESC") ?: [];
$myOrders = []; $mySales = []; $myProducts = []; $myArticles = []; $stats = []; $notifications = []; $allNotifications = []; $unreadCount = 0; $unreadMessages = 0; $conversations = []; $orderChats = [];
$viewingConversation = null; $conversationMessages = []; $pendingPayments = [];
$myDeliveryNotes = []; $myReceiptNotes = []; $myPendingPickupCodes = []; $myPendingCollectCodes = [];

// ============ CART ============
$myCart = []; $cartSubtotal = 0; $cartServiceFee = 0; $cartTotal = 0; $cartCount = 0;

if ($isLoggedIn) {
    $notifications = getUnreadNotifications($userId);
    $allNotifications = getAllNotifications($userId, 50);
    $unreadCount = getUnreadCount($userId);
    $unreadMessages = getUnreadMessageCount($userId);
    $conversations = getUserConversations($userId);
    $myDeliveryNotes = getUserDeliveryNotes($userId);
    $myReceiptNotes = getUserReceiptNotes($userId);

    // Load cart
    try {
        $myCart = db_get_rows(
            "SELECT ci.*, p.name, p.price, p.unit, p.quantity AS stock,
                    p.image_path, p.seller_id, u.name AS seller_name
             FROM cart_items ci
             JOIN products p ON ci.product_id = p.id
             JOIN users u ON p.seller_id = u.id
             WHERE ci.user_id = ? AND p.is_available = 1 AND p.quantity > 0
             ORDER BY ci.added_at DESC",
            [$userId]
        ) ?: [];
        foreach ($myCart as $ci) {
            $lineTotal = (float)$ci['price'] * (float)$ci['quantity'];
            $cartSubtotal += $lineTotal;
            if ($lineTotal > 0) {
                $cartServiceFee += getServiceFee($lineTotal, (float)($userRewards['discount_pct'] ?? 0));
            }
            $cartCount++;
        }
        $cartTotal = $cartSubtotal + $cartServiceFee;
    } catch (Exception $e) { $myCart = []; }

    logAudit($userId, 'page_visit', 'dashboard', '', "{$userName} accessed dashboard");
    $myProducts = db_get_rows("SELECT * FROM products WHERE seller_id = ? ORDER BY created_at DESC", [$userId]) ?: [];
    $stats['tp'] = count($myProducts);

    if (isSellerRole($role)) {
        // Seller's sales (what they sold to others)
        $mySales = db_get_rows("SELECT * FROM orders WHERE seller_id = ? ORDER BY ordered_at DESC", [$userId]) ?: [];
        sortOrdersByStatusThenDate($mySales);
        
        $stats['ts'] = db_get_value("SELECT COALESCE(SUM(subtotal),0) FROM orders WHERE seller_id = ? AND funds_released=1", [$userId]);
        $stats['pending'] = db_get_value("SELECT COALESCE(SUM(subtotal),0) FROM orders WHERE seller_id = ? AND funds_released=0 AND status NOT IN('refunded','refund_requested')", [$userId]);
        
        // Buyer's orders (what they bought from others) - Keep this separate!
        $myOrders = db_get_rows("SELECT * FROM orders WHERE buyer_id = ? ORDER BY ordered_at DESC", [$userId]) ?: [];
        sortOrdersByStatusThenDate($myOrders);
        
        foreach ($mySales as $s) { 
            if (!empty($s['pickup_code']) && empty($s['dispatched']) && !empty($s['payment_verified'])) {
                $myPendingPickupCodes[] = $s; 
            }
        }
    } elseif ($role === 'buyer') {
        $myOrders = db_get_rows("SELECT * FROM orders WHERE buyer_id = ? ORDER BY ordered_at DESC", [$userId]) ?: [];
        sortOrdersByStatusThenDate($myOrders);
        $pendingPayments = db_get_rows("SELECT * FROM orders WHERE buyer_id = ? AND status='pending_payment' ORDER BY ordered_at DESC", [$userId]) ?: [];
        foreach ($myOrders as $o) { if (!empty($o['buyer_collect_code']) && !$o['funds_released'] && in_array($o['status'], ['dispatched','payment_held'], true)) $myPendingCollectCodes[] = $o; }
    } elseif ($role === 'specialist') {
        $myArticles = db_get_rows("SELECT * FROM articles WHERE author_id = ? ORDER BY created_at DESC", [$userId]) ?: [];
        $stats['ta'] = count($myArticles);
        $stats['tv'] = db_get_value("SELECT COALESCE(SUM(views_count), 0) FROM articles WHERE author_id = ?", [$userId]);
    } else {
        $mySales = db_get_rows("SELECT * FROM orders WHERE seller_id = ? ORDER BY ordered_at DESC", [$userId]) ?: [];
        sortOrdersByStatusThenDate($mySales);
        $myOrders = db_get_rows("SELECT * FROM orders WHERE buyer_id = ? ORDER BY ordered_at DESC", [$userId]) ?: [];
        $all = array_merge($mySales, $myOrders); sortOrdersByStatusThenDate($all); $myOrders = $all;
    }
    $orderChats = db_get_rows("SELECT DISTINCT o.id AS order_pk, o.order_id AS order_num, o.product_name, o.status, o.buyer_id, o.seller_id, (SELECT COUNT(*) FROM order_messages WHERE order_id = o.id AND is_read = 0 AND sender_user_id != ?) AS unread_count, (SELECT message FROM order_messages WHERE order_id = o.id ORDER BY created_at DESC LIMIT 1) AS last_message, (SELECT created_at FROM order_messages WHERE order_id = o.id ORDER BY created_at DESC LIMIT 1) AS last_message_time FROM orders o WHERE o.buyer_id = ? OR o.seller_id = ? OR o.id IN (SELECT da.order_id FROM delivery_assignments da JOIN drivers d ON da.driver_id = d.id WHERE d.user_id = ?) ORDER BY last_message_time DESC", [$userId, $userId, $userId, $userId]) ?: [];
}

// ---- Driver data ----
$driverActive = null; $driverPending = []; $driverHistory = []; $driverStats = null; $driverMsgs = []; $driverAllAssignments = [];
if ($isLoggedIn && $role === 'driver' && $driverData) {
    try {
        $unassignedOrders = db_get_rows("SELECT id FROM orders WHERE status = 'payment_held' AND payment_verified = 1 AND id NOT IN (SELECT order_id FROM delivery_assignments)");
        foreach ($unassignedOrders as $uo) {
            db_insert('delivery_assignments', ['assignment_id' => 'ASG' . date('Ymd') . rand(1000, 9999), 'order_id' => $uo['id'], 'driver_id' => $driverId, 'status' => 'pending', 'assigned_at' => date('Y-m-d H:i:s')]);
        }
    } catch (\Throwable $e) { }

    $driverActive = getDriverActiveAssignment($driverId);
    if ($driverActive && (empty($driverActive['pickup_to_dropoff_km']) || (float)$driverActive['pickup_to_dropoff_km'] <= 0)) { computeDeliveryEconomics($driverActive['id'], $driverData); $driverActive = getDriverActiveAssignment($driverId); }
    $driverPending = getDriverPendingAssignments($driverId) ?: [];
    $driverAllAssignments = getDriverAllAssignments($driverId);
    $driverHistory = getDriverHistory($driverId, 25) ?: [];
    $driverStats = getDriverStats($driverId);
    $driverMsgs = getDriverMessages($driverId, 80) ?: [];
}

// ---- User rewards ----
$userRewards = $isLoggedIn ? getUserRewards($userId) : ['tier'=>'bronze','discount_pct'=>0,'review_count'=>0,'avg_rating'=>0];

// ============ ENHANCEMENTS ============
$stats['products_this_week'] = 0; $stats['products_last_week'] = 0;
$stats['revenue_this_week'] = 0; $stats['revenue_last_week'] = 0;
if ($isLoggedIn && $role !== 'driver') {
    try {
        $stats['products_this_week'] = (int) db_get_value("SELECT COUNT(*) FROM products WHERE seller_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)", [$userId]) ?: 0;
        $stats['products_last_week'] = (int) db_get_value("SELECT COUNT(*) FROM products WHERE seller_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)", [$userId]) ?: 0;
        $stats['revenue_this_week'] = (float) db_get_value("SELECT COALESCE(SUM(subtotal),0) FROM orders WHERE seller_id = ? AND funds_released = 1 AND completed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)", [$userId]) ?: 0;
        $stats['revenue_last_week'] = (float) db_get_value("SELECT COALESCE(SUM(subtotal),0) FROM orders WHERE seller_id = ? AND funds_released = 1 AND completed_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) AND completed_at < DATE_SUB(NOW(), INTERVAL 7 DAY)", [$userId]) ?: 0;
    } catch (Exception $e) {}
}

$salesChartData = ['labels' => [], 'values' => []];
for ($i = 6; $i >= 0; $i--) { $salesChartData['labels'][] = date('D', strtotime("-{$i} days")); $salesChartData['values'][] = 0; }
if ($isLoggedIn && in_array($role, ['farmer', 'buyer', 'input_seller', 'seller'], true)) {
    try {
        $rows = db_get_rows("SELECT DATE(ordered_at) as d, COALESCE(SUM(total_amount),0) as total FROM orders WHERE seller_id = ? AND ordered_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(ordered_at)", [$userId]) ?: [];
        foreach ($rows as $r) { $idx = array_search(date('D', strtotime($r['d'])), $salesChartData['labels']); if ($idx !== false) $salesChartData['values'][$idx] = (float)$r['total']; }
    } catch (Exception $e) {}
}

$recentActivity = [];
if ($isLoggedIn && $role !== 'driver') {
    try {
        $recentOrders = db_get_rows("SELECT order_id, product_name, total_amount, status, ordered_at FROM orders WHERE buyer_id = ? OR seller_id = ? ORDER BY ordered_at DESC LIMIT 4", [$userId, $userId]) ?: [];
        foreach ($recentOrders as $o) { $icon = $o['status'] === 'completed' ? '💰' : ($o['status'] === 'dispatched' ? '🚚' : '🛒'); $recentActivity[] = ['icon'=>$icon,'text'=>"Order #{$o['order_id']} — " . htmlspecialchars($o['product_name']),'meta'=>"KES " . number_format($o['total_amount'], 0) . " · " . ucfirst(str_replace('_', ' ', $o['status'])),'time'=>$o['ordered_at'],'ts'=>strtotime($o['ordered_at'])]; }
        $recentMsgs = db_get_rows("SELECT m.message, m.created_at, u.name as sender_name FROM messages m JOIN users u ON m.sender_id = u.id WHERE m.receiver_id = ? ORDER BY m.created_at DESC LIMIT 3", [$userId]) ?: [];
        foreach ($recentMsgs as $m) $recentActivity[] = ['icon'=>'💬','text'=>htmlspecialchars($m['sender_name']) . ": " . htmlspecialchars(substr($m['message'], 0, 50)),'meta'=>'New message','time'=>$m['created_at'],'ts'=>strtotime($m['created_at'])];
        $recentProds = db_get_rows("SELECT name, created_at FROM products WHERE seller_id = ? ORDER BY created_at DESC LIMIT 2", [$userId]) ?: [];
        foreach ($recentProds as $p) $recentActivity[] = ['icon'=>'📦','text'=>"Listed: " . htmlspecialchars($p['name']),'meta'=>'Product added','time'=>$p['created_at'],'ts'=>strtotime($p['created_at'])];
        usort($recentActivity, function($a, $b) { return $b['ts'] - $a['ts']; });
        $recentActivity = array_slice($recentActivity, 0, 8);
    } catch (Exception $e) { $recentActivity = []; }
}

$weatherData = null;
if ($isLoggedIn) {
    try { $cacheKey = 'weather_' . md5($userLocation); $cached = db_get_row("SELECT setting_value, updated_at FROM system_settings WHERE setting_key = ?", [$cacheKey]); if ($cached && (time() - strtotime($cached['updated_at']) < 1800)) $weatherData = json_decode($cached['setting_value'], true); } catch (Exception $e) { $weatherData = null; }
}

$marketTicker = [];
try { $marketTicker = db_get_rows("SELECT product_name, AVG(avg_price) as price, unit FROM market_prices WHERE recorded_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) GROUP BY product_name, unit ORDER BY MAX(recorded_at) DESC LIMIT 8") ?: []; } catch (Exception $e) {}
if (empty($marketTicker)) { $marketTicker = [['product_name'=>'Maize','price'=>45,'unit'=>'kg'],['product_name'=>'Beans','price'=>120,'unit'=>'kg'],['product_name'=>'Tomatoes','price'=>80,'unit'=>'kg'],['product_name'=>'Potatoes','price'=>55,'unit'=>'kg'],['product_name'=>'Rice','price'=>130,'unit'=>'kg'],['product_name'=>'Wheat','price'=>95,'unit'=>'kg']]; }

// ============ PROFILE COMPLETION ============
$profileCompletion = 0; $profileMissing = []; $profileChecks = [];
if ($isLoggedIn) {
    try {
        $pu = db_get_row("SELECT name, email, phone, location, sub_county, ward, profile_image, bio, farm_size, years_experience, verification_status FROM users WHERE id = ?", [$userId]);
        if ($pu) {
            $weights = ['name'=>['value'=>!empty($pu['name']),'weight'=>10,'label'=>'Full name','locked'=>true],'email'=>['value'=>!empty($pu['email']),'weight'=>10,'label'=>'Email address','locked'=>true],'phone'=>['value'=>!empty($pu['phone']),'weight'=>10,'label'=>'Phone number','locked'=>false],'location'=>['value'=>!empty($pu['location']),'weight'=>10,'label'=>'County','locked'=>false],'sub_county'=>['value'=>!empty($pu['sub_county']),'weight'=>5,'label'=>'Sub-county','locked'=>false],'ward'=>['value'=>!empty($pu['ward']),'weight'=>5,'label'=>'Ward','locked'=>false],'profile_image'=>['value'=>!empty($pu['profile_image']),'weight'=>15,'label'=>'Profile photo','locked'=>false],'bio'=>['value'=>!empty($pu['bio']) && strlen($pu['bio']) >= 20,'weight'=>10,'label'=>'Bio (20+ chars)','locked'=>false],'farm_size'=>['value'=>!empty($pu['farm_size']) && $pu['farm_size'] > 0,'weight'=>5,'label'=>'Farm size','locked'=>false],'years_experience'=>['value'=>!empty($pu['years_experience']) && $pu['years_experience'] > 0,'weight'=>5,'label'=>'Years of experience','locked'=>false],'verified'=>['value'=>($pu['verification_status'] ?? '') === 'verified','weight'=>15,'label'=>'Verified account','locked'=>true]];
            $earned = 0;
            foreach ($weights as $key => $w) { $profileChecks[$key] = $w; if ($w['value']) $earned += $w['weight']; else $profileMissing[] = $w; }
            $profileCompletion = $earned;
        }
    } catch (Exception $e) {}
}

$achievements = [];
if ($isLoggedIn && $role !== 'driver') {
    try {
        $prodCount = (int) db_get_value("SELECT COUNT(*) FROM products WHERE seller_id = ?", [$userId]);
        if ($prodCount > 0) $achievements[] = ['icon'=>'🌱','label'=>'First Product'];
        if ($prodCount >= 5) $achievements[] = ['icon'=>'📦','label'=>'5+ Products'];
        $completedSales = (int) db_get_value("SELECT COUNT(*) FROM orders WHERE seller_id = ? AND status = 'completed'", [$userId]);
        if ($completedSales >= 10) $achievements[] = ['icon'=>'🏆','label'=>'10+ Sales'];
        elseif ($completedSales >= 1) $achievements[] = ['icon'=>'🎯','label'=>'First Sale'];
        if ((int) db_get_value("SELECT COUNT(*) FROM users WHERE id = ? AND verification_status = 'verified'", [$userId])) $achievements[] = ['icon'=>'✅','label'=>'Verified'];
        $joined = db_get_value("SELECT created_at FROM users WHERE id = ?", [$userId]);
        if ($joined && strtotime($joined) < strtotime('2026-06-01')) $achievements[] = ['icon'=>'🌟','label'=>'Early Adopter'];
        if (($userRewards['tier'] ?? 'bronze') !== 'bronze') { $tierIcon = $userRewards['tier'] === 'platinum' ? '💎' : ($userRewards['tier'] === 'gold' ? '🥇' : '🥈'); $achievements[] = ['icon'=>$tierIcon,'label'=>ucfirst($userRewards['tier']) . ' reviewer']; }
    } catch (Exception $e) {}
}

// Trust score is maintained by trust_engine.php — just read it
$trustScore = 30;
if ($isLoggedIn) {
    try {
        $ts = db_get_value("SELECT trust_score FROM users WHERE id = ?", [$userId]);
        if ($ts !== null && $ts !== false) $trustScore = (int)$ts;
    } catch (Exception $e) {
        // Column missing — safe fallback
        $trustScore = 30;
    }
}

$recommendations = [];
if ($isLoggedIn && $role !== 'driver') {
    try {
        $lookingFor = db_get_rows("SELECT DISTINCT p.name, COUNT(DISTINCT c.buyer_id) as interested_count FROM conversations c JOIN products p ON c.product_id = p.id WHERE c.seller_id = ? AND c.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) GROUP BY p.name ORDER BY interested_count DESC LIMIT 2", [$userId]) ?: [];
        foreach ($lookingFor as $l) $recommendations[] = ['icon'=>'🔥','text'=>"{$l['interested_count']} buyers interested in " . htmlspecialchars($l['name'])];
        $trending = db_get_row("SELECT category, COUNT(*) as cnt FROM products WHERE location = ? AND is_available = 1 AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY category ORDER BY cnt DESC LIMIT 1", [$userLocation]);
        if ($trending && $trending['cnt'] > 0) $recommendations[] = ['icon'=>'📈','text'=>"Trending in {$userLocation}: " . ucfirst($trending['category'])];
        if ($weatherData) { if (stripos($weatherData['desc'], 'rain') !== false) $recommendations[] = ['icon'=>'🌧️','text'=>"Rain expected — good time to plant"]; elseif (stripos($weatherData['desc'], 'sun') !== false) $recommendations[] = ['icon'=>'☀️','text'=>"Sunny — ensure adequate irrigation"]; }
    } catch (Exception $e) {}
}
if (empty($recommendations) && $role !== 'driver') { $recommendations[] = ['icon'=>'💡','text'=>'List more products to attract more buyers']; $recommendations[] = ['icon'=>'📊','text'=>'Check market prices daily to price competitively']; }

$testimonials = [];
try { $testimonials = db_get_rows("SELECT * FROM testimonials WHERE is_active = 1 ORDER BY RAND() LIMIT 5") ?: []; } catch (Exception $e) {}
if (empty($testimonials)) { $testimonials = [['author_name'=>'Mary Wanjiru','author_role'=>'Farmer','author_location'=>'Nakuru','quote'=>'SmartFarm helped me sell 500kg of maize in just 3 days.','rating'=>5],['author_name'=>'John Mwangi','author_role'=>'Farmer','author_location'=>'Kiambu','quote'=>'I now sell directly to buyers in Nairobi at double the price.','rating'=>5],['author_name'=>'Grace Achieng','author_role'=>'Buyer','author_location'=>'Kisumu','quote'=>'The freshest produce I have found anywhere. Delivery is always on time.','rating'=>5]]; }

$lastUpdated = date('Y-m-d H:i:s');

// Conversation view
$viewingConvId = isset($_GET['conversation']) ? intval($_GET['conversation']) : 0;
if ($viewingConvId > 0 && $isLoggedIn) {
    $conv = db_get_row("SELECT * FROM conversations WHERE id = ? AND (buyer_id = ? OR seller_id = ?)", [$viewingConvId, $userId, $userId]);
    if ($conv) {
        $viewingConversation = $conv;
        $conversationMessages = getConversationMessages($viewingConvId, $userId);
        $product = db_get_row("SELECT * FROM products WHERE id = ?", [$conv['product_id']]);
        if ($product) { $viewingConversation['product_name'] = $product['name']; $viewingConversation['product_price'] = $product['price']; }
        $otherId = ($conv['buyer_id'] == $userId) ? $conv['seller_id'] : $conv['buyer_id'];
        $otherUser = db_get_row("SELECT name, phone, phone_visible FROM users WHERE id = ?", [$otherId]);
        if ($otherUser) { $viewingConversation['other_name'] = $otherUser['name']; $viewingConversation['other_phone'] = ($otherUser['phone_visible'] ?? 0) ? $otherUser['phone'] : null; $viewingConversation['other_id'] = $otherId; }
    }
}
$viewingOrderChat = null; $orderChatMessages = [];
if (isset($_GET['order_chat']) && $isLoggedIn) {
    $ocId = (int)$_GET['order_chat'];
    if (userCanAccessOrderChat($userId, $ocId)) {
        $viewingOrderChat = db_get_row("SELECT o.*, us.name AS seller_name, ub.name AS buyer_name FROM orders o LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE o.id = ?", [$ocId]);
        $orderChatMessages = getOrderMessages($ocId);
    }
}

// Article view
$viewingArticle = null; $articleComments = [];
if (isset($_GET['view_article'])) {
    $articleId = intval($_GET['view_article']);
    $viewingArticle = db_get_row("SELECT a.*, u.name as author_name FROM articles a JOIN users u ON a.author_id = u.id WHERE a.id = ? AND a.is_published = 1", [$articleId]);
    if ($viewingArticle) {
        if (!isset($_SESSION['viewed_article_' . $articleId])) { db_query("UPDATE articles SET views_count = views_count + 1 WHERE id = ?", [$articleId]); $_SESSION['viewed_article_' . $articleId] = true; }
        $articleComments = db_get_rows("SELECT * FROM comments WHERE article_id = ? ORDER BY created_at DESC", [$articleId]) ?: [];
    }
}

$advisoryArticles = db_get_rows("SELECT a.id AS numeric_id, a.article_id, a.title, a.excerpt, a.category, a.views_count, DATE_FORMAT(a.published_at, '%b %d, %Y') as date, CASE a.category WHEN 'crops' THEN '🌾' WHEN 'livestock' THEN '🐄' WHEN 'organic' THEN '🌱' WHEN 'pest' THEN '🐛' WHEN 'soil' THEN '🪴' WHEN 'weather' THEN '🌤️' WHEN 'general' THEN '📚' ELSE '📚' END as emoji FROM articles a WHERE a.is_published = 1 ORDER BY a.published_at DESC LIMIT 6") ?: [];
$allArticles = db_get_rows("SELECT a.id AS numeric_id, a.article_id, a.title, a.excerpt, a.category, a.views_count, DATE_FORMAT(a.published_at, '%b %d, %Y') as date, CASE a.category WHEN 'crops' THEN '🌾' WHEN 'livestock' THEN '🐄' WHEN 'organic' THEN '🌱' WHEN 'pest' THEN '🐛' WHEN 'soil' THEN '🪴' WHEN 'weather' THEN '🌤️' WHEN 'general' THEN '📚' ELSE '📚' END as emoji FROM articles a WHERE a.is_published = 1 ORDER BY a.published_at DESC LIMIT 100") ?: [];

$roleDisplay = $isLoggedIn ? ucfirst(str_replace('_', ' ', $role)) : 'Guest';
if ($isLoggedIn && !isset($_SESSION['fingerprint'])) setSessionFingerprint();

$activeSection = isset($_GET['section']) ? $_GET['section'] : 'dashboard';
if ($isLoggedIn && $role === 'driver' && (!isset($_GET['section']) || $_GET['section'] === 'dashboard')) $activeSection = 'driver-home';
$renderNonDriver = !($isLoggedIn && $role === 'driver');

// Pick the most relevant "active" order for the top-of-dashboard escrow bar
$escrowOrder = null;
if ($isLoggedIn && $role !== 'specialist') {
    foreach (['dispatched','confirmed','payment_held','pending_payment','completed','refund_requested','refunded'] as $wantStatus) {
        foreach ($myOrders as $o) { if (($o['status'] ?? '') === $wantStatus) { $escrowOrder = $o; break 2; } }
    }
    if (!$escrowOrder && !empty($mySales)) $escrowOrder = $mySales[0];
}

// ============================================================
// SLIDE-UP SHOUTOUT POPUP (bottom-right, once per login session)
// ============================================================
// Reads `system_settings.active_global_shoutout` which the admin panel
// writes as JSON like:
//
//   {
//     "user_id": 10,
//     "user_name": "Isaac kamau",
//     "buyer_name": "Isaac kamau",
//     "title": "🏆 Isaac is our Top Buyer!",
//     "message": "We're thrilled to celebrate Isaac…",
//     "personal_title": "🏆 You are a Top Buyer!",
//     "personal_message": "Congratulations! …",
//     "created_at": "2026-11-10 09:31:18"
//   }
//
// Two audiences:
//   • The celebrated user (viewer.id === user_id):
//       → uses `personal_title` / `personal_message`
//   • Everyone else:
//       → uses `title` / `message`
//
// Legacy payloads (missing user_id but having buyer_name) are normalized
// by looking up the user by name. Payloads with no user identity at all
// are treated as a generic "community celebration" and shown to everyone.
//
// Fires once per login session. Append `?force_shoutout=1` to any dashboard
// URL to bypass the once-per-login gate (useful for testing).
$showShoutout    = false;
$shoutoutData    = null;
$shoutoutIsForMe = false;

$forceShoutout = !empty($_GET['force_shoutout']);

if ($isLoggedIn && $role !== 'driver' && $role !== 'specialist') {
    try {
        $alreadyShown = !empty($_SESSION['sf_shoutout_seen_this_login']);

        if (!$alreadyShown || $forceShoutout) {
            $settingRow = db_get_row(
                "SELECT setting_value FROM system_settings WHERE setting_key = 'active_global_shoutout'"
            );

            if ($settingRow && !empty($settingRow['setting_value'])) {
                $decoded = json_decode($settingRow['setting_value'], true);

                $isFresh = is_array($decoded)
                    && !empty($decoded['message'])
                    && !empty($decoded['created_at'])
                    && strtotime($decoded['created_at']) >= strtotime('-24 hours');

                if ($isFresh) {
                    // ── Normalize field names ─────────────────────────
                    $normalized = [
                        'title'            => $decoded['title']            ?? '',
                        'message'          => $decoded['message'],
                        'personal_title'   => $decoded['personal_title']   ?? '',
                        'personal_message' => $decoded['personal_message'] ?? '',
                        'created_at'       => $decoded['created_at'],
                    ];

                    // user_id: prefer explicit user_id, else buyer_id
                    if (!empty($decoded['user_id'])) {
                        $normalized['user_id'] = (int)$decoded['user_id'];
                    } elseif (!empty($decoded['buyer_id'])) {
                        $normalized['user_id'] = (int)$decoded['buyer_id'];
                    }

                    // user_name: prefer user_name, else buyer_name
                    if (!empty($decoded['user_name'])) {
                        $normalized['user_name'] = $decoded['user_name'];
                    } elseif (!empty($decoded['buyer_name'])) {
                        $normalized['user_name'] = $decoded['buyer_name'];
                    }

                    // If we still have no user_id but do have a name,
                    // look it up in the DB so "is this me?" works.
                    if (empty($normalized['user_id']) && !empty($normalized['user_name'])) {
                        $matched = db_get_row(
                            "SELECT id FROM users WHERE name = ? AND is_active = 1 LIMIT 1",
                            [$normalized['user_name']]
                        );
                        if ($matched) {
                            $normalized['user_id'] = (int)$matched['id'];
                        }
                    }

                    // Last-resort fallbacks so the popup still renders
                    if (empty($normalized['user_name'])) {
                        $normalized['user_name'] = 'SmartFarm Community';
                    }
                    if (empty($normalized['user_id'])) {
                        $normalized['user_id'] = 'community-' . md5($normalized['created_at']);
                    }

                    // Decide the audience
                    $shoutoutIsForMe = ((int)$normalized['user_id'] === (int)$userId);

                    // If we don't have personal copy, fall back to the
                    // generic title/message (still works, just not personal)
                    if ($shoutoutIsForMe) {
                        if (empty($normalized['personal_title'])) {
                            $normalized['personal_title'] = "🏆 You are a Top Buyer!";
                        }
                        if (empty($normalized['personal_message'])) {
                            $normalized['personal_message'] = $normalized['message'];
                        }
                    }

                    $shoutoutData = $normalized;
                    $showShoutout = true;

                    if (!$forceShoutout) {
                        $_SESSION['sf_shoutout_seen_this_login'] = time();
                    }
                }
            }
        }
    } catch (Exception $e) {
        $showShoutout = false;
    }
}

$breadcrumbs = [['label'=>'Dashboard','icon'=>'fa-home','url'=>'dashboard.php?section=dashboard']];
switch ($activeSection) {
    case 'marketplace':    $breadcrumbs[] = ['label'=>'Marketplace','icon'=>'fa-store','url'=>'']; break;
    case 'cart':           $breadcrumbs[] = ['label'=>'Cart','icon'=>'fa-shopping-cart','url'=>'']; break;
    case 'products':       $breadcrumbs[] = ['label'=>'My Products','icon'=>'fa-box','url'=>'']; break;
    case 'sales':          $breadcrumbs[] = ['label'=>'My Sales','icon'=>'fa-receipt','url'=>'']; break;
    case 'orders':         $breadcrumbs[] = ['label'=>'My Orders','icon'=>'fa-shopping-cart','url'=>'']; break;
    case 'messages':       $breadcrumbs[] = ['label'=>'Messages','icon'=>'fa-comment-dots','url'=>'']; break;
    case 'order-chats':    $breadcrumbs[] = ['label'=>'Order Chats','icon'=>'fa-comments','url'=>'']; break;
    case 'delivery-notes': $breadcrumbs[] = ['label'=>'Delivery Notes','icon'=>'fa-truck','url'=>'']; break;
    case 'receipt-notes':  $breadcrumbs[] = ['label'=>'Goods Received Notes','icon'=>'fa-clipboard-check','url'=>'']; break;
    case 'articles':       $breadcrumbs[] = ['label'=>'My Articles','icon'=>'fa-newspaper','url'=>'']; break;
    case 'write-article':  $breadcrumbs[] = ['label'=>'Write Article','icon'=>'fa-pen-fancy','url'=>'']; break;
    case 'driver-home':        $breadcrumbs = [['label'=>'Driver Home','icon'=>'fa-tachometer-alt','url'=>'']]; break;
    case 'driver-assignments': $breadcrumbs = [['label'=>'Driver Home','icon'=>'fa-tachometer-alt','url'=>'dashboard.php?section=driver-home'],['label'=>'All Assignments','icon'=>'fa-box','url'=>'']]; break;
    case 'driver-earnings':    $breadcrumbs = [['label'=>'Driver Home','icon'=>'fa-tachometer-alt','url'=>'dashboard.php?section=driver-home'],['label'=>'Earnings','icon'=>'fa-wallet','url'=>'']]; break;
    case 'driver-messages':    $breadcrumbs = [['label'=>'Driver Home','icon'=>'fa-tachometer-alt','url'=>'dashboard.php?section=driver-home'],['label'=>'Dispatch Chat','icon'=>'fa-comments','url'=>'']]; break;
    case 'driver-history':     $breadcrumbs = [['label'=>'Driver Home','icon'=>'fa-tachometer-alt','url'=>'dashboard.php?section=driver-home'],['label'=>'History','icon'=>'fa-history','url'=>'']]; break;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1.0">
    <title><?=$roleDisplay?> - SmartFarm</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <style>
        :root{--p:#2D6A4F;--pd:#1B4332;--a:#52B788;--al:#95D5B2;--d:#EF476F;--w:#FFD166;--bg:#F8FAF9;--b2:#FFF;--b3:#F0F4F2;--t:#1B4332;--tm:#6B9080;--bc:#D8E2DC;--bl:#E8F0EC;--r:12px;--rx:20px;--tr:all .3s ease}
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--t);line-height:1.5;min-height:100vh;display:flex}
        ::-webkit-scrollbar{width:6px;height:6px}
        ::-webkit-scrollbar-track{background:#E8ECEA;border-radius:10px}
        ::-webkit-scrollbar-thumb{background:#2D6A4F;border-radius:10px}
        .sidebar{width:270px;background:#1B4332;color:#fff;min-height:100vh;position:fixed;top:0;left:0;bottom:0;overflow-y:auto;z-index:1001;transition:transform .3s ease;box-shadow:4px 0 20px rgba(0,0,0,.15)}
        .sidebar-header{padding:1.2rem 1.5rem;border-bottom:1px solid rgba(255,255,255,.1);display:flex;align-items:center;gap:12px}
        .sidebar-logo{display:flex;align-items:center;gap:10px;text-decoration:none;color:#fff}
        .sidebar-logo .logo-icon{width:40px;height:40px;background:linear-gradient(135deg,#2D6A4F,#52B788);border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:1.1rem;box-shadow:0 4px 12px rgba(45,106,79,.3)}
        .sidebar-logo .logo-text{font-size:1.2rem;font-weight:800;letter-spacing:-.5px}
        .sidebar-logo .logo-text span{color:#52B788}
        .sidebar-user{padding:1rem 1.5rem;border-bottom:1px solid rgba(255,255,255,.08);background:rgba(255,255,255,.04)}
        .sidebar-user .user-name{font-weight:600;font-size:.95rem}
        .sidebar-user .user-role{font-size:.7rem;opacity:.6;text-transform:uppercase;letter-spacing:.5px}
        .sidebar-user .user-location{font-size:.7rem;opacity:.5;margin-top:2px}
        .sidebar-nav{padding:.5rem 0 2rem}
        .sidebar-nav .nav-section{font-size:.65rem;text-transform:uppercase;letter-spacing:1.5px;opacity:.4;padding:.5rem 1.5rem .3rem;font-weight:700}
        .sidebar-nav a{display:flex;align-items:center;gap:12px;padding:.6rem 1.5rem;color:rgba(255,255,255,.65);text-decoration:none;transition:all .2s ease;font-size:.85rem;border-left:3px solid transparent}
        .sidebar-nav a:hover,.sidebar-nav a.active{background:rgba(255,255,255,.06);color:#fff;border-left-color:#52B788}
        .sidebar-nav a i{width:22px;text-align:center;font-size:1rem}
        .sidebar-nav a .badge-side{background:#EF476F;color:#fff;font-size:.6rem;padding:.1rem .55rem;border-radius:12px;margin-left:auto;font-weight:700}
        .sidebar-nav a .badge-side.green{background:#2D6A4F}
        .main-wrapper{margin-left:270px;flex:1;display:flex;flex-direction:column;min-height:100vh}
        .topbar{background:#fff;border-bottom:1px solid #E8ECEA;padding:0 2rem;height:68px;display:flex;justify-content:space-between;align-items:center;position:sticky;top:0;z-index:1000;box-shadow:0 2px 12px rgba(0,0,0,.04)}
        .topbar-left{display:flex;align-items:center;gap:16px;flex:1;min-width:0}
        .menu-toggle{background:none;border:none;font-size:1.3rem;color:#1B4332;cursor:pointer;padding:6px 10px;border-radius:8px;display:none}
        .breadcrumbs{display:flex;align-items:center;gap:6px;font-size:.8rem;color:#6B9080;flex-wrap:wrap;min-width:0}
        .breadcrumbs a{color:#6B9080;text-decoration:none;display:inline-flex;align-items:center;gap:4px;white-space:nowrap}
        .breadcrumbs a:hover{color:#2D6A4F}
        .breadcrumbs .sep{opacity:.4;font-size:.6rem}
        .breadcrumbs .current{color:#1B4332;font-weight:600;display:inline-flex;align-items:center;gap:4px;white-space:nowrap}
        .topbar-right{display:flex;align-items:center;gap:14px}
        .topbar-right .notif-btn{position:relative;background:none;border:none;font-size:1.15rem;color:#1B4332;cursor:pointer;padding:8px 12px;border-radius:10px;transition:all .2s}
        .topbar-right .notif-btn:hover{background:#F5F7F6}
        .notif-badge{position:absolute;top:-2px;right:-2px;background:#EF476F;color:#fff;font-size:.6rem;min-width:20px;height:20px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;padding:0 5px;border:2px solid #fff}
        @keyframes pulse-badge{0%,100%{transform:scale(1);box-shadow:0 0 0 0 rgba(239,71,111,.6)}50%{transform:scale(1.3);box-shadow:0 0 0 8px rgba(239,71,111,0)}}
        .topbar-right .user-info{font-size:.8rem;color:#6B9080;display:flex;align-items:center;gap:8px}
        .topbar-right .user-info strong{color:#1B4332}
        .btn-logout-top{background:rgba(239,71,111,.12);border:1.5px solid #EF476F;color:#EF476F;padding:.3rem 1rem;border-radius:20px;cursor:pointer;font-weight:600;font-size:.75rem;transition:all .2s;text-decoration:none}
        .btn-logout-top:hover{background:#EF476F;color:#fff}
        .live-indicator{display:flex;align-items:center;gap:6px;font-size:.7rem;color:#6B9080;background:#F0F7F4;padding:5px 12px;border-radius:20px;white-space:nowrap}
        .live-dot{width:8px;height:8px;border-radius:50%;background:#52B788;animation:pulse-dot 1.5s ease-in-out infinite;flex-shrink:0}
        @keyframes pulse-dot{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.4;transform:scale(.7)}}
        .notif-toast{position:fixed;bottom:24px;right:24px;background:#1B4332;color:#fff;padding:16px 24px;border-radius:14px;box-shadow:0 8px 32px rgba(0,0,0,.25);z-index:9998;display:none;max-width:400px;border-left:5px solid #52B788;animation:slideUp .3s ease}
        @keyframes slideUp{from{opacity:0;transform:translateY(20px)}to{opacity:1;transform:translateY(0)}}
        .notif-toast .toast-title{font-weight:600;font-size:.9rem}
        .notif-toast .toast-msg{font-size:.8rem;opacity:.8;margin-top:4px;white-space:pre-line}
        .notif-toast .toast-close{position:absolute;top:8px;right:12px;background:none;border:none;color:#fff;opacity:.5;cursor:pointer;font-size:1.1rem}
        .notif-dropdown{position:absolute;top:100%;right:0;width:440px;max-height:520px;background:#fff;border:1px solid #E8ECEA;border-radius:16px;box-shadow:0 12px 48px rgba(0,0,0,.12);display:none;overflow:hidden;margin-top:10px;z-index:1500}
        .notif-dropdown.show{display:block}
        .notif-dropdown-header{padding:.8rem 1.2rem;border-bottom:1px solid #E8ECEA;display:flex;justify-content:space-between;align-items:center;background:#F8FAF9}
        .notif-dropdown-header h4{margin:0;font-size:.9rem;font-weight:700}
        .notif-dropdown-body{overflow-y:auto;max-height:400px}
        .notif-dropdown-item{padding:.7rem 1rem;border-bottom:1px solid #F0F4F2;transition:all .15s;cursor:pointer}
        .notif-dropdown-item:hover{background:#F8FAF9}
        .notif-dropdown-item.unread{background:#F0F7F4;border-left:4px solid #2D6A4F}
        .notif-dropdown-item .notif-title{font-weight:600;font-size:.82rem;color:#1B4332}
        .notif-dropdown-item .notif-message{font-size:.75rem;color:#6B9080;white-space:pre-line;margin-top:2px}
        .notif-dropdown-item .notif-time{font-size:.65rem;color:#95B7A8;margin-top:4px;display:block}
        .notif-dropdown-empty{padding:2.5rem;text-align:center;color:#6B9080}
        .notif-dropdown-empty i{font-size:3rem;opacity:.2;display:block;margin-bottom:.8rem}
        .mark-all-read{font-size:.7rem;color:#2D6A4F;cursor:pointer;text-decoration:none;font-weight:600}
        .content-area{flex:1;padding:2rem;max-width:1440px;width:100%;margin:0 auto}
        .stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1rem;margin-bottom:1.5rem}
        .stat-card{background:#fff;padding:1.2rem;border-radius:14px;border:1px solid #E8ECEA;text-align:center;transition:all .25s;box-shadow:0 2px 8px rgba(0,0,0,.03);position:relative}
        .stat-card:hover{transform:translateY(-3px);box-shadow:0 8px 24px rgba(45,106,79,.10);border-color:#B7E4C7}
        .stat-number{font-size:2rem;font-weight:800;color:#2D6A4F;letter-spacing:-.5px}
        .stat-label{font-size:.75rem;color:#6B9080;font-weight:500;margin-top:2px}
        .trend{display:inline-flex;align-items:center;gap:4px;font-size:.7rem;font-weight:700;margin-top:6px;padding:.15rem .55rem;border-radius:10px}
        .trend.up{background:#D8F3DC;color:#2D6A4F}
        .trend.down{background:#FFD6D6;color:#A4161A}
        .trend.flat{background:#F0F4F2;color:#6B9080}
        .trust-ring-wrap{display:flex;align-items:center;justify-content:center;margin-bottom:.4rem}
        .trust-ring{width:64px;height:64px;position:relative}
        .trust-ring svg{transform:rotate(-90deg)}
        .trust-ring .bg{stroke:#E8F0EC;stroke-width:6;fill:none}
        .trust-ring .fg{stroke:#52B788;stroke-width:6;fill:none;stroke-linecap:round;stroke-dasharray:170;stroke-dashoffset:170;transition:stroke-dashoffset 1.2s ease-out}
        .trust-ring .val{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);font-size:.95rem;font-weight:800;color:#2D6A4F}
        .profile-meter{background:#fff;border:1px solid #E8ECEA;border-radius:14px;padding:1rem 1.2rem;margin-bottom:1.2rem;box-shadow:0 2px 8px rgba(0,0,0,.03);display:flex;align-items:center;gap:1rem;flex-wrap:wrap}
        .profile-meter .pm-label{font-size:.78rem;font-weight:600;color:#1B4332;display:flex;align-items:center;gap:.5rem}
        .profile-meter .pm-track{flex:1;min-width:160px;height:8px;background:#E8F0EC;border-radius:6px;overflow:hidden;position:relative}
        .profile-meter .pm-fill{height:100%;background:linear-gradient(90deg,#2D6A4F,#52B788);border-radius:6px;transition:width 1s ease-out}
        .profile-meter .pm-pct{font-size:.9rem;font-weight:800;color:#2D6A4F;min-width:44px;text-align:right}
        .profile-meter .pm-tip{font-size:.72rem;color:#6B9080;flex-basis:100%;margin-top:.3rem}
        .profile-meter .pm-tip a{color:#2D6A4F;font-weight:600;text-decoration:none}
        .quick-head{display:flex;align-items:center;gap:.5rem;font-size:.75rem;color:#6B9080;font-weight:600;text-transform:uppercase;letter-spacing:.5px;margin-bottom:.6rem}
        .quick-actions{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:.8rem;margin-bottom:1.5rem}
        .qa-btn{display:flex;align-items:center;gap:.7rem;padding:.9rem 1.1rem;background:#fff;border:1.5px solid #E8ECEA;border-radius:14px;text-decoration:none;color:#1B4332;font-weight:600;font-size:.82rem;transition:all .25s;position:relative;box-shadow:0 2px 8px rgba(0,0,0,.02);cursor:pointer}
        .qa-btn:hover{border-color:#52B788;background:#F0F7F4;transform:translateY(-2px)}
        .qa-btn .qa-icon{width:40px;height:40px;border-radius:11px;background:linear-gradient(135deg,#2D6A4F,#52B788);color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.05rem;flex-shrink:0}
        .qa-btn .qa-label{flex:1;min-width:0}
        .qa-btn .qa-count{background:#EF476F;color:#fff;font-size:.65rem;padding:.1rem .5rem;border-radius:10px;font-weight:700}
        .qa-btn.coming-soon{opacity:.7}
        .qa-btn.coming-soon::after{content:'SOON';position:absolute;top:-6px;right:-6px;background:#FFD166;color:#1B4332;font-size:.55rem;font-weight:800;padding:2px 6px;border-radius:8px}
        .escrow-flow{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;padding:.6rem 1rem;background:#F0F7F4;border-radius:12px;margin-bottom:1.2rem;font-size:.75rem;font-weight:500}
        .escrow-step{padding:.3rem .8rem;border-radius:20px;background:#fff;color:#6B9080;text-align:center;min-width:70px;font-size:.7rem;border:1px solid #E8ECEA;transition:all .25s}
        .escrow-step.active{background:#2D6A4F;color:#fff;border-color:#2D6A4F;box-shadow:0 4px 12px rgba(45,106,79,.3);font-weight:700;transform:scale(1.05)}
        .escrow-step.done{background:#D8F3DC;color:#2D6A4F;border-color:#95D5B2;font-weight:600}
        .escrow-step.done::after{content:' ✓';color:#2D6A4F;font-weight:800}
        .escrow-arrow{color:#2D6A4F;font-weight:700}
        .escrow-step i{margin-right:.3rem;font-size:.65rem}
        .card{background:#fff;border-radius:16px;border:1px solid #E8ECEA;overflow:hidden;margin-bottom:1.2rem;box-shadow:0 2px 8px rgba(0,0,0,.03)}
        .card:hover{box-shadow:0 4px 16px rgba(45,106,79,.06)}
        .card-header{padding:.8rem 1.2rem;border-bottom:1px solid #E8ECEA;background:#F8FAF9;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.5rem}
        .card-title{font-size:.9rem;font-weight:700;display:flex;align-items:center;gap:.6rem;color:#1B4332}
        .card-body{padding:1.2rem;overflow-x:auto}
        .two-col{display:grid;grid-template-columns:1.6fr 1fr;gap:1rem;margin-bottom:1.5rem}
        @media(max-width:900px){.two-col{grid-template-columns:1fr}}
        .chart-wrap{position:relative;height:220px}
        .activity-feed{max-height:360px;overflow-y:auto}
        .activity-item{display:flex;gap:.8rem;padding:.7rem 0;border-bottom:1px solid #F0F4F2;align-items:flex-start}
        .activity-item:last-child{border-bottom:none}
        .activity-icon{width:36px;height:36px;border-radius:10px;background:#F0F7F4;display:flex;align-items:center;justify-content:center;font-size:1rem;flex-shrink:0}
        .activity-body{flex:1;min-width:0}
        .activity-text{font-size:.82rem;font-weight:500;color:#1B4332;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .activity-meta{font-size:.7rem;color:#6B9080;margin-top:2px}
        .activity-time{font-size:.65rem;color:#95B7A8;white-space:nowrap;margin-left:.5rem;flex-shrink:0}
        .weather-card{background:linear-gradient(135deg,#2D6A4F,#52B788);color:#fff;border-radius:16px;padding:1.3rem;position:relative;overflow:hidden}
        .weather-card::before{content:'';position:absolute;top:-40px;right:-40px;width:140px;height:140px;border-radius:50%;background:rgba(255,255,255,.08)}
        .weather-temp{font-size:2.6rem;font-weight:800;letter-spacing:-1px;line-height:1;margin:.3rem 0}
        .weather-desc{font-size:.85rem;opacity:.9}
        .weather-loc{font-size:.75rem;opacity:.75;display:flex;align-items:center;gap:4px;margin-bottom:.5rem}
        .weather-meta{display:flex;gap:1rem;font-size:.72rem;opacity:.85;margin-top:.8rem;position:relative;z-index:1}
        .weather-meta span{display:flex;align-items:center;gap:4px}
        .achievements-row{display:flex;gap:.7rem;flex-wrap:wrap;padding:.6rem 0}
        .achievement-badge{display:inline-flex;align-items:center;gap:.5rem;padding:.55rem 1rem;border-radius:14px;background:linear-gradient(135deg,rgba(255,255,255,.9),rgba(240,247,244,.9));border:1.5px solid #E8F0EC;font-size:.78rem;font-weight:600;color:#1B4332;transition:all .25s;box-shadow:0 2px 6px rgba(0,0,0,.03)}
        .achievement-badge:hover{transform:translateY(-2px);border-color:#B7E4C7}
        .recommendations-list{display:flex;flex-direction:column;gap:.5rem}
        .recommendation-item{display:flex;align-items:flex-start;gap:.7rem;padding:.7rem .9rem;background:linear-gradient(90deg,#FFF8E1,#FFFDF5);border-left:4px solid #FFD166;border-radius:10px;font-size:.82rem;color:#1B4332}
        .recommendation-item .rec-icon{font-size:1.15rem;flex-shrink:0}
        .testimonials-wrap{position:relative;overflow:hidden;border-radius:16px;background:linear-gradient(135deg,#1B4332,#2D6A4F);padding:1.5rem;color:#fff}
        .testimonials-track{display:flex;transition:transform .5s ease;gap:1rem}
        .testimonial-card{min-width:100%;flex-shrink:0;padding:.5rem}
        .testimonial-card .quote{font-size:.95rem;line-height:1.6;font-style:italic;opacity:.95;margin-bottom:.8rem;position:relative;padding-left:1.5rem}
        .testimonial-card .quote::before{content:'"';position:absolute;left:0;top:-10px;font-size:3rem;color:#52B788;font-family:Georgia,serif;line-height:1}
        .testimonial-card .author{display:flex;align-items:center;gap:.7rem;font-size:.8rem}
        .testimonial-card .author .avatar{width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg,#52B788,#95D5B2);display:flex;align-items:center;justify-content:center;font-weight:800;color:#1B4332}
        .testimonial-card .author .info strong{display:block;font-weight:700}
        .testimonial-card .author .info small{opacity:.7;font-size:.7rem}
        .testimonial-card .stars{color:#FFD166;margin-top:.3rem;font-size:.85rem;letter-spacing:2px}
        .testimonial-dots{display:flex;justify-content:center;gap:.4rem;margin-top:1rem}
        .testimonial-dots .dot{width:8px;height:8px;border-radius:50%;background:rgba(255,255,255,.3);cursor:pointer;transition:all .3s;border:none;padding:0}
        .testimonial-dots .dot.active{background:#FFD166;width:24px;border-radius:4px}
        .btn{display:inline-flex;align-items:center;gap:8px;padding:8px 20px;border-radius:20px;font-weight:600;border:none;cursor:pointer;font-size:.82rem;text-decoration:none;white-space:nowrap;font-family:'Inter',sans-serif;transition:all .2s;box-shadow:0 2px 8px rgba(0,0,0,.06)}
        .btn:hover{transform:translateY(-1px);box-shadow:0 4px 16px rgba(0,0,0,.1)}
        .btn-primary{background:#2D6A4F;color:#fff}
        .btn-primary:hover{background:#1B4332}
        .btn-success{background:#52B788;color:#fff}
        .btn-danger{background:#EF476F;color:#fff}
        .btn-outline{background:transparent;border:2px solid #2D6A4F;color:#2D6A4F}
        .btn-sm{padding:5px 14px;font-size:.72rem;border-radius:16px}
        .btn-warning{background:#FFD166;color:#1B4332}
        .badge{display:inline-flex;padding:.12rem .5rem;border-radius:12px;font-size:.62rem;font-weight:700}
        .badge-success{background:#D8F3DC;color:#2D6A4F}
        .badge-warning{background:#FFF3CD;color:#856404}
        .badge-danger{background:#FFD6D6;color:#A4161A}
        .badge-info{background:#D1ECF1;color:#0C5460}
        .msg{padding:.8rem 1.2rem;border-radius:10px;margin-bottom:.8rem;font-weight:600;font-size:.85rem;border-left:5px solid;white-space:pre-line}
        .msg-success{background:#D8F3DC;border-color:#2D6A4F;color:#1B4332}
        .msg-error{background:#FFD6D6;border-color:#A4161A;color:#660708}
        .guest-banner{text-align:center;padding:3rem 2rem;background:linear-gradient(135deg,#2D6A4F,#1B4332);color:#fff;border-radius:16px;margin-bottom:1.5rem}
        .guest-banner h1{font-size:2rem;font-weight:800}
        .form-group{margin-bottom:.7rem}
        .form-group label{display:block;font-size:.78rem;font-weight:600;color:#6B9080;margin-bottom:.2rem}
        .form-group input,.form-group select,.form-group textarea{width:100%;padding:.5rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;font-family:'Inter',sans-serif;font-size:.82rem;background:#fff}
        .form-group input:focus,.form-group select:focus,.form-group textarea:focus{outline:none;border-color:#2D6A4F;box-shadow:0 0 0 3px rgba(45,106,79,.1)}
        .checkbox-group{display:flex;flex-wrap:wrap;gap:.4rem}
        .checkbox-group label{display:flex;align-items:center;gap:5px;font-size:.78rem;cursor:pointer;padding:.3rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;background:#fff}
        .table{width:100%;border-collapse:collapse;font-size:.78rem}
        .table th{background:#F8FAF9;padding:.5rem .7rem;text-align:left;font-weight:700;color:#6B9080;font-size:.7rem;text-transform:uppercase}
        .table td{padding:.5rem .7rem;border-bottom:1px solid #F0F4F2}
        .table tr:hover{background:#F8FAF9}
        .table .escrow-flow{padding:.3rem .5rem;margin:0;gap:.25rem;font-size:.62rem;background:transparent;flex-wrap:nowrap}
        .table .escrow-step{padding:.12rem .45rem;font-size:.58rem;min-width:auto;border-radius:14px;white-space:nowrap}
        .table .escrow-step i{display:none}
        .table .escrow-arrow{font-size:.55rem}
        .pickup-badge{background:#FFF8E1;color:#856404;padding:.25rem .7rem;border-radius:8px;font-weight:800;font-family:ui-monospace,monospace;letter-spacing:.15rem;border:1.5px dashed #FFB020;cursor:pointer;font-size:.75rem;display:inline-block}
        .pickup-badge:hover{background:#FFE9A8}
        .pickup-code-card{background:#fff;border:1.5px dashed #FFB020;border-radius:14px;padding:1.1rem 1.3rem;margin-bottom:.8rem;transition:all .2s}
        .pickup-code-card:hover{border-style:solid;box-shadow:0 6px 20px rgba(255,176,32,.15)}
        .pickup-code-card .big-code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;background:#FFF8E1;border:2px dashed #FFB020;color:#856404;padding:.7rem 1.4rem;border-radius:12px;font-weight:800;font-size:1.8rem;letter-spacing:.4rem;display:inline-block}
        .empty-state{text-align:center;padding:3rem 2rem;color:#6B9080}
        .empty-state .empty-icon{font-size:4rem;opacity:.25;display:block;margin-bottom:1rem}
        .empty-state h3{color:#1B4332;font-size:1.05rem;margin-bottom:.4rem}
        .empty-state.pos h3{color:#2D6A4F}
        .conversation-item{display:flex;align-items:center;padding:.7rem 1rem;border-bottom:1px solid #F0F4F2;cursor:pointer;text-decoration:none;color:#1B4332}
        .conversation-item:hover{background:#F8FAF9}
        .conversation-item.unread{background:#F0F7F4;border-left:4px solid #2D6A4F}
        .conversation-item .avatar{width:40px;height:40px;border-radius:50%;background:#2D6A4F;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:1rem;flex-shrink:0;margin-right:.8rem}
        .conversation-item .conv-info{flex:1;min-width:0}
        .conversation-item .conv-info .conv-name{font-weight:600;font-size:.85rem}
        .conversation-item .conv-info .conv-last-msg{font-size:.75rem;color:#6B9080;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .conversation-item .conv-meta{text-align:right;flex-shrink:0;margin-left:.5rem}
        .conversation-item .conv-meta .conv-time{font-size:.65rem;color:#95B7A8}
        .conversation-item .conv-meta .unread-count{background:#EF476F;color:#fff;font-size:.6rem;padding:.1rem .5rem;border-radius:12px;font-weight:700}
        .chat-container{display:flex;flex-direction:column;height:500px;background:#fff;border-radius:16px;border:1px solid #E8ECEA;overflow:hidden}
        .chat-header{padding:.8rem 1.2rem;background:#F8FAF9;border-bottom:1px solid #E8ECEA;display:flex;justify-content:space-between;align-items:center}
        .chat-messages{flex:1;overflow-y:auto;padding:1.2rem;background:#F5F7F6}
        .chat-message{margin-bottom:.8rem;max-width:78%}
        .chat-message.sent{margin-left:auto}
        .chat-message.received{margin-right:auto}
        .chat-message .bubble{padding:.7rem 1rem;border-radius:14px;font-size:.82rem;word-wrap:break-word}
        .chat-message.sent .bubble{background:#2D6A4F;color:#fff;border-bottom-right-radius:4px}
        .chat-message.received .bubble{background:#fff;border:1px solid #E8ECEA;color:#1B4332;border-bottom-left-radius:4px}
        .chat-message .msg-time{font-size:.6rem;color:#6B9080;margin-top:.2rem;display:block}
        .chat-input{display:flex;padding:.6rem 1rem;border-top:1px solid #E8ECEA;background:#fff;gap:.6rem;align-items:flex-end}
        .chat-input textarea{flex:1;padding:.5rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;font-family:'Inter',sans-serif;font-size:.8rem;resize:none;min-height:40px;max-height:100px;background:#F8FAF9}
        .ai-bubble{position:fixed;bottom:24px;right:24px;width:60px;height:60px;border-radius:50%;background:linear-gradient(135deg,#2D6A4F,#52B788);color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.5rem;cursor:pointer;box-shadow:0 8px 24px rgba(45,106,79,.4);z-index:9997;transition:all .3s;border:none}
        .ai-bubble:hover{transform:scale(1.1)}
        .ai-panel{position:fixed;bottom:100px;right:24px;width:380px;max-width:calc(100vw - 48px);height:520px;background:#fff;border-radius:20px;box-shadow:0 16px 48px rgba(0,0,0,.2);z-index:9998;display:none;flex-direction:column;overflow:hidden;border:1px solid #E8ECEA}
        .ai-panel.show{display:flex}
        .ai-panel-header{background:linear-gradient(135deg,#2D6A4F,#52B788);color:#fff;padding:1rem 1.2rem;display:flex;justify-content:space-between;align-items:center}
        .ai-panel-header h4{font-size:.9rem;font-weight:700;display:flex;align-items:center;gap:.5rem;margin:0}
        .ai-panel-header .close{background:none;border:none;color:#fff;font-size:1.2rem;cursor:pointer;opacity:.8}
        .ai-panel-body{flex:1;overflow-y:auto;padding:1rem;background:#F8FAF9;display:flex;flex-direction:column;gap:.6rem}
        .ai-msg{padding:.7rem .9rem;border-radius:12px;font-size:.82rem;max-width:85%;line-height:1.5}
        .ai-msg.bot{background:#fff;border:1px solid #E8ECEA;align-self:flex-start;color:#1B4332}
        .ai-msg.user{background:#2D6A4F;color:#fff;align-self:flex-end}
        .ai-msg.soon{background:#FFF8E1;border:1px dashed #FFD166;color:#856404;font-style:italic}
        .ai-panel-footer{padding:.7rem;background:#fff;border-top:1px solid #E8ECEA;display:flex;gap:.5rem}
        .ai-panel-footer input{flex:1;padding:.5rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;font-family:'Inter',sans-serif;font-size:.82rem;background:#F8FAF9}
        .ai-panel-footer button{background:#2D6A4F;color:#fff;border:none;padding:.5rem .9rem;border-radius:10px;cursor:pointer;font-weight:600}
        .modal{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.45);z-index:2000;align-items:center;justify-content:center}
        .modal.show{display:flex}
        .modal-content{background:#fff;border-radius:20px;max-width:560px;width:92%;max-height:85vh;overflow-y:auto;padding:1.5rem;position:relative;box-shadow:0 24px 64px rgba(0,0,0,.2)}
        .modal-close{position:absolute;top:.6rem;right:.6rem;background:#F0F4F2;border:none;width:30px;height:30px;border-radius:50%;cursor:pointer;font-size:.9rem}
        .search-wrapper{flex:2;min-width:180px;position:relative}
        .search-results{display:none;position:absolute;top:100%;left:0;right:0;background:#fff;border:1px solid #E8ECEA;border-radius:12px;max-height:350px;overflow-y:auto;z-index:1001;box-shadow:0 8px 32px rgba(0,0,0,.1);margin-top:4px}
        .search-result-item{padding:.7rem 1rem;border-bottom:1px solid #F0F4F2;cursor:pointer;display:flex;align-items:center;gap:.8rem}
        .product-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:1.2rem}
        .product-card{background:#fff;border:1px solid #E8ECEA;border-radius:14px;padding:1.2rem;transition:all .25s;display:flex;flex-direction:column;overflow:hidden}
        .product-card:hover{border-color:#52B788;box-shadow:0 4px 20px rgba(45,106,79,.08);transform:translateY(-3px)}
        .product-card .product-thumb{width:calc(100% + 2.4rem);margin:-1.2rem -1.2rem .8rem -1.2rem;aspect-ratio:16/10;background:#F0F4F2;overflow:hidden;border-radius:14px 14px 0 0;position:relative}
        .product-card .product-thumb img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .35s ease}
        .product-card:hover .product-thumb img{transform:scale(1.06)}
        .product-card .product-thumb .thumb-placeholder{width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:#B7C9C0;font-size:2.5rem;background:linear-gradient(135deg,#F0F7F4,#E8F0EC)}
        .product-price{font-size:1.4rem;font-weight:800;color:#2D6A4F;margin:.4rem 0}
        .payment-badge{display:inline-flex;align-items:center;gap:4px;padding:.2rem .6rem;border-radius:12px;font-size:.62rem;font-weight:600;background:#E8F5E9;color:#2D6A4F}
        .payment-select{display:flex;gap:.3rem;flex-wrap:wrap;margin:.3rem 0}
        .payment-option{padding:.25rem .7rem;border:2px solid #E8ECEA;border-radius:10px;cursor:pointer;font-size:.7rem;background:#fff}
        .payment-option:hover,.payment-option.selected{border-color:#2D6A4F;background:#F0F7F4}
        .article-full{background:#fff;border-radius:16px;border:1px solid #E8ECEA;padding:2rem;margin-bottom:1.5rem}
        .article-full h1{font-size:2rem;color:#1B4332;margin-bottom:.3rem}
        .article-meta{color:#6B9080;font-size:.8rem;margin-bottom:1rem;display:flex;gap:1.5rem;flex-wrap:wrap;border-bottom:1px solid #E8ECEA;padding-bottom:.8rem}
        .article-content{font-size:1rem;line-height:1.9;color:#1B4332}
        .comment-box{background:#F8FAF9;border-radius:12px;padding:1rem;margin-top:1.5rem}
        .comment-box textarea{width:100%;padding:.6rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;font-family:'Inter',sans-serif;font-size:.82rem;min-height:70px}
        .comment-item{padding:.6rem .8rem;background:#fff;border-radius:10px;margin-bottom:.5rem;border-left:3px solid #52B788}
        .comment-item .comment-user{font-weight:600;font-size:.8rem;color:#2D6A4F}
        .comment-item .comment-time{font-size:.65rem;color:#6B9080;margin-left:.5rem}
        .section-page{display:none}
        .section-page.active{display:block}
        .footer{background:#1B4332;color:#95D5B2;padding:1.5rem 5% 1rem;margin-top:auto;text-align:center;font-size:.75rem}
        .footer a{color:#95D5B2;text-decoration:none}
        .back-link{display:inline-flex;align-items:center;gap:4px;color:#2D6A4F;text-decoration:none;font-weight:600;margin-bottom:1rem;font-size:.85rem}

        /* ===== CLEAN PROFESSIONAL DRIVER UI ===== */
        .dv-wrap{max-width:1100px;margin:0 auto;padding-top:1rem;}
        .dv-header-clean{background:#fff;border:1px solid #E2E8F0;border-radius:12px;padding:1.5rem;margin-bottom:1.5rem;}
        .dv-status-btn{display:inline-flex;align-items:center;gap:.5rem;padding:.5rem 1rem;border-radius:8px;font-size:.85rem;font-weight:600;border:1px solid transparent;cursor:pointer;transition:all .2s;}
        .dv-status-btn.online{background:#ECFDF5;color:#10B981;border-color:#A7F3D0;}
        .dv-status-btn.offline{background:#F1F5F9;color:#64748B;border-color:#E2E8F0;}
        .dv-status-btn .dot{width:8px;height:8px;border-radius:50%;background:currentColor;}
        .dv-metrics-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:1rem;margin-top:1.5rem;padding-top:1.5rem;border-top:1px solid #E2E8F0;}
        .dv-metric-clean .label{font-size:.75rem;color:#64748B;text-transform:uppercase;font-weight:600;letter-spacing:.5px;}
        .dv-metric-clean .value{font-size:1.25rem;font-weight:700;color:#0F172A;margin-top:.25rem;}
        .dv-metric-clean .unit{font-size:.85rem;color:#64748B;font-weight:500;}
        .dv-card-clean{background:#fff;border:1px solid #E2E8F0;border-radius:12px;overflow:hidden;margin-bottom:1.5rem;}
        .mt-6{margin-top:1.5rem;}
        .dv-card-header{padding:1.5rem;border-bottom:1px solid #E2E8F0;display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;}
        .dv-badge{display:inline-block;padding:.2rem .6rem;border-radius:6px;font-size:.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.5px;}
        .status-active{background:#ECFDF5;color:#10B981;}
        .dv-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:1.5rem;padding:1.5rem;background:#F8FAFC;border-bottom:1px solid #E2E8F0;}
        .dv-grid-col{display:flex;flex-direction:column;gap:.25rem;}
        .dv-label{font-size:.7rem;font-weight:700;color:#64748B;text-transform:uppercase;letter-spacing:.5px;margin-bottom:.25rem;}
        .dv-value-main{font-size:1rem;font-weight:600;color:#0F172A;}
        .dv-value-sub{font-size:.85rem;color:#64748B;}
        .dv-route-clean{display:flex;flex-direction:column;gap:.5rem;}
        .dv-route-clean .point{display:flex;align-items:flex-start;gap:.75rem;}
        .dv-route-clean .marker{width:10px;height:10px;border-radius:50%;margin-top:5px;flex-shrink:0;}
        .dv-route-clean .marker.pickup{background:#10B981;}
        .dv-route-clean .marker.drop{background:#EF4444;}
        .dv-route-clean .place{font-size:.9rem;font-weight:600;color:#0F172A;}
        .dv-route-clean .address{font-size:.8rem;color:#64748B;}
        .dv-route-clean .line{width:2px;height:16px;background:#E2E8F0;margin-left:4px;}
        .dv-progress{display:flex;padding:1rem 1.5rem;background:#fff;border-bottom:1px solid #E2E8F0;gap:.5rem;overflow-x:auto;}
        .dv-progress .step{font-size:.75rem;font-weight:600;color:#94A3B8;padding:.4rem .8rem;border-radius:6px;white-space:nowrap;}
        .dv-progress .step.done{color:#10B981;}
        .dv-progress .step.current{background:#F1F5F9;color:#0F172A;}
        .dv-actions-clean{padding:1.5rem;display:flex;gap:.75rem;flex-wrap:wrap;border-bottom:1px solid #E2E8F0;}
        .dv-btn-primary, .dv-btn-success, .dv-btn-warn, .dv-btn-outline{display:inline-flex;align-items:center;justify-content:center;padding:.75rem 1.25rem;border-radius:8px;font-size:.9rem;font-weight:600;cursor:pointer;border:none;transition:all .2s;text-decoration:none;}
        .dv-btn-primary{background:#10B981;color:#fff;}
        .dv-btn-primary:hover{background:#059669;}
        .dv-btn-success{background:#0F172A;color:#fff;}
        .dv-btn-success:hover{background:#1E293B;}
        .dv-btn-warn{background:#F59E0B;color:#fff;}
        .dv-btn-warn:hover{background:#D97706;}
        .dv-btn-outline{background:#fff;border:1px solid #E2E8F0;color:#0F172A;}
        .dv-btn-outline:hover{background:#F8FAFC;}
        .dv-btn-outline.sm{padding:.4rem .8rem;font-size:.8rem;}
        .dv-job-clean{background:#fff;border:1px solid #E2E8F0;border-radius:12px;padding:1.25rem;transition:border-color .2s;}
        .dv-job-clean:hover{border-color:#CBD5E1;box-shadow:0 4px 12px rgba(0,0,0,.03);}
        @media(max-width:768px){.dv-grid{grid-template-columns:1fr 1fr;}.dv-grid-col[style*="span 2"]{grid-column:span 2;}}
        .cond-choice{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:.7rem .3rem;border:2px solid #E8ECEA;border-radius:12px;cursor:pointer;font-size:.7rem;font-weight:700;color:#6B8A7D;text-align:center;transition:all .15s;background:#fff}
        .cond-choice:hover{border-color:#52B788;background:#F0F7F4}
        .cond-choice.selected{border-color:#0B8457;background:#E8FFF3;color:#0B8457;box-shadow:0 4px 12px rgba(11,132,87,.15)}
        .media-preview{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.5rem}
        .media-thumb{position:relative;width:100px;height:100px;border-radius:10px;overflow:hidden;border:1px solid #E8ECEA}
        .media-thumb img,.media-thumb video{width:100%;height:100%;object-fit:cover}
        .media-thumb .badge-media{position:absolute;bottom:4px;left:4px;background:rgba(0,0,0,.6);color:#fff;font-size:.55rem;padding:2px 6px;border-radius:6px}
        .rewards-banner{background:linear-gradient(135deg,#FFB020,#FF8C00);color:#1B1B1B;border-radius:14px;padding:.9rem 1.2rem;margin-bottom:1.2rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;box-shadow:0 6px 18px rgba(255,176,32,.25)}
        .rewards-banner .rb-icon{font-size:2rem}
        .rewards-banner .rb-text{flex:1;min-width:200px}
        .rewards-banner .rb-text strong{font-size:.95rem;font-weight:800;display:block}
        .rewards-banner .rb-text small{font-size:.75rem;opacity:.85}
        .rewards-banner .rb-tier{background:#1B1B1B;color:#FFD166;padding:.35rem .9rem;border-radius:20px;font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.5px}
        .note-mini{display:flex;align-items:center;gap:.8rem;padding:.8rem 1rem;background:#fff;border:1px solid #E8ECEA;border-radius:12px;margin-bottom:.5rem;transition:all .2s}
        .note-mini:hover{border-color:#B7E4C7;box-shadow:0 4px 16px rgba(45,106,79,.06)}
        .note-mini .note-icon{width:40px;height:40px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:1rem;background:#E8FFF3;color:#0B8457;flex-shrink:0}
        .note-mini .note-body{flex:1;min-width:0}
        .note-mini .note-title{font-size:.85rem;font-weight:700}
        .note-mini .note-meta{font-size:.72rem;color:#6B9080;margin-top:.15rem}
        .oc-message{display:flex;gap:.7rem;margin-bottom:.8rem}
        .oc-message .oc-avatar{width:34px;height:34px;border-radius:50%;background:#2D6A4F;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.9rem;flex-shrink:0}
        .oc-message.buyer .oc-avatar{background:#2D6A4F}
        .oc-message.seller .oc-avatar{background:#0B8457}
        .oc-message.driver .oc-avatar{background:#FFB020;color:#1B1B1B}
        .oc-message.admin .oc-avatar{background:#E5484D}
        .oc-message .oc-bubble{background:#F8FAF9;padding:.6rem .9rem;border-radius:12px;font-size:.82rem;max-width:80%}
        .oc-message .oc-bubble strong{display:block;font-size:.72rem;color:#6B9080;margin-bottom:.15rem}
        .oc-message .oc-bubble .oc-time{font-size:.65rem;color:#95B7A8;display:block;margin-top:.3rem}
        .oc-message.mine .oc-bubble{background:#2D6A4F;color:#fff}
        .oc-message.mine .oc-bubble strong{color:rgba(255,255,255,.8)}
        .oc-message.mine .oc-bubble .oc-time{color:rgba(255,255,255,.7)}
        .pending-banner{background:linear-gradient(135deg,#FFF3CD,#FFE9A8);border-left:5px solid #FFB020;padding:1rem 1.2rem;border-radius:14px;margin-bottom:1.2rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap}
        .pending-banner .pb-icon{font-size:2rem}
        .pending-banner .pb-text{flex:1;min-width:200px}
        .pending-banner .pb-text strong{font-size:.95rem;font-weight:800;display:block;color:#856404}
        .pending-banner .pb-text small{font-size:.78rem;color:#856404}

        /* Professional Buy Button */
        .btn-buy-now { display: flex; align-items: center; justify-content: center; gap: 0.5rem; width: 100%; padding: 0.8rem; background: #00A651; color: #fff; border: none; border-radius: 10px; font-weight: 700; font-size: 0.9rem; cursor: pointer; transition: all 0.2s; box-shadow: 0 4px 12px rgba(0, 166, 81, 0.2); }
        .btn-buy-now:hover { background: #008f45; transform: translateY(-1px); box-shadow: 0 6px 16px rgba(0, 166, 81, 0.3); }

        /* Floating STK Checkout Modal */
        .stk-modal { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(17, 24, 39, 0.6); backdrop-filter: blur(4px); z-index: 9999; display: none; align-items: center; justify-content: center; padding: 1rem; }
        .stk-modal.show { display: flex; }
        .stk-modal-content { background: #fff; width: 100%; max-width: 440px; border-radius: 24px; box-shadow: 0 24px 64px rgba(0,0,0,0.2); overflow: hidden; position: relative; transform: translateY(20px); animation: slideUpFade 0.3s forwards; }
        @keyframes slideUpFade { to { transform: translateY(0); opacity: 1; } }
        .stk-modal-header { padding: 1.5rem; border-bottom: 1px solid #F3F4F6; display: flex; justify-content: space-between; align-items: center; background: #FAFAFA; }
        .stk-modal-header h3 { margin: 0; font-size: 1.1rem; font-weight: 800; color: #111827; display: flex; align-items: center; gap: 0.5rem; }
        .stk-modal-close { background: #E5E7EB; border: none; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; cursor: pointer; color: #4B5563; transition: all 0.2s; }
        .stk-modal-close:hover { background: #D1D5DB; color: #111827; }
        .stk-modal-body { padding: 1.5rem; }
        .stk-product-summary { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 1.5rem; background: #F9FAFB; padding: 1rem; border-radius: 12px; border: 1px solid #E5E7EB; }
        .stk-product-name { font-weight: 700; color: #111827; font-size: 0.95rem; }
        .stk-product-price { font-weight: 800; color: #059669; font-size: 1.1rem; }
        .stk-form-group { margin-bottom: 1.2rem; }
        .stk-form-group label { display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 0.4rem; }
        .stk-input-wrap { display: flex; align-items: center; border: 2px solid #E5E7EB; border-radius: 12px; padding: 0.6rem 1rem; transition: border-color 0.2s; background: #fff; }
        .stk-input-wrap:focus-within { border-color: #059669; box-shadow: 0 0 0 4px rgba(5,150,105,0.1); }
        .stk-input-wrap i { color: #9CA3AF; margin-right: 0.6rem; font-size: 1.1rem; }
        .stk-input-wrap input { border: none; outline: none; flex: 1; font-size: 1rem; font-weight: 600; color: #111827; background: transparent; }
        .stk-input-wrap input::placeholder { color: #D1D5DB; font-weight: 400; }
        .stk-total-box { background: #ECFDF5; border: 1px solid #A7F3D0; border-radius: 12px; padding: 1rem; margin-bottom: 1.5rem; }
        .stk-total-row { display: flex; justify-content: space-between; font-size: 0.85rem; color: #047857; margin-bottom: 0.5rem; }
        .stk-total-row:last-child { margin-bottom: 0; font-size: 1.1rem; font-weight: 800; border-top: 1px dashed #A7F3D0; padding-top: 0.5rem; margin-top: 0.5rem; }
        .stk-btn-checkout { width: 100%; background: #059669; color: #fff; border: none; padding: 1rem; border-radius: 12px; font-weight: 700; font-size: 1rem; cursor: pointer; transition: background 0.2s; display: flex; justify-content: center; align-items: center; gap: 0.5rem; }
        .stk-btn-checkout:hover { background: #047857; }
        .stk-btn-checkout:disabled { background: #A7F3D0; cursor: not-allowed; }
        .stk-feedback { margin-top: 1rem; padding: 0.8rem; border-radius: 8px; font-size: 0.85rem; font-weight: 600; text-align: center; display: none; }
        .stk-feedback.error { display: block; background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; }
        .stk-feedback.info { display: block; background: #EFF6FF; color: #2563EB; border: 1px solid #BFDBFE; }
        .stk-feedback.success { display: block; background: #ECFDF5; color: #059669; border: 1px solid #A7F3D0; }
        .stk-loading-overlay { position: absolute; top: 0; left: 0; right: 0; bottom: 0; background: rgba(255,255,255,0.9); z-index: 10; display: none; flex-direction: column; align-items: center; justify-content: center; border-radius: 24px; }
        .stk-loading-overlay.show { display: flex; }
        .stk-spinner { width: 40px; height: 40px; border: 4px solid #E5E7EB; border-top-color: #059669; border-radius: 50%; animation: spin 1s linear infinite; margin-bottom: 1rem; }
        @keyframes spin { to { transform: rotate(360deg); } }

                /* ===== STK WAITING & SUCCESS PANELS ===== */
        .stk-wait-panel, .stk-success-panel {
            display: none;
            text-align: center;
            padding: 2rem 1rem;
            animation: fadeIn 0.3s ease;
        }
        .stk-wait-panel.show, .stk-success-panel.show {
            display: block;
        }
        .stk-wait-spinner {
            width: 60px;
            height: 60px;
            border: 4px solid #E5E7EB;
            border-top-color: #059669;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin: 0 auto 1.5rem;
        }
        .stk-wait-title {
            font-size: 1.2rem;
            font-weight: 800;
            color: #111827;
            margin-bottom: 0.5rem;
        }
        .stk-wait-desc {
            font-size: 0.9rem;
            color: #6B7280;
            margin-bottom: 1.5rem;
            line-height: 1.5;
        }
        .stk-wait-amount {
            font-size: 1.5rem;
            font-weight: 800;
            color: #059669;
            margin-bottom: 1rem;
        }
        .stk-wait-timer {
            font-size: 0.85rem;
            font-weight: 600;
            color: #EF4444;
            background: #FEF2F2;
            display: inline-block;
            padding: 0.4rem 1rem;
            border-radius: 20px;
        }
        .stk-success-icon {
            font-size: 4rem;
            color: #10B981;
            margin-bottom: 1rem;
            animation: scaleIn 0.4s ease;
        }
        @keyframes scaleIn {
            from { transform: scale(0.5); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }

        /* ★ PHOTO UPLOAD — image preview styling */
        .product-image-preview { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .5rem; }
        .product-image-preview .preview-thumb { position: relative; width: 110px; height: 110px; border-radius: 12px; overflow: hidden; border: 1.5px solid #E8ECEA; background: #F8FAF9; }
        .product-image-preview .preview-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .product-image-preview .preview-thumb .preview-remove { position: absolute; top: 3px; right: 3px; background: rgba(0,0,0,.6); color: #fff; border: none; width: 22px; height: 22px; border-radius: 50%; cursor: pointer; font-size: .7rem; display: flex; align-items: center; justify-content: center; }
        .product-image-preview .preview-meta { font-size: .7rem; color: #6B9080; margin-top: .3rem; flex-basis: 100%; }
        input[type="file"].photo-input { padding: .55rem .8rem; border: 1.5px solid #E8ECEA; border-radius: 10px; width: 100%; background: #fff; font-family: 'Inter', sans-serif; font-size: .8rem; }
        input[type="file"].photo-input:focus { outline: none; border-color: #2D6A4F; box-shadow: 0 0 0 3px rgba(45,106,79,.1); }

        /* ============ CART ============ */
        .btn-add-cart {
            display: flex; align-items: center; justify-content: center; gap: 0.5rem;
            width: 100%; margin-top: 0.5rem; padding: 0.7rem;
            background: #fff; color: #00A651;
            border: 2px solid #00A651; border-radius: 10px;
            font-weight: 700; font-size: 0.85rem; cursor: pointer; transition: all 0.2s;
            font-family: 'Inter', sans-serif;
        }
        .btn-add-cart:hover { background: #ECFDF5; transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,166,81,.15); }
        .btn-add-cart:disabled { opacity: 0.6; cursor: wait; }
        .btn-add-cart.in-cart { background: #ECFDF5; border-color: #008f45; }

        #cartFab {
            position: fixed; bottom: 100px; right: 24px;
            width: 60px; height: 60px; border-radius: 50%;
            background: linear-gradient(135deg, #FF8C00, #FFB020);
            color: #fff; display: flex; align-items: center; justify-content: center;
            font-size: 1.5rem; cursor: pointer; z-index: 9996;
            box-shadow: 0 8px 24px rgba(255,140,0,.45);
            border: none; transition: all .25s;
        }
        #cartFab:hover { transform: scale(1.08); }
        #cartFab .cart-badge {
            position: absolute; top: -4px; right: -4px;
            background: #EF476F; color: #fff;
            font-size: .7rem; min-width: 22px; height: 22px;
            border-radius: 50%; display: flex; align-items: center; justify-content: center;
            font-weight: 800; border: 2px solid #fff; padding: 0 4px;
        }

        .cart-modal { position: fixed; inset: 0; background: rgba(17,24,39,.6); backdrop-filter: blur(4px); z-index: 9999; display: none; align-items: center; justify-content: center; padding: 1rem; }
        .cart-modal.show { display: flex; }
        .cart-modal-content { background: #fff; width: 100%; max-width: 640px; max-height: 90vh; border-radius: 24px; box-shadow: 0 24px 64px rgba(0,0,0,.25); display: flex; flex-direction: column; overflow: hidden; }
        .cart-modal-header { padding: 1.2rem 1.5rem; border-bottom: 1px solid #F3F4F6; display: flex; justify-content: space-between; align-items: center; background: #FAFAFA; }
        .cart-modal-header h3 { margin: 0; font-size: 1.1rem; font-weight: 800; color: #111827; display: flex; align-items: center; gap: .5rem; }
        .cart-modal-body { flex: 1; overflow-y: auto; padding: 1.2rem 1.5rem; }
        .cart-item { display: flex; gap: 1rem; padding: .8rem 0; border-bottom: 1px solid #F3F4F6; align-items: center; }
        .cart-item img, .cart-item .no-img { width: 60px; height: 60px; border-radius: 10px; border: 1px solid #E5E7EB; flex-shrink: 0; object-fit: cover; }
        .cart-item .no-img { background: #F3F4F6; display: flex; align-items: center; justify-content: center; color: #9CA3AF; }
        .cart-item-info { flex: 1; min-width: 0; }
        .cart-item-info .ci-name { font-weight: 700; font-size: .9rem; color: #111827; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .cart-item-info .ci-seller { font-size: .72rem; color: #6B7280; }
        .cart-item-info .ci-price { font-weight: 800; color: #059669; font-size: .9rem; margin-top: .2rem; }
        .cart-qty { display: flex; align-items: center; border: 1.5px solid #E5E7EB; border-radius: 10px; overflow: hidden; }
        .cart-qty button { background: #F9FAFB; border: none; width: 30px; height: 32px; cursor: pointer; font-weight: 800; color: #374151; font-size: 1rem; }
        .cart-qty button:hover { background: #E5E7EB; }
        .cart-qty input { width: 46px; text-align: center; border: none; outline: none; font-size: .85rem; font-weight: 700; background: #fff; font-family: 'Inter', sans-serif; }
        .cart-remove { background: none; border: none; color: #EF4444; cursor: pointer; padding: .4rem; font-size: .9rem; }
        .cart-summary { padding: 1.2rem 1.5rem; background: #F9FAFB; border-top: 1px solid #E5E7EB; }
        .cart-summary .row { display: flex; justify-content: space-between; font-size: .85rem; margin-bottom: .4rem; color: #374151; }
        .cart-summary .row.total { font-size: 1.15rem; font-weight: 800; color: #059669; border-top: 1px dashed #D1D5DB; padding-top: .6rem; margin-top: .4rem; }
        .cart-modal-footer { padding: 1rem 1.5rem 1.2rem; }
        .cart-checkout-btn { width: 100%; background: #00A651; color: #fff; border: none; padding: 1rem; border-radius: 12px; font-weight: 800; font-size: 1rem; cursor: pointer; display: flex; justify-content: center; align-items: center; gap: .5rem; font-family: 'Inter', sans-serif; }
        .cart-checkout-btn:hover { background: #008f45; }
        .cart-checkout-btn:disabled { opacity: .6; cursor: wait; }
        .cart-empty { text-align: center; padding: 3rem 1rem; color: #6B7280; }
        .cart-empty i { font-size: 3rem; opacity: .25; display: block; margin-bottom: .8rem; }

        /* ===== SLIDE-UP SHOUTOUT POPUP (bottom-right, non-blocking) ===== */
.shoutout-popup {
    position: fixed;
    right: 24px;
    bottom: 100px;                 /* clears the cart FAB (bottom:100px) & AI bubble (bottom:24px) */
    width: 380px;
    max-width: calc(100vw - 48px);
    z-index: 9995;                 /* below the AI panel (9998) and modals (9999/2000) */
    background: linear-gradient(135deg, #FFFBEB 0%, #FFF5D6 100%);
    border: 2px solid #FFD166;
    border-radius: 20px;
    box-shadow: 0 20px 50px rgba(255, 176, 32, 0.35), 0 8px 20px rgba(0,0,0,.12);
    padding: 1.1rem 1.2rem 1.2rem;
    overflow: hidden;
    transform: translateY(calc(100% + 40px));
    opacity: 0;
    visibility: hidden;
    transition: transform 0.6s cubic-bezier(0.175, 0.885, 0.32, 1.275),
                opacity 0.4s ease,
                visibility 0.4s ease;
    pointer-events: none;
}
.shoutout-popup.show {
    transform: translateY(0);
    opacity: 1;
    visibility: visible;
    pointer-events: auto;
}
.shoutout-popup.hide {
    transform: translateY(calc(100% + 40px));
    opacity: 0;
    visibility: hidden;
    pointer-events: none;
}

/* Confetti pieces — absolutely positioned inside the popup, falling downward */
.shoutout-confetti {
    position: absolute;
    top: -12px;
    width: 9px;
    height: 14px;
    border-radius: 2px;
    opacity: 0;
    pointer-events: none;
    animation: confettiFall 2.8s linear infinite;
}
.shoutout-popup.show .shoutout-confetti { opacity: 1; }
.shoutout-confetti.c1 { background: #FFD166; left: 8%;   animation-delay: 0s; }
.shoutout-confetti.c2 { background: #52B788; left: 20%;  animation-delay: 0.4s; border-radius: 50%; width: 8px; height: 8px; }
.shoutout-confetti.c3 { background: #EF476F; left: 33%;  animation-delay: 0.9s; }
.shoutout-confetti.c4 { background: #FFB020; left: 46%;  animation-delay: 0.2s; border-radius: 50%; width: 7px; height: 7px; }
.shoutout-confetti.c5 { background: #52B788; left: 60%;  animation-delay: 0.7s; }
.shoutout-confetti.c6 { background: #FFD166; left: 72%;  animation-delay: 1.1s; border-radius: 50%; width: 8px; height: 8px; }
.shoutout-confetti.c7 { background: #EF476F; left: 85%;  animation-delay: 0.5s; }
.shoutout-confetti.c8 { background: #FFB020; left: 93%;  animation-delay: 1.3s; border-radius: 50%; width: 7px; height: 7px; }
@keyframes confettiFall {
    0%   { transform: translateY(0)    rotate(0deg);   opacity: 0; }
    10%  { opacity: 1; }
    90%  { opacity: 1; }
    100% { transform: translateY(180px) rotate(360deg); opacity: 0; }
}

/* ===== Audience-specific accents ===== */
.shoutout-popup.shoutout-for-me {
    background: linear-gradient(135deg, #FFFBEB 0%, #FFF5D6 100%);
    border-color: #FFD166;
    box-shadow: 0 20px 50px rgba(255, 176, 32, 0.4), 0 8px 20px rgba(0,0,0,.12);
}
.shoutout-popup.shoutout-for-me .si-eyebrow { color: #B8860B; }
.shoutout-popup.shoutout-for-me .si-cta     { background: #FFB020; color: #1B1B1B; }

.shoutout-popup.shoutout-for-other {
    background: linear-gradient(135deg, #F0F9FF 0%, #E0F2FE 100%);
    border-color: #38BDF8;
    box-shadow: 0 20px 50px rgba(56, 189, 248, 0.35), 0 8px 20px rgba(0,0,0,.12);
}
.shoutout-popup.shoutout-for-other .si-eyebrow { color: #0369A1; }
.shoutout-popup.shoutout-for-other .si-title   { color: #0C4A6E; }
.shoutout-popup.shoutout-for-other .si-message { color: #0C4A6E; }
.shoutout-popup.shoutout-for-other .si-cta     { background: #0EA5E9; color: #fff; }
.shoutout-popup.shoutout-for-other .si-cta:hover { background: #0284C7; }
.shoutout-popup.shoutout-for-other .si-close   { background: #38BDF8; color: #fff; }
.shoutout-popup.shoutout-for-other .si-progress { background: linear-gradient(90deg, #38BDF8, #0EA5E9); }

/* Confetti colours for "for other" – blue-themed */
.shoutout-for-other .shoutout-confetti.c1,
.shoutout-for-other .shoutout-confetti.c5 { background: #38BDF8; }
.shoutout-for-other .shoutout-confetti.c2,
.shoutout-for-other .shoutout-confetti.c6 { background: #0EA5E9; }
.shoutout-for-other .shoutout-confetti.c3,
.shoutout-for-other .shoutout-confetti.c7 { background: #7DD3FC; }
.shoutout-for-other .shoutout-confetti.c4,
.shoutout-for-other .shoutout-confetti.c8 { background: #E0F2FE; }

/* Radial glow behind the icon */
.si-glow {
    position: absolute;
    top: -40%; right: -20%;
    width: 220px; height: 220px;
    background: radial-gradient(circle, rgba(255, 209, 102, 0.45) 0%, transparent 70%);
    pointer-events: none;
    animation: siGlow 3s ease-in-out infinite alternate;
    z-index: 0;
}
@keyframes siGlow {
    from { opacity: 0.6; transform: scale(0.9); }
    to   { opacity: 1;   transform: scale(1.2); }
}

.shoutout-popup-inner {
    position: relative;
    z-index: 2;
    display: flex;
    align-items: flex-start;
    gap: 0.85rem;
}

.si-icon {
    font-size: 2.2rem;
    flex-shrink: 0;
    animation: siBounce 2s ease-in-out infinite;
    line-height: 1;
}
@keyframes siBounce {
    0%, 100% { transform: translateY(0); }
    50%      { transform: translateY(-5px); }
}

.si-body { flex: 1; min-width: 0; }
.si-eyebrow {
    font-size: 0.66rem;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    color: #B8860B;
    margin-bottom: 0.3rem;
}
.si-title {
    font-size: 1rem;
    font-weight: 800;
    color: #4A3B00;
    margin-bottom: 0.35rem;
    line-height: 1.3;
}
.si-message {
    font-size: 0.83rem;
    font-weight: 500;
    color: #5C4A00;
    line-height: 1.55;
    margin-bottom: 0.7rem;
    white-space: pre-line;
}
.si-cta {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.45rem 1rem;
    background: #FFB020;
    color: #1B1B1B;
    font-weight: 800;
    font-size: 0.76rem;
    border-radius: 20px;
    text-decoration: none;
    transition: all 0.2s;
    box-shadow: 0 3px 10px rgba(255, 176, 32, 0.4);
}
.si-cta:hover {
    background: #FF8C00;
    transform: translateY(-1px);
    box-shadow: 0 5px 16px rgba(255, 140, 0, 0.55);
}
.si-close {
    position: absolute;
    top: -6px;
    right: -6px;
    background: #FFD166;
    border: 2px solid #fff;
    color: #1B1B1B;
    width: 26px; height: 26px;
    border-radius: 50%;
    cursor: pointer;
    font-size: 0.7rem;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s;
    z-index: 3;
    font-weight: 800;
    box-shadow: 0 2px 6px rgba(0,0,0,.15);
}
.si-close:hover {
    background: #FF8C00;
    transform: rotate(90deg);
}

/* Entry progress bar showing auto-hide countdown */
.si-progress {
    position: absolute;
    bottom: 0;
    left: 0;
    height: 3px;
    width: 100%;
    background: linear-gradient(90deg, #FFB020, #FF8C00);
    border-bottom-left-radius: 20px;
    border-bottom-right-radius: 20px;
    transform-origin: left;
    transform: scaleX(0);
    z-index: 2;
}
.shoutout-popup.show .si-progress {
    animation: siProgress 12s linear forwards;
}
@keyframes siProgress {
    from { transform: scaleX(1); }
    to   { transform: scaleX(0); }
}

@media (max-width: 600px) {
    .shoutout-popup {
        right: 12px;
        left: 12px;
        bottom: 90px;
        width: auto;
        max-width: none;
        padding: 0.9rem 1rem 1rem;
    }
    .si-icon { font-size: 1.8rem; }
    .si-title { font-size: 0.92rem; }
    .si-message { font-size: 0.78rem; }
}
        @keyframes siSlideIn {
            from { opacity: 0; transform: translateY(-10px) scale(0.99); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        .shoutout-inline.si-hiding {
            opacity: 0;
            transform: translateY(-8px);
            max-height: 0;
            margin-bottom: 0;
            padding-top: 0;
            padding-bottom: 0;
            border-width: 0;
            transition: opacity .3s ease, transform .3s ease, max-height .3s ease,
                        margin .3s ease, padding .3s ease, border-width .3s ease;
        }
        .si-glow {
            position: absolute;
            top: -40%; right: -10%;
            width: 200px; height: 200px;
            background: radial-gradient(circle, rgba(255, 209, 102, 0.35) 0%, transparent 70%);
            pointer-events: none;
            animation: siGlow 3s ease-in-out infinite alternate;
        }
        @keyframes siGlow {
            from { opacity: 0.5; transform: scale(0.9); }
            to   { opacity: 1;   transform: scale(1.15); }
        }
        .si-icon {
            font-size: 2.2rem;
            flex-shrink: 0;
            position: relative;
            z-index: 1;
            animation: siBounce 2s ease-in-out infinite;
        }
        @keyframes siBounce {
            0%, 100% { transform: translateY(0); }
            50%      { transform: translateY(-5px); }
        }
        .si-body { flex: 1; min-width: 0; position: relative; z-index: 1; }
        .si-eyebrow {
            font-size: 0.66rem;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            color: #B8860B;
            margin-bottom: 0.3rem;
        }
        .si-message {
            font-size: 0.9rem;
            font-weight: 600;
            color: #4A3B00;
            line-height: 1.5;
            margin-bottom: 0.6rem;
            white-space: pre-line;
        }
        .si-cta {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.45rem 1.1rem;
            background: #FFB020;
            color: #1B1B1B;
            font-weight: 800;
            font-size: 0.78rem;
            border-radius: 20px;
            text-decoration: none;
            transition: all 0.2s;
            box-shadow: 0 3px 10px rgba(255, 176, 32, 0.35);
        }
        .si-cta:hover {
            background: #FF8C00;
            transform: translateY(-1px);
            box-shadow: 0 5px 16px rgba(255, 140, 0, 0.5);
        }
        .si-close {
            background: rgba(255, 255, 255, 0.7);
            border: 1px solid rgba(184, 134, 11, 0.3);
            color: #B8860B;
            width: 30px; height: 30px;
            border-radius: 50%;
            cursor: pointer;
            font-size: 0.85rem;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
            flex-shrink: 0;
            position: relative;
            z-index: 1;
        }
        .si-close:hover {
            background: #FFB020;
            color: #1B1B1B;
            transform: rotate(90deg);
        }
        @media (max-width: 600px) {
            .shoutout-inline { padding: 0.9rem 1rem; gap: 0.7rem; }
            .si-icon { font-size: 1.8rem; }
            .si-message { font-size: 0.85rem; }
        }
    </style>
</head>
<body>

<div id="toastNotification" class="notif-toast">
    <button class="toast-close" onclick="closeToast()">✕</button>
    <div class="toast-title" id="toastTitle">🔔 New Update</div>
    <div class="toast-msg" id="toastMsg">You have a new notification</div>
</div>

<?php if ($showShoutout && $shoutoutData): ?>
<?php
    // Audience-specific copy
    if ($shoutoutIsForMe) {
        $popupTitle   = !empty($shoutoutData['personal_title'])
                        ? $shoutoutData['personal_title']
                        : "🏆 You are a Top Buyer!";
        $popupMessage = !empty($shoutoutData['personal_message'])
                        ? $shoutoutData['personal_message']
                        : $shoutoutData['message'];
        $popupIcon    = '🏆';
        $popupEyebrow = 'SmartFarm Celebration';
        $popupCtaText = 'Keep Shopping &amp; Win';
        $popupCtaIcon = 'fa-rocket';
    } else {
        $popupTitle   = !empty($shoutoutData['title'])
                        ? $shoutoutData['title']
                        : "🏆 " . $shoutoutData['user_name'] . " is our Top Buyer!";
        $popupMessage = $shoutoutData['message'];
        $popupIcon    = '🎉';
        $popupEyebrow = 'SmartFarm Community';
        $popupCtaText = 'Visit Marketplace';
        $popupCtaIcon = 'fa-store';
    }
?>
<!-- SLIDE-UP SHOUTOUT POPUP (bottom-right, non-blocking, audience-aware) -->
<div id="shoutoutPopup" class="shoutout-popup <?= $shoutoutIsForMe ? 'shoutout-for-me' : 'shoutout-for-other' ?>" role="status" aria-live="polite">
    <!-- Confetti -->
    <div class="shoutout-confetti c1"></div>
    <div class="shoutout-confetti c2"></div>
    <div class="shoutout-confetti c3"></div>
    <div class="shoutout-confetti c4"></div>
    <div class="shoutout-confetti c5"></div>
    <div class="shoutout-confetti c6"></div>
    <div class="shoutout-confetti c7"></div>
    <div class="shoutout-confetti c8"></div>
    <!-- Glow -->
    <div class="si-glow"></div>

    <button type="button" class="si-close" onclick="dismissShoutoutPopup()" aria-label="Dismiss">
        <i class="fas fa-times"></i>
    </button>

    <div class="shoutout-popup-inner">
        <div class="si-icon"><?= $popupIcon ?></div>
        <div class="si-body">
            <div class="si-eyebrow"><?= $popupEyebrow ?></div>
            <div class="si-title"><?= htmlspecialchars($popupTitle) ?></div>
            <div class="si-message"><?= nl2br(htmlspecialchars($popupMessage)) ?></div>
            <a href="dashboard.php?section=marketplace" class="si-cta">
                <i class="fas <?= $popupCtaIcon ?>"></i> <?= $popupCtaText ?>
            </a>
        </div>
    </div>

    <div class="si-progress"></div>
</div>
<script>
(function () {
    var popup = document.getElementById('shoutoutPopup');
    if (!popup) return;
    var key = 'sf_shoutout_dismissed_' + <?= json_encode((string)($shoutoutData['created_at'] ?? '')) ?> + '_' + <?= json_encode((string)($shoutoutData['user_id'] ?? '')) ?>;

    try {
        if (localStorage.getItem(key) === '1') {
            popup.remove();
            return;
        }
    } catch (e) {}

    setTimeout(function () {
        popup.classList.add('show');
    }, 1200);

    window._shoutoutAutoHide = setTimeout(function () {
        hideShoutoutPopup();
    }, 13200);
})();
</script>
<?php endif; ?>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <a href="dashboard.php<?=$role==='driver'?'?section=driver-home':'?section=dashboard'?>" class="sidebar-logo">
            <div class="logo-icon"><i class="fas fa-seedling"></i></div>
            <div class="logo-text">Smart<span>Farm</span></div>
        </a>
    </div>
    <div class="sidebar-user">
        <div class="user-name"><?=htmlspecialchars($userName)?> <?php if(!empty($profileChecks['verified']['value'])): ?>✅<?php endif; ?></div>
        <div class="user-role"><?=$roleDisplay?><?php if(($userRewards['tier'] ?? 'bronze') !== 'bronze'): ?> · <?=ucfirst($userRewards['tier'])?><?php endif; ?></div>
        <div class="user-location"><i class="fas fa-map-marker-alt"></i> <?=htmlspecialchars($userLocation)?></div>
    </div>
    <nav class="sidebar-nav">
        <?php if($isLoggedIn && $role === 'driver'): ?>
            <div class="nav-section">Driver</div>
            <a href="dashboard.php?section=driver-home" class="<?=$activeSection=='driver-home'?'active':''?>">
                <i class="fas fa-tachometer-alt"></i> Driver Home
                <?php if($driverActive): ?><span class="badge-side green">LIVE</span><?php endif; ?>
                <?php if(!empty($driverPending)): ?><span class="badge-side"><?=count($driverPending)?></span><?php endif; ?>
            </a>
            <a href="dashboard.php?section=driver-assignments" class="<?=$activeSection=='driver-assignments'?'active':''?>">
                <i class="fas fa-box"></i> All Assignments
                <?php if(!empty($driverPending)): ?><span class="badge-side"><?=count($driverPending)?></span><?php endif; ?>
            </a>
            <a href="dashboard.php?section=driver-earnings" class="<?=$activeSection=='driver-earnings'?'active':''?>"><i class="fas fa-wallet"></i> Earnings</a>
            <a href="dashboard.php?section=driver-messages" class="<?=$activeSection=='driver-messages'?'active':''?>"><i class="fas fa-comments"></i> Dispatch Chat</a>
            <a href="dashboard.php?section=driver-history" class="<?=$activeSection=='driver-history'?'active':''?>"><i class="fas fa-history"></i> History</a>
            <a href="profile.php"><i class="fas fa-user-circle"></i> My Profile</a>
        <?php else: ?>
            <div class="nav-section">Main</div>
            <a href="dashboard.php?section=dashboard" class="<?=$activeSection=='dashboard'?'active':''?>"><i class="fas fa-home"></i> Dashboard</a>
            <a href="dashboard.php?section=marketplace" class="<?=$activeSection=='marketplace'?'active':''?>"><i class="fas fa-store"></i> Marketplace</a>

            <?php if($isLoggedIn && $role !== 'specialist'): ?>
                <div class="nav-section" style="margin-top:10px">My Account</div>
                <a href="profile.php"><i class="fas fa-user-circle"></i> My Profile</a>
                <a href="dashboard.php?section=products" class="<?=$activeSection=='products'?'active':''?>"><i class="fas fa-box"></i> My Products <span class="badge-side green"><?=count($myProducts)?></span></a>
                <?php if(isSellerRole($role)): ?>
                    <a href="dashboard.php?section=sales" class="<?=$activeSection=='sales'?'active':''?>"><i class="fas fa-receipt"></i> My Sales <span class="badge-side"><?=count($mySales)?></span></a>
                <?php endif; ?>
                <?php if($role === 'buyer' || isSellerRole($role)): ?>
                    <a href="dashboard.php?section=orders" class="<?=$activeSection=='orders'?'active':''?>"><i class="fas fa-shopping-cart"></i> My Orders <span class="badge-side"><?=count($myOrders)?></span></a>
                <?php endif; ?>
                <a href="dashboard.php?section=messages" class="<?=$activeSection=='messages'?'active':''?>"><i class="fas fa-comment-dots"></i> Messages <?php if($unreadMessages > 0): ?><span class="badge-side"><?=$unreadMessages?></span><?php endif; ?></a>
            <?php endif; ?>

            <?php if($role === 'specialist'): ?>
                <div class="nav-section" style="margin-top:10px">Specialist</div>
                <a href="dashboard.php?section=articles" class="<?=$activeSection=='articles'?'active':''?>"><i class="fas fa-newspaper"></i> My Articles <span class="badge-side green"><?=count($myArticles)?></span></a>
                <a href="dashboard.php?section=write-article" class="<?=$activeSection=='write-article'?'active':''?>"><i class="fas fa-pen-fancy"></i> Write Article</a>
            <?php endif; ?>

            <?php if(!empty($advisoryArticles)): ?>
                <div class="nav-section" style="margin-top:10px">Advisory</div>
                <?php foreach($advisoryArticles as $art): ?>
                    <a href="#" onclick="viewDashboardArticle('<?=(int)$art['numeric_id']?>'); return false;" style="font-size:.75rem;padding:.4rem 1.5rem"><span><?=$art['emoji']?></span> <?=htmlspecialchars(substr($art['title'], 0, 28))?>...</a>
                <?php endforeach; ?>
                <a href="#" onclick="openAllArticles(); return false;" style="font-size:.75rem;padding:.4rem 1.5rem;color:#52B788"><i class="fas fa-arrow-right"></i> View All</a>
            <?php endif; ?>
        <?php endif; ?>

        <?php if($isLoggedIn): ?>
            <div class="nav-section" style="margin-top:10px">Deliveries</div>
            <a href="dashboard.php?section=delivery-notes" class="<?=$activeSection=='delivery-notes'?'active':''?>"><i class="fas fa-truck"></i> Delivery Notes <span class="badge-side" style="background:#0B8457"><?=count($myDeliveryNotes)?></span></a>
            <a href="dashboard.php?section=receipt-notes" class="<?=$activeSection=='receipt-notes'?'active':''?>"><i class="fas fa-clipboard-check"></i> Goods Received Notes <span class="badge-side" style="background:#0B8457"><?=count($myReceiptNotes)?></span></a>
            <a href="dashboard.php?section=order-chats" class="<?=$activeSection=='order-chats'?'active':''?>"><i class="fas fa-comments"></i> Order Chats <span class="badge-side" style="background:#2D6A4F"><?=count($orderChats)?></span></a>
        <?php endif; ?>

        <?php if($isLoggedIn): ?>
            <div class="nav-section" style="margin-top:10px">Support</div>
            <a href="#" onclick="showCustomerCareModal(); return false;"><i class="fas fa-headset" style="color:#52B788"></i> Contact Customer Care</a>
            <?php if($role === 'driver'): ?>
                <a href="#" onclick="showDriverDisputeModal(); return false;"><i class="fas fa-gavel" style="color:#E5484D"></i> Report issue</a>
            <?php else: ?>
                <a href="#" onclick="showDisputeModal()"><i class="fas fa-gavel"></i> Report Dispute</a>
            <?php endif; ?>
            <a href="#" onclick="showDataRemovalModal()"><i class="fas fa-trash-alt"></i> Request Data Removal</a>
            <a href="#" onclick="showAccountDeletionModal()"><i class="fas fa-user-slash"></i> Request Account Deletion</a>
        <?php endif; ?>
    </nav>
</aside>

<div class="main-wrapper">
<header class="topbar">
    <div class="topbar-left">
        <button class="menu-toggle" onclick="toggleSidebar()" aria-label="Toggle Menu"><i class="fas fa-bars"></i></button>
        <nav class="breadcrumbs" aria-label="Breadcrumb">
            <?php foreach($breadcrumbs as $i => $bc): ?>
                <?php if($i > 0): ?><span class="sep"><i class="fas fa-chevron-right"></i></span><?php endif; ?>
                <?php if(!empty($bc['url'])): ?><a href="<?=$bc['url']?>"><i class="fas <?=$bc['icon']?>"></i> <?=$bc['label']?></a>
                <?php else: ?><span class="current"><i class="fas <?=$bc['icon']?>"></i> <?=$bc['label']?></span><?php endif; ?>
            <?php endforeach; ?>
        </nav>
    </div>
    <div class="topbar-right">
        <span class="live-indicator"><span class="live-dot" id="liveDot"></span><span id="liveStatus">Live</span><span class="last-updated" id="lastUpdated">· <?=date('g:i A')?></span></span>
        <?php if($isLoggedIn && $role !== 'specialist' && $role !== 'driver'): ?>
            <button class="notif-btn" onclick="openCart(); return false;" aria-label="Cart" style="position:relative">
                <i class="fas fa-shopping-cart"></i>
                <span class="notif-badge" id="topCartBadge" style="<?=$cartCount > 0 ? '' : 'display:none'?>;background:#FF8C00"><?=$cartCount?></span>
            </button>
        <?php endif; ?>
        <?php if($isLoggedIn): ?>
            <div style="position:relative">
                <button class="notif-btn" onclick="toggleNotifications(event)" aria-label="Notifications">
                    <i class="fas fa-bell"></i>
                    <?php $totalUnread = $unreadCount + $unreadMessages; ?>
                    <span class="notif-badge" id="notifBadge" style="<?=$totalUnread > 0 ? '' : 'display:none'?>"><?=$totalUnread?></span>
                </button>
                <div class="notif-dropdown" id="notifDropdown">
                    <div class="notif-dropdown-header">
                        <h4><i class="fas fa-bell"></i> Notifications</h4>
                        <?php if($unreadCount > 0 || $unreadMessages > 0): ?><a href="#" class="mark-all-read" onclick="markAllRead(event)">Mark all read</a><?php endif; ?>
                    </div>
                    <div class="notif-dropdown-body" id="notifDropdownBody">
                        <?php if(empty($allNotifications) && $unreadMessages == 0): ?>
                            <div class="notif-dropdown-empty"><i class="fas fa-bell-slash"></i> No notifications</div>
                        <?php else: ?>
                            <?php if($unreadMessages > 0): ?><div style="padding:.5rem 1rem;background:#FFF8E1;border-bottom:1px solid #E8ECEA;font-size:.75rem;color:#F57F17"><i class="fas fa-comment-dots"></i> <?=$unreadMessages?> unread message<?=$unreadMessages > 1 ? 's' : ''?></div><?php endif; ?>
                            <?php foreach($allNotifications as $n): ?>
                                <div class="notif-dropdown-item <?=$n['is_read'] ? '' : 'unread'?>" data-id="<?=$n['id']?>" onclick="markNotificationRead(<?=$n['id']?>)">
                                    <div class="notif-title"><?=htmlspecialchars($n['title'])?></div>
                                    <div class="notif-message"><?=nl2br(htmlspecialchars($n['message']))?></div>
                                    <span class="notif-time"><?=date('M d, Y g:i A', strtotime($n['created_at']))?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <span class="user-info"><i class="fas fa-user-circle"></i> <strong><?=htmlspecialchars($userName)?></strong></span>
            <a href="dashboard.php?logout=1" class="btn-logout-top"><i class="fas fa-sign-out-alt"></i> Logout</a>
        <?php endif; ?>
    </div>
</header>

<main class="content-area">

    <?php if($role !== 'driver'): ?>
        <h1 style="font-size:1.8rem;font-weight:800;color:#1B4332">Welcome, <?=htmlspecialchars($userName)?> 👋</h1>
        <p style="color:#6B9080;font-size:.85rem;margin-bottom:1.2rem"><?=date('l, F j, Y')?> · <?=$roleDisplay?></p>
    <?php endif; ?>

    <?php if($success):?>
        <div class="msg msg-success" id="successMessage"><?=$success?></div>
        <?php if($showPaymentInstructions && $paymentInstructionsHtml): ?><?=$paymentInstructionsHtml?><?php endif; ?>
    <?php endif;?>
    <?php if($error):?><div class="msg msg-error"><?=$error?></div><?php endif;?>

    <?php if($isLoggedIn && !empty($pendingPayments) && $activeSection === 'dashboard'): ?>
        <div class="pending-banner">
            <div class="pb-icon">💳</div>
            <div class="pb-text"><strong>You have <?=count($pendingPayments)?> unpaid order<?=count($pendingPayments)>1?'s':''?>!</strong><small>Complete payment to activate escrow and let the seller dispatch.</small></div>
            <a href="dashboard.php?section=orders" class="btn btn-warning"><i class="fas fa-arrow-right"></i> View Orders</a>
        </div>
    <?php endif; ?>

    <!-- ========== KYC VERIFICATION BANNER ========== -->
    <?php if ($isLoggedIn && ($currentUser['verification_status'] ?? 'unverified') !== 'verified'): ?>
        <div class="card" style="border-left:5px solid #FFB020; background:#FFFDF5; margin-bottom:1.2rem;">
            <div class="card-body" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
                <div style="display:flex; align-items:center; gap:1rem;">
                    <div style="font-size:2rem;">🪪</div>
                    <div>
                        <h3 style="font-size:1rem; font-weight:800; color:#856404; margin-bottom:.2rem;">Identity Verification Required</h3>
                        <p style="font-size:.82rem; color:#6B9080; margin:0;">Verify your identity to unlock higher transaction limits and build trust with buyers/sellers.</p>
                    </div>
                </div>
                <a href="kyc.php" class="btn btn-warning"><i class="fas fa-id-card"></i> Verify Now</a>
            </div>
        </div>
    <?php endif; ?>

    <!-- ========== DELIVERY NOTES SECTION ========== -->
    <div id="section-delivery-notes" class="section-page <?=$activeSection=='delivery-notes'?'active':''?>">
        <div class="card">
            <div class="card-header"><div class="card-title"><i class="fas fa-truck"></i> Delivery Notes (<?=count($myDeliveryNotes)?>)</div></div>
            <div class="card-body">
                <?php if(empty($myDeliveryNotes)): ?>
                    <div class="empty-state"><i class="fas fa-truck empty-icon"></i><h3>No delivery notes yet</h3><p>Delivery notes are generated when the driver and seller confirm the handover at the pickup station.</p></div>
                <?php else: foreach($myDeliveryNotes as $dn): ?>
                    <div class="note-mini">
                        <div class="note-icon"><i class="fas fa-truck"></i></div>
                        <div class="note-body">
                            <div class="note-title"><?=htmlspecialchars($dn['note_number'])?> · Order #<?=htmlspecialchars($dn['order_num'] ?? '—')?></div>
                            <div class="note-meta"><?=htmlspecialchars($dn['product_name'] ?? '')?> · <?=number_format((float)($dn['quantity'] ?? 0),2)?> <?=htmlspecialchars($dn['unit'] ?? '')?> · Seller: <?=htmlspecialchars($dn['seller_name'] ?? '—')?> · Driver: <?=htmlspecialchars($dn['driver_name'] ?? '—')?> · <?=date('M d, Y g:i A', strtotime($dn['generated_at'] ?? 'now'))?></div>
                        </div>
                        <a href="note.php?type=delivery&id=<?=(int)$dn['id']?>&hash=<?=urlencode($dn['verification_hash'] ?? '')?>" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-eye"></i> View / Print</a>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </div>
    </div>

    <!-- ========== RECEIPT NOTES SECTION ========== -->
    <div id="section-receipt-notes" class="section-page <?=$activeSection=='receipt-notes'?'active':''?>">
        <div class="card">
            <div class="card-header"><div class="card-title"><i class="fas fa-clipboard-check"></i> Goods Received Notes (<?=count($myReceiptNotes)?>)</div></div>
            <div class="card-body">
                <?php if(empty($myReceiptNotes)): ?>
                    <div class="empty-state"><i class="fas fa-clipboard-check empty-icon"></i><h3>No goods received notes yet</h3><p>GRNs are generated when the driver and buyer confirm the handover at the delivery location.</p></div>
                <?php else: foreach($myReceiptNotes as $gn): ?>
                    <div class="note-mini">
                        <div class="note-icon" style="background:#FFF8E1;color:#856404"><i class="fas fa-clipboard-check"></i></div>
                        <div class="note-body">
                            <div class="note-title"><?=htmlspecialchars($gn['note_number'])?> · Order #<?=htmlspecialchars($gn['order_num'] ?? '—')?></div>
                            <div class="note-meta"><?=htmlspecialchars($gn['product_name'] ?? '')?> · <?=number_format((float)($gn['quantity'] ?? 0),2)?> <?=htmlspecialchars($gn['unit'] ?? '')?> · Buyer: <?=htmlspecialchars($gn['buyer_name'] ?? '—')?> · Driver: <?=htmlspecialchars($gn['driver_name'] ?? '—')?> · <?=date('M d, Y g:i A', strtotime($gn['generated_at'] ?? 'now'))?></div>
                        </div>
                        <a href="note.php?type=receipt&id=<?=(int)$gn['id']?>&hash=<?=urlencode($gn['verification_hash'] ?? '')?>" target="_blank" class="btn btn-warning btn-sm"><i class="fas fa-eye"></i> View / Print</a>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </div>
    </div>

    <!-- ========== ORDER CHATS LIST ========== -->
    <div id="section-order-chats" class="section-page <?=$activeSection=='order-chats' && !$viewingOrderChat ?'active':''?>">
        <div class="card">
            <div class="card-header"><div class="card-title"><i class="fas fa-comments"></i> Order Chats (<?=count($orderChats)?>)</div></div>
            <div class="card-body">
                <?php if(empty($orderChats)): ?>
                    <div class="empty-state"><i class="fas fa-comments empty-icon"></i><h3>No order chats yet</h3><p>Chats open automatically when an order is placed with a driver assigned.</p></div>
                <?php else: foreach($orderChats as $oc): ?>
                    <a href="dashboard.php?section=order-chats&order_chat=<?=(int)$oc['order_pk']?>" style="text-decoration:none;color:inherit;display:block">
                        <div class="note-mini">
                            <div class="note-icon" style="background:#F0F7F4;color:#2D6A4F"><i class="fas fa-comments"></i></div>
                            <div class="note-body">
                                <div class="note-title">Order #<?=htmlspecialchars($oc['order_num'])?> · <?=htmlspecialchars($oc['product_name'])?></div>
                                <div class="note-meta"><?=htmlspecialchars($oc['last_message'] ?? 'No messages yet')?> · <?=$oc['last_message_time'] ? date('M d g:i A', strtotime($oc['last_message_time'])) : '—'?></div>
                            </div>
                            <?php if((int)$oc['unread_count'] > 0): ?><span class="badge-side" style="background:#EF476F;color:#fff;padding:.2rem .6rem;border-radius:12px;font-weight:700"><?=(int)$oc['unread_count']?></span><?php endif; ?>
                        </div>
                    </a>
                <?php endforeach; endif; ?>
            </div>
        </div>
    </div>

    <!-- ========== ORDER CHAT ROOM ========== -->
    <?php if($viewingOrderChat): ?>
    <div class="section-page active">
        <div class="card">
            <div class="card-header">
                <div class="card-title"><i class="fas fa-comments"></i> Order #<?=htmlspecialchars($viewingOrderChat['order_id'])?> — <?=htmlspecialchars($viewingOrderChat['product_name'])?></div>
                <a href="dashboard.php?section=order-chats" class="btn btn-outline btn-sm"><i class="fas fa-arrow-left"></i> Back</a>
            </div>
            <div class="card-body" style="background:#FAFCFB;min-height:400px;max-height:560px;overflow-y:auto" id="orderChatBox">
                <?php if(empty($orderChatMessages)): ?>
                    <div style="text-align:center;padding:3rem;color:#6B9080"><i class="fas fa-comments" style="font-size:2.5rem;opacity:.25;display:block;margin-bottom:.6rem"></i>No messages yet. Start the conversation with buyer, seller and driver.</div>
                <?php else: foreach($orderChatMessages as $m): $isMine = (int)$m['sender_user_id'] === (int)$userId; ?>
                    <div class="oc-message <?=$m['sender_role']?> <?=$isMine?'mine':''?>">
                        <div class="oc-avatar"><?=strtoupper(substr($m['sender_name'] ?? 'U', 0, 1))?></div>
                        <div class="oc-bubble"><strong><?=htmlspecialchars($m['sender_name'] ?? 'User')?> · <?=ucfirst($m['sender_role'])?></strong><?=nl2br(htmlspecialchars($m['message']))?><span class="oc-time"><?=date('M d, g:i A', strtotime($m['created_at']))?></span></div>
                    </div>
                <?php endforeach; endif; ?>
            </div>
            <form onsubmit="return sendOrderChatMessage(event, <?=(int)$viewingOrderChat['id']?>)" style="padding:.7rem;border-top:1px solid #E8ECEA;background:#fff;display:flex;gap:.5rem">
                <textarea id="orderChatInput" placeholder="Message the group…" style="flex:1;padding:.6rem .9rem;border:1.5px solid #E8ECEA;border-radius:12px;font-size:.85rem;resize:none;min-height:44px;font-family:'Inter',sans-serif" required></textarea>
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i></button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if(!$renderNonDriver): ?>
    <!-- ============= CLEAN DRIVER DASHBOARD ============= -->
    <div id="section-driver-home" class="section-page <?=$activeSection=='driver-home'?'active':''?>">
    <div class="dv-wrap">

        <!-- Header -->
        <div class="dv-header-clean">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;">
                <div>
                    <h1 style="font-size:1.6rem;font-weight:700;color:#0F172A;margin:0;letter-spacing:-.5px;">Dashboard</h1>
                    <p style="font-size:.9rem;color:#64748B;margin-top:.2rem;">Welcome back, <?=htmlspecialchars($userName)?></p>
                </div>
                <form method="POST" style="margin:0;">
                    <input type="hidden" name="action" value="toggle_driver_availability">
                    <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
                    <button type="submit" class="dv-status-btn <?=$driverData['is_available'] ? 'online' : 'offline'?>">
                        <span class="dot"></span> <?=$driverData['is_available'] ? 'Available for jobs' : 'Offline'?>
                    </button>
                </form>
            </div>

            <div class="dv-metrics-row">
                <div class="dv-metric-clean">
                    <div class="label">Runs Today</div>
                    <div class="value"><?=(int)($driverStats['today']['count'] ?? 0)?></div>
                </div>
                <div class="dv-metric-clean">
                    <div class="label">Distance</div>
                    <div class="value"><?=number_format((float)($driverStats['today']['km'] ?? 0),1)?> <span class="unit">km</span></div>
                </div>
                <div class="dv-metric-clean">
                    <div class="label">Earnings</div>
                    <div class="value">KES <?=number_format((float)($driverStats['today']['earnings'] ?? 0),0)?></div>
                </div>
                <div class="dv-metric-clean">
                    <div class="label">Vehicle</div>
                    <div class="value" style="font-size:.9rem;text-transform:capitalize;"><?=htmlspecialchars($driverData['vehicle_type'] ?? 'van')?> <?=htmlspecialchars($driverData['vehicle_plate'] ?? '')?></div>
                </div>
            </div>
        </div>

        <!-- Active Delivery -->
        <?php if($driverActive):
            $mainKm     = (float)($driverActive['pickup_to_dropoff_km'] ?? 0);
            $fuelLitres = (float)($driverActive['fuel_litres_est'] ?? 0);
            $fuelCost   = (float)($driverActive['fuel_cost_est'] ?? 0);
            $driverWage = (float)($driverActive['driver_wage_est'] ?? 0);
            $fromLabel  = trim($driverActive['pickup_address'] ?? '') ?: ($driverActive['seller_location'] ?? 'Seller Location');
            $toLabel    = trim($driverActive['dropoff_address'] ?? '') ?: ($driverActive['buyer_location'] ?? 'Buyer Location');

            $statuses = ['accepted'=>'Accepted','en_route_pickup'=>'En Route','at_pickup'=>'At Pickup','picked_up'=>'Picked Up','en_route_delivery'=>'Delivering','delivered'=>'Delivered'];
            $statusOrder = array_keys($statuses);
            $currentIdx = array_search($driverActive['status'], $statusOrder);
            if($currentIdx === false) $currentIdx = 0;
        ?>
            <div class="dv-card-clean mt-6">
                <div class="dv-card-header">
                    <div>
                        <span class="dv-badge status-active">Active Job</span>
                        <h2 style="font-size:1.1rem;font-weight:600;color:#0F172A;margin-top:.5rem;">Order #<?=htmlspecialchars($driverActive['order_num'])?></h2>
                    </div>
                    <div style="text-align:right;">
                        <div style="font-size:.75rem;color:#64748B;text-transform:uppercase;font-weight:600;letter-spacing:.5px;">Estimated Wage</div>
                        <div style="font-size:1.4rem;font-weight:700;color:#10B981;">KES <?=number_format($driverWage,0)?></div>
                    </div>
                </div>

                <div class="dv-grid">
                    <div class="dv-grid-col" style="grid-column: span 2;">
                        <div class="dv-label">Route</div>
                        <div class="dv-route-clean">
                            <div class="point">
                                <div class="marker pickup"></div>
                                <div>
                                    <div class="place"><?=htmlspecialchars($driverActive['seller_name'])?></div>
                                    <div class="address"><?=htmlspecialchars($fromLabel)?></div>
                                </div>
                            </div>
                            <div class="line"></div>
                            <div class="point">
                                <div class="marker drop"></div>
                                <div>
                                    <div class="place"><?=htmlspecialchars($driverActive['buyer_name_full'])?></div>
                                    <div class="address"><?=htmlspecialchars($toLabel)?></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="dv-grid-col">
                        <div class="dv-label">Cargo</div>
                        <div class="dv-value-main"><?=htmlspecialchars($driverActive['product_name'])?></div>
                        <div class="dv-value-sub"><?=htmlspecialchars($driverActive['quantity'])?> <?=htmlspecialchars($driverActive['unit'] ?? '')?></div>
                    </div>

                    <div class="dv-grid-col">
                        <div class="dv-label">Distance</div>
                        <div class="dv-value-main"><?=number_format($mainKm,1)?> km</div>
                    </div>

                    <div class="dv-grid-col">
                        <div class="dv-label">Est. Fuel Cost</div>
                        <div class="dv-value-main">KES <?=number_format($fuelCost,0)?></div>
                        <div class="dv-value-sub"><?=number_format($fuelLitres,2)?> Litres</div>
                    </div>

                    <div class="dv-grid-col">
                        <div class="dv-label">Contact</div>
                        <div style="display:flex;gap:.5rem;margin-top:.25rem;">
                            <?php if(!empty($driverActive['seller_phone'])): ?>
                                <a href="tel:<?=$driverActive['seller_phone']?>" class="dv-btn-outline sm">Call Seller</a>
                            <?php endif; ?>
                            <?php if(!empty($driverActive['buyer_phone'])): ?>
                                <a href="tel:<?=$driverActive['buyer_phone']?>" class="dv-btn-outline sm">Call Buyer</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="dv-progress">
                    <?php $i = 0; foreach($statuses as $key => $lbl):
                        $cls = ''; if($i < $currentIdx) $cls = 'done'; elseif($i === $currentIdx) $cls = 'current'; $i++; ?>
                        <div class="step <?=$cls?>"><?=$lbl?></div>
                    <?php endforeach; ?>
                </div>

                <div class="dv-actions-clean">
                    <?php if($driverActive['status'] === 'accepted'): ?>
                        <button class="dv-btn-primary" onclick="driverSetStatus('en_route_pickup')">Start Trip to Pickup</button>
                    <?php elseif($driverActive['status'] === 'en_route_pickup'): ?>
                        <button class="dv-btn-primary" onclick="driverSetStatus('at_pickup')">Arrived at Pickup</button>
                    <?php elseif($driverActive['status'] === 'at_pickup'): ?>
                        <button class="dv-btn-warn" onclick="showPickupCodeModal()">Verify Seller Pickup Code</button>
                    <?php elseif($driverActive['status'] === 'picked_up'): ?>
                        <button class="dv-btn-primary" onclick="driverSetStatus('en_route_delivery')">Start Delivery to Buyer</button>
                    <?php elseif($driverActive['status'] === 'en_route_delivery'): ?>
                        <button class="dv-btn-success" onclick="showBuyerCodeModal()">Verify Buyer Code & Complete</button>
                    <?php endif; ?>
                    <button class="dv-btn-outline" onclick="showDriverExpense()">Log Expense</button>
                </div>

                <div style="padding:0 1.5rem 1.5rem 1.5rem;">
                    <div id="driverMap" style="height:300px;border-radius:12px;border:1px solid #E2E8F0;background:#F8FAFC;"></div>
                </div>
            </div>
        <?php else: ?>
            <div class="dv-card-clean mt-6" style="text-align:center;padding:3rem 2rem;">
                <div style="width:64px;height:64px;background:#F1F5F9;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 1rem;">
                    <i class="fas fa-check" style="font-size:1.5rem;color:#94A3B8;"></i>
                </div>
                <h3 style="font-size:1.1rem;font-weight:600;color:#0F172A;">No active deliveries</h3>
                <p style="font-size:.9rem;color:#64748B;margin-top:.25rem;">You're all caught up. New jobs will appear here.</p>
            </div>
        <?php endif; ?>

        <?php if(!empty($driverPending)): ?>
            <h3 style="font-size:1rem;font-weight:600;color:#0F172A;margin:2rem 0 1rem;">Available Jobs</h3>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:1rem;">
                <?php foreach($driverPending as $p):
                    $pFromLabel = trim($p['pickup_address'] ?? '') ?: ($p['seller_location'] ?? 'Seller Location');
                    $pToLabel   = trim($p['dropoff_address'] ?? '') ?: ($p['buyer_location'] ?? 'Buyer Location');
                    $pKm = 0;
                    if (!empty($p['pickup_lat']) && !empty($p['pickup_lng']) && !empty($p['dropoff_lat']) && !empty($p['dropoff_lng'])) {
                        $pKm = getRealDrivingDistance($p['pickup_lat'], $p['pickup_lng'], $p['dropoff_lat'], $p['dropoff_lng']);
                    }
                    $pCost = calculateDeliveryCost($driverData, $pKm);
                ?>
                    <div class="dv-job-clean">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:1rem;">
                            <div>
                                <div style="font-size:.9rem;font-weight:600;color:#0F172A;"><?=htmlspecialchars($p['product_name'])?></div>
                                <div style="font-size:.75rem;color:#64748B;">Order #<?=htmlspecialchars($p['order_num'])?></div>
                            </div>
                            <div style="background:#ECFDF5;color:#10B981;padding:.25rem .6rem;border-radius:6px;font-size:.8rem;font-weight:600;">
                                KES <?=number_format($pCost['driver_earning'],0)?>
                            </div>
                        </div>
                        <div style="font-size:.8rem;color:#64748B;display:flex;flex-direction:column;gap:.4rem;margin-bottom:1rem;">
                            <div><i class="fas fa-circle" style="font-size:.4rem;color:#10B981;margin-right:.4rem;vertical-align:middle;"></i> <?=htmlspecialchars($pFromLabel)?></div>
                            <div><i class="fas fa-circle" style="font-size:.4rem;color:#EF4444;margin-right:.4rem;vertical-align:middle;"></i> <?=htmlspecialchars($pToLabel)?></div>
                            <div style="margin-top:.25rem;"><i class="fas fa-route" style="margin-right:.4rem;"></i> <?=number_format($pKm,1)?> km</div>
                        </div>
                        <form method="POST">
                            <input type="hidden" name="action" value="accept_delivery">
                            <input type="hidden" name="assignment_id" value="<?=(int)$p['id']?>">
                            <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
                            <button type="submit" class="dv-btn-primary" style="width:100%;padding:.6rem;">Accept Job</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    </div>
    </div>

    <?php else: ?>

    <!-- ============= STANDARD USER SECTIONS ============= -->
    <div id="section-dashboard" class="section-page <?=$activeSection=='dashboard'?'active':''?>">

    <?php if($isLoggedIn && $role !== 'specialist' && ($userRewards['review_count'] ?? 0) > 0): ?>
    <div class="rewards-banner">
        <div class="rb-icon">🎁</div>
        <div class="rb-text"><strong><?=ucfirst($userRewards['tier'])?> reviewer status</strong><small><?=(int)$userRewards['review_count']?> reviews · <?=number_format((float)$userRewards['avg_rating'],1)?>★ average · <?php if(($userRewards['discount_pct'] ?? 0) > 0): ?>You save <?=number_format((float)$userRewards['discount_pct'],1)?>% on service fees!<?php else: ?>Review more to unlock discounts.<?php endif; ?></small></div>
        <div class="rb-tier"><?=ucfirst($userRewards['tier'])?></div>
    </div>
    <?php endif; ?>

    <?php if($isLoggedIn && $role !== 'specialist'): ?>
    <?php if($profileCompletion < 100): ?>
    <div class="profile-meter">
        <div class="pm-label"><i class="fas fa-user-circle" style="color:#2D6A4F"></i> Profile</div>
        <div class="pm-track"><div class="pm-fill" style="width:<?=$profileCompletion?>%"></div></div>
        <div class="pm-pct"><?=$profileCompletion?>%</div>
        <div class="pm-tip">Complete your profile to build trust with buyers.<?php if(!empty($profileMissing)): ?> Next: <?=htmlspecialchars(implode(', ', array_map(function($m){ return $m['label']; }, array_slice($profileMissing, 0, 3))))?>.<?php endif; ?> <a href="profile.php">Complete now →</a></div>
    </div>
    <?php else: ?>
    <div class="profile-meter">
        <div class="pm-label"><i class="fas fa-check-circle" style="color:#2D6A4F"></i> Profile</div>
        <div class="pm-track"><div class="pm-fill" style="width:100%"></div></div>
        <div class="pm-pct">100%</div>
        <div class="pm-tip">✅ Your profile is complete! Buyers trust complete profiles 3× more. <a href="profile.php">Edit profile →</a></div>
    </div>
    <?php endif; ?>

    <div class="quick-head"><i class="fas fa-bolt"></i> Quick Actions</div>
    <div class="quick-actions">
        <a href="dashboard.php?section=products#add-product" class="qa-btn"><div class="qa-icon"><i class="fas fa-plus"></i></div><div class="qa-label">List Product</div></a>
        <a href="dashboard.php?section=marketplace" class="qa-btn"><div class="qa-icon"><i class="fas fa-store"></i></div><div class="qa-label">Marketplace</div></a>
        <a href="#" onclick="openCart(); return false;" class="qa-btn" style="border-color:#FFB020;background:#FFFDF5"><div class="qa-icon" style="background:linear-gradient(135deg,#FFB020,#FF8C00)"><i class="fas fa-shopping-cart"></i></div><div class="qa-label">My Cart</div><?php if($cartCount > 0): ?><span class="qa-count" style="background:#FFB020;color:#1B1B1B"><?=$cartCount?></span><?php endif; ?></a>
        <a href="dashboard.php?section=messages" class="qa-btn"><div class="qa-icon"><i class="fas fa-comments"></i></div><div class="qa-label">Messages</div><?php if($unreadMessages > 0): ?><span class="qa-count"><?=$unreadMessages?></span><?php endif; ?></a>
        <?php if(isSellerRole($role)): ?><a href="dashboard.php?section=sales" class="qa-btn"><div class="qa-icon"><i class="fas fa-receipt"></i></div><div class="qa-label">My Sales</div><?php if(count($mySales) > 0): ?><span class="qa-count"><?=count($mySales)?></span><?php endif; ?></a><?php endif; ?>
        <a href="dashboard.php?section=orders" class="qa-btn"><div class="qa-icon"><i class="fas fa-shopping-cart"></i></div><div class="qa-label">My Orders</div><?php if(count($myOrders) > 0): ?><span class="qa-count"><?=count($myOrders)?></span><?php endif; ?></a>
        <a href="#" class="qa-btn coming-soon" onclick="showComingSoon('Analytics dashboard'); return false;"><div class="qa-icon"><i class="fas fa-chart-pie"></i></div><div class="qa-label">Analytics</div></a>
    </div>
    <?php endif; ?>

    <?php if($isLoggedIn && $role !== 'specialist'): ?>
    <?=renderEscrowBar($escrowOrder)?>
    <?php endif; ?>

    <?php if($isLoggedIn && $role !== 'specialist'):
        $prodTrend = trendDelta($stats['products_this_week'] ?? 0, $stats['products_last_week'] ?? 0);
        $revTrend  = trendDelta($stats['revenue_this_week'] ?? 0, $stats['revenue_last_week'] ?? 0);
        $trustOffset = 170 - (170 * $trustScore / 100); ?>

    <?php if(isSellerRole($role)): ?>
    <div class="stats-grid" style="margin-bottom:.8rem">
        <div class="stat-card" style="border-left:4px solid #52B788;background:linear-gradient(135deg,#fff,#F0F7F4)">
            <div class="stat-label" style="color:#0B8457;text-transform:uppercase;letter-spacing:.5px;font-weight:800;font-size:.65rem">💸 Released to you</div>
            <div class="stat-number" style="color:#0B8457">KES <?=number_format((float)($stats['ts'] ?? 0), 0)?></div>
            <div class="stat-label" style="font-size:.68rem">Total paid out on your sales</div>
        </div>
        <div class="stat-card" style="border-left:4px solid #FFB020;background:linear-gradient(135deg,#fff,#FFF8E1)">
            <div class="stat-label" style="color:#856404;text-transform:uppercase;letter-spacing:.5px;font-weight:800;font-size:.65rem">🔒 In escrow (yours)</div>
            <div class="stat-number" style="color:#856404">KES <?=number_format((float)($stats['pending'] ?? 0), 0)?></div>
            <div class="stat-label" style="font-size:.68rem">Held safely until buyer confirms</div>
        </div>
    </div>
    <?php endif; ?>

    <div class="stats-grid">
        <div class="stat-card"><div class="stat-number" data-count="<?=$stats['tp'] ?? 0?>">0</div><div class="stat-label">My Products</div><?php if($prodTrend['dir'] !== 'flat'): ?><div class="trend <?=$prodTrend['dir']?>"><i class="fas fa-arrow-<?=$prodTrend['dir'] === 'up' ? 'up' : 'down'?>"></i> <?=$prodTrend['pct']?>% this week</div><?php else: ?><div class="trend flat">No change this week</div><?php endif; ?></div>
        <div class="stat-card"><div class="stat-number">KES <?=number_format($stats['ts'] ?? 0, 0)?></div><div class="stat-label">💰 Released</div><?php if($revTrend['dir'] !== 'flat'): ?><div class="trend <?=$revTrend['dir']?>"><i class="fas fa-arrow-<?=$revTrend['dir'] === 'up' ? 'up' : 'down'?>"></i> <?=$revTrend['pct']?>% vs last week</div><?php else: ?><div class="trend flat">No sales change this week</div><?php endif; ?></div>
        <div class="stat-card"><div class="stat-number">KES <?=number_format($stats['pending'] ?? 0, 0)?></div><div class="stat-label">🔒 In Escrow</div></div>
        <div class="stat-card"><div class="trust-ring-wrap"><div class="trust-ring"><svg width="64" height="64" viewBox="0 0 64 64"><circle class="bg" cx="32" cy="32" r="27"></circle><circle class="fg" cx="32" cy="32" r="27" style="stroke-dashoffset:<?=$trustOffset?>"></circle></svg><div class="val"><?=$trustScore?></div></div></div><div class="stat-label">Trust Score</div></div>
    </div>
    <?php elseif($role === 'specialist'): ?>
    <div class="stats-grid">
        <div class="stat-card"><div class="stat-number" data-count="<?=$stats['ta'] ?? 0?>">0</div><div class="stat-label">My Articles</div></div>
        <div class="stat-card"><div class="stat-number" data-count="<?=$stats['tv'] ?? 0?>">0</div><div class="stat-label">Total Views</div></div>
    </div>
    <?php endif; ?>

    <?php if($isLoggedIn && !empty($achievements)): ?>
    <div class="card" style="margin-bottom:1.2rem"><div class="card-header"><div class="card-title"><i class="fas fa-trophy" style="color:#FFD166"></i> Your Achievements</div><span class="badge badge-info"><?=count($achievements)?> unlocked</span></div><div class="card-body"><div class="achievements-row"><?php foreach($achievements as $a): ?><div class="achievement-badge"><span class="badge-icon"><?=$a['icon']?></span><span class="badge-label"><?=htmlspecialchars($a['label'])?></span></div><?php endforeach; ?></div></div></div>
    <?php endif; ?>

    <?php if($isLoggedIn && !empty($recommendations) && $role !== 'specialist'): ?>
    <div class="card" style="margin-bottom:1.2rem;border-left:5px solid #FFD166"><div class="card-header" style="background:#FFFDF5"><div class="card-title"><i class="fas fa-lightbulb" style="color:#FFD166"></i> Smart Recommendations</div></div><div class="card-body"><div class="recommendations-list"><?php foreach($recommendations as $r): ?><div class="recommendation-item"><span class="rec-icon"><?=$r['icon']?></span><span><?=htmlspecialchars($r['text'])?></span></div><?php endforeach; ?></div></div></div>
    <?php endif; ?>

    <?php if($isLoggedIn && $role !== 'specialist'): ?>
    <div class="two-col">
        <div class="card" style="margin-bottom:0"><div class="card-header"><div class="card-title"><i class="fas fa-chart-line" style="color:#2D6A4F"></i> Sales · Last 7 Days</div><span class="badge badge-info">KES <?=number_format(array_sum($salesChartData['values']),0)?> total</span></div><div class="card-body"><div class="chart-wrap"><canvas id="salesChart"></canvas></div></div></div>
        <div class="weather-card" id="weatherCard" data-county="<?=htmlspecialchars($userLocation)?>"><div class="weather-loc"><i class="fas fa-map-marker-alt"></i> <span id="weatherLoc"><?=htmlspecialchars($userLocation)?></span></div><div class="weather-temp" id="weatherTemp"><?=htmlspecialchars($weatherData['temp'] ?? '--')?>°C</div><div class="weather-desc" id="weatherDesc"><i class="fas fa-cloud-sun"></i> <?=htmlspecialchars($weatherData['desc'] ?? 'Loading...')?></div><div class="weather-meta"><span><i class="fas fa-tint"></i> <span id="weatherHumidity"><?=htmlspecialchars($weatherData['humidity'] ?? '--')?></span>%</span><span><i class="fas fa-wind"></i> <span id="weatherWind"><?=htmlspecialchars($weatherData['windspeedKmph'] ?? $weatherData['wind'] ?? '--')?></span> km/h</span></div></div>
    </div>
    <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-stream" style="color:#2D6A4F"></i> Recent Activity</div><span class="badge badge-info"><?=count($recentActivity)?> events</span></div>
        <div class="card-body">
            <?php if(empty($recentActivity)): ?>
                <div class="empty-state pos"><i class="fas fa-inbox empty-icon"></i><h3>No activity yet</h3><p>Start by listing a product or browsing the marketplace.</p><a href="dashboard.php?section=products#add-product" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> List your first product</a></div>
            <?php else: ?>
                <div class="activity-feed"><?php foreach($recentActivity as $act): ?><div class="activity-item"><div class="activity-icon"><?=$act['icon']?></div><div class="activity-body"><div class="activity-text"><?=$act['text']?></div><div class="activity-meta"><?=$act['meta']?></div></div><div class="activity-time"><?=timeAgo($act['time'])?></div></div><?php endforeach; ?></div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if(!empty($advisoryArticles)): ?>
    <div class="card" style="border-left:5px solid #FFD700"><div class="card-header" style="background:#FFF8E1"><div class="card-title"><i class="fas fa-lightbulb" style="color:#FFD700"></i> Advisory Articles <span class="badge badge-warning"><?=count($advisoryArticles)?> articles</span></div><div style="display:flex;gap:.5rem"><button type="button" class="btn btn-outline btn-sm" onclick="openAllArticles()"><i class="fas fa-book-open"></i> View All</button><?php if($role === 'specialist'): ?><a href="dashboard.php?section=write-article" class="btn btn-primary btn-sm"><i class="fas fa-pen"></i> Write</a><?php endif; ?></div></div>
        <div class="card-body"><div class="product-grid" style="grid-template-columns:repeat(auto-fill,minmax(280px,1fr))"><?php foreach($advisoryArticles as $da): ?><div class="product-card" onclick="viewDashboardArticle(<?=(int)$da['numeric_id']?>)" style="cursor:pointer;border-left:4px solid #52B788"><div style="display:flex;align-items:start;gap:.5rem;margin-bottom:.5rem"><span style="font-size:2rem"><?=$da['emoji']?></span><div style="flex:1"><strong style="font-size:.85rem;display:block;margin-bottom:.2rem"><?=htmlspecialchars($da['title'])?></strong><span class="badge badge-info" style="font-size:.6rem"><?=ucfirst($da['category'])?></span></div></div><p style="font-size:.75rem;color:#6B9080;margin-bottom:.5rem"><?=htmlspecialchars(substr($da['excerpt'] ?? '', 0, 100))?>...</p><div style="display:flex;justify-content:space-between;align-items:center;font-size:.7rem;color:#6B9080;margin-top:auto"><span><i class="fas fa-calendar"></i> <?=$da['date']?></span><span><i class="fas fa-eye"></i> <?=number_format($da['views_count'])?></span></div></div><?php endforeach; ?></div></div>
    </div>
    <?php endif; ?>

    <?php if($isLoggedIn && !empty($testimonials)): ?>
    <div class="testimonials-wrap">
        <div style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:1.5px;color:#95D5B2;margin-bottom:.8rem;display:flex;align-items:center;gap:.5rem"><i class="fas fa-quote-left"></i> What people are saying</div>
        <div class="testimonials-track" id="testimonialsTrack">
            <?php foreach($testimonials as $t): $initials = strtoupper(substr($t['author_name'] ?? 'F', 0, 1) . (strpos($t['author_name'] ?? '', ' ') ? substr($t['author_name'], strpos($t['author_name'], ' ') + 1, 1) : '')); $stars = str_repeat('⭐', (int)($t['rating'] ?? 5)); ?>
                <div class="testimonial-card"><div class="quote"><?=htmlspecialchars($t['quote'] ?? '')?></div><div class="author"><div class="avatar"><?=$initials?></div><div class="info"><strong><?=htmlspecialchars($t['author_name'] ?? '—')?></strong><small><?=htmlspecialchars($t['author_role'] ?? 'Farmer')?> · <?=htmlspecialchars($t['author_location'] ?? 'Kenya')?></small><div class="stars"><?=$stars?></div></div></div></div>
            <?php endforeach; ?>
        </div>
        <div class="testimonial-dots" id="testimonialDots"><?php foreach($testimonials as $i => $t): ?><button class="dot <?=$i === 0 ? 'active' : ''?>" onclick="goToTestimonial(<?=$i?>)" aria-label="Testimonial <?=$i+1?>"></button><?php endforeach; ?></div>
    </div>
    <?php endif; ?>
    </div>

    <!-- Marketplace -->
    <div id="section-marketplace" class="section-page <?=$activeSection=='marketplace'?'active':''?>">
        <div class="card">
            <div class="card-header"><div class="card-title"><i class="fas fa-store"></i> Marketplace</div><div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap"><span class="badge badge-success"><?=count($availableProducts)?> items available</span><?php if($isLoggedIn && $role !== 'specialist'):?><a href="dashboard.php?section=products#add-product" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> List Product</a><?php endif;?></div></div>
            <div class="card-body">
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.2rem;padding:.6rem;background:#F8FAF9;border-radius:12px">
                    <select id="cf" onchange="filterProducts()" style="padding:.4rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;flex:1;min-width:100px;font-family:'Inter',sans-serif;font-size:.78rem;background:#fff"><option value="all">🗂️ All</option><option value="crops">🌾 Crops</option><option value="livestock">🐄 Livestock</option><option value="inputs">🧪 Inputs</option><option value="equipment">🚜 Equipment</option></select>
                    <select id="lf" onchange="filterProducts()" style="padding:.4rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;flex:1;min-width:100px;font-family:'Inter',sans-serif;font-size:.78rem;background:#fff"><option value="all">📍 All</option><option value="Nairobi">Nairobi</option><option value="Kiambu">Kiambu</option><option value="Nakuru">Nakuru</option><option value="Kisumu">Kisumu</option></select>
                    <div class="search-wrapper"><input type="text" id="sf" placeholder="🔍 Search products..." autocomplete="off" onkeyup="handleSearch()" onfocus="handleSearch()" style="width:100%;padding:.4rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;font-family:'Inter',sans-serif;font-size:.78rem;background:#fff"><div id="searchResults" class="search-results"></div></div>
                </div>
                <?php if(empty($availableProducts)):?>
                    <div class="empty-state pos"><i class="fas fa-box-open empty-icon"></i><h3>No products yet</h3><p>Be the first to list a product in your area!</p></div>
                <?php else:?>
                    <div class="product-grid" id="productGrid">
                        <?php foreach($availableProducts as $p):
                            $sf = getServiceFee($p['price']);
                            $buyerDisc = (float)($userRewards['discount_pct'] ?? 0);
                            if ($buyerDisc > 0 && $isLoggedIn) $sf = round($sf * (1 - $buyerDisc/100), 2);
                            $tf = $p['price']+$sf;
                            $sellerPayMethods = !empty($p['payment_methods']) ? explode(',', $p['payment_methods']) : ['mpesa','bank'];
                            $isOwner = ($p['seller_id'] == $userId);
                            $inCart = false;
                            foreach ($myCart as $ci) { if ((int)$ci['product_id'] === (int)$p['id']) { $inCart = true; break; } } ?>
                        <div class="product-card" data-product-id="<?=$p['id']?>" data-name="<?=htmlspecialchars(strtolower($p['name']))?>" data-seller="<?=htmlspecialchars(strtolower($p['seller_name']))?>" data-category="<?=$p['category']?>" data-location="<?=htmlspecialchars(strtolower($p['location'] ?? ''))?>">

                            <div class="product-thumb">
                                <?php if (!empty($p['image_path']) && is_file(__DIR__ . '/' . $p['image_path'])): ?>
                                    <img src="<?=htmlspecialchars($p['image_path'])?>"
                                         alt="<?=htmlspecialchars($p['name'])?>"
                                         loading="lazy"
                                         onerror="this.parentElement.innerHTML='<div class=&quot;thumb-placeholder&quot;><i class=&quot;fas fa-image&quot;></i></div>'">
                                <?php else: ?>
                                    <div class="thumb-placeholder"><i class="fas fa-image"></i></div>
                                <?php endif; ?>
                            </div>

                            <div style="display:flex;justify-content:space-between;align-items:start;margin-bottom:.3rem"><strong style="font-size:1rem"><?=htmlspecialchars($p['name'])?></strong><span style="font-size:.65rem;background:#F0F4F2;padding:.15rem .6rem;border-radius:12px;color:#6B9080"><?=ucfirst($p['category'])?></span></div>
                            <?php if(!empty($p['description'])):?><p style="font-size:.75rem;color:#6B9080;margin-bottom:.3rem"><?=substr(htmlspecialchars($p['description']),0,100)?>...</p><?php endif;?>
                            <div class="product-price">KES <?=number_format($p['price'],0)?> <small style="font-size:.7rem;font-weight:400;color:#6B9080">/ <?=$p['unit']?></small></div>
                            <div style="margin:.3rem 0"><small style="color:#6B9080;font-size:.65rem">Accepts:</small><div style="display:flex;gap:.2rem;flex-wrap:wrap;margin-top:.1rem"><?php foreach($sellerPayMethods as $sm): ?><span class="payment-badge"><?=getPaymentMethodLabel(trim($sm))?></span><?php endforeach; ?></div></div>
                            <div style="font-size:.75rem;color:#6B9080;margin-bottom:.5rem"><div><i class="fas fa-user"></i> <?=htmlspecialchars($p['seller_name'])?></div><div><i class="fas fa-map-marker-alt"></i> <?=htmlspecialchars($p['seller_location'] ?? '—')?></div><div style="margin-top:.2rem">📦 Stock: <strong><?=$p['quantity']?> <?=$p['unit']?></strong></div></div>
                            <div style="margin-top:auto">
                                <?php if($isLoggedIn && $role !== 'specialist'): ?>
                                    <?php if($isOwner): ?>
                                        <div style="background:#F0F4F2;border-radius:10px;padding:.6rem;text-align:center;border:1px solid #E8ECEA"><span style="background:#D8E2DC;color:#6B9080;padding:.2rem .8rem;border-radius:12px;font-size:.65rem;font-weight:600"><i class="fas fa-lock"></i> Your Product</span></div>
                                    <?php else: ?>

                                        <button type="button" onclick="openStkModal(<?=$p['id']?>, '<?=htmlspecialchars(addslashes($p['name']))?>', <?=$p['price']?>, <?=$p['quantity']?>, '<?=$p['unit']?>')" class="btn-buy-now">
                                            <i class="fas fa-bolt"></i> Buy Now — KES <?=number_format($tf,0)?>
                                        </button>
                                        <button type="button" id="addCartBtn_<?=$p['id']?>" onclick="addToCart(<?=$p['id']?>, this)" class="btn-add-cart <?=$inCart ? 'in-cart' : ''?>">
                                            <i class="fas fa-<?=$inCart ? 'check' : 'cart-plus'?>"></i> <?=$inCart ? 'In Cart' : 'Add to Cart'?>
                                        </button>
                                        <small style="color:#6B9080;font-size:.65rem;display:block;margin-top:.4rem;text-align:center">
                                            Buy multiple items — one M-Pesa prompt
                                        </small>

                                    <?php endif; ?>
                                <?php else: ?>
                                    <div style="background:#F8FAF9;border-radius:10px;padding:.8rem;text-align:center;border:1.5px dashed #E8ECEA"><p style="font-size:.75rem;color:#6B9080;margin-bottom:.4rem">Login to purchase</p><a href="login.php" class="btn btn-primary btn-sm"><i class="fas fa-sign-in-alt"></i> Login</a></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach;?>
                    </div>
                <?php endif;?>
            </div>
        </div>
    </div>

    <!-- My Products -->
    <div id="section-products" class="section-page <?=$activeSection=='products'?'active':''?>">
        <?php if($isLoggedIn && !empty($myProducts)): ?>
        <div class="card" style="border-left:5px solid #2D6A4F">
            <div class="card-header" style="background:#F0F7F4;"><div class="card-title"><i class="fas fa-boxes" style="color:#2D6A4F"></i> My Products <span class="badge badge-success"><?=count($myProducts)?> items</span></div><button class="btn btn-primary btn-sm" onclick="showAPM()"><i class="fas fa-plus"></i> Add New</button></div>
            <div class="card-body"><table class="table"><thead><tr><th>Photo</th><th>Product</th><th>Price</th><th>Stock</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    <?php foreach($myProducts as $mp):
                        $isAvail = $mp['is_available'] ?? 1;
                        $stockClass = $mp['quantity'] <= 5 ? 'danger' : ($mp['quantity'] <= 20 ? 'warning' : 'success');
                        $hasImg = !empty($mp['image_path']) && is_file(__DIR__ . '/' . $mp['image_path']); ?>
                    <tr>
                        <td>
                            <?php if ($hasImg): ?>
                                <img src="<?=htmlspecialchars($mp['image_path'])?>" alt=""
                                     style="width:52px;height:52px;object-fit:cover;border-radius:8px;border:1px solid #E8ECEA;display:block"
                                     onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
                                <div style="display:none;width:52px;height:52px;border-radius:8px;background:#F0F4F2;align-items:center;justify-content:center;color:#B7C9C0"><i class="fas fa-image"></i></div>
                            <?php else: ?>
                                <div style="width:52px;height:52px;border-radius:8px;background:#F0F4F2;display:flex;align-items:center;justify-content:center;color:#B7C9C0"><i class="fas fa-image"></i></div>
                            <?php endif; ?>
                        </td>
                        <td><strong><?=htmlspecialchars($mp['name'])?></strong><br><small><?=ucfirst($mp['category'])?> · <?=$mp['unit']?></small></td>
                        <td><strong>KES <?=number_format($mp['price'],0)?></strong></td>
                        <td><span class="badge badge-<?=$stockClass?>"><?=$mp['quantity']?> <?=$mp['unit']?></span></td>
                        <td><span class="badge badge-<?=$isAvail?'success':'danger'?>"><?=$isAvail?'Active':'Hidden'?></span></td>
                        <td><div style="display:flex;gap:.3rem;flex-wrap:wrap">
                                <button class="btn btn-warning btn-sm" onclick="editProduct(<?=$mp['id']?>, '<?=htmlspecialchars(addslashes($mp['name']))?>', <?=$mp['price']?>, <?=$mp['quantity']?>, '<?=htmlspecialchars(addslashes($mp['description']??''))?>', '<?=htmlspecialchars(addslashes($hasImg ? $mp['image_path'] : ''))?>')">✏️ Edit</button>
                                <form method="POST" style="display:inline" onsubmit="return confirm('Remove this product?')"><input type="hidden" name="action" value="delete_product"><input type="hidden" name="product_id" value="<?=$mp['id']?>"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><button class="btn btn-danger btn-sm">🗑️ Remove</button></form>
                                <form method="POST" style="display:inline"><input type="hidden" name="action" value="toggle_availability"><input type="hidden" name="product_id" value="<?=$mp['id']?>"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><button class="btn btn-sm" style="background:<?=$isAvail?'#6B9080':'#52B788';?>;color:#fff"><?=$isAvail?'🙈 Hide':'👁 Show'?></button></form>
                        </div></td>
                    </tr>
                    <?php endforeach; ?>
            </tbody></table></div>
        </div>
        <?php endif; ?>
        <div class="card" id="add-product">
            <div class="card-header"><div class="card-title"><i class="fas fa-plus-circle" style="color:#2D6A4F"></i> List New Product</div></div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="add_product">
                    <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
                        <div class="form-group"><label>Product Name *</label><input type="text" name="name" required></div>
                        <div class="form-group"><label>Category *</label><select name="category"><option value="crops">🌾 Crops</option><option value="livestock">🐄 Livestock</option><option value="inputs">🧪 Inputs</option><option value="equipment">🚜 Equipment</option></select></div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:.5rem">
                        <div class="form-group"><label>Price (KES) *</label><input type="number" name="price" step="0.01" required></div>
                        <div class="form-group"><label>Quantity *</label><input type="number" name="quantity" step="0.01" required></div>
                        <div class="form-group"><label>Unit *</label><input type="text" name="unit" required placeholder="kg, bag"></div>
                    </div>
                    <div class="form-group"><label>Accepted Payment Methods *</label><div class="checkbox-group"><label><input type="checkbox" name="payment_methods[]" value="mpesa" checked> 📱 M-Pesa</label><label><input type="checkbox" name="payment_methods[]" value="airtel"> 📱 Airtel</label><label><input type="checkbox" name="payment_methods[]" value="bank"> 🏦 Bank</label><label><input type="checkbox" name="payment_methods[]" value="cash"> 💵 Cash</label></div></div>
                    <div class="form-group"><label>Description</label><textarea name="description" rows="2"></textarea></div>
                    <div class="form-group">
                        <label>Product Photo <span style="color:#6B9080;font-weight:400">(optional · JPG/PNG/WEBP · max 5 MB)</span></label>
                        <input type="file" name="product_image" id="productImageInput" class="photo-input" accept="image/jpeg,image/png,image/webp,image/gif">
                        <div id="productImagePreview" class="product-image-preview"></div>
                    </div>
                    <button class="btn btn-primary"><i class="fas fa-check"></i> List Product</button>
                </form>
            </div>
        </div>
    </div>

    <!-- My Sales -->
    <?php if(isSellerRole($role)): ?>
    <div id="section-sales" class="section-page <?=$activeSection=='sales'?'active':''?>">
        <div class="stats-grid">
            <div class="stat-card" style="border-left:4px solid #52B788"><div class="stat-label" style="color:#0B8457;text-transform:uppercase;font-weight:800;font-size:.65rem">💸 Released to you</div><div class="stat-number" style="color:#0B8457">KES <?=number_format($stats['ts']??0,0)?></div></div>
            <div class="stat-card" style="border-left:4px solid #FFB020"><div class="stat-label" style="color:#856404;text-transform:uppercase;font-weight:800;font-size:.65rem">🔒 In escrow (yours)</div><div class="stat-number" style="color:#856404">KES <?=number_format($stats['pending']??0,0)?></div></div>
        </div>
        <?php if(!empty($mySales)):?>
        <div class="card">
            <div class="card-header"><div class="card-title"><i class="fas fa-receipt"></i> My Sales (<?=count($mySales)?>)</div></div>
            <div class="card-body"><table class="table" id="salesTable">
                <thead><tr><th>Order</th><th>Product</th><th>Buyer</th><th>Amount</th><th>Method</th><th>Pickup Code</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach($mySales as $o):?>
                <tr data-order-id="<?=$o['id']?>" data-status="<?=$o['status']?>">
                    <td><?=htmlspecialchars($o['order_id'])?></td>
                    <td><?=htmlspecialchars($o['product_name'])?></td>
                    <td><?=htmlspecialchars($o['buyer_name'])?></td>
                    <td><strong>KES <?=number_format($o['subtotal'],0)?></strong></td>
                    <td><?=getPaymentMethodLabel($o['payment_method']??'mpesa')?></td>
                                        <td>
                        <?php if (!empty($o['delivery_note_id'])): ?>
                            <span style="font-size:.65rem;color:#9CA3AF;"><i class="fas fa-check-circle"></i> Used</span>
                        <?php elseif (!empty($o['pickup_code'])): ?>
                            <code class="pickup-badge" onclick="copyCode('<?=htmlspecialchars($o['pickup_code'])?>')" title="Click to copy" style="background:#FFF3CD;border-color:#856404;color:#856404"><?=htmlspecialchars($o['pickup_code'])?></code>
                        <?php else: ?>
                            <span style="font-size:.65rem;color:#95B7A8">—</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge badge-<?=getStatusClass($o['status'])?>"><?=getSellerStatusLabel($o['status'])?></span><?=renderEscrowBar($o)?></td>
                    <td>
                        <?php if($o['payment_verified'] && !$o['dispatched'] && $o['status'] === 'payment_held'):?>
                            <form method="POST" onsubmit="return dispatchOrder(this, <?=$o['id']?>)"><input type="hidden" name="action" value="dispatch_product"><input type="hidden" name="order_id" value="<?=$o['id']?>"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><button type="submit" class="btn btn-success btn-sm">🚚 Dispatch</button></form>
                        <?php elseif($o['funds_released']):?><span style="font-size:.7rem;color:#0B8457;font-weight:700">💰 Paid</span><?php else:?><span style="font-size:.7rem;color:#856404">⏳ Awaiting</span><?php endif;?>
                        <?php if(!empty($o['delivery_note_id'])): ?><a href="note.php?type=delivery&id=<?=(int)$o['delivery_note_id']?>" target="_blank" class="btn btn-outline btn-sm">📄 DN</a><?php endif;?>
                        <?php if(!empty($o['receipt_note_id'])): ?><a href="note.php?type=receipt&id=<?=(int)$o['receipt_note_id']?>" target="_blank" class="btn btn-warning btn-sm">✅ GRN</a><?php endif;?>
                        <?php if($o['status'] === 'completed' && (int)$o['buyer_id'] !== (int)$userId): ?>
                            <button type="button" class="btn btn-warning btn-sm" onclick="openRatingModal(<?=$o['id']?>, 'buyer', 'Buyer')">⭐ Rate buyer</button>
                        <?php endif;?>
                    </td>
                </tr>
                <?php endforeach;?>
                </tbody>
            </table></div>
        </div>
        <?php else: ?>
            <div class="empty-state pos"><i class="fas fa-receipt empty-icon"></i><h3>No sales yet — you're just getting started!</h3><p>Your sales will appear here as buyers purchase your products.</p><a href="dashboard.php?section=marketplace" class="btn btn-primary"><i class="fas fa-store"></i> Promote your products</a></div>
        <?php endif;?>
    </div>
    <?php endif; ?>

<!-- My Orders -->
<?php if($role === 'buyer' || isSellerRole($role)): ?>
<div id="section-orders" class="section-page <?=$activeSection=='orders'?'active':''?>">
    <?php if(!empty($myOrders)): ?>
    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-shopping-cart"></i> My Orders (<?=count($myOrders)?>)</div></div>
        <div class="card-body">
            <table class="table" id="ordersTable">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Product</th>
                        <th>Total</th>
                        <th>Method</th>
                        <th>Your Code</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach($myOrders as $o):?>
                <tr data-order-id="<?=$o['id']?>" data-status="<?=$o['status']?>">
                    <td><?=htmlspecialchars($o['order_id'])?></td>
                    <td><?=htmlspecialchars($o['product_name'])?></td>
                    <td>KES <?=number_format($o['total_amount'],0)?></td>
                    <td><?=getPaymentMethodLabel($o['payment_method']??'mpesa')?></td>
                    
                                        <!-- YOUR CODE COLUMN -->
                    <td>
                        <?php if (!empty($o['release_code'])): ?>
                            <div style="font-size:0.7rem; color:#0B8457; font-weight:bold; margin-bottom: 2px;">Release Code:</div>
                            <code class="pickup-badge" onclick="copyCode('<?=htmlspecialchars($o['release_code'])?>')" title="Click to copy" style="background:#E8FFF3;border-color:#0B8457;color:#0B8457; font-size: 1rem;"><?=htmlspecialchars($o['release_code'])?></code>
                        <?php elseif(!empty($o['buyer_collect_code']) && !$o['funds_released']): ?>
                            <div style="font-size:0.7rem; color:#6B7280; margin-bottom: 2px;">Goods Code:</div>
                            <code class="pickup-badge" onclick="copyCode('<?=htmlspecialchars($o['buyer_collect_code'])?>')" title="Click to copy" style="background:#E8FFF3;border-color:#0B8457;color:#0B8457"><?=htmlspecialchars($o['buyer_collect_code'])?></code>
                        <?php elseif(!empty($o['delivery_note_id'])): ?>
                            <!-- Hide the code once DN is generated -->
                            <span style="font-size:.65rem;color:#9CA3AF;"><i class="fas fa-check-circle"></i> Code Used</span>
                        <?php elseif(in_array($o['status'], ['pending_payment','payment_held'], true)): ?>
                            <span style="font-size:.68rem;color:#6B9080">After pickup</span>
                        <?php else: ?>
                            <span style="font-size:.65rem;color:#95B7A8">—</span>
                        <?php endif; ?>
                    </td>

                    <!-- STATUS COLUMN -->
                    <td>
                        <span class="badge badge-<?=getStatusClass($o['status'])?>"><?=getStatusLabel($o['status'])?></span>
                        <?=renderEscrowBar($o)?>
                    </td>

                    <!-- ACTION COLUMN -->
                    <td style="min-width: 200px;">
                        <?php 
                        // STRICT CHECK: Only the specific buyer can release funds to the seller
                        $isBuyerOfThisOrder = ((int)$o['buyer_id'] === (int)$userId);
                        ?>
                        
                        <?php if($isBuyerOfThisOrder && !$o['funds_released'] && !$o['dispute'] &&
                            (in_array($o['status'], ['dispatched','confirmed'], true)
                             || !empty($o['delivery_note_id'])
                             || !empty($o['receipt_note_id'])
                             || !empty($o['buyer_collect_code']))):?>
                            
                            <form method="POST" style="display:inline" onsubmit="return confirm('Are you sure you want to release funds to the seller? This action cannot be undone.');">
                                <input type="hidden" name="action" value="release_funds">
                                <input type="hidden" name="order_id" value="<?=$o['id']?>">
                                <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
                                <button type="submit" class="btn btn-success btn-sm" title="Release funds to seller" style="background:#0B8457">💸 Release Funds</button>
                            </form>
                        <?php endif;?>

                        <?php if(!empty($o['delivery_note_id'])): ?>
                            <a href="note.php?type=delivery&id=<?=(int)$o['delivery_note_id']?>" target="_blank" class="btn btn-outline btn-sm">📄 DN</a>
                        <?php endif;?>
                        
                        <?php if(!empty($o['receipt_note_id'])): ?>
                            <a href="note.php?type=receipt&id=<?=(int)$o['receipt_note_id']?>" target="_blank" class="btn btn-warning btn-sm">✅ GRN</a>
                        <?php endif;?>
                        
                        <?php if((!$o['dispute'] && !$o['funds_released'] && $o['status'] !== 'refunded' && $o['status'] !== 'pending_payment') || ($o['status'] === 'pending_payment')):?>
                            <form method="POST" style="display:inline;margin-left:.2rem" onsubmit="return requestRefund(this, <?=$o['id']?>)">
                                <input type="hidden" name="action" value="request_refund">
                                <input type="hidden" name="order_id" value="<?=$o['id']?>">
                                <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
                                <button type="submit" class="btn btn-danger btn-sm">🔴 Refund</button>
                            </form>
                        <?php endif;?>
                        
                        <?php if($o['status'] === 'completed' && (int)$o['seller_id'] !== (int)$userId): ?>
                            <button type="button" class="btn btn-warning btn-sm" onclick="openRatingModal(<?=$o['id']?>, 'seller', 'Seller')">⭐ Rate seller</button>
                            <button type="button" class="btn btn-warning btn-sm" onclick="openRatingModal(<?=$o['id']?>, 'driver', 'Driver')">⭐ Rate driver</button>
                            <button type="button" class="btn btn-warning btn-sm" onclick="openReviewModal(<?=$o['id']?>)">📷 Review delivery</button>
                        <?php endif;?>
                    </td>
                </tr>
                <?php endforeach;?>
                </tbody>
            </table>
        </div>
    </div>
    <?php else: ?>
        <div class="empty-state pos">
            <i class="fas fa-shopping-cart empty-icon"></i>
            <h3>No orders yet</h3>
            <p>Browse the marketplace to place your first order.</p>
            <a href="dashboard.php?section=marketplace" class="btn btn-primary"><i class="fas fa-store"></i> Browse Marketplace</a>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

    <!-- Messages -->
    <div id="section-messages" class="section-page <?=$activeSection=='messages'?'active':''?>">
        <?php if($isLoggedIn && !empty($conversations)): ?>
        <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-comment-dots"></i> My Conversations (<?=count($conversations)?>)</div><?php if($unreadMessages > 0): ?><span class="badge badge-danger"><?=$unreadMessages?> unread</span><?php endif; ?></div>
        <div class="card-body"><div class="conversation-list" id="conversationList">
            <?php foreach($conversations as $conv):
                $isBuyer = ($conv['buyer_id'] == $userId);
                $otherName = $isBuyer ? $conv['seller_name'] : $conv['buyer_name'];
                $lastMsg = $conv['last_message'] ?? 'No messages yet';
                $lastTime = $conv['last_message_time'] ?? $conv['created_at'];
                $unread = $conv['unread_count'] ?? 0;
                $isUnread = $unread > 0;
                $isLastFromMe = ($conv['last_sender_id'] ?? 0) == $userId; ?>
                <a href="dashboard.php?section=messages&conversation=<?=$conv['id']?>" class="conversation-item <?=$isUnread ? 'unread' : ''?>" data-conv-id="<?=$conv['id']?>"><div class="avatar"><?=strtoupper(substr($otherName ?? 'U', 0, 1))?></div><div class="conv-info"><div class="conv-name"><?=htmlspecialchars($otherName ?? 'User')?></div><div class="conv-last-msg" id="lastMsg_<?=$conv['id']?>"><?php if($isLastFromMe): ?><span style="color:#2D6A4F;font-weight:500">You:</span> <?php endif; ?><?=htmlspecialchars(substr($lastMsg, 0, 60))?><?=strlen($lastMsg) > 60 ? '...' : ''?></div></div><div class="conv-meta"><div class="conv-time"><?=date('M d, g:i A', strtotime($lastTime))?></div><?php if($isUnread): ?><div class="unread-count" id="unread_<?=$conv['id']?>"><?=$unread?></div><?php endif; ?></div></a>
            <?php endforeach; ?>
        </div></div></div>
        <?php else: ?>
            <div class="empty-state pos"><i class="fas fa-comment-slash empty-icon"></i><h3>No messages yet</h3><p>Start a conversation by contacting a seller about their product.</p><a href="dashboard.php?section=marketplace" class="btn btn-primary"><i class="fas fa-store"></i> Browse Marketplace</a></div>
        <?php endif; ?>
    </div>

    <!-- Specialist -->
    <?php if($role === 'specialist'): ?>
    <div id="section-write-article" class="section-page <?=$activeSection=='write-article'?'active':''?>">
        <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-pen-fancy"></i> Write New Article</div></div>
        <div class="card-body"><form method="POST"><input type="hidden" name="action" value="post_article"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
            <div class="form-group"><label>Article Title *</label><input type="text" name="title" required></div>
            <div class="form-group"><label>Category *</label><select name="category" required><option value="">Select Category</option><option value="crops">🌾 Crop Farming</option><option value="livestock">🐄 Livestock</option><option value="organic">🌱 Organic Farming</option><option value="pest">🐛 Pest Control</option><option value="soil">🪴 Soil Health</option><option value="weather">🌤️ Weather & Climate</option><option value="general">📚 General Advice</option></select></div>
            <div class="form-group"><label>Content *</label><textarea name="content" rows="10" required></textarea></div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Publish Article</button>
        </form></div></div>
    </div>
    <div id="section-articles" class="section-page <?=$activeSection=='articles'?'active':''?>">
        <?php if(!empty($myArticles)): ?>
        <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-newspaper"></i> My Published Articles (<?=count($myArticles)?>)</div></div>
        <div class="card-body"><table class="table"><thead><tr><th>Title</th><th>Category</th><th>Views</th><th>Date</th><th>Actions</th></tr></thead><tbody>
            <?php foreach($myArticles as $art): ?>
            <tr><td><strong><?=htmlspecialchars($art['title'])?></strong></td><td><span class="badge badge-info"><?=ucfirst($art['category'])?></span></td><td><?=number_format($art['views_count']??0)?></td><td><?=date('M d, Y',strtotime($art['published_at']))?></td>
            <td><form method="POST" style="display:inline" onsubmit="return confirm('Delete this article?')"><input type="hidden" name="action" value="delete_article"><input type="hidden" name="article_id" value="<?=$art['id']?>"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><button class="btn btn-danger btn-sm">🗑️ Delete</button></form></td></tr>
            <?php endforeach; ?>
        </tbody></table></div></div>
        <?php else: ?>
            <div class="empty-state pos"><i class="fas fa-newspaper empty-icon"></i><h3>No articles published</h3><a href="dashboard.php?section=write-article" class="btn btn-primary"><i class="fas fa-pen"></i> Write Article</a></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Chat -->
    <?php if($viewingConversation && $isLoggedIn): ?>
    <div style="margin-top:1rem">
        <a href="dashboard.php?section=messages" class="back-link"><i class="fas fa-arrow-left"></i> Back to Messages</a>
        <div class="chat-container">
            <div class="chat-header">
                <div><span style="font-weight:700;font-size:.9rem"><i class="fas fa-user-circle"></i> <?=htmlspecialchars($viewingConversation['other_name'] ?? 'User')?></span><span style="font-size:.7rem;color:#6B9080;margin-left:.6rem">Product: <?=htmlspecialchars($viewingConversation['product_name'] ?? '—')?></span><span style="font-size:.7rem;color:#6B9080;margin-left:.6rem">KES <?=number_format($viewingConversation['product_price'] ?? 0,0)?></span></div>
                <div><?php if(!empty($viewingConversation['other_phone'])): ?><span style="font-size:.75rem;color:#6B9080"><i class="fas fa-phone"></i> <a href="tel:<?=$viewingConversation['other_phone']?>" style="color:#2D6A4F;text-decoration:none"><?=$viewingConversation['other_phone']?></a></span><?php endif; ?></div>
            </div>
            <div class="chat-messages" id="chatMessages">
                <?php if(empty($conversationMessages)): ?>
                    <div style="text-align:center;padding:2.5rem;color:#6B9080;font-size:.85rem"><i class="fas fa-comment" style="font-size:2.5rem;display:block;margin-bottom:.5rem;opacity:.2"></i>No messages yet. Start the conversation!</div>
                <?php else: foreach($conversationMessages as $msg): ?>
                    <div class="chat-message <?=$msg['sender_id'] == $userId ? 'sent' : 'received'?>" data-msg-id="<?=$msg['id']?>"><div class="bubble"><?=nl2br(htmlspecialchars($msg['message']))?></div><span class="msg-time"><?=date('M d, g:i A', strtotime($msg['created_at']))?> · <?=htmlspecialchars($msg['sender_name'] ?? '—')?></span></div>
                <?php endforeach; endif; ?>
            </div>
            <form method="POST" class="chat-input" id="chatForm" onsubmit="return sendChatMessage(event, <?=(int)$viewingConversation['id']?>)">
                <input type="hidden" name="action" value="send_message">
                <input type="hidden" name="conversation_id" value="<?=(int)$viewingConversation['id']?>">
                <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
                <textarea name="message" id="chatMessageInput" placeholder="Type your message..." required></textarea>
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Send</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Article view -->
    <?php if($viewingArticle && !$viewingConversation): ?>
        <a href="dashboard.php" class="back-link"><i class="fas fa-arrow-left"></i> Back to Dashboard</a>
        <div class="article-full"><h1><?=htmlspecialchars($viewingArticle['title'])?></h1><div class="article-meta"><span><i class="fas fa-user"></i> By <?=htmlspecialchars($viewingArticle['author_name'])?></span><span><i class="fas fa-calendar"></i> <?=date('F j, Y', strtotime($viewingArticle['published_at']))?></span><span><i class="fas fa-tag"></i> <?=ucfirst($viewingArticle['category'])?></span><span><i class="fas fa-eye"></i> <?=number_format($viewingArticle['views_count'])?> views</span></div><div class="article-content"><?=nl2br(htmlspecialchars($viewingArticle['content']))?></div></div>
        <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-comments"></i> Comments (<?=count($articleComments)?>)</div></div>
        <div class="card-body">
            <?php if($isLoggedIn): ?>
                <form method="POST" class="comment-box"><input type="hidden" name="action" value="post_comment"><input type="hidden" name="article_id" value="<?=$viewingArticle['id']?>"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><label style="font-weight:600;font-size:.82rem">Leave a comment</label><textarea name="comment" placeholder="Share your thoughts..." required></textarea><button type="submit" class="btn btn-primary btn-sm" style="margin-top:.4rem"><i class="fas fa-paper-plane"></i> Post</button></form>
            <?php else: ?><p style="color:#6B9080"><a href="login.php" style="color:#2D6A4F">Login</a> to leave a comment.</p><?php endif; ?>
            <div style="margin-top:1rem">
                <?php if(empty($articleComments)): ?><p style="color:#6B9080;font-size:.85rem">No comments yet. Be the first!</p>
                <?php else: foreach($articleComments as $c): ?>
                    <div class="comment-item"><div><span class="comment-user"><i class="fas fa-user-circle"></i> <?=htmlspecialchars($c['user_name'] ?? 'User')?></span><span class="comment-time"><?=date('M d, Y g:i A', strtotime($c['created_at']))?></span></div><div style="font-size:.82rem;margin-top:.2rem"><?=nl2br(htmlspecialchars($c['comment']))?></div></div>
                <?php endforeach; endif; ?>
            </div>
        </div></div>
    <?php endif; ?>

    <?php endif; // end $renderNonDriver ?>

</main>

<footer class="footer"><p>&copy; <?=date('Y')?> <strong>SmartFarm Technologies</strong>. All rights reserved. | <a href="index.php">Home</a> | <a href="profile.php">Profile</a></p></footer>
</div>
<!-- ============ MODALS ============ -->
<div id="disputeModal" class="modal"><div class="modal-content"><button class="modal-close" onclick="closeDisputeModal()">✕</button><h3><i class="fas fa-gavel" style="color:#EF476F"></i> Report a Dispute</h3><p style="font-size:.8rem;color:#6B9080;margin:.5rem 0;">Please provide details about the dispute.</p><form method="POST"><input type="hidden" name="action" value="report_dispute"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><div class="form-group"><label>Order ID *</label><input type="text" name="order_id" required></div><div class="form-group"><label>Dispute Reason *</label><textarea name="dispute_reason" rows="5" required></textarea></div><button type="submit" class="btn btn-danger" style="width:100%"><i class="fas fa-gavel"></i> Submit Dispute</button></form></div></div>

<div id="dataRemovalModal" class="modal"><div class="modal-content"><button class="modal-close" onclick="closeDataRemovalModal()">✕</button><h3><i class="fas fa-trash-alt" style="color:#EF476F"></i> Request Data Removal</h3><form method="POST"><input type="hidden" name="action" value="request_data_removal"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><div class="form-group"><label>Data Type *</label><select name="data_type" required><option value="all">All Personal Data</option><option value="profile">Profile Information</option><option value="orders">Order History</option><option value="messages">Messages</option></select></div><div class="form-group"><label>Reason *</label><textarea name="reason" rows="4" required></textarea></div><button type="submit" class="btn btn-danger" style="width:100%"><i class="fas fa-trash-alt"></i> Request Data Removal</button></form></div></div>

<div id="accountDeletionModal" class="modal"><div class="modal-content"><button class="modal-close" onclick="closeAccountDeletionModal()">✕</button><h3><i class="fas fa-user-slash" style="color:#EF476F"></i> Request Account Deletion</h3><form method="POST"><input type="hidden" name="action" value="request_account_deletion"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><div class="form-group"><label>Reason *</label><textarea name="reason" rows="4" required></textarea></div><button type="submit" class="btn btn-danger" style="width:100%"><i class="fas fa-user-slash"></i> Request Deletion</button></form></div></div>

<div id="epm" class="modal"><div class="modal-content"><button class="modal-close" onclick="closeEM()">✕</button><h3><i class="fas fa-edit" style="color:#FFD166"></i> Edit Product</h3><form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="edit_product"><input type="hidden" name="product_id" id="editProductId"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><div class="form-group"><label>Product Name</label><input type="text" name="new_name" id="editProductName"></div><div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem"><div class="form-group"><label>Price (KES) *</label><input type="number" name="new_price" id="editProductPrice" step="0.01" required></div><div class="form-group"><label>Quantity *</label><input type="number" name="new_quantity" id="editProductQty" step="0.01" required></div></div><div class="form-group"><label>Description</label><textarea name="new_description" id="editProductDesc" rows="2"></textarea></div>
<div class="form-group">
    <label>Replace Photo <span style="color:#6B9080;font-weight:400">(optional · max 5 MB)</span></label>
    <div id="editCurrentImageWrap" style="margin-bottom:.4rem"></div>
    <input type="file" name="new_image" id="editImageInput" class="photo-input" accept="image/jpeg,image/png,image/webp,image/gif">
    <div id="editImagePreview" class="product-image-preview"></div>
</div>
<button class="btn btn-warning" style="width:100%"><i class="fas fa-save"></i> Update Product</button></form></div></div>

<div id="driverExpenseModal" class="modal"><div class="modal-content"><button class="modal-close" onclick="closeDriverExpense()">✕</button><h3>💰 Log Expense</h3><form method="POST"><input type="hidden" name="action" value="driver_log_expense"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><input type="hidden" name="assignment_id" value="<?=(int)($driverActive['id'] ?? 0)?>"><div class="form-group"><label>Amount (KES) *</label><input type="number" name="amount" step="0.01" required></div><div class="form-group"><label>Notes</label><textarea name="notes" rows="2" placeholder="Fuel, toll, parking…"></textarea></div><button class="btn btn-primary" style="width:100%">Save Expense</button></form></div></div>

<div id="driverDisputeModal" class="modal"><div class="modal-content" style="max-width:560px"><button class="modal-close" onclick="document.getElementById('driverDisputeModal').style.display='none'">✕</button><h3 style="color:#E5484D"><i class="fas fa-gavel"></i> Report an issue</h3><p style="font-size:.82rem;color:#6B8A7D;margin:.4rem 0 1rem">Report delays, disputes with buyer/seller, damaged goods, or unsafe conditions.</p><form method="POST"><input type="hidden" name="action" value="driver_report_dispute"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><input type="hidden" name="assignment_id" value="<?=(int)($driverActive['id'] ?? 0)?>"><div class="form-group"><label>Category *</label><select name="category" required><option value="delayed_pickup">⏱ Delayed pickup</option><option value="buyer_unreachable">📵 Buyer unreachable</option><option value="seller_unreachable">📵 Seller unreachable</option><option value="damaged_goods">📦 Damaged goods</option><option value="wrong_address">📍 Wrong address</option><option value="payment_issue">💰 Payment issue</option><option value="safety">⚠️ Safety concern</option><option value="other">Other</option></select></div><div class="form-group"><label>Subject *</label><input type="text" name="subject" required maxlength="150" placeholder="Brief summary"></div><div class="form-group"><label>Description *</label><textarea name="description" rows="5" required minlength="15" placeholder="What happened?"></textarea></div><button type="submit" class="btn btn-danger" style="width:100%"><i class="fas fa-gavel"></i> Submit to dispatch</button></form></div></div>

<div id="ratingModal" class="modal"><div class="modal-content" style="max-width:540px"><button class="modal-close" onclick="closeRatingModal()">✕</button><h3><i class="fas fa-star" style="color:#FFB020"></i> Rate <span id="ratingTarget">Seller</span></h3><form onsubmit="return submitRating(event)"><input type="hidden" id="ratingOrderId"><input type="hidden" id="ratingRole"><div class="form-group" style="text-align:center;margin-top:1rem"><label style="display:block;font-size:.9rem;margin-bottom:.4rem"><strong>Overall rating</strong></label><div id="ratingStarsUI" style="display:flex;justify-content:center;gap:.6rem;font-size:2.4rem;cursor:pointer"><span data-v="1">☆</span><span data-v="2">☆</span><span data-v="3">☆</span><span data-v="4">☆</span><span data-v="5">☆</span></div><input type="hidden" id="ratingStars" value="0"></div><div id="dimensionsContainer"></div><div class="form-group"><label>Comment (optional)</label><textarea id="ratingComment" rows="3" maxlength="1000"></textarea></div><div style="display:flex;gap:.5rem"><button type="submit" class="btn btn-primary" style="flex:1">Submit rating</button><button type="button" class="btn btn-outline" onclick="closeRatingModal()">Cancel</button></div></form></div></div>

<?php if($isLoggedIn): ?>
<div id="reviewModal" class="modal"><div class="modal-content" style="max-width:560px"><button class="modal-close" onclick="closeReviewModal()">✕</button><h3><i class="fas fa-clipboard-check" style="color:#0B8457"></i> Review delivery</h3><p style="font-size:.82rem;color:#6B8A7D;margin:.4rem 0 1rem">Confirm the condition of the goods you received. Photos/videos help resolve disputes.</p><form id="reviewForm" onsubmit="return submitReview(event)" enctype="multipart/form-data"><input type="hidden" name="order_id" id="reviewOrderId"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>"><div class="form-group"><label>Condition of goods received *</label><div id="conditionChoices" style="display:grid;grid-template-columns:repeat(4,1fr);gap:.5rem;margin-top:.3rem"><label class="cond-choice" data-cond="good"><input type="radio" name="condition_status" value="good" required hidden><span style="font-size:1.6rem">✅</span>Very good</label><label class="cond-choice" data-cond="fair"><input type="radio" name="condition_status" value="fair" hidden><span style="font-size:1.6rem">🟡</span>Fair</label><label class="cond-choice" data-cond="poor"><input type="radio" name="condition_status" value="poor" hidden><span style="font-size:1.6rem">⚠️</span>Poor</label><label class="cond-choice" data-cond="damaged"><input type="radio" name="condition_status" value="damaged" hidden><span style="font-size:1.6rem">❌</span>Damaged</label></div></div><div class="form-group"><label>Upload photo or video (optional, max 20MB)</label><input type="file" name="media" id="reviewMedia" accept="image/*,video/*" style="padding:.5rem;border:1.5px solid #E8ECEA;border-radius:10px;width:100%"><div id="mediaPreview" class="media-preview"></div></div><div class="form-group"><label>Comments</label><textarea name="comment" rows="3" placeholder="Describe condition, packaging, any issues…"></textarea></div><div class="form-group"><label>Rating (optional)</label><div id="reviewStarsUI" style="display:flex;gap:.5rem;font-size:2rem;cursor:pointer"><span data-v="1">☆</span><span data-v="2">☆</span><span data-v="3">☆</span><span data-v="4">☆</span><span data-v="5">☆</span></div><input type="hidden" name="stars" id="reviewStars" value="0"></div><div style="display:flex;gap:.5rem;margin-top:.5rem"><button type="submit" class="btn btn-primary" style="flex:1"><i class="fas fa-paper-plane"></i> Submit review</button><button type="button" class="btn btn-outline" onclick="closeReviewModal()">Cancel</button></div></form></div></div>
<?php endif; ?>

<div id="pickupCodeModal" class="modal"><div class="modal-content" style="max-width:480px"><button class="modal-close" onclick="document.getElementById('pickupCodeModal').style.display='none'">✕</button><h3 style="color:#0B8457"><i class="fas fa-lock-open"></i> Verify seller's pickup code</h3><p style="font-size:.82rem;color:#6B9080;margin:.6rem 0">Ask the <strong>seller</strong> to read out the pickup code <em>only after confirming the goods are in good condition</em>. This will generate the Delivery Note.</p><div class="form-group" style="margin-top:.5rem"><label>Declared condition (driver's inspection)</label><div style="display:grid;grid-template-columns:repeat(4,1fr);gap:.4rem"><label class="cond-choice selected" data-cond="good"><input type="radio" name="cond_driver_pickup" value="good" checked hidden>✅ Good</label><label class="cond-choice" data-cond="fair"><input type="radio" name="cond_driver_pickup" value="fair" hidden>🟡 Fair</label><label class="cond-choice" data-cond="poor"><input type="radio" name="cond_driver_pickup" value="poor" hidden>⚠️ Poor</label><label class="cond-choice" data-cond="damaged"><input type="radio" name="cond_driver_pickup" value="damaged" hidden>❌ Damaged</label></div></div><input type="text" id="pickupCodeInput" maxlength="10" placeholder="ABC123" style="width:100%;padding:1rem;font-size:1.6rem;text-align:center;letter-spacing:.4rem;font-weight:800;text-transform:uppercase;border:2px solid #E8ECEA;border-radius:12px;background:#FAFCFB;margin-top:1rem;font-family:monospace"><div style="display:flex;gap:.5rem;margin-top:1rem"><button class="btn btn-success" style="flex:1" onclick="submitPickupCode()"><i class="fas fa-check"></i> Verify & Generate Delivery Note</button><button class="btn btn-outline" onclick="document.getElementById('pickupCodeModal').style.display='none'">Cancel</button></div></div></div>

<div id="buyerCodeModal" class="modal"><div class="modal-content" style="max-width:480px"><button class="modal-close" onclick="document.getElementById('buyerCodeModal').style.display='none'">✕</button><h3 style="color:#0B8457"><i class="fas fa-signature"></i> Verify buyer's collect code</h3><p style="font-size:.82rem;color:#6B9080;margin:.6rem 0">Ask the <strong>buyer</strong> to read out their collect code <em>only after they confirm the goods are in good condition</em>. This will generate the Goods Received Note.</p><div class="form-group" style="margin-top:.5rem"><label>Declared condition (driver's inspection)</label><div style="display:grid;grid-template-columns:repeat(4,1fr);gap:.4rem"><label class="cond-choice selected" data-cond="good"><input type="radio" name="cond_driver_buyer" value="good" checked hidden>✅ Good</label><label class="cond-choice" data-cond="fair"><input type="radio" name="cond_driver_buyer" value="fair" hidden>🟡 Fair</label><label class="cond-choice" data-cond="poor"><input type="radio" name="cond_driver_buyer" value="poor" hidden>⚠️ Poor</label><label class="cond-choice" data-cond="damaged"><input type="radio" name="cond_driver_buyer" value="damaged" hidden>❌ Damaged</label></div></div><input type="text" id="buyerCodeInput" maxlength="10" placeholder="ABC123" style="width:100%;padding:1rem;font-size:1.6rem;text-align:center;letter-spacing:.4rem;font-weight:800;text-transform:uppercase;border:2px solid #E8ECEA;border-radius:12px;background:#FAFCFB;margin-top:1rem;font-family:monospace"><div style="display:flex;gap:.5rem;margin-top:1rem"><button class="btn btn-success" style="flex:1" onclick="submitBuyerCode()"><i class="fas fa-check"></i> Verify & Generate GRN</button><button class="btn btn-outline" onclick="document.getElementById('buyerCodeModal').style.display='none'">Cancel</button></div></div></div>

<div id="customerCareModal" class="modal"><div class="modal-content" style="max-width:480px"><button class="modal-close" onclick="document.getElementById('customerCareModal').style.display='none'">✕</button><h3 style="color:#2D6A4F"><i class="fas fa-headset"></i> Contact Customer Care</h3><p style="font-size:.85rem;color:#6B9080;margin:.8rem 0">Our team responds within 24 hours.</p><div style="background:#F0F7F4;padding:1rem;border-radius:12px"><p style="font-size:.9rem;margin-bottom:.5rem"><i class="fas fa-phone"></i> <a href="tel:+254703378569" style="color:#2D6A4F;font-weight:600">+254 703 378 569</a></p><p style="font-size:.9rem;margin-bottom:.5rem"><i class="fas fa-envelope"></i> <a href="mailto:support@smartfarm.co.ke" style="color:#2D6A4F;font-weight:600">support@smartfarm.co.ke</a></p><p style="font-size:.9rem"><i class="fas fa-clock"></i> Mon–Sat, 8:00 AM – 6:00 PM EAT</p></div></div></div>

<div id="articleViewModal" class="modal"><div class="modal-content" style="max-width:800px"><button class="modal-close" onclick="closeArticleModal()">✕</button><div id="articleViewContent"></div></div></div>

<div id="allArticlesModal" class="modal"><div class="modal-content" style="max-width:1100px;width:95%;max-height:90vh;display:flex;flex-direction:column;"><div style="display:flex;justify-content:space-between;align-items:center;padding:.6rem .8rem;background:#F0F7F4;border-radius:10px;margin-bottom:.8rem;flex-shrink:0;"><strong style="font-size:1rem;color:#2D6A4F;"><i class="fas fa-book-open"></i> Advisory Articles</strong><div style="display:flex;gap:.4rem;"><input type="text" id="allArticlesSearch" placeholder="🔍 Search..." oninput="filterAllArticles()" style="padding:.4rem .8rem;border:1.5px solid #E8ECEA;border-radius:10px;font-size:.8rem;min-width:200px;"><button type="button" class="btn btn-outline btn-sm" onclick="closeAllArticles()"><i class="fas fa-times"></i> Close</button></div></div><div id="allArticlesGrid" style="flex:1;overflow-y:auto;padding:.4rem;"></div></div></div>


<?php if ($isLoggedIn && $role !== 'specialist' && $role !== 'driver'): ?>
<!-- FLOATING CART -->
<button id="cartFab" onclick="openCart()" title="View cart" style="<?=$cartCount > 0 ? '' : 'display:none'?>">
    <i class="fas fa-shopping-cart"></i>
    <span class="cart-badge" id="cartFabBadge"><?=$cartCount?></span>
</button>

<!-- CART MODAL -->
<div id="cartModal" class="cart-modal">
    <div class="cart-modal-content">
        <div class="cart-modal-header">
            <h3><i class="fas fa-shopping-cart" style="color:#00A651"></i> Your Cart <span id="cartTitleCount" style="font-size:.8rem;font-weight:600;color:#6B7280">(<?=$cartCount?> items)</span></h3>
            <button class="stk-modal-close" onclick="closeCart()"><i class="fas fa-times"></i></button>
        </div>
        <div class="cart-modal-body" id="cartBody">
            <?php if (empty($myCart)): ?>
                <div class="cart-empty"><i class="fas fa-shopping-cart"></i><p>Your cart is empty.</p></div>
            <?php else: foreach ($myCart as $ci):
                $hasImg = !empty($ci['image_path']) && is_file(__DIR__ . '/' . $ci['image_path']); ?>
                <div class="cart-item" data-cart-id="<?=(int)$ci['id']?>" data-price="<?=(float)$ci['price']?>" data-stock="<?=(float)$ci['stock']?>">
                    <?php if ($hasImg): ?><img src="<?=htmlspecialchars($ci['image_path'])?>" alt="">
                    <?php else: ?><div class="no-img"><i class="fas fa-image"></i></div><?php endif; ?>
                    <div class="cart-item-info">
                        <div class="ci-name"><?=htmlspecialchars($ci['name'])?></div>
                        <div class="ci-seller"><?=htmlspecialchars($ci['seller_name'])?> · <?=htmlspecialchars($ci['unit'])?></div>
                        <div class="ci-price">KES <?=number_format($ci['price'],0)?> / <?=htmlspecialchars($ci['unit'])?></div>
                    </div>
                    <div class="cart-qty">
                        <button type="button" onclick="changeCartQty(<?=(int)$ci['id']?>, -1)">−</button>
                        <input type="number" class="cart-qty-input" id="qty_<?=(int)$ci['id']?>" value="<?=rtrim(rtrim(number_format((float)$ci['quantity'], 2, '.', ''), '0'), '.')?>" min="0" step="1" max="<?=(float)$ci['stock']?>" onchange="setCartQty(<?=(int)$ci['id']?>, this.value)">
                        <button type="button" onclick="changeCartQty(<?=(int)$ci['id']?>, 1)">+</button>
                    </div>
                    <button type="button" class="cart-remove" onclick="removeCartItem(<?=(int)$ci['id']?>)" title="Remove"><i class="fas fa-trash"></i></button>
                </div>
            <?php endforeach; endif; ?>
        </div>
        <div class="cart-summary" id="cartSummary" style="<?=empty($myCart) ? 'display:none' : ''?>">
            <div class="row"><span>Subtotal</span><span id="cartSubtotal">KES <?=number_format($cartSubtotal,0)?></span></div>
            <div class="row"><span>Service Fee<?php if (($userRewards['discount_pct'] ?? 0) > 0): ?> (<?=number_format((float)$userRewards['discount_pct'],0)?>% off)<?php endif; ?></span><span id="cartFee">KES <?=number_format($cartServiceFee,0)?></span></div>
            <div class="row total"><span>Total</span><span id="cartTotal">KES <?=number_format($cartTotal,0)?></span></div>
        </div>
        <div class="cart-modal-footer">
            <button type="button" class="cart-checkout-btn" id="cartCheckoutBtn" onclick="openCartCheckout()" <?=empty($myCart) ? 'disabled' : ''?>>
                <i class="fas fa-shield-alt"></i> Checkout — Choose payment method
            </button>
        </div>
    </div>
</div>

<!-- CART CHECKOUT MODAL -->
<div id="cartCheckoutModal" class="stk-modal">
    <div class="stk-modal-content">
        <div class="stk-modal-header">
            <h3><i class="fas fa-lock" style="color:#059669"></i> Cart Checkout</h3>
            <button class="stk-modal-close" onclick="closeCartCheckout()"><i class="fas fa-times"></i></button>
        </div>
        <div class="stk-modal-body">
            <div id="cartStkLoading" class="stk-loading-overlay">
                <div class="stk-spinner"></div>
                <div style="font-weight:600;color:#374151">Processing...</div>
            </div>

                        <!-- CART: WAITING PANEL -->
            <div id="cartStkWaitPanel" class="stk-wait-panel">
                <div class="stk-wait-spinner"></div>
                <div class="stk-wait-title">Check your phone</div>
                <div class="stk-wait-desc">
                    Enter your M-Pesa PIN on the prompt sent to<br>
                    <strong id="cartWaitPhone">07XX XXX XXX</strong>
                </div>
                <div class="stk-wait-amount" id="cartWaitAmount">KES 0</div>
                <div class="stk-wait-timer" id="cartWaitTimer">90 seconds remaining</div>
                <div style="margin-top:1.5rem;">
                    <button type="button" class="btn btn-outline" onclick="cancelStkWait('cart')">Cancel</button>
                </div>
            </div>

            <!-- CART: SUCCESS PANEL -->
            <div id="cartStkSuccessPanel" class="stk-success-panel">
                <i class="fas fa-check-circle stk-success-icon"></i>
                <div class="stk-wait-title" style="color:#059669">Payment Received!</div>
                <div class="stk-wait-desc">Your cart items are paid for and held in ESCROW.</div>
                <a href="dashboard.php?section=orders" class="btn btn-primary" style="width:100%; margin-top:1rem;">View My Orders</a>
            </div>

            <form method="POST" id="cartCheckoutForm" onsubmit="return submitCartCheckout(event);">
    <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
    <input type="hidden" name="action" id="cartAction" value="initiate_cart_stk_payment">

    <div id="cartMpesaFields">
        <label>M-Pesa Phone</label>
        <input type="tel" name="phone" id="cartPhone" placeholder="07XX XXX XXX"
               pattern="^(?:\+?254|0)?(7[0-9]{8}|1[0-9]{8})$" required>
    </div>

    <div style="display:flex; gap:0.5rem; margin:1rem 0;">
        <button type="button" onclick="setCartMethod('mpesa')" id="cartTab-mpesa"
                class="cart-tab active" style="flex:1; padding:0.6rem; border:1px solid #059669; background:#059669; color:#fff; border-radius:8px; font-weight:700; cursor:pointer;">
            <i class="fas fa-mobile-alt"></i> M-Pesa
        </button>
        <button type="button" onclick="setCartMethod('card')" id="cartTab-card"
                class="cart-tab" style="flex:1; padding:0.6rem; border:1px solid #E5E7EB; background:#fff; color:#374151; border-radius:8px; font-weight:600; cursor:pointer;">
            <i class="fas fa-credit-card"></i> Card
        </button>
    </div>

    <button type="submit" class="stk-btn-checkout" id="cartPayBtn">
        <i class="fas fa-lock"></i> Pay KES <?= number_format($cartTotal, 0) ?>
    </button>
    <div id="cartCheckoutFeedback" class="stk-feedback" role="status" aria-live="polite"></div>
</form>
        </div>
    </div>
</div>
            <!-- SINGLE PRODUCT: SUCCESS PANEL -->
            <div id="singleStkSuccessPanel" class="stk-success-panel">
                <i class="fas fa-check-circle stk-success-icon"></i>
                <div class="stk-wait-title" style="color:#059669">Payment Received!</div>
                <div class="stk-wait-desc">Your funds are safely held in ESCROW. The seller has been notified to dispatch.</div>
                <a href="dashboard.php?section=orders" class="btn btn-primary" style="width:100%; margin-top:1rem;">View My Orders</a>
            </div>
<?php endif; ?>

<!-- SINGLE PRODUCT CHECKOUT (M-PESA OR CARD) -->
<div id="stkCheckoutModal" class="stk-modal">
    <div class="stk-modal-content">
        <div class="stk-modal-header">
            <h3><i class="fas fa-lock" style="color:#059669"></i> Secure Checkout</h3>
            <button class="stk-modal-close" onclick="closeStkModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="stk-modal-body">
            <div id="stkLoading" class="stk-loading-overlay">
                <div class="stk-spinner"></div>
                <div style="font-weight:600;color:#374151">Processing...</div>
            </div>

                        <!-- SINGLE PRODUCT: WAITING PANEL -->
            <div id="singleStkWaitPanel" class="stk-wait-panel">
                <div class="stk-wait-spinner"></div>
                <div class="stk-wait-title">Check your phone</div>
                <div class="stk-wait-desc">
                    Enter your M-Pesa PIN on the prompt sent to<br>
                    <strong id="singleWaitPhone">07XX XXX XXX</strong>
                </div>
                <div class="stk-wait-amount" id="singleWaitAmount">KES 0</div>
                <div class="stk-wait-timer" id="singleWaitTimer">90 seconds remaining</div>
                <div style="margin-top:1.5rem;">
                    <button type="button" class="btn btn-outline" onclick="cancelStkWait('single')">Cancel</button>
                </div>
            </div>

            <!-- SINGLE PRODUCT: SUCCESS PANEL -->
            <div id="singleStkSuccessPanel" class="stk-success-panel">
                <i class="fas fa-check-circle stk-success-icon"></i>
                <div class="stk-wait-title" style="color:#059669">Payment Received!</div>
                <div class="stk-wait-desc">Your funds are safely held in ESCROW. The seller has been notified to dispatch.</div>
                <a href="dashboard.php?section=orders" class="btn btn-primary" style="width:100%; margin-top:1rem;">View My Orders</a>
            </div>
            
            <div class="stk-product-summary">
                <div>
                    <div style="font-size:0.75rem;color:#6B7280;text-transform:uppercase;font-weight:700;letter-spacing:0.5px;margin-bottom:0.2rem">Item</div>
                    <div class="stk-product-name" id="stkProductName">—</div>
                </div>
                <div style="text-align:right">
                    <div style="font-size:0.75rem;color:#6B7280;text-transform:uppercase;font-weight:700;letter-spacing:0.5px;margin-bottom:0.2rem">Total</div>
                    <div class="stk-product-price" id="stkTotal">KES 0</div>
                </div>
            </div>

            <!-- PAYMENT METHOD TABS -->
            <div style="display:flex; gap:0.5rem; margin-bottom:1.5rem; border-bottom: 1px solid #E5E7EB; padding-bottom: 0.5rem;">
                <button type="button" onclick="switchPaymentMethod('mpesa')" id="tab-mpesa" style="flex:1; padding:0.5rem; border:none; background:none; font-weight:700; color:#059669; border-bottom: 3px solid #059669; cursor:pointer;">
                    <i class="fas fa-mobile-alt"></i> M-Pesa
                </button>
                <button type="button" onclick="switchPaymentMethod('card')" id="tab-card" style="flex:1; padding:0.5rem; border:none; background:none; font-weight:600; color:#6B7280; border-bottom: 3px solid transparent; cursor:pointer;">
                    <i class="fas fa-credit-card"></i> Card
                </button>
            </div>
            <p id="paymentMethodPrompt" style="margin:-.75rem 0 1.25rem;text-align:center;color:#6B7280;font-size:.85rem">
                Choose how you would like to pay for this product.
            </p>

            <!-- M-PESA FORM -->
            <form id="stkPurchaseForm" onsubmit="submitStkCheckout(event)" style="display:none;">
                <input type="hidden" name="action" value="initiate_stk_payment">
                <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
                <input type="hidden" name="product_id" id="stkProductId">

                <div id="mpesaFields">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1rem;">
                        <div class="stk-form-group" style="margin-bottom:0;">
                            <label>Quantity</label>
                            <div class="stk-input-wrap">
                                <i class="fas fa-cubes"></i>
                                <input type="number" name="quantity" id="stkQuantity" value="1" min="1" required onchange="updateStkTotal()">
                            </div>
                        </div>
                        <div class="stk-form-group" style="margin-bottom:0;">
                            <label>Unit</label>
                            <div class="stk-input-wrap" style="background:#F3F4F6;">
                                <input type="text" id="stkUnit" readonly style="color:#6B7280;cursor:not-allowed;">
                            </div>
                        </div>
                    </div>

                    <div class="stk-form-group">
                        <label>M-Pesa Phone Number</label>
                        <div class="stk-input-wrap">
                            <i class="fas fa-mobile-alt"></i>
                            <input type="tel" name="phone" id="stkPhone" placeholder="07XX XXX XXX" pattern="^(?:\+?254|0)?(7[0-9]{8}|1[0-9]{8})$" required oninput="validateSafaricom(this)">
                        </div>
                        <small id="phoneError" style="color:#DC2626;font-size:0.7rem;margin-top:0.4rem;display:none;">Must be a Safaricom line (07XX or 01XX).</small>
                    </div>

                    <div class="stk-total-box">
                        <div class="stk-total-row"><span>Subtotal</span><span id="stkSubtotal">KES 0</span></div>
                        <div class="stk-total-row"><span>Service Fee</span><span id="stkFee">KES 0</span></div>
                        <div class="stk-total-row"><span>Total to Pay</span><span id="stkTotalMpesa">KES 0</span></div>
                    </div>

                    <button type="submit" class="stk-btn-checkout" id="stkSubmitBtn">
                        <i class="fas fa-shield-alt"></i> Pay with M-Pesa
                    </button>
                </div>
                                    <div id="stkFeedback" class="stk-feedback" role="status" aria-live="polite"></div>
            </form>

           <!-- CARD FORM — Paystack hosted checkout -->
<form id="cardPurchaseForm" onsubmit="submitCardCheckout(event)" style="display:none;">
    <input type="hidden" name="action" value="initiate_card_payment">
    <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf_token, ENT_QUOTES)?>">
    <input type="hidden" name="product_id" id="cardProductId">

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1rem;">
        <div class="stk-form-group" style="margin-bottom:0;">
            <label>Quantity</label>
            <div class="stk-input-wrap">
                <i class="fas fa-cubes"></i>
                <input type="number" name="quantity" id="cardQuantity" value="1" min="1" required onchange="updateCardTotal()">
            </div>
        </div>
        <div class="stk-form-group" style="margin-bottom:0;">
            <label>Unit</label>
            <div class="stk-input-wrap" style="background:#F3F4F6;">
                <input type="text" id="cardUnit" readonly style="color:#6B7280;cursor:not-allowed;">
            </div>
        </div>
    </div>

    <div class="stk-total-box">
        <div class="stk-total-row"><span>Subtotal</span><span id="cardSubtotal">KES 0</span></div>
        <div class="stk-total-row"><span>Service Fee</span><span id="cardFee">KES 0</span></div>
        <div class="stk-total-row"><span>Total to Pay</span><span id="cardTotal">KES 0</span></div>
    </div>

    <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:8px; padding:0.75rem 1rem; margin-bottom:1rem; font-size:0.8rem; color:#1E40AF;">
        <i class="fas fa-shield-alt"></i>
        You'll be redirected to Paystack's secure page to enter your card details (Visa, Mastercard, or bank transfer).
    </div>

    <button type="submit" class="stk-btn-checkout" id="cardSubmitBtn">
        <i class="fas fa-credit-card"></i> Pay with Card
    </button>
</form>
        </div>
    </div>
</div>

<button class="ai-bubble" onclick="toggleAIPanel()" aria-label="AI Assistant" title="Ask SmartFarm AI"><i class="fas fa-robot"></i></button>
<div class="ai-panel" id="aiPanel"><div class="ai-panel-header"><h4><i class="fas fa-robot"></i> SmartFarm Assistant</h4><button class="close" onclick="toggleAIPanel()">✕</button></div><div class="ai-panel-body" id="aiPanelBody"><div class="ai-msg bot">👋 Hi! I'm SmartFarm Assistant.</div><div class="ai-msg soon">🚧 Full AI chat is coming soon!</div></div><form class="ai-panel-footer" onsubmit="sendAIMessage(event)"><input type="text" id="aiInput" placeholder="Ask me anything..." autocomplete="off"><button type="submit"><i class="fas fa-paper-plane"></i></button></form></div>

<script>
/* ============================================================
   GLOBAL HELPERS
   ============================================================ */
function escapeHtml(text) { const div = document.createElement('div'); div.textContent = text || ''; return div.innerHTML; }
function formatDate(dateString) { const d = new Date(dateString); return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) + ' ' + d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }); }
function getStatusLabel(status) { const labels = {pending_payment:'⏳ Pending Payment',payment_held:'🔒 In Escrow',confirmed:'✅ Verified',dispatched:'🚚 In Transit',completed:'💰 Complete',refund_requested:'🔴 Disputed',refunded:'↩️ Refunded'}; return labels[status] || status; }
function getSellerStatusLabel(status) { const labels = {pending_payment:'⏳ Awaiting Payment',payment_held:'🔒 In Escrow',confirmed:'✅ Ready',dispatched:'🚚 In Transit',completed:'💰 Paid',refund_requested:'🔴 Disputed',refunded:'↩️ Refunded'}; return labels[status] || status; }
function getStatusClass(status) { const c = {pending_payment:'warning',payment_held:'warning',confirmed:'info',dispatched:'info',completed:'success',refund_requested:'danger',refunded:'danger'}; return c[status] || 'warning'; }
function getCurrentConversationId() { const m = window.location.href.match(/conversation=(\d+)/); return m ? parseInt(m[1]) : null; }
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('open'); }
function copyCode(code) { navigator.clipboard.writeText(code).then(()=>showToast('📋 Copied', 'Code '+code+' copied to clipboard')).catch(()=>alert('Copy failed: '+code)); }
document.addEventListener('click', function(e) { const sidebar = document.getElementById('sidebar'); const toggle = document.querySelector('.menu-toggle'); if (window.innerWidth <= 1024 && sidebar && !sidebar.contains(e.target) && !toggle?.contains(e.target)) sidebar.classList.remove('open'); });

document.querySelectorAll('.stat-number[data-count]').forEach(el => { const target = parseInt(el.getAttribute('data-count')) || 0; if (target === 0) { el.textContent = '0'; return; } let current = 0; const step = Math.max(1, Math.ceil(target / 30)); const timer = setInterval(() => { current += step; if (current >= target) { current = target; clearInterval(timer); } el.textContent = current.toLocaleString(); }, 30); });

let testimonialIndex = 0;
const testimonialsTrack = document.getElementById('testimonialsTrack');
const testimonialDots = document.querySelectorAll('.testimonial-dots .dot');
function goToTestimonial(i) { if (!testimonialsTrack) return; testimonialIndex = i; testimonialsTrack.style.transform = 'translateX(-' + (i * 100) + '%)'; testimonialDots.forEach((d, idx) => d.classList.toggle('active', idx === i)); }
if (testimonialsTrack && testimonialDots.length > 1) setInterval(() => { testimonialIndex = (testimonialIndex + 1) % testimonialDots.length; goToTestimonial(testimonialIndex); }, 6000);

function showComingSoon(name) { showToast('🚧 Coming Soon', name + ' is under development!'); }
function showToast(title, message) { const toast = document.getElementById('toastNotification'); const titleEl = document.getElementById('toastTitle'); const msgEl = document.getElementById('toastMsg'); if (!toast || !titleEl || !msgEl) return; titleEl.textContent = title; msgEl.textContent = message; toast.style.display = 'block'; clearTimeout(toast._hideTimeout); toast._hideTimeout = setTimeout(() => { toast.style.display = 'none'; }, 5000); }
function closeToast() { const t = document.getElementById('toastNotification'); if (t) { t.style.display = 'none'; clearTimeout(t._hideTimeout); } }

/* ============================================================
   SLIDE-UP SHOUTOUT POPUP — dismiss / auto-hide
   ============================================================ */
function hideShoutoutPopup(persist) {
    var popup = document.getElementById('shoutoutPopup');
    if (!popup) return;
    popup.classList.remove('show');
    popup.classList.add('hide');
    if (window._shoutoutAutoHide) {
        clearTimeout(window._shoutoutAutoHide);
        window._shoutoutAutoHide = null;
    }
    if (persist) {
        var key = 'sf_shoutout_dismissed_'
                + <?= json_encode((string)($shoutoutData['created_at'] ?? '')) ?>
                + '_'
                + <?= json_encode((string)($shoutoutData['user_id'] ?? '')) ?>;
        try { localStorage.setItem(key, '1'); } catch (e) {}
    }
    setTimeout(function () { popup.remove(); }, 700);
}

function dismissShoutoutPopup() {
    hideShoutoutPopup(true);
}

/* ============================================================
   NOTIFICATIONS
   ============================================================ */
function toggleNotifications(e) { if (e) e.stopPropagation(); document.getElementById('notifDropdown').classList.toggle('show'); }
function markNotificationRead(id) { fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=mark_read&notif_id='+id+'&csrf_token=<?=$csrf_token?>'}).then(() => { const item = document.querySelector('.notif-dropdown-item[data-id="' + id + '"]'); if (item) item.classList.remove('unread'); updateBadgeCountFromServer(); }).catch(() => {}); }
function markAllRead(e) { if (e) e.preventDefault(); fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:'action=mark_all_read&csrf_token=<?=$csrf_token?>'}).then(r => r.json()).then(d => { if (d.success) { document.querySelectorAll('.notif-dropdown-item').forEach(i => i.classList.remove('unread')); const m = document.querySelector('.mark-all-read'); if (m) m.style.display = 'none'; updateBadgeCountFromServer(); } }).catch(() => {}); }
function updateBadgeCountFromServer() { fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=get_notifications&csrf_token=<?=$csrf_token?>'}).then(r => r.json()).then(d => updateBadgeCounts(d.unread_count || 0, d.unread_messages || 0)).catch(() => {}); }
function updateBadgeCounts(unreadCount, unreadMessages) { const badge = document.getElementById('notifBadge'); if (!badge) return; const total = parseInt(unreadCount || 0) + parseInt(unreadMessages || 0); const prevTotal = parseInt(badge.textContent) || 0; if (total > 0) { badge.style.display = 'flex'; badge.textContent = total; if (total > prevTotal && prevTotal >= 0) { badge.style.animation = 'none'; void badge.offsetWidth; badge.style.animation = 'pulse-badge 1s ease-in-out 3'; } } else { badge.style.display = 'none'; badge.textContent = ''; } }
document.addEventListener('click', function(e) { const d = document.getElementById('notifDropdown'); const b = document.querySelector('.notif-btn'); if (d && !d.contains(e.target) && !b?.contains(e.target)) d.classList.remove('show'); });

/* ============================================================
   CART
   ============================================================ */
function addToCart(productId, btn) {
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Adding…';
    fetch('dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: 'action=add_to_cart&product_id=' + productId + '&quantity=1&csrf_token=<?=$csrf_token?>'
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        if (d.ok) {
            btn.classList.add('in-cart');
            btn.innerHTML = '<i class="fas fa-check"></i> In Cart';
            showToast('🛒 Added to cart', 'Open the cart to checkout all items at once.');
            renderCartItems(d.items || []);
        } else {
            btn.innerHTML = orig;
            showToast('❌', d.error || 'Could not add to cart.');
        }
    })
    .catch(() => { btn.disabled = false; btn.innerHTML = orig; showToast('❌', 'Network error.'); });
}

function renderCartItems(items) {
    const body = document.getElementById('cartBody');
    if (!body) return;
    body.replaceChildren();

    items.forEach(function (item) {
        const row = document.createElement('div');
        row.className = 'cart-item';
        row.dataset.cartId = item.id;
        row.dataset.price = item.price;
        row.dataset.stock = item.stock;

        if (item.image_path) {
            const image = document.createElement('img');
            image.src = item.image_path;
            image.alt = '';
            row.appendChild(image);
        } else {
            const placeholder = document.createElement('div');
            placeholder.className = 'no-img';
            placeholder.innerHTML = '<i class="fas fa-image"></i>';
            row.appendChild(placeholder);
        }

        const info = document.createElement('div');
        info.className = 'cart-item-info';
        const name = document.createElement('div');
        name.className = 'ci-name';
        name.textContent = item.name;
        const seller = document.createElement('div');
        seller.className = 'ci-seller';
        seller.textContent = item.seller_name + ' · ' + item.unit;
        const price = document.createElement('div');
        price.className = 'ci-price';
        price.textContent = 'KES ' + Number(item.price).toLocaleString() + ' / ' + item.unit;
        info.append(name, seller, price);
        row.appendChild(info);

        const quantity = document.createElement('div');
        quantity.className = 'cart-qty';
        const decrement = document.createElement('button');
        decrement.type = 'button';
        decrement.textContent = '−';
        decrement.addEventListener('click', function () { changeCartQty(item.id, -1); });
        const input = document.createElement('input');
        input.type = 'number';
        input.className = 'cart-qty-input';
        input.id = 'qty_' + item.id;
        input.value = item.quantity;
        input.min = '0';
        input.step = '1';
        input.max = item.stock;
        input.addEventListener('change', function () { setCartQty(item.id, input.value); });
        const increment = document.createElement('button');
        increment.type = 'button';
        increment.textContent = '+';
        increment.addEventListener('click', function () { changeCartQty(item.id, 1); });
        quantity.append(decrement, input, increment);
        row.appendChild(quantity);

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'cart-remove';
        remove.title = 'Remove';
        remove.innerHTML = '<i class="fas fa-trash"></i>';
        remove.addEventListener('click', function () { removeCartItem(item.id); });
        row.appendChild(remove);
        body.appendChild(row);
    });

    recalcCartUI();
}

function updateCartFab(count) {
    const fab = document.getElementById('cartFab');
    const fabBadge = document.getElementById('cartFabBadge');
    const topBadge = document.getElementById('topCartBadge');
    const titleCount = document.getElementById('cartTitleCount');
    if (fab && fabBadge) {
        if (count > 0) { fab.style.display = 'flex'; fabBadge.textContent = count; }
        else { fab.style.display = 'none'; }
    }
    if (topBadge) {
        if (count > 0) { topBadge.style.display = 'flex'; topBadge.textContent = count; }
        else { topBadge.style.display = 'none'; }
    }
    if (titleCount) titleCount.textContent = '(' + count + ' item' + (count === 1 ? '' : 's') + ')';
}

function openCart() { const m = document.getElementById('cartModal'); if (m) { m.classList.add('show'); recalcCartUI(); } }
function closeCart() { const m = document.getElementById('cartModal'); if (m) m.classList.remove('show'); }

function setCartMethod(method) {
    const mpesaOn = method === 'mpesa';
    const action = document.getElementById('cartAction');
    const mpesaFields = document.getElementById('cartMpesaFields');
    const phone = document.getElementById('cartPhone');
    if (!action || !mpesaFields || !phone) return;

    action.value = mpesaOn ? 'initiate_cart_stk_payment' : 'initiate_cart_card_payment';
    mpesaFields.style.display = mpesaOn ? '' : 'none';
    phone.required = mpesaOn;

    ['mpesa', 'card'].forEach(function (name) {
        const selected = name === method;
        const tab = document.getElementById('cartTab-' + name);
        if (!tab) return;
        tab.style.background = selected ? '#059669' : '#fff';
        tab.style.color = selected ? '#fff' : '#374151';
        tab.style.border = selected ? '1px solid #059669' : '1px solid #E5E7EB';
        tab.style.fontWeight = selected ? '700' : '600';
    });
}

async function submitCartCheckout(event) {
    event.preventDefault();
    const form = event.target;
    const button = document.getElementById('cartPayBtn');
    const loader = document.getElementById('cartStkLoading');
    
    // Get action to see if it's M-Pesa or Card
    const action = document.getElementById('cartAction').value;
    if (action === 'initiate_cart_card_payment') {
        // Let the existing card logic run (if you have one)
        button.disabled = true;
        button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
        form.submit(); // Bypass AJAX for card to keep it simple
        return false;
    }

    // M-Pesa Flow
    const phone = document.getElementById('cartPhone').value.trim();
    const total = <?= $cartTotal ?>; // From PHP

    button.disabled = true;
    button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Initiating...';
    if (loader) loader.classList.add('show');

    try {
        const response = await fetch('dashboard.php', {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        
        const data = await response.json();
        
        if (loader) loader.classList.remove('show');
        
        if (data.ok) {
            startPaymentPolling('cart', data.checkout_request_id, phone, total);
        } else {
            throw new Error(data.error || 'Could not start checkout.');
        }
    } catch (error) {
        if (loader) loader.classList.remove('show');
        button.disabled = false;
        button.innerHTML = '<i class="fas fa-lock"></i> Try Again';
        showToast('❌ Error', error.message || 'Checkout failed. Please try again.');
    }
    return false;
}

function changeCartQty(cartId, delta) {
    const input = document.getElementById('qty_' + cartId);
    if (!input) return;
    let v = parseFloat(input.value) || 0;
    setCartQty(cartId, Math.max(0, v + delta));
}

function setCartQty(cartId, qty) {
    qty = Math.max(0, parseFloat(qty) || 0);
    fetch('dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: 'action=update_cart_item&cart_id=' + cartId + '&quantity=' + qty + '&csrf_token=<?=$csrf_token?>'
    })
    .then(r => r.json())
    .then(d => {
        if (qty <= 0) {
            const item = document.querySelector('.cart-item[data-cart-id="' + cartId + '"]');
            if (item) item.remove();
        } else {
            const input = document.getElementById('qty_' + cartId);
            if (input) input.value = qty;
        }
        recalcCartUI();
    })
    .catch(() => showToast('❌', 'Network error.'));
}

function removeCartItem(cartId) {
    fetch('dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: 'action=remove_cart_item&cart_id=' + cartId + '&csrf_token=<?=$csrf_token?>'
    })
    .then(r => r.json())
    .then(d => {
        if (d.ok) {
            const item = document.querySelector('.cart-item[data-cart-id="' + cartId + '"]');
            if (item) item.remove();
            recalcCartUI();
        }
    });
}

function calculateServiceFeeClient(amount) {
    // TESTING BYPASS: Make service fee 0 for amounts between 0 and 100
    if (amount >= 0 && amount <= 100) {
        return 0;
    }

    const fees = [
        [0,999,97],[1000,9999,185],[10000,19999,360],[20000,29999,712],[30000,39999,1412],
        [40000,49999,2746],[50000,59999,4800],[60000,69999,5600],[70000,79999,7970],[80000,89999,9986],
        [90000,99999,12659],[100000,124999,15850],[125000,149999,18010],[150000,199999,20063],[200000,274999,22948],
        [275000,349999,25070],[350000,499999,27289],[500000,749999,29399],[750000,999999,32021],[1000000,4999999,33329],
        [5000000,19999999,35698],[20000000,99999999,38030],[100000000,Number.MAX_SAFE_INTEGER,41000]
    ];
    let fee = 41000;
    for (let f of fees) { if (amount >= f[0] && amount <= f[1]) { fee = f[2]; break; } }
    return fee;
}

function recalcCartUI() {
    const items = document.querySelectorAll('.cart-item');
    let subtotal = 0, totalFee = 0, count = 0;

    items.forEach(it => {
        const price = parseFloat(it.dataset.price) || 0;
        const qty = parseFloat(it.querySelector('.cart-qty-input')?.value) || 0;
        const lineTotal = price * qty;

        let lineFee = 0;
        if (lineTotal > 0) {
            lineFee = calculateServiceFeeClient(lineTotal);
        }

        subtotal += lineTotal;
        totalFee += lineFee;
        count++;
    });

    const total = subtotal + totalFee;

    const $ = id => document.getElementById(id);

    if ($('cartSubtotal')) $('cartSubtotal').textContent = 'KES ' + Math.round(subtotal).toLocaleString();
    if ($('cartFee')) $('cartFee').textContent = 'KES ' + Math.round(totalFee).toLocaleString();
    if ($('cartTotal')) $('cartTotal').textContent = 'KES ' + Math.round(total).toLocaleString();
    if ($('cartStkSubtotal')) $('cartStkSubtotal').textContent = 'KES ' + Math.round(subtotal).toLocaleString();
    if ($('cartStkFee')) $('cartStkFee').textContent = 'KES ' + Math.round(totalFee).toLocaleString();
    if ($('cartStkTotal')) $('cartStkTotal').textContent = 'KES ' + Math.round(total).toLocaleString();
    if ($('cartCheckoutTotal')) $('cartCheckoutTotal').textContent = 'KES ' + Math.round(total).toLocaleString();

    const summary = $('cartSummary');
    if (summary) summary.style.display = count === 0 ? 'none' : '';
    const checkoutBtn = $('cartCheckoutBtn');
    if (checkoutBtn) checkoutBtn.disabled = count === 0;

    if (count === 0) {
        const body = $('cartBody');
        if (body && !body.querySelector('.cart-empty')) {
            body.innerHTML = '<div class="cart-empty"><i class="fas fa-shopping-cart"></i><p>Your cart is empty.</p></div>';
        }
    }
    updateCartFab(count);
}

function openCartCheckout() {
    const items = document.querySelectorAll('.cart-item');
    if (!items.length) { showToast('🛒', 'Your cart is empty.'); return; }
    recalcCartUI();
    closeCart();
    const m = document.getElementById('cartCheckoutModal');
    if (m) m.classList.add('show');
}
function closeCartCheckout() { const m = document.getElementById('cartCheckoutModal'); if (m) m.classList.remove('show'); }

/* ============================================================
   SINGLE PRODUCT STK CHECKOUT
   ============================================================ */
let currentProductPrice = 0;
let currentProductUnit = 'unit';

function openStkModal(productId, productName, price, maxQty, unit, totalDisplay) {
    document.getElementById('stkProductId').value = productId;
    document.getElementById('stkProductName').textContent = productName;
    document.getElementById('stkQuantity').value = 1;
    document.getElementById('cardQuantity').value = 1;
    document.getElementById('stkQuantity').max = maxQty;
    document.getElementById('stkUnit').value = unit;
    currentProductPrice = price;
    currentProductUnit = unit;
    switchPaymentMethod(null);

    const userPhone = "<?=htmlspecialchars($userPhone)?>";
    if (userPhone) document.getElementById('stkPhone').value = userPhone;

    document.getElementById('stkFeedback').className = 'stk-feedback';
    document.getElementById('stkFeedback').textContent = '';
    document.getElementById('stkLoading').classList.remove('show');
    document.getElementById('stkSubmitBtn').disabled = false;
    document.getElementById('stkSubmitBtn').innerHTML = '<i class="fas fa-shield-alt"></i> Pay securely with M-Pesa';
    document.getElementById('phoneError').style.display = 'none';
    document.getElementById('stkPhone').parentElement.style.borderColor = '#E5E7EB';

    updateStkTotal();
    document.getElementById('stkCheckoutModal').classList.add('show');
}
function closeStkModal() {
    document.getElementById('stkCheckoutModal').classList.remove('show');
}

function switchPaymentMethod(method) {
    const isCard = method === 'card';
    const isMpesa = method === 'mpesa';
    const prompt = document.getElementById('paymentMethodPrompt');

    // Tab styling
    [['mpesa', isMpesa], ['card', isCard]].forEach(function (entry) {
        const tab = document.getElementById('tab-' + entry[0]);
        tab.style.color = entry[1] ? '#059669' : '#6B7280';
        tab.style.borderBottom = entry[1] ? '3px solid #059669' : '3px solid transparent';
        tab.style.fontWeight = entry[1] ? '700' : '600';
    });

    // Toggle forms
    document.getElementById('stkPurchaseForm').style.display   = isMpesa ? '' : 'none';
    document.getElementById('cardPurchaseForm').style.display  = isCard ? '' : 'none';
    if (prompt) prompt.style.display = isMpesa || isCard ? 'none' : '';

    // Sync product id + qty into the card form when switching
    if (isCard) {
        document.getElementById('cardProductId').value = document.getElementById('stkProductId').value;
        document.getElementById('cardQuantity').value  = document.getElementById('stkQuantity').value;
        document.getElementById('cardUnit').value      = document.getElementById('stkUnit').value;
        updateCardTotal();
    } else if (isMpesa) {
        document.getElementById('stkQuantity').value = document.getElementById('cardQuantity').value;
        updateStkTotal();
    }
}

function updateStkTotal() {
    const price = parseFloat(currentProductPrice) || 0;
    const qty   = parseFloat(document.getElementById('stkQuantity').value || 0);
    const sub   = price * qty;
    const fee   = calculateServiceFeeClient(sub); // <-- FIXED
    const total = sub + fee;
    document.getElementById('stkSubtotal').textContent = 'KES ' + sub.toLocaleString();
    document.getElementById('stkFee').textContent      = 'KES ' + fee.toLocaleString();
    document.getElementById('stkTotalMpesa').textContent = 'KES ' + total.toLocaleString();
    document.getElementById('stkTotal').textContent    = 'KES ' + total.toLocaleString();
}

// Mirror of updateStkTotal for the card tab
function updateCardTotal() {
    const price = parseFloat(currentProductPrice) || 0;
    const qty   = parseFloat(document.getElementById('cardQuantity').value || 0);
    const sub   = price * qty;
    const fee   = calculateServiceFeeClient(sub); // <-- FIXED
    const total = sub + fee;
    document.getElementById('cardSubtotal').textContent = 'KES ' + sub.toLocaleString();
    document.getElementById('cardFee').textContent      = 'KES ' + fee.toLocaleString();
    document.getElementById('cardTotal').textContent    = 'KES ' + total.toLocaleString();
}

async function submitCardCheckout(e) {
    e.preventDefault();
    const btn = document.getElementById('cardSubmitBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Redirecting to Paystack...';

    try {
        const form = e.target;
        const fd   = new FormData(form);
        const resp = await fetch('dashboard.php', {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const contentType = resp.headers.get('content-type') || '';
        if (contentType.includes('application/json')) {
            const result = await resp.json();
            if (result.ok && result.redirect) {
                window.location.href = result.redirect;
                return;
            }
            throw new Error(result.error || 'Could not start card checkout.');
        }

        const html = await resp.text();
        const responseDocument = new DOMParser().parseFromString(html, 'text/html');
        const error = responseDocument.querySelector('.msg-error');
        throw new Error(error ? error.textContent.trim() : 'Could not start card checkout.');
    } catch (err) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-credit-card"></i> Pay with Card';
        alert('Network error: ' + err.message);
    }
}

function validateSafaricom(input) {
    const phone = input.value.trim();
    const errorMsg = document.getElementById('phoneError');
    const btn = document.getElementById('stkSubmitBtn');
    const safRegex = /^(?:\+?254|0)?(7[0-9]{8}|1[0-9]{8})$/;
    if (phone.length > 0 && !safRegex.test(phone)) {
        input.parentElement.style.borderColor = '#DC2626';
        errorMsg.style.display = 'block';
        btn.disabled = true; btn.style.opacity = '0.5';
    } else {
        input.parentElement.style.borderColor = '#E5E7EB';
        errorMsg.style.display = 'none';
        btn.disabled = false; btn.style.opacity = '1';
    }
}

function submitStkCheckout(event) {
    event.preventDefault();
    const phoneInput = document.getElementById('stkPhone');
    const phone = phoneInput.value.trim();
    const feedback = document.getElementById('stkFeedback');
    const btn = document.getElementById('stkSubmitBtn');
    const loader = document.getElementById('stkLoading');
    const safRegex = /^(?:\+?254|0)?(7[0-9]{8}|1[0-9]{8})$/;

    if (!safRegex.test(phone)) {
        showToast('❌ Error', 'Invalid format. Enter a valid Safaricom number.');
        phoneInput.parentElement.style.borderColor = '#DC2626';
        return;
    } else {
        phoneInput.parentElement.style.borderColor = '#E5E7EB';
    }

    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Initiating...';
    if (loader) loader.classList.add('show');
    
    // Calculate total for the UI panel
    const qty = parseFloat(document.getElementById('stkQuantity').value) || 1;
    const sub = currentProductPrice * qty;
    const fee = calculateServiceFeeClient(sub);
    const total = sub + fee;

    const formData = new FormData(event.target);
    fetch(window.location.href, { 
        method: 'POST', 
        body: formData, 
        headers: { 'X-Requested-With': 'XMLHttpRequest' } 
    })
    .then(r => r.json())
    .then(data => {
        if (loader) loader.classList.remove('show');
        if (data.ok) {
            // Start the polling magic
            startPaymentPolling('single', data.checkout_request_id, phone, total);
        } else {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-shield-alt"></i> Try Again';
            showToast('❌ Error', data.error || 'Failed to initiate payment.');
        }
    })
    .catch(() => {
        if (loader) loader.classList.remove('show');
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-shield-alt"></i> Try Again';
        showToast('❌ Error', 'Network error. Please try again.');
    });
}

/* ============================================================
   POLLING
   ============================================================ */
let lastCheckTime = '<?=date('Y-m-d H:i:s')?>';
let isPolling = false;
function checkForUpdates() {
    if (isPolling) return;
    isPolling = true;
    <?php if($isLoggedIn): ?>
    fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:'action=get_latest_updates&last_check=' + encodeURIComponent(lastCheckTime) + '&csrf_token=<?=$csrf_token?>'})
    .then(r => r.json()).then(data => {
        if (data.success) {
            lastCheckTime = data.timestamp;
            if (data.notifications?.length > 0) data.notifications.forEach(n => { showToast(n.title, n.message); addNotificationToDropdown(n); });
            if (data.messages?.length > 0) data.messages.forEach(m => { showToast('💬 ' + m.sender_name, m.message); updateConversationList(m); const cid = getCurrentConversationId(); if (cid && cid == m.conversation_id) addMessageToChat(m); });
            if (data.driver_messages?.length > 0) data.driver_messages.forEach(m => { showToast('📢 Dispatch', m.message); addDriverMessageToChat(m); });
            if (data.order_chats?.length > 0) data.order_chats.forEach(m => {
                const ocId = new URLSearchParams(location.search).get('order_chat');
                if (ocId && Number(ocId) === Number(m.order_id)) {
                    const box = document.getElementById('orderChatBox');
                    if (box) { const div = document.createElement('div'); div.className = 'oc-message ' + m.sender_role; div.innerHTML = '<div class="oc-avatar">' + escapeHtml((m.sender_name||'U')[0].toUpperCase()) + '</div><div class="oc-bubble"><strong>' + escapeHtml(m.sender_name) + '</strong>' + escapeHtml(m.message).replace(/\n/g,'<br>') + '<span class="oc-time">' + formatDate(m.created_at) + '</span></div>'; box.appendChild(div); box.scrollTop = box.scrollHeight; }
                } else { showToast('💬 ' + m.sender_name, m.message); }
            });
            if (data.orders?.length > 0) data.orders.forEach(o => { updateOrderStatus(o); if (o.status !== 'pending_payment') showToast('📦 Order Update', 'Order #' + o.order_id + ' is now ' + getStatusLabel(o.status)); });
            updateBadgeCounts(data.unread_count, data.unread_messages);

            if (data.notifications?.some(n => ['delivery_note_ready','receipt_ready','driver_en_route','funds_released','cancel_approved','cancel_rejected','payment_success'].includes(n.type))) setTimeout(() => location.reload(), 1500);
        }
        isPolling = false;
    }).catch(() => { isPolling = false; });
    <?php else: ?> isPolling = false; <?php endif; ?>
}
<?php if($isLoggedIn): ?>
setInterval(checkForUpdates, 5000);
setInterval(() => { const el = document.getElementById('lastUpdated'); if (el) el.textContent = '· ' + new Date().toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'}); }, 60000);
<?php endif; ?>

function addNotificationToDropdown(n) { const body = document.getElementById('notifDropdownBody'); if (!body) return; const empty = body.querySelector('.notif-dropdown-empty'); if (empty) empty.remove(); const item = document.createElement('div'); item.className = 'notif-dropdown-item unread'; item.dataset.id = n.id; item.onclick = () => markNotificationRead(n.id); item.innerHTML = '<div class="notif-title">' + escapeHtml(n.title) + '</div><div class="notif-message">' + escapeHtml(n.message).replace(/\n/g, '<br>') + '</div><span class="notif-time">' + formatDate(n.created_at) + '</span>'; body.insertBefore(item, body.firstChild); }
function updateConversationList(msg) { const convList = document.getElementById('conversationList'); if (!convList) return; const convItem = convList.querySelector('[data-conv-id="' + msg.conversation_id + '"]'); if (convItem) { const lastMsgEl = document.getElementById('lastMsg_' + msg.conversation_id); if (lastMsgEl) lastMsgEl.textContent = msg.sender_name + ': ' + msg.message; let unreadEl = document.getElementById('unread_' + msg.conversation_id); if (unreadEl) unreadEl.textContent = (parseInt(unreadEl.textContent) || 0) + 1; convItem.classList.add('unread'); } }
function addMessageToChat(msg) { const cm = document.getElementById('chatMessages'); if (!cm) return; const empty = cm.querySelector('div[style*="text-align:center"]'); if (empty) empty.remove(); const isSent = msg.sender_id == <?=$userId ?? 0?>; const div = document.createElement('div'); div.className = 'chat-message ' + (isSent ? 'sent' : 'received'); div.innerHTML = '<div class="bubble">' + escapeHtml(msg.message).replace(/\n/g, '<br>') + '</div><span class="msg-time">' + formatDate(msg.created_at) + ' · ' + escapeHtml(msg.sender_name) + '</span>'; cm.appendChild(div); cm.scrollTop = cm.scrollHeight; }
function addDriverMessageToChat(msg) { const box = document.getElementById('driverChatBox'); if (!box) return; const empty = box.querySelector('div[style*="text-align:center"]'); if (empty) empty.remove(); const div = document.createElement('div'); div.className = 'dv-bubble them'; div.innerHTML = escapeHtml(msg.message).replace(/\n/g, '<br>') + '<span class="dv-bubble-time">' + formatDate(msg.created_at) + ' · Dispatch</span>'; box.appendChild(div); box.scrollTop = box.scrollHeight; }
function updateOrderStatus(order) { [['#salesTable', getSellerStatusLabel], ['#ordersTable', getStatusLabel]].forEach(([sel, fn]) => { const row = document.querySelector(sel + ' tbody tr[data-order-id="' + order.id + '"]'); if (row) { const cell = row.querySelector('td:nth-child(6)'); if (cell) cell.innerHTML = '<span class="badge badge-' + getStatusClass(order.status) + '">' + fn(order.status) + '</span>'; row.dataset.status = order.status; } }); }

/* ============================================================
   CHAT
   ============================================================ */
function scrollChatToBottom() { const c = document.getElementById('chatMessages'); if (c) c.scrollTop = c.scrollHeight; }
function sendChatMessage(event, conversationId) { event.preventDefault(); const form = document.getElementById('chatForm'); const input = document.getElementById('chatMessageInput'); const message = input.value.trim(); if (message.length < 3) { alert('Message must be at least 3 characters.'); return false; } const btn = form.querySelector('button[type="submit"]'); const orig = btn.innerHTML; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; btn.disabled = true; input.disabled = true; fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=send_message&conversation_id=' + conversationId + '&message=' + encodeURIComponent(message) + '&csrf_token=<?=$csrf_token?>'}).then(() => { const cm = document.getElementById('chatMessages'); const div = document.createElement('div'); div.className = 'chat-message sent'; div.innerHTML = '<div class="bubble">' + escapeHtml(message).replace(/\n/g, '<br>') + '</div><span class="msg-time">Just now · You</span>'; cm.appendChild(div); cm.scrollTop = cm.scrollHeight; input.value = ''; btn.innerHTML = orig; btn.disabled = false; input.disabled = false; input.focus(); }).catch(() => { alert('Failed to send message.'); btn.innerHTML = orig; btn.disabled = false; input.disabled = false; }); return false; }
function sendOrderChatMessage(e, orderId) { e.preventDefault(); const ta = document.getElementById('orderChatInput'); const msg = ta.value.trim(); if (msg.length < 2) return false; const box = document.getElementById('orderChatBox'); const div = document.createElement('div'); div.className = 'oc-message mine'; div.innerHTML = '<div class="oc-avatar"><?=strtoupper(substr($userName,0,1))?></div><div class="oc-bubble"><strong>You</strong>' + escapeHtml(msg).replace(/\n/g, '<br>') + '<span class="oc-time">Just now</span></div>'; box.appendChild(div); box.scrollTop = box.scrollHeight; ta.value = ''; fetch('dashboard.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body: 'action=send_order_message&order_id=' + orderId + '&message=' + encodeURIComponent(msg) + '&csrf_token=<?=$csrf_token?>' }).catch(() => alert('Send failed')); return false; }

/* ============================================================
   MODALS AND FORM HELPERS
   ============================================================ */
function showDisputeModal() { document.getElementById('disputeModal').style.display = 'flex'; }
function closeDisputeModal() { document.getElementById('disputeModal').style.display = 'none'; }
function showDataRemovalModal() { document.getElementById('dataRemovalModal').style.display = 'flex'; }
function closeDataRemovalModal() { document.getElementById('dataRemovalModal').style.display = 'none'; }
function showAccountDeletionModal() { document.getElementById('accountDeletionModal').style.display = 'flex'; }
function closeAccountDeletionModal() { document.getElementById('accountDeletionModal').style.display = 'none'; }
function showCustomerCareModal() { document.getElementById('customerCareModal').style.display = 'flex'; }
function showDriverExpense() { document.getElementById('driverExpenseModal').style.display = 'flex'; }
function closeDriverExpense() { document.getElementById('driverExpenseModal').style.display = 'none'; }
function showDriverDisputeModal() { document.getElementById('driverDisputeModal').style.display = 'flex'; }
function closeEM() { const m = document.getElementById('epm'); if (m) m.style.display = 'none'; }
function showAPM() { document.getElementById('add-product')?.scrollIntoView({behavior:'smooth'}); }

function dispatchOrder(form, orderId) { if (!confirm('Dispatch this order?')) return false; const btn = form.querySelector('button[type="submit"]'); btn.disabled = true; fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=dispatch_product&order_id=' + orderId + '&csrf_token=<?=$csrf_token?>'}).then(() => location.reload()).catch(() => { alert('Failed.'); btn.disabled = false; }); return false; }
function confirmReceipt(form, orderId) { if (!confirm('Release funds to the seller? This cannot be undone.')) return false; const btn = form.querySelector('button[type="submit"]'); btn.disabled = true; fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=confirm_receipt&order_id=' + orderId + '&csrf_token=<?=$csrf_token?>'}).then(() => location.reload()).catch(() => { alert('Failed.'); btn.disabled = false; }); return false; }
function requestRefund(form, orderId) { if (!confirm('Request a refund?')) return false; const btn = form.querySelector('button[type="submit"]'); btn.disabled = true; fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=request_refund&order_id=' + orderId + '&csrf_token=<?=$csrf_token?>'}).then(() => location.reload()).catch(() => { alert('Failed.'); btn.disabled = false; }); return false; }

function requestRefund(form, orderId) {
    let reason = prompt("Please enter the reason for requesting a refund:");
    if (reason === null || reason.trim() === "") {
        alert("Refund cancelled. A reason is required.");
        return false;
    }
    
    // Create a hidden input to send the reason to PHP
    let input = document.createElement("input");
    input.type = "hidden";
    input.name = "dispute_reason"; // Matches the PHP handler
    input.value = reason;
    form.appendChild(input);
    
    return true; // Proceed with form submission
}

/* ============================================================
   PRODUCTS
   ============================================================ */
function editProduct(id, name, price, qty, desc, imagePath) {
    document.getElementById('editProductId').value = id;
    document.getElementById('editProductName').value = name;
    document.getElementById('editProductPrice').value = price;
    document.getElementById('editProductQty').value = qty;
    document.getElementById('editProductDesc').value = desc || '';
    const wrap = document.getElementById('editCurrentImageWrap');
    wrap.innerHTML = '';
    if (imagePath) {
        wrap.innerHTML = '<div style="display:flex;align-items:center;gap:.5rem"><img src="' + escapeHtml(imagePath) + '" alt="" style="width:60px;height:60px;object-fit:cover;border-radius:10px;border:1px solid #E8ECEA"><span style="font-size:.7rem;color:#6B9080">Current photo — choose a new one below to replace</span></div>';
    }
    document.getElementById('editImagePreview').innerHTML = '';
    document.getElementById('editImageInput').value = '';
    document.getElementById('epm').style.display = 'flex';
}

/* ★ PHOTO UPLOAD previews */
(function(){
    const input = document.getElementById('productImageInput');
    const preview = document.getElementById('productImagePreview');
    if (!input || !preview) return;
    input.addEventListener('change', function() {
        preview.innerHTML = '';
        const file = this.files[0];
        if (!file) return;
        if (file.size > 5 * 1024 * 1024) { preview.innerHTML = '<small style="color:#DC2626">⚠️ Image exceeds 5 MB.</small>'; this.value = ''; return; }
        if (!file.type.startsWith('image/')) { preview.innerHTML = '<small style="color:#DC2626">⚠️ Not an image file.</small>'; this.value = ''; return; }
        const url = URL.createObjectURL(file);
        const wrap = document.createElement('div');
        wrap.className = 'preview-thumb';
        wrap.innerHTML = '<img src="' + url + '" alt="preview"><button type="button" class="preview-remove" title="Remove">✕</button>';
        wrap.querySelector('.preview-remove').addEventListener('click', () => { preview.innerHTML = ''; input.value = ''; });
        preview.appendChild(wrap);
        const meta = document.createElement('div');
        meta.className = 'preview-meta';
        meta.textContent = file.name + ' · ' + Math.round(file.size/1024) + ' KB';
        preview.appendChild(meta);
    });
})();

(function(){
    const input = document.getElementById('editImageInput');
    const preview = document.getElementById('editImagePreview');
    if (!input || !preview) return;
    input.addEventListener('change', function() {
        preview.innerHTML = '';
        const file = this.files[0];
        if (!file) return;
        if (file.size > 5 * 1024 * 1024) { preview.innerHTML = '<small style="color:#DC2626">⚠️ Image exceeds 5 MB.</small>'; this.value = ''; return; }
        if (!file.type.startsWith('image/')) { preview.innerHTML = '<small style="color:#DC2626">⚠️ Not an image file.</small>'; this.value = ''; return; }
        const url = URL.createObjectURL(file);
        const wrap = document.createElement('div');
        wrap.className = 'preview-thumb';
        wrap.innerHTML = '<img src="' + url + '" alt="preview"><button type="button" class="preview-remove" title="Remove">✕</button>';
        wrap.querySelector('.preview-remove').addEventListener('click', () => { preview.innerHTML = ''; input.value = ''; });
        preview.appendChild(wrap);
        const meta = document.createElement('div');
        meta.className = 'preview-meta';
        meta.textContent = file.name + ' · ' + Math.round(file.size/1024) + ' KB';
        preview.appendChild(meta);
    });
})();

/* Product filter */
let searchTimeout;
function handleSearch() { clearTimeout(searchTimeout); const q = document.getElementById('sf')?.value?.trim().toLowerCase(); if (!q || q.length < 2) { filterProducts(); return; } searchTimeout = setTimeout(() => { filterProducts(); }, 300); }
function filterProducts() { const c = document.getElementById('cf')?.value || 'all'; const l = document.getElementById('lf')?.value || 'all'; const s = (document.getElementById('sf')?.value || '').toLowerCase(); document.querySelectorAll('.product-card').forEach(card => { const n = card.getAttribute('data-name') || ''; const se = card.getAttribute('data-seller') || ''; const ca = card.getAttribute('data-category') || ''; const lo = card.getAttribute('data-location') || ''; card.style.display = (c === 'all' || ca === c) && (l === 'all' || lo.includes(l.toLowerCase())) && (!s || n.includes(s) || se.includes(s)) ? '' : 'none'; }); }

/* ============================================================
   ARTICLES
   ============================================================ */
function viewDashboardArticle(articleId) { const modal = document.getElementById('articleViewModal'); const content = document.getElementById('articleViewContent'); if (!modal || !content) return; content.innerHTML = '<div style="text-align:center;padding:2rem"><i class="fas fa-spinner fa-spin" style="font-size:2rem;color:#2D6A4F"></i></div>'; modal.style.display = 'flex'; fetch('get_article.php?type=article&id=' + encodeURIComponent(articleId) + '&format=json').then(r => r.json()).then(a => { if (a.error) { content.innerHTML = '<div style="text-align:center;padding:2rem"><h2 style="color:#EF476F">Error</h2><p>' + a.error + '</p></div>'; return; } content.innerHTML = '<div><span class="badge badge-info">' + a.category + '</span><h2 style="font-size:1.3rem;margin:.5rem 0;color:#1B4332">' + escapeHtml(a.title) + '</h2><p style="font-size:.8rem;color:#6B9080;margin:0">By ' + escapeHtml(a.author) + ' · ' + a.date + '</p><div style="background:#F8FAF9;padding:1.5rem;border-radius:12px;line-height:1.9;max-height:55vh;overflow-y:auto;font-size:.9rem;margin-top:1rem">' + a.content + '</div></div>'; }).catch(() => { content.innerHTML = '<div style="text-align:center;padding:2rem"><h2 style="color:#EF476F">Error</h2></div>'; }); }
function closeArticleModal() { document.getElementById('articleViewModal').style.display = 'none'; }
const allArticlesCache = <?=json_encode(array_map(function($a){ return ['id'=>(int)$a['numeric_id'],'title'=>$a['title'],'excerpt'=>$a['excerpt']??'','category'=>$a['category']??'general','views'=>(int)($a['views_count']??0),'date'=>$a['date']??'','emoji'=>$a['emoji']??'📚']; }, $allArticles ?? []))?>;
function openAllArticles() { const modal = document.getElementById('allArticlesModal'); if (!modal) return; modal.style.display = 'flex'; renderAllArticles(allArticlesCache); }
function renderAllArticles(articles) { const grid = document.getElementById('allArticlesGrid'); if (!grid) return; if (!articles || articles.length === 0) { grid.innerHTML = '<div style="text-align:center;padding:3rem;color:#6B9080"><i class="fas fa-inbox" style="font-size:3rem;opacity:.3"></i><p>No articles found.</p></div>'; return; } grid.innerHTML = '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:1rem;padding:.4rem;">' + articles.map(a => `<div class="product-card" style="border-left:4px solid #52B788;cursor:pointer;" onclick="viewDashboardArticleFromModal(${a.id})"><div style="display:flex;align-items:start;gap:.5rem;margin-bottom:.5rem"><span style="font-size:2rem">${a.emoji}</span><div style="flex:1;min-width:0"><strong style="font-size:.85rem;display:block;margin-bottom:.2rem;">${escapeHtml(a.title)}</strong><span class="badge badge-info" style="font-size:.6rem">${(a.category||'general').charAt(0).toUpperCase()+(a.category||'general').slice(1)}</span></div></div><p style="font-size:.75rem;color:#6B9080;">${escapeHtml(a.excerpt||'')}</p><div style="display:flex;justify-content:space-between;align-items:center;font-size:.7rem;color:#6B9080;margin-top:.5rem"><span><i class="fas fa-calendar"></i> ${escapeHtml(a.date||'')}</span><span><i class="fas fa-eye"></i> ${Number(a.views||0).toLocaleString()}</span></div></div>`).join('') + '</div>'; }
function filterAllArticles() { const q = (document.getElementById('allArticlesSearch')?.value || '').toLowerCase().trim(); if (!q) { renderAllArticles(allArticlesCache); return; } const filtered = allArticlesCache.filter(a => (a.title || '').toLowerCase().includes(q) || (a.excerpt || '').toLowerCase().includes(q)); renderAllArticles(filtered); }
function closeAllArticles() { const m = document.getElementById('allArticlesModal'); if (m) m.style.display = 'none'; }
function viewDashboardArticleFromModal(id) { closeAllArticles(); viewDashboardArticle(id); }

/* ============================================================
   AI PANEL
   ============================================================ */
function toggleAIPanel() { document.getElementById('aiPanel').classList.toggle('show'); }
function sendAIMessage(event) { event.preventDefault(); const input = document.getElementById('aiInput'); const body = document.getElementById('aiPanelBody'); const msg = input.value.trim(); if (!msg) return; const userDiv = document.createElement('div'); userDiv.className = 'ai-msg user'; userDiv.textContent = msg; body.appendChild(userDiv); input.value = ''; body.scrollTop = body.scrollHeight; setTimeout(() => { const botDiv = document.createElement('div'); botDiv.className = 'ai-msg soon'; botDiv.textContent = '🚧 AI responses are coming soon!'; body.appendChild(botDiv); body.scrollTop = body.scrollHeight; }, 600); }

/* ============================================================
   GLOBAL KEYBOARD / INIT
   ============================================================ */
document.addEventListener('keydown', function(e) { if (e.target.matches('input, textarea, select')) return; if (e.key === 'Escape') { document.querySelectorAll('.modal').forEach(m => m.style.display = 'none'); document.getElementById('aiPanel')?.classList.remove('show'); document.getElementById('stkCheckoutModal')?.classList.remove('show'); document.getElementById('cartModal')?.classList.remove('show'); document.getElementById('cartCheckoutModal')?.classList.remove('show'); } });
document.addEventListener('DOMContentLoaded', function() { scrollChatToBottom(); });

/* CONDITION CHIPS */
document.addEventListener('click', function(e) { const c = e.target.closest('.cond-choice'); if (!c) return; e.preventDefault(); const group = c.parentElement; group.querySelectorAll('.cond-choice').forEach(x => x.classList.remove('selected')); c.classList.add('selected'); const r = c.querySelector('input[type="radio"]'); if (r) r.checked = true; });

/* ============================================================
   RATINGS
   ============================================================ */
const DIMENSIONS = { seller: ['Communication','Product accuracy','Packaging quality','Timeliness'], buyer: ['Communication','Payment promptness','Pickup coordination'], driver: ['Communication','Punctuality','Care of goods','Professionalism'] };
function openRatingModal(orderId, role, label) {
    document.getElementById('ratingOrderId').value = orderId;
    document.getElementById('ratingRole').value = role;
    document.getElementById('ratingTarget').textContent = label;
    document.getElementById('ratingStars').value = 0;
    document.getElementById('ratingComment').value = '';
    paintRatingStars(0);
    const container = document.getElementById('dimensionsContainer');
    const dims = DIMENSIONS[role] || [];
    container.innerHTML = dims.map(d => `<div class="form-group"><label>${d}</label><div class="dim-stars" data-dim="${d}" style="display:flex;gap:.3rem;font-size:1.6rem;cursor:pointer">${[1,2,3,4,5].map(v=>`<span data-v="${v}" data-dim="${d}" style="color:#CBD5D0">☆</span>`).join('')}</div></div>`).join('');
    container.querySelectorAll('.dim-stars span').forEach(s => { s.addEventListener('click', () => { const v = Number(s.dataset.v); const dim = s.dataset.dim; container.querySelectorAll(`.dim-stars[data-dim="${dim}"] span`).forEach(x => { const xv = Number(x.dataset.v); x.textContent = xv <= v ? '★' : '☆'; x.style.color = xv <= v ? '#FFB020' : '#CBD5D0'; }); }); });
    document.getElementById('ratingModal').style.display = 'flex';
}
function closeRatingModal() { document.getElementById('ratingModal').style.display = 'none'; }
function paintRatingStars(n) { document.querySelectorAll('#ratingStarsUI span').forEach(s => { const v = Number(s.dataset.v); s.textContent = v <= n ? '★' : '☆'; s.style.color = v <= n ? '#FFB020' : '#CBD5D0'; }); }
document.querySelectorAll('#ratingStarsUI span').forEach(s => { s.addEventListener('click', () => { const v = Number(s.dataset.v); document.getElementById('ratingStars').value = v; paintRatingStars(v); }); s.addEventListener('mouseenter', () => paintRatingStars(Number(s.dataset.v))); });
document.getElementById('ratingStarsUI')?.addEventListener('mouseleave', () => { paintRatingStars(Number(document.getElementById('ratingStars').value)); });
function submitRating(e) { e.preventDefault(); const stars = Number(document.getElementById('ratingStars').value); if (stars < 1) { alert('Please select at least 1 star.'); return false; } const dims = {}; document.querySelectorAll('#dimensionsContainer .dim-stars').forEach(g => { const dim = g.dataset.dim; const filled = [...g.querySelectorAll('span')].filter(s => s.textContent === '★').length; if (filled > 0) dims[dim] = filled; }); const fd = new FormData(); fd.append('order_id', document.getElementById('ratingOrderId').value); fd.append('role_rated', document.getElementById('ratingRole').value); fd.append('stars', stars); fd.append('comment', document.getElementById('ratingComment').value); fd.append('dimensions', JSON.stringify(dims)); fd.append('csrf_token', '<?=$csrf_token?>'); fetch('rating_api.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => { if (d.ok) { closeRatingModal(); showToast('⭐ Thank you!', 'Rating saved.' + (d.reward_tier ? '\nNew tier: ' + d.reward_tier : '')); } else alert('❌ ' + (d.error || 'Error')); }).catch(() => alert('Network error')); return false; }

/* DELIVERY REVIEW */
function openReviewModal(orderId) { document.getElementById('reviewOrderId').value = orderId; document.getElementById('reviewForm').reset(); document.getElementById('mediaPreview').innerHTML = ''; document.getElementById('reviewStars').value = 0; paintReviewStars(0); document.querySelectorAll('#conditionChoices .cond-choice').forEach(c => c.classList.remove('selected')); document.getElementById('reviewModal').style.display = 'flex'; }
function closeReviewModal() { document.getElementById('reviewModal').style.display = 'none'; }
function paintReviewStars(n) { document.querySelectorAll('#reviewStarsUI span').forEach(s => { const v = Number(s.dataset.v); s.textContent = v <= n ? '★' : '☆'; s.style.color = v <= n ? '#FFB020' : '#CBD5D0'; }); }
document.querySelectorAll('#reviewStarsUI span').forEach(s => { s.addEventListener('click', () => { const v = Number(s.dataset.v); document.getElementById('reviewStars').value = v; paintReviewStars(v); }); s.addEventListener('mouseenter', () => paintReviewStars(Number(s.dataset.v))); });
document.getElementById('reviewStarsUI')?.addEventListener('mouseleave', () => { paintReviewStars(Number(document.getElementById('reviewStars').value)); });
document.getElementById('reviewMedia')?.addEventListener('change', function() { const preview = document.getElementById('mediaPreview'); preview.innerHTML = ''; const f = this.files[0]; if (!f) return; const url = URL.createObjectURL(f); const wrap = document.createElement('div'); wrap.className = 'media-thumb'; if (f.type.startsWith('video/')) wrap.innerHTML = `<video src="${url}" muted></video><span class="badge-media">VIDEO</span>`; else wrap.innerHTML = `<img src="${url}" alt="preview"><span class="badge-media">PHOTO</span>`; preview.appendChild(wrap); });
function submitReview(e) { e.preventDefault(); const cond = document.querySelector('input[name="condition_status"]:checked'); if (!cond) { alert('Please select the condition of goods received.'); return false; } const fd = new FormData(document.getElementById('reviewForm')); const btn = e.target.querySelector('button[type="submit"]'); const orig = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Uploading…'; fetch('review_api.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => { btn.disabled = false; btn.innerHTML = orig; if (d.ok) { closeReviewModal(); showToast('✅ Review submitted', 'Thank you for confirming the delivery condition.'); } else alert('❌ ' + (d.error || 'Upload failed')); }).catch(() => { btn.disabled = false; btn.innerHTML = orig; alert('Network error'); }); return false; }


/* ============================================================
   DRIVER JS
   ============================================================ */
<?php if ($isLoggedIn && $role === 'driver' && $driverData):
    $driverPickupJs = json_encode(['lat'=>$driverActive['pickup_lat'] ?? null,'lng'=>$driverActive['pickup_lng'] ?? null,'addr'=>$driverActive['pickup_address'] ?? '']);
    $driverDropJs = json_encode(['lat'=>$driverActive['dropoff_lat'] ?? null,'lng'=>$driverActive['dropoff_lng'] ?? null,'addr'=>$driverActive['dropoff_address'] ?? '']);
    $driverActiveIdJs = $driverActive['id'] ?? 'null';
?>
const DRIVER_CSRF = '<?=$csrf_token?>';
const DRIVER_ACTIVE_ID = <?=$driverActiveIdJs?>;
const DRIVER_PICKUP = <?=$driverPickupJs?>;
const DRIVER_DROP   = <?=$driverDropJs?>;
let driverLastPos = null;
let driverSessionDistance = 0;
function driverHaversine(a, b, c, d) { const R=6371, dLat=(c-a)*Math.PI/180, dLng=(d-b)*Math.PI/180; const x = Math.sin(dLat/2)**2 + Math.cos(a*Math.PI/180)*Math.cos(c*Math.PI/180)*Math.sin(dLng/2)**2; return R * 2 * Math.atan2(Math.sqrt(x), Math.sqrt(1-x)); }
function driverStartTracking() { if (!navigator.geolocation || !DRIVER_ACTIVE_ID) return; navigator.geolocation.watchPosition(pos => { const { latitude:lat, longitude:lng, accuracy } = pos.coords; if (driverLastPos) { const d = driverHaversine(driverLastPos.lat, driverLastPos.lng, lat, lng); if (d > 0.01 && d < 5) driverSessionDistance += d; } driverLastPos = { lat, lng }; const lbl = document.getElementById('liveDistanceLabel'); if (lbl) lbl.innerHTML = driverSessionDistance.toFixed(2) + ' <small>km</small>'; fetch('dashboard.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'}, body: 'action=driver_log_location&lat='+lat+'&lng='+lng+'&accuracy='+(accuracy||0)+'&assignment_id='+(DRIVER_ACTIVE_ID||'')+'&csrf_token='+DRIVER_CSRF }).catch(()=>{}); driverUpdateMarker(lat, lng); }, err => console.warn('GPS:', err.message), { enableHighAccuracy:true, maximumAge:5000, timeout:15000 }); }
function driverSetStatus(status) { fetch('dashboard.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: 'action=driver_update_status&assignment_id='+DRIVER_ACTIVE_ID+'&status='+status+'&csrf_token='+DRIVER_CSRF }).then(() => location.reload()); }
function driverHoldAssignment() { if (!confirm('Place this delivery on hold? You can resume it later.')) return; fetch('dashboard.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: 'action=driver_hold_assignment&assignment_id='+DRIVER_ACTIVE_ID+'&csrf_token='+DRIVER_CSRF }).then(() => location.reload()); }
function driverResumeAssignment() { fetch('dashboard.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: 'action=driver_resume_assignment&assignment_id='+DRIVER_ACTIVE_ID+'&csrf_token='+DRIVER_CSRF }).then(() => location.reload()); }
function driverRequestCancel() { const reason = prompt('Why do you need to cancel this delivery? (Admin will review)'); if (reason === null) return; if (!reason.trim()) { alert('Please provide a reason.'); return; } fetch('dashboard.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: 'action=driver_cancel_request&assignment_id=' + DRIVER_ACTIVE_ID + '&reason=' + encodeURIComponent(reason) + '&csrf_token=' + DRIVER_CSRF }).then(() => location.reload()); }
function driverSendMessage(e) { e.preventDefault(); const ta = document.getElementById('driverMsgInput'); const msg = ta.value.trim(); if (msg.length < 2) return; const body = 'action=driver_message_admin&message='+encodeURIComponent(msg)+'&assignment_id='+(DRIVER_ACTIVE_ID||'')+'&csrf_token='+DRIVER_CSRF; fetch('dashboard.php', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body }).then(() => { const box = document.getElementById('driverChatBox'); const empty = box.querySelector('div[style*="text-align:center"]'); if (empty) empty.remove(); const div = document.createElement('div'); div.className = 'dv-bubble me'; div.innerHTML = escapeHtml(msg).replace(/\n/g,'<br>') + '<span class="dv-bubble-time">Just now · You</span>'; box.appendChild(div); box.scrollTop = box.scrollHeight; ta.value = ''; }).catch(()=>alert('Send failed')); }
function showPickupCodeModal() { document.getElementById('pickupCodeInput').value = ''; document.getElementById('pickupCodeModal').style.display = 'flex'; setTimeout(() => document.getElementById('pickupCodeInput')?.focus(), 100); }
function showBuyerCodeModal() { document.getElementById('buyerCodeInput').value = ''; document.getElementById('buyerCodeModal').style.display = 'flex'; setTimeout(() => document.getElementById('buyerCodeInput')?.focus(), 100); }
function submitPickupCode() {
    const code = (document.getElementById('pickupCodeInput').value || '').trim().toUpperCase();
    const cond = document.querySelector('input[name="cond_driver_pickup"]:checked')?.value || 'good';
    if (code.length < 4) { alert('Enter the full code'); return; }
    fetch('dashboard.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: 'action=verify_pickup_code&assignment_id=' + DRIVER_ACTIVE_ID + '&code=' + encodeURIComponent(code) + '&condition_driver=' + encodeURIComponent(cond) + '&condition_seller=good&csrf_token=' + DRIVER_CSRF })
    .then(r => r.json()).then(d => {
        if (d.ok) { document.getElementById('pickupCodeModal').style.display = 'none'; showToast('✅ Delivery Note ' + d.note_number, 'Seller & buyer notified. Opening note…'); setTimeout(() => { window.open(d.note_url, '_blank'); location.reload(); }, 800); }
        else alert('❌ ' + (d.error || 'Invalid code') + (d.detail ? '\n\nDetail: ' + d.detail : ''));
    }).catch(() => alert('Network error — please try again.'));
}
function submitBuyerCode() {
    const code = (document.getElementById('buyerCodeInput').value || '').trim().toUpperCase();
    const cond = document.querySelector('input[name="cond_driver_buyer"]:checked')?.value || 'good';
    if (code.length < 4) { alert('Enter the full code'); return; }
    fetch('dashboard.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: 'action=verify_buyer_code&assignment_id=' + DRIVER_ACTIVE_ID + '&code=' + encodeURIComponent(code) + '&condition_driver=' + encodeURIComponent(cond) + '&condition_buyer=good&csrf_token=' + DRIVER_CSRF })
    .then(r => r.json()).then(d => {
        if (d.ok) { document.getElementById('buyerCodeModal').style.display = 'none'; showToast('✅ GRN ' + d.note_number, 'Seller & buyer notified. Opening note…'); setTimeout(() => { window.open(d.note_url, '_blank'); location.reload(); }, 800); }
        else alert('❌ ' + (d.error || 'Invalid code') + (d.detail ? '\n\nDetail: ' + d.detail : ''));
    }).catch(() => alert('Network error — please try again.'));
}
let driverMap, driverMarker, pickupMarker, dropMarker;
function driverInitMap() { const el = document.getElementById('driverMap'); if (!el || typeof L === 'undefined') return; const center = DRIVER_PICKUP.lat ? [DRIVER_PICKUP.lat, DRIVER_PICKUP.lng] : (DRIVER_DROP.lat ? [DRIVER_DROP.lat, DRIVER_DROP.lng] : [-1.2921, 36.8219]); driverMap = L.map(el).setView(center, 12); L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png').addTo(driverMap); if (DRIVER_PICKUP.lat) pickupMarker = L.marker([DRIVER_PICKUP.lat, DRIVER_PICKUP.lng], { icon: driverIcon('#0B8457') }).addTo(driverMap).bindPopup('Pickup: '+DRIVER_PICKUP.addr); if (DRIVER_DROP.lat) dropMarker = L.marker([DRIVER_DROP.lat, DRIVER_DROP.lng], { icon: driverIcon('#E5484D') }).addTo(driverMap).bindPopup('Drop: '+DRIVER_DROP.addr); if (DRIVER_PICKUP.lat && DRIVER_DROP.lat) { L.polyline([[DRIVER_PICKUP.lat,DRIVER_PICKUP.lng],[DRIVER_DROP.lat,DRIVER_DROP.lng]], { color:'#0B8457', dashArray:'8 6', weight:3 }).addTo(driverMap); driverMap.fitBounds([[DRIVER_PICKUP.lat,DRIVER_PICKUP.lng],[DRIVER_DROP.lat,DRIVER_DROP.lng]], { padding:[40,40] }); } }
function driverIcon(color) { return L.divIcon({ className:'', html:'<div style="background:'+color+';width:18px;height:18px;border-radius:50%;border:3px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.4)"></div>', iconSize:[18,18] }); }
function driverUpdateMarker(lat, lng) { if (!driverMap) return; if (!driverMarker) driverMarker = L.marker([lat, lng], { icon: driverIcon('#0077B6') }).addTo(driverMap).bindPopup('You'); else driverMarker.setLatLng([lat, lng]); }
if (DRIVER_ACTIVE_ID) { driverInitMap(); driverStartTracking(); }
const driverChatBox = document.getElementById('driverChatBox'); if (driverChatBox) driverChatBox.scrollTop = driverChatBox.scrollHeight;
<?php endif; ?>

/* ============================================================
   CHARTS + WEATHER
   ============================================================ */
<?php if($isLoggedIn && $renderNonDriver): ?>
(function initSalesChart() { const canvas = document.getElementById('salesChart'); if (!canvas || typeof Chart === 'undefined') return; const ctx = canvas.getContext('2d'); const gradient = ctx.createLinearGradient(0, 0, 0, 220); gradient.addColorStop(0, 'rgba(82, 183, 136, 0.35)'); gradient.addColorStop(1, 'rgba(82, 183, 136, 0.02)'); new Chart(ctx, { type: 'line', data: { labels: <?=json_encode($salesChartData['labels'])?>, datasets: [{ label: 'Sales (KES)', data: <?=json_encode($salesChartData['values'])?>, borderColor: '#2D6A4F', backgroundColor: gradient, borderWidth: 3, pointBackgroundColor: '#2D6A4F', pointBorderColor: '#fff', pointBorderWidth: 2, pointRadius: 5, tension: 0.35, fill: true }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { backgroundColor: '#1B4332', padding: 12, cornerRadius: 10, displayColors: false } }, scales: { y: { beginAtZero: true, grid: { color: 'rgba(45,106,79,0.06)' }, ticks: { color: '#6B9080', callback: v => v >= 1000 ? (v/1000).toFixed(0) + 'K' : v } }, x: { grid: { display: false }, ticks: { color: '#6B9080' } } } } }); })();
(function initLiveWeather() { const card = document.getElementById('weatherCard'); if (!card) return; function fetchWeather(lat, lng) { const county = card.dataset.county || ''; fetch('get_weather.php?lat=' + lat + '&lng=' + lng + '&county=' + encodeURIComponent(county)).then(r => r.json()).then(d => { if (d.error) throw new Error(d.error); const t = document.getElementById('weatherTemp'); if (t) t.textContent = d.temp + '°C'; const de = document.getElementById('weatherDesc'); if (de) de.innerHTML = '<i class="fas fa-cloud-sun"></i> ' + d.desc; const h = document.getElementById('weatherHumidity'); if (h) h.textContent = d.humidity; const w = document.getElementById('weatherWind'); if (w) w.textContent = d.wind; }).catch(() => {}); } if (navigator.geolocation) navigator.geolocation.getCurrentPosition(pos => fetchWeather(pos.coords.latitude.toFixed(4), pos.coords.longitude.toFixed(4)), () => {}, { enableHighAccuracy: true, timeout: 8000, maximumAge: 300000 }); })();
<?php endif; ?>

/* ============================================================
   STK PAYMENT POLLING ENGINE
   ============================================================ */
let stkPollInterval = null;
let stkTimerInterval = null;

function startPaymentPolling(type, checkoutId, phone, amount) {
    const suffix = type === 'cart' ? 'cart' : 'single';
    
    // 1. Setup UI
    document.getElementById(suffix + 'WaitPhone').textContent = phone;
    document.getElementById(suffix + 'WaitAmount').textContent = 'KES ' + Number(amount).toLocaleString();
    
    if (type === 'single') {
        document.getElementById('stkPurchaseForm').style.display = 'none';
        document.getElementById('cardPurchaseForm').style.display = 'none';
        document.getElementById('paymentMethodPrompt').style.display = 'none';
        document.querySelector('#stkCheckoutModal .stk-modal-body > div[style*="border-bottom"]').style.display = 'none';
    } else {
        document.getElementById('cartCheckoutForm').style.display = 'none';
    }
    document.getElementById(suffix + 'StkWaitPanel').classList.add('show');

    // 2. Start Countdown
    let timeLeft = 90;
    const timerEl = document.getElementById(suffix + 'WaitTimer');
    clearInterval(stkTimerInterval);
    
    stkTimerInterval = setInterval(() => {
        timeLeft--;
        if (timeLeft <= 0) {
            clearInterval(stkTimerInterval);
            timerEl.textContent = "Time expired";
            timerEl.style.color = "#6B7280";
            timerEl.style.background = "#F3F4F6";
            clearInterval(stkPollInterval);
            showToast('⏱ Timeout', 'The M-Pesa prompt expired. Please try again.');
            setTimeout(() => cancelStkWait(type), 3000);
        } else {
            timerEl.textContent = timeLeft + " seconds remaining";
        }
    }, 1000);

    // 3. Poll Server every 3 seconds
    clearInterval(stkPollInterval);
    stkPollInterval = setInterval(() => {
        fetch('mpesa_status.php?checkout=' + encodeURIComponent(checkoutId))
        .then(r => r.json())
        .then(data => {
            if (data.status === 'paid') {
                // SUCCESS!
                clearInterval(stkPollInterval);
                clearInterval(stkTimerInterval);
                document.getElementById(suffix + 'StkWaitPanel').classList.remove('show');
                document.getElementById(suffix + 'StkSuccessPanel').classList.add('show');
                
                if (type === 'cart') {
                    fetch('dashboard.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                        body: 'action=clear_cart&csrf_token=<?=$csrf_token?>'
                    });
                }
            } else if (data.status === 'failed') {
                // FAILED
                clearInterval(stkPollInterval);
                clearInterval(stkTimerInterval);
                showToast('❌ Payment Failed', data.reason || 'The transaction was declined.');
                cancelStkWait(type);
            }
        }).catch(() => {}); 
    }, 3000);
}

function cancelStkWait(type) {
    clearInterval(stkPollInterval);
    clearInterval(stkTimerInterval);
    const suffix = type === 'cart' ? 'cart' : 'single';
    
    document.getElementById(suffix + 'StkWaitPanel').classList.remove('show');
    
    if (type === 'single') {
        document.getElementById('stkPurchaseForm').style.display = 'block';
        document.getElementById('paymentMethodPrompt').style.display = 'block';
        document.querySelector('#stkCheckoutModal .stk-modal-body > div[style*="border-bottom"]').style.display = 'flex';
    } else {
        document.getElementById('cartCheckoutForm').style.display = 'block';
    }
}
</script>
</body>
</html>