<?php
ini_set('display_errors', 0);
ini_set('log_errors', 1);
if (!file_exists(__DIR__ . '/logs')) mkdir(__DIR__ . '/logs', 0755, true);
ini_set('error_log', __DIR__ . '/logs/error.log');

// TEMPORARILY FORCE ERRORS ON FOR DEBUGGING
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

// ============ GOOGLE MAPS API KEY ============
$googleMapsApiKey = 'deef1945a0e4c76facca81d1eb62ed87';

// ============ PLATFORM SETTLEMENT CONFIGURATION ============
require_once 'config.php';
if (!isset($platformBankAccount)) {
    $platformBankAccount = [
        'bank_name' => 'Cooperative Bank of Kenya',
        'account_name' => 'George Mburu Macharia',
        'account_number' => '01102156990001',
        'branch' => 'Kutus Branch',
        'swift_code' => 'EQBLKENA'
    ];
}
if (!isset($settlementWindowHours)) $settlementWindowHours = 8;

// ============ SESSION SECURITY ============
$timeout = 180;
if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) != 'xmlhttprequest') {
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout)) {
        $_SESSION = [];
        session_destroy();
        header('Location: login.php?msg=' . urlencode('Session expired. Please login again.'));
        exit;
    }
}
if (!isset($_SESSION['created_at'])) {
    $_SESSION['created_at'] = time();
} elseif (time() - $_SESSION['created_at'] > 1800) {
    session_regenerate_id(true);
    $_SESSION['created_at'] = time();
}
$_SESSION['last_activity'] = time();

function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}
function verifyCSRFToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

require_once 'db.php';

// ── Shared document generators (also used by dashboard.php) ──
if (!function_exists('generateDeliveryNote')) {
    function generateDeliveryNote($orderId, $assignmentId, $driverUserId, $conditionSeller, $conditionDriver) {
        $o = db_get_row("SELECT o.*, us.name AS seller_name, ub.name AS buyer_name
                         FROM orders o
                         LEFT JOIN users us ON o.seller_id = us.id
                         LEFT JOIN users ub ON o.buyer_id  = ub.id
                         WHERE o.id = ?", [$orderId]);
        if (!$o) return ['error' => 'Order not found'];

        $drv = db_get_row("SELECT u.name AS driver_name, u.phone AS driver_phone,
                                  d.vehicle_type, d.vehicle_plate
                           FROM drivers d JOIN users u ON d.user_id = u.id
                           WHERE d.user_id = ?", [$driverUserId]);

        $noteNumber = 'DN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $hash = hash('sha256', $noteNumber . $orderId . $driverUserId . date('Y-m-d H:i:s'));

        $payload = [
            'note_number'       => $noteNumber,
            'order_id'          => $orderId,
            'assignment_id'     => $assignmentId,
            'seller_id'         => (int)$o['seller_id'],
            'buyer_id'          => (int)$o['buyer_id'],
            'driver_user_id'    => (int)$driverUserId,
            'seller_name'       => $o['seller_name'] ?? null,
            'buyer_name'        => $o['buyer_name']  ?? null,
            'driver_name'       => $drv['driver_name']  ?? null,
            'driver_phone'      => $drv['driver_phone'] ?? null,
            'vehicle_plate'     => $drv['vehicle_plate'] ?? null,
            'vehicle_label'     => $drv['vehicle_type']  ?? null,
            'product_name'      => $o['product_name'] ?? null,
            'quantity'          => $o['quantity'] ?? 0,
            'unit'              => $o['unit'] ?? null,
            'pickup_address'    => $o['pickup_address'] ?? null,
            'dropoff_address'   => $o['dropoff_address'] ?? null,
            'condition_seller'  => $conditionSeller,
            'condition_driver'  => $conditionDriver,
            'verification_hash' => $hash,
            'generated_at'      => date('Y-m-d H:i:s'),
        ];

        try {
            $insert = db_insert('delivery_notes', $payload);
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }

        $noteId = is_numeric($insert) && $insert > 0
            ? (int)$insert
            : (int)db_get_value("SELECT id FROM delivery_notes WHERE note_number = ?", [$noteNumber]);

        if (!$noteId) return ['error' => 'Could not resolve note id'];

        try { db_update('orders', ['delivery_note_id' => $noteId], 'id = ?', [$orderId]); } catch (Exception $e) {}

        return ['id' => $noteId, 'note_number' => $noteNumber, 'hash' => $hash];
    }
}

if (!function_exists('generateGoodsReceivedNote')) {
    function generateGoodsReceivedNote($orderId, $assignmentId, $driverUserId, $conditionBuyer, $conditionDriver) {
        $o = db_get_row("SELECT o.*, us.name AS seller_name, ub.name AS buyer_name
                         FROM orders o
                         LEFT JOIN users us ON o.seller_id = us.id
                         LEFT JOIN users ub ON o.buyer_id  = ub.id
                         WHERE o.id = ?", [$orderId]);
        if (!$o) return ['error' => 'Order not found'];

        $drv = db_get_row("SELECT u.name AS driver_name, u.phone AS driver_phone,
                                  d.vehicle_type, d.vehicle_plate
                           FROM drivers d JOIN users u ON d.user_id = u.id
                           WHERE d.user_id = ?", [$driverUserId]);

        $noteNumber = 'GRN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $hash = hash('sha256', $noteNumber . $orderId . $driverUserId . date('Y-m-d H:i:s'));

        $payload = [
            'note_number'       => $noteNumber,
            'order_id'          => $orderId,
            'assignment_id'     => $assignmentId,
            'seller_id'         => (int)$o['seller_id'],
            'buyer_id'          => (int)$o['buyer_id'],
            'driver_user_id'    => (int)$driverUserId,
            'seller_name'       => $o['seller_name'] ?? null,
            'buyer_name'        => $o['buyer_name']  ?? null,
            'driver_name'       => $drv['driver_name']  ?? null,
            'driver_phone'      => $drv['driver_phone'] ?? null,
            'vehicle_plate'     => $drv['vehicle_plate'] ?? null,
            'vehicle_label'     => $drv['vehicle_type']  ?? null,
            'product_name'      => $o['product_name'] ?? null,
            'quantity'          => $o['quantity'] ?? 0,
            'unit'              => $o['unit'] ?? null,
            'pickup_address'    => $o['pickup_address'] ?? null,
            'dropoff_address'   => $o['dropoff_address'] ?? null,
            'condition_buyer'   => $conditionBuyer,
            'condition_driver'  => $conditionDriver,
            'verification_hash' => $hash,
            'generated_at'      => date('Y-m-d H:i:s'),
        ];

        try {
            $insert = db_insert('goods_received_notes', $payload);
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }

        $noteId = is_numeric($insert) && $insert > 0
            ? (int)$insert
            : (int)db_get_value("SELECT id FROM goods_received_notes WHERE note_number = ?", [$noteNumber]);

        if (!$noteId) return ['error' => 'Could not resolve note id'];

        try { db_update('orders', ['receipt_note_id' => $noteId], 'id = ?', [$orderId]); } catch (Exception $e) {}

        return ['id' => $noteId, 'note_number' => $noteNumber, 'hash' => $hash];
    }
}

// ============ DOCUMENT SOURCE TRACKING (consolidated schema self-heal) ============
try {
    $dncols = array_column(db_get_rows("SHOW COLUMNS FROM delivery_notes") ?: [], 'Field');
    $dnNeeded = [
        'generated_by_role'       => "VARCHAR(20) DEFAULT 'driver'",
        'is_copy'                 => "TINYINT(1) DEFAULT 0",
        'original_id'             => "INT DEFAULT NULL",
        'admin_generated'         => "TINYINT(1) DEFAULT 0",
        'admin_generation_reason' => "TEXT DEFAULT NULL",
    ];
    foreach ($dnNeeded as $col => $spec) {
        if (!in_array($col, $dncols)) {
            db_query("ALTER TABLE delivery_notes ADD COLUMN `{$col}` {$spec}");
        }
    }

    // ---- goods_received_notes ----
    $grncols = array_column(db_get_rows("SHOW COLUMNS FROM goods_received_notes") ?: [], 'Field');
    $grnNeeded = [
        'generated_by_role'       => "VARCHAR(20) DEFAULT 'driver'",
        'is_copy'                 => "TINYINT(1) DEFAULT 0",
        'original_id'             => "INT DEFAULT NULL",
        'admin_generated'         => "TINYINT(1) DEFAULT 0",
        'admin_generation_reason' => "TEXT DEFAULT NULL",
    ];
    foreach ($grnNeeded as $col => $spec) {
        if (!in_array($col, $grncols)) {
            db_query("ALTER TABLE goods_received_notes ADD COLUMN `{$col}` {$spec}");
        }
    }
} catch (Exception $e) {
    error_log("Schema self-heal (documents) failed: " . $e->getMessage());
}

$isLoggedIn = (isset($_SESSION['user']) || isset($_SESSION['user_id']));

if (isset($_SESSION['user'])) {
    $userData = $_SESSION['user'];
    $role = $userData['role'] ?? 'guest';
    $userId = $userData['id'] ?? null;
    $userName = $userData['name'] ?? 'Admin';
    $userEmail = $userData['email'] ?? '';
    $userPhone = $userData['phone'] ?? '';
    if ($userId) {
        $dbUser = db_get_row("SELECT id, name, role, location, phone, email, is_active FROM users WHERE id = ?", [$userId]);
        if ($dbUser && $dbUser['is_active'] == 1) {
    $_SESSION['user'] = $dbUser;
    $role = $dbUser['role'];
    // ADD THIS LINE: Store the admin's assigned county in the session
    $_SESSION['admin_county'] = $dbUser['assigned_county'] ?? null; 
    // ...
            $userName = $dbUser['name'];
            $userPhone = $dbUser['phone'] ?? '';
            $userEmail = $dbUser['email'] ?? '';
        } else {
            $_SESSION = []; session_destroy();
            header('Location: login.php?msg=' . urlencode('Your account has been deactivated.'));
            exit;
        }
    }
} elseif (isset($_SESSION['user_id'])) {
    $userId = $_SESSION['user_id'];
    $role = $_SESSION['user_role'] ?? 'guest';
    $userName = $_SESSION['user_name'] ?? 'Admin';
    $dbUser = db_get_row("SELECT id, name, role, location, phone, email, is_active FROM users WHERE id = ?", [$userId]);
    if ($dbUser && $dbUser['is_active'] == 1) {
        $_SESSION['user'] = $dbUser;
        $role = $dbUser['role'];
        $userName = $dbUser['name'];
        $userPhone = $dbUser['phone'] ?? '';
        $userEmail = $dbUser['email'] ?? '';
    } else {
        $_SESSION = []; session_destroy();
        header('Location: login.php?msg=' . urlencode('Session invalid. Please login again.'));
        exit;
    }
} else {
    $role = 'guest'; $userId = null; $userName = 'Guest'; $userPhone = ''; $userEmail = '';
}

if (!($role === 'admin' || $role === 'super_admin')) {
    header('Location: dashboard.php');
    exit;
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
    }
    session_destroy();
    header('Location: login.php');
    exit;
}

$csrf_token = generateCSRFToken();
$page = isset($_GET['page']) ? $_GET['page'] : 'dashboard';

// ============ PAGE ACCESS CONTROL ============
$restrictedPages = [
    'account-deletion', 'data-deletion', 'data-export', 
    'cookie-consent', 'consent-records', 'breach-reports', 
    'settlement-history', 'analytics', 'policies', 'settings'
];

if ($role === 'county_admin' && in_array($page, $restrictedPages)) {
    // Log the attempted access for security
    logAudit($userId, 'unauthorized_access_attempt', 'system', '', "County Admin tried to access restricted page: {$page}");
    
    // Redirect them to the dashboard with an error
    header('Location: super_admin_dashboard.php?error=' . urlencode('Access Denied: You do not have permission to view that page.'));
    exit;
}

// ============ CORE HELPERS ============
function notifyUser($userId, $type, $title, $message) {
    try {
        db_insert('notifications', [
            'notification_id'=>'NOT'.date('Ymd').rand(1000,9999),
            'user_id'=>$userId,'type'=>$type,'title'=>$title,'message'=>$message,
            'is_read'=>0,'created_at'=>date('Y-m-d H:i:s')
        ]);
        return true;
    } catch (Exception $e) { return false; }
}

function logAudit($userId, $action, $entityType = '', $entityId = '', $details = '') {
    try {
        $composedDetails = $details;
        if ($entityType || $entityId) {
            $composedDetails = "[{$entityType}#{$entityId}] " . $details;
        }
        db_insert('audit_logs', [
            'log_id'         => 'LOG'.date('YmdHis').rand(100,999),
            'user_id'        => $userId,
            'action'         => $action,
            'target_user_id' => is_numeric($entityId) ? (int)$entityId : null,
            'details'        => $composedDetails,
            'ip_address'     => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            'created_at'     => date('Y-m-d H:i:s')
        ]);
        return true;
    } catch (Exception $e) {
        error_log("logAudit failed: " . $e->getMessage());
        return false;
    }
}

// ============ GEO-FENCING HELPER ============
function getCountySQL($tableAlias = 'u') {
    global $role;
    if ($role === 'county_admin' && !empty($_SESSION['admin_county'])) {
        // We use a prepared statement approach manually here for safety
        $county = $_SESSION['admin_county'];
        // Ensure we escape it if your db wrapper doesn't do it automatically
        $safeCounty = addslashes($county); 
        return " AND {$tableAlias}.county = '{$safeCounty}' ";
    }
    return ""; // Super Admin gets an empty string (no filter)
}

function getPaymentMethodLabel($method) {
    $labels = ['mpesa'=>'📱 M-Pesa','airtel'=>'📱 Airtel Money','bank'=>'🏦 Bank Transfer','cash'=>'💵 Cash'];
    return $labels[$method] ?? '💰 Multiple';
}
function getAllNotifications($userId, $limit = 50) { try { return db_get_rows("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT ?", [$userId, $limit]); } catch (Exception $e) { return []; } }
function getUnreadCount($userId) { try { return (int)db_get_value("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0", [$userId]); } catch (Exception $e) { return 0; } }
function markAllNotificationsRead($userId) { try { db_query("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0", [$userId]); return true; } catch (Exception $e) { return false; } }
function getStatusLabel($status) {
    $labels = ['pending_payment'=>'⏳ Pending Payment','payment_held'=>'🔒 In Escrow','confirmed'=>'✅ Verified','dispatched'=>'🚚 In Transit','completed'=>'💰 Complete','refund_requested'=>'🔴 Disputed','refunded'=>'↩️ Refunded'];
    return $labels[$status] ?? $status;
}
function getStatusClass($status) {
    $classes = ['pending_payment'=>'warning','payment_held'=>'warning','confirmed'=>'info','dispatched'=>'info','completed'=>'success','refund_requested'=>'danger','refunded'=>'danger'];
    return $classes[$status] ?? 'warning';
}
function getRoleBadge($role) {
    $badges = [
        'super_admin' => '<span class="badge" style="background:#d32f2f;color:#fff;">👑 Super Admin</span>',
        'admin'       => '<span class="badge" style="background:#1976D2;color:#fff;">🛡️ Admin</span>',
        'farmer'      => '<span class="badge" style="background:#2D6A4F;color:#fff;">🌾 Farmer</span>',
        'buyer'       => '<span class="badge" style="background:#FF8C00;color:#fff;">🛒 Buyer</span>',
        'driver'      => '<span class="badge" style="background:#0077B6;color:#fff;">🚚 Driver</span>',
        'specialist'  => '<span class="badge" style="background:#6A1B9A;color:#fff;">📚 Specialist</span>'
    ];
    return $badges[$role] ?? '<span class="badge badge-info">👤 User</span>';
}

// ============ DISTANCE HELPERS ============
function haversineKm($lat1, $lng1, $lat2, $lng2) {
    if (!$lat1 || !$lng1 || !$lat2 || !$lng2) return 0;
    $R = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat/2)**2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2)**2;
    return round($R * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
}

function getGoogleMapsDistance($originLat, $originLng, $destLat, $destLng, $apiKey = '') {
    if (!$originLat || !$originLng || !$destLat || !$destLng) return 0;
    if (empty($apiKey) || $apiKey === 'deef1945a0e4c76facca81d1eb62ed87') {
        return haversineKm($originLat, $originLng, $destLat, $destLng);
    }
    $origin = $originLat . ',' . $originLng;
    $destination = $destLat . ',' . $destLng;
    $cacheKey = 'gmaps_' . md5($origin . '|' . $destination);
    try {
        $cached = db_get_row("SELECT setting_value, updated_at FROM system_settings WHERE setting_key = ?", [$cacheKey]);
        if ($cached && strtotime($cached['updated_at']) > time() - 86400) {
            return (float)$cached['setting_value'];
        }
    } catch (Exception $e) {}
    $url = "https://maps.googleapis.com/maps/api/distancematrix/json"
         . "?origins={$origin}&destinations={$destination}&key={$apiKey}&units=metric";
    $ctx = stream_context_create(['http' => ['timeout' => 6]]);
    $response = @file_get_contents($url, false, $ctx);
    $km = 0;
    if ($response) {
        $data = json_decode($response, true);
        if (isset($data['rows'][0]['elements'][0]['distance']['value'])) {
            $km = round($data['rows'][0]['elements'][0]['distance']['value'] / 1000, 2);
        }
    }
    if ($km <= 0) $km = haversineKm($originLat, $originLng, $destLat, $destLng);
    if ($km > 0) {
        try {
            $exists = db_get_row("SELECT id FROM system_settings WHERE setting_key = ?", [$cacheKey]);
            if ($exists) {
                db_update('system_settings', ['setting_value' => $km, 'updated_at' => date('Y-m-d H:i:s')], 'setting_key = ?', [$cacheKey]);
            } else {
                db_insert('system_settings', ['setting_key' => $cacheKey, 'setting_value' => $km, 'updated_at' => date('Y-m-d H:i:s')]);
            }
        } catch (Exception $e) {}
    }
    return $km;
}

function calcDriverEarnings($distanceKm, $driver, $route = null) {
    $baseFee = $route['base_fee']      ?? $driver['base_fee']          ?? 50;
    $perKm   = $route['per_km_rate']   ?? $driver['fuel_rate_per_km']  ?? 25;
    $distFee = $distanceKm * $perKm;
    return ['base_fee'=>round($baseFee,2),'distance_fee'=>round($distFee,2),'total'=>round($baseFee+$distFee,2)];
}

// ============ PLATFORM SETTLEMENT LOGIC ============
function processPlatformSettlements($windowHours = 8) {
    global $platformBankAccount;
    $settledCount = 0;
    $totalSettled = 0;
    try {
        db_query("CREATE TABLE IF NOT EXISTS platform_settlements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            settlement_id VARCHAR(50) NOT NULL UNIQUE,
            batch_date DATETIME,
            amount DECIMAL(15,2),
            status VARCHAR(20) DEFAULT 'pending',
            bank_details TEXT,
            order_ids TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        try {
            $cols = array_column(db_get_rows("SHOW COLUMNS FROM platform_settlements") ?: [], 'Field');
            if (!in_array('order_ids', $cols)) {
                db_query("ALTER TABLE platform_settlements ADD COLUMN order_ids TEXT DEFAULT NULL");
            }
        } catch (Exception $e) {}

        $cutoffTime = date('Y-m-d H:i:s', strtotime("-$windowHours hours"));
        $unsettledOrders = db_get_rows("SELECT id, order_id, service_fee, completed_at FROM orders 
                                         WHERE status = 'completed' 
                                         AND completed_at <= ? 
                                         AND (fee_settled = 0 OR fee_settled IS NULL)
                                         AND service_fee > 0", [$cutoffTime]);
        
        if (!empty($unsettledOrders)) {
            $totalToSettle = 0;
            $orderIds = [];
            foreach ($unsettledOrders as $o) {
                $totalToSettle += (float)$o['service_fee'];
                $orderIds[] = $o['id'];
            }
            
            if ($totalToSettle > 0) {
                $settlementId = 'SETTLE-' . date('Ymd') . '-' . rand(1000,9999);
                $bankDetailsJson = json_encode($platformBankAccount);
                $orderIdsJson = json_encode($orderIds);
                
                db_insert('platform_settlements', [
                    'settlement_id' => $settlementId,
                    'batch_date' => date('Y-m-d H:i:s'),
                    'amount' => $totalToSettle,
                    'status' => 'completed',
                    'bank_details' => $bankDetailsJson,
                    'order_ids' => $orderIdsJson,
                    'created_at' => date('Y-m-d H:i:s')
                ]);
                
                try {
                    $ocols = array_column(db_get_rows("SHOW COLUMNS FROM orders") ?: [], 'Field');
                    if (!in_array('fee_settled', $ocols)) {
                        db_query("ALTER TABLE orders ADD COLUMN fee_settled TINYINT(1) DEFAULT 0");
                    }
                    if (!empty($orderIds)) {
                        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
                        db_query("UPDATE orders SET fee_settled = 1 WHERE id IN ($placeholders)", $orderIds);
                    }
                } catch (Exception $e) {
                    error_log("Could not mark fees as settled: " . $e->getMessage());
                }
                
                $settledCount = count($unsettledOrders);
                $totalSettled = $totalToSettle;
                
                logAudit(0, 'platform_settlement_processed', 'settlement', $settlementId, "Settled KES " . number_format($totalSettled, 2) . " to bank. " . $settledCount . " orders.");
            }
        }
    } catch (Exception $e) {
        error_log("Settlement error: " . $e->getMessage());
    }
    return ['count' => $settledCount, 'amount' => $totalSettled];
}

function getPlatformSettlements($limit = 100) {
    try {
        return db_get_rows("SELECT * FROM platform_settlements ORDER BY batch_date DESC LIMIT ?", [$limit]);
    } catch (Exception $e) {
        return [];
    }
}

function getSettlementOrders($orderIdsJson) {
    if (empty($orderIdsJson)) return [];
    $ids = json_decode($orderIdsJson, true);
    if (empty($ids) || !is_array($ids)) return [];
    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        return db_get_rows("SELECT order_id, product_name, service_fee, completed_at FROM orders WHERE id IN ($placeholders)", $ids) ?: [];
    } catch (Exception $e) {
        return [];
    }
}

// ============ CANCEL REQUEST SCHEMA SELF-HEAL ============
function ensureCancelRequestColumns() {
    try {
        $cols = array_column(db_get_rows("SHOW COLUMNS FROM delivery_assignments") ?: [], 'Field');
        $needed = [
            'cancel_reason'       => "TEXT DEFAULT NULL",
            'cancel_requested_at' => "DATETIME DEFAULT NULL",
            'cancelled_at'        => "DATETIME DEFAULT NULL",
            'held_at'             => "DATETIME DEFAULT NULL",
        ];
        foreach ($needed as $col => $spec) {
            if (!in_array($col, $cols)) {
                try { db_query("ALTER TABLE delivery_assignments ADD COLUMN `{$col}` {$spec}"); } catch (Exception $e) {}
            }
        }
    } catch (Exception $e) {}
}
ensureCancelRequestColumns();

// ============ MARKET PRICES ============
function getMarketPrices() { try { return db_get_rows("SELECT * FROM market_prices ORDER BY category ASC, product_name ASC, county ASC"); } catch (Exception $e) { return []; } }
function getMarketPriceById($id) { try { return db_get_row("SELECT * FROM market_prices WHERE id = ?", [$id]); } catch (Exception $e) { return null; } }
function updateMarketPrice($id, $data) {
    try {
        $update = ['product_name'=>trim($data['product_name']),'category'=>$data['category'],'min_price'=>floatval($data['min_price']),'max_price'=>floatval($data['max_price']),'avg_price'=>floatval($data['avg_price']),'unit'=>trim($data['unit']),'market_location'=>trim($data['market_location'] ?? ''),'county'=>trim($data['county'] ?? ''),'recorded_at'=>date('Y-m-d H:i:s')];
        return db_update('market_prices', $update, 'id = ?', [$id]);
    } catch (Exception $e) { return false; }
}
function addMarketPrice($data) {
    try {
        $productName = trim($data['product_name']);
        $county = trim($data['county'] ?? '');
        $existing = db_get_row("SELECT id FROM market_prices WHERE product_name = ? AND county = ? LIMIT 1", [$productName, $county]);
        if ($existing) {
            return db_update('market_prices', ['category'=>$data['category'],'min_price'=>floatval($data['min_price']),'max_price'=>floatval($data['max_price']),'avg_price'=>floatval($data['avg_price']),'unit'=>trim($data['unit']),'market_location'=>trim($data['market_location'] ?? ''),'recorded_at'=>date('Y-m-d H:i:s')], 'id = ?', [$existing['id']]);
        }
        return db_insert('market_prices', ['product_name'=>$productName,'category'=>$data['category'],'min_price'=>floatval($data['min_price']),'max_price'=>floatval($data['max_price']),'avg_price'=>floatval($data['avg_price']),'unit'=>trim($data['unit']),'market_location'=>trim($data['market_location'] ?? ''),'county'=>$county,'recorded_at'=>date('Y-m-d H:i:s'),'created_at'=>date('Y-m-d H:i:s')]);
    } catch (Exception $e) { error_log("addMarketPrice: " . $e->getMessage()); return false; }
}
function deleteMarketPrice($id) { try { return db_query("DELETE FROM market_prices WHERE id = ?", [$id]); } catch (Exception $e) { return false; } }
function cleanupMarketPriceDuplicates() {
    try {
        db_query("DELETE mp FROM market_prices mp INNER JOIN (SELECT product_name, county, MAX(id) AS keep_id FROM market_prices GROUP BY product_name, county) latest ON mp.product_name = latest.product_name AND mp.county <=> latest.county AND mp.id < latest.keep_id");
        db_query("UPDATE market_prices SET county = 'Nairobi' WHERE county IN ('County','county','','Select County') OR county IS NULL");
        return true;
    } catch (Exception $e) { error_log("cleanupMarketPriceDuplicates: " . $e->getMessage()); return false; }
}

// ============ IDENTITY CHANGE REQUESTS ============
function getIdentityChangeRequests($status = 'all') {
    try {
        $sql = "SELECT r.*, u.name as current_name, u.email as current_email, u.phone as user_phone, u.role as user_role, u.profile_image as user_avatar FROM identity_change_requests r JOIN users u ON r.user_id = u.id";
        $params = [];
        if ($status !== 'all') { $sql .= " WHERE r.status = ?"; $params[] = $status; }
        $sql .= " ORDER BY CASE r.status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END, r.created_at DESC LIMIT 200";
        return db_get_rows($sql, $params);
    } catch (Exception $e) { return []; }
}
function processIdentityChangeRequest($requestId, $action, $adminNotes = '') {
    try {
        $request = db_get_row("SELECT * FROM identity_change_requests WHERE request_id = ?", [$requestId]);
        if (!$request) return ['error' => 'Request not found'];
        if ($request['status'] !== 'pending') return ['error' => 'This request has already been processed.'];
        $userId = $request['user_id'];
        $user = db_get_row("SELECT * FROM users WHERE id = ?", [$userId]);
        if (!$user) return ['error' => 'User no longer exists.'];
        if ($action === 'approve') {
            if ($request['field_name'] === 'email') {
                $existing = db_get_value("SELECT COUNT(*) FROM users WHERE email = ? AND id != ?", [$request['new_value'], $userId]);
                if ($existing > 0) return ['error' => 'The requested email is already used by another account.'];
            }
            $field = $request['field_name'];
            if (!in_array($field, ['name','email'], true)) return ['error' => 'Invalid field.'];
            db_update('users', [$field => $request['new_value']], 'id = ?', [$userId]);
            db_update('identity_change_requests', ['status'=>'approved','admin_notes'=>$adminNotes,'reviewed_by'=>$_SESSION['user']['id'] ?? 0,'reviewed_at'=>date('Y-m-d H:i:s')], 'request_id = ?', [$requestId]);
            notifyUser($userId, 'identity_change_approved', '✅ Identity Change Approved',
                "Great news! Your request to change your " . ucfirst($field) . " has been approved.\n\nPrevious: " . $request['old_value'] . "\nNow active: " . $request['new_value'] . "\n" . ($adminNotes ? "\nAdmin notes: {$adminNotes}\n" : "") . "\nYour account has already been updated.");
            logAudit($_SESSION['user']['id'] ?? 0, 'identity_change_approved', 'user', $userId, "Approved {$field}: '{$request['old_value']}' → '{$request['new_value']}'" . ($adminNotes ? ". Notes: {$adminNotes}" : ""));
            return ['success' => true];
        } else {
            if (strlen(trim($adminNotes)) < 5) return ['error' => 'Please provide a reason for rejecting (at least 5 characters).'];
            db_update('identity_change_requests', ['status'=>'rejected','admin_notes'=>$adminNotes,'reviewed_by'=>$_SESSION['user']['id'] ?? 0,'reviewed_at'=>date('Y-m-d H:i:s')], 'request_id = ?', [$requestId]);
            notifyUser($userId, 'identity_change_rejected', '❌ Identity Change Rejected',
                "Your request to change your " . ucfirst($request['field_name']) . " was not approved.\n\nReason: {$adminNotes}\n\nYour account remains unchanged.");
            logAudit($_SESSION['user']['id'] ?? 0, 'identity_change_rejected', 'user', $userId, "Rejected {$request['field_name']}. Reason: {$adminNotes}");
            return ['success' => true];
        }
    } catch (Exception $e) { return ['error' => 'Failed to process: ' . $e->getMessage()]; }
}

// ============ KYC / VERIFICATION ============
function getKycRequests($status = 'all') {
    try {
        $sql = "SELECT k.*, u.name as user_name, u.email as user_email, u.phone as user_phone, u.role as user_role FROM kyc_requests k JOIN users u ON k.user_id = u.id";
        $params = [];
        if ($status !== 'all') { $sql .= " WHERE k.status = ?"; $params[] = $status; }
        $sql .= " ORDER BY CASE k.status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END, k.created_at DESC LIMIT 200";
        return db_get_rows($sql, $params);
    } catch (Exception $e) { return []; }
}
function processKycRequest($requestId, $action, $adminNotes = '') {
    try {
        $request = db_get_row("SELECT * FROM kyc_requests WHERE request_id = ?", [$requestId]);
        if (!$request) return ['error' => 'KYC request not found'];
        if ($request['status'] !== 'pending') return ['error' => 'This request has already been processed.'];
        $userId = $request['user_id'];
        if ($action === 'approve') {
            db_update('users', ['verification_status' => 'verified', 'verified_at' => date('Y-m-d H:i:s')], 'id = ?', [$userId]);
            db_update('kyc_requests', ['status'=>'approved','admin_notes'=>$adminNotes,'reviewed_by'=>$_SESSION['user']['id'] ?? 0,'reviewed_at'=>date('Y-m-d H:i:s')], 'request_id = ?', [$requestId]);
            notifyUser($userId, 'kyc_approved', '✅ KYC Approved', "Your identity verification has been approved. You now have a verified badge.");
            logAudit($_SESSION['user']['id'] ?? 0, 'kyc_approved', 'user', $userId, "Approved KYC request {$requestId}");
               
require_once 'trust_engine.php';
calculateUserTrustScore($userId);
            
            return ['success' => true];
        } else {
            if (strlen(trim($adminNotes)) < 5) return ['error' => 'Please provide a reason for rejecting (at least 5 characters).'];
            db_update('users', ['verification_status' => 'rejected'], 'id = ?', [$userId]);
            db_update('kyc_requests', ['status'=>'rejected','admin_notes'=>$adminNotes,'reviewed_by'=>$_SESSION['user']['id'] ?? 0,'reviewed_at'=>date('Y-m-d H:i:s')], 'request_id = ?', [$requestId]);
            notifyUser($userId, 'kyc_rejected', '❌ KYC Rejected', "Your identity verification was not approved.\n\nReason: {$adminNotes}");
            logAudit($_SESSION['user']['id'] ?? 0, 'kyc_rejected', 'user', $userId, "Rejected KYC request {$requestId}. Reason: {$adminNotes}");
            return ['success' => true];
        }
    } catch (Exception $e) { return ['error' => 'Failed to process: ' . $e->getMessage()]; }
}
function ensureKycTables() {
    try {
        db_query("CREATE TABLE IF NOT EXISTS kyc_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id VARCHAR(50) NOT NULL UNIQUE,
            user_id INT NOT NULL,
            document_type VARCHAR(50) NOT NULL,
            document_number VARCHAR(100),
            document_front_path VARCHAR(255),
            document_back_path VARCHAR(255),
            selfie_path VARCHAR(255),
            status VARCHAR(20) DEFAULT 'pending',
            admin_notes TEXT,
            reviewed_by INT,
            reviewed_at DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $cols = array_column(db_get_rows("SHOW COLUMNS FROM users") ?: [], 'Field');
        if (!in_array('verification_status', $cols)) {
            db_query("ALTER TABLE users ADD COLUMN verification_status VARCHAR(20) DEFAULT 'unverified'");
        }
        if (!in_array('verified_at', $cols)) {
            db_query("ALTER TABLE users ADD COLUMN verified_at DATETIME DEFAULT NULL");
        }
    } catch (Exception $e) {}
}
ensureKycTables();

// ============ GDPR ============
function getAccountDeletionRequests() {
    try { return db_get_rows("SELECT r.*, u.name, u.email, u.phone, u.location FROM account_deletion_requests r JOIN users u ON r.user_id = u.id ORDER BY r.requested_at DESC"); }
    catch (Exception $e) { return []; }
}
function processAccountDeletion($requestId, $action) {
    try {
        $request = db_get_row("SELECT * FROM account_deletion_requests WHERE request_id = ?", [$requestId]);
        if (!$request) return ['error' => 'Request not found'];
        $userId = $request['user_id'];
        if ($action === 'approve') {
            $pendingOrders = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status NOT IN ('completed', 'refunded')", [$userId, $userId]);
            if ($pendingOrders > 0) return ['error' => 'User still has pending transactions.'];
            $activeDisputes = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status = 'refund_requested'", [$userId, $userId]);
            if ($activeDisputes > 0) return ['error' => 'User still has active disputes.'];
            db_query("DELETE FROM products WHERE seller_id = ?", [$userId]);
            db_query("DELETE FROM orders WHERE buyer_id = ? OR seller_id = ?", [$userId, $userId]);
            db_query("DELETE FROM conversations WHERE buyer_id = ? OR seller_id = ?", [$userId, $userId]);
            db_query("DELETE FROM notifications WHERE user_id = ?", [$userId]);
            db_query("DELETE FROM messages WHERE sender_id = ? OR receiver_id = ?", [$userId, $userId]);
            db_query("DELETE FROM users WHERE id = ?", [$userId]);
            db_update('account_deletion_requests', ['status'=>'completed','processed_at'=>date('Y-m-d H:i:s'),'processed_by'=>$_SESSION['user']['id'] ?? 0], 'request_id = ?', [$requestId]);
            return ['success' => true];
        } else {
            db_update('account_deletion_requests', ['status'=>'rejected','processed_at'=>date('Y-m-d H:i:s'),'processed_by'=>$_SESSION['user']['id'] ?? 0], 'request_id = ?', [$requestId]);
            return ['success' => true];
        }
    } catch (Exception $e) { return ['error' => 'Failed: ' . $e->getMessage()]; }
}
function getDataDeletionRequests() {
    try { return db_get_rows("SELECT d.*, u.name, u.email, u.phone, u.location FROM data_deletion_requests d JOIN users u ON d.user_id = u.id ORDER BY d.requested_at DESC"); }
    catch (Exception $e) { return []; }
}
function approveDataDeletion($requestId) {
    try {
        $request = db_get_row("SELECT * FROM data_deletion_requests WHERE request_id = ?", [$requestId]);
        if (!$request) return ['error' => 'Request not found'];
        $userId = $request['user_id'];
        $pendingOrders = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status NOT IN ('completed', 'refunded')", [$userId, $userId]);
        if ($pendingOrders > 0) return ['error' => 'User has pending transactions.'];
        $activeDisputes = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status = 'refund_requested'", [$userId, $userId]);
        if ($activeDisputes > 0) return ['error' => 'User has active disputes.'];
        db_update('users', ['name'=>'Deleted User '.$userId,'email'=>'deleted_'.$userId.'@deleted.com','phone'=>'','location'=>'','is_active'=>0,'deleted_at'=>date('Y-m-d H:i:s')], 'id = ?', [$userId]);
        db_query("UPDATE products SET seller_id = 0, is_available = 0, name = CONCAT('Deleted Product ', id) WHERE seller_id = ?", [$userId]);
        db_update('data_deletion_requests', ['status'=>'completed','processed_at'=>date('Y-m-d H:i:s'),'processed_by'=>$_SESSION['user']['id'] ?? 0], 'request_id = ?', [$requestId]);
        return ['success' => true];
    } catch (Exception $e) { return ['error' => 'Failed: ' . $e->getMessage()]; }
}
function rejectDataDeletion($requestId, $reason) {
    try { db_update('data_deletion_requests', ['status'=>'rejected','rejection_reason'=>$reason,'processed_at'=>date('Y-m-d H:i:s'),'processed_by'=>$_SESSION['user']['id'] ?? 0], 'request_id = ?', [$requestId]); return true; }
    catch (Exception $e) { return false; }
}
function getDataExports() {
    try { return db_get_rows("SELECT e.*, u.name, u.email, u.phone, u.location, u.role, u.created_at as user_created_at FROM data_exports e JOIN users u ON e.user_id = u.id ORDER BY e.exported_at DESC"); }
    catch (Exception $e) { return []; }
}

// ============ EXPANDED DATA EXPORT ============
function generateDataExport($userId) {
    try {
        $user = db_get_row("SELECT * FROM users WHERE id = ?", [$userId]);
        if (!$user) return ['error' => 'User not found'];

        // 1. Fetch Core Data
        $orders = db_get_rows("SELECT * FROM orders WHERE buyer_id = ? OR seller_id = ? ORDER BY ordered_at DESC", [$userId, $userId]);
        $products = db_get_rows("SELECT * FROM products WHERE seller_id = ? ORDER BY created_at DESC", [$userId]);
        $messages = db_get_rows("SELECT * FROM messages WHERE sender_id = ? OR receiver_id = ? ORDER BY created_at DESC", [$userId, $userId]);
        $notifications = db_get_rows("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC", [$userId]);
        $auditLogs = db_get_rows("SELECT * FROM audit_logs WHERE user_id = ? OR target_user_id = ? ORDER BY created_at DESC", [$userId, $userId]);
        
        // 2. Fetch Deletion History (Both User Requests and Admin Forced Deletions)
        $deletionHistory = [];
        try { 
            // A. User Requested
            $delReq = db_get_rows("SELECT 'User-Requested Account Deletion' as type, reason, requested_at, status FROM account_deletion_requests WHERE user_id = ? ORDER BY requested_at DESC", [$userId]); 
            $dataReq = db_get_rows("SELECT 'User-Requested Data Anonymization' as type, reason, requested_at, status FROM data_deletion_requests WHERE user_id = ? ORDER BY requested_at DESC", [$userId]); 
            
            // B. Admin Forced Deletions (From Audit Logs)
            $adminDeletes = db_get_rows("SELECT 'Admin-Forced Account Deletion' as type, details as reason, created_at as requested_at, 'completed' as status FROM audit_logs WHERE target_user_id = ? AND action IN ('admin_forced_account_deletion', 'account_deleted')", [$userId]);
            
            // Merge and ensure all keys exist
            $allReqs = array_merge($delReq ?: [], $dataReq ?: [], $adminDeletes ?: []);
            foreach ($allReqs as $r) {
                $deletionHistory[] = [
                    'type' => $r['type'] ?? 'Deletion Request',
                    'reason' => $r['reason'] ?? 'No reason provided',
                    'requested_at' => $r['requested_at'] ?? date('Y-m-d H:i:s'),
                    'status' => $r['status'] ?? 'pending'
                ];
            }
            usort($deletionHistory, function($a, $b) { return strtotime($b['requested_at']) <=> strtotime($a['requested_at']); });
        } catch (Exception $e) {}

        // 3. Fetch other relational data safely
        $reviews = []; $ratings = []; $deliveryNotes = []; $driverTrips = [];
        try { $reviews = db_get_rows("SELECT * FROM reviews WHERE reviewer_id = ? OR reviewee_id = ? ORDER BY created_at DESC", [$userId, $userId]); } catch (Exception $e) {}
        try { $ratings = db_get_rows("SELECT * FROM ratings WHERE rater_user_id = ? OR rated_user_id = ? ORDER BY created_at DESC", [$userId, $userId]); } catch (Exception $e) {}
        try { $deliveryNotes = db_get_rows("SELECT * FROM delivery_notes WHERE seller_id = ? OR buyer_id = ? OR driver_user_id = ? ORDER BY generated_at DESC", [$userId, $userId, $userId]); } catch (Exception $e) {}
        try { 
            $driverRow = db_get_row("SELECT id FROM drivers WHERE user_id = ?", [$userId]);
            if ($driverRow) {
                $driverTrips = db_get_rows("SELECT da.*, o.order_id AS order_num FROM delivery_assignments da LEFT JOIN orders o ON da.order_id = o.id WHERE da.driver_id = ? ORDER BY da.assigned_at DESC", [$driverRow['id']]);
            }
        } catch (Exception $e) {}

        // 4. Build a Master Activity Feed
        $activity = [];
        foreach ($orders as $o) {
            $activity[] = ['at' => $o['ordered_at'], 'type' => 'order', 'summary' => "Order #{$o['order_id']} — " . ($o['buyer_id'] == $userId ? 'Purchased' : 'Sold') . " {$o['product_name']}", 'details' => "Amount: KES {$o['total_amount']}"];
        }
        foreach ($messages as $m) {
            $activity[] = ['at' => $m['created_at'], 'type' => 'message', 'summary' => "Message " . ($m['sender_id'] == $userId ? 'sent' : 'received'), 'details' => substr($m['message'], 0, 100)];
        }
        foreach ($auditLogs as $a) {
            $activity[] = ['at' => $a['created_at'], 'type' => 'audit_log', 'summary' => "Action: {$a['action']}", 'details' => $a['details']];
        }
        foreach ($notifications as $n) {
            $activity[] = ['at' => $n['created_at'], 'type' => 'notification', 'summary' => $n['title'], 'details' => $n['message']];
        }
        
        usort($activity, function($a, $b) {
            return strtotime($b['at'] ?? '1970-01-01') <=> strtotime($a['at'] ?? '1970-01-01');
        });

        // 5. Assemble the final JSON payload
        $data = [
            'export_info' => [
                'export_id' => 'EXP' . date('Ymd') . rand(1000, 9999),
                'exported_at' => date('Y-m-d H:i:s'),
                'exported_by' => $_SESSION['user']['name'] ?? 'System Admin',
                'user_name' => $user['name'],
                'user_email' => $user['email'],
                'purpose' => 'Full GDPR/CCPA Data Export'
            ],
            'user_profile' => $user,
            'orders' => ['total' => count($orders), 'list' => $orders],
            'products' => ['total' => count($products), 'list' => $products],
            'messages' => ['total' => count($messages), 'list' => $messages],
            'notifications' => ['total' => count($notifications), 'list' => $notifications],
            'audit_logs' => ['total' => count($auditLogs), 'list' => $auditLogs],
            'deletion_history' => $deletionHistory, // <--- REMOVED THE 'total'/'list' WRAPPER SO IT MATCHES THE PDF
            'reviews_ratings' => ['reviews' => $reviews, 'ratings' => $ratings],
            'logistics' => ['delivery_notes' => $deliveryNotes, 'driver_trips' => $driverTrips],
            'master_activity_feed' => ['total_events' => count($activity), 'timeline' => $activity]
        ];
                // Generate a unique SHA-256 hash of the entire data array
        $documentHash = hash('sha256', json_encode($data));
        $data['export_info']['document_hash'] = $documentHash;

        $exportId = $data['export_info']['export_id'];
        
        // Save to database WITH the hash
        db_insert('data_exports', [
            'export_id' => $exportId, 
            'user_id' => $userId, 
            'data' => json_encode($data, JSON_PRETTY_PRINT), 
            'format' => 'json', 
            'exported_at' => date('Y-m-d H:i:s'), 
            'created_by' => $_SESSION['user']['id'] ?? 0,
            'file_hash' => $documentHash // <--- NEW: Save it to the DB!
        ]);

        return ['success' => true, 'export_id' => $exportId];
    } catch (Exception $e) {
        return ['error' => 'Failed to generate export: ' . $e->getMessage()];
    }
}
function getCookieConsents() { try { return db_get_rows("SELECT c.*, u.name FROM cookie_consents c LEFT JOIN users u ON c.user_id = u.id ORDER BY c.consented_at DESC"); } catch (Exception $e) { return []; } }
function getCookieConsentStats() {
    try { return ['total'=>db_get_value("SELECT COUNT(*) FROM cookie_consents") ?: 0,'accepted'=>db_get_value("SELECT COUNT(*) FROM cookie_consents WHERE consent_given = 1") ?: 0,'rejected'=>db_get_value("SELECT COUNT(*) FROM cookie_consents WHERE consent_given = 0") ?: 0]; }
    catch (Exception $e) { return ['total'=>0,'accepted'=>0,'rejected'=>0]; }
}
function getDataBreaches() { try { return db_get_rows("SELECT * FROM data_breaches ORDER BY reported_at DESC"); } catch (Exception $e) { return []; } }
function updateBreachStatus($breachId, $status, $resolution = '') {
    try { db_update('data_breaches', ['status'=>$status,'resolution'=>$resolution,'resolved_at'=>$status === 'resolved' ? date('Y-m-d H:i:s') : null,'resolved_by'=>$_SESSION['user']['id'] ?? 0], 'breach_id = ?', [$breachId]); return true; }
    catch (Exception $e) { return false; }
}
function getUserConsents() { try { return db_get_rows("SELECT c.*, u.name FROM user_consents c LEFT JOIN users u ON c.user_id = u.id ORDER BY c.consented_at DESC"); } catch (Exception $e) { return []; } }
function getConsentStats() {
    try { return ['total'=>db_get_value("SELECT COUNT(*) FROM user_consents") ?: 0,'consented'=>db_get_value("SELECT COUNT(*) FROM user_consents WHERE consent_given = 1") ?: 0,'withdrawn'=>db_get_value("SELECT COUNT(*) FROM user_consents WHERE consent_withdrawn = 1") ?: 0]; }
    catch (Exception $e) { return ['total'=>0,'consented'=>0,'withdrawn'=>0]; }
}

// ============ SYSTEM SETTINGS ============
function getSystemSettings() {
    try {
        $settings = db_get_rows("SELECT * FROM system_settings");
        $result = [];
        foreach ($settings as $s) $result[$s['setting_key']] = $s['setting_value'];
        return $result;
    } catch (Exception $e) { return ['maintenance_mode' => '0', 'maintenance_message' => 'Under maintenance.']; }
}
function updateSystemSetting($key, $value) {
    try {
        $existing = db_get_row("SELECT * FROM system_settings WHERE setting_key = ?", [$key]);
        if ($existing) db_update('system_settings', ['setting_value'=>$value,'updated_at'=>date('Y-m-d H:i:s')], 'setting_key = ?', [$key]);
        else db_insert('system_settings', ['setting_key'=>$key,'setting_value'=>$value,'created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')]);
        return true;
    } catch (Exception $e) { return false; }
}
function sendBroadcastMessage($subject, $message, $recipientType = 'all') {
    try {
        $tableCheck = db_get_value("SHOW TABLES LIKE 'broadcast_messages'");
        if (!$tableCheck) {
            db_query("CREATE TABLE IF NOT EXISTS broadcast_messages (id INT AUTO_INCREMENT PRIMARY KEY,broadcast_id VARCHAR(50) NOT NULL UNIQUE,subject VARCHAR(255) NOT NULL,message TEXT NOT NULL,recipient_type VARCHAR(50) DEFAULT 'all',recipient_count INT DEFAULT 0,sent_by INT,sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY (sent_by) REFERENCES users(id))");
        }
        if ($recipientType === 'all') $users = db_get_rows("SELECT id FROM users WHERE is_active = 1");
        elseif ($recipientType === 'farmers') $users = db_get_rows("SELECT id FROM users WHERE role = 'farmer' AND is_active = 1");
        elseif ($recipientType === 'buyers') $users = db_get_rows("SELECT id FROM users WHERE role = 'buyer' AND is_active = 1");
        elseif ($recipientType === 'specialists') $users = db_get_rows("SELECT id FROM users WHERE role = 'specialist' AND is_active = 1");
        else return false;
        $sentCount = 0;
        foreach ($users as $user) { notifyUser($user['id'], 'broadcast', '📢 ' . $subject, $message); $sentCount++; }
        $broadcastId = 'BROAD' . date('Ymd') . rand(1000, 9999);
        try {
            db_insert('broadcast_messages', ['broadcast_id'=>$broadcastId,'subject'=>$subject,'message'=>$message,'recipient_type'=>$recipientType,'recipient_count'=>$sentCount,'sent_by'=>$_SESSION['user']['id'] ?? 0,'sent_at'=>date('Y-m-d H:i:s')]);
        } catch (Exception $e) { error_log("Broadcast insert: " . $e->getMessage()); }
        return $sentCount;
    } catch (Exception $e) { error_log("Broadcast error: " . $e->getMessage()); return false; }
}
function getBroadcastHistory($limit = 20) {
    try { return db_get_rows("SELECT b.*, u.name as sender_name FROM broadcast_messages b JOIN users u ON b.sent_by = u.id ORDER BY b.sent_at DESC LIMIT ?", [$limit]); }
    catch (Exception $e) { return []; }
}

// ============ SYSTEM POLICIES (admin-editable) ============
function ensureSystemPoliciesTable() {
    try {
        db_query("CREATE TABLE IF NOT EXISTS system_policies (
            id INT AUTO_INCREMENT PRIMARY KEY,
            policy_key VARCHAR(50) NOT NULL UNIQUE,
            title VARCHAR(200) NOT NULL,
            content LONGTEXT NOT NULL,
            updated_by INT DEFAULT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    } catch (Exception $e) {}
}
ensureSystemPoliciesTable();

function getPolicy($key, $defaultTitle = '', $defaultContent = '') {
    try {
        $row = db_get_row("SELECT * FROM system_policies WHERE policy_key = ?", [$key]);
        if ($row) return $row;
    } catch (Exception $e) {}
    return ['policy_key'=>$key, 'title'=>$defaultTitle, 'content'=>$defaultContent, 'updated_at'=>null];
}

function savePolicy($key, $title, $content, $userId) {
    try {
        $existing = db_get_row("SELECT id FROM system_policies WHERE policy_key = ?", [$key]);
        if ($existing) {
            db_update('system_policies', ['title'=>$title,'content'=>$content,'updated_by'=>$userId,'updated_at'=>date('Y-m-d H:i:s')], 'policy_key = ?', [$key]);
        } else {
            db_insert('system_policies', ['policy_key'=>$key,'title'=>$title,'content'=>$content,'updated_by'=>$userId,'updated_at'=>date('Y-m-d H:i:s')]);
        }
        return true;
    } catch (Exception $e) { return false; }
}

// ============ REPORTING HELPERS ============
function getSalesReport($startDate = null, $endDate = null) {
    $startDate = $startDate ?: date('Y-m-d', strtotime('-30 days'));
    $endDate = $endDate ?: date('Y-m-d');
    try {
        return db_get_rows("SELECT DATE(ordered_at) as date, COUNT(*) as order_count, COALESCE(SUM(total_amount), 0) as total_sales, COALESCE(SUM(service_fee), 0) as service_fees FROM orders WHERE status IN ('completed','confirmed','dispatched') AND DATE(ordered_at) BETWEEN ? AND ? GROUP BY DATE(ordered_at) ORDER BY date ASC", [$startDate, $endDate]);
    } catch (Exception $e) { return []; }
}
function getUserGrowthReport($startDate = null, $endDate = null) {
    $startDate = $startDate ?: date('Y-m-d', strtotime('-30 days'));
    $endDate = $endDate ?: date('Y-m-d');
    try {
        return db_get_rows("SELECT DATE(created_at) as date, COUNT(*) as new_users FROM users WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY DATE(created_at) ORDER BY date ASC", [$startDate, $endDate]);
    } catch (Exception $e) { return []; }
}
function getProductPerformance($limit = 10) {
    try {
        return db_get_rows("SELECT p.name, p.category, COUNT(o.id) as order_count, COALESCE(SUM(o.quantity), 0) as total_quantity, COALESCE(SUM(o.total_amount), 0) as total_revenue FROM products p LEFT JOIN orders o ON p.id = o.product_id AND o.status = 'completed' GROUP BY p.id ORDER BY total_revenue DESC LIMIT ?", [$limit]);
    } catch (Exception $e) { return []; }
}

// ============ TOP BUYERS (Weekly) ============
function getTopBuyers($limit = 5) {
    try {
        return db_get_rows("
            SELECT u.id, u.name, u.location, u.email,
                   COUNT(o.id) AS completed_orders,
                   COALESCE(SUM(o.total_amount), 0) AS total_spent
            FROM users u
            JOIN orders o ON o.buyer_id = u.id AND o.status = 'completed' AND o.completed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            WHERE u.is_active = 1
            GROUP BY u.id
            ORDER BY total_spent DESC
            LIMIT ?
        ", [$limit]);
    } catch (Exception $e) { return []; }
}

// ============ ORDERS WITH DOCUMENTS ============
function getActiveOrdersWithDN($limit = 100) {
    try {
        return db_get_rows("
            SELECT o.*,
                us.name AS seller_name_display,
                (SELECT dn.note_number FROM delivery_notes dn WHERE dn.order_id = o.id ORDER BY dn.id ASC LIMIT 1) AS dn_number,
                (SELECT dn.generated_at FROM delivery_notes dn WHERE dn.order_id = o.id ORDER BY dn.id ASC LIMIT 1) AS dn_generated_at,
                (SELECT dn.admin_generated FROM delivery_notes dn WHERE dn.order_id = o.id ORDER BY dn.id ASC LIMIT 1) AS dn_admin_generated,
                (SELECT u2.name FROM delivery_assignments da JOIN drivers dr ON da.driver_id = dr.id JOIN users u2 ON dr.user_id = u2.id
                   WHERE da.order_id = o.id AND da.status NOT IN ('cancelled','failed') ORDER BY da.id DESC LIMIT 1) AS driver_name,
                (SELECT dr.vehicle_plate FROM delivery_assignments da JOIN drivers dr ON da.driver_id = dr.id
                   WHERE da.order_id = o.id AND da.status NOT IN ('cancelled','failed') ORDER BY da.id DESC LIMIT 1) AS vehicle_plate
            FROM orders o
            LEFT JOIN users us ON o.seller_id = us.id
            WHERE o.status IN ('payment_held','confirmed','dispatched')
            ORDER BY o.ordered_at DESC
            LIMIT ?
        ", [$limit]) ?: [];
    } catch (Exception $e) {
        error_log("getActiveOrdersWithDN error: " . $e->getMessage());
        return [];
    }
}

function getCompletedOrdersWithGRN($limit = 100) {
    try {
        return db_get_rows("
            SELECT o.*,
                us.name AS seller_name_display,
                (SELECT g.note_number FROM goods_received_notes g WHERE g.order_id = o.id ORDER BY g.id ASC LIMIT 1) AS grn_number,
                (SELECT g.generated_at FROM goods_received_notes g WHERE g.order_id = o.id ORDER BY g.id ASC LIMIT 1) AS grn_generated_at,
                (SELECT g.admin_generated FROM goods_received_notes g WHERE g.order_id = o.id ORDER BY g.id ASC LIMIT 1) AS grn_admin_generated,
                (SELECT dn.note_number FROM delivery_notes dn WHERE dn.order_id = o.id ORDER BY dn.id ASC LIMIT 1) AS dn_number,
                (SELECT u2.name FROM delivery_assignments da JOIN drivers dr ON da.driver_id = dr.id JOIN users u2 ON dr.user_id = u2.id
                   WHERE da.order_id = o.id ORDER BY da.id DESC LIMIT 1) AS driver_name,
                (SELECT dr.vehicle_plate FROM delivery_assignments da JOIN drivers dr ON da.driver_id = dr.id
                   WHERE da.order_id = o.id ORDER BY da.id DESC LIMIT 1) AS vehicle_plate
            FROM orders o
            LEFT JOIN users us ON o.seller_id = us.id
            WHERE o.status = 'completed'
            ORDER BY o.completed_at DESC, o.ordered_at DESC
            LIMIT ?
        ", [$limit]) ?: [];
    } catch (Exception $e) {
        error_log("getCompletedOrdersWithGRN error: " . $e->getMessage());
        return [];
    }
}

// ============ SETTLEMENT DATA FETCH ============
// Safely fetch settlement totals (prevents 500 error if columns are missing)
$pendingSettlementTotal = 0;
$totalSettledToBank = 0;
try {
    // Check if fee_settled column exists first
    $ocols = array_column(db_get_rows("SHOW COLUMNS FROM orders") ?: [], 'Field');
    if (in_array('fee_settled', $ocols)) {
        $pendingSettlementTotal = db_get_value("SELECT COALESCE(SUM(service_fee), 0) FROM orders WHERE status = 'completed' AND completed_at > DATE_SUB(NOW(), INTERVAL 8 HOUR) AND (fee_settled = 0 OR fee_settled IS NULL)") ?: 0;
        $totalSettledToBank = db_get_value("SELECT COALESCE(SUM(service_fee), 0) FROM orders WHERE status = 'completed' AND fee_settled = 1") ?: 0;
    } else {
        // Fallback: If column doesn't exist, assume all completed fees are pending
        $pendingSettlementTotal = db_get_value("SELECT COALESCE(SUM(service_fee), 0) FROM orders WHERE status = 'completed' AND completed_at > DATE_SUB(NOW(), INTERVAL 8 HOUR)") ?: 0;
        $totalSettledToBank = 0;
    }
} catch (Exception $e) {
    error_log("Settlement calculation failed safely: " . $e->getMessage());
}
$totalRevenue = $totalSettledToBank + $pendingSettlementTotal;
$lastCompletion = db_get_value("SELECT MAX(completed_at) FROM orders WHERE status = 'completed'");
$nextSettlementTime = $lastCompletion ? date('Y-m-d H:i:s', strtotime($lastCompletion) + (8 * 3600)) : null;

$success = '';
$error = '';

// ============ POST HANDLERS ============
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $error = "❌ Security validation failed. Please try again.";
    } else {
        $action = $_POST['action'] ?? '';

                // ============ ESCALATION TO SUPER ADMIN ============
        if ($action === 'escalate_to_super_admin' && $role !== 'super_admin') {
            $targetUserId = intval($_POST['user_id']);
            $reason = trim($_POST['reason']);
            
            $targetUser = db_get_row("SELECT name FROM users WHERE id = ?", [$targetUserId]);
            $targetName = $targetUser ? $targetUser['name'] : "User #$targetUserId";
            $adminName = $userName; // The admin making the request
            $adminRole = ucfirst(str_replace('_', ' ', $role));
            
            // Find all Super Admins
            $superAdmins = db_get_rows("SELECT id FROM users WHERE role = 'super_admin' AND is_active = 1");
            
            if (!empty($superAdmins)) {
                foreach ($superAdmins as $sa) {
                    notifyUser($sa['id'], 'escalation', '🚨 Escalation Request from ' . $adminRole, 
                        "{$adminName} needs you to perform an action on user: **{$targetName}**.\n\nReason: {$reason}\n\nPlease go to the Users page to process this.");
                }
                logAudit($userId, 'escalated_to_super_admin', 'user', $targetUserId, "{$adminRole} requested action on {$targetName}. Reason: {$reason}");
                $success = "✅ Request sent to Super Admin.";
            } else {
                $error = "❌ No active Super Admin found to receive the request.";
            }
        }

                // ============ ADMIN MESSAGING ============
        if ($action === 'send_admin_message') {
            $receiverId = intval($_POST['receiver_id']);
            $message = trim($_POST['message']);
            
            if (!empty($message) && $receiverId) {
                db_insert('admin_messages', [
                    'sender_id' => $userId,
                    'receiver_id' => $receiverId,
                    'message' => $message,
                    'created_at' => date('Y-m-d H:i:s')
                ]);
                
                // Notify receiver
                notifyUser($receiverId, 'admin_message', '💬 New Message from ' . $userName, substr($message, 0, 100));
                $success = "✅ Message sent.";
            } else {
                $error = "❌ Message cannot be empty.";
            }
        }

        // ============ ADMIN MANUAL DOCUMENT GENERATION ============
        if ($action === 'admin_manual_lookup_order' && ($role === 'super_admin' || $role === 'admin')) {
            $lookupMode  = $_POST['lookup_mode']  ?? 'order_number';
            $lookupValue = trim($_POST['lookup_value'] ?? '');

            $lookupValue = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\xC2\xA0]/u', '', $lookupValue);
            $lookupValue = trim($lookupValue, " \t\n\r\0\x0B\"'");

                       if ($lookupValue === '') {
                $error = "❌ Please enter a pickup code or order number.";
            } else {
                $foundOrder = null;

                // Safely build the SELECT clause — only include columns that exist
                $safeCols = ['o.*', 'us.name AS seller_name_display', 'ub.name AS buyer_name'];
                try {
                    $ocols = array_column(db_get_rows("SHOW COLUMNS FROM orders") ?: [], 'Field');
                    if (in_array('unit', $ocols))              $safeCols[] = 'o.unit';
                    if (in_array('buyer_collect_code', $ocols)) $safeCols[] = 'o.buyer_collect_code';
                    if (in_array('pickup_code', $ocols))        $safeCols[] = 'o.pickup_code';
                    if (in_array('funds_released', $ocols))     $safeCols[] = 'o.funds_released';
                } catch (Exception $e) {}
                $selectCols = implode(', ', $safeCols);

                if ($lookupMode === 'pickup_code') {
                    $foundOrder = db_get_row(
                        "SELECT {$selectCols}
                         FROM orders o
                         LEFT JOIN users us ON o.seller_id = us.id
                         LEFT JOIN users ub ON o.buyer_id  = ub.id
                         WHERE UPPER(TRIM(o.pickup_code)) = UPPER(?) LIMIT 1",
                        [$lookupValue]
                    );
                } else {
                    $foundOrder = db_get_row(
                        "SELECT {$selectCols}
                         FROM orders o
                         LEFT JOIN users us ON o.seller_id = us.id
                         LEFT JOIN users ub ON o.buyer_id  = ub.id
                         WHERE UPPER(TRIM(o.order_id)) = UPPER(?) LIMIT 1",
                        [$lookupValue]
                    );
                    if (!$foundOrder) {
                        $foundOrder = db_get_row(
                            "SELECT {$selectCols}
                             FROM orders o
                             LEFT JOIN users us ON o.seller_id = us.id
                             LEFT JOIN users ub ON o.buyer_id  = ub.id
                             WHERE o.order_id LIKE ? LIMIT 1",
                            ['%' . $lookupValue . '%']
                        );
                    }
                    if (!$foundOrder && is_numeric($lookupValue)) {
                        $foundOrder = db_get_row(
                            "SELECT {$selectCols}
                             FROM orders o
                             LEFT JOIN users us ON o.seller_id = us.id
                             LEFT JOIN users ub ON o.buyer_id  = ub.id
                             WHERE o.id = ? LIMIT 1",
                            [(int)$lookupValue]
                        );
                    }
                }

                if (!$foundOrder) {
                    $error = "❌ No order found matching " . ($lookupMode === 'pickup_code' ? 'pickup code' : 'order number') . " <strong>" . htmlspecialchars($lookupValue) . "</strong>. Check the value and try again.";
                    unset($_SESSION['admin_lookup_order_id']);
                } else {
                    // Ensure keys exist even if column doesn't (prevents "undefined array key" fatals)
                    $foundOrder['buyer_collect_code'] = $foundOrder['buyer_collect_code'] ?? '';
                    $foundOrder['unit']               = $foundOrder['unit']               ?? '';
                    $foundOrder['pickup_code']        = $foundOrder['pickup_code']        ?? '';
                    $foundOrder['buyer_name']         = $foundOrder['buyer_name']         ?? '—';

                    $_SESSION['admin_lookup_order_id'] = (int)$foundOrder['id'];
                    $isCompleted   = ($foundOrder['status'] === 'completed') || !empty($foundOrder['funds_released']);
                    $lifecycle     = $isCompleted ? 'COMPLETED' : 'ACTIVE';
                    $lifecycleIcon = $isCompleted ? '✅' : '🚚';
                    $success = "{$lifecycleIcon} <strong>{$lifecycle}</strong> order found: <strong>" . htmlspecialchars($foundOrder['order_id']) . "</strong> — " . htmlspecialchars($foundOrder['product_name']) . ". Review below to generate documents.";
                }
            }
        }

        if ($action === 'admin_clear_lookup' && ($role === 'super_admin' || $role === 'admin')) {
            unset($_SESSION['admin_lookup_order_id']);
        }

        if ($action === 'admin_generate_dn' && ($role === 'super_admin' || $role === 'admin')) {
            $orderPk          = (int)($_POST['order_pk'] ?? 0);
            $adminReason      = trim($_POST['admin_reason'] ?? '');
            $conditionSeller  = in_array($_POST['condition_seller'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_seller'] : 'good';
            $conditionDriver  = in_array($_POST['condition_driver'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_driver'] : 'good';

            $order = db_get_row("SELECT o.*, us.name AS seller_name, ub.name AS buyer_name FROM orders o LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE o.id = ?", [$orderPk]);
            $orderIsCompleted = $order && (($order['status'] === 'completed') || !empty($order['funds_released']));
            if (!$order) {
                $error = "❌ Order not found.";
            } elseif (!in_array($order['status'], ['dispatched', 'confirmed', 'completed'], true)) {
                $error = "❌ A Delivery Note can only be generated once the order has been DISPATCHED. Current status: " . htmlspecialchars($order['status']) . ".";
            } elseif (strlen($adminReason) < 5) {
                $error = "❌ Please provide a reason for manual generation (at least 5 characters).";
            } else {
                $driverUserId = 0;
                $assignmentId = 0;
                $da = db_get_row("SELECT da.id, d.user_id AS driver_user_id FROM delivery_assignments da JOIN drivers d ON da.driver_id = d.id WHERE da.order_id = ? ORDER BY da.id DESC LIMIT 1", [$orderPk]);
                if ($da) {
                    $assignmentId = (int)$da['id'];
                    $driverUserId = (int)$da['driver_user_id'];
                }

                                // Check if driver already generated a DN for this order
                $existingDn = db_get_row("SELECT id, generated_by_role FROM delivery_notes WHERE order_id = ? ORDER BY id ASC LIMIT 1", [$orderPk]);
                $isCopy = $existingDn ? 1 : 0;
                $originalId = $existingDn ? (int)$existingDn['id'] : null;

                $note = generateDeliveryNote($orderPk, $assignmentId, $driverUserId, $conditionSeller, $conditionDriver);
                if (!$note || !empty($note['error'])) {
                    $error = "❌ Could not generate Delivery Note: " . htmlspecialchars($note['error'] ?? 'unknown');
                } else {
                    // Columns guaranteed by top-of-file schema self-heal.
                    try {
                        db_update('delivery_notes',
                            ['admin_generated' => 1, 'admin_generation_reason' => $adminReason],
                            'id = ?', [$note['id']]
                        );
                        db_update('delivery_notes',
                            ['generated_by_role' => 'admin', 'is_copy' => $isCopy, 'original_id' => $originalId],
                            'id = ?', [$note['id']]
                        );
                    } catch (Exception $e) {
                        error_log("Admin DN metadata update failed: " . $e->getMessage());
                    }

                    logAudit($userId, 'admin_manual_dn_generated', 'delivery_note', $note['id'],
                        "Order #{$order['order_id']} — admin DN {$note['note_number']}. Reason: {$adminReason}");

                    try {
                        notifyUser($order['seller_id'], 'delivery_note_ready', '📄 Delivery Note issued (Admin)', "Admin generated DN {$note['note_number']} for order #{$order['order_id']}.\nReason: {$adminReason}");
                        notifyUser($order['buyer_id'],  'delivery_note_ready', '📄 Delivery Note issued (Admin)', "Admin generated DN {$note['note_number']} for order #{$order['order_id']}.");
                    } catch (Exception $e) {}

                    $copyTag = $isCopy ? " <span class='badge badge-warning'>COPY</span>" : "";
                    $success = "✅ Delivery Note <strong>{$note['note_number']}</strong>{$copyTag} generated. <a href='note.php?type=delivery&id={$note['id']}&hash={$note['hash']}' target='_blank' class='btn btn-primary btn-sm' style='margin-left:.5rem'><i class='fas fa-eye'></i> View / Print</a>";
                    unset($_SESSION['admin_lookup_order_id']);
                }
            }
        }

        if ($action === 'admin_generate_grn' && ($role === 'super_admin' || $role === 'admin')) {
            $orderPk          = (int)($_POST['order_pk'] ?? 0);
            $adminReason      = trim($_POST['admin_reason'] ?? '');
            $conditionBuyer   = in_array($_POST['condition_buyer'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_buyer'] : 'good';
            $conditionDriver  = in_array($_POST['condition_driver'] ?? 'good', ['good','fair','poor','damaged'], true) ? $_POST['condition_driver'] : 'good';

            $order = db_get_row("SELECT o.*, us.name AS seller_name, ub.name AS buyer_name FROM orders o LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE o.id = ?", [$orderPk]);
            $orderIsCompleted = $order && (($order['status'] === 'completed') || !empty($order['funds_released']));
            if (!$order) {
                $error = "❌ Order not found.";
            } elseif (!in_array($order['status'], ['confirmed', 'completed'], true)) {
                $error = "❌ A Goods Received Note can only be generated once the order has been CONFIRMED. Current status: " . htmlspecialchars($order['status']) . ".";
            } elseif (strlen($adminReason) < 5) {
                $error = "❌ Please provide a reason for manual generation (at least 5 characters).";
            } else {
                $driverUserId = 0;
                $assignmentId = 0;
                $da = db_get_row("SELECT da.id, d.user_id AS driver_user_id FROM delivery_assignments da JOIN drivers d ON da.driver_id = d.id WHERE da.order_id = ? ORDER BY da.id DESC LIMIT 1", [$orderPk]);
                if ($da) {
                    $assignmentId = (int)$da['id'];
                    $driverUserId = (int)$da['driver_user_id'];
                }

                                $existingGrn = db_get_row("SELECT id, generated_by_role FROM goods_received_notes WHERE order_id = ? ORDER BY id ASC LIMIT 1", [$orderPk]);
                $isCopy = $existingGrn ? 1 : 0;
                $originalId = $existingGrn ? (int)$existingGrn['id'] : null;

                $note = generateGoodsReceivedNote($orderPk, $assignmentId, $driverUserId, $conditionBuyer, $conditionDriver);
                if (!$note || !empty($note['error'])) {
                    $error = "❌ Could not generate GRN: " . htmlspecialchars($note['error'] ?? 'unknown');
                } else {
                    // Columns guaranteed by top-of-file schema self-heal.
                    try {
                        db_update('goods_received_notes',
                            ['admin_generated' => 1, 'admin_generation_reason' => $adminReason],
                            'id = ?', [$note['id']]
                        );
                        db_update('goods_received_notes',
                            ['generated_by_role' => 'admin', 'is_copy' => $isCopy, 'original_id' => $originalId],
                            'id = ?', [$note['id']]
                        );
                    } catch (Exception $e) {
                        error_log("Admin GRN metadata update failed: " . $e->getMessage());
                    }

                    logAudit($userId, 'admin_manual_grn_generated', 'goods_received_note', $note['id'],
                        "Order #{$order['order_id']} — admin GRN {$note['note_number']}. Reason: {$adminReason}");

                    try {
                        notifyUser($order['seller_id'], 'receipt_ready', '✅ GRN issued (Admin)', "Admin generated GRN {$note['note_number']} for order #{$order['order_id']}.\nReason: {$adminReason}");
                        notifyUser($order['buyer_id'],  'receipt_ready', '✅ GRN issued (Admin)', "Admin generated GRN {$note['note_number']} for order #{$order['order_id']}.");
                    } catch (Exception $e) {}

                    $copyTag = $isCopy ? " <span class='badge badge-warning'>COPY</span>" : "";
                    $success = "✅ Goods Received Note <strong>{$note['note_number']}</strong>{$copyTag} generated. <a href='note.php?type=receipt&id={$note['id']}&hash={$note['hash']}' target='_blank' class='btn btn-warning btn-sm' style='margin-left:.5rem'><i class='fas fa-eye'></i> View / Print</a>";
                    unset($_SESSION['admin_lookup_order_id']);
                }
            }
        }
        // ============ END ADMIN MANUAL DOCUMENT GENERATION ============

                // ============ KYC ACTIONS ============
        if ($action === 'process_kyc_request' && ($role === 'admin' || $role === 'super_admin' || $role === 'county_admin')) {
            $requestId = $_POST['request_id'] ?? '';
            $decision = $_POST['decision'] ?? '';
            $notes = trim($_POST['admin_notes'] ?? '');
            
            if ($decision === 'recommend' && $role !== 'super_admin') {
                // Fetch KYC request details
                $kycReq = db_get_row("SELECT k.*, u.name as user_name FROM kyc_requests k JOIN users u ON k.user_id = u.id WHERE k.request_id = ?", [$requestId]);
                
                if ($kycReq) {
                    // Notify all Super Admins
                    $superAdmins = db_get_rows("SELECT id FROM users WHERE role = 'super_admin' AND is_active = 1");
                    foreach ($superAdmins as $sa) {
                        notifyUser($sa['id'], 'kyc_recommendation', '🪪 KYC Approval Recommended', 
                            "{$userName} has reviewed the KYC for {$kycReq['user_name']} and recommends approval.\n\nNotes: {$notes}\n\nPlease go to KYC Verification to give final approval.");
                    }
                    logAudit($userId, 'kyc_recommended', 'user', $kycReq['user_id'], "Recommended KYC approval. Notes: {$notes}");
                    $success = "✅ Recommendation sent to Super Admin. They will give final approval.";
                } else {
                    $error = "❌ KYC Request not found.";
                }
            } elseif (in_array($decision, ['approve', 'reject'], true)) {
                if ($decision === 'approve' && $role !== 'super_admin') {
                    $error = "❌ Only the Super Admin can give final KYC approval.";
                } else {
                    $result = processKycRequest($requestId, $decision, $notes);
                    if (isset($result['error'])) $error = "❌ " . $result['error'];
                    else $success = ($decision === 'approve') ? "✅ KYC approved. User notified." : "✅ KYC rejected. User notified.";
                }
            }
        }

        // ============ MANUAL SETTLEMENT TRIGGER ============
        if ($action === 'trigger_settlement' && $role === 'super_admin') {
            $result = processPlatformSettlements(0);
            if ($result['count'] > 0) {
                $success = "✅ Manual settlement triggered! KES " . number_format($result['amount'], 2) . " sent to bank.";
            } else {
                $success = "ℹ️ No pending funds to settle at this time.";
            }
        }

        // ============ SYSTEM SETTINGS ACTIONS ============
        if ($action === 'update_system_setting' && $role === 'super_admin') {
            $key = $_POST['setting_key'] ?? '';
            $value = $_POST['setting_value'] ?? '';
            if ($key && updateSystemSetting($key, $value)) {
                logAudit($userId, 'system_setting_updated', 'system', $key, "Changed to: {$value}");
                $success = "✅ Setting '{$key}' updated.";
            } else $error = "❌ Failed to update setting.";
        }

        // ============ GET LATEST UPDATES (Real-time polling) ============
        if ($action === 'get_latest_updates' && $isLoggedIn) {
            $lastCheck = isset($_POST['last_check']) ? $_POST['last_check'] : date('Y-m-d H:i:s', strtotime('-5 seconds'));
            $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 20;
            $newNotifications = db_get_rows("SELECT * FROM notifications WHERE user_id = ? AND created_at > ? ORDER BY created_at DESC LIMIT ?", [$userId, $lastCheck, $limit]);
            $newOrders = db_get_rows("SELECT o.*, u.name as buyer_name, p.name as product_name FROM orders o JOIN users u ON o.buyer_id = u.id JOIN products p ON o.product_id = p.id WHERE o.status = 'pending_payment' AND o.ordered_at > ? ORDER BY o.ordered_at DESC LIMIT ?", [$lastCheck, $limit]);
            $newDisputes = db_get_rows("SELECT o.*, u.name as buyer_name, p.name as product_name FROM orders o JOIN users u ON o.buyer_id = u.id JOIN products p ON o.product_id = p.id WHERE o.status = 'refund_requested' AND o.dispute_at > ? ORDER BY o.dispute_at DESC LIMIT ?", [$lastCheck, $limit]);
            $newProducts = db_get_rows("SELECT p.*, u.name as seller_name FROM products p JOIN users u ON p.seller_id = u.id WHERE (p.is_verified = 0 OR p.is_verified IS NULL) AND p.created_at > ? ORDER BY p.created_at DESC LIMIT ?", [$lastCheck, $limit]);
            $newUsers = db_get_rows("SELECT id, name, email, role, created_at FROM users WHERE created_at > ? ORDER BY created_at DESC LIMIT ?", [$lastCheck, $limit]) ?: [];
            $pendingRoleUsersAjax = db_get_rows("SELECT id, name, email, phone, location, created_at FROM users WHERE role = 'pending' AND created_at > ? ORDER BY created_at DESC LIMIT 20", [$lastCheck]) ?: [];
            $pendingRoleCountAjax = (int) (db_get_value("SELECT COUNT(*) FROM users WHERE role = 'pending'") ?: 0);
            $newIdc = db_get_rows("SELECT * FROM identity_change_requests WHERE status = 'pending' AND created_at > ? ORDER BY created_at DESC LIMIT ?", [$lastCheck, $limit]);
            $newKyc = db_get_rows("SELECT k.*, u.name as user_name FROM kyc_requests k JOIN users u ON k.user_id = u.id WHERE k.status = 'pending' AND k.created_at > ? ORDER BY k.created_at DESC LIMIT ?", [$lastCheck, $limit]);
            $newDriverMsgs = [];
            try { $newDriverMsgs = db_get_rows("SELECT dm.*, dr.vehicle_plate, u.name AS driver_name FROM driver_messages dm JOIN drivers dr ON dm.driver_id = dr.id JOIN users u ON dr.user_id = u.id WHERE dm.sender_role='driver' AND dm.is_read = 0 AND dm.created_at > ? ORDER BY dm.created_at DESC LIMIT ?", [$lastCheck, $limit]); } catch (Exception $e) {}
            $newCancels = [];
            try { $newCancels = db_get_rows("SELECT da.*, o.order_id AS order_num, u.name AS driver_name FROM delivery_assignments da JOIN orders o ON da.order_id = o.id JOIN drivers dr ON da.driver_id = dr.id JOIN users u ON dr.user_id = u.id WHERE da.status = 'cancel_requested' AND da.cancel_requested_at > ? ORDER BY da.cancel_requested_at DESC LIMIT ?", [$lastCheck, $limit]); } catch (Exception $e) {}
            $pendingCancelCount = 0;
            try { $pendingCancelCount = (int) db_get_value("SELECT COUNT(*) FROM delivery_assignments WHERE status = 'cancel_requested'") ?: 0; } catch (Exception $e) {}
            $pendingKycCount = 0;
            try { $pendingKycCount = (int) db_get_value("SELECT COUNT(*) FROM kyc_requests WHERE status = 'pending'") ?: 0; } catch (Exception $e) {}

            header('Content-Type: application/json');
            echo json_encode([
                'success' => true, 'notifications' => $newNotifications, 'orders' => $newOrders, 'disputes' => $newDisputes,
                'products' => $newProducts, 'users' => $newUsers, 'identity_changes' => $newIdc, 'kyc_requests' => $newKyc,
                'driver_messages' => $newDriverMsgs, 'cancel_requests' => $newCancels, 'unread_count' => getUnreadCount($userId),
                'pending_payments' => db_get_value("SELECT COUNT(*) FROM orders WHERE status = 'pending_payment'") ?: 0,
                'pending_products' => db_get_value("SELECT COUNT(*) FROM products WHERE is_available = 1 AND (is_verified = 0 OR is_verified IS NULL)") ?: 0,
                'total_disputes' => db_get_value("SELECT COUNT(*) FROM orders WHERE status = 'refund_requested'") ?: 0,
                'pending_identity_changes' => db_get_value("SELECT COUNT(*) FROM identity_change_requests WHERE status = 'pending'") ?: 0,
                'pending_kyc' => $pendingKycCount,
                'pending_cancel_requests' => $pendingCancelCount,
                'pending_role_users' => $pendingRoleUsersAjax,
                'pending_role_count' => $pendingRoleCountAjax,
                'timestamp' => date('Y-m-d H:i:s')
            ]);
            exit;
        }

        // ============ REVIEW CANCEL REQUEST ============
        if ($action === 'review_cancel_request' && ($role === 'admin' || $role === 'super_admin')) {
            $aid = (int)($_POST['assignment_id'] ?? 0);
            $decision = $_POST['decision'] ?? '';
            $adminNotes = trim($_POST['admin_notes'] ?? '');
            $row = db_get_row("SELECT da.*, o.order_id AS order_num, dr.user_id AS driver_user_id FROM delivery_assignments da JOIN orders o ON da.order_id = o.id JOIN drivers dr ON da.driver_id = dr.id WHERE da.id = ? AND da.status = 'cancel_requested'", [$aid]);
            if (!$row) {
                $error = "❌ Cancel request not found or already processed.";
            } elseif ($decision === 'approve') {
                $updates = ['status' => 'cancelled'];
                if (in_array('cancelled_at', array_column(db_get_rows("SHOW COLUMNS FROM delivery_assignments") ?: [], 'Field'))) {
                    $updates['cancelled_at'] = date('Y-m-d H:i:s');
                }
                db_update('delivery_assignments', $updates, 'id = ?', [$aid]);
                if (!empty($row['driver_user_id'])) {
                    notifyUser($row['driver_user_id'], 'cancel_approved', '✅ Cancellation Approved', "Your cancellation request for Order #{$row['order_num']} has been approved." . ($adminNotes ? "\n\nAdmin notes: {$adminNotes}" : ""));
                }
                logAudit($userId, 'driver_cancel_approved', 'delivery_assignment', $aid, "Approved cancel for order #{$row['order_num']}" . ($adminNotes ? ". Notes: {$adminNotes}" : ""));
                $success = "✅ Cancellation approved for Order #{$row['order_num']}. Driver notified.";
            } elseif ($decision === 'reject') {
                db_update('delivery_assignments', ['status' => 'accepted', 'cancel_requested_at' => null, 'cancel_reason' => null], 'id = ?', [$aid]);
                if (!empty($row['driver_user_id'])) {
                    notifyUser($row['driver_user_id'], 'cancel_rejected', '❌ Cancellation Rejected', "Your cancellation request for Order #{$row['order_num']} was rejected. Please continue the delivery." . ($adminNotes ? "\n\nAdmin notes: {$adminNotes}" : ""));
                }
                logAudit($userId, 'driver_cancel_rejected', 'delivery_assignment', $aid, "Rejected cancel for order #{$row['order_num']}" . ($adminNotes ? ". Notes: {$adminNotes}" : ""));
                $success = "❌ Cancellation rejected. Driver notified.";
            } else {
                $error = "❌ Invalid decision.";
            }
        }

        // ============ MARKET PRICES ACTIONS ============
        if ($action === 'add_market_price') {
            $data = ['product_name'=>trim($_POST['product_name'] ?? ''),'category'=>$_POST['category'] ?? 'crops','min_price'=>$_POST['min_price'] ?? 0,'max_price'=>$_POST['max_price'] ?? 0,'avg_price'=>$_POST['avg_price'] ?? 0,'unit'=>trim($_POST['unit'] ?? 'kg'),'market_location'=>trim($_POST['market_location'] ?? ''),'county'=>trim($_POST['county'] ?? '')];
            if (empty($data['product_name']) || empty($data['unit'])) $error = "❌ Product name and unit are required.";
            elseif (empty($data['county'])) $error = "❌ County is required.";
            elseif ($data['min_price'] > $data['max_price']) $error = "❌ Min price cannot be greater than max price.";
            else {
                $existing = db_get_row("SELECT id FROM market_prices WHERE product_name = ? AND county = ? LIMIT 1", [$data['product_name'], $data['county']]);
                $result = addMarketPrice($data);
                if ($result !== false) {
                    if ($existing) { logAudit($userId, 'market_price_updated', 'market_price', $existing['id'], "Updated: {$data['product_name']} in {$data['county']}"); $success = "✅ <strong>{$data['product_name']}</strong> in <strong>{$data['county']}</strong> already existed — updated."; }
                    else { logAudit($userId, 'market_price_added', 'market_price', $data['product_name'], "Added: {$data['product_name']} in {$data['county']}"); $success = "✅ <strong>{$data['product_name']}</strong> added to the ticker for <strong>{$data['county']}</strong>."; }
                } else $error = "❌ Failed to save market price.";
            }
        }
        if ($action === 'update_market_price') {
            $priceId = intval($_POST['price_id'] ?? 0);
            $existing = getMarketPriceById($priceId);
            if (!$existing) $error = "❌ Market price not found.";
            else {
                $data = ['product_name'=>$_POST['product_name'] ?? $existing['product_name'],'category'=>$_POST['category'] ?? $existing['category'],'min_price'=>$_POST['min_price'] ?? $existing['min_price'],'max_price'=>$_POST['max_price'] ?? $existing['max_price'],'avg_price'=>$_POST['avg_price'] ?? $existing['avg_price'],'unit'=>$_POST['unit'] ?? $existing['unit'],'market_location'=>$_POST['market_location'] ?? $existing['market_location'],'county'=>$_POST['county'] ?? $existing['county']];
                if ($data['min_price'] > $data['max_price']) $error = "❌ Min price cannot be greater than max price.";
                elseif (updateMarketPrice($priceId, $data)) { logAudit($userId, 'market_price_updated', 'market_price', $priceId, "Updated: {$data['product_name']}"); $success = "✅ Market price updated!"; }
                else $error = "❌ Failed to update market price.";
            }
        }
        if ($action === 'delete_market_price') {
            $priceId = intval($_POST['price_id'] ?? 0);
            $existing = getMarketPriceById($priceId);
            if (!$existing) $error = "❌ Market price not found.";
            elseif (deleteMarketPrice($priceId)) { logAudit($userId, 'market_price_deleted', 'market_price', $priceId, "Deleted: {$existing['product_name']}"); $success = "✅ Market price removed."; }
            else $error = "❌ Failed to delete.";
        }
        if ($action === 'cleanup_market_duplicates') {
            if (cleanupMarketPriceDuplicates()) { logAudit($userId, 'market_prices_cleaned', 'market_price', '', "Ran duplicate cleanup"); $success = "✅ Duplicate cleanup complete."; }
            else $error = "❌ Failed to clean up duplicates.";
        }

        // ============ BROADCAST ============
        if ($action === 'send_broadcast') {
            $subject = trim($_POST['subject'] ?? 'Important Announcement');
            $message = trim($_POST['message'] ?? '');
            $recipientType = $_POST['recipient_type'] ?? 'all';
            if (empty($message)) $error = "❌ Please enter a message.";
            else {
                $sentCount = sendBroadcastMessage($subject, $message, $recipientType);
                if ($sentCount !== false && $sentCount > 0) { logAudit($userId, 'broadcast_sent', 'broadcast', $subject, "Broadcast to {$recipientType} ({$sentCount} users)"); $success = "✅ Broadcast sent to {$sentCount} users!"; }
                elseif ($sentCount === 0) $success = "✅ Broadcast saved. No active users to notify.";
                else $error = "❌ Failed to send broadcast.";
            }
        }

        // ============ TOP BUYER SHOUTOUT ============
        if ($action === 'send_top_buyer_shoutout') {
            $topBuyerId = (int)($_POST['top_buyer_id'] ?? 0);
            $customMessage = trim($_POST['custom_message'] ?? '');
            if (!$topBuyerId) $error = "❌ No buyer selected.";
            else {
                $buyer = db_get_row("SELECT name FROM users WHERE id = ? AND is_active = 1", [$topBuyerId]);
                if (!$buyer) $error = "❌ Buyer not found or inactive.";
                else {
                    $buyerId = (int)$buyer['id'];
                    $buyerFirstName = explode(' ', trim($buyer['name']))[0];

                    $spectatorTitle = $customMessage !== '' ? $customMessage : "🏆 " . $buyerFirstName . " is our Top Buyer!";
                    $spectatorBody  = "We're thrilled to celebrate " . $buyer['name'] . " — one of SmartFarm's top buyers this week! 🎉\n\nYour continued support of our farmers makes a real difference. Thank you for being part of the SmartFarm community.";

                    $personalTitle  = "🏆 You are a Top Buyer!";
                    $personalBody   = "Congratulations! You've been recognised as one of SmartFarm's top buyers this week. Thank you for supporting our farmers. Keep going! 🌾";

                    $shoutoutPayload = json_encode([
                        'user_id'         => $buyerId,
                        'user_name'       => $buyer['name'],
                        'buyer_name'      => $buyer['name'],
                        'title'           => $spectatorTitle,
                        'message'         => $spectatorBody,
                        'personal_title'  => $personalTitle,
                        'personal_message'=> $personalBody,
                        'created_at'      => date('Y-m-d H:i:s')
                    ]);
                    updateSystemSetting('active_global_shoutout', $shoutoutPayload);

                    notifyUser($buyerId, 'shoutout_celebrated', $personalTitle, $personalBody);
                $countyFilter = getCountySQL('u');
                  // Fetching all users
$allUsers = db_get_rows("SELECT * FROM users u WHERE 1=1 {$countyFilter} ORDER BY created_at DESC");
                    foreach ($allUsers as $u) { notifyUser($u['id'], 'broadcast', $spectatorTitle, $spectatorBody); }

                    logAudit($userId, 'top_buyer_shoutout', 'user', $buyerId, "Sent global shoutout for buyer {$buyer['name']}");
                    $success = "🎉 Global Shoutout activated! It will now appear on every user's dashboard. The celebrated user sees a personal message; everyone else sees a public celebration.";
                }
            }
        }

        // ============ POLICY SAVE ============
        if ($action === 'save_policy' && ($role === 'super_admin' || $role === 'admin')) {
            $key = $_POST['policy_key'] ?? '';
            $title = trim($_POST['policy_title'] ?? '');
            $content = $_POST['policy_content'] ?? '';
            $allowed = ['terms','privacy','cookies','gdpr'];
            if (!in_array($key, $allowed, true)) $error = "❌ Invalid policy key.";
            elseif ($title === '') $error = "❌ Title is required.";
            else {
                if (savePolicy($key, $title, $content, $userId)) {
                    logAudit($userId, 'policy_saved', 'policy', $key, "Saved policy: {$title}");
                    $success = "✅ Policy '{$title}' saved. The public page now reflects these changes.";
                } else $error = "❌ Failed to save policy.";
            }
        }

        // ============ MAINTENANCE MODE ============
        if ($action === 'toggle_maintenance') {
            $enabled = intval($_POST['maintenance_enabled'] ?? 0) ? 1 : 0;
            $message = trim($_POST['maintenance_message'] ?? 'Under maintenance. Please check back later.');
            if ($message === '') $message = 'Under maintenance. Please check back later.';
            updateSystemSetting('maintenance_mode', $enabled);
            updateSystemSetting('maintenance_message', $message);
            updateSystemSetting('maintenance_updated_at', date('Y-m-d H:i:s'));
            $users = db_get_rows("SELECT id FROM users WHERE is_active = 1 AND is_banned = 0");
            if ($enabled) {
                foreach ($users as $user) notifyUser($user['id'], 'maintenance', '🔧 Maintenance Mode Enabled', "The system is currently under maintenance.\n\n{$message}");
                logAudit($userId, 'maintenance_enabled', 'system', '', "Admin enabled maintenance");
                $success = "✅ Maintenance mode enabled. " . count($users) . " users notified.";
            } else {
                foreach ($users as $user) notifyUser($user['id'], 'maintenance', '✅ System Back Online', "The system is back online.");
                logAudit($userId, 'maintenance_disabled', 'system', '', "Admin disabled maintenance");
                $success = "✅ Maintenance mode disabled. " . count($users) . " users notified.";
            }
        }

        // ============ VERIFY/REJECT PAYMENT ============
        if ($action === 'verify_payment') {
            $orderId = intval($_POST['order_id']);
            $order = db_get_row("SELECT * FROM orders WHERE id = ?", [$orderId]);
            if ($order && $order['status'] === 'pending_payment') {
                $pickupCode = !empty($order['pickup_code']) ? $order['pickup_code'] : strtoupper(substr(md5(uniqid('pc', true)), 0, 6));
                db_update('orders', [
                    'status'             => 'payment_held',
                    'payment_verified'   => 1,
                    'payment_status'     => 'verified',
                    'pickup_code'        => $pickupCode,
                    'escrow_hold_until'  => date('Y-m-d H:i:s', strtotime('+24 hours'))
                ], 'id = ?', [$orderId]);
                logAudit($userId, 'payment_verified', 'order', $order['order_id'], "Admin verified payment. Pickup code: {$pickupCode}");
                notifyUser($order['buyer_id'], 'payment_verified', '✅ Payment Verified', "Your payment for order #{$order['order_id']} has been verified. Funds are now in ESCROW.");
                notifyUser($order['seller_id'], 'payment_verified', '✅ Payment Verified — You can dispatch', "Buyer's payment for order #{$order['order_id']} has been verified.\n\n🔑 Your Pickup Code: {$pickupCode}\n\nGive this code to the driver when he arrives to collect the goods.");
                $success = "✅ Payment verified! Pickup code: <strong>{$pickupCode}</strong>. Funds are now in ESCROW.";
            } else $error = "❌ Order not found or already processed.";
        }
        if ($action === 'reject_payment') {
            $orderId = intval($_POST['order_id']);
            $order = db_get_row("SELECT * FROM orders WHERE id = ?", [$orderId]);
            if ($order && $order['status'] === 'pending_payment') {
                $reason = trim($_POST['reason'] ?? 'Payment verification failed.');
                db_update('orders', ['status'=>'refunded','payment_verified'=>0], 'id = ?', [$orderId]);
                $product = db_get_row("SELECT * FROM products WHERE id = ?", [$order['product_id']]);
                if ($product) db_update('products', ['quantity'=>$product['quantity'] + $order['quantity']], 'id = ?', [$order['product_id']]);
                logAudit($userId, 'payment_rejected', 'order', $order['order_id'], "Reason: {$reason}");
                notifyUser($order['buyer_id'], 'payment_rejected', '❌ Payment Rejected', "Your payment for order #{$order['order_id']} was not verified.\nReason: {$reason}");
                $success = "❌ Payment rejected. Buyer notified.";
            } else $error = "❌ Order not found or already processed.";
        }

        // ============ VERIFY/REJECT PRODUCT ============
        if ($action === 'verify_product') {
            $productId = intval($_POST['product_id']);
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product) {
                db_update('products', ['is_verified'=>1,'verified_at'=>date('Y-m-d H:i:s'),'verified_by'=>$userId], 'id = ?', [$productId]);
                logAudit($userId, 'product_verified', 'product', $productId, "Verified: {$product['name']}");
                notifyUser($product['seller_id'], 'product_verified', '✅ Product Verified', "Your product \"{$product['name']}\" has been verified.");
                $success = "✅ Product verified!";
            } else $error = "❌ Product not found.";
        }
        if ($action === 'reject_product') {
            $productId = intval($_POST['product_id']);
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product) {
                $reason = trim($_POST['reason'] ?? 'Does not meet guidelines.');
                db_update('products', ['is_verified'=>0,'is_available'=>0,'rejection_reason'=>$reason], 'id = ?', [$productId]);
                logAudit($userId, 'product_rejected', 'product', $productId, "Reason: {$reason}");
                notifyUser($product['seller_id'], 'product_rejected', '❌ Product Rejected', "Your product \"{$product['name']}\" was not approved.\nReason: {$reason}");
                $success = "❌ Product rejected. Seller notified.";
            } else $error = "❌ Product not found.";
        }

        // ============ USER MANAGEMENT ============
        if ($action === 'toggle_user_status') {
            $targetUserId = intval($_POST['user_id']);
            if ($targetUserId == $userId) $error = "❌ You cannot change your own status.";
            else {
                $user = db_get_row("SELECT * FROM users WHERE id = ?", [$targetUserId]);
                if ($user) {
                    $newStatus = $user['is_active'] ? 0 : 1;
                    $statusText = $newStatus ? 'activated' : 'deactivated';
                    db_update('users', ['is_active' => $newStatus], 'id = ?', [$targetUserId]);
                    logAudit($userId, 'user_status_toggled', 'user', $targetUserId, "Admin {$statusText} {$user['name']}");
                    notifyUser($targetUserId, 'account_status', $newStatus ? '✅ Account Activated' : '🔒 Account Deactivated', "Your account has been {$statusText}.");
                    $success = "✅ User {$statusText}!";
                } else $error = "❌ User not found.";
            }
        }
                    if ($action === 'change_user_role') {
            $targetUserId = intval($_POST['user_id']);
            $newRole = $_POST['new_role'];
            
            // Fetch the target user's current data first
            $user = db_get_row("SELECT * FROM users WHERE id = ?", [$targetUserId]);

            if (!$user) {
                $error = "❌ User not found.";
            } 
            // === SECURITY GATE 1: Cannot modify Super Admin ===
            elseif ($user['role'] === 'super_admin') {
                $error = "❌ Access Denied: The Super Admin account is locked and cannot be modified.";
            }
            // === SECURITY GATE 2: Cannot assign Super Admin role unless you are one ===
            elseif ($newRole === 'super_admin' && $role !== 'super_admin') {
                $error = "❌ Access Denied: Only a Super Admin can assign the Super Admin role.";
            }
            // === SECURITY GATE 3: Cannot change your own role ===
            elseif ($targetUserId == $userId) {
                $error = "❌ You cannot change your own role.";
            }
            else {
                // === COUNTY ADMIN GEO-FENCE ===
                if ($role === 'county_admin') {
                    $adminCounty = $_SESSION['admin_county'] ?? '';
                    $userCounty = $user['county'] ?? ''; 
                    
                    if (strcasecmp($adminCounty, $userCounty) !== 0) {
                        $error = "❌ Access Denied: You can only assign roles to users in your county ($adminCounty). This user is in $userCounty.";
                    } else {
                        // County Admin is allowed, proceed with update
                        db_update('users', ['role' => $newRole], 'id = ?', [$targetUserId]);
                        logAudit($userId, 'user_role_changed', 'user', $targetUserId, "County Admin changed {$user['name']} to {$newRole}");
                        notifyUser($targetUserId, 'role_changed', '🔄 Role Updated', "Your role has been changed to: " . ucfirst($newRole));
                        $success = "✅ User role updated to {$newRole}!";
                    }
                } else {
                    // Super Admin / Admin - no restrictions (except the ones above)
                    db_update('users', ['role' => $newRole], 'id = ?', [$targetUserId]);
                    logAudit($userId, 'user_role_changed', 'user', $targetUserId, "Admin changed {$user['name']} to {$newRole}");
                    
                    if ($user['role'] === 'pending') {
                        notifyUser($targetUserId, 'role_assigned', '✅ Role Assigned — You Can Now Log In', "Your role has been assigned: " . ucfirst($newRole) . ".\n\nYou can now log in and start using SmartFarm.");
                    } else {
                        notifyUser($targetUserId, 'role_changed', '🔄 Role Updated', "Your role has been changed to: " . ucfirst($newRole));
                    }
                    $success = "✅ User role updated to {$newRole}!";
                }
            }
        }               
        // ============ ADMIN INITIATED HARD DELETE ============
        if ($action === 'delete_user') {
            $targetUserId = intval($_POST['user_id']);
            $adminReason = trim($_POST['admin_delete_reason'] ?? 'No reason provided by admin.'); // Ensure your HTML form sends this!
            
            if ($targetUserId == $userId) {
                $error = "❌ You cannot delete your own account.";
            } else {
                $user = db_get_row("SELECT name, email FROM users WHERE id = ?", [$targetUserId]);
                if ($user) {
                    try {
                        // 1. Log the Admin's action FIRST
                        logAudit($userId, 'admin_forced_account_deletion', 'user', $targetUserId, "Admin forcibly deleted user: {$user['name']} ({$user['email']}). Admin Reason: '{$adminReason}'. Time: " . date('Y-m-d H:i:s'));

                        // 2. Deactivate instantly
                        db_exec("UPDATE users SET is_active = 0 WHERE id = ?", [$targetUserId]);

                        // 3. Nullify Foreign Keys
                        db_exec("UPDATE orders SET buyer_id = NULL WHERE buyer_id = ?", [$targetUserId]);
                        db_exec("UPDATE orders SET seller_id = NULL WHERE seller_id = ?", [$targetUserId]);
                        db_exec("UPDATE audit_logs SET user_id = NULL WHERE user_id = ?", [$targetUserId]);
                        db_exec("UPDATE audit_logs SET target_user_id = NULL WHERE target_user_id = ?", [$targetUserId]);

                        // 4. Clean up dependent tables (same list as before)
                        $tablesToClean = [
                            "DELETE FROM messages WHERE sender_id = ? OR receiver_id = ?" => [$targetUserId, $targetUserId],
                            "DELETE FROM notifications WHERE user_id = ?" => [$targetUserId],
                            "DELETE FROM ratings WHERE rated_user_id = ? OR rater_user_id = ?" => [$targetUserId, $targetUserId],
                            "DELETE FROM user_ratings WHERE rated_user_id = ? OR rater_user_id = ?" => [$targetUserId, $targetUserId],
                            "DELETE FROM user_ratings_summary WHERE user_id = ?" => [$targetUserId],
                            "DELETE FROM comments WHERE user_id = ?" => [$targetUserId],
                            "DELETE FROM articles WHERE author_id = ?" => [$targetUserId],
                            "DELETE FROM broadcast_messages WHERE sent_by = ?" => [$targetUserId],
                            "DELETE FROM delivery_assignments WHERE assigned_by = ?" => [$targetUserId],
                            "DELETE FROM disputes WHERE reported_by = ? OR reported_user = ? OR resolved_by = ?" => [$targetUserId, $targetUserId, $targetUserId],
                            "DELETE FROM driver_messages WHERE admin_id = ?" => [$targetUserId],
                            "DELETE FROM drivers WHERE user_id = ?" => [$targetUserId],
                            "DELETE FROM products WHERE seller_id = ?" => [$targetUserId],
                            "DELETE FROM routes WHERE driver_id = ?" => [$targetUserId],
                            "DELETE FROM delivery_routes WHERE created_by = ?" => [$targetUserId],
                            "DELETE FROM signatures WHERE signer_user_id = ?" => [$targetUserId],
                            "DELETE FROM transactions WHERE user_id = ?" => [$targetUserId],
                            "DELETE FROM user_achievements WHERE user_id = ?" => [$targetUserId]
                        ];
                        foreach ($tablesToClean as $sql => $params) { try { db_exec($sql, $params); } catch (Exception $e) {} }

                        // 5. Final Delete
                        db_exec("DELETE FROM users WHERE id = ?", [$targetUserId]);
                        
                        $success = "✅ User forcibly deleted by Admin. Audit logs retained.";
                    } catch (Exception $e) {
                        $error = "❌ Database Error: " . $e->getMessage();
                    }
                } else {
                    $error = "❌ User not found.";
                }
            }
        }
        // ============ PRODUCT MANAGEMENT (ADMIN) ============
        if ($action === 'admin_delete_product') {
            $productId = intval($_POST['product_id']);
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product) {
                db_query("DELETE FROM products WHERE id = ?", [$productId]);
                logAudit($userId, 'admin_product_deleted', 'product', $productId, "Deleted: {$product['name']}");
                notifyUser($product['seller_id'], 'product_deleted', '🗑️ Product Removed', "Your product \"{$product['name']}\" was removed by an admin.");
                $success = "✅ Product deleted!";
            } else $error = "❌ Product not found.";
        }
        if ($action === 'admin_toggle_product') {
            $productId = intval($_POST['product_id']);
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product) {
                $newStatus = ($product['is_available'] ?? 1) ? 0 : 1;
                db_update('products', ['is_available' => $newStatus], 'id = ?', [$productId]);
                $statusText = $newStatus ? 'visible' : 'hidden';
                logAudit($userId, 'admin_product_toggled', 'product', $productId, "Marked {$product['name']} as {$statusText}");
                $success = "✅ Product marked as {$statusText}!";
            } else $error = "❌ Product not found.";
        }
        if ($action === 'admin_edit_product') {
            $productId = intval($_POST['product_id']);
            $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
            if ($product) {
                $updates = ['name'=>$_POST['name'],'price'=>floatval($_POST['price']),'quantity'=>floatval($_POST['quantity']),'unit'=>$_POST['unit'],'category'=>$_POST['category'],'description'=>$_POST['description'] ?? '','negotiable'=>(int)($_POST['negotiable'] ?? 0)];
                if (!empty($_POST['min_price'])) $updates['min_price'] = floatval($_POST['min_price']);
                db_update('products', $updates, 'id = ?', [$productId]);
                logAudit($userId, 'admin_product_edited', 'product', $productId, "Edited: {$product['name']}");
                $success = "✅ Product updated!";
            } else $error = "❌ Product not found.";
        }

            // ============ RESOLVE DISPUTE / APPROVE REFUND ============
if ($action === 'resolve_dispute') {
    $orderId = intval($_POST['order_id']);
    $resolution = $_POST['resolution'] ?? 'refund'; // 'refund' or 'release'
    $order = db_get_row("SELECT * FROM orders WHERE id = ?", [$orderId]);

    if ($order) {
        if ($order['status'] !== 'refund_requested') {
            $error = "❌ This order is not currently in dispute. Status: " . $order['status'];
        } else {
            try {
                if ($resolution === 'refund') {
                    // 1. Restore product stock
                    $product = db_get_row("SELECT * FROM products WHERE id = ?", [$order['product_id']]);
                    if ($product) {
                        db_update('products', ['quantity' => $product['quantity'] + $order['quantity']], 'id = ?', [$order['product_id']]);
                    }

                    // 2. Mark order as REFUNDED (not completed)
                    db_update('orders', [
                        'status'              => 'refunded',
                        'funds_released'      => 0,
                        'payment_verified'    => 0,
                        'payment_status'      => 'refunded',
                        'dispute_resolved_at' => date('Y-m-d H:i:s')
                    ], 'id = ?', [$orderId]);

                    // 3. Cancel the driver assignment if one exists
                    $da = db_get_row("SELECT id FROM delivery_assignments WHERE order_id = ? AND status NOT IN ('cancelled','failed','delivered')", [$orderId]);
                    if ($da) {
                        db_update('delivery_assignments', ['status' => 'cancelled', 'cancelled_at' => date('Y-m-d H:i:s')], 'id = ?', [$da['id']]);
                    }

                    // 4. Notify both parties
                    notifyUser($order['buyer_id'], 'dispute_resolved', '✅ Refund Approved', "Your refund for order #{$order['order_id']} has been approved. The funds will be returned to your payment method.");
                    notifyUser($order['seller_id'], 'dispute_resolved', '🔄 Order Refunded', "Order #{$order['order_id']} has been refunded to the buyer by the admin. Reason: {$order['dispute_reason']}");

                    logAudit($userId, 'dispute_resolved_refund', 'order', $order['order_id'], "Admin approved refund. Reason: " . ($order['dispute_reason'] ?? 'N/A'));

                    // NOTE: Do NOT recalc trust score here — a refunded order is not a completion.
                    $success = "✅ Refund approved! Stock restored, driver unassigned, and buyer notified.";

                } else {
                    // Resolution is 'release' (Force release funds to seller)
                    db_update('orders', [
                        'status'              => 'completed',
                        'funds_released'      => 1,
                        'funds_released_at'   => date('Y-m-d H:i:s'),
                        'dispute_resolved_at' => date('Y-m-d H:i:s')
                    ], 'id = ?', [$orderId]);

                    // Credit seller wallet
                    try {
                        db_query(
                            "INSERT INTO seller_payouts (seller_id, order_id, amount, status, created_at)
                             VALUES (?, ?, ?, 'pending', NOW())
                             ON DUPLICATE KEY UPDATE amount = VALUES(amount)",
                            [$order['seller_id'], $orderId, $order['subtotal']]
                        );
                    } catch (Exception $e) {}

                    // ✅ Recalculate trust scores — this is a genuine completion
                    require_once 'trust_engine.php';
                    calculateUserTrustScore((int)$order['buyer_id']);
                    calculateUserTrustScore((int)$order['seller_id']);

                    notifyUser($order['buyer_id'], 'dispute_resolved', '❌ Dispute Rejected', "Dispute on order #{$order['order_id']} was reviewed and resolved in favor of the seller.");
                    notifyUser($order['seller_id'], 'dispute_resolved', '💰 Funds Released', "Admin resolved the dispute for order #{$order['order_id']} in your favor. Funds have been released.");

                    logAudit($userId, 'dispute_resolved_release', 'order', $order['order_id'], "Admin rejected refund and released funds to seller.");
                    $success = "✅ Dispute rejected. Funds released to seller.";
                }
            } catch (Exception $e) {
                $error = "❌ Failed to resolve dispute: " . $e->getMessage();
            }
        }
    } else {
        $error = "❌ Order not found.";
    }
}

        // ============ DATA EXPORT (GENERATE) ============
        if ($action === 'generate_data_export' && $role === 'super_admin') {
            $targetUserId = intval($_POST['user_id'] ?? 0);
            
            if (!$targetUserId) {
                $error = "❌ Please select a user to export.";
            } else {
                $result = generateDataExport($targetUserId);
                if (isset($result['error'])) {
                    $error = "❌ " . $result['error'];
                } else {
                    logAudit($userId, 'data_export_generated', 'data_export', $result['export_id'], "Exported data for User ID {$targetUserId}");
                    $success = "✅ Data export generated successfully! ID: <strong>{$result['export_id']}</strong>. It is now available in the list below.";
                }
            }
        }

                // ============ GDPR ACTIONS ============
                    // ============ ACCOUNT DELETION (HARD DELETE) ============
        if ($action === 'process_account_deletion') {
            $requestId = $_POST['request_id'] ?? 0;
            $actionType = $_POST['action_type'] ?? '';
            
            // MUST FETCH reason AND requested_at HERE
            $req = db_get_row("SELECT user_id, reason, requested_at FROM account_deletion_requests WHERE request_id = ?", [$requestId]);
            if (!$req) {
                $error = "❌ Request not found.";
            } else {
                $userIdToDelete = (int)$req['user_id'];
                $userData = db_get_row("SELECT name, email FROM users WHERE id = ?", [$userIdToDelete]);
                $userNameStr = $userData['name'] ?? 'Unknown';
                $userEmailStr = $userData['email'] ?? 'Unknown';
                $reasonText = $req['reason'] ?? 'No reason provided';
                $reqDate = $req['requested_at'] ?? 'Unknown Date';

                if ($actionType === 'approve') {
                    try {
                        // LOG WITH REASON AND DATE
                        $reasonText = $req['reason'] ?? 'No reason provided';
                        $reqDate = $req['requested_at'] ?? 'Unknown Date';
                        logAudit($userId, 'account_deleted', 'user', $userIdToDelete, "Permanently deleted user: {$userNameStr} ({$userEmailStr}). User's Reason: '{$reasonText}'. Requested on: {$reqDate}. Request ID: {$requestId}");
                        db_exec("UPDATE users SET is_active = 0 WHERE id = ?", [$userIdToDelete]);
                        db_exec("UPDATE orders SET buyer_id = NULL WHERE buyer_id = ?", [$userIdToDelete]);
                        db_exec("UPDATE orders SET seller_id = NULL WHERE seller_id = ?", [$userIdToDelete]);
                        db_exec("UPDATE audit_logs SET user_id = NULL WHERE user_id = ?", [$userIdToDelete]);
                        db_exec("UPDATE audit_logs SET target_user_id = NULL WHERE target_user_id = ?", [$userIdToDelete]);

                        $tablesToClean = [
                            "DELETE FROM messages WHERE sender_id = ? OR receiver_id = ?" => [$userIdToDelete, $userIdToDelete],
                            "DELETE FROM notifications WHERE user_id = ?" => [$userIdToDelete],
                            "DELETE FROM ratings WHERE rated_user_id = ? OR rater_user_id = ?" => [$userIdToDelete, $userIdToDelete],
                            "DELETE FROM user_ratings WHERE rated_user_id = ? OR rater_user_id = ?" => [$userIdToDelete, $userIdToDelete],
                            "DELETE FROM user_ratings_summary WHERE user_id = ?" => [$userIdToDelete],
                            "DELETE FROM comments WHERE user_id = ?" => [$userIdToDelete],
                            "DELETE FROM articles WHERE author_id = ?" => [$userIdToDelete],
                            "DELETE FROM broadcast_messages WHERE sent_by = ?" => [$userIdToDelete],
                            "DELETE FROM delivery_assignments WHERE assigned_by = ?" => [$userIdToDelete],
                            "DELETE FROM disputes WHERE reported_by = ? OR reported_user = ? OR resolved_by = ?" => [$userIdToDelete, $userIdToDelete, $userIdToDelete],
                            "DELETE FROM driver_messages WHERE admin_id = ?" => [$userIdToDelete],
                            "DELETE FROM drivers WHERE user_id = ?" => [$userIdToDelete],
                            "DELETE FROM products WHERE seller_id = ?" => [$userIdToDelete],
                            "DELETE FROM routes WHERE driver_id = ?" => [$userIdToDelete],
                            "DELETE FROM delivery_routes WHERE created_by = ?" => [$userIdToDelete],
                            "DELETE FROM signatures WHERE signer_user_id = ?" => [$userIdToDelete],
                            "DELETE FROM transactions WHERE user_id = ?" => [$userIdToDelete],
                            "DELETE FROM user_achievements WHERE user_id = ?" => [$userIdToDelete]
                        ];

                        foreach ($tablesToClean as $sql => $params) {
                            try { db_exec($sql, $params); } catch (Exception $e) { }
                        }

                        db_exec("DELETE FROM users WHERE id = ?", [$userIdToDelete]);
                        db_exec("UPDATE account_deletion_requests SET status = 'completed', processed_at = NOW(), processed_by = ? WHERE request_id = ?", [$userId, $requestId]);
                        
                        $success = "✅ User and all data successfully deleted. Audit logs retained.";
                    } catch (Exception $e) {
                        $error = "❌ Database Error: " . $e->getMessage();
                    }
                } elseif ($actionType === 'reject') {
                    $reason = $_POST['rejection_reason'] ?? 'No reason provided.';
                    db_exec("UPDATE account_deletion_requests SET status = 'rejected', processed_at = NOW(), processed_by = ? WHERE request_id = ?", [$userId, $requestId]);
                    logAudit($userId, 'account_deletion_rejected', 'account_deletion', $requestId, $reason);
                    $success = "❌ Account deletion rejected.";
                }
            }
        }
                // ============ DATA DELETION (ANONYMIZE) ============
        if ($action === 'process_data_deletion') {
            $requestId = $_POST['request_id'] ?? 0;
            $actionType = $_POST['action_type'] ?? '';
            
            $req = db_get_row("SELECT user_id, reason, requested_at FROM data_deletion_requests WHERE request_id = ?", [$requestId]);
            
            if (!$req) {
                $error = "❌ Request not found in the database.";
            } else {
                $targetUserId = (int)$req['user_id'];
                $userData = db_get_row("SELECT name, email FROM users WHERE id = ?", [$targetUserId]);
                $userNameStr = $userData['name'] ?? 'Unknown';
                $userEmailStr = $userData['email'] ?? 'Unknown';
                $reasonText = $req['reason'] ?? 'No reason provided';
                $reqDate = $req['requested_at'] ?? 'Unknown Date';
                
                if ($actionType === 'approve') {
                    try {
                        // LOG WITH REASON AND DATE
                        $reasonText = $req['reason'] ?? 'No reason provided';
                        $reqDate = $req['requested_at'] ?? 'Unknown Date';
                        logAudit($userId, 'data_anonymized', 'user', $targetUserId, "Anonymized user data for {$userNameStr} ({$userEmailStr}). User's Reason: '{$reasonText}'. Requested on: {$reqDate}. Request ID: {$requestId}");
                        
                        $anonEmail = "deleted_" . $requestId . "@anonymized.com";
                        db_exec("UPDATE users SET name = 'Deleted User', email = ?, phone = NULL WHERE id = ?", [$anonEmail, $targetUserId]);
                        db_exec("UPDATE data_deletion_requests SET status = 'completed', processed_at = NOW(), processed_by = ? WHERE request_id = ?", [$userId, $requestId]);
                        
                        $success = "✅ Data anonymized successfully. Audit logs retained.";
                    } catch (Exception $e) {
                        $error = "❌ Database Error: " . $e->getMessage();
                    }
                } elseif ($actionType === 'reject') {
                    $reason = $_POST['rejection_reason'] ?? 'No reason provided.';
                    db_exec("UPDATE data_deletion_requests SET status = 'rejected', rejection_reason = ? WHERE request_id = ?", [$reason, $requestId]);
                    logAudit($userId, 'data_deletion_rejected', 'data_deletion', $requestId, $reason);
                    $success = "❌ Data deletion rejected.";
                }
            }
        }
                        // ============ NOTIFICATIONS ============
        if ($action === 'mark_read') { db_update('notifications', ['is_read'=>1], 'id=? AND user_id=?', [$_POST['notif_id'], $userId]); }
        if ($action === 'mark_all_read') {
            markAllNotificationsRead($userId);
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
                header('Content-Type: application/json'); echo json_encode(['success' => true]); exit;
            }
            $success = "✅ All notifications marked as read!";
        }
        if ($action === 'get_notifications') {
            $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 50;
            header('Content-Type: application/json');
            echo json_encode(['notifications'=>getAllNotifications($userId, $limit), 'unread_count'=>getUnreadCount($userId)]);
            exit;
        }
        if ($action === 'extend_session') {
            $_SESSION['last_activity'] = time();
            header('Content-Type: application/json'); echo json_encode(['success' => true]); exit;
        }

        // ============ DRIVER & VEHICLE MANAGEMENT ============
        if ($action === 'register_driver_vehicle' && ($role === 'super_admin' || $role === 'admin')) {
            $driverUserId  = (int)$_POST['driver_user_id'];
            $vehicleType   = $_POST['vehicle_type'] ?? 'motorcycle';
            $vehiclePlate  = strtoupper(trim($_POST['vehicle_plate'] ?? ''));
            $vehicleMake   = trim($_POST['vehicle_make'] ?? '');
            $vehicleModel  = trim($_POST['vehicle_model'] ?? '');
            $capacity      = (float)($_POST['vehicle_capacity_kg'] ?? 50);
            $licenseNumber = trim($_POST['license_number'] ?? '');
            $fuelRate      = (float)($_POST['fuel_rate_per_km'] ?? 25);
            $baseFee       = (float)($_POST['base_fee'] ?? 50);
            $commissionRate= (float)($_POST['commission_rate'] ?? 12);
            $isAvailable   = isset($_POST['is_available']) ? 1 : 0;
            $allowedTypes  = ['motorcycle','pickup','van','truck','bicycle'];
            if (!$driverUserId) $error = "❌ Please select a driver account.";
            elseif (!in_array($vehicleType, $allowedTypes, true)) $error = "❌ Invalid vehicle type.";
            elseif ($vehiclePlate === '') $error = "❌ Vehicle number plate is required.";
            elseif ($fuelRate <= 0) $error = "❌ Fuel rate per km must be greater than 0.";
            else {
                $usr = db_get_row("SELECT id, name, role FROM users WHERE id = ?", [$driverUserId]);
                if (!$usr) $error = "❌ User not found.";
                elseif ($usr['role'] !== 'driver') $error = "❌ Selected user does not have the 'driver' role. Promote them first.";
                else {
                    $dupePlate = db_get_row("SELECT id FROM drivers WHERE vehicle_plate = ? AND user_id != ?", [$vehiclePlate, $driverUserId]);
                    if ($dupePlate) $error = "❌ Another driver already uses plate {$vehiclePlate}.";
                    else {
                        $existing = db_get_row("SELECT id FROM drivers WHERE user_id = ?", [$driverUserId]);
                        $data = ['vehicle_type'=>$vehicleType,'vehicle_plate'=>$vehiclePlate,'vehicle_make'=>$vehicleMake ?: null,'vehicle_model'=>$vehicleModel ?: null,'vehicle_capacity_kg'=>$capacity,'license_number'=>$licenseNumber ?: null,'fuel_rate_per_km'=>$fuelRate,'base_fee'=>$baseFee,'commission_rate'=>$commissionRate,'is_available'=>$isAvailable];
                        if ($existing) {
                            db_update('drivers', $data, 'id = ?', [$existing['id']]);
                            $newDriverId = $existing['id'];
                            $success = "✅ Vehicle updated for {$usr['name']} — Plate {$vehiclePlate}.";
                        } else {
                            $data['user_id'] = $driverUserId;
                            $data['created_at'] = date('Y-m-d H:i:s');
                            $insertedId = db_insert('drivers', $data);
                            $newDriverId = is_numeric($insertedId) && $insertedId > 0
                                ? (int)$insertedId
                                : (int)db_get_value("SELECT id FROM drivers WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$driverUserId]);
                            $success = "✅ Driver profile created for {$usr['name']} — Plate {$vehiclePlate}.";
                        }
                        logAudit($userId, $existing ? 'driver_vehicle_updated' : 'driver_vehicle_registered', 'driver', $newDriverId, "Vehicle {$vehiclePlate} ({$vehicleType}) for {$usr['name']} @ KES {$fuelRate}/km");
                        notifyUser($driverUserId, 'vehicle_assigned', '🚗 Vehicle Assigned', "Your vehicle has been registered/updated by admin.\nPlate: {$vehiclePlate}\nType: " . ucfirst($vehicleType) . "\nFuel rate: KES {$fuelRate}/km\nBase fee: KES {$baseFee}");
                    }
                }
            }
        }
        if ($action === 'toggle_driver_availability_admin' && ($role === 'super_admin' || $role === 'admin')) {
            $did = (int)$_POST['driver_id'];
            $d = db_get_row("SELECT * FROM drivers WHERE id = ?", [$did]);
            if ($d) {
                $new = $d['is_available'] ? 0 : 1;
                db_update('drivers', ['is_available' => $new], 'id = ?', [$did]);
                $success = $new ? "🟢 Driver marked available" : "⚪ Driver marked offline";
            }
        }
        if ($action === 'update_driver_pricing' && ($role === 'super_admin' || $role === 'admin')) {
            $did = (int)$_POST['driver_id'];
            $fuelRate = (float)$_POST['fuel_rate_per_km'];
            $baseFee  = (float)$_POST['base_fee'];
            if ($fuelRate > 0 && $baseFee >= 0) {
                db_update('drivers', ['fuel_rate_per_km'=>$fuelRate,'base_fee'=>$baseFee], 'id = ?', [$did]);
                $success = "💰 Pricing updated — KES {$baseFee} base + KES {$fuelRate}/km";
            } else $error = "❌ Invalid pricing values.";
        }
        if ($action === 'remove_driver' && $role === 'super_admin') {
            $did = (int)$_POST['driver_id'];
            $d = db_get_row("SELECT d.*, u.name FROM drivers d JOIN users u ON d.user_id = u.id WHERE d.id = ?", [$did]);
            if ($d) {
                $active = db_get_value("SELECT COUNT(*) FROM delivery_assignments WHERE driver_id = ? AND status IN ('pending','accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery')", [$did]);
                if ($active > 0) $error = "❌ Cannot remove driver — {$active} active assignment(s).";
                else {
                    db_query("DELETE FROM drivers WHERE id = ?", [$did]);
                    logAudit($userId, 'driver_removed', 'driver', $did, "Admin removed driver {$d['name']}");
                    $success = "🗑️ Driver profile removed.";
                }
            }
        }

        // ============ ASSIGN DRIVER ============
if ($action === 'assign_driver_to_order' && ($role === 'super_admin' || $role === 'admin')) {
    global $googleMapsApiKey;
    $orderId  = (int)$_POST['order_id'];
    $driverId = (int)$_POST['driver_id'];
    $routeId  = !empty($_POST['route_id']) ? (int)$_POST['route_id'] : null;
    $adminNotes = trim($_POST['admin_notes'] ?? '');
    $order  = db_get_row("SELECT * FROM orders WHERE id = ?", [$orderId]);
    $driver = db_get_row("SELECT d.*, u.name, u.phone, u.id AS user_id FROM drivers d JOIN users u ON d.user_id = u.id WHERE d.id = ?", [$driverId]);
    if (!$order || !$driver) {
        $error = "❌ Order or driver not found.";
    } elseif ($order['status'] === 'refunded' || (int)($order['funds_released'] ?? 0) === 1) {
        $error = "❌ Cannot assign driver — this order has been refunded or already completed.";
    } elseif ($order['status'] === 'refund_requested') {
        $error = "❌ Cannot assign driver — this order is currently in dispute.";
    } elseif (!$driver['is_available']) {
        $error = "❌ Driver is currently marked unavailable.";
    } else {
        $existing = db_get_row("SELECT id FROM delivery_assignments WHERE order_id = ? AND status IN ('pending','accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery','on_hold','cancel_requested')", [$orderId]);
        if ($existing) {
            $error = "❌ This order already has an active driver assigned.";
        } else {
            $route = $routeId ? db_get_row("SELECT * FROM delivery_routes WHERE id = ?", [$routeId]) : null;
            $distance = (float)($route['estimated_distance_km'] ?? 0);
            if ($distance <= 0) {
                $distance = getGoogleMapsDistance(
                    $order['pickup_lat'] ?? null, $order['pickup_lng'] ?? null,
                    $order['dropoff_lat'] ?? null, $order['dropoff_lng'] ?? null,
                    $googleMapsApiKey
                );
            }
            $baseFee    = (float)($route['base_fee']    ?? $driver['base_fee']);
            $perKm      = (float)($route['per_km_rate'] ?? $driver['fuel_rate_per_km']);
            $distFee    = round($distance * $perKm, 2);
            $totalEarn  = round($baseFee + $distFee, 2);
            $aid = 'DA' . date('Ymd') . rand(1000, 9999);
            db_insert('delivery_assignments', [
                'assignment_id' => $aid, 'order_id' => $orderId, 'driver_id' => $driverId, 'route_id' => $routeId, 'assigned_by' => $userId, 'status' => 'pending',
                'pickup_lat' => $order['pickup_lat'] ?? null, 'pickup_lng' => $order['pickup_lng'] ?? null, 'pickup_address' => $order['pickup_address'] ?? '',
                'dropoff_lat' => $order['dropoff_lat'] ?? null, 'dropoff_lng' => $order['dropoff_lng'] ?? null, 'dropoff_address' => $order['dropoff_address'] ?? '',
                'planned_distance_km' => $distance, 'base_fee' => $baseFee, 'distance_fee' => $distFee, 'total_earnings'=> $totalEarn,
                'pickup_to_dropoff_km' => $distance, 'assigned_at' => date('Y-m-d H:i:s'), 'admin_notes' => $adminNotes
            ]);
            notifyUser($driver['user_id'], 'delivery_assigned', '🚚 New Delivery Assigned', "Order #{$order['order_id']} — {$order['product_name']}\nPickup: " . ($order['pickup_address'] ?? 'Seller location') . "\nDrop: " . ($order['dropoff_address'] ?? 'Buyer location') . "\nDistance: " . number_format($distance, 1) . " km\nYour earnings: KES " . number_format($totalEarn, 0));
            logAudit($userId, 'driver_assigned', 'order', $order['order_id'], "Assigned driver {$driver['name']} (plate {$driver['vehicle_plate']}) — KES " . number_format($totalEarn, 0) . " · {$distance} km");
            $success = "✅ Driver assigned — {$driver['name']} ({$driver['vehicle_plate']}) → " . number_format($distance, 1) . " km · KES " . number_format($totalEarn, 0);
        }
    }
}

        // ============ DRIVER CHAT ============
        if ($action === 'admin_reply_driver' && ($role === 'super_admin' || $role === 'admin')) {
            $driverId = (int)$_POST['driver_id'];
            $msg = trim($_POST['message'] ?? '');
            $aid = !empty($_POST['assignment_id']) ? (int)$_POST['assignment_id'] : null;
            if (strlen($msg) >= 2) {
                db_insert('driver_messages', ['driver_id'=>$driverId,'admin_id'=>$userId,'assignment_id'=>$aid,'sender_role'=>'admin','message'=>$msg,'created_at'=>date('Y-m-d H:i:s')]);
                $d = db_get_row("SELECT user_id FROM drivers WHERE id = ?", [$driverId]);
                if ($d) notifyUser($d['user_id'], 'dispatch_message', '📢 Dispatch', substr($msg, 0, 120));
                $success = "📨 Message sent to driver.";
            }
        }
        if ($action === 'mark_driver_messages_read' && ($role === 'super_admin' || $role === 'admin')) {
            $did = (int)$_POST['driver_id'];
            db_query("UPDATE driver_messages SET is_read = 1 WHERE driver_id = ? AND sender_role = 'driver'", [$did]);
            $success = "✅ Messages marked read.";
        }
        
                if ($action === 'send_admin_message') {
            $receiverId = intval($_POST['receiver_id']);
            $message = trim($_POST['message']);
            
            if (!empty($message) && $receiverId) {
                db_insert('admin_messages', [
                    'sender_id' => $userId,
                    'receiver_id' => $receiverId,
                    'message' => $message,
                    'created_at' => date('Y-m-d H:i:s')
                ]);
                // Optional: Trigger a notification for the receiver
                $senderName = $userName;
                notifyUser($receiverId, 'admin_message', '💬 New Message from ' . $senderName, substr($message, 0, 100));
                $success = "✅ Message sent.";
            }
        }

         // ============ UPDATE USER COUNTY ============
        if ($action === 'update_user_county' && ($role === 'super_admin' || $role === 'county_admin')) {
            $targetUserId = intval($_POST['user_id']);
            $newCounty = trim($_POST['new_county']);
            
            $targetUser = db_get_row("SELECT name, county FROM users WHERE id = ?", [$targetUserId]);
            
            // Security: County Admin can only move users currently in their county
            if ($role === 'county_admin' && $targetUser['county'] !== $_SESSION['admin_county']) {
                $error = "❌ Access Denied: You can only transfer users currently in your county.";
            } else {
                db_update('users', ['county' => $newCounty], 'id = ?', [$targetUserId]);
                logAudit($userId, 'user_county_changed', 'user', $targetUserId, "Moved {$targetUser['name']} from {$targetUser['county']} to {$newCounty}");
                notifyUser($targetUserId, 'county_changed', '📍 County Updated', "Your account has been moved to {$newCounty}.");
                $success = "✅ User moved to {$newCounty} successfully.";
            }
        }

                      // ============ CREATE ADMIN TICKET ============
        if ($action === 'create_admin_ticket' && $role !== 'super_admin') {
            $targetUserId = intval($_POST['user_id']);
            $requestType = $_POST['request_type'];
            $reason = trim($_POST['reason']);
            
            $targetUser = db_get_row("SELECT name FROM users WHERE id = ?", [$targetUserId]);
            $targetName = $targetUser ? $targetUser['name'] : "Unknown User";
            
            $ticketRef = 'TKT-' . date('Ymd') . '-' . rand(1000, 9999);
            
            try {
                db_insert('admin_tickets', [
                    'ticket_ref' => $ticketRef,
                    'admin_id' => $userId,
                    'request_type' => $requestType,
                    'target_user_id' => $targetUserId,
                    'reason' => $reason,
                    'status' => 'pending',
                    'created_at' => date('Y-m-d H:i:s')
                ]);
                
                $superAdmins = db_get_rows("SELECT id FROM users WHERE role = 'super_admin' AND is_active = 1");
                foreach ($superAdmins as $sa) {
                    notifyUser($sa['id'], 'ticket_created', '🎫 New Admin Ticket', 
                        "{$userName} submitted a {$requestType} request for {$targetName}.\n\nTicket: {$ticketRef}\nReason: {$reason}");
                }
                
                logAudit($userId, 'ticket_created', 'ticket', 0, "Type: {$requestType} for {$targetName} (Ticket: {$ticketRef})");
                
                // REDIRECT to prevent the form from resubmitting and causing errors
                header("Location: super_admin_dashboard.php?page=admin-tickets&success=" . urlencode("Ticket {$ticketRef} submitted successfully."));
                exit;
                
            } catch (Exception $e) {
                $error = "❌ System Error: " . $e->getMessage();
            }
        }
              // ============ FULFILL TICKET ============
        if ($action === 'fulfill_ticket' && $role === 'super_admin') {
            $ticketId = intval($_POST['ticket_id']);
            $notes = trim($_POST['super_admin_notes'] ?? '');
            $attachment = trim($_POST['attachment_url'] ?? '');
            $ticketError = ''; 
            
            // Handle File Upload safely
            if (isset($_FILES['ticket_file']) && $_FILES['ticket_file']['error'] === UPLOAD_ERR_OK) {
                $uploadDir = __DIR__ . '/uploads/tickets/';
                
                // 1. Ensure the directory exists
                if (!is_dir($uploadDir)) {
                    if (!mkdir($uploadDir, 0755, true)) {
                        $ticketError = "❌ System Error: Could not create the uploads directory. Please create a folder named 'uploads/tickets' manually.";
                    }
                }
                
                if (!$ticketError) {
                    $fileName = basename($_FILES['ticket_file']['name']);
                    $safeName = preg_replace('/[^a-zA-Z0-9.\-_]/', '', $fileName);
                    $uniqueName = 'TKT_' . $ticketId . '_' . time() . '_' . $safeName;
                    $targetPath = $uploadDir . $uniqueName;
                    
                    if ($_FILES['ticket_file']['size'] > 10 * 1024 * 1024) {
                        $ticketError = "❌ File is too large. Max 10MB.";
                    } elseif (move_uploaded_file($_FILES['ticket_file']['tmp_name'], $targetPath)) {
                        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
                        $host = $_SERVER['HTTP_HOST'];
                        $baseDir = rtrim(dirname($_SERVER['PHP_SELF']), '/\\');
                        $attachment = $protocol . $host . $baseDir . '/uploads/tickets/' . $uniqueName;
                    } else {
                        $ticketError = "❌ Failed to move uploaded file. Please check folder permissions.";
                    }
                }
            }
            
            if ($ticketError) {
                $error = $ticketError;
            } else {
                $ticket = db_get_row("SELECT * FROM admin_tickets WHERE id = ?", [$ticketId]);
                
                if ($ticket) {
                    try {
                        db_update('admin_tickets', [
                            'status' => 'resolved',
                            'super_admin_id' => $userId,
                            'super_admin_notes' => $notes,
                            'attachment_url' => $attachment,
                            'resolved_at' => date('Y-m-d H:i:s')
                        ], 'id = ?', [$ticketId]);
                        
                        $msg = "Your request for {$ticket['request_type']} has been completed.\n\nNotes: {$notes}";
                        if (!empty($attachment)) {
                            $msg .= "\n\n📁 Click here to download: {$attachment}";
                        }
                        
                        notifyUser($ticket['admin_id'], 'ticket_resolved', '✅ Ticket Resolved: ' . $ticket['ticket_ref'], $msg);
                        logAudit($userId, 'ticket_resolved', 'ticket', 0, "Resolved by Super Admin. Notes: {$notes}");
                        
                        header("Location: super_admin_dashboard.php?page=admin-tickets&success=" . urlencode("Ticket resolved and admin notified."));
                        exit;
                    } catch (Exception $e) {
                        $error = "❌ Database Error: " . $e->getMessage();
                    }
                } else {
                    $error = "❌ Ticket not found.";
                }
            }
        }
    }
}

// ============ DATA FETCH ============
// 1. Generate the Geo-Fence Filter
$countyFilterU = getCountySQL('u'); // For queries joining users as 'u'

// Fetch audit logs (Filtered by county for Admins, Global for Super Admin)
if ($role === 'super_admin') {
    // Super Admin sees everything
    $auditLogs = db_get_rows("SELECT a.*, u.name as user_name FROM audit_logs a LEFT JOIN users u ON a.user_id = u.id ORDER BY a.created_at DESC LIMIT 100");
} else {
    // Admins only see logs for users in their county
    $adminCounty = $_SESSION['admin_county'] ?? '';
    $safeCounty = addslashes($adminCounty);
    
    $auditLogs = db_get_rows("
        SELECT a.*, u.name as user_name 
        FROM audit_logs a 
        LEFT JOIN users u ON a.user_id = u.id 
        WHERE u.county = '{$safeCounty}'
        ORDER BY a.created_at DESC LIMIT 100
    ");
}
$countyFilterP = getCountySQL('p'); // For queries joining products/sellers as 'p'

// Fetch list of counties that have an admin
$activeCounties = array_column(db_get_rows("SELECT DISTINCT assigned_county FROM users WHERE role = 'county_admin' AND is_active = 1"), 'assigned_county');

// 2. Apply the filter to standard counts
$totalUsers = db_get_value("SELECT COUNT(*) FROM users u WHERE 1=1 {$countyFilterU}") ?: 0;
$totalProducts = db_get_value("SELECT COUNT(*) FROM products p JOIN users u ON p.seller_id = u.id WHERE p.is_available = 1 {$countyFilterU}") ?: 0;
$totalOrders = db_get_value("SELECT COUNT(*) FROM orders o JOIN users u ON o.buyer_id = u.id WHERE 1=1 {$countyFilterU}") ?: 0;
$totalRevenue = db_get_value("SELECT COALESCE(SUM(o.service_fee), 0) FROM orders o JOIN users u ON o.buyer_id = u.id WHERE o.status = 'completed' {$countyFilterU}") ?: 0;
$totalEscrow = db_get_value("SELECT COALESCE(SUM(o.subtotal), 0) FROM orders o JOIN users u ON o.buyer_id = u.id WHERE o.status IN ('payment_held', 'dispatched', 'confirmed') AND o.funds_released = 0 AND o.status != 'refund_requested' {$countyFilterU}") ?: 0;
$totalPayouts = db_get_value("SELECT COALESCE(SUM(o.subtotal), 0) FROM orders o JOIN users u ON o.buyer_id = u.id WHERE o.status = 'completed' AND o.funds_released = 1 {$countyFilterU}") ?: 0;

// 3. Apply to lists (Orders, Users, Products, Disputes)
$pendingPayments = db_get_rows("SELECT o.*, u.name as buyer_name, p.name as product_name, p.seller_id FROM orders o JOIN users u ON o.buyer_id = u.id JOIN products p ON o.product_id = p.id WHERE o.status = 'pending_payment' {$countyFilterU} ORDER BY o.ordered_at DESC");

$pendingProducts = db_get_rows("SELECT p.*, u.name as seller_name, u.location as seller_location FROM products p JOIN users u ON p.seller_id = u.id WHERE p.is_available = 1 AND (p.is_verified = 0 OR p.is_verified IS NULL) {$countyFilterU} ORDER BY p.created_at DESC");

$allProducts = db_get_rows("SELECT p.*, u.name as seller_name, u.location as seller_location, u.phone as seller_phone FROM products p JOIN users u ON p.seller_id = u.id WHERE p.is_available = 1 {$countyFilterU} ORDER BY p.created_at DESC");

// Hide Super Admins from non-super-admins
$hideSuperAdminFilter = ($role !== 'super_admin') ? " AND u.role != 'super_admin' " : "";

$allUsers = db_get_rows("SELECT * FROM users u WHERE 1=1 {$countyFilterU} {$hideSuperAdminFilter} ORDER BY created_at DESC");

$allOrders = db_get_rows("SELECT o.*, u.name as buyer_name, p.name as product_name FROM orders o JOIN users u ON o.buyer_id = u.id JOIN products p ON o.product_id = p.id WHERE 1=1 {$countyFilterU} ORDER BY o.ordered_at DESC LIMIT 100");

$disputes = db_get_rows("SELECT o.*, u.name as buyer_name, p.name as product_name FROM orders o JOIN users u ON o.buyer_id = u.id JOIN products p ON o.product_id = p.id WHERE o.status = 'refund_requested' {$countyFilterU} ORDER BY o.dispute_at DESC");

$notifications = getAllNotifications($userId, 50);
$unreadCount = getUnreadCount($userId);

if ($role === 'super_admin') {
    // Super Admin sees everything
    $auditLogs = db_get_rows("SELECT a.*, u.name as user_name FROM audit_logs a LEFT JOIN users u ON a.user_id = u.id ORDER BY a.created_at DESC LIMIT 100");
} else {
    // County Admins only see logs for users in their county
    $auditLogs = db_get_rows("SELECT a.*, u.name as user_name FROM audit_logs a LEFT JOIN users u ON a.user_id = u.id WHERE 1=1 {$countyFilterU} ORDER BY a.created_at DESC LIMIT 100");
}

// 4. The rest of the GDPR/System stuff remains global (only super admins see it anyway)
$marketPrices = getMarketPrices();
$marketPriceCount = count($marketPrices);

// Fetch Deletion Requests directly from the correct tables
$deletionRequests = db_get_rows("
    SELECT d.*, u.name, u.email, u.phone, u.location 
    FROM data_deletion_requests d 
    LEFT JOIN users u ON d.user_id = u.id 
    ORDER BY d.id DESC
");

$accountDeletionRequests = db_get_rows("
    SELECT a.*, u.name, u.email, u.phone, u.location 
    FROM account_deletion_requests a 
    LEFT JOIN users u ON a.user_id = u.id 
    ORDER BY a.id DESC
");

$dataExports = getDataExports();
$cookieConsents = getCookieConsents();
$cookieStats = getCookieConsentStats();
$breaches = getDataBreaches();
$userConsents = getUserConsents();
$consentStats = getConsentStats();

$systemSettings = getSystemSettings();
$broadcastHistory = getBroadcastHistory(10);
$maintenanceMode = $systemSettings['maintenance_mode'] ?? '0';
$maintenanceMessage = $systemSettings['maintenance_message'] ?? 'Under maintenance. Please check back later.';
$pendingRoleUsers = [];
$pendingRoleCount = 0;
try {
    $countyFilter = getCountySQL('u');

// Fetching pending users
$pendingRoleUsers = db_get_rows("SELECT id, name, email, phone, location, county, created_at FROM users u WHERE role = 'pending' {$countyFilter} ORDER BY created_at DESC") ?: [];
    $pendingRoleCount = (int) db_get_value("SELECT COUNT(*) FROM users WHERE role = 'pending'") ?: 0;
} catch (Exception $e) {}
$pendingKycCount = 0;
try { $pendingKycCount = (int) db_get_value("SELECT COUNT(*) FROM kyc_requests WHERE status = 'pending'") ?: 0; } catch (Exception $e) {}
$pendingIdcCount = 0;
try { $pendingIdcCount = (int) db_get_value("SELECT COUNT(*) FROM identity_change_requests WHERE status = 'pending'") ?: 0; } catch (Exception $e) {}
$pendingCancelCount = 0;
try { $pendingCancelCount = (int) db_get_value("SELECT COUNT(*) FROM delivery_assignments WHERE status = 'cancel_requested'") ?: 0; } catch (Exception $e) {}

$ordersMissingPickupCode = [];
try {
    $ordersMissingPickupCode = db_get_rows("SELECT id, order_id, status, payment_verified, seller_id, buyer_id FROM orders WHERE (pickup_code IS NULL OR pickup_code = '') AND status NOT IN ('refunded','refund_requested') ORDER BY ordered_at DESC LIMIT 50") ?: [];
} catch (Exception $e) {}

// ============ DRIVER / VEHICLE DATA ============
$driverUsers = []; $allRoutes = []; $activeAssignments = []; $ordersAwaitingDriver = []; $driverChats = []; $cancelRequests = [];
try {
    $driverUsers = db_get_rows("SELECT u.id AS user_id, u.name, u.phone, u.email, u.location, u.is_active, d.id AS driver_id, d.vehicle_type, d.vehicle_plate, d.vehicle_make, d.vehicle_model, d.is_available, d.fuel_rate_per_km, d.base_fee, d.commission_rate, d.total_deliveries, d.total_distance_km, d.total_earnings, d.rating, d.license_number, d.vehicle_capacity_kg FROM users u LEFT JOIN drivers d ON d.user_id = u.id WHERE u.role = 'driver' ORDER BY u.name ASC");
    $allRoutes = db_get_rows("SELECT * FROM delivery_routes WHERE is_active = 1 ORDER BY route_name");
    $activeAssignments = db_get_rows("SELECT da.*, o.order_id AS order_num, o.product_name, o.buyer_name, u_d.name AS driver_name, u_d.phone AS driver_phone, dr.vehicle_plate, dr.vehicle_type, us.location AS seller_location, ub.location AS buyer_location FROM delivery_assignments da JOIN orders o ON da.order_id = o.id JOIN drivers dr ON da.driver_id = dr.id JOIN users u_d ON dr.user_id = u_d.id LEFT JOIN users us ON o.seller_id = us.id LEFT JOIN users ub ON o.buyer_id = ub.id WHERE da.status IN ('pending','accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery','on_hold') ORDER BY da.assigned_at DESC");
    $ordersAwaitingDriver = db_get_rows("SELECT o.*, u_s.name AS seller_name, u_s.location AS seller_location, u_b.name AS buyer_name_full, u_b.location AS buyer_location FROM orders o LEFT JOIN users u_s ON o.seller_id = u_s.id LEFT JOIN users u_b ON o.buyer_id = u_b.id WHERE o.payment_verified = 1 AND o.funds_released = 0 AND o.status IN ('payment_held','confirmed') AND NOT EXISTS (SELECT 1 FROM delivery_assignments da WHERE da.order_id = o.id AND da.status IN ('pending','accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery','on_hold','cancel_requested')) ORDER BY o.ordered_at DESC");
    $driverChats = db_get_rows("SELECT dm.*, u.name AS driver_name, dr.vehicle_plate, (SELECT COUNT(*) FROM driver_messages WHERE driver_id = dm.driver_id AND sender_role = 'driver' AND is_read = 0) AS unread_from_driver FROM driver_messages dm JOIN drivers dr ON dm.driver_id = dr.id JOIN users u ON dr.user_id = u.id WHERE dm.id IN (SELECT MAX(id) FROM driver_messages GROUP BY driver_id) ORDER BY dm.created_at DESC");
    $cancelRequests = db_get_rows("SELECT da.*, o.order_id AS order_num, o.product_name, u.name AS driver_name, u.phone AS driver_phone, dr.vehicle_plate, dr.vehicle_type FROM delivery_assignments da JOIN orders o ON da.order_id = o.id JOIN drivers dr ON da.driver_id = dr.id JOIN users u ON dr.user_id = u.id WHERE da.status = 'cancel_requested' ORDER BY da.cancel_requested_at DESC");
} catch (Exception $e) { error_log("Driver data fetch error: " . $e->getMessage()); }

// ============ TOP BUYERS + ORDER DOCUMENTS ============
$topBuyers = getTopBuyers(3);
$activeOrdersWithDN = getActiveOrdersWithDN(100);
$completedOrdersWithGRN = getCompletedOrdersWithGRN(100);

// ============ ARTICLES & CROP GUIDES ============
$specialistArticles = [];
try {
    $specialistArticles = db_get_rows("SELECT a.id, a.article_id, a.title, a.slug, a.category, a.excerpt, a.is_published, a.views_count, a.published_at, a.created_at, a.author_id, u.name AS author_name, u.email AS author_email, u.role AS author_role FROM articles a JOIN users u ON a.author_id = u.id ORDER BY a.created_at DESC LIMIT 300");
} catch (Exception $e) {}
$cropGuides = [];
try { $cropGuides = db_get_rows("SELECT id, guide_id, crop_name, title, growing_season FROM crop_guides ORDER BY id DESC LIMIT 200"); } catch (Exception $e) {}

// ============ KYC DATA ============
$kycRequests = getKycRequests('all');

// ============ ANALYTICS DATA ============
$salesReport = getSalesReport();
$userGrowthReport = getUserGrowthReport();
$productPerformance = getProductPerformance(10);

$roleDisplay = ucfirst($role);

// ============ PAGE ROUTER ============
function renderPage($page, $csrf_token, $allUsers, $deletionRequests, $dataExports, $accountDeletionRequests, $cookieConsents, $cookieStats, $breaches, $userConsents, $consentStats, $broadcastHistory, $maintenanceMode, $maintenanceMessage, $marketPrices, $kycRequests, $topBuyers = [], $activeOrdersWithDN = [], $completedOrdersWithGRN = []) {
    switch($page) {
        case 'account-deletion': renderAccountDeletionPage($csrf_token, $accountDeletionRequests); break;
        case 'data-deletion': renderDataDeletionPage($csrf_token, $deletionRequests); break;
        case 'data-export': renderDataExportPage($csrf_token, $allUsers, $dataExports); break;
        case 'cookie-consent': renderCookieConsentPage($csrf_token, $cookieConsents, $cookieStats); break;
        case 'consent-records': renderConsentRecordsPage($csrf_token, $userConsents, $consentStats); break;
        case 'breach-reports': renderBreachReportsPage($csrf_token, $breaches); break;
        case 'articles': renderArticlesPage($csrf_token); break;
        case 'identity-changes': renderIdentityChangesPage($csrf_token); break;
        case 'market-prices': renderMarketPricesPage($csrf_token, $marketPrices); break;
        case 'drivers': renderDriversPage($csrf_token); break;
        case 'deliveries': renderDeliveriesPage($csrf_token); break;
        case 'order-documents': renderOrderDocumentsPage($csrf_token, $activeOrdersWithDN, $completedOrdersWithGRN); break;
        case 'financials': renderFinancialsPage(); break;
        case 'settlement-history': renderSettlementHistoryPage(); break;
        case 'kyc': renderKycPage($csrf_token, $kycRequests); break;
        case 'analytics': renderAnalyticsPage(); break;
        case 'settings': renderSettingsPage($csrf_token, $broadcastHistory, $maintenanceMode, $maintenanceMessage); break;
        case 'policies': renderPoliciesPage($csrf_token); break;
        case 'products': case 'users': case 'orders': case 'pending': case 'disputes': case 'audit':
            renderDashboardPage(); break;
        default: renderDashboardPage(); break;
        case 'admin-chat': renderAdminChatPage($csrf_token); break;
        case 'admin-tickets': renderAdminTicketsPage($csrf_token); break;
    }
}

// ============ RENDER ORDER DOCUMENTS PAGE ============
function renderOrderDocumentsPage($csrf_token, $activeOrdersWithDN, $completedOrdersWithGRN) {

    // ============================================================
    // ISSUE #2 FIX — direct DB counts (not dependent on list queries)
    // ============================================================
    $activeOrderCount    = (int) (db_get_value("SELECT COUNT(*) FROM orders WHERE status IN ('payment_held','confirmed','dispatched')") ?: 0);
    $completedOrderCount = (int) (db_get_value("SELECT COUNT(*) FROM orders WHERE status = 'completed'") ?: 0);
    $dnIssuedCount       = (int) (db_get_value("SELECT COUNT(DISTINCT order_id) FROM delivery_notes") ?: 0);
    $grnIssuedCount      = (int) (db_get_value("SELECT COUNT(DISTINCT order_id) FROM goods_received_notes") ?: 0);

    $lookupOrder = null;
    $lookupIsCompleted = false;
    if (!empty($_SESSION['admin_lookup_order_id'])) {
        // Look up the selected order.
        try {
            $lookupOrder = db_get_row(
                "SELECT o.*, us.name AS seller_name, ub.name AS buyer_name
                 FROM orders o
                 LEFT JOIN users us ON o.seller_id = us.id
                 LEFT JOIN users ub ON o.buyer_id = ub.id
                 WHERE o.id = ?",
                [(int)$_SESSION['admin_lookup_order_id']]
            );
        } catch (Exception $e) {
            error_log("Lookup fetch error: " . $e->getMessage());
        }
        if ($lookupOrder) {
            $lookupIsCompleted = ($lookupOrder['status'] === 'completed') || !empty($lookupOrder['funds_released']);
        }
    }
    ?>
    <div class="page-header">
        <h2><i class="fas fa-file-signature" style="color:#0B8457"></i> Orders & Documents</h2>
        <p style="color:var(--tm);font-size:.85rem">Active orders with their Delivery Notes, and completed orders with their Goods Received Notes.</p>
    </div>

    <!-- ============ MANUAL DOCUMENT GENERATION (ADMIN OVERRIDE) ============ -->
    <div class="card" style="border-left:5px solid #FFB020;background:#FFFDF5;margin-bottom:1rem">
        <div class="card-header" style="background:#FFF8E1">
            <div class="card-title"><i class="fas fa-tools" style="color:#FFB020"></i> Manual Document Generation (Admin Override)</div>
            <small style="color:#856404;font-size:.72rem">Use when the driver's device failed, or you need to re-issue / audit.</small>
        </div>
        <div class="card-body">
            <form method="POST" style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:end">
                <input type="hidden" name="action" value="admin_manual_lookup_order">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <div class="form-group" style="margin:0;min-width:200px">
                    <label>Look up by</label>
                    <select name="lookup_mode">
                        <option value="order_number">Order Number (e.g. ORD20261111…)</option>
                        <option value="pickup_code">Seller Pickup Code (e.g. A1B2C3)</option>
                    </select>
                </div>
                <div class="form-group" style="margin:0;flex:1;min-width:240px">
                    <label>Value *</label>
                    <input type="text" name="lookup_value" required placeholder="Type code or order number…" style="text-transform:uppercase">
                </div>
                <button type="submit" class="btn btn-warning"><i class="fas fa-search"></i> Find Order</button>
            </form>

                       <?php if ($lookupOrder): 
                // Recompute lifecycle state from the fresh row
                $orderStatus = $lookupOrder['status'];
                $isCompleted = ($orderStatus === 'completed') || !empty($lookupOrder['funds_released']);
                $isRefunded  = in_array($orderStatus, ['refunded', 'refund_requested'], true);
                $isEscrow    = ($orderStatus === 'payment_held');
                $isDispatched= ($orderStatus === 'dispatched');
                $isConfirmed = ($orderStatus === 'confirmed');

                // Human-readable stage labels — matches dashboard exactly
                $stageLabel = 'Pending Payment';
                $stageColor = '#FFD166';
                $stageBg    = '#FFF8E1';
                $stageIcon  = '⏳';
                if ($isRefunded)   { $stageLabel = 'REFUNDED / DISPUTED';      $stageColor = '#A4161A'; $stageBg = '#FFD6D6'; $stageIcon = '↩️'; }
                elseif ($isCompleted){ $stageLabel = 'COMPLETED — Funds Released'; $stageColor = '#2D6A4F'; $stageBg = '#D8F3DC'; $stageIcon = '💰'; }
                elseif ($isConfirmed){ $stageLabel = 'CONFIRMED — Awaiting Release'; $stageColor = '#0B8457'; $stageBg = '#E8FFF3'; $stageIcon = '✅'; }
                elseif ($isDispatched){$stageLabel = 'IN PROGRESS — Dispatched'; $stageColor = '#0077B6'; $stageBg = '#E3F2FD'; $stageIcon = '🚚'; }
                elseif ($isEscrow)   { $stageLabel = 'ACTIVE — In Escrow';      $stageColor = '#856404'; $stageBg = '#FFF8E1'; $stageIcon = '🔒'; }
                
                // Fetch any existing DN / GRN linked to the order
               $existingDnRow = null; $existingGrnRow = null;
try {
    $existingDnRow = db_get_row(
        "SELECT id, note_number, generated_at, generated_by_role, is_copy, verification_hash
         FROM delivery_notes WHERE order_id = ? ORDER BY id ASC LIMIT 1",
        [(int)$lookupOrder['id']]
    );
} catch (Exception $e) {}
try {
    $existingGrnRow = db_get_row(
        "SELECT id, note_number, generated_at, generated_by_role, is_copy, verification_hash
         FROM goods_received_notes WHERE order_id = ? ORDER BY id ASC LIMIT 1",
        [(int)$lookupOrder['id']]
    );
} catch (Exception $e) {}

                // Can I generate these now?
                $dnCanGenerate  = in_array($orderStatus, ['dispatched','confirmed','completed'], true);
                $grnCanGenerate = in_array($orderStatus, ['confirmed','completed'], true);
            ?>
            <div style="margin-top:1rem;padding:1.2rem;background:#fff;border:2px solid <?=$stageColor?>;border-radius:12px">

                <!-- ======= STAGE BANNER ======= -->
                <div style="display:flex;align-items:center;gap:.8rem;padding:.7rem 1rem;border-radius:10px;margin-bottom:1rem;background:<?=$stageBg?>;border-left:5px solid <?=$stageColor?>;">
                    <span style="font-size:1.8rem"><?=$stageIcon?></span>
                    <div style="flex:1">
                        <strong style="display:block;font-size:.95rem;color:<?=$stageColor?>;"><?=$stageLabel?></strong>
                        <small style="font-size:.78rem;color:<?=$stageColor?>;opacity:.85;">Order #<?=htmlspecialchars($lookupOrder['order_id'])?> · <?=htmlspecialchars($lookupOrder['product_name'])?></small>
                    </div>
                    <span class="badge badge-<?=getStatusClass($orderStatus)?>" style="font-size:.72rem;padding:.3rem .8rem"><?=getStatusLabel($orderStatus)?></span>
                </div>

                <!-- ======= ORDER SUMMARY ======= -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem;font-size:.85rem;margin-bottom:1rem;background:#F8FAF9;padding:.9rem;border-radius:10px;">
                    <div><strong>Seller:</strong> <?=htmlspecialchars($lookupOrder['seller_name_display'] ?? '—')?></div>
                    <div><strong>Buyer:</strong> <?=htmlspecialchars($lookupOrder['buyer_name'] ?? '—')?></div>
                    <div><strong>Quantity:</strong> <?=number_format((float)$lookupOrder['quantity'],2)?> <?=htmlspecialchars($lookupOrder['unit'] ?? '')?></div>
                    <div><strong>Payment verified:</strong> <?=!empty($lookupOrder['payment_verified']) ? '✅ Yes' : '⏳ No'?></div>
                    <div><strong>Pickup Code:</strong> <code style="background:#FFF8E1;padding:.15rem .5rem;border-radius:6px"><?=htmlspecialchars($lookupOrder['pickup_code'] ?? '—')?></code></div>
                    <div><strong>Buyer Collect Code:</strong> <code style="background:#E8FFF3;padding:.15rem .5rem;border-radius:6px"><?=htmlspecialchars($lookupOrder['buyer_collect_code'] ?? '—')?></code></div>
                </div>

                <!-- ======= EXISTING DOCUMENTS ======= -->
                <?php if ($existingDnRow || $existingGrnRow): ?>
                <div style="margin-bottom:1rem;padding:1rem;background:#F0F7F4;border:1.5px solid #B7E4C7;border-radius:12px;">
                    <h4 style="font-size:.88rem;font-weight:700;color:#1B4332;margin-bottom:.7rem;"><i class="fas fa-file-alt"></i> Existing Documents on this Order</h4>
                    <div style="display:flex;flex-direction:column;gap:.6rem;">
                        <?php if ($existingDnRow): ?>
                        <div style="display:flex;justify-content:space-between;align-items:center;background:#fff;padding:.7rem 1rem;border-radius:10px;border-left:4px solid #0B8457;">
                            <div>
                                <strong style="font-size:.88rem;color:#0B8457;">📄 <?=htmlspecialchars($existingDnRow['note_number'])?></strong>
                                <?php if (!empty($existingDnRow['is_copy'])): ?><span class="badge badge-warning" style="font-size:.65rem;">COPY</span><?php endif; ?>
                                <div style="font-size:.72rem;color:#6B9080;margin-top:.2rem;">
                                    Delivery Note · Generated by <strong><?=ucfirst(htmlspecialchars($existingDnRow['generated_by_role'] ?? 'driver'))?></strong> on <?=date('M d, Y g:i A', strtotime($existingDnRow['generated_at'] ?? 'now'))?>
                                </div>
                            </div>
                            <div style="display:flex;gap:.4rem;">
                                <a href="note.php?type=delivery&id=<?=(int)$existingDnRow['id']?>&hash=<?=urlencode($existingDnRow['verification_hash'] ?? '')?>" target="_blank" class="btn btn-success btn-sm"><i class="fas fa-eye"></i> View / Download</a>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($existingGrnRow): ?>
                        <div style="display:flex;justify-content:space-between;align-items:center;background:#fff;padding:.7rem 1rem;border-radius:10px;border-left:4px solid #2D6A4F;">
                            <div>
                                <strong style="font-size:.88rem;color:#2D6A4F;">✅ <?=htmlspecialchars($existingGrnRow['note_number'])?></strong>
                                <?php if (!empty($existingGrnRow['is_copy'])): ?><span class="badge badge-warning" style="font-size:.65rem;">COPY</span><?php endif; ?>
                                <div style="font-size:.72rem;color:#6B9080;margin-top:.2rem;">
                                    Goods Received Note · Generated by <strong><?=ucfirst(htmlspecialchars($existingGrnRow['generated_by_role'] ?? 'driver'))?></strong> on <?=date('M d, Y g:i A', strtotime($existingGrnRow['generated_at'] ?? 'now'))?>
                                </div>
                            </div>
                            <div style="display:flex;gap:.4rem;">
                                <a href="note.php?type=receipt&id=<?=(int)$existingGrnRow['id']?>&hash=<?=urlencode($existingGrnRow['verification_hash'] ?? '')?>" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-eye"></i> View / Download</a>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- ======= STAGE HINTS ======= -->
                <div style="background:#F8FAF9;padding:.7rem 1rem;border-radius:10px;margin-bottom:1rem;font-size:.78rem;color:#6B9080;">
                    <strong style="color:#1B4332;">Stage rules:</strong>
                    <?php if ($isRefunded): ?>
                        This order was refunded — documents cannot be generated.
                    <?php elseif ($orderStatus === 'pending_payment' || $isEscrow): ?>
                        ⏳ Waiting for the seller to dispatch the goods. DN becomes available after dispatch.
                    <?php elseif ($isDispatched): ?>
                        🚚 Order dispatched. DN can be generated. GRN becomes available once the driver confirms delivery.
                    <?php elseif ($isConfirmed): ?>
                        ✅ Delivery confirmed. GRN can be generated now.
                    <?php elseif ($isCompleted): ?>
                        💰 Order completed. Both DN and GRN should already exist.
                    <?php endif; ?>
                </div>

                <!-- ======= GENERATION FORMS ======= -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem;">
                    <!-- Delivery Note -->
                    <form method="POST" style="border:1.5px solid <?=$dnCanGenerate ? '#0B8457' : '#D8E2DC'?>;border-radius:10px;padding:.8rem;background:<?=$dnCanGenerate ? '#F0FFF7' : '#F8FAF9'?>;<?=$dnCanGenerate ? '' : 'opacity:.6'?>"
                          <?=$dnCanGenerate ? 'onsubmit="return confirm(\'Generate a Delivery Note for this order?\')"' : 'onsubmit="return false"'?>>
                        <input type="hidden" name="action" value="admin_generate_dn">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <input type="hidden" name="order_pk" value="<?=(int)$lookupOrder['id']?>">
                        <h4 style="font-size:.88rem;color:<?=$dnCanGenerate ? '#0B8457' : '#6B9080'?>;margin-bottom:.5rem;"><i class="fas fa-truck"></i> Generate Delivery Note</h4>
                        <?php if (!$dnCanGenerate): ?>
                            <div style="font-size:.72rem;color:#856404;background:#FFF8E1;padding:.4rem .6rem;border-radius:6px;margin-bottom:.5rem;">
                                <i class="fas fa-info-circle"></i>
                                <?php if ($isRefunded): ?>Cannot generate — order refunded.
                                <?php elseif ($orderStatus === 'pending_payment' || $isEscrow): ?>Available after dispatch.
                                <?php else: ?>Not available at this stage.<?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($existingDnRow): ?>
                            <div style="font-size:.72rem;color:#0B8457;background:#E8FFF3;padding:.4rem .6rem;border-radius:6px;margin-bottom:.5rem;">
                                <i class="fas fa-check"></i> A DN already exists (<?=htmlspecialchars($existingDnRow['note_number'])?>). Generating a new one will mark it as <strong>COPY</strong>.
                            </div>
                        <?php endif; ?>
                        <div class="form-group"><label style="font-size:.7rem;">Condition (Seller)</label>
                            <select name="condition_seller" style="font-size:.78rem;" <?=$dnCanGenerate ? '' : 'disabled'?>><option value="good">Good</option><option value="fair">Fair</option><option value="poor">Poor</option><option value="damaged">Damaged</option></select></div>
                        <div class="form-group"><label style="font-size:.7rem;">Condition (Driver)</label>
                            <select name="condition_driver" style="font-size:.78rem;" <?=$dnCanGenerate ? '' : 'disabled'?>><option value="good">Good</option><option value="fair">Fair</option><option value="poor">Poor</option><option value="damaged">Damaged</option></select></div>
                        <div class="form-group"><label style="font-size:.7rem;">Reason for manual generation *</label>
                            <textarea name="admin_reason" rows="2" <?=$dnCanGenerate ? 'required minlength="5"' : 'disabled'?> style="font-size:.78rem;" placeholder="e.g. driver phone failed at pickup"><?=$dnCanGenerate ? '' : 'Not available'?></textarea></div>
                        <button type="submit" class="btn <?=$dnCanGenerate ? 'btn-success' : 'btn-outline'?> btn-sm" style="width:100%;" <?=$dnCanGenerate ? '' : 'disabled'?>>
                            <i class="fas fa-file-signature"></i> <?=$dnCanGenerate ? 'Generate DN' : 'DN Not Available'?>
                        </button>
                    </form>

                    <!-- Goods Received Note -->
                    <form method="POST" style="border:1.5px solid <?=$grnCanGenerate ? '#2D6A4F' : '#D8E2DC'?>;border-radius:10px;padding:.8rem;background:<?=$grnCanGenerate ? '#F0F9F4' : '#F8FAF9'?>;<?=$grnCanGenerate ? '' : 'opacity:.6'?>"
                          <?=$grnCanGenerate ? 'onsubmit="return confirm(\'Generate a Goods Received Note for this order?\')"' : 'onsubmit="return false"'?>>
                        <input type="hidden" name="action" value="admin_generate_grn">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <input type="hidden" name="order_pk" value="<?=(int)$lookupOrder['id']?>">
                        <h4 style="font-size:.88rem;color:<?=$grnCanGenerate ? '#2D6A4F' : '#6B9080'?>;margin-bottom:.5rem;"><i class="fas fa-clipboard-check"></i> Generate Goods Received Note</h4>
                        <?php if (!$grnCanGenerate): ?>
                            <div style="font-size:.72rem;color:#856404;background:#FFF8E1;padding:.4rem .6rem;border-radius:6px;margin-bottom:.5rem;">
                                <i class="fas fa-info-circle"></i>
                                <?php if ($isRefunded): ?>Cannot generate — order refunded.
                                <?php elseif ($orderStatus === 'pending_payment' || $isEscrow || $isDispatched): ?>Available after the driver confirms delivery.
                                <?php else: ?>Not available at this stage.<?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($existingGrnRow): ?>
                            <div style="font-size:.72rem;color:#2D6A4F;background:#E8FFF3;padding:.4rem .6rem;border-radius:6px;margin-bottom:.5rem;">
                                <i class="fas fa-check"></i> A GRN already exists (<?=htmlspecialchars($existingGrnRow['note_number'])?>). Generating a new one will mark it as <strong>COPY</strong>.
                            </div>
                        <?php endif; ?>
                        <div class="form-group"><label style="font-size:.7rem;">Condition (Buyer)</label>
                            <select name="condition_buyer" style="font-size:.78rem;" <?=$grnCanGenerate ? '' : 'disabled'?>><option value="good">Good</option><option value="fair">Fair</option><option value="poor">Poor</option><option value="damaged">Damaged</option></select></div>
                        <div class="form-group"><label style="font-size:.7rem;">Condition (Driver)</label>
                            <select name="condition_driver" style="font-size:.78rem;" <?=$grnCanGenerate ? '' : 'disabled'?>><option value="good">Good</option><option value="fair">Fair</option><option value="poor">Poor</option><option value="damaged">Damaged</option></select></div>
                        <div class="form-group"><label style="font-size:.7rem;">Reason for manual generation *</label>
                            <textarea name="admin_reason" rows="2" <?=$grnCanGenerate ? 'required minlength="5"' : 'disabled'?> style="font-size:.78rem;" placeholder="e.g. delivery happened off-system"><?=$grnCanGenerate ? '' : 'Not available'?></textarea></div>
                        <button type="submit" class="btn <?=$grnCanGenerate ? 'btn-primary' : 'btn-outline'?> btn-sm" style="width:100%;" <?=$grnCanGenerate ? '' : 'disabled'?>>
                            <i class="fas fa-clipboard-check"></i> <?=$grnCanGenerate ? 'Generate GRN' : 'GRN Not Available'?>
                        </button>
                    </form>
                </div>

                <div style="text-align:right;margin-top:.6rem;">
                    <form method="POST" style="display:inline;">
                        <input type="hidden" name="action" value="admin_clear_lookup">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <button type="submit" class="btn btn-outline btn-sm"><i class="fas fa-times"></i> Clear</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <!-- ============ END MANUAL DOCUMENT GENERATION ============ -->

    <div class="stats-grid">
        <div class="stat-card" style="border-left:4px solid #0077B6">
            <div class="stat-number" style="color:#0077B6"><?=$activeOrderCount?></div>
            <div class="stat-label">🚚 Active Orders</div>
        </div>
        <div class="stat-card" style="border-left:4px solid #2D6A4F">
            <div class="stat-number" style="color:#2D6A4F"><?=$completedOrderCount?></div>
            <div class="stat-label">✅ Completed Orders</div>
        </div>
        <div class="stat-card" style="border-left:4px solid #0B8457">
            <div class="stat-number" style="color:#0B8457"><?=$dnIssuedCount?></div>
            <div class="stat-label">📄 Delivery Notes Issued</div>
        </div>
        <div class="stat-card" style="border-left:4px solid #6A1B9A">
            <div class="stat-number" style="color:#6A1B9A"><?=$grnIssuedCount?></div>
            <div class="stat-label">📋 GRNs Issued</div>
        </div>
    </div>

    <?php if(!empty($activeOrdersWithDN)): ?>
    <div class="card" style="border-left:5px solid #0077B6">
        <div class="card-header" style="background:#E3F2FD">
            <div class="card-title"><i class="fas fa-truck" style="color:#0077B6"></i> Active Orders & Delivery Notes</div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Order</th><th>Buyer</th><th>Seller</th><th>Driver</th><th>Status</th><th>Delivery Note</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php foreach($activeOrdersWithDN as $o): ?>
                        <tr>
                            <td><strong><?=htmlspecialchars($o['order_id'] ?? 'N/A')?></strong><br><small><?=htmlspecialchars($o['product_name'])?></small></td>
                           <td><?=htmlspecialchars($o['buyer_name'] ?? '—')?></td>
                           <td><?=htmlspecialchars($o['seller_name_display'] ?? '—')?></td>
                            <td><?=htmlspecialchars($o['driver_name'] ?? '—')?><?php if(!empty($o['vehicle_plate'])): ?><br><code style="font-size:.65rem"><?=htmlspecialchars($o['vehicle_plate'])?></code><?php endif; ?></td>
                            <td><span class="badge badge-<?=getStatusClass($o['status'])?>"><?=getStatusLabel($o['status'])?></span></td>
                            <td>
                                <?php if(!empty($o['dn_number'])): ?>
                                    <code style="background:#E8F5E9;padding:.15rem .5rem;border-radius:6px;font-size:.7rem"><?=htmlspecialchars($o['dn_number'])?></code>
                                    <?php if (!empty($o['dn_admin_generated'])): ?>
                                        <span class="badge badge-warning" title="Manually generated by admin">🛠 Admin</span>
                                    <?php endif; ?><br>
                                    <small style="color:var(--tm)"><?=date('M d, H:i', strtotime($o['dn_generated_at']))?></small>
                                <?php else: ?>
                                    <span class="badge badge-warning">Not yet issued</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if(!empty($o['dn_number'])): ?>
                                    <a href="get_delivery_note.php?order_id=<?=$o['id']?>&format=pdf" target="_blank" class="btn btn-success btn-sm"><i class="fas fa-download"></i> DN</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if(!empty($completedOrdersWithGRN)): ?>
    <div class="card" style="border-left:5px solid #2D6A4F">
        <div class="card-header" style="background:#E8F5E9">
            <div class="card-title"><i class="fas fa-check-circle" style="color:#2D6A4F"></i> Completed Orders & Goods Received Notes</div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Order</th><th>Buyer</th><th>Seller</th><th>Driver</th><th>Total</th><th>Delivery Note</th><th>GRN</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php foreach($completedOrdersWithGRN as $o): ?>
                        <tr>
                            <td><strong><?=htmlspecialchars($o['order_id'] ?? 'N/A')?></strong><br><small><?=htmlspecialchars($o['product_name'])?></small></td>
                            <td><?=htmlspecialchars($o['buyer_name'] ?? '—')?></td>
                            <td><?=htmlspecialchars($o['seller_name_display'] ?? '—')?></td>
                            <td><?=htmlspecialchars($o['driver_name'] ?? '—')?></td>
                            <td>KES <?=number_format($o['total_amount'],0)?></td>
                            <td><?php if(!empty($o['dn_number'])): ?><code style="background:#E8F5E9;padding:.15rem .5rem;border-radius:6px;font-size:.7rem"><?=htmlspecialchars($o['dn_number'])?></code><?php else: ?><span class="badge badge-warning">—</span><?php endif; ?></td>
                            <td><?php if(!empty($o['grn_number'])): ?><code style="background:#E3F2FD;padding:.15rem .5rem;border-radius:6px;font-size:.7rem"><?=htmlspecialchars($o['grn_number'])?></code><?php if (!empty($o['grn_admin_generated'])): ?><span class="badge badge-warning" title="Manually generated by admin">🛠 Admin</span><?php endif; ?><?php else: ?><span class="badge badge-warning">Not issued</span><?php endif; ?></td>
                            <td>
                                <div class="admin-actions">
                                    <?php if(!empty($o['dn_number'])): ?><a href="get_delivery_note.php?order_id=<?=$o['id']?>&format=pdf" target="_blank" class="btn btn-success btn-sm"><i class="fas fa-download"></i> DN</a><?php endif; ?>
                                    <?php if(!empty($o['grn_number'])): ?><a href="get_goods_received_note.php?order_id=<?=$o['id']?>&format=pdf" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-download"></i> GRN</a><?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if(empty($activeOrdersWithDN) && empty($completedOrdersWithGRN)): ?>
    <div class="empty-state" style="background:#fff;border-radius:20px;padding:4rem 2rem;text-align:center;border:1px solid var(--bl);margin-bottom:1rem">
        <i class="fas fa-file-signature" style="font-size:3rem;opacity:.2;color:#0B8457;margin-bottom:1rem;display:block"></i>
        <h3 style="color:#1B4332;font-size:1.1rem;margin-bottom:.4rem">No orders to display</h3>
        <p style="color:var(--tm);font-size:.85rem">There are currently no active or completed orders requiring documents.</p>
    </div>
    <?php endif; ?>
    <?php
}

// ============ RENDER POLICIES EDITOR PAGE (WYSIWYG) ============
function renderPoliciesPage($csrf_token) {
    $policies = [
        'terms'   => getPolicy('terms', 'Terms of Service', '<h2>1. Acceptance of Terms</h2><p>By creating an account or using SmartFarm Kenya, you agree to these Terms of Service. If you do not agree, please do not use the Platform.</p>'),
        'privacy' => getPolicy('privacy', 'Privacy Policy', '<h2>1. Information We Collect</h2><p>When you register on SmartFarm we collect your name, email, phone, location and farm details.</p>'),
        'cookies' => getPolicy('cookies', 'Cookie Policy', '<h2>1. What Are Cookies?</h2><p>Cookies are small text files placed on your device when you visit a website.</p>'),
        'gdpr'    => getPolicy('gdpr', 'GDPR Compliance', '<h2>1. Our Role Under GDPR</h2><p>SmartFarm acts as a Data Controller for account information and a Data Processor for transaction data.</p>'),
    ];
    $activeTab = $_GET['tab'] ?? 'terms';
    if (!isset($policies[$activeTab])) $activeTab = 'terms';
    ?>
    <div class="page-header">
        <h2><i class="fas fa-gavel" style="color:#6A1B9A"></i> Policy Editor</h2>
        <p style="color:var(--tm);font-size:.85rem">Edit the public-facing legal policies. You can use the toolbar to make text bold, add lists, and format it like a Word document.</p>
    </div>

    <div style="display:flex;gap:.4rem;margin-bottom:1rem;flex-wrap:wrap">
        <?php foreach(['terms'=>'📋 Terms of Service','privacy'=>'🔒 Privacy Policy','cookies'=>'🍪 Cookie Policy','gdpr'=>'🇪🇺 GDPR'] as $key=>$label): ?>
            <a href="?page=policies&tab=<?=$key?>" class="btn <?=$activeTab===$key?'btn-primary':'btn-outline'?>"><?=$label?></a>
        <?php endforeach; ?>
    </div>

    <div class="card" style="border-left:5px solid #6A1B9A">
        <div class="card-header" style="background:#F3E5F5">
            <div class="card-title"><i class="fas fa-edit"></i> Editing: <?=htmlspecialchars($policies[$activeTab]['title'])?></div>
            <?php if($policies[$activeTab]['updated_at']): ?>
                <small style="color:var(--tm)">Last updated: <?=date('M d, Y g:i A', strtotime($policies[$activeTab]['updated_at']))?></small>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="save_policy">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <input type="hidden" name="policy_key" value="<?=$activeTab?>">
                
                <div class="form-group">
                    <label>Title *</label>
                    <input type="text" name="policy_title" value="<?=htmlspecialchars($policies[$activeTab]['title'])?>" required>
                </div>

                <div class="form-group">
                    <label>Content (Use the toolbar to format like a Word document)</label>
                    
                    <div style="background:#fff; border:1.5px solid var(--bc); border-radius:8px; overflow:hidden;">
                        <div style="background:#F8FAF9; border-bottom:1px solid var(--bc); padding:.5rem; display:flex; gap:.3rem; flex-wrap:wrap;">
                            <button type="button" onclick="execCmd('bold')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer;"><i class="fas fa-bold"></i></button>
                            <button type="button" onclick="execCmd('italic')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer;"><i class="fas fa-italic"></i></button>
                            <button type="button" onclick="execCmd('underline')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer;"><i class="fas fa-underline"></i></button>
                            <span style="border-right:1px solid #ccc; margin:0 .3rem;"></span>
                            <button type="button" onclick="execCmd('formatBlock', '<h2>')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer; font-weight:bold;">H2</button>
                            <button type="button" onclick="execCmd('formatBlock', '<h3>')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer; font-weight:bold;">H3</button>
                            <button type="button" onclick="execCmd('formatBlock', '<p>')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer;">P</button>
                            <span style="border-right:1px solid #ccc; margin:0 .3rem;"></span>
                            <button type="button" onclick="execCmd('insertUnorderedList')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer;"><i class="fas fa-list-ul"></i></button>
                            <button type="button" onclick="execCmd('insertOrderedList')" style="padding:6px 10px; border:1px solid #ccc; background:#fff; border-radius:4px; cursor:pointer;"><i class="fas fa-list-ol"></i></button>
                        </div>
                        <div id="policyEditor" contenteditable="true" style="padding:1rem; min-height:400px; outline:none; font-family:'Inter',sans-serif; font-size:.9rem; line-height:1.7;">
                            <?=$policies[$activeTab]['content']?>
                        </div>
                    </div>
                    <input type="hidden" name="policy_content" id="policyContentInput">
                </div>
                
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:1rem">
                    <button type="submit" class="btn btn-primary" onclick="document.getElementById('policyContentInput').value = document.getElementById('policyEditor').innerHTML;"><i class="fas fa-save"></i> Save Policy</button>
                    <a href="<?=$activeTab?>.php" target="_blank" class="btn btn-outline"><i class="fas fa-external-link-alt"></i> Preview Public Page</a>
                </div>
            </form>
        </div>
    </div>
    
    <script>
    function execCmd(command, arg = null) {
        document.execCommand(command, false, arg);
        document.getElementById('policyEditor').focus();
    }
    </script>
    <?php
}

// ============ RENDER KYC PAGE ============
function renderKycPage($csrf_token, $kycRequests) {
    global $role;
    $pending = array_filter($kycRequests, fn($k) => $k['status'] === 'pending');
    $approved = array_filter($kycRequests, fn($k) => $k['status'] === 'approved');
    $rejected = array_filter($kycRequests, fn($k) => $k['status'] === 'rejected');
    ?>
    <div class="page-header">
        <h2><i class="fas fa-id-card" style="color:#2D6A4F"></i> KYC / Identity Verification</h2>
        <p style="color:var(--tm);font-size:.85rem">Review and approve user identity documents.</p>
    </div>
    <div class="stats-grid">
        <div class="stat-card" style="border-left:4px solid #FFD166"><div class="stat-number" style="color:#856404"><?=count($pending)?></div><div class="stat-label">⏳ Pending Review</div></div>
        <div class="stat-card" style="border-left:4px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?=count($approved)?></div><div class="stat-label">✅ Approved</div></div>
        <div class="stat-card" style="border-left:4px solid #EF476F"><div class="stat-number" style="color:#A4161A"><?=count($rejected)?></div><div class="stat-label">❌ Rejected</div></div>
    </div>

    <div class="card" style="border-left:5px solid #FFD166">
        <div class="card-header" style="background:#FFF8E1">
            <div class="card-title"><i class="fas fa-clock" style="color:#FFD166"></i> Pending Requests <span class="badge badge-warning"><?=count($pending)?></span></div>
        </div>
        <div class="card-body">
            <?php if(empty($pending)): ?>
                <div style="text-align:center;padding:2.5rem;color:var(--tm)">
                    <i class="fas fa-check-circle" style="font-size:2.5rem;color:#52B788;opacity:.5"></i>
                    <p style="font-weight:600;margin-top:.5rem">No pending KYC requests</p>
                </div>
            <?php else: foreach($pending as $r): ?>
                <div style="border:1.5px solid #FFD166;border-radius:12px;padding:1rem;margin-bottom:1rem;background:#FFFDF5">
                    <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:1rem">
                        <div>
                            <strong><?=htmlspecialchars($r['user_name'])?></strong>
                            <span class="badge badge-info"><?=ucfirst($r['user_role'])?></span>
                            <p style="font-size:.8rem;color:var(--tm);margin-top:.2rem">Requested: <?=date('M d, Y g:i A', strtotime($r['created_at']))?></p>
                            <p style="font-size:.85rem;margin-top:.3rem"><strong>Document Type:</strong> <?=ucfirst(str_replace('_', ' ', $r['document_type']))?></p>
                            <?php if(!empty($r['document_number'])): ?><p style="font-size:.85rem"><strong>Document #:</strong> <?=htmlspecialchars($r['document_number'])?></p><?php endif; ?>
                        </div>
                        <div style="display:flex;flex-direction:column;gap:.5rem">
                            <div style="display:flex;gap:.5rem">
                                <?php if(!empty($r['document_front_path'])): ?>
                                    <a href="get_kyc_document.php?id=<?=(int)$r['id']?>&type=front" target="_blank" class="btn btn-outline btn-sm"><i class="fas fa-id-card"></i> Front</a>
                                <?php endif; ?>
                                <?php if(!empty($r['document_back_path'])): ?>
                                    <a href="get_kyc_document.php?id=<?=(int)$r['id']?>&type=back" target="_blank" class="btn btn-outline btn-sm"><i class="fas fa-id-card"></i> Back</a>
                                <?php endif; ?>
                                <?php if(!empty($r['selfie_path'])): ?>
                                    <a href="get_kyc_document.php?id=<?=(int)$r['id']?>&type=selfie" target="_blank" class="btn btn-outline btn-sm"><i class="fas fa-camera"></i> Selfie</a>
                                <?php endif; ?>
                            </div>
                            <div style="display:flex;gap:.5rem;margin-top:.3rem">
                                <?php 
$isSuper = ($role === 'super_admin');
$btnClass = $isSuper ? 'btn-success' : 'btn-warning';
$btnText = $isSuper ? 'Approve' : 'Recommend Approval';
?>
<div style="display:flex;gap:.5rem;margin-top:.3rem">
    <button class="btn <?=$btnClass?> btn-sm" onclick="showKycReviewModal('<?=htmlspecialchars($r['request_id'], ENT_QUOTES)?>','<?=$isSuper ? 'approve' : 'recommend'?>')">
        <i class="fas <?=$isSuper ? 'fa-check' : 'fa-paper-plane'?>"></i> <?=$btnText?>
    </button>
    <button class="btn btn-danger btn-sm" onclick="showKycReviewModal('<?=htmlspecialchars($r['request_id'], ENT_QUOTES)?>','reject')"><i class="fas fa-times"></i> Reject</button>
</div>

<script>
function showRejectDeletionModal(id) { 
    document.getElementById('rejectDeletionRequestId').value = id; 
    document.getElementById('rejectDeletionModal').style.display = 'flex'; 
}
</script>

                        </div>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-list"></i> All KYC Requests <span class="badge badge-info"><?=count($kycRequests)?></span></div></div>
        <div class="card-body">
            <div class="table-responsive"><table class="table">
                <thead><tr><th>User</th><th>Role</th><th>Doc Type</th><th>Status</th><th>Submitted</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach($kycRequests as $r): 
                    $statusClass = $r['status'] === 'approved' ? 'badge-success' : ($r['status'] === 'rejected' ? 'badge-danger' : 'badge-warning');
                    $statusLabel = $r['status'] === 'approved' ? '✅ Approved' : ($r['status'] === 'rejected' ? '❌ Rejected' : '⏳ Pending');
                ?>
                <tr>
                    <td><strong><?=htmlspecialchars($r['user_name'])?></strong></td>
                    <td><span class="badge badge-info"><?=ucfirst($r['user_role'])?></span></td>
                    <td><?=ucfirst(str_replace('_', ' ', $r['document_type']))?></td>
                    <td><span class="badge <?=$statusClass?>"><?=$statusLabel?></span></td>
                    <td><small><?=date('M d, Y g:i A', strtotime($r['created_at']))?></small></td>
                    <td>
                        <div class="admin-actions">
                            <?php if(!empty($r['document_front_path']) || !empty($r['document_back_path']) || !empty($r['selfie_path'])): ?>
                                <button class="btn btn-info btn-sm" onclick="viewKycDocs(<?=(int)$r['id']?>)"><i class="fas fa-eye"></i> View Docs</button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    </div>

    <div id="kycReviewModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="document.getElementById('kycReviewModal').style.display='none'">✕</button>
            <h3 id="kycModalTitle"><i class="fas fa-id-card"></i> Review KYC</h3>
            <div id="kycDecisionBadge" style="margin:.8rem 0;padding:.6rem .9rem;border-radius:8px;font-weight:600;font-size:.85rem"></div>
            <form method="POST">
                <input type="hidden" name="action" value="process_kyc_request">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <input type="hidden" name="request_id" id="kycRequestId">
                <input type="hidden" name="decision" id="kycDecision">
                <div class="form-group"><label id="kycNotesLabel">Admin Notes</label><textarea name="admin_notes" id="kycAdminNotes" rows="4"></textarea></div>
                <div style="display:flex;gap:.5rem">
                    <button type="submit" class="btn" id="kycSubmitBtn" style="flex:1"></button>
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('kycReviewModal').style.display='none'">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="kycDocsModal" class="modal">
        <div class="modal-content" style="max-width:900px">
            <button class="modal-close" onclick="document.getElementById('kycDocsModal').style.display='none'">✕</button>
            <h3><i class="fas fa-images"></i> KYC Documents</h3>
            <div id="kycDocsBody" style="display:flex;flex-wrap:wrap;gap:1rem;margin-top:1rem"></div>
        </div>
    </div>

    <script>
        function showKycReviewModal(requestId, decision) {
        document.getElementById('kycRequestId').value = requestId;
        document.getElementById('kycDecision').value = decision;
        const badge = document.getElementById('kycDecisionBadge');
        const btn = document.getElementById('kycSubmitBtn');
        
        if (decision === 'approve') {
            badge.style.background = '#D8F3DC'; badge.style.color = '#1B4332';
            badge.innerHTML = '✅ Approving will mark this user as verified.';
            btn.className = 'btn btn-success'; btn.innerHTML = '<i class="fas fa-check"></i> Approve';
        } else if (decision === 'recommend') {
            badge.style.background = '#FFF3CD'; badge.style.color = '#856404';
            badge.innerHTML = '📤 You are recommending this user for approval. The Super Admin will review it.';
            btn.className = 'btn btn-warning'; btn.innerHTML = '<i class="fas fa-paper-plane"></i> Send to Super Admin';
        } else {
            badge.style.background = '#FFD6D6'; badge.style.color = '#660708';
            badge.innerHTML = '❌ User will see your rejection reason.';
            btn.className = 'btn btn-danger'; btn.innerHTML = '<i class="fas fa-times"></i> Reject';
        }
        document.getElementById('kycAdminNotes').value = '';
        document.getElementById('kycReviewModal').style.display = 'flex';
    }
    function viewKycDocs(id) {
        const modal = document.getElementById('kycDocsModal');
        const body = document.getElementById('kycDocsBody');
        body.innerHTML = '<div style="text-align:center;width:100%;padding:2rem"><i class="fas fa-spinner fa-spin"></i></div>';
        modal.style.display = 'flex';
        fetch('get_kyc_document.php?id=' + id + '&type=all&format=json')
            .then(r => r.json())
            .then(d => {
                if (!d.documents || d.documents.length === 0) {
                    body.innerHTML = '<p style="text-align:center;color:#6B9080;width:100%">No documents uploaded.</p>';
                    return;
                }
                body.innerHTML = d.documents.map(doc => `
                    <div style="flex:1;min-width:200px;text-align:center">
                        <p style="font-weight:600;margin-bottom:.5rem;text-transform:capitalize">${doc.type.replace('_',' ')}</p>
                        <img src="${doc.url}" style="max-width:100%;max-height:300px;border-radius:8px;border:1px solid #E8ECEA;cursor:pointer" onclick="window.open('${doc.url}','_blank')">
                    </div>
                `).join('');
            })
            .catch(() => { body.innerHTML = '<p style="text-align:center;color:#EF476F;width:100%">Failed to load documents.</p>'; });
    }
    </script>
    <?php
}

function renderAdminChatPage($csrf_token) {
    global $userId, $role, $userName;
    
    // Super Admin sees all Admins. Admins see only Super Admin.
    if ($role === 'super_admin') {
        $contacts = db_get_rows("SELECT id, name, role FROM users WHERE role IN ('admin', 'county_admin') AND is_active = 1 ORDER BY name ASC");
    } else {
        $contacts = db_get_rows("SELECT id, name, role FROM users WHERE role = 'super_admin' AND is_active = 1");
    }
    
    $activeContactId = isset($_GET['chat_with']) ? intval($_GET['chat_with']) : ($contacts[0]['id'] ?? 0);
    ?>
    <div class="page-header">
        <h2><i class="fas fa-comments" style="color:#4CAF50"></i> Admin Messaging</h2>
        <p style="color:var(--tm);font-size:.85rem">Secure communication between Admins and Super Admin.</p>
    </div>

    <div style="display:flex; gap:1rem; height: 650px; background:#fff; border-radius:12px; border:1px solid var(--bl); overflow:hidden;">
        <!-- Contacts Sidebar -->
        <div style="width: 250px; border-right:1px solid var(--bl); background:#F8FAF9; overflow-y:auto;">
            <?php if(empty($contacts)): ?>
                <p style="padding:1rem; text-align:center; color:var(--tm); font-size:.8rem;">No contacts available.</p>
            <?php else: foreach($contacts as $c): ?>
                <a href="?page=admin-chat&chat_with=<?=$c['id']?>" style="display:block; padding:1rem; border-bottom:1px solid var(--bl); text-decoration:none; color:inherit; <?=$c['id']==$activeContactId ? 'background:#E8F5E9; border-left:4px solid #2D6A4F;' : ''?>">
                    <strong style="display:block; font-size:.9rem;"><?=htmlspecialchars($c['name'])?></strong>
                    <span style="font-size:.7rem; color:var(--tm);"><?=ucfirst(str_replace('_', ' ', $c['role']))?></span>
                </a>
            <?php endforeach; endif; ?>
        </div>

        <!-- Chat Area -->
        <div style="flex:1; display:flex; flex-direction:column;">
            <?php if($activeContactId): 
                // Mark messages from this contact as read
                db_query("UPDATE admin_messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ?", [$activeContactId, $userId]);
                
                $messages = db_get_rows("
                    SELECT * FROM admin_messages 
                    WHERE (sender_id = ? AND receiver_id = ?) 
                       OR (sender_id = ? AND receiver_id = ?) 
                    ORDER BY created_at ASC
                ", [$userId, $activeContactId, $activeContactId, $userId]);
            ?>
                <div class="chat-messages-container" style="flex:1; padding:1rem; overflow-y:auto; display:flex; flex-direction:column; gap:.5rem; background:#F0F4F2;">
                    <?php if(empty($messages)): ?>
                        <p style="text-align:center; color:var(--tm); margin-top:2rem;">No messages yet. Start the conversation.</p>
                    <?php endif; ?>
                    <?php foreach($messages as $m): $isMe = ($m['sender_id'] == $userId); ?>
                        <div style="max-width:70%; padding:.6rem 1rem; border-radius:12px; font-size:.85rem; box-shadow:0 1px 2px rgba(0,0,0,.1); <?=$isMe ? 'align-self:flex-end; background:#2D6A4F; color:#fff; border-bottom-right-radius:2px;' : 'align-self:flex-start; background:#fff; color:#1B4332; border-bottom-left-radius:2px;'?>">
                            <?=nl2br(htmlspecialchars($m['message']))?>
                            <div style="font-size:.6rem; opacity:.7; margin-top:.3rem; text-align:right;"><?=date('M d, H:i', strtotime($m['created_at']))?></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                                <div style="padding:1rem; border-top:1px solid var(--bl); background:#fff;">
                    <form id="chatForm" method="POST" style="display:flex; gap:.5rem;">
                        <input type="hidden" name="action" value="send_admin_message">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <input type="hidden" name="receiver_id" value="<?=$activeContactId?>">
                        <input type="text" name="message" id="chatMessageInput" required placeholder="Type your message here..." style="flex:1; padding:.6rem; border:1.5px solid var(--bc); border-radius:8px;" autocomplete="off">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Send</button>
                    </form>
                </div>
                
                <script>
                document.addEventListener('DOMContentLoaded', function() {
                    const chatForm = document.getElementById('chatForm');
                    if (!chatForm) return;
                    
                    chatForm.addEventListener('submit', function(e) {
                        e.preventDefault(); // Stop page reload
                        
                        const input = document.getElementById('chatMessageInput');
                        const message = input.value.trim();
                        if (!message) return;
                        
                        const formData = new FormData(this);
                        // Make sure this class exists on the div wrapping your messages
                        const messagesContainer = document.querySelector('.chat-messages-container'); 
                        
                        // Clear input immediately for better UX
                        input.value = '';
                        
                        fetch('', {
                            method: 'POST',
                            body: formData
                        }).then(response => {
                            // Append the message to the UI instantly
                            const timeNow = new Date().toLocaleTimeString('en-US', {hour: 'numeric', minute:'2-digit'});
                            
                            const bubble = document.createElement('div');
                            bubble.style.cssText = 'max-width:70%; padding:.6rem 1rem; border-radius:12px; font-size:.85rem; box-shadow:0 1px 2px rgba(0,0,0,.1); align-self:flex-end; background:#2D6A4F; color:#fff; border-bottom-right-radius:2px;';
                            
                            // Basic escaping to prevent HTML injection
                            const div = document.createElement('div');
                            div.textContent = message;
                            const safeMessage = div.innerHTML;
                            
                            bubble.innerHTML = safeMessage.replace(/\n/g, '<br>') + 
                                '<div style="font-size:.6rem; opacity:.7; margin-top:.3rem; text-align:right;">' + timeNow + '</div>';
                            
                            messagesContainer.appendChild(bubble);
                            
                            // Scroll to bottom
                            messagesContainer.scrollTop = messagesContainer.scrollHeight;
                        }).catch(err => {
                            alert('Failed to send message. Please try again.');
                        });
                    });
                });
                </script>
            <?php else: ?>
                <div style="flex:1; display:flex; align-items:center; justify-content:center; color:var(--tm);">Select a contact to start chatting.</div>
            <?php endif; ?>
        </div>
    </div>
        <script>
    document.getElementById('chatForm').addEventListener('submit', function(e) {
        e.preventDefault(); // Stop page reload
        
        const input = document.getElementById('chatMessageInput');
        const message = input.value.trim();
        if (!message) return;
        
        const formData = new FormData(this);
        const messagesContainer = document.querySelector('.chat-messages-container'); // We need to add this class to the div holding messages
        
        // Clear input immediately for better UX
        input.value = '';
        
        fetch('', {
            method: 'POST',
            body: formData
        }).then(response => {
            // Append the message to the UI instantly
            const timeNow = new Date().toLocaleTimeString('en-US', {hour: 'numeric', minute:'2-digit'});
            
            const bubble = document.createElement('div');
            bubble.style.cssText = 'max-width:70%; padding:.6rem 1rem; border-radius:12px; font-size:.85rem; box-shadow:0 1px 2px rgba(0,0,0,.1); align-self:flex-end; background:#2D6A4F; color:#fff; border-bottom-right-radius:2px;';
            bubble.innerHTML = escapeHtml(message).replace(/\n/g, '<br>') + 
                '<div style="font-size:.6rem; opacity:.7; margin-top:.3rem; text-align:right;">' + timeNow + '</div>';
            
            messagesContainer.appendChild(bubble);
            
            // Scroll to bottom
            messagesContainer.scrollTop = messagesContainer.scrollHeight;
        });
    });
    
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
    </script>
    <?php
}

function renderAdminTicketsPage($csrf_token) {
    global $userId;
    // Super Admin sees all tickets. Admins see their own.
    $role = $_SESSION['user']['role'] ?? 'guest';
    $filter = ($role === 'super_admin') ? "" : "WHERE t.admin_id = {$userId}";
    
    $tickets = db_get_rows("
        SELECT t.*, u.name as admin_name, tu.name as target_user_name 
        FROM admin_tickets t 
        JOIN users u ON t.admin_id = u.id 
        LEFT JOIN users tu ON t.target_user_id = tu.id 
        {$filter} 
        ORDER BY t.created_at DESC
    ");
    ?>
    <div class="page-header">
        <h2><i class="fas fa-ticket-alt" style="color:#FFD166"></i> Admin Requests & Tickets</h2>
    </div>
    
    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Ticket</th>
                            <th>Requested By</th>
                            <th>Action Needed</th>
                            <th>Target User</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($tickets)): ?>
                            <tr><td colspan="6" style="text-align:center;padding:2rem;color:var(--tm);">No tickets found.</td></tr>
                        <?php endif; ?>
                        <?php foreach($tickets as $t): 
                            $statusClass = $t['status'] === 'resolved' ? 'badge-success' : ($t['status'] === 'rejected' ? 'badge-danger' : 'badge-warning');
                        ?>
                        <tr>
                            <td><strong><?=htmlspecialchars($t['ticket_ref'])?></strong><br><small><?=date('M d, H:i', strtotime($t['created_at']))?></small></td>
                            <td><?=htmlspecialchars($t['admin_name'])?></td>
                            <td><span class="badge badge-info"><?=ucfirst(str_replace('_', ' ', $t['request_type']))?></span></td>
                            <td><?=htmlspecialchars($t['target_user_name'] ?? 'N/A')?></td>
                            <td><span class="badge <?=$statusClass?>"><?=ucfirst($t['status'])?></span></td>
                            <td>
                                <?php if ($role === 'super_admin' && $t['status'] === 'pending'): ?>
                                    <button class="btn btn-primary btn-sm" onclick="openFulfillTicketModal(<?=$t['id']?>, '<?=htmlspecialchars(addslashes($t['ticket_ref']))?>', '<?=htmlspecialchars(addslashes($t['request_type']))?>')">
                                        <i class="fas fa-check"></i> Fulfill
                                    </button>
                                <?php elseif ($t['status'] === 'resolved'): ?>
                                    <a href="<?=htmlspecialchars($t['attachment_url'])?>" target="_blank" class="btn btn-success btn-sm"><i class="fas fa-download"></i> View Document</a>
                                <?php else: ?>
                                    <small style="color:var(--tm)"><?=htmlspecialchars($t['super_admin_notes'] ?? '—')?></small>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Fulfill Ticket Modal -->
    <div id="fulfillTicketModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="document.getElementById('fulfillTicketModal').style.display='none'">✕</button>
            <h3><i class="fas fa-check-circle" style="color:#2D6A4F"></i> Fulfill Ticket</h3>
            <p style="font-size:.85rem;margin:.5rem 0">Ticket: <strong id="fulfillTicketRef"></strong></p>
                                   <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="fulfill_ticket">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <input type="hidden" name="ticket_id" id="fulfillTicketId">
                
                <div class="form-group">
                    <label>Super Admin Notes (Sent to Admin) *</label>
                    <textarea name="super_admin_notes" rows="2" required placeholder="e.g., Data has been exported. See attached file."></textarea>
                </div>

                <div style="background:#F0F7F4; padding:1rem; border-radius:8px; margin-bottom:1rem; border:1px dashed #2D6A4F;">
                    <p style="font-size:.8rem; font-weight:600; color:#2D6A4F; margin-bottom:.5rem;">Option A: Upload File</p>
                    <div class="form-group" style="margin-bottom:0;">
                        <input type="file" name="ticket_file" accept=".pdf,.csv,.json,.txt,.xlsx,.zip">
                        <small style="color:var(--tm);font-size:.7rem;display:block;margin-top:.2rem;">Max 10MB. If you upload a file, the link below is ignored.</small>
                    </div>
                </div>

                <div style="background:#FFF8E1; padding:1rem; border-radius:8px; margin-bottom:1rem; border:1px dashed #FFD166;">
                    <p style="font-size:.8rem; font-weight:600; color:#856404; margin-bottom:.5rem;">Option B: Paste Link</p>
                    <div class="form-group" style="margin-bottom:0;">
                        <input type="url" name="attachment_url" placeholder="e.g., https://yourdomain.com/exports/EXP123.json">
                    </div>
                </div>
                
                <button type="submit" class="btn btn-success" style="width:100%">Mark as Resolved & Notify Admin</button>
            </form>
        </div>
    </div>
    
    <script>
    function openFulfillTicketModal(id, ref, type) {
        document.getElementById('fulfillTicketId').value = id;
        document.getElementById('fulfillTicketRef').textContent = ref + ' (' + type.replace('_', ' ') + ')';
        document.getElementById('fulfillTicketModal').style.display = 'flex';
    }
    </script>
    <?php
}

// ============ RENDER SETTLEMENT HISTORY PAGE ============
function renderSettlementHistoryPage() {
    global $csrf_token, $platformBankAccount;
    $settlements = getPlatformSettlements(100);
    ?>
    <div class="page-header">
        <h2><i class="fas fa-university" style="color:#2D6A4F"></i> Settlement History</h2>
        <p style="color:var(--tm);font-size:.85rem">A complete audit log of all platform revenue transferred to the bank.</p>
    </div>

    <div class="card" style="border-left:5px solid #2D6A4F">
        <div class="card-header" style="background:#F0F7F4">
            <div class="card-title"><i class="fas fa-info-circle" style="color:#2D6A4F"></i> Bank Account Details</div>
        </div>
        <div class="card-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;font-size:.85rem">
                <div><strong>Bank Name:</strong> <?=htmlspecialchars($platformBankAccount['bank_name'])?></div>
                <div><strong>Account Name:</strong> <?=htmlspecialchars($platformBankAccount['account_name'])?></div>
                <div><strong>Account Number:</strong> ****<?=htmlspecialchars(substr($platformBankAccount['account_number'], -4))?></div>
                <div><strong>Branch:</strong> <?=htmlspecialchars($platformBankAccount['branch'])?></div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-list"></i> All Settlements <span class="badge badge-info"><?=count($settlements)?></span></div>
            <form method="POST" onsubmit="return confirm('Trigger immediate settlement of all pending fees?')">
                <input type="hidden" name="action" value="trigger_settlement">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <button class="btn btn-warning btn-sm"><i class="fas fa-bolt"></i> Force Settle Now</button>
            </form>
        </div>
        <div class="card-body">
            <?php if(empty($settlements)): ?>
                <div style="text-align:center;padding:3rem;color:var(--tm)">
                    <i class="fas fa-receipt" style="font-size:3rem;opacity:.2;display:block;margin-bottom:1rem"></i>
                    <h3 style="color:var(--pd)">No settlements yet</h3>
                    <p>Once orders are completed and the 8-hour window passes, settlements will appear here.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Settlement ID</th>
                                <th>Date</th>
                                <th>Amount</th>
                                <th>Orders</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($settlements as $s): 
                                $orderIds = json_decode($s['order_ids'] ?? '[]', true);
                                $orderCount = is_array($orderIds) ? count($orderIds) : 0;
                            ?>
                            <tr>
                                <td><strong><?=htmlspecialchars($s['settlement_id'])?></strong></td>
                                <td><?=date('M d, Y g:i A', strtotime($s['batch_date'] ?? $s['created_at']))?></td>
                                <td style="color:#2D6A4F;font-weight:700">KES <?=number_format((float)$s['amount'], 2)?></td>
                                <td><span class="badge badge-info"><?=$orderCount?> orders</span></td>
                                <td>
                                    <?php if($s['status'] === 'completed'): ?>
                                        <span class="badge badge-success">✅ Completed</span>
                                    <?php elseif($s['status'] === 'pending'): ?>
                                        <span class="badge badge-warning">⏳ Pending</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger">❌ Failed</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button type="button" class="btn btn-primary btn-sm" onclick="viewSettlementDetails('<?=htmlspecialchars($s['settlement_id'], ENT_QUOTES)?>', '<?=number_format((float)$s['amount'], 2)?>', '<?=htmlspecialchars($s['order_ids'] ?? '[]', ENT_QUOTES)?>', '<?=htmlspecialchars($s['status'])?>')">
                                        <i class="fas fa-eye"></i> View
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div id="settlementDetailsModal" class="modal">
        <div class="modal-content" style="max-width:700px">
            <button class="modal-close" onclick="document.getElementById('settlementDetailsModal').style.display='none'">✕</button>
            <h3><i class="fas fa-file-invoice-dollar" style="color:#2D6A4F"></i> Settlement Details</h3>
            <p style="font-size:.85rem;color:var(--tm);margin:.5rem 0">
                <strong>ID:</strong> <span id="settlementModalId"></span> | 
                <strong>Amount:</strong> <span id="settlementModalAmount" style="color:#2D6A4F;font-weight:700"></span>
            </p>
            <div id="settlementModalStatus" style="margin-bottom:1rem"></div>
            <h4 style="font-size:.9rem;margin-bottom:.5rem;color:var(--pd)">Orders in this batch:</h4>
            <div id="settlementOrdersList" style="max-height:300px;overflow-y:auto;background:#F8FAF9;border-radius:8px;padding:.5rem"></div>
        </div>
    </div>

    <script>
    const settlementOrdersData = <?=json_encode(array_reduce($settlements, function($carry, $s) {
        $carry[$s['settlement_id']] = getSettlementOrders($s['order_ids'] ?? '[]');
        return $carry;
    }, []))?>;

    function viewSettlementDetails(id, amount, orderIdsJson, status) {
        document.getElementById('settlementModalId').textContent = id;
        document.getElementById('settlementModalAmount').textContent = 'KES ' + amount;
        
        let statusHtml = '';
        if (status === 'completed') statusHtml = '<span class="badge badge-success" style="font-size:.8rem;padding:.3rem .8rem">✅ Completed — Funds transferred to bank</span>';
        else if (status === 'pending') statusHtml = '<span class="badge badge-warning" style="font-size:.8rem;padding:.3rem .8rem">⏳ Pending — Awaiting transfer</span>';
        else statusHtml = '<span class="badge badge-danger" style="font-size:.8rem;padding:.3rem .8rem">❌ Failed</span>';
        document.getElementById('settlementModalStatus').innerHTML = statusHtml;
        
        const orders = settlementOrdersData[id] || [];
        const listEl = document.getElementById('settlementOrdersList');
        if (orders.length === 0) {
            listEl.innerHTML = '<p style="text-align:center;color:#6B9080;padding:1rem">No order details available.</p>';
        } else {
            listEl.innerHTML = orders.map(o => `
                <div style="display:flex;justify-content:space-between;padding:.5rem .8rem;border-bottom:1px solid #E8ECEA;font-size:.82rem">
                    <div>
                        <strong>#${escapeHtml(o.order_id)}</strong> — ${escapeHtml(o.product_name)}
                        <div style="font-size:.7rem;color:#6B9080">Completed: ${formatDate(o.completed_at)}</div>
                    </div>
                    <div style="color:#2D6A4F;font-weight:700">KES ${Number(o.service_fee).toLocaleString()}</div>
                </div>
            `).join('');
        }
        
        document.getElementById('settlementDetailsModal').style.display = 'flex';
    }
    </script>
    <?php
}

// ============ RENDER ANALYTICS PAGE ============
function renderAnalyticsPage() {
    global $salesReport, $userGrowthReport, $productPerformance, $totalRevenue, $totalOrders, $totalUsers;
    ?>
    <div class="page-header">
        <h2><i class="fas fa-chart-bar" style="color:#2D6A4F"></i> Reporting & Analytics</h2>
        <p style="color:var(--tm);font-size:.85rem">Business intelligence and performance metrics.</p>
    </div>

    <div class="stats-grid">
        <div class="stat-card" style="border-left:4px solid #2D6A4F">
            <div class="stat-icon" style="color:#2D6A4F">💰</div>
            <div class="stat-number" style="color:#2D6A4F">KES <?=number_format($totalRevenue, 0)?></div>
            <div class="stat-label">Total Revenue</div>
        </div>
        <div class="stat-card" style="border-left:4px solid #52B788">
            <div class="stat-icon" style="color:#52B788">🛒</div>
            <div class="stat-number" style="color:#2D6A4F"><?=$totalOrders?></div>
            <div class="stat-label">Total Orders</div>
        </div>
        <div class="stat-card" style="border-left:4px solid #FFD166">
            <div class="stat-icon" style="color:#FFD166">👥</div>
            <div class="stat-number" style="color:#856404"><?=$totalUsers?></div>
            <div class="stat-label">Total Users</div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-chart-line"></i> Sales Report (Last 30 Days)</div></div>
        <div class="card-body">
            <?php if(empty($salesReport)): ?><p style="text-align:center;color:var(--tm)">No sales data available.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Date</th><th>Orders</th><th>Total Sales</th><th>Service Fees</th></tr></thead>
                <tbody>
                <?php foreach($salesReport as $r): ?>
                    <tr><td><?=date('M d, Y', strtotime($r['date']))?></td><td><?=$r['order_count']?></td><td>KES <?=number_format($r['total_sales'], 0)?></td><td style="color:#2D6A4F;font-weight:600">KES <?=number_format($r['service_fees'], 0)?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-user-plus"></i> User Growth (Last 30 Days)</div></div>
        <div class="card-body">
            <?php if(empty($userGrowthReport)): ?><p style="text-align:center;color:var(--tm)">No user data available.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Date</th><th>New Users</th></tr></thead>
                <tbody>
                <?php foreach($userGrowthReport as $r): ?>
                    <tr><td><?=date('M d, Y', strtotime($r['date']))?></td><td><?=$r['new_users']?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-trophy"></i> Top Products by Revenue</div></div>
        <div class="card-body">
            <?php if(empty($productPerformance)): ?><p style="text-align:center;color:var(--tm)">No product data available.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Product</th><th>Category</th><th>Orders</th><th>Quantity Sold</th><th>Revenue</th></tr></thead>
                <tbody>
                <?php foreach($productPerformance as $p): ?>
                    <tr><td><strong><?=htmlspecialchars($p['name'])?></strong></td><td><span class="badge badge-info"><?=ucfirst($p['category'])?></span></td><td><?=$p['order_count']?></td><td><?=number_format($p['total_quantity'], 2)?></td><td style="color:#2D6A4F;font-weight:600">KES <?=number_format($p['total_revenue'], 0)?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

// ============ RENDER SETTINGS PAGE ============
function renderSettingsPage($csrf_token, $broadcastHistory, $maintenanceMode, $maintenanceMessage) {
    global $systemSettings, $role, $timeout, $settlementWindowHours, $googleMapsApiKey, $platformBankAccount;
    ?>
    <div class="page-header">
        <h2><i class="fas fa-cog" style="color:#2D6A4F"></i> System Settings & Communication</h2>
        <p style="color:var(--tm);font-size:.85rem">Manage maintenance mode, broadcasts, security, and platform configuration.</p>
    </div>

    <!-- Maintenance Mode -->
    <div class="card" style="border-left:5px solid <?=$maintenanceMode == '1' ? '#EF476F' : '#2D6A4F'?>">
        <div class="card-header" style="background:<?=$maintenanceMode == '1' ? '#FFEBEE' : '#E8F5E9'?>">
            <div class="card-title"><i class="fas fa-tools"></i> Maintenance Mode <?php if($maintenanceMode == '1'): ?><span class="badge badge-danger">Enabled</span><?php else: ?><span class="badge badge-success">Disabled</span><?php endif; ?></div>
        </div>
        <div class="card-body">
            <form method="POST" id="maintenanceForm">
                <input type="hidden" name="action" value="toggle_maintenance">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <div style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center">
                    <label style="display:flex;align-items:center;gap:.5rem;font-weight:600;cursor:pointer"><input type="checkbox" name="maintenance_enabled" value="1" <?=$maintenanceMode == '1' ? 'checked' : ''?> onchange="document.getElementById('maintenanceForm').submit()"> Enable</label>
                    <div style="flex:1;min-width:200px"><input type="text" name="maintenance_message" value="<?=htmlspecialchars($maintenanceMessage)?>" style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px"></div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Update</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Broadcast Announcement -->
    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-paper-plane" style="color:#2D6A4F"></i> Send Broadcast Announcement</div></div>
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="send_broadcast">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <div class="form-group"><label>Subject *</label><input type="text" name="subject" required></div>
                <div class="form-group"><label>Message *</label><textarea name="message" rows="4" required></textarea></div>
                <div class="form-group"><label>Recipients *</label>
                    <select name="recipient_type" required>
                        <option value="all">📢 All Users</option><option value="farmers">🌾 Farmers</option><option value="buyers">🛒 Buyers</option><option value="specialists">📚 Specialists</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Send Broadcast</button>
            </form>
        </div>
    </div>

    <!-- Broadcast History -->
    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-history"></i> Broadcast History <span class="badge badge-info"><?=count($broadcastHistory)?></span></div></div>
        <div class="card-body">
            <?php if(empty($broadcastHistory)): ?><p style="color:var(--tm);text-align:center;padding:1rem">No broadcasts yet.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table"><thead><tr><th>Subject</th><th>Recipients</th><th>Sent By</th><th>Date</th></tr></thead><tbody>
            <?php foreach($broadcastHistory as $b): ?>
                <tr><td><strong><?=htmlspecialchars($b['subject'])?></strong></td><td><span class="badge badge-info"><?=ucfirst($b['recipient_type'])?></span> (<?=$b['recipient_count']?>)</td><td><?=htmlspecialchars($b['sender_name'])?></td><td><small><?=date('M d, Y g:i A', strtotime($b['sent_at']))?></small></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Security Settings -->
    <div class="card" style="border-left:5px solid #FFD166">
        <div class="card-header" style="background:#FFF8E1">
            <div class="card-title"><i class="fas fa-shield-alt" style="color:#FFD166"></i> Security Settings</div>
        </div>
        <div class="card-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">
                <div class="form-group">
                    <label>Session Timeout (minutes)</label>
                    <input type="number" value="<?=round(($timeout ?? 180) / 60)?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2">
                </div>
                <div class="form-group">
                    <label>CSRF Protection</label>
                    <input type="text" value="Enabled" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2;color:#2D6A4F;font-weight:600">
                </div>
                <div class="form-group">
                    <label>Settlement Window (hours)</label>
                    <input type="number" value="<?=$settlementWindowHours ?? 8?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2">
                </div>
                <div class="form-group">
                    <label>Google Maps API</label>
                    <input type="text" value="<?=!empty($googleMapsApiKey) ? 'Configured' : 'Not configured'?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2;color:<?=!empty($googleMapsApiKey) ? '#2D6A4F' : '#EF476F'?>;font-weight:600">
                </div>
            </div>
        </div>
    </div>

    <!-- Platform Configuration -->
    <div class="card" style="border-left:5px solid #0077B6">
        <div class="card-header" style="background:#E3F2FD">
            <div class="card-title"><i class="fas fa-key" style="color:#0077B6"></i> Platform Configuration</div>
        </div>
        <div class="card-body">
            <p style="font-size:.85rem;color:var(--tm);margin-bottom:1rem">These values are read-only for security. To change them, update your <code>config.php</code> file directly.</p>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">
                <div class="form-group">
                    <label>Bank Name</label>
                    <input type="text" value="<?=htmlspecialchars($platformBankAccount['bank_name'])?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2">
                </div>
                <div class="form-group">
                    <label>Account Name</label>
                    <input type="text" value="<?=htmlspecialchars($platformBankAccount['account_name'])?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2">
                </div>
                <div class="form-group">
                    <label>Account Number (Masked)</label>
                    <input type="text" value="****<?=htmlspecialchars(substr($platformBankAccount['account_number'], -4))?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2">
                </div>
                <div class="form-group">
                    <label>Branch</label>
                    <input type="text" value="<?=htmlspecialchars($platformBankAccount['branch'])?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2">
                </div>
                <div class="form-group">
                    <label>SWIFT Code</label>
                    <input type="text" value="<?=htmlspecialchars($platformBankAccount['swift_code'])?>" disabled style="width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;background:#F0F4F2">
                </div>
            </div>
        </div>
    </div>
    <?php
}

// ============ RENDER FINANCIALS PAGE ============
function renderFinancialsPage() {
    global $totalRevenue, $totalEscrow, $totalPayouts, $totalSettledToBank, $pendingSettlementTotal, $nextSettlementTime, $allOrders, $csrf_token, $role, $platformBankAccount;
    if ($role === 'super_admin') { processPlatformSettlements(8); }
    ?>
    <div class="page-header">
        <h2><i class="fas fa-chart-pie" style="color:#2D6A4F"></i> Financial Overview</h2>
        <p style="color:var(--tm);font-size:.85rem">Clear separation of platform revenue and client escrow funds. Platform fees are auto-settled to the bank after 8 hours.</p>
    </div>

    <div class="card" style="border-left:5px solid #FFD166;background:#FFFDF5;margin-bottom:1rem">
        <div class="card-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;padding:.8rem 1rem">
            <div style="display:flex;align-items:center;gap:.8rem">
                <i class="fas fa-clock" style="font-size:1.5rem;color:#856404"></i>
                <div>
                    <strong style="color:#856404;font-size:.9rem">8-Hour Settlement Rule Active</strong>
                    <p style="font-size:.78rem;color:#6B9080;margin-top:.2rem">Service fees are held for 8 hours to protect against disputes, then auto-transferred to the bank.</p>
                </div>
            </div>
            <?php if($role === 'super_admin'): ?>
            <form method="POST" onsubmit="return confirm('Trigger immediate settlement of all pending fees? This bypasses the 8-hour hold.')">
                <input type="hidden" name="action" value="trigger_settlement">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <button class="btn btn-warning btn-sm"><i class="fas fa-bolt"></i> Force Settle Now</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card" style="border-left:5px solid #2D6A4F">
            <div class="stat-icon" style="color:#2D6A4F">💵</div>
            <div class="stat-number" style="color:#2D6A4F">KES <?=number_format($totalRevenue, 0)?></div>
            <div class="stat-label">Total Platform Revenue</div>
            <small style="color:var(--tm);display:block;margin-top:.3rem">All service fees earned</small>
        </div>
        <div class="stat-card" style="border-left:5px solid #52B788">
            <div class="stat-icon" style="color:#52B788">🏦</div>
            <div class="stat-number" style="color:#2D6A4F">KES <?=number_format($totalSettledToBank, 0)?></div>
            <div class="stat-label">Settled to Bank</div>
            <small style="color:var(--tm);display:block;margin-top:.3rem">Transferred to bank</small>
        </div>
        <div class="stat-card" style="border-left:5px solid #FFD166">
            <div class="stat-icon" style="color:#FFD166">⏳</div>
            <div class="stat-number" style="color:#856404">KES <?=number_format($pendingSettlementTotal, 0)?></div>
            <div class="stat-label">Pending Settlement</div>
            <small style="color:var(--tm);display:block;margin-top:.3rem">Held for 8-hour dispute window</small>
        </div>
        <div class="stat-card" style="border-left:5px solid #0077B6">
            <div class="stat-icon" style="color:#0077B6">🔒</div>
            <div class="stat-number" style="color:#0077B6">KES <?=number_format($totalEscrow, 0)?></div>
            <div class="stat-label">Funds in Escrow</div>
            <small style="color:var(--tm);display:block;margin-top:.3rem">Held for sellers (not platform)</small>
        </div>
        <div class="stat-card" style="border-left:5px solid #2D6A4F">
            <div class="stat-icon" style="color:#2D6A4F">💸</div>
            <div class="stat-number" style="color:#2D6A4F">KES <?=number_format($totalPayouts, 0)?></div>
            <div class="stat-label">Released to Sellers</div>
            <small style="color:var(--tm);display:block;margin-top:.3rem">Total payouts completed</small>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-university"></i> Bank Settlement Details</div></div>
        <div class="card-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;font-size:.85rem">
                <div><strong>Bank Name:</strong> <?=htmlspecialchars($platformBankAccount['bank_name'])?></div>
                <div><strong>Account Name:</strong> <?=htmlspecialchars($platformBankAccount['account_name'])?></div>
                <div><strong>Account Number:</strong> ****<?=htmlspecialchars(substr($platformBankAccount['account_number'], -4))?></div>
                <div><strong>Branch:</strong> <?=htmlspecialchars($platformBankAccount['branch'])?></div>
                <div><strong>SWIFT Code:</strong> <?=htmlspecialchars($platformBankAccount['swift_code'])?></div>
                <div><strong>Next Auto-Settlement:</strong> 
                    <?php if($nextSettlementTime): ?>
                        <?=date('M d, Y g:i A', strtotime($nextSettlementTime))?>
                        <span style="color:#856404;font-weight:600">(in <?=round((strtotime($nextSettlementTime) - time()) / 3600, 1)?> hours)</span>
                    <?php else: ?>No pending completions<?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-list"></i> Recent Financial Transactions</div></div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Order</th><th>Total Paid</th><th>Service Fee (Revenue)</th><th>Escrow Amount (Client)</th><th>Status</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php foreach($allOrders as $o): $sf = $o['service_fee'] ?? 0; $escrow = $o['subtotal'] ?? ($o['total_amount'] - $sf); ?>
                        <tr>
                            <td><strong><?=htmlspecialchars($o['order_id'] ?? 'N/A')?></strong></td>
                            <td>KES <?=number_format($o['total_amount'],0)?></td>
                            <td style="color:#2D6A4F;font-weight:600">KES <?=number_format($sf,0)?></td>
                            <td style="color:#856404;font-weight:600">KES <?=number_format($escrow,0)?></td>
                            <td><span class="badge badge-<?=getStatusClass($o['status'])?>"><?=getStatusLabel($o['status'])?></span></td>
                            <td><small><?=date('M d, Y', strtotime($o['ordered_at']))?></small></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}

// ============ RENDER MARKET PRICES PAGE ============
function renderMarketPricesPage($csrf_token, $marketPrices) {
    ?>
    <div class="page-header">
        <h2><i class="fas fa-chart-line" style="color:#2D6A4F"></i> Market Price Management</h2>
        <p style="color:var(--tm);font-size:.85rem;">Update the crops that appear in the live price ticker on the homepage.</p>
    </div>
    <div class="card" style="border-left:5px solid #2D6A4F;background:#F0F7F4">
        <div class="card-body" style="padding:.9rem 1.2rem">
            <div style="display:flex;align-items:flex-start;gap:.7rem">
                <i class="fas fa-info-circle" style="color:#2D6A4F;font-size:1.3rem;margin-top:.1rem"></i>
                <div style="font-size:.82rem;color:#1B4332;line-height:1.6">
                    <strong>Tips for accurate ticker prices:</strong><br>
                    • Update prices <strong>once every morning</strong> based on Wakulima Market rates<br>
                    • <strong>Min</strong> = farmgate/wholesale · <strong>Max</strong> = retail · <strong>Avg</strong> = most buyers pay<br>
                    • Keep <strong>units consistent</strong> — "kg", "90kg bag", "tray", "litre"<br>
                    • <strong>Duplicates are auto-blocked</strong> — same crop + county updates instead of adding new
                </div>
            </div>
        </div>
    </div>
    <div class="stats-grid">
        <div class="stat-card" style="border-left:4px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?=count($marketPrices)?></div><div class="stat-label">📊 Crops in Ticker</div></div>
        <div class="stat-card" style="border-left:4px solid #52B788"><div class="stat-number" style="color:#52B788"><?php $c=0; foreach($marketPrices as $mp) if(($mp['category']??'')==='crops') $c++; echo $c;?></div><div class="stat-label">🌾 Crops</div></div>
        <div class="stat-card" style="border-left:4px solid #FF8C00"><div class="stat-number" style="color:#FF8C00"><?php $l=0; foreach($marketPrices as $mp) if(($mp['category']??'')==='livestock') $l++; echo $l;?></div><div class="stat-label">🐄 Livestock</div></div>
        <div class="stat-card" style="border-left:4px solid #6B9080"><div class="stat-number" style="color:#1B4332;font-size:1.2rem"><?php $last=null; foreach($marketPrices as $mp){$t=strtotime($mp['recorded_at']??'');if(!$last||$t>$last)$last=$t;} echo $last?date('M j, g:i A',$last):'Never';?></div><div class="stat-label">⏱ Last Updated</div></div>
    </div>
    <div class="card" style="border-left:5px solid #52B788">
        <div class="card-header" style="background:#E8F5E9"><div class="card-title"><i class="fas fa-plus-circle" style="color:#2D6A4F"></i> Add New Crop to Ticker</div></div>
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_market_price">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:.8rem">
                    <div class="form-group"><label>Product Name *</label><input type="text" name="product_name" required></div>
                    <div class="form-group"><label>Category *</label><select name="category" required><option value="crops">🌾 Crops</option><option value="livestock">🐄 Livestock</option></select></div>
                    <div class="form-group"><label>Unit *</label><input type="text" name="unit" required placeholder="kg / 90kg bag / tray"></div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:.8rem">
                    <div class="form-group"><label>Min Price (KES) *</label><input type="number" name="min_price" step="0.01" required></div>
                    <div class="form-group"><label>Max Price (KES) *</label><input type="number" name="max_price" step="0.01" required></div>
                    <div class="form-group"><label>Avg Price (KES) *</label><input type="number" name="avg_price" step="0.01" required></div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem">
                    <div class="form-group"><label>Market Location</label><input type="text" name="market_location" placeholder="e.g., Wakulima Market"></div>
                    <div class="form-group"><label>County *</label><input type="text" name="county" required placeholder="e.g., Nairobi"></div>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> Add to Ticker</button>
            </form>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <div class="card-title"><i class="fas fa-list"></i> Current Ticker Crops <span class="badge badge-info"><?=count($marketPrices)?></span></div>
            <form method="POST" style="display:inline" onsubmit="return confirm('Keep only the newest entry for each crop + county combination. Continue?')">
                <input type="hidden" name="action" value="cleanup_market_duplicates">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <button class="btn btn-warning btn-sm"><i class="fas fa-broom"></i> Cleanup Duplicates</button>
            </form>
        </div>
        <div class="card-body">
            <?php if(empty($marketPrices)): ?>
                <p style="color:var(--tm);text-align:center;padding:2.5rem">No crops in the ticker yet.</p>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Product</th><th>Category</th><th>Min</th><th>Max</th><th>Avg</th><th>Unit</th><th>Location</th><th>Updated</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php foreach($marketPrices as $mp): ?>
                        <tr data-id="<?=$mp['id']?>">
                            <td><input type="text" class="inline-edit" data-field="product_name" value="<?=htmlspecialchars($mp['product_name'])?>" style="width:100%;padding:.3rem;border:1px solid transparent;border-radius:4px;font-size:.8rem;font-weight:600;background:transparent"></td>
                            <td><select class="inline-edit" data-field="category" style="width:100%;padding:.3rem;border:1px solid transparent;border-radius:4px;font-size:.75rem;background:transparent"><option value="crops" <?=$mp['category']==='crops'?'selected':''?>>🌾 Crops</option><option value="livestock" <?=$mp['category']==='livestock'?'selected':''?>>🐄 Livestock</option></select></td>
                            <td><input type="number" step="0.01" class="inline-edit" data-field="min_price" value="<?=$mp['min_price']?>" style="width:100%;padding:.3rem;border:1px solid transparent;border-radius:4px;font-size:.8rem;background:transparent"></td>
                            <td><input type="number" step="0.01" class="inline-edit" data-field="max_price" value="<?=$mp['max_price']?>" style="width:100%;padding:.3rem;border:1px solid transparent;border-radius:4px;font-size:.8rem;background:transparent"></td>
                            <td><input type="number" step="0.01" class="inline-edit" data-field="avg_price" value="<?=$mp['avg_price']?>" style="width:100%;padding:.3rem;border:1px solid transparent;border-radius:4px;font-size:.8rem;background:transparent"></td>
                            <td><input type="text" class="inline-edit" data-field="unit" value="<?=htmlspecialchars($mp['unit'])?>" style="width:100%;padding:.3rem;border:1px solid transparent;border-radius:4px;font-size:.75rem;background:transparent"></td>
                            <td>
                                <input type="text" class="inline-edit" data-field="market_location" value="<?=htmlspecialchars($mp['market_location'] ?? '')?>" style="width:100%;padding:.3rem;border:1px solid transparent;border-radius:4px;font-size:.75rem;background:transparent">
                                <input type="text" class="inline-edit" data-field="county" value="<?=htmlspecialchars($mp['county'] ?? '')?>" placeholder="County" style="width:100%;padding:.2rem .3rem;border:1px solid transparent;border-radius:4px;font-size:.7rem;background:transparent;color:#6B9080">
                            </td>
                            <td><small style="color:var(--tm);font-size:.7rem"><?=date('M j', strtotime($mp['recorded_at'] ?? 'now'))?><br><?=date('g:i A', strtotime($mp['recorded_at'] ?? 'now'))?></small></td>
                            <td>
                                <div style="display:flex;gap:.3rem">
                                    <button type="button" class="btn btn-success btn-sm save-price" data-id="<?=$mp['id']?>" style="padding:4px 8px"><i class="fas fa-save"></i></button>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Remove?')"><input type="hidden" name="action" value="delete_market_price"><input type="hidden" name="price_id" value="<?=$mp['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-danger btn-sm" style="padding:4px 8px"><i class="fas fa-trash"></i></button></form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <script>
    document.querySelectorAll('.inline-edit').forEach(function(input) {
        input.addEventListener('focus', function() { this.style.background = '#FFFDF5'; this.style.border = '1px solid #FFD166'; });
        input.addEventListener('blur', function() { this.style.background = 'transparent'; this.style.border = '1px solid transparent'; });
    });
    document.querySelectorAll('.save-price').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const row = this.closest('tr'); const id = row.dataset.id;
            const data = { action: 'update_market_price', csrf_token: '<?=$csrf_token?>', price_id: id };
            row.querySelectorAll('.inline-edit').forEach(function(input) { data[input.dataset.field] = input.value; });
            this.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; this.disabled = true;
            fetch('', { method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams(data).toString() })
            .then(function() { row.style.background = '#D8F3DC'; setTimeout(function() { row.style.background = ''; }, 1200); });
        });
    });
    </script>
    <?php
}

// ============ RENDER ARTICLES PAGE ============
function renderArticlesPage($csrf_token) {
    global $specialistArticles, $cropGuides;
    ?>
    <div class="page-header"><h2><i class="fas fa-newspaper" style="color:#6A1B9A"></i> Articles & Crop Guides</h2></div>
    <div class="stats-grid stats-grid-sm">
        <div class="stat-card" style="border-left:3px solid #6A1B9A"><div class="stat-number" style="color:#6A1B9A"><?=count($specialistArticles)?></div><div class="stat-label">📚 Articles</div></div>
        <div class="stat-card" style="border-left:3px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?=count($cropGuides)?></div><div class="stat-label">🌱 Guides</div></div>
    </div>
    <div class="card" style="border-left:5px solid #6A1B9A">
        <div class="card-header" style="background:#F3E5F5"><div class="card-title"><i class="fas fa-newspaper"></i> Specialist Articles <span class="badge badge-info"><?=count($specialistArticles)?></span></div></div>
        <div class="card-body">
            <?php if(empty($specialistArticles)): ?><p style="color:var(--tm);text-align:center;padding:1.5rem">No articles.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table"><thead><tr><th>Title</th><th>Author</th><th>Category</th><th>Views</th><th>Actions</th></tr></thead><tbody>
            <?php foreach($specialistArticles as $a): ?>
                <tr><td><strong><?=htmlspecialchars($a['title'])?></strong></td><td><?=htmlspecialchars($a['author_name'])?></td><td><span class="badge badge-info"><?=ucfirst($a['category'] ?? 'General')?></span></td><td><?=number_format((int)($a['views_count'] ?? 0))?></td>
                <td><div class="admin-actions">
                    <button type="button" class="btn btn-primary btn-sm" onclick="previewPdf('get_article.php?type=article&id=<?=(int)$a['id']?>&format=pdf&mode=view', '<?=htmlspecialchars(addslashes($a['title']))?>')"><i class="fas fa-eye"></i></button>
                    <a class="btn btn-success btn-sm" href="get_article.php?type=article&id=<?=(int)$a['id']?>&format=pdf&mode=download"><i class="fas fa-download"></i></a>
                </div></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </div>
    </div>
    <div id="pdfPreviewModal" class="modal"><div class="modal-content" style="max-width:1000px;width:95%;height:90vh;display:flex;flex-direction:column">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:.6rem .8rem;background:#F3E5F5;border-radius:8px;margin-bottom:.6rem">
            <strong id="pdfPreviewTitle" style="font-size:.9rem;color:#6A1B9A"><i class="fas fa-file-pdf"></i> Preview</strong>
            <div style="display:flex;gap:.4rem"><a id="pdfPreviewDownload" class="btn btn-success btn-sm" href="#">Download</a><button type="button" class="btn btn-outline btn-sm" onclick="closePdfPreview()">Close</button></div>
        </div>
        <div style="flex:1;background:#525659;border-radius:8px;overflow:hidden"><iframe id="pdfPreviewFrame" src="" style="width:100%;height:100%;border:none"></iframe></div>
    </div></div>
    <script>
    function previewPdf(viewUrl, title) {
        document.getElementById('pdfPreviewTitle').innerHTML = '<i class="fas fa-file-pdf"></i> ' + title;
        document.getElementById('pdfPreviewDownload').href = viewUrl.replace('mode=view', 'mode=download');
        document.getElementById('pdfPreviewFrame').src = viewUrl;
        document.getElementById('pdfPreviewModal').style.display = 'flex';
    }
    function closePdfPreview() { document.getElementById('pdfPreviewFrame').src = 'about:blank'; document.getElementById('pdfPreviewModal').style.display = 'none'; }
    </script>
    <?php
}

// ============ RENDER DASHBOARD PAGE ============
function renderDashboardPage() {
    global $totalUsers, $totalProducts, $totalOrders, $totalRevenue, $totalEscrow, $totalSettledToBank, $totalPayouts, $pendingPayments, $pendingProducts, $disputes, $auditLogs, $page, $allProducts, $allUsers, $allOrders, $csrf_token, $userId, $topBuyers, $pendingRoleUsers, $pendingRoleCount, $role;

    // Fallback: If $role is still empty for some reason, grab it from the session
    if (empty($role) && isset($_SESSION['user']['role'])) {
        $role = $_SESSION['user']['role'];
    }
    ?>
    <div class="stats-grid">
        <div class="stat-card"><div class="stat-icon">👥</div><div class="stat-number"><?=$totalUsers?></div><div class="stat-label">Total Users</div></div>
        <div class="stat-card"><div class="stat-icon">📦</div><div class="stat-number"><?=$totalProducts?></div><div class="stat-label">Active Products</div></div>
        <div class="stat-card"><div class="stat-icon">🛒</div><div class="stat-number"><?=$totalOrders?></div><div class="stat-label">Total Orders</div></div>
        <div class="stat-card" style="border-left:3px solid #2D6A4F"><div class="stat-icon" style="color:#2D6A4F">💵</div><div class="stat-number" style="color:#2D6A4F">KES <?=number_format($totalRevenue,0)?></div><div class="stat-label">Platform Revenue</div></div>
        <div class="stat-card" style="border-left:3px solid #FFD166"><div class="stat-icon" style="color:#FFD166">🔒</div><div class="stat-number" style="color:#856404">KES <?=number_format($totalEscrow,0)?></div><div class="stat-label">Funds in Escrow</div></div>
    </div>

    <!-- Weekly Top Buyer Shoutout Widget -->
    <?php if(!empty($topBuyers)): ?>
    <div class="card" style="border-left:5px solid #FFB020;background:linear-gradient(135deg,#FFFDF5 0%,#FFF8E1 100%)">
        <div class="card-header" style="background:transparent;border-bottom:1px solid #FFE9A8">
            <div class="card-title"><i class="fas fa-crown" style="color:#FFB020"></i> 🏆 Top Buyers this Week</div>
            <small style="color:#856404;font-size:.72rem">Tap "Send Shoutout" to congratulate a buyer — they will see a special popup on their next login for 24 hours. Amounts are never shown.</small>
        </div>
        <div class="card-body">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:.8rem">
                <?php foreach($topBuyers as $i => $buyer): ?>
                <div style="background:#fff;border:1px solid #FFE9A8;border-radius:12px;padding:.9rem;display:flex;flex-direction:column;gap:.5rem">
                    <div style="display:flex;align-items:center;gap:.6rem">
                        <div style="width:38px;height:38px;border-radius:50%;background:linear-gradient(135deg,#FFD166,#FFB020);display:flex;align-items:center;justify-content:center;font-weight:800;color:#1B4332;font-size:.9rem"><?=($i+1)?></div>
                        <div style="flex:1;min-width:0">
                            <strong style="display:block;font-size:.88rem;color:#1B4332"><?=htmlspecialchars($buyer['name'])?></strong>
                            <small style="color:#6B9080">📍 <?=htmlspecialchars($buyer['location'] ?? 'Kenya')?></small>
                        </div>
                    </div>
                    <div style="display:flex;gap:.5rem;font-size:.72rem;color:#856404">
                        <span style="background:#FFF8E1;padding:.15rem .5rem;border-radius:8px">✅ <?=$buyer['completed_orders']?> completed orders</span>
                    </div>
                    <form method="POST" onsubmit="return confirm('Send a public shoutout congratulating <?=htmlspecialchars(addslashes($buyer['name']))?>?')">
                        <input type="hidden" name="action" value="send_top_buyer_shoutout">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <input type="hidden" name="top_buyer_id" value="<?=$buyer['id']?>">
                        <button type="submit" class="btn btn-warning btn-sm" style="width:100%"><i class="fas fa-bullhorn"></i> Send Shoutout</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if($page === 'products' || $page === 'dashboard'): ?>
    <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-box"></i> All Products <span class="badge badge-info"><?=count($allProducts)?></span></div></div>
        <div class="card-body"><div class="table-responsive"><table class="table"><thead><tr><th>Image</th><th>Product</th><th>Seller</th><th>Price</th><th>Stock</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        <?php foreach($allProducts as $p): $isVerified = $p['is_verified'] ?? 0; $isAvail = $p['is_available'] ?? 1; 
            $imgPath = $p['image_path'] ?? $p['image'] ?? $p['photo'] ?? null;
            $imgUrl = !empty($imgPath) ? $imgPath : null;
        ?>
        <tr>
            <td style="width:56px">
                <?php if($imgUrl): ?>
                    <img src="<?=htmlspecialchars($imgUrl)?>" alt="<?=htmlspecialchars($p['name'])?>" style="width:48px;height:48px;object-fit:cover;border-radius:8px;border:1px solid #E8ECEA;cursor:pointer" onclick="window.open('<?=htmlspecialchars($imgUrl)?>','_blank')">
                <?php else: ?>
                    <div style="width:48px;height:48px;border-radius:8px;background:#F0F4F2;display:flex;align-items:center;justify-content:center;color:#6B9080;font-size:1.1rem"><i class="fas fa-image"></i></div>
                <?php endif; ?>
            </td>
            <td><strong><?=htmlspecialchars($p['name'])?></strong><br><small><?=htmlspecialchars($p['unit'])?></small></td>
            <td><?=htmlspecialchars($p['seller_name'])?></td>
            <td>KES <?=number_format($p['price'],0)?></td>
            <td><span class="badge <?=$p['quantity'] <= 5 ? 'badge-danger' : 'badge-success'?>"><?=$p['quantity']?></span></td>
            <td><span class="badge <?=$isVerified?'badge-verified':'badge-pending'?>"><?=$isVerified?'✅':'⏳'?></span> <span class="badge <?=$isAvail?'badge-success':'badge-danger'?>"><?=$isAvail?'Active':'Hidden'?></span></td>
            <td><div class="admin-actions">
                <?php if(!$isVerified): ?><form method="POST" style="display:inline"><input type="hidden" name="action" value="verify_product"><input type="hidden" name="product_id" value="<?=$p['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-admin-verify btn-sm"><i class="fas fa-check"></i></button></form><?php endif; ?>
                <button class="btn btn-info btn-sm" title="Replace image" onclick="openImageReplaceModal(<?=$p['id']?>,'<?=htmlspecialchars(addslashes($p['name']))?>')"><i class="fas fa-image"></i></button>
                <button class="btn btn-warning btn-sm" onclick="editProduct(<?=$p['id']?>,'<?=htmlspecialchars(addslashes($p['name']))?>',<?=$p['price']?>,<?=$p['quantity']?>,'<?=htmlspecialchars(addslashes($p['unit']))?>','<?=htmlspecialchars(addslashes($p['category']))?>','<?=htmlspecialchars(addslashes($p['description']??''))?>',<?=$p['negotiable']??0?>,<?=$p['min_price'] ?? 'null'?>)"><i class="fas fa-edit"></i></button>
                <form method="POST" style="display:inline"><input type="hidden" name="action" value="admin_toggle_product"><input type="hidden" name="product_id" value="<?=$p['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-sm" style="background:<?=$isAvail?'#6B9080':'#52B788';?>;color:#fff"><?=$isAvail?'🙈':'👁'?></button></form>
                <form method="POST" style="display:inline" onsubmit="return confirm('Delete?')"><input type="hidden" name="action" value="admin_delete_product"><input type="hidden" name="product_id" value="<?=$p['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-danger btn-sm"><i class="fas fa-trash"></i></button></form>
            </div></td>
        </tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php endif; ?>

    <?php if($page === 'users' || $page === 'dashboard'): ?>
    <?php if(!empty($pendingRoleUsers)): ?>
    <div class="card" style="border-left:5px solid #FFD166" id="pending-role">
        <div class="card-header" style="background:#FFF8E1">
            <div class="card-title">
                <i class="fas fa-user-clock" style="color:#FFD166"></i>
                Users Awaiting Role Assignment
                <span class="badge badge-warning" id="pendingRoleCountBadge"><?=$pendingRoleCount?></span>
            </div>
            <small style="color:#856404;font-size:.72rem">Assign each user a role so they can log in.</small>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Phone</th>
                            <th>County</th>
                            <th>Signed up</th>
                            <th>Assign Role</th>
                        </tr>
                    </thead>
                    <tbody id="pendingRoleUsersBody">
                        <?php foreach($pendingRoleUsers as $pu): ?>
                        <tr class="pending-role-item" data-user-id="<?=(int)$pu['id']?>">
                            <td><strong><?=htmlspecialchars($pu['name'])?></strong></td>
                            <td><?=htmlspecialchars($pu['email'])?></td>
                            <td><?=htmlspecialchars($pu['phone'] ?? '—')?></td>
                            <td><?=htmlspecialchars($pu['location'] ?? '—')?></td>
                            <td><small><?=date('M d, Y g:i A', strtotime($pu['created_at']))?></small></td>
                            <td>
                                <form method="POST" style="display:flex;gap:.3rem;align-items:center">
                                    <input type="hidden" name="action" value="change_user_role">
                                    <input type="hidden" name="user_id" value="<?=(int)$pu['id']?>">
                                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                                    <select name="new_role" required style="padding:.3rem .5rem;border:1px solid var(--bc);border-radius:6px;font-size:.75rem;font-family:inherit">
                                        <option value="">— Pick role —</option>
                                        <option value="farmer">🌾 Farmer</option>
                                        <option value="buyer">🛒 Buyer</option>
                                        <option value="driver">🚚 Driver</option>
                                        <option value="specialist">📚 Specialist</option>
                                        <option value="admin">🛡️ Admin</option>
                                    </select>
                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-check"></i> Assign</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-users"></i> All Users <span class="badge badge-info"><?=$totalUsers?></span></div></div>
        <div class="card-body"><div class="table-responsive"><table class="table"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Joined</th><th>Actions</th></tr></thead><tbody>
        <?php foreach($allUsers as $u): $isActive = $u['is_active'] ?? 1; $isCur = ($u['id'] == $userId); ?>
        <tr><td><strong><?=htmlspecialchars($u['name'])?></strong><?php if($isCur): ?><span class="badge" style="background:#2D6A4F;color:#fff;margin-left:4px;font-size:.55rem">You</span><?php endif; ?></td>
        <td><?=htmlspecialchars($u['email'])?></td>
                <td>
            <?php 
            // RULE 1: You cannot modify yourself
            // RULE 2: Nobody can modify a Super Admin (except another Super Admin)
            $canModify = (!$isCur && ($u['role'] !== 'super_admin' || $role === 'super_admin'));
            
            if (!$canModify): ?>
                <?=getRoleBadge($u['role'])?>
                <?php if($u['role'] === 'super_admin'): ?>
                    <i class="fas fa-lock" style="color:#d32f2f;margin-left:5px" title="Super Admin is locked"></i>
                <?php endif; ?>
            <?php else: ?>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="action" value="change_user_role">
                    <input type="hidden" name="user_id" value="<?=$u['id']?>">
                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                    <select name="new_role" class="role-select" onchange="this.form.submit()">
                        <option value="buyer" <?=$u['role']=='buyer'?'selected':''?>>Buyer</option>
                        <option value="farmer" <?=$u['role']=='farmer'?'selected':''?>>Farmer</option>
                        <option value="driver" <?=$u['role']=='driver'?'selected':''?>>Driver</option>
                        <option value="specialist" <?=$u['role']=='specialist'?'selected':''?>>Specialist</option>
                        <option value="admin" <?=$u['role']=='admin'?'selected':''?>>Admin</option>
                        
                        <?php 
/** @var string $role */ 
if ($role === 'super_admin'): ?>
                            <option value="super_admin" <?=$u['role']=='super_admin'?'selected':''?>>Super Admin</option>
                        <?php endif; ?>
                    </select>
                </form>
            <?php endif; ?>
        </td>
        <td><span class="badge <?=$isActive?'badge-success':'badge-danger'?>"><?=$isActive?'Active':'Inactive'?></span></td>
        <td><small><?=date('M d, Y', strtotime($u['created_at']))?></small></td>
                <td>
            <div class="admin-actions">
                <?php 
                // Prevent anyone from locking or deleting a Super Admin
                if ($u['role'] === 'super_admin'): ?>
                    <span class="badge badge-danger" style="font-size:.6rem"><i class="fas fa-lock"></i> Locked</span>
                <?php elseif (!$isCur): ?>
                    <!-- Lock/Unlock Button -->
                    <form method="POST" style="display:inline">
                        <input type="hidden" name="action" value="toggle_user_status">
                        <input type="hidden" name="user_id" value="<?=$u['id']?>">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <button class="btn btn-sm" style="background:<?=$isActive?'#EF476F':'#52B788';?>;color:#fff"><?=$isActive?'🔒':'🔓'?></button>
                    </form>
                    
                    <!-- Delete Button -->
                    <form method="POST" style="display:inline" onsubmit="return confirm('Delete?')">
                        <input type="hidden" name="action" value="delete_user">
                        <input type="hidden" name="user_id" value="<?=$u['id']?>">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <button class="btn btn-danger btn-sm"><i class="fas fa-trash"></i></button>
                    </form>

                    <?php if (isset($role) && ($role === 'super_admin' || $role === 'county_admin')): ?>
                        <button class="btn btn-info btn-sm" onclick="changeUserCounty(<?=$u['id']?>, '<?=htmlspecialchars($u['county'] ?? '')?>', '<?=htmlspecialchars($u['name'])?>')" title="Move User">
                          <i class="fas fa-map-marker-alt"></i>
                        </button>
                    <?php endif; ?>

                    <!-- NEW: Escalation Button for non-super-admins -->
                    <?php if ($role !== 'super_admin'): ?>
                         <div style="display:flex;flex-direction:column;gap:2px;margin-top:4px;">
                            <button type="button" class="btn btn-warning btn-sm" style="font-size:0.6rem;padding:2px 4px;" onclick="requestSuperAdminAction(<?=$u['id']?>, '<?=htmlspecialchars(addslashes($u['name']))?>', 'data_export')"><i class="fas fa-file-export"></i> Data Export</button>
                            <button type="button" class="btn btn-danger btn-sm" style="font-size:0.6rem;padding:2px 4px;" onclick="requestSuperAdminAction(<?=$u['id']?>, '<?=htmlspecialchars(addslashes($u['name']))?>', 'account_deletion')"><i class="fas fa-user-times"></i> Deletion</button>
                            <button type="button" class="btn btn-info btn-sm" style="font-size:0.6rem;padding:2px 4px;" onclick="requestSuperAdminAction(<?=$u['id']?>, '<?=htmlspecialchars(addslashes($u['name']))?>', 'kyc_approval')"><i class="fas fa-id-card"></i> KYC Approval</button>
                         </div>
                    <?php endif; ?>

                <?php else: ?>
                    <span style="font-size:.6rem;color:#6B9080">Cannot modify</span>
                <?php endif; ?>
            </div>
        </td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php endif; ?>

    <?php if($page === 'orders' || $page === 'dashboard'): ?>
    <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-shopping-cart"></i> Recent Orders <span class="badge badge-info"><?=count($allOrders)?></span></div></div>
        <div class="card-body"><div class="table-responsive"><table class="table"><thead><tr><th>Order</th><th>Buyer</th><th>Product</th><th>Total</th><th>Service Fee</th><th>Status</th><th>Date</th><th>Actions</th></tr></thead><tbody>
        <?php foreach($allOrders as $o): ?>
        <tr>
            <!-- 1. Order ID -->
            <td><?=htmlspecialchars($o['order_id'])?></td>
            
            <!-- 2. Buyer Name (Fallback to ID if name is missing) -->
            <td><?=htmlspecialchars($o['buyer_name'] ?? $o['buyer_id'])?></td>
            
            <!-- 3. Product -->
            <td><?=htmlspecialchars($o['product_name'])?></td>
            
            <!-- 4. Total -->
            <td>KES <?=number_format($o['total_amount'],0)?></td>
            
            <!-- 5. Service Fee -->
            <td>KES <?=number_format($o['service_fee'] ?? 0,0)?></td>
            
            <!-- 6. Status -->
            <td>
                <span class="badge badge-<?=getStatusClass($o['status'])?>"><?=getStatusLabel($o['status'])?></span>
            </td>
            
            <!-- 7. Date -->
            <td><?=date('M d, Y', strtotime($o['ordered_at']))?></td>
            
            <!-- 8. Actions -->
            <td style="min-width: 200px;">
                <?php if ($o['status'] === 'refund_requested'): ?>
                    <!-- REFUND UI -->
                    <div style="background: #FEF2F2; border: 1px solid #F87171; padding: 10px; border-radius: 8px; text-align: left;">
                        <strong style="color: #991B1B; font-size: 0.85rem;">⚠️ Refund Requested</strong>
                        <p style="font-size: 0.8rem; margin: 5px 0; color: #7F1D1D;">
                            Reason: <?=htmlspecialchars($o['dispute_reason'] ?? 'No reason provided')?>
                        </p>
                        
                        <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                            <form method="POST" style="display:inline; flex: 1;">
                                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                                <input type="hidden" name="action" value="resolve_dispute">
                                <input type="hidden" name="order_id" value="<?=$o['id']?>">
                                <input type="hidden" name="resolution" value="refund">
                                <button type="submit" class="btn btn-danger btn-sm" style="width: 100%;" onclick="return confirm('Are you sure you want to REFUND the buyer? This will restore stock and cancel the driver.')">↩️ Approve Refund</button>
                            </form>

                            <form method="POST" style="display:inline; flex: 1;">
                                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                                <input type="hidden" name="action" value="resolve_dispute">
                                <input type="hidden" name="order_id" value="<?=$o['id']?>">
                                <input type="hidden" name="resolution" value="release">
                                <button type="submit" class="btn btn-success btn-sm" style="width: 100%;" onclick="return confirm('Reject the refund and release funds to the seller?')">💰 Release Funds</button>
                            </form>
                        </div>
                    </div>
                <?php else: ?>
                    <!-- NORMAL ACTIONS (If not a dispute) -->
                    <?php if($o['status'] === 'pending_payment'): ?>
                        <form method="POST" style="display:inline;"><input type="hidden" name="action" value="verify_payment"><input type="hidden" name="order_id" value="<?=$o['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button type="submit" class="btn btn-primary btn-sm">✅ Verify</button></form>
                        <form method="POST" style="display:inline;"><input type="hidden" name="action" value="reject_payment"><input type="hidden" name="order_id" value="<?=$o['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button type="submit" class="btn btn-danger btn-sm">❌ Reject</button></form>
                    <?php else: ?>
                        <button type="button" class="btn btn-outline btn-sm" onclick="viewOrderDetails(<?=(int)$o['id']?>)">View</button>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php endif; ?>

    <?php if($page === 'pending' || $page === 'dashboard'): ?>
    <?php if(!empty($pendingPayments)): ?>
    <div class="card" style="border-left:4px solid #FFD166"><div class="card-header" style="background:#FFF8E1"><div class="card-title"><i class="fas fa-clock" style="color:#FFD166"></i> Pending Payments <span class="badge badge-warning" id="pendingPaymentsCount"><?=count($pendingPayments)?></span></div></div>
        <div class="card-body"><div class="table-responsive"><table class="table"><thead><tr><th>Order</th><th>Buyer</th><th>Product</th><th>Amount</th><th>Actions</th></tr></thead><tbody id="pendingPaymentsBody">
        <?php foreach($pendingPayments as $p): ?>
        <tr class="pending-payment-item" data-order-id="<?=$p['id']?>"><td><strong><?=htmlspecialchars($p['order_id'])?></strong></td><td><?=htmlspecialchars($p['buyer_name'])?></td><td><?=htmlspecialchars($p['product_name'])?></td><td>KES <?=number_format($p['total_amount'],0)?></td>
        <td><div class="admin-actions">
            <form method="POST" style="display:inline"><input type="hidden" name="action" value="verify_payment"><input type="hidden" name="order_id" value="<?=$p['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-admin-verify btn-sm"><i class="fas fa-check"></i></button></form>
            <button class="btn btn-admin-reject btn-sm" onclick="showRejectPaymentModal(<?=$p['id']?>,'<?=htmlspecialchars($p['order_id'])?>')"><i class="fas fa-times"></i></button>
        </div></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php endif; ?>
    <?php if(!empty($pendingProducts)): ?>
    <div class="card" style="border-left:4px solid #9C27B0"><div class="card-header" style="background:#F3E5F5"><div class="card-title"><i class="fas fa-clock" style="color:#9C27B0"></i> Pending Products <span class="badge badge-warning" id="pendingProductsCount"><?=count($pendingProducts)?></span></div></div>
        <div class="card-body"><div class="table-responsive"><table class="table"><thead><tr><th>Product</th><th>Seller</th><th>Price</th><th>Actions</th></tr></thead><tbody id="pendingProductsBody">
        <?php foreach($pendingProducts as $p): ?>
        <tr class="pending-product-item" data-product-id="<?=$p['id']?>"><td><strong><?=htmlspecialchars($p['name'])?></strong></td><td><?=htmlspecialchars($p['seller_name'])?></td><td>KES <?=number_format($p['price'],0)?></td>
        <td><div class="admin-actions">
            <form method="POST" style="display:inline"><input type="hidden" name="action" value="verify_product"><input type="hidden" name="product_id" value="<?=$p['id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-admin-verify btn-sm"><i class="fas fa-check"></i></button></form>
            <button class="btn btn-admin-reject btn-sm" onclick="showRejectProductModal(<?=$p['id']?>,'<?=htmlspecialchars(addslashes($p['name']))?>')"><i class="fas fa-times"></i></button>
        </div></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if($page === 'disputes' || $page === 'dashboard'): ?>
    <?php if(!empty($disputes)): ?>
    <div class="card" style="border-left:4px solid #EF5350"><div class="card-header" style="background:#FFEBEE"><div class="card-title"><i class="fas fa-gavel" style="color:#EF5350"></i> Disputes <span class="badge badge-danger" id="disputesCount"><?=count($disputes)?></span></div></div>
        <div class="card-body"><div class="table-responsive"><table class="table"><thead><tr><th>Order</th><th>Buyer</th><th>Product</th><th>Amount</th><th>Reason</th><th>Actions</th></tr></thead><tbody id="disputesBody">
        <?php foreach($disputes as $d): ?>
        <tr class="dispute-item" data-order-id="<?=$d['id']?>"><td><strong><?=htmlspecialchars($d['order_id'])?></strong></td><td><?=htmlspecialchars($d['buyer_name'])?></td><td><?=htmlspecialchars($d['product_name'])?></td><td>KES <?=number_format($d['total_amount'],0)?></td>
        <td><small style="color:#d32f2f"><?=htmlspecialchars(substr($d['dispute_reason'] ?? 'No reason', 0, 40))?>...</small></td>
        <td><div class="admin-actions">
            <button class="btn btn-info btn-sm" onclick="viewDisputeDetails('<?=$d['id']?>','<?=htmlspecialchars(addslashes($d['dispute_reason'] ?? 'No reason'))?>','<?=$d['order_id']?>')"><i class="fas fa-eye"></i></button>
            <form method="POST" style="display:inline" onsubmit="return confirm('Refund?')"><input type="hidden" name="action" value="resolve_dispute"><input type="hidden" name="order_id" value="<?=$d['id']?>"><input type="hidden" name="resolution" value="refund"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-warning btn-sm"><i class="fas fa-undo"></i> Refund</button></form>
            <form method="POST" style="display:inline" onsubmit="return confirm('Release?')"><input type="hidden" name="action" value="resolve_dispute"><input type="hidden" name="order_id" value="<?=$d['id']?>"><input type="hidden" name="resolution" value="release"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-success btn-sm"><i class="fas fa-check"></i> Release</button></form>
        </div></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php else: ?>
    <div class="card" style="border-left:4px solid #4CAF50"><div class="card-header" style="background:#E8F5E9"><div class="card-title"><i class="fas fa-check-circle" style="color:#4CAF50"></i> No Disputes</div></div><div class="card-body"><p style="text-align:center;color:#6B9080;padding:1rem">✅ No disputes.</p></div></div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if($page === 'audit' || $page === 'dashboard'): ?>
    <div class="card"><div class="card-header"><div class="card-title"><i class="fas fa-history"></i> Audit Log <span class="badge badge-info"><?=count($auditLogs)?></span></div></div>
        <div class="card-body">
            <?php if(empty($auditLogs)): ?>
                <p style="text-align:center;color:var(--tm);padding:1.5rem">No audit entries recorded yet.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table"><thead><tr><th>Time</th><th>User</th><th>Action</th><th>Details</th></tr></thead><tbody>
            <?php foreach($auditLogs as $log): ?>
            <tr><td><small><?=date('M d, H:i:s', strtotime($log['created_at']))?></small></td><td><?=htmlspecialchars($log['user_name'] ?? 'System')?></td><td><span class="badge badge-info"><?=htmlspecialchars(str_replace('_', ' ', $log['action']))?></span></td><td><small><?=htmlspecialchars(substr($log['details'] ?? '', 0, 80))?></small></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Order Detail Modal -->
    <div id="orderDetailModal" class="modal">
        <div class="modal-content" style="max-width:700px">
            <button class="modal-close" onclick="document.getElementById('orderDetailModal').style.display='none'">✕</button>
            <h3><i class="fas fa-file-invoice" style="color:#2D6A4F"></i> Order Details</h3>
            <div id="orderDetailBody" style="margin-top:1rem"></div>
        </div>
    </div>

    <!-- Image Replace Modal -->
    <div id="imageReplaceModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="document.getElementById('imageReplaceModal').style.display='none'">✕</button>
            <h3><i class="fas fa-image" style="color:#0B8457"></i> Replace Product Image</h3>
            <p style="font-size:.85rem;color:var(--tm);margin:.5rem 0">Uploading a new image will overwrite the current one. Original is backed up automatically.</p>
            <p style="font-size:.82rem"><strong>Product:</strong> <span id="replaceImageProductName"></span></p>
            <form method="POST" action="admin_upload_product_image.php" enctype="multipart/form-data">
                <input type="hidden" name="product_id" id="replaceImageProductId">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <div class="form-group">
                    <label>New Image (JPG / PNG / WebP · max 5MB)</label>
                    <input type="file" name="product_image" accept="image/jpeg,image/png,image/webp" required>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%"><i class="fas fa-upload"></i> Upload Image</button>
            </form>
        </div>
    </div>

    <script>
    function openImageReplaceModal(productId, productName) {
        document.getElementById('replaceImageProductId').value = productId;
        document.getElementById('replaceImageProductName').textContent = productName;
        document.getElementById('imageReplaceModal').style.display = 'flex';
    }
    function viewOrderDetails(orderId) {
        const modal = document.getElementById('orderDetailModal');
        const body = document.getElementById('orderDetailBody');
        body.innerHTML = '<div style="text-align:center;padding:2rem"><i class="fas fa-spinner fa-spin"></i></div>';
        modal.style.display = 'flex';
        fetch('get_order_detail.php?id=' + orderId)
            .then(r => r.json())
            .then(d => {
                if (d.error) { body.innerHTML = '<p style="color:#EF476F">' + d.error + '</p>'; return; }
                const timelineHtml = Array.isArray(d.timeline) && d.timeline.length
                    ? d.timeline.map(t => {
                        const date = escapeHtml(t.date || '');
                        const event = escapeHtml(t.event || '');
                        return '<div style="display:flex;gap:.5rem"><span style="color:#6B9080;min-width:130px">' + date + '</span><span>' + event + '</span></div>';
                    }).join('')
                    : '<p style="color:#6B9080">No timeline available.</p>';

                body.innerHTML = `
                    <div style="background:#F8FAF9;padding:1rem;border-radius:10px;margin-bottom:1rem">
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem;font-size:.85rem">
                            <div><strong>Order ID:</strong> ${escapeHtml(d.order_id)}</div>
                            <div><strong>Status:</strong> <span class="badge badge-${getStatusClass(d.status)}">${getStatusLabel(d.status)}</span></div>
                            <div><strong>Buyer:</strong> ${escapeHtml(d.buyer_name)}</div>
                            <div><strong>Seller:</strong> ${escapeHtml(d.seller_name || '—')}</div>
                            <div><strong>Product:</strong> ${escapeHtml(d.product_name)}</div>
                            <div><strong>Quantity:</strong> ${d.quantity} ${d.unit || ''}</div>
                            <div><strong>Subtotal:</strong> KES ${Number(d.subtotal).toLocaleString()}</div>
                            <div><strong>Service Fee:</strong> KES ${Number(d.service_fee || 0).toLocaleString()}</div>
                            <div><strong>Total Paid:</strong> KES ${Number(d.total_amount).toLocaleString()}</div>
                            <div><strong>Ordered:</strong> ${formatDate(d.ordered_at)}</div>
                        </div>
                    </div>
                    <h4 style="font-size:.9rem;margin-bottom:.5rem">Timeline</h4>
                    <div style="font-size:.85rem;line-height:1.8">
                        ${timelineHtml}
                    </div>
                `;
            })
            .catch(() => { body.innerHTML = '<p style="color:#EF476F">Failed to load order details.</p>'; });
    }
    </script>
    <?php
}

// ============ RENDER IDENTITY CHANGES PAGE ============
function renderIdentityChangesPage($csrf_token) {
    $pending = getIdentityChangeRequests('pending');
    $approved = getIdentityChangeRequests('approved');
    $rejected = getIdentityChangeRequests('rejected');
    ?>
    <div class="page-header"><h2><i class="fas fa-user-shield" style="color:#FFD166"></i> Identity Change Requests</h2></div>
    <div class="stats-grid">
        <div class="stat-card" style="border-left:4px solid #FFD166"><div class="stat-number" style="color:#856404"><?=count($pending)?></div><div class="stat-label">⏳ Pending</div></div>
        <div class="stat-card" style="border-left:4px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?=count($approved)?></div><div class="stat-label">✅ Approved</div></div>
        <div class="stat-card" style="border-left:4px solid #EF476F"><div class="stat-number" style="color:#A4161A"><?=count($rejected)?></div><div class="stat-label">❌ Rejected</div></div>
    </div>
    <div class="card" style="border-left:5px solid #FFD166">
        <div class="card-header" style="background:#FFF8E1"><div class="card-title"><i class="fas fa-clock" style="color:#FFD166"></i> Pending <span class="badge badge-warning"><?=count($pending)?></span></div></div>
        <div class="card-body">
            <?php if(empty($pending)): ?>
                <div style="text-align:center;padding:2.5rem;color:var(--tm)"><i class="fas fa-check-circle" style="font-size:2.5rem;color:#52B788;opacity:.5"></i><p style="font-weight:600;margin-top:.5rem">No pending requests</p></div>
            <?php else: foreach($pending as $r): 
                $docExt = !empty($r['document_path']) ? strtolower(pathinfo($r['document_path'], PATHINFO_EXTENSION)) : '';
                $isImage = in_array($docExt, ['jpg','jpeg','png','webp'], true);
                $hasDoc = !empty($r['document_path']);
                $docViewUrl = 'get_document.php?request_id=' . urlencode($r['request_id']) . '&mode=view';
                $docDownloadUrl = 'get_document.php?request_id=' . urlencode($r['request_id']) . '&mode=download';
            ?>
            <div style="border:1.5px solid #FFD166;border-radius:12px;padding:1rem;margin-bottom:1rem;background:#FFFDF5">
                <div style="font-weight:700;margin-bottom:.5rem"><?=htmlspecialchars($r['current_name'])?> <span class="badge badge-info"><?=ucfirst($r['user_role'])?></span></div>
                <div style="display:grid;grid-template-columns:1fr auto 1fr;gap:.6rem;align-items:center;font-size:.85rem;margin-bottom:.6rem">
                    <div style="background:#FFD6D6;padding:.5rem .7rem;border-radius:8px"><div style="font-size:.65rem;color:#660708;font-weight:600">Current</div><div style="font-weight:600;color:#660708"><?=htmlspecialchars($r['old_value'])?></div></div>
                    <i class="fas fa-arrow-right"></i>
                    <div style="background:#D8F3DC;padding:.5rem .7rem;border-radius:8px"><div style="font-size:.65rem;color:#1B4332;font-weight:600">Requested</div><div style="font-weight:600;color:#1B4332"><?=htmlspecialchars($r['new_value'])?></div></div>
                </div>
                <div style="background:#E3F2FD;padding:.5rem;border-radius:8px;font-size:.82rem;margin-bottom:.6rem"><strong>Reason:</strong> <?=htmlspecialchars($r['reason'])?></div>
                <?php if($hasDoc): ?>
                    <div style="background:#F3E5F5;padding:.7rem;border-radius:10px;margin-bottom:.6rem">
                        <?php if($isImage): ?><img src="<?=$docViewUrl?>" style="max-width:100%;max-height:200px;border-radius:6px;cursor:pointer" onclick="window.open('<?=$docViewUrl?>','_blank')">
                        <?php else: ?><a href="<?=$docDownloadUrl?>" class="btn btn-success btn-sm"><i class="fas fa-download"></i> Download PDF</a><?php endif; ?>
                    </div>
                <?php endif; ?>
                <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                    <button class="btn btn-success btn-sm" onclick="showIdentityReviewModal('<?=htmlspecialchars($r['request_id'], ENT_QUOTES)?>','approve')">Approve</button>
                    <button class="btn btn-danger btn-sm" onclick="showIdentityReviewModal('<?=htmlspecialchars($r['request_id'], ENT_QUOTES)?>','reject')">Reject</button>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
    <div id="identityReviewModal" class="modal"><div class="modal-content">
        <button class="modal-close" onclick="document.getElementById('identityReviewModal').style.display='none'">✕</button>
        <h3 id="reviewModalTitle"><i class="fas fa-user-shield"></i> Review</h3>
        <div id="reviewDecisionBadge" style="margin:.8rem 0;padding:.6rem .9rem;border-radius:8px;font-weight:600;font-size:.85rem"></div>
        <form method="POST">
            <input type="hidden" name="action" value="process_identity_change"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
            <input type="hidden" name="request_id" id="reviewRequestId"><input type="hidden" name="decision" id="reviewDecision">
            <div class="form-group"><label id="reviewNotesLabel">Admin Notes</label><textarea name="admin_notes" id="reviewAdminNotes" rows="4"></textarea></div>
            <div style="display:flex;gap:.5rem"><button type="submit" class="btn" id="reviewSubmitBtn" style="flex:1"></button><button type="button" class="btn btn-outline" onclick="document.getElementById('identityReviewModal').style.display='none'">Cancel</button></div>
        </form>
    </div></div>
    <script>
    function showIdentityReviewModal(requestId, decision) {
        document.getElementById('reviewRequestId').value = requestId;
        document.getElementById('reviewDecision').value = decision;
        const badge = document.getElementById('reviewDecisionBadge');
        const btn = document.getElementById('reviewSubmitBtn');
        if (decision === 'approve') {
            badge.style.background = '#D8F3DC'; badge.style.color = '#1B4332';
            badge.innerHTML = '✅ Approving will update the user immediately.';
            btn.className = 'btn btn-success'; btn.innerHTML = '<i class="fas fa-check"></i> Approve';
        } else {
            badge.style.background = '#FFD6D6'; badge.style.color = '#660708';
            badge.innerHTML = '❌ User will see your reason.';
            btn.className = 'btn btn-danger'; btn.innerHTML = '<i class="fas fa-times"></i> Reject';
        }
        document.getElementById('reviewAdminNotes').value = '';
        document.getElementById('identityReviewModal').style.display = 'flex';
    }
    </script>
    <?php
}

// ============ RENDER DRIVERS PAGE ============
function renderDriversPage(string $csrf_token) {
    global $driverUsers;
    $registered = array_filter($driverUsers, function($d) { return !empty($d['driver_id']); });
    $notRegistered = array_filter($driverUsers, function($d) { return empty($d['driver_id']); });
    ?>
    <div class="page-header">
        <h2><i class="fas fa-truck" style="color:#2D6A4F"></i> Drivers & Vehicles</h2>
        <p style="color:var(--tm);font-size:.85rem">Register vehicles for driver accounts and set their pricing.</p>
    </div>
    <div class="stats-grid">
        <div class="stat-card" style="border-left:4px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?=count($driverUsers)?></div><div class="stat-label">Total Drivers</div></div>
        <div class="stat-card" style="border-left:4px solid #52B788"><div class="stat-number" style="color:#52B788"><?=count($registered)?></div><div class="stat-label">With Vehicles</div></div>
        <div class="stat-card" style="border-left:4px solid #FFD166"><div class="stat-number" style="color:#856404"><?=count($notRegistered)?></div><div class="stat-label">Awaiting Vehicle</div></div>
        <div class="stat-card" style="border-left:4px solid #52B788"><div class="stat-number" style="color:#2D6A4F"><?php $a=0; foreach($registered as $d) if(!empty($d['is_available'])) $a++; echo $a;?></div><div class="stat-label">Available</div></div>
    </div>
    <div class="card" style="border-left:5px solid #2D6A4F">
        <div class="card-header" style="background:#F0F7F4"><div class="card-title"><i class="fas fa-truck" style="color:#2D6A4F"></i> Register / Update Vehicle</div></div>
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="register_driver_vehicle">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem">
                    <div class="form-group"><label>Driver Account *</label>
                        <select name="driver_user_id" required>
                            <option value="">— Select a driver user —</option>
                            <?php foreach($driverUsers as $du): ?>
                                <option value="<?=$du['user_id']?>"><?=htmlspecialchars($du['name'])?> (<?=htmlspecialchars($du['phone'] ?? 'no phone')?>)<?=$du['vehicle_plate'] ? ' — Current: ' . htmlspecialchars($du['vehicle_plate']) : ' — NEW'?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label>Vehicle Number Plate *</label><input type="text" name="vehicle_plate" required placeholder="e.g. KDA 123X" style="text-transform:uppercase"></div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:.8rem">
                    <div class="form-group"><label>Vehicle Type *</label>
                        <select name="vehicle_type" required>
                            <option value="motorcycle">🏍️ Motorcycle</option><option value="bicycle">🚲 Bicycle</option><option value="pickup">🛻 Pickup</option><option value="van">🚐 Van</option><option value="truck">🚚 Truck</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Make</label><input type="text" name="vehicle_make" placeholder="Nissan"></div>
                    <div class="form-group"><label>Model</label><input type="text" name="vehicle_model" placeholder="Navara"></div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:.8rem">
                    <div class="form-group"><label>Fuel Rate per KM (KES) *</label><input type="number" name="fuel_rate_per_km" step="0.01" value="25.00" required></div>
                    <div class="form-group"><label>Base Fee (KES) *</label><input type="number" name="base_fee" step="0.01" value="50.00" required></div>
                    <div class="form-group"><label>Capacity (kg)</label><input type="number" name="vehicle_capacity_kg" step="0.01" value="50.00"></div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem">
                    <div class="form-group"><label>License Number</label><input type="text" name="license_number"></div>
                    <div class="form-group"><label>Commission Rate (%)</label><input type="number" name="commission_rate" step="0.01" value="12.00"></div>
                </div>
                <div class="form-group"><label style="display:flex;align-items:center;gap:.5rem;cursor:pointer"><input type="checkbox" name="is_available" value="1" checked> Mark driver as available</label></div>
                <button class="btn btn-primary"><i class="fas fa-save"></i> Save Vehicle & Driver</button>
            </form>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><div class="card-title"><i class="fas fa-users"></i> Registered Drivers & Vehicles <span class="badge badge-info"><?=count($driverUsers)?></span></div></div>
        <div class="card-body">
            <?php if(empty($driverUsers)): ?><p style="text-align:center;padding:1.5rem;color:var(--tm)">No driver accounts yet. Change a user's role to 'driver' first.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table"><thead><tr><th>Driver</th><th>Vehicle</th><th>Plate</th><th>Pricing</th><th>Status</th><th>Stats</th><th>Actions</th></tr></thead><tbody>
            <?php foreach($driverUsers as $du): ?>
                <tr>
                    <td><strong><?=htmlspecialchars($du['name'])?></strong><br><small><?=htmlspecialchars($du['phone'] ?? '—')?></small></td>
                    <td><?php if($du['vehicle_type']): ?><?=ucfirst($du['vehicle_type'])?><?php else: ?><span class="badge badge-warning">No vehicle</span><?php endif; ?></td>
                    <td><?php if($du['vehicle_plate']): ?><code style="background:#F0F4F2;padding:.2rem .6rem;border-radius:6px"><?=htmlspecialchars($du['vehicle_plate'])?></code><?php else: ?>—<?php endif; ?></td>
                    <td><?php if($du['driver_id']): ?>KES <?=number_format((float)$du['base_fee'],0)?> + KES <?=number_format((float)$du['fuel_rate_per_km'],2)?>/km<?php else: ?>—<?php endif; ?></td>
                    <td><?php if($du['driver_id']): ?><span class="badge <?=$du['is_available']?'badge-success':'badge-danger'?>"><?=$du['is_available'] ? '🟢 Available' : '⚪ Offline'?></span><?php else: ?><span class="badge badge-warning">Not registered</span><?php endif; ?></td>
                    <td><?php if($du['driver_id']): ?><small><?=$du['total_deliveries']?> runs · <?=number_format((float)$du['total_distance_km'],1)?> km</small><?php else: ?>—<?php endif; ?></td>
                    <td>
                        <?php if($du['driver_id']): ?>
                            <div class="admin-actions">
                                <form method="POST" style="display:inline"><input type="hidden" name="action" value="toggle_driver_availability_admin"><input type="hidden" name="driver_id" value="<?=$du['driver_id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-sm" style="background:<?=$du['is_available']?'#6B9080':'#52B788'?>;color:#fff"><?=$du['is_available']?'Offline':'Online'?></button></form>
                                <button class="btn btn-warning btn-sm" onclick="editDriverPricing(<?=$du['driver_id']?>,'<?=htmlspecialchars(addslashes($du['name']))?>',<?=(float)$du['base_fee']?>,<?=(float)$du['fuel_rate_per_km']?>)">💰</button>
                                <?php if($GLOBALS['role'] === 'super_admin'): ?>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Remove?')"><input type="hidden" name="action" value="remove_driver"><input type="hidden" name="driver_id" value="<?=$du['driver_id']?>"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-danger btn-sm"><i class="fas fa-trash"></i></button></form>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <button class="btn btn-primary btn-sm" onclick="document.querySelector('select[name=driver_user_id]').value='<?=$du['user_id']?>'; document.querySelector('select[name=driver_user_id]').scrollIntoView({behavior:'smooth'});">+ Register</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </div>
    </div>
    <div id="driverPricingModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="document.getElementById('driverPricingModal').style.display='none'">✕</button>
            <h3><i class="fas fa-wallet" style="color:#FFD166"></i> Update Pricing</h3>
            <p style="font-size:.8rem;color:var(--tm);margin:.5rem 0">Driver: <strong id="pricingDriverName"></strong></p>
            <form method="POST">
                <input type="hidden" name="action" value="update_driver_pricing">
                <input type="hidden" name="driver_id" id="pricingDriverId">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <div class="form-group"><label>Base Fee (KES)</label><input type="number" name="base_fee" id="pricingBaseFee" step="0.01" required></div>
                <div class="form-group"><label>Fuel Rate per KM (KES)</label><input type="number" name="fuel_rate_per_km" id="pricingFuelRate" step="0.01" required></div>
                <button class="btn btn-primary" style="width:100%">Update</button>
            </form>
        </div>
    </div>
    <script>
    function editDriverPricing(id, name, baseFee, fuelRate) {
        document.getElementById('pricingDriverId').value = id;
        document.getElementById('pricingDriverName').textContent = name;
        document.getElementById('pricingBaseFee').value = baseFee;
        document.getElementById('pricingFuelRate').value = fuelRate;
        document.getElementById('driverPricingModal').style.display = 'flex';
    }
    </script>
    <?php
}

// ============ RENDER DELIVERIES PAGE ============
function renderDeliveriesPage(string $csrf_token) {
    global $activeAssignments, $ordersAwaitingDriver, $driverChats, $allRoutes, $driverUsers, $cancelRequests;
    ?>
    <div class="page-header">
        <h2><i class="fas fa-route" style="color:#0077B6"></i> Deliveries</h2>
        <p style="color:var(--tm);font-size:.85rem">Assign drivers, monitor active deliveries, approve cancellation requests, chat with drivers.</p>
    </div>
    <div class="stats-grid">
        <div class="stat-card" style="border-left:4px solid #FFD166"><div class="stat-number" style="color:#856404"><?=count($ordersAwaitingDriver)?></div><div class="stat-label">⏳ Awaiting Driver</div></div>
        <div class="stat-card" style="border-left:4px solid #0077B6"><div class="stat-number" style="color:#0077B6"><?=count($activeAssignments)?></div><div class="stat-label">🚚 Active</div></div>
        <div class="stat-card" style="border-left:4px solid #E5484D"><div class="stat-number" style="color:#E5484D"><?=count($cancelRequests)?></div><div class="stat-label">⚠️ Cancel Requests</div></div>
        <div class="stat-card" style="border-left:4px solid #6A1B9A"><div class="stat-number" style="color:#6A1B9A"><?=count($driverChats)?></div><div class="stat-label">💬 Chats</div></div>
        <div class="stat-card" style="border-left:4px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?php $a=0; foreach($driverUsers as $d) if(!empty($d['driver_id']) && !empty($d['is_available'])) $a++; echo $a;?></div><div class="stat-label">🟢 Available</div></div>
    </div>

    <?php if(!empty($cancelRequests)): ?>
    <div class="card" style="border-left:5px solid #E5484D" id="cancelRequestsCard">
        <div class="card-header" style="background:#FFEAEA">
            <div class="card-title"><i class="fas fa-exclamation-triangle" style="color:#E5484D"></i> Driver Cancellation Requests <span class="badge badge-danger" id="cancelRequestsCount"><?=count($cancelRequests)?></span></div>
        </div>
        <div class="card-body" id="cancelRequestsBody">
            <?php foreach($cancelRequests as $cr): ?>
            <div style="padding:1rem;background:#FFF5F5;border-radius:12px;margin-bottom:.8rem;border:1px solid #FFD6D6" data-assignment-id="<?=$cr['id']?>">
                <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:1rem">
                    <div style="flex:1;min-width:280px">
                        <strong style="font-size:.95rem">Order #<?=htmlspecialchars($cr['order_num'])?> — <?=htmlspecialchars($cr['product_name'])?></strong>
                        <p style="font-size:.78rem;color:var(--tm);margin-top:.3rem;line-height:1.6">
                            <i class="fas fa-user"></i> Driver: <strong><?=htmlspecialchars($cr['driver_name'])?></strong>
                            <?php if(!empty($cr['driver_phone'])): ?> · <?=htmlspecialchars($cr['driver_phone'])?><?php endif; ?><br>
                            <i class="fas fa-truck"></i> Vehicle: <?=ucfirst($cr['vehicle_type'] ?? '—')?> <?php if(!empty($cr['vehicle_plate'])): ?> · <code style="font-size:.7rem"><?=htmlspecialchars($cr['vehicle_plate'])?></code><?php endif; ?><br>
                            <i class="fas fa-clock"></i> Requested: <?=date('M d, Y g:i A', strtotime($cr['cancel_requested_at'] ?? $cr['assigned_at']))?>
                        </p>
                        <?php if(!empty($cr['cancel_reason'])): ?>
                            <div style="background:#FFF8E1;padding:.6rem .9rem;border-radius:8px;margin-top:.5rem;border-left:3px solid #FFB020;font-size:.82rem">
                                <strong style="color:#856404">Driver's reason:</strong><br>
                                <?=nl2br(htmlspecialchars($cr['cancel_reason']))?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex;flex-direction:column;gap:.5rem;min-width:220px">
                        <button class="btn btn-danger" onclick="showReviewCancelModal(<?=$cr['id']?>, 'approve', '<?=htmlspecialchars(addslashes($cr['order_num']))?>', '<?=htmlspecialchars(addslashes($cr['driver_name']))?>')"><i class="fas fa-check"></i> Approve Cancel</button>
                        <button class="btn btn-outline" style="border-color:#2D6A4F;color:#2D6A4F" onclick="showReviewCancelModal(<?=$cr['id']?>, 'reject', '<?=htmlspecialchars(addslashes($cr['order_num']))?>', '<?=htmlspecialchars(addslashes($cr['driver_name']))?>')"><i class="fas fa-times"></i> Reject Request</button>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if(!empty($ordersAwaitingDriver)): ?>
    <div class="card" style="border-left:5px solid #FFD166">
        <div class="card-header" style="background:#FFF8E1"><div class="card-title"><i class="fas fa-hourglass-half" style="color:#FFD166"></i> Orders Awaiting Driver (<?=count($ordersAwaitingDriver)?>)</div></div>
        <div class="card-body">
            <?php foreach($ordersAwaitingDriver as $o): ?>
                <div style="padding:1rem;background:#FFFDF5;border-radius:12px;margin-bottom:.8rem;border:1px solid #FFE9A8">
                    <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:1rem">
                        <div style="flex:1;min-width:280px">
                            <strong style="font-size:.95rem">#<?=htmlspecialchars($o['order_id'])?> — <?=htmlspecialchars($o['product_name'])?></strong>
                            <p style="font-size:.78rem;color:var(--tm);margin-top:.3rem;line-height:1.6"><i class="fas fa-user"></i> Buyer: <?=htmlspecialchars($o['buyer_name_full'] ?? $o['buyer_name'])?><br><i class="fas fa-store"></i> Seller: <?=htmlspecialchars($o['seller_name'] ?? '—')?><br><i class="fas fa-money-bill-wave"></i> KES <?=number_format((float)$o['total_amount'],0)?></p>
                        </div>
                        <form method="POST" style="flex:1;min-width:320px;display:flex;gap:.5rem;flex-wrap:wrap;align-items:end">
                            <input type="hidden" name="action" value="assign_driver_to_order">
                            <input type="hidden" name="order_id" value="<?=$o['id']?>">
                            <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                            <div class="form-group" style="flex:1;min-width:180px;margin-bottom:0"><label style="font-size:.7rem">Assign Driver *</label>
                                <select name="driver_id" required>
                                    <option value="">— Choose —</option>
                                    <?php foreach($driverUsers as $du): if($du['driver_id'] && $du['is_available']): ?>
                                        <option value="<?=$du['driver_id']?>"><?=htmlspecialchars($du['name'])?> — <?=htmlspecialchars($du['vehicle_plate'] ?? 'no plate')?></option>
                                    <?php endif; endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group" style="flex:1;min-width:150px;margin-bottom:0"><label style="font-size:.7rem">Route</label>
                                <select name="route_id"><option value="">Auto (Google Maps)</option><?php foreach($allRoutes as $r): ?><option value="<?=$r['id']?>"><?=htmlspecialchars($r['route_name'])?></option><?php endforeach; ?></select>
                            </div>
                            <button class="btn btn-primary btn-sm" style="height:36px"><i class="fas fa-check"></i> Assign</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="card" style="border-left:5px solid #0077B6">
        <div class="card-header" style="background:#E3F2FD"><div class="card-title"><i class="fas fa-satellite-dish" style="color:#0077B6"></i> Active Deliveries (<?=count($activeAssignments)?>)</div></div>
        <div class="card-body">
            <?php if(empty($activeAssignments)): ?><p style="text-align:center;padding:2rem;color:var(--tm)">No active deliveries.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table"><thead><tr><th>Order</th><th>Driver</th><th>Vehicle</th><th>Distance</th><th>Status</th><th>Earnings</th><th>Actions</th></tr></thead><tbody>
            <?php foreach($activeAssignments as $a): $sc = ['pending'=>'warning','accepted'=>'info','en_route_pickup'=>'info','at_pickup'=>'info','picked_up'=>'info','en_route_delivery'=>'info','on_hold'=>'warning','delivered'=>'success','failed'=>'danger']; ?>
                <tr>
                    <td>#<?=htmlspecialchars($a['order_num'])?><br><small><?=htmlspecialchars($a['product_name'])?></small></td>
                    <td><?=htmlspecialchars($a['driver_name'])?><br><small><?=htmlspecialchars($a['driver_phone'] ?? '')?></small></td>
                    <td><?=htmlspecialchars($a['vehicle_type'] ?? '—')?><br><code style="font-size:.65rem"><?=htmlspecialchars($a['vehicle_plate'] ?? '—')?></code></td>
                    <td><?=number_format((float)$a['planned_distance_km'],1)?> km</td>
                    <td><span class="badge badge-<?=$sc[$a['status']] ?? 'info'?>"><?=ucwords(str_replace('_',' ',$a['status']))?></span></td>
                    <td>KES <?=number_format((float)$a['total_earnings'],0)?></td>
                    <td><div class="admin-actions">
                        <button class="btn btn-info btn-sm" onclick="openDriverChat(<?=$a['driver_id']?>, '<?=htmlspecialchars(addslashes($a['driver_name']))?>')">💬</button>
                        <button class="btn btn-primary btn-sm" onclick="viewSignatures(<?=$a['id']?>, '#<?=htmlspecialchars($a['order_num'])?>')">✍️</button>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </div>
    </div>

    <?php if(!empty($driverChats)): ?>
    <div class="card" style="border-left:5px solid #6A1B9A">
        <div class="card-header" style="background:#F3E5F5"><div class="card-title"><i class="fas fa-comments" style="color:#6A1B9A"></i> Driver Chats (<?=count($driverChats)?>)</div></div>
        <div class="card-body">
            <?php foreach($driverChats as $chat): ?>
                <div style="padding:.7rem 1rem;background:#F8FAF9;border-radius:10px;margin-bottom:.5rem;display:flex;justify-content:space-between;align-items:center;gap:1rem">
                    <div style="flex:1;min-width:0">
                        <strong><?=htmlspecialchars($chat['driver_name'])?></strong> · <code style="font-size:.7rem"><?=htmlspecialchars($chat['vehicle_plate'] ?? '')?></code>
                        <?php if($chat['unread_from_driver'] > 0): ?><span class="badge badge-danger"><?=$chat['unread_from_driver']?> new</span><?php endif; ?>
                        <div style="font-size:.75rem;color:var(--tm);margin-top:.2rem"><?=htmlspecialchars(substr($chat['message'], 0, 100))?></div>
                    </div>
                    <button class="btn btn-primary btn-sm" onclick="openDriverChat(<?=$chat['driver_id']?>, '<?=htmlspecialchars(addslashes($chat['driver_name']))?>')">💬 Open</button>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <div id="reviewCancelModal" class="modal">
        <div class="modal-content">
            <button class="modal-close" onclick="document.getElementById('reviewCancelModal').style.display='none'">✕</button>
            <h3 id="reviewCancelTitle"><i class="fas fa-exclamation-triangle"></i> Review Cancellation</h3>
            <div id="reviewCancelBadge" style="margin:.8rem 0;padding:.7rem 1rem;border-radius:10px;font-weight:600;font-size:.85rem"></div>
            <p style="font-size:.82rem;color:var(--tm);margin-bottom:.6rem">Order <strong id="reviewCancelOrder"></strong> · Driver: <strong id="reviewCancelDriver"></strong></p>
            <form method="POST">
                <input type="hidden" name="action" value="review_cancel_request">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <input type="hidden" name="assignment_id" id="reviewCancelAssignmentId">
                <input type="hidden" name="decision" id="reviewCancelDecision">
                <div class="form-group"><label>Admin notes (optional)</label><textarea name="admin_notes" id="reviewCancelNotes" rows="3" placeholder="Optional note to send to the driver..."></textarea></div>
                <div style="display:flex;gap:.5rem">
                    <button type="submit" class="btn" id="reviewCancelSubmitBtn" style="flex:1"></button>
                    <button type="button" class="btn btn-outline" onclick="document.getElementById('reviewCancelModal').style.display='none'">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="driverChatModal" class="modal">
        <div class="modal-content" style="max-width:600px">
            <button class="modal-close" onclick="document.getElementById('driverChatModal').style.display='none'">✕</button>
            <h3><i class="fas fa-comments" style="color:#6A1B9A"></i> Chat with <span id="chatDriverName"></span></h3>
            <div id="driverChatBody" style="max-height:400px;overflow-y:auto;padding:.8rem;background:#F5F7F6;border-radius:10px;margin:.6rem 0"></div>
            <form onsubmit="sendAdminDriverMessage(event)" style="display:flex;gap:.4rem">
                <input type="hidden" id="chatDriverId">
                <textarea id="adminDriverMsgInput" placeholder="Type your message..." required style="flex:1;padding:.5rem;border:1.5px solid #E8ECEA;border-radius:8px;font-family:inherit;font-size:.85rem;min-height:44px;max-height:100px;resize:none"></textarea>
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i></button>
            </form>
        </div>
    </div>

    <div id="signaturesModal" class="modal">
        <div class="modal-content" style="max-width:900px">
            <button class="modal-close" onclick="document.getElementById('signaturesModal').style.display='none'">✕</button>
            <h3><i class="fas fa-signature" style="color:#6A1B9A"></i> Handover Signatures — <span id="sigModalOrder"></span></h3>
            <div id="sigModalBody" style="margin-top:.8rem"></div>
        </div>
    </div>

    <script>
    function showReviewCancelModal(assignmentId, decision, orderRef, driverName) {
        document.getElementById('reviewCancelAssignmentId').value = assignmentId;
        document.getElementById('reviewCancelDecision').value = decision;
        document.getElementById('reviewCancelOrder').textContent = '#' + orderRef;
        document.getElementById('reviewCancelDriver').textContent = driverName;
        const badge = document.getElementById('reviewCancelBadge');
        const btn = document.getElementById('reviewCancelSubmitBtn');
        if (decision === 'approve') {
            badge.style.background = '#FFD6D6'; badge.style.color = '#660708';
            badge.innerHTML = '<i class="fas fa-check-circle"></i> Approving will immediately cancel this assignment.';
            btn.className = 'btn btn-danger'; btn.innerHTML = '<i class="fas fa-check"></i> Approve Cancellation';
        } else {
            badge.style.background = '#D8F3DC'; badge.style.color = '#1B4332';
            badge.innerHTML = '<i class="fas fa-times-circle"></i> Rejecting will send the driver back to accepted status.';
            btn.className = 'btn btn-primary'; btn.innerHTML = '<i class="fas fa-times"></i> Reject Request';
        }
        document.getElementById('reviewCancelNotes').value = '';
        document.getElementById('reviewCancelModal').style.display = 'flex';
    }
    function openDriverChat(driverId, driverName) {
        document.getElementById('chatDriverId').value = driverId;
        document.getElementById('chatDriverName').textContent = driverName;
        const body = document.getElementById('driverChatBody');
        body.innerHTML = '<div style="text-align:center;padding:1rem"><i class="fas fa-spinner fa-spin"></i></div>';
        document.getElementById('driverChatModal').style.display = 'flex';
        fetch('get_driver_chat.php?driver_id=' + driverId).then(r => r.json()).then(d => {
            if (!d.messages || d.messages.length === 0) { body.innerHTML = '<div style="text-align:center;padding:1rem;color:#6B9080">No messages yet.</div>'; return; }
            body.innerHTML = d.messages.map(m => `<div style="margin-bottom:.5rem;${m.sender_role==='admin'?'text-align:right;':''}"><div style="display:inline-block;padding:.5rem .8rem;border-radius:12px;max-width:75%;font-size:.85rem;text-align:left;${m.sender_role==='admin'?'background:#2D6A4F;color:#fff;':'background:#fff;border:1px solid #E8ECEA;'}">${escapeHtml(m.message).replace(/\n/g,'<br>')}</div><div style="font-size:.65rem;color:#6B9080">${formatDate(m.created_at)}</div></div>`).join('');
            body.scrollTop = body.scrollHeight;
        }).catch(() => { body.innerHTML = '<div style="text-align:center;color:#EF476F">Failed</div>'; });
    }
    function sendAdminDriverMessage(e) {
        e.preventDefault();
        const driverId = document.getElementById('chatDriverId').value;
        const input = document.getElementById('adminDriverMsgInput');
        const msg = input.value.trim();
        if (!msg) return;
        fetch('', {method: 'POST',headers: {'Content-Type':'application/x-www-form-urlencoded'},body: 'action=admin_reply_driver&driver_id=' + driverId + '&message=' + encodeURIComponent(msg) + '&csrf_token=<?=$csrf_token?>'})
        .then(() => {
            const body = document.getElementById('driverChatBody');
            const div = document.createElement('div');
            div.style.textAlign = 'right'; div.style.marginBottom = '.5rem';
            div.innerHTML = `<div style="display:inline-block;padding:.5rem .8rem;border-radius:12px;max-width:75%;background:#2D6A4F;color:#fff;font-size:.85rem;text-align:left">${escapeHtml(msg).replace(/\n/g,'<br>')}</div><div style="font-size:.65rem;color:#6B9080">Just now</div>`;
            body.appendChild(div); body.scrollTop = body.scrollHeight; input.value = '';
        });
    }
    function viewSignatures(assignmentId, orderRef) {
        document.getElementById('sigModalOrder').textContent = orderRef;
        const body = document.getElementById('sigModalBody');
        body.innerHTML = '<div style="text-align:center;padding:1rem"><i class="fas fa-spinner fa-spin"></i></div>';
        document.getElementById('signaturesModal').style.display = 'flex';
        fetch('get_signatures.php?assignment_id=' + assignmentId).then(r => r.json()).then(d => {
            if (!d.signatures || d.signatures.length === 0) { body.innerHTML = '<div style="text-align:center;padding:2rem;color:#6B9080">No signatures recorded yet.</div>'; return; }
            let html = '';
            ['pickup','delivery'].forEach(stage => {
                const group = d.signatures.filter(s => s.handover_stage === stage);
                if (group.length === 0) return;
                html += `<div style="margin-bottom:1rem"><h4 style="color:#2D6A4F;margin-bottom:.5rem">${stage === 'pickup' ? '📦 Pickup' : '🏠 Delivery'}</h4><div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem">`;
                group.forEach(s => {
                    html += `<div style="background:#F8FAF9;padding:.7rem;border-radius:10px;border:1px solid #E8ECEA">
                        <div style="font-size:.72rem;font-weight:700;color:#2D6A4F;text-transform:uppercase">${escapeHtml(s.signer_role)}</div>
                        <div style="font-size:.75rem;color:#6B9080;margin-bottom:.3rem">${escapeHtml(s.signer_name || '')}</div>
                        <img src="${s.signature_data}" style="max-width:100%;background:#fff;border-radius:6px;border:1px solid #E8ECEA">
                        <div style="font-size:.65rem;color:#6B9080;margin-top:.3rem;line-height:1.4">
                            <strong>Signed:</strong> ${formatDate(s.signed_at)}<br>
                            <strong>IP:</strong> ${escapeHtml(s.ip_address || '—')}<br>
                            <strong>Hash:</strong> <code style="font-size:.6rem">${escapeHtml((s.signature_hash || '').substring(0,16))}…</code>
                        </div>
                    </div>`;
                });
                html += '</div></div>';
            });
            body.innerHTML = html;
        }).catch(() => { body.innerHTML = '<div style="text-align:center;color:#EF476F">Failed</div>'; });
    }
    </script>
    <?php
}

function renderAdminChatLegacyPage($csrf_token) {
    global $userId, $role, $userName;
    
    // Fetch all active admins (Super Admin sees all, Admins see only Super Admin)
    if ($role === 'super_admin') {
        $contacts = db_get_rows("SELECT id, name, role FROM users WHERE role IN ('admin', 'county_admin') AND is_active = 1");
    } else {
        $contacts = db_get_rows("SELECT id, name, role FROM users WHERE role = 'super_admin' AND is_active = 1");
    }
    
    $activeContactId = isset($_GET['chat_with']) ? intval($_GET['chat_with']) : ($contacts[0]['id'] ?? 0);
    ?>
    <div class="page-header">
        <h2><i class="fas fa-comments" style="color:#4CAF50"></i> Internal Admin Messaging</h2>
        <p style="color:var(--tm);font-size:.85rem">Secure communication between Admins and Super Admin.</p>
    </div>

    <div style="display:flex; gap:1rem; height: 600px; background:#fff; border-radius:12px; border:1px solid var(--bl); overflow:hidden;">
        <!-- Contacts Sidebar -->
        <div style="width: 250px; border-right:1px solid var(--bl); background:#F8FAF9; overflow-y:auto;">
            <?php foreach($contacts as $c): ?>
                <a href="?page=admin-chat&chat_with=<?=$c['id']?>" style="display:block; padding:1rem; border-bottom:1px solid var(--bl); text-decoration:none; color:inherit; <?=$c['id']==$activeContactId ? 'background:#E8F5E9; border-left:4px solid #2D6A4F;' : ''?>">
                    <strong style="display:block; font-size:.9rem;"><?=htmlspecialchars($c['name'])?></strong>
                    <span style="font-size:.7rem; color:var(--tm);"><?=ucfirst(str_replace('_', ' ', $c['role']))?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Chat Area -->
        <div style="flex:1; display:flex; flex-direction:column;">
            <?php if($activeContactId): 
                // Mark messages as read
                db_query("UPDATE admin_messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ?", [$activeContactId, $userId]);
                
                $messages = db_get_rows("
                    SELECT * FROM admin_messages 
                    WHERE (sender_id = ? AND receiver_id = ?) 
                       OR (sender_id = ? AND receiver_id = ?) 
                    ORDER BY created_at ASC
                ", [$userId, $activeContactId, $activeContactId, $userId]);
            ?>
                <!-- Chat History -->
                <div style="flex:1; padding:1rem; overflow-y:auto; display:flex; flex-direction:column; gap:.5rem;">
                    <?php if(empty($messages)): ?>
                        <p style="text-align:center; color:var(--tm); margin-top:2rem;">No messages yet. Start the conversation.</p>
                    <?php endif; ?>
                    <?php foreach($messages as $m): 
                        $isMe = ($m['sender_id'] == $userId);
                    ?>
                        <div style="max-width:70%; padding:.6rem 1rem; border-radius:12px; font-size:.85rem; <?=$isMe ? 'align-self:flex-end; background:#2D6A4F; color:#fff; border-bottom-right-radius:2px;' : 'align-self:flex-start; background:#F0F4F2; color:#1B4332; border-bottom-left-radius:2px;'?>">
                            <?=nl2br(htmlspecialchars($m['message']))?>
                            <div style="font-size:.6rem; opacity:.7; margin-top:.3rem; text-align:right;"><?=date('M d, H:i', strtotime($m['created_at']))?></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Input Box -->
                <div style="padding:1rem; border-top:1px solid var(--bl); background:#fff;">
                    <form method="POST" style="display:flex; gap:.5rem;">
                        <input type="hidden" name="action" value="send_admin_message">
                        <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                        <input type="hidden" name="receiver_id" value="<?=$activeContactId?>">
                        <input type="text" name="message" required placeholder="Type your message here..." style="flex:1; padding:.6rem; border:1.5px solid var(--bc); border-radius:8px;">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Send</button>
                    </form>
                </div>
            <?php else: ?>
                <div style="flex:1; display:flex; align-items:center; justify-content:center; color:var(--tm);">Select a contact to start chatting.</div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

// ============ GDPR PAGES ============
function renderAccountDeletionPage(string $csrf_token, array $accountDeletionRequests) {
    ?>
    <div class="page-header"><h2><i class="fas fa-user-times" style="color:#d32f2f"></i> Account Deletion Requests</h2></div>
    <div class="card"><div class="card-header"><div class="card-title">Pending & Forwarded <span class="badge badge-warning"><?=count($accountDeletionRequests)?></span></div></div>
    <div class="card-body">
    <?php if(empty($accountDeletionRequests)): ?><p style="color:var(--tm);text-align:center;padding:1rem">None.</p>
    <?php else: ?>
    <div class="table-responsive"><table class="table"><thead><tr><th>User</th><th>Email</th><th>Reason</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach($accountDeletionRequests as $req): 
        $po = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status NOT IN ('completed','refunded')", [$req['user_id'], $req['user_id']]);
        $ad = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status = 'refund_requested'", [$req['user_id'], $req['user_id']]);
        $canDelete = ($po == 0 && $ad == 0);

        // STATUS LOGIC FIX
        $statusMap = [
            'pending'   => ['badge-warning', 'Pending'],
            'forwarded' => ['badge-info',    'Forwarded'],
            'completed' => ['badge-success', 'Completed'],
            'rejected'  => ['badge-danger',  'Rejected'],
        ];
        [$badgeClass, $badgeLabel] = $statusMap[$req['status']] ?? ['badge-info', ucfirst($req['status'])];
        $actionable = in_array($req['status'], ['pending','forwarded'], true);
    ?>
    <tr><td><?=htmlspecialchars($req['name'])?></td><td><?=htmlspecialchars($req['email'])?></td><td><small><?=htmlspecialchars(substr($req['reason'] ?? '', 0, 40))?></small></td>
    <td><span class="badge <?=$badgeClass?>"><?=$badgeLabel?></span></td>
    <td><?php if($actionable): ?>
        <div class="admin-actions">
            <?php if($canDelete): ?>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="action" value="process_account_deletion">
                    <!-- FIXED: Changed to $req['id'] -->
                    <input type="hidden" name="request_id" value="<?=$req['request_id']?>">
                    <input type="hidden" name="action_type" value="approve">
                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                    <button class="btn btn-danger btn-sm" onclick="return confirm('Delete user and all data?')">Delete</button>
                </form>
            <?php else: ?>
                <span class="badge badge-warning">Cannot</span>
            <?php endif; ?>
            <form method="POST" style="display:inline">
                <input type="hidden" name="action" value="process_account_deletion">
                <!-- FIXED: Changed to $req['id'] -->
                <input type="hidden" <?=$req['request_id']?>>
                <input type="hidden" name="action_type" value="reject">
                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                <button class="btn btn-outline btn-sm">Reject</button>
            </form>
        </div>
    <?php else: ?><span class="badge badge-info">Processed</span><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?></div></div><?php
}
function renderDataDeletionPage(string $csrf_token, array $deletionRequests) {
    ?>
    <div class="page-header"><h2><i class="fas fa-trash-alt" style="color:#d32f2f"></i> Data Deletion Requests</h2></div>
    <div class="card"><div class="card-header"><div class="card-title">Pending & Forwarded <span class="badge badge-warning"><?=count($deletionRequests)?></span></div></div>
    <div class="card-body">
    <?php if(empty($deletionRequests)): ?><p style="color:var(--tm);text-align:center;padding:1rem">None.</p>
    <?php else: ?>
    <div class="table-responsive"><table class="table"><thead><tr><th>User</th><th>Email</th><th>Reason</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach($deletionRequests as $req): 
        $po = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status NOT IN ('completed','refunded')", [$req['user_id'], $req['user_id']]);
        $ad = db_get_value("SELECT COUNT(*) FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status = 'refund_requested'", [$req['user_id'], $req['user_id']]);
        $canDelete = ($po == 0 && $ad == 0);

        // STATUS LOGIC FIX
        $statusMap = [
            'pending'   => ['badge-warning', 'Pending'],
            'forwarded' => ['badge-info',    'Forwarded'],
            'completed' => ['badge-success', 'Completed'],
            'rejected'  => ['badge-danger',  'Rejected'],
        ];
        [$badgeClass, $badgeLabel] = $statusMap[$req['status']] ?? ['badge-info', ucfirst($req['status'])];
        $actionable = in_array($req['status'], ['pending','forwarded'], true);
    ?>
    <tr><td><?=htmlspecialchars($req['name'])?></td><td><?=htmlspecialchars($req['email'])?></td><td><small><?=htmlspecialchars(substr($req['reason'] ?? '', 0, 40))?></small></td>
    <td><span class="badge <?=$badgeClass?>"><?=$badgeLabel?></span></td>
    <td><?php if($actionable): ?>
        <div class="admin-actions">
            <?php if($canDelete): ?>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="action" value="process_data_deletion">
                    <!-- FIXED: Changed to $req['id'] -->
                    <input type="hidden" name="request_id" value="<?=$req['request_id']?>">
                    <input type="hidden" name="action_type" value="approve">
                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                    <button class="btn btn-success btn-sm">Anonymize</button>
                </form>
            <?php else: ?>
                <span class="badge badge-warning">Cannot</span>
            <?php endif; ?>
            
            <!-- FIXED: Changed to $req['id'] in JS -->
            <button class="btn btn-danger btn-sm" <?=$req['request_id']?>>Reject</button>
        </div>
    <?php else: ?><span class="badge badge-info">Processed</span><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?></div></div>
    <div id="rejectDeletionModal" class="modal"><div class="modal-content">
        <button class="modal-close" onclick="document.getElementById('rejectDeletionModal').style.display='none'">✕</button>
        <h3>Reject Data Deletion</h3>
        <form method="POST">
            <input type="hidden" name="action" value="process_data_deletion">
            <input type="hidden" name="request_id" id="rejectDeletionRequestId">
            <input type="hidden" name="action_type" value="reject">
            <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
            <div class="form-group"><label>Reason *</label><textarea name="rejection_reason" rows="4" required></textarea></div>
            <button type="submit" class="btn btn-danger" style="width:100%">Reject</button>
        </form>
    </div></div>
    <script>function showRejectDeletionModal(id) { document.getElementById('rejectDeletionRequestId').value = id; document.getElementById('rejectDeletionModal').style.display = 'flex'; }</script>
    <?php
}
function renderDataExportPage(string $csrf_token, array $allUsers, array $dataExports) {
    ?>
    <div class="page-header"><h2><i class="fas fa-file-export" style="color:#2D6A4F"></i> Data Exports</h2></div>
    <div class="card"><div class="card-header"><div class="card-title">Generate New</div></div>
    <div class="card-body"><form method="POST" class="export-form"><input type="hidden" name="action" value="generate_data_export"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
        <select name="user_id" required><option value="">— Select user —</option><?php foreach($allUsers as $u): ?><option value="<?=$u['id']?>"><?=htmlspecialchars($u['name'])?> (<?=htmlspecialchars($u['email'])?>)</option><?php endforeach; ?></select>
        <button type="submit" class="btn btn-primary"><i class="fas fa-download"></i> Generate</button>
    </form>
    <p style="font-size:.75rem;color:var(--tm);margin-top:.5rem"><i class="fas fa-info-circle"></i> Exports include: profile, orders, reviews, ratings, delivery notes, goods received notes, driver trips, KYC history, identity changes, messages, notifications, audit log & full activity feed.</p>
    </div></div>
    <div class="card"><div class="card-header"><div class="card-title">All Exports <span class="badge badge-info"><?=count($dataExports)?></span></div></div>
    <div class="card-body">
    <?php if(empty($dataExports)): ?><p style="color:var(--tm);text-align:center;padding:1rem">None.</p>
    <?php else: ?>
    <div class="table-responsive"><table class="table"><thead><tr><th>ID</th><th>User</th><th>Email</th><th>Role</th><th>Date</th><th>Actions</th></tr></thead><tbody>
    <?php foreach($dataExports as $exp): ?>
    <tr><td><strong><?=htmlspecialchars($exp['export_id'])?></strong></td><td><?=htmlspecialchars($exp['name'])?></td><td><?=htmlspecialchars($exp['email'])?></td><td><span class="badge badge-info"><?=htmlspecialchars($exp['role'])?></span></td><td><small><?=date('M d, Y H:i', strtotime($exp['exported_at']))?></small></td>
    <td><div class="admin-actions"><button class="btn btn-success btn-sm" onclick="downloadExport('<?=$exp['export_id']?>')"><i class="fas fa-file-code"></i></button><button class="btn btn-danger btn-sm" onclick="window.open('download_export_pdf.php?id=<?=$exp['export_id']?>','_blank')"><i class="fas fa-file-pdf"></i></button></div></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?></div></div>
    <script>
    function downloadExport(exportId) {
        fetch('get_export.php?id=' + encodeURIComponent(exportId)).then(r => r.json()).then(data => {
            if (data.error) { alert('Error: ' + data.error); return; }
            const blob = new Blob([JSON.stringify(data, null, 2)], {type: 'application/json'});
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a'); a.href = url; a.download = 'export_' + exportId + '.json';
            document.body.appendChild(a); a.click(); document.body.removeChild(a); URL.revokeObjectURL(url);
        });
    }
    </script>
    <?php
}
function renderCookieConsentPage($csrf_token, array $cookieConsents, array $cookieStats) {
    ?>
    <div class="page-header"><h2><i class="fas fa-cookie-bite" style="color:#f57c00"></i> Cookie Consent</h2></div>
    <div class="stats-grid stats-grid-sm">
        <div class="stat-card"><div class="stat-number"><?=$cookieStats['total']?></div><div class="stat-label">Total</div></div>
        <div class="stat-card" style="border-left:3px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?=$cookieStats['accepted']?></div><div class="stat-label">✅</div></div>
        <div class="stat-card" style="border-left:3px solid #d32f2f"><div class="stat-number" style="color:#d32f2f"><?=$cookieStats['rejected']?></div><div class="stat-label">❌</div></div>
    </div>
    <div class="card"><div class="card-header"><div class="card-title">Records <span class="badge badge-info"><?=count($cookieConsents)?></span></div></div>
    <div class="card-body"><?php if(empty($cookieConsents)): ?><p style="color:var(--tm);text-align:center;padding:1rem">None.</p>
    <?php else: ?><div class="table-responsive"><table class="table"><thead><tr><th>User</th><th>Consent</th><th>Date</th></tr></thead><tbody>
    <?php foreach($cookieConsents as $c): ?><tr><td><?=htmlspecialchars($c['name'] ?? 'Anonymous')?></td><td><span class="badge <?=$c['consent_given']?'badge-success':'badge-danger'?>"><?=$c['consent_given']?'✅':'❌'?></span></td><td><small><?=date('M d, Y H:i', strtotime($c['consented_at']))?></small></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div></div>
    <?php
}
function renderConsentRecordsPage($csrf_token, array $userConsents, array $consentStats) {
    ?>
    <div class="page-header"><h2><i class="fas fa-file-signature" style="color:#6A1B9A"></i> Consent Records</h2></div>
    <div class="stats-grid stats-grid-sm">
        <div class="stat-card"><div class="stat-number"><?=$consentStats['total']?></div><div class="stat-label">Total</div></div>
        <div class="stat-card" style="border-left:3px solid #2D6A4F"><div class="stat-number" style="color:#2D6A4F"><?=$consentStats['consented']?></div><div class="stat-label">✅</div></div>
    </div>
    <div class="card"><div class="card-header"><div class="card-title">Records <span class="badge badge-info"><?=count($userConsents)?></span></div></div>
    <div class="card-body"><?php if(empty($userConsents)): ?><p style="color:var(--tm);text-align:center;padding:1rem">None.</p>
    <?php else: ?><div class="table-responsive"><table class="table"><thead><tr><th>User</th><th>Type</th><th>Status</th><th>Date</th></tr></thead><tbody>
    <?php foreach($userConsents as $c): ?><tr><td><?=htmlspecialchars($c['name'] ?? 'Anonymous')?></td><td><?=htmlspecialchars($c['consent_type'] ?? 'General')?></td><td><span class="badge <?=$c['consent_given']?'badge-success':'badge-warning'?>"><?=$c['consent_given']?'✅':'⏳'?></span></td><td><small><?=date('M d, Y H:i', strtotime($c['consented_at']))?></small></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div></div>
    <?php
}
function renderBreachReportsPage($csrf_token, array $breaches) {
    ?>
    <div class="page-header"><h2><i class="fas fa-exclamation-triangle" style="color:#d32f2f"></i> Data Breach Reports</h2></div>
    <div class="card"><div class="card-header"><div class="card-title">Breaches <span class="badge badge-danger"><?=count($breaches)?></span></div></div>
    <div class="card-body"><?php if(empty($breaches)): ?><p style="color:var(--tm);text-align:center;padding:1rem">None.</p>
    <?php else: ?><div class="table-responsive"><table class="table"><thead><tr><th>ID</th><th>Title</th><th>Severity</th><th>Status</th><th>Reported</th></tr></thead><tbody>
    <?php foreach($breaches as $b): ?><tr><td><strong><?=htmlspecialchars($b['breach_id'])?></strong></td><td><?=htmlspecialchars($b['title'])?></td><td><span class="severity-<?=$b['severity']?>"><?=ucfirst($b['severity'])?></span></td><td><span class="badge <?=$b['status']==='resolved'?'badge-success':($b['status']==='investigating'?'badge-warning':'badge-danger')?>"><?=ucfirst($b['status'])?></span></td><td><small><?=date('M d, Y', strtotime($b['reported_at']))?></small></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div></div>
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
    <title>Admin Dashboard - SmartFarm</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root{--p:#2D6A4F;--pd:#1B4332;--a:#52B788;--d:#EF476F;--w:#FFD166;--bg:#F8FAF9;--b2:#FFF;--b3:#F0F4F2;--t:#1B4332;--tm:#6B9080;--bc:#D8E2DC;--bl:#E8F0EC;--r:12px;--rx:20px;--tr:all .3s ease}
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--t);line-height:1.5;min-height:100vh;display:flex}
        .sidebar{width:260px;background:var(--t);color:#fff;min-height:100vh;position:fixed;top:0;left:0;bottom:0;overflow-y:auto;z-index:1001;transition:var(--tr);box-shadow:2px 0 12px rgba(0,0,0,.1);display:flex;flex-direction:column}
        .sidebar-header{padding:1.2rem;border-bottom:1px solid rgba(255,255,255,.1);display:flex;align-items:center;gap:10px;flex-shrink:0}
        .sidebar-logo{display:flex;align-items:center;gap:8px;text-decoration:none;color:#fff}
        .sidebar-logo .logo-icon{width:36px;height:36px;background:linear-gradient(135deg,var(--p),var(--a));border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:1rem}
        .sidebar-logo .logo-text{font-size:1.1rem;font-weight:800}
        .sidebar-logo .logo-text span{color:var(--a)}
        .sidebar-user{padding:.8rem 1.2rem;border-bottom:1px solid rgba(255,255,255,.08);background:rgba(255,255,255,.05);flex-shrink:0}
        .sidebar-user .user-name{font-weight:600;font-size:.9rem}
        .sidebar-user .user-role{font-size:.7rem;opacity:.7}
        .sidebar-nav{flex:1;overflow-y:auto;padding:.5rem 0}
        .sidebar-nav .nav-section{font-size:.65rem;text-transform:uppercase;letter-spacing:1px;opacity:.5;padding:.5rem 1.2rem .2rem;font-weight:600}
        .sidebar-nav a{display:flex;align-items:center;gap:10px;padding:.6rem 1.2rem;color:rgba(255,255,255,.7);text-decoration:none;transition:var(--tr);font-size:.85rem;border-left:3px solid transparent}
        .sidebar-nav a:hover,.sidebar-nav a.active{background:rgba(255,255,255,.08);color:#fff;border-left-color:var(--a)}
        .sidebar-nav a i{width:20px;text-align:center;font-size:.95rem}
        .sidebar-nav a .badge-side{background:var(--d);color:#fff;font-size:.6rem;padding:.1rem .5rem;border-radius:10px;margin-left:auto;min-width:18px;text-align:center}
        .sidebar-footer{padding:.8rem 1.2rem;border-top:1px solid rgba(255,255,255,.08);flex-shrink:0}
        .main-wrapper{margin-left:260px;flex:1;display:flex;flex-direction:column;min-height:100vh}
        .topbar{background:var(--b2);border-bottom:1px solid var(--bl);padding:0 1.5rem;height:60px;display:flex;justify-content:space-between;align-items:center;position:sticky;top:0;z-index:1000;box-shadow:0 2px 8px rgba(0,0,0,.06)}
        .topbar-left{display:flex;align-items:center;gap:12px}
        .menu-toggle{background:none;border:none;font-size:1.2rem;color:var(--t);cursor:pointer;padding:4px;border-radius:6px;display:none}
        .menu-toggle:hover{background:var(--b3)}
        .topbar-title{font-weight:600;font-size:.95rem}
        .topbar-title small{font-weight:400;color:var(--tm);font-size:.75rem}
        .topbar-right{display:flex;align-items:center;gap:12px}
        .topbar-right .notif-btn{position:relative;background:none;border:none;font-size:1.1rem;color:var(--t);cursor:pointer;padding:6px 10px;border-radius:8px;transition:var(--tr)}
        .topbar-right .notif-btn:hover{background:var(--b3)}
        .notif-badge{position:absolute;top:-3px;right:-3px;background:var(--d);color:#fff;font-size:.6rem;min-width:18px;height:18px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;padding:0 4px}
        .topbar-right .user-info{font-size:.8rem;color:var(--tm);display:flex;align-items:center;gap:6px}
        .topbar-right .user-info strong{color:var(--t)}
        .btn-logout-top{background:rgba(239,71,111,.1);border:1.5px solid var(--d);color:var(--d);padding:.3rem .8rem;border-radius:18px;cursor:pointer;font-weight:600;font-size:.75rem;transition:var(--tr);text-decoration:none}
        .btn-logout-top:hover{background:var(--d);color:#fff}
        .live-indicator{display:flex;align-items:center;gap:6px;font-size:.7rem;color:#6B9080;background:#F0F7F4;padding:4px 12px;border-radius:20px}
        .live-dot{width:8px;height:8px;border-radius:50%;background:#EF476F;animation:pulse-dot 1.5s ease-in-out infinite}
        .live-dot.connected{background:#52B788}
        @keyframes pulse-dot{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.4;transform:scale(.7)}}
        .notif-toast{position:fixed;bottom:24px;right:24px;background:#1B4332;color:#fff;padding:16px 24px;border-radius:14px;box-shadow:0 8px 32px rgba(0,0,0,.25);z-index:9998;display:none;max-width:400px;border-left:5px solid #52B788;animation:slideUp .3s ease}
        @keyframes slideUp{from{opacity:0;transform:translateY(20px)}to{opacity:1;transform:translateY(0)}}
        .notif-toast .toast-title{font-weight:600;font-size:.9rem}
        .notif-toast .toast-msg{font-size:.8rem;opacity:.8;margin-top:4px}
        .notif-toast .toast-close{position:absolute;top:8px;right:12px;background:none;border:none;color:#fff;opacity:.5;cursor:pointer;font-size:1.1rem}
        .notif-dropdown{position:absolute;top:100%;right:0;width:420px;max-height:500px;background:var(--b2);border:1px solid var(--bl);border-radius:var(--rx);box-shadow:0 8px 30px rgba(0,0,0,.15);display:none;overflow:hidden;margin-top:8px}
        .notif-dropdown.show{display:block}
        .notif-dropdown-header{padding:.8rem 1rem;border-bottom:1px solid var(--bl);display:flex;justify-content:space-between;align-items:center;background:var(--b3)}
        .notif-dropdown-header h4{margin:0;font-size:.85rem}
        .notif-dropdown-body{overflow-y:auto;max-height:380px}
        .notif-dropdown-item{padding:.6rem .8rem;border-bottom:1px solid var(--bl);transition:var(--tr);cursor:pointer}
        .notif-dropdown-item:hover{background:var(--bg)}
        .notif-dropdown-item.unread{background:#f0f7f4;border-left:3px solid var(--p)}
        .notif-dropdown-item .notif-title{font-weight:600;font-size:.8rem}
        .notif-dropdown-item .notif-message{font-size:.75rem;color:var(--tm);white-space:pre-line;margin-top:2px}
        .notif-dropdown-item .notif-time{font-size:.65rem;color:var(--tm);margin-top:3px;display:block}
        .notif-dropdown-empty{padding:2rem;text-align:center;color:var(--tm)}
        .notif-dropdown-empty i{font-size:2.5rem;opacity:.3;display:block;margin-bottom:.5rem}
        .mark-all-read{font-size:.7rem;color:var(--p);cursor:pointer;text-decoration:none;font-weight:500}
        .mark-all-read:hover{text-decoration:underline}
        .content-area{flex:1;padding:1.5rem;max-width:1400px;width:100%;margin:0 auto}
        .page-header{margin-bottom:1rem}
        .page-header h2{font-size:1.3rem;display:flex;align-items:center;gap:.5rem}
        .page-header p{color:var(--tm);font-size:.85rem;margin-top:.2rem}
        .stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:.8rem;margin-bottom:1rem}
        .stats-grid-sm{grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.6rem}
        .stat-card{background:var(--b2);padding:1rem;border-radius:var(--r);border:1px solid var(--bl);text-align:center;transition:var(--tr)}
        .stat-card:hover{transform:translateY(-2px);box-shadow:0 4px 12px rgba(0,0,0,.08)}
        .stat-number{font-size:1.8rem;font-weight:700;color:var(--p)}
        .stat-label{font-size:.75rem;color:var(--tm)}
        .stat-icon{font-size:1.8rem;opacity:.2;margin-bottom:.1rem}
        .card{background:var(--b2);border-radius:var(--rx);border:1px solid var(--bl);overflow:hidden;margin-bottom:.8rem}
        .card-header{padding:.8rem 1rem;border-bottom:1px solid var(--bl);background:var(--b3);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.5rem}
        .card-title{font-size:.85rem;font-weight:600;display:flex;align-items:center;gap:.5rem}
        .card-body{padding:1rem}
        .table-responsive{overflow-x:auto;-webkit-overflow-scrolling:touch}
        .table{width:100%;border-collapse:collapse;font-size:.75rem;min-width:600px}
        .table th{background:var(--b3);padding:.4rem .5rem;text-align:left;font-weight:600;color:var(--tm);font-size:.7rem;text-transform:uppercase;position:sticky;top:0;z-index:1}
        .table td{padding:.4rem .5rem;border-bottom:1px solid var(--bl);vertical-align:middle}
        .table tr:hover{background:var(--bg)}
        .table tr.new-row{animation:highlight-row 1s ease}
        @keyframes highlight-row{0%,100%{background:transparent}50%{background:#D8F3DC}}
        .badge{display:inline-flex;padding:.1rem .4rem;border-radius:8px;font-size:.6rem;font-weight:600}
        .badge-success{background:#D8F3DC;color:#2D6A4F}
        .badge-warning{background:#FFF3CD;color:#856404}
        .badge-danger{background:#FFD6D6;color:#A4161A}
        .badge-info{background:#D1ECF1;color:#0C5460}
        .badge-verified{background:#D8F3DC;color:#2D6A4F}
        .badge-pending{background:#FFF3CD;color:#856404}
        .msg{padding:.8rem 1rem;border-radius:8px;margin-bottom:.7rem;font-weight:500;border-left:4px solid;font-size:.85rem}
        .msg-success{background:#D8F3DC;border-color:#2D6A4F;color:#1B4332}
        .msg-error{background:#FFD6D6;border-color:#A4161A;color:#660708}
        .modal{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.5);z-index:2000;align-items:center;justify-content:center}
        .modal.show{display:flex}
        .modal-content{background:var(--b2);border-radius:var(--rx);max-width:550px;width:95%;max-height:90vh;overflow-y:auto;padding:1.2rem;position:relative;margin:1rem}
        .modal-close{position:absolute;top:.5rem;right:.5rem;background:var(--b3);border:none;width:26px;height:26px;border-radius:50%;cursor:pointer;font-size:.9rem}
        .modal-close:hover{background:var(--d);color:#fff}
        .form-group{margin-bottom:.6rem}
        .form-group label{display:block;font-size:.78rem;font-weight:600;color:var(--tm);margin-bottom:.2rem}
        .form-group input,.form-group select,.form-group textarea{width:100%;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;font-family:'Inter',sans-serif;font-size:.82rem;transition:var(--tr)}
        .form-group input:focus,.form-group select:focus,.form-group textarea:focus{outline:none;border-color:var(--p)}
        .admin-actions{display:flex;gap:.3rem;flex-wrap:wrap}
        .admin-actions .btn{font-size:.65rem;padding:4px 8px}
        .role-select{font-size:.7rem;padding:.15rem .3rem;border:1.5px solid var(--bc);border-radius:4px;background:var(--b2);font-family:'Inter',sans-serif}
        .role-select:focus{outline:none;border-color:var(--p)}
        .btn{display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:18px;font-weight:600;border:none;cursor:pointer;font-size:.82rem;text-decoration:none;white-space:nowrap;font-family:'Inter',sans-serif;transition:var(--tr)}
        .btn-primary{background:var(--p);color:#fff}.btn-primary:hover{background:var(--pd)}
        .btn-success{background:var(--a);color:#fff}.btn-success:hover{background:#40916C}
        .btn-danger{background:var(--d);color:#fff}.btn-danger:hover{background:#c62828}
        .btn-outline{background:transparent;border:2px solid var(--p);color:var(--p)}
        .btn-sm{padding:6px 12px;font-size:.75rem}
        .btn-warning{background:var(--w);color:var(--t)}
        .btn-admin-verify{background:#2196F3;color:#fff}.btn-admin-verify:hover{background:#1976D2}
        .btn-admin-reject{background:#f44336;color:#fff}.btn-admin-reject:hover{background:#d32f2f}
        .btn-info{background:#0C5460;color:#fff}
        .pending-payment-item{background:#FFF8E1;border-left:3px solid #FFD166}
        .pending-product-item{background:#F3E5F5;border-left:3px solid #9C27B0}
        .dispute-item{background:#FFEBEE;border-left:3px solid #EF5350}
        .severity-critical{color:#d32f2f;font-weight:700}
        .severity-high{color:#e65100;font-weight:700}
        .severity-medium{color:#f57c00;font-weight:700}
        .severity-low{color:#388e3c;font-weight:700}
        .sidebar::-webkit-scrollbar{width:4px}
        .sidebar::-webkit-scrollbar-thumb{background:rgba(255,255,255,.2);border-radius:4px}
        .gdpr-section .nav-section{color:#CE93D8}
        .gdpr-section a i{color:#CE93D8}
        .export-form{display:flex;gap:.5rem;flex-wrap:wrap;align-items:center}
        .export-form select{flex:1;min-width:200px;padding:.5rem;border:1.5px solid var(--bc);border-radius:8px;font-family:'Inter',sans-serif;font-size:.82rem}
        .export-form select:focus{outline:none;border-color:var(--p)}
        .export-form .btn{flex-shrink:0}
        .footer{background:var(--t);color:#95D5B2;padding:1rem 1.5rem;margin-top:auto;text-align:center;font-size:.7rem}
        @media(max-width:992px){.sidebar{transform:translateX(-100%)}.sidebar.open{transform:translateX(0)}.main-wrapper{margin-left:0}.menu-toggle{display:block}}
        @media(max-width:768px){.stats-grid{grid-template-columns:1fr 1fr}.topbar-title small{display:none}.notif-dropdown{width:calc(100vw - 20px);right:-10px}.content-area{padding:1rem}.modal-content{margin:.5rem}.page-header h2{font-size:1.1rem}}
        @media(max-width:480px){.stats-grid{grid-template-columns:1fr}.stats-grid-sm{grid-template-columns:1fr}.topbar-right .user-info{display:none}.export-form select{min-width:100%}.export-form{flex-direction:column}.export-form .btn{width:100%}.admin-actions .btn{font-size:.6rem;padding:3px 6px}}
    </style>
</head>
<body>

<div id="toastNotification" class="notif-toast">
    <button class="toast-close" onclick="closeToast()">✕</button>
    <div class="toast-title" id="toastTitle">🔔 New Update</div>
    <div class="toast-msg" id="toastMsg">You have a new notification</div>
</div>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <a href="super_admin_dashboard.php" class="sidebar-logo">
            <div class="logo-icon"><i class="fas fa-seedling"></i></div>
            <div class="logo-text">Smart<span>Farm</span></div>
        </a>
    </div>
    <div class="sidebar-user">
        <div class="user-name"><?=htmlspecialchars($userName)?></div>
        <div class="user-role"><?=$roleDisplay?></div>
    </div>
    <nav class="sidebar-nav">
        <div class="nav-section">Dashboard</div>
        <a href="super_admin_dashboard.php" class="<?=$page === 'dashboard' ? 'active' : ''?>"><i class="fas fa-th-large"></i> Overview</a>
        <a href="super_admin_dashboard.php?page=financials" class="<?=$page === 'financials' ? 'active' : ''?>"><i class="fas fa-chart-pie" style="color:#FFD166"></i> Financials</a>
        <a href="super_admin_dashboard.php?page=products" class="<?=$page === 'products' ? 'active' : ''?>"><i class="fas fa-box"></i> Products <span class="badge-side"><?=count($allProducts)?></span></a>
        <a href="super_admin_dashboard.php?page=users" class="<?=$page === 'users' ? 'active' : ''?>"><i class="fas fa-users"></i> Users <span class="badge-side"><?=$totalUsers?></span></a>
        <a href="super_admin_dashboard.php?page=users#pending-role" style="<?=$pendingRoleCount > 0 ? 'background:rgba(255,209,102,.1)' : ''?>">
            <i class="fas fa-user-clock" style="color:#FFD166"></i> Pending Role
            <?php if($pendingRoleCount > 0): ?><span class="badge-side" id="sidebarPendingRoleCount" style="background:#FFD166;color:#1B4332"><?=$pendingRoleCount?></span><?php endif; ?>
        </a>
        <a href="super_admin_dashboard.php?page=orders" class="<?=$page === 'orders' ? 'active' : ''?>"><i class="fas fa-shopping-cart"></i> Orders <span class="badge-side"><?=$totalOrders?></span></a>

        <div class="nav-section">Logistics</div>
        <a href="super_admin_dashboard.php?page=drivers" class="<?=$page === 'drivers' ? 'active' : ''?>">
            <i class="fas fa-truck" style="color:#52B788"></i> Drivers & Vehicles
            <span class="badge-side" style="background:#52B788;color:#fff"><?=count($driverUsers)?></span>
        </a>
        <a href="super_admin_dashboard.php?page=deliveries" class="<?=$page === 'deliveries' ? 'active' : ''?>">
            <i class="fas fa-route" style="color:#0077B6"></i> Deliveries
            <?php if(count($ordersAwaitingDriver) + count($activeAssignments) > 0): ?><span class="badge-side" style="background:#0077B6;color:#fff"><?=count($ordersAwaitingDriver) + count($activeAssignments)?></span><?php endif; ?>
        </a>
        <a href="super_admin_dashboard.php?page=order-documents" class="<?=$page === 'order-documents' ? 'active' : ''?>">
            <i class="fas fa-file-signature" style="color:#0B8457"></i> Orders & Documents
            <span class="badge-side" style="background:#0B8457;color:#fff"><?=count($activeOrdersWithDN) + count($completedOrdersWithGRN)?></span>
        </a>

        <div class="nav-section">Management</div>
        <a href="super_admin_dashboard.php?page=market-prices" class="<?=$page === 'market-prices' ? 'active' : ''?>">
            <i class="fas fa-chart-line" style="color:#52B788"></i> Market Prices
            <span class="badge-side" style="background:#52B788;color:#fff"><?=$marketPriceCount?></span>
        </a>
        <a href="super_admin_dashboard.php?page=pending" class="<?=$page === 'pending' ? 'active' : ''?>"><i class="fas fa-clock"></i> Pending <span class="badge-side" id="sidebarPendingCount"><?=count($pendingPayments)+count($pendingProducts)?></span></a>
        <a href="super_admin_dashboard.php?page=disputes" class="<?=$page === 'disputes' ? 'active' : ''?>"><i class="fas fa-gavel"></i> Disputes <span class="badge-side" id="sidebarDisputesCount"><?=count($disputes)?></span></a>
        <a href="super_admin_dashboard.php?page=audit" class="<?=$page === 'audit' ? 'active' : ''?>"><i class="fas fa-history"></i> Audit Log</a>

        <div class="nav-section">Communication</div>
        <a href="super_admin_dashboard.php?page=articles" class="<?=$page === 'articles' ? 'active' : ''?>"><i class="fas fa-newspaper" style="color:#CE93D8"></i> Articles & Guides <span class="badge-side" style="background:#6A1B9A;color:#fff"><?=count($specialistArticles)?></span></a>
        <a href="super_admin_dashboard.php?page=admin-chat" class="<?=$page === 'admin-chat' ? 'active' : ''?>">
            <i class="fas fa-comments" style="color:#4CAF50"></i> Admin Messages
            <?php 
                $unreadMsgs = db_get_value("SELECT COUNT(*) FROM admin_messages WHERE receiver_id = ? AND is_read = 0", [$userId]) ?: 0;
                if($unreadMsgs > 0): 
            ?>
                <span class="badge-side" style="background:#4CAF50;color:#fff"><?=$unreadMsgs?></span>
            <?php endif; ?>
        </a>

            <a href="super_admin_dashboard.php?page=admin-tickets" class="<?=$page === 'admin-tickets' ? 'active' : ''?>">
            <i class="fas fa-ticket-alt" style="color:#FFD166"></i> Admin Tickets
            <?php 
                $pendingTickets = db_get_value("SELECT COUNT(*) FROM admin_tickets WHERE status = 'pending' AND (? = 'super_admin' OR admin_id = ?)", [$role, $userId]) ?: 0;
                if($pendingTickets > 0): 
            ?>
                <span class="badge-side" style="background:#FFD166;color:#1B4332"><?=$pendingTickets?></span>
            <?php endif; ?>
        </a>

        <div class="nav-section">Account Security</div>
        <a href="super_admin_dashboard.php?page=identity-changes" class="<?=$page === 'identity-changes' ? 'active' : ''?>">
            <i class="fas fa-user-shield" style="color:#FFD166"></i> Identity Changes 
            <?php if($pendingIdcCount > 0): ?><span class="badge-side" id="sidebarIdcCount" style="background:#FFD166;color:#1B4332"><?=$pendingIdcCount?></span><?php endif; ?>
        </a>
        <a href="super_admin_dashboard.php?page=kyc" class="<?=$page === 'kyc' ? 'active' : ''?>">
            <i class="fas fa-id-card" style="color:#2D6A4F"></i> KYC Verification
            <?php if($pendingKycCount > 0): ?><span class="badge-side" id="sidebarKycCount" style="background:#2D6A4F;color:#fff"><?=$pendingKycCount?></span><?php endif; ?>
        </a>

                <!-- Hide GDPR & System from County Admins -->
        <?php if ($role === 'super_admin'): ?>
            
            <div class="nav-section gdpr-section">Privacy & GDPR</div>
            <a href="super_admin_dashboard.php?page=account-deletion" class="<?=$page === 'account-deletion' ? 'active' : ''?>"><i class="fas fa-user-times"></i> Account Deletions <span class="badge-side"><?=count($accountDeletionRequests)?></span></a>
            <a href="super_admin_dashboard.php?page=data-deletion" class="<?=$page === 'data-deletion' ? 'active' : ''?>"><i class="fas fa-trash-alt"></i> Data Deletion <span class="badge-side"><?=count($deletionRequests)?></span></a>
            <a href="super_admin_dashboard.php?page=data-export" class="<?=$page === 'data-export' ? 'active' : ''?>"><i class="fas fa-file-export"></i> Data Export <span class="badge-side"><?=count($dataExports)?></span></a>
            <a href="super_admin_dashboard.php?page=cookie-consent" class="<?=$page === 'cookie-consent' ? 'active' : ''?>"><i class="fas fa-cookie-bite"></i> Cookie Consent</a>
            <a href="super_admin_dashboard.php?page=consent-records" class="<?=$page === 'consent-records' ? 'active' : ''?>"><i class="fas fa-file-signature"></i> Consent Records</a>
            <a href="super_admin_dashboard.php?page=breach-reports" class="<?=$page === 'breach-reports' ? 'active' : ''?>"><i class="fas fa-exclamation-triangle"></i> Breach Reports <span class="badge-side"><?=count($breaches)?></span></a>

            <div class="nav-section">System</div>
            <a href="super_admin_dashboard.php?page=settlement-history" class="<?=$page === 'settlement-history' ? 'active' : ''?>"><i class="fas fa-university" style="color:#52B788"></i> Settlement History</a>
            <a href="super_admin_dashboard.php?page=analytics" class="<?=$page === 'analytics' ? 'active' : ''?>"><i class="fas fa-chart-bar" style="color:#0077B6"></i> Analytics & Reports</a>
            <a href="super_admin_dashboard.php?page=policies" class="<?=$page === 'policies' ? 'active' : ''?>"><i class="fas fa-gavel" style="color:#CE93D8"></i> Policy Editor</a>
            <a href="super_admin_dashboard.php?page=settings" class="<?=$page === 'settings' ? 'active' : ''?>"><i class="fas fa-cog" style="color:#95B7A8"></i> System Settings</a>

        <?php endif; ?>
    </nav>
    <div class="sidebar-footer"><span style="color:rgba(255,255,255,.4);font-size:.7rem">SmartFarm v1.5</span></div>
</aside>

<div class="main-wrapper">
<header class="topbar">
    <div class="topbar-left">
        <button class="menu-toggle" onclick="toggleSidebar()" aria-label="Toggle Menu"><i class="fas fa-bars"></i></button>
        <div class="topbar-title">Admin Dashboard <small>— <?=date('l, F j, Y')?></small></div>
    </div>
    <div class="topbar-right">
        <span class="live-indicator"><span class="live-dot connected" id="liveDot"></span><span id="liveStatus">Live</span></span>
        <div style="position:relative">
            <button class="notif-btn" onclick="toggleNotifications(event)" aria-label="Notifications">
                <i class="fas fa-bell"></i>
                <?php if($unreadCount > 0):?><span class="notif-badge" id="notifBadge"><?=$unreadCount?></span><?php endif;?>
            </button>
            <div class="notif-dropdown" id="notifDropdown">
                <div class="notif-dropdown-header">
                    <h4><i class="fas fa-bell"></i> Notifications</h4>
                    <?php if($unreadCount > 0): ?><a href="#" class="mark-all-read" onclick="markAllRead(event)">Mark all as read</a><?php endif; ?>
                </div>
                <div class="notif-dropdown-body" id="notifDropdownBody">
                    <?php if(empty($notifications)): ?>
                        <div class="notif-dropdown-empty"><i class="fas fa-bell-slash"></i> No notifications</div>
                    <?php else: ?>
                        <?php foreach($notifications as $n): ?>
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
        <a href="super_admin_dashboard.php?logout=1" class="btn-logout-top"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </div>
</header>

<main class="content-area">
    <?php if($success):?><div class="msg msg-success" id="successMessage"><?=$success?></div><?php endif;?>
    <?php if($error):?><div class="msg msg-error"><?=$error?></div><?php endif;?>
    <?php renderPage($page, $csrf_token, $allUsers, $deletionRequests, $dataExports, $accountDeletionRequests, $cookieConsents, $cookieStats, $breaches, $userConsents, $consentStats, $broadcastHistory, $maintenanceMode, $maintenanceMessage, $marketPrices, $kycRequests, $topBuyers, $activeOrdersWithDN, $completedOrdersWithGRN); ?>
</main>

<footer class="footer"><p>&copy; <?=date('Y')?> <strong>SmartFarm Technologies</strong>. All rights reserved.</p></footer>
</div>

<!-- ============ MODALS ============ -->
<div id="rejectPaymentModal" class="modal"><div class="modal-content">
    <button class="modal-close" onclick="closeRejectPaymentModal()">✕</button>
    <h3><i class="fas fa-times-circle" style="color:var(--d)"></i> Reject Payment</h3>
    <p style="font-size:.8rem;color:var(--tm)">Reason for rejecting <strong id="rejectPaymentOrderId"></strong></p>
    <form method="POST">
        <input type="hidden" name="action" value="reject_payment"><input type="hidden" name="order_id" id="rejectPaymentOrderIdInput"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
        <div class="form-group"><label>Reason *</label><textarea name="reason" rows="4" required></textarea></div>
        <button type="submit" class="btn btn-danger" style="width:100%">Reject</button>
    </form>
</div></div>

<div id="rejectProductModal" class="modal"><div class="modal-content">
    <button class="modal-close" onclick="closeRejectProductModal()">✕</button>
    <h3><i class="fas fa-times-circle" style="color:var(--d)"></i> Reject Product</h3>
    <p style="font-size:.8rem;color:var(--tm)">Reason for rejecting <strong id="rejectProductName"></strong></p>
    <form method="POST">
        <input type="hidden" name="action" value="reject_product"><input type="hidden" name="product_id" id="rejectProductId"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
        <div class="form-group"><label>Reason *</label><textarea name="reason" rows="4" required></textarea></div>
        <button type="submit" class="btn btn-danger" style="width:100%">Reject</button>
    </form>
</div></div>

<div id="editProductModal" class="modal"><div class="modal-content">
    <button class="modal-close" onclick="closeEditProductModal()">✕</button>
    <h3><i class="fas fa-edit"></i> Edit Product</h3>
    <form method="POST">
        <input type="hidden" name="action" value="admin_edit_product"><input type="hidden" name="product_id" id="editProductId"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
        <div class="form-group"><label>Name *</label><input type="text" name="name" id="editProductName" required></div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
            <div class="form-group"><label>Price (KES) *</label><input type="number" name="price" id="editProductPrice" step="0.01" required></div>
            <div class="form-group"><label>Quantity *</label><input type="number" name="quantity" id="editProductQty" step="0.01" required></div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
            <div class="form-group"><label>Unit *</label><input type="text" name="unit" id="editProductUnit" required></div>
            <div class="form-group"><label>Category *</label><select name="category" id="editProductCategory"><option value="crops">🌾 Crops</option><option value="livestock">🐄 Livestock</option><option value="inputs">🧪 Inputs</option><option value="equipment">🚜 Equipment</option></select></div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
            <div class="form-group"><label>Negotiable</label><select name="negotiable" id="editProductNegotiable"><option value="1">✅ Yes</option><option value="0">❌ No</option></select></div>
            <div class="form-group"><label>Min Price</label><input type="number" name="min_price" id="editProductMinPrice" step="0.01"></div>
        </div>
        <div class="form-group"><label>Description</label><textarea name="description" id="editProductDesc" rows="2"></textarea></div>
        <button class="btn btn-warning" style="width:100%">Update</button>
    </form>
</div></div>

<div id="disputeDetailsModal" class="modal"><div class="modal-content">
    <button class="modal-close" onclick="closeDisputeDetailsModal()">✕</button>
    <h3><i class="fas fa-gavel" style="color:#EF5350"></i> Dispute Details</h3>
    <div style="margin-top:1rem">
        <p><strong>Order ID:</strong> <span id="disputeOrderIdDisplay"></span></p>
        <p><strong>Dispute Reason:</strong></p>
        <div style="background:#FFF8E1;padding:1rem;border-radius:8px;border-left:4px solid #FFD166;margin:.5rem 0"><span id="disputeReasonDisplay" style="white-space:pre-line"></span></div>
    </div>
</div></div>

<div id="countyModal" class="modal">
    <div class="modal-content">
        <button class="modal-close" onclick="document.getElementById('countyModal').style.display='none'">✕</button>
        <h3><i class="fas fa-map-marker-alt"></i> Transfer User County</h3>
        <p style="font-size:.8rem;color:var(--tm);margin:.5rem 0">User: <strong id="countyUserName"></strong></p>
        <form method="POST">
            <input type="hidden" name="action" value="update_user_county">
            <input type="hidden" name="user_id" id="countyUserId">
            <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
            <div class="form-group">
                <label>New County *</label>
                <select name="new_county" id="newCountySelect" required>
                    <option value="">Select County</option>
                    <option value="Nairobi">Nairobi</option>
                    <option value="Kiambu">Kiambu</option>
                    <option value="Nakuru">Nakuru</option>
                    <!-- Add all your counties here -->
                </select>
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%">Update County</button>
        </form>
    </div>
</div>

<div id="ticketModal" class="modal">
    <div class="modal-content">
        <button class="modal-close" onclick="document.getElementById('ticketModal').style.display='none'">✕</button>
        <h3 id="ticketModalTitle"><i class="fas fa-ticket-alt"></i> Request Action</h3>
        <p style="font-size:.85rem;color:var(--tm);margin:.5rem 0">Target User: <strong id="ticketUserName"></strong></p>
        <form method="POST">
            <input type="hidden" name="action" value="create_admin_ticket">
            <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
            <input type="hidden" name="user_id" id="ticketUserId">
            <input type="hidden" name="request_type" id="ticketType">
            
            <div class="form-group">
                <label>Reason for Request *</label>
                <textarea name="reason" rows="3" required placeholder="Explain why this action is needed..."></textarea>
            </div>
            <button type="submit" class="btn btn-warning" style="width:100%">Submit Ticket to Super Admin</button>
        </form>
    </div>
</div>

<script>
let lastCheckTime = '<?=date('Y-m-d H:i:s')?>';
let pollingInterval = null;
let isPolling = false;

function startRealTimePolling() {
    if (pollingInterval) return;
    <?php if($isLoggedIn): ?>pollingInterval = setInterval(function() { checkForUpdates(); }, 8000);<?php endif; ?>
}
function checkForUpdates() {
    if (isPolling) return;
    isPolling = true;
    <?php if($isLoggedIn): ?>
    fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:'action=get_latest_updates&last_check=' + encodeURIComponent(lastCheckTime) + '&csrf_token=<?=$csrf_token?>'})
    .then(function(response) { if (!response.ok) throw new Error('Network response was not ok'); return response.json(); })
    .then(function(data) {
        if (data.success) {
            lastCheckTime = data.timestamp;
            if (data.notifications && data.notifications.length > 0) data.notifications.forEach(function(n) { showToast(n.title, n.message); addNotificationToDropdown(n); });
            if (data.orders && data.orders.length > 0) data.orders.forEach(function(o) { showToast('🛒 New Order Pending', 'Order #' + o.order_id + ' from ' + o.buyer_name); addPendingPayment(o); });
            if (data.disputes && data.disputes.length > 0) data.disputes.forEach(function(d) { showToast('🔴 New Dispute Reported', 'Order #' + d.order_id); addDispute(d); });
            if (data.products && data.products.length > 0) data.products.forEach(function(p) { showToast('📦 New Product Pending', p.name); addPendingProduct(p); });
            if (data.users && data.users.length > 0) data.users.forEach(function(u) { showToast('👤 New User Registered', u.name + ' (' + u.email + ')'); });
            if (data.identity_changes && data.identity_changes.length > 0) data.identity_changes.forEach(function(c) { showToast('🛡️ New Identity Change', 'User #' + c.user_id + ' requested a ' + c.field_name + ' change'); });
            if (data.kyc_requests && data.kyc_requests.length > 0) data.kyc_requests.forEach(function(k) { showToast('🪪 New KYC Request', 'User ' + k.user_name + ' submitted documents'); });
            if (data.driver_messages && data.driver_messages.length > 0) data.driver_messages.forEach(function(m) { showToast('🚚 Driver Message', m.driver_name + ': ' + (m.message || '').substring(0,80)); });
            if (data.cancel_requests && data.cancel_requests.length > 0) {
                data.cancel_requests.forEach(function(c) {
                    showToast('⚠️ Driver Cancel Request', 'Order #' + c.order_num + ' — driver requested cancellation');
                });
            }
            updateBadgeCounts(data.unread_count);
            updateSidebarCounts(data.pending_payments, data.pending_products, data.total_disputes);
            updateIdcSidebarBadge(data.pending_identity_changes || 0);
            updateKycSidebarBadge(data.pending_kyc || 0);
            updateCancelSidebarBadge(data.pending_cancel_requests || 0);
            updatePendingRoleBadge(data.pending_role_count || 0);
            if (data.pending_role_users && data.pending_role_users.length > 0) {
                data.pending_role_users.forEach(function(u) {
                    showToast('👤 User Needs Role', u.name + ' (' + u.email + ') signed up — assign a role.');
                });
            }
        }
        isPolling = false;
    }).catch(function() { isPolling = false; });
    <?php else: ?>isPolling = false;<?php endif; ?>
}
function updateIdcSidebarBadge(count) {
    const link = document.querySelector('a[href*="page=identity-changes"]'); if (!link) return;
    let badge = document.getElementById('sidebarIdcCount');
    if (count > 0) {
        if (!badge) { badge = document.createElement('span'); badge.id = 'sidebarIdcCount'; badge.className = 'badge-side'; badge.style.background = '#FFD166'; badge.style.color = '#1B4332'; link.appendChild(badge); }
        badge.textContent = count; badge.style.display = 'inline-flex';
    } else if (badge) badge.style.display = 'none';
}
function updateKycSidebarBadge(count) {
    const link = document.querySelector('a[href*="page=kyc"]'); if (!link) return;
    let badge = document.getElementById('sidebarKycCount');
    if (count > 0) {
        if (!badge) { badge = document.createElement('span'); badge.id = 'sidebarKycCount'; badge.className = 'badge-side'; badge.style.background = '#2D6A4F'; badge.style.color = '#fff'; link.appendChild(badge); }
        badge.textContent = count; badge.style.display = 'inline-flex';
    } else if (badge) badge.style.display = 'none';
}
function updateCancelSidebarBadge(count) {
    const link = document.querySelector('a[href*="page=deliveries"]'); if (!link) return;
    let badge = document.getElementById('sidebarCancelCount');
    if (count > 0) {
        if (!badge) { badge = document.createElement('span'); badge.id = 'sidebarCancelCount'; badge.className = 'badge-side'; badge.style.background = '#E5484D'; badge.style.color = '#fff'; link.appendChild(badge); }
        badge.textContent = count; badge.style.display = 'inline-flex';
    } else if (badge) badge.style.display = 'none';
}
function updatePendingRoleBadge(count) {
    const link = document.querySelector('a[href*="page=users#pending-role"]');
    let sb = document.getElementById('sidebarPendingRoleCount');
    if (link) {
        if (count > 0) {
            if (!sb) {
                sb = document.createElement('span');
                sb.id = 'sidebarPendingRoleCount';
                sb.className = 'badge-side';
                sb.style.background = '#FFD166';
                sb.style.color = '#1B4332';
                link.appendChild(sb);
            }
            sb.textContent = count;
            sb.style.display = 'inline-flex';
        } else if (sb) {
            sb.style.display = 'none';
        }
    }
    const cardBadge = document.getElementById('pendingRoleCountBadge');
    if (cardBadge) cardBadge.textContent = count;
}
function showToast(title, message) {
    const toast = document.getElementById('toastNotification');
    if (!toast) return;
    document.getElementById('toastTitle').textContent = title;
    document.getElementById('toastMsg').textContent = message;
    toast.style.display = 'block';
    clearTimeout(toast._hideTimeout);
    toast._hideTimeout = setTimeout(function() { toast.style.display = 'none'; }, 5000);
}
function closeToast() { const t = document.getElementById('toastNotification'); if (t) { t.style.display = 'none'; clearTimeout(t._hideTimeout); } }
function escapeHtml(text) { if (!text) return ''; const div = document.createElement('div'); div.textContent = text; return div.innerHTML; }
function formatDate(dateString) { if (!dateString) return ''; const d = new Date(dateString); return d.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'}) + ' ' + d.toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit'}); }
function getStatusLabel(s){const l={pending_payment:'⏳ Pending Payment',payment_held:'🔒 In Escrow',confirmed:'✅ Verified',dispatched:'🚚 In Transit',completed:'💰 Complete',refund_requested:'🔴 Disputed',refunded:'↩️ Refunded'};return l[s]||s;}
function getStatusClass(s){const c={pending_payment:'warning',payment_held:'warning',confirmed:'info',dispatched:'info',completed:'success',refund_requested:'danger',refunded:'danger'};return c[s]||'warning';}
function addNotificationToDropdown(notification) {
    const body = document.getElementById('notifDropdownBody'); if (!body) return;
    const empty = body.querySelector('.notif-dropdown-empty'); if (empty) empty.remove();
    const item = document.createElement('div');
    item.className = 'notif-dropdown-item unread'; item.dataset.id = notification.id;
    item.onclick = function() { markNotificationRead(notification.id); };
    item.innerHTML = '<div class="notif-title">' + escapeHtml(notification.title) + '</div><div class="notif-message">' + escapeHtml(notification.message).replace(/\n/g, '<br>') + '</div><span class="notif-time">' + formatDate(notification.created_at) + '</span>';
    body.insertBefore(item, body.firstChild);
}
function addPendingPayment(order) {
    const tbody = document.getElementById('pendingPaymentsBody'); if (!tbody) return;
    if (tbody.querySelector('[data-order-id="' + order.id + '"]')) return;
    const row = document.createElement('tr');
    row.className = 'pending-payment-item new-row'; row.dataset.orderId = order.id;
    row.innerHTML = '<td><strong>' + escapeHtml(order.order_id) + '</strong></td><td>' + escapeHtml(order.buyer_name) + '</td><td>' + escapeHtml(order.product_name) + '</td><td>KES ' + Number(order.total_amount).toLocaleString() + '</td><td><div class="admin-actions"><form method="POST" style="display:inline"><input type="hidden" name="action" value="verify_payment"><input type="hidden" name="order_id" value="' + order.id + '"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-admin-verify btn-sm"><i class="fas fa-check"></i></button></form><button class="btn btn-admin-reject btn-sm" onclick="showRejectPaymentModal(' + order.id + ',\'' + escapeHtml(order.order_id) + '\')"><i class="fas fa-times"></i></button></div></td>';
    tbody.insertBefore(row, tbody.firstChild);
    updatePendingCount();
}
function addPendingProduct(product) {
    const tbody = document.getElementById('pendingProductsBody'); if (!tbody) return;
    if (tbody.querySelector('[data-product-id="' + product.id + '"]')) return;
    const row = document.createElement('tr');
    row.className = 'pending-product-item new-row'; row.dataset.productId = product.id;
    row.innerHTML = '<td><strong>' + escapeHtml(product.name) + '</strong></td><td>' + escapeHtml(product.seller_name) + '</td><td>KES ' + Number(product.price).toLocaleString() + '</td><td><div class="admin-actions"><form method="POST" style="display:inline"><input type="hidden" name="action" value="verify_product"><input type="hidden" name="product_id" value="' + product.id + '"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-admin-verify btn-sm"><i class="fas fa-check"></i></button></form><button class="btn btn-admin-reject btn-sm" onclick="showRejectProductModal(' + product.id + ',\'' + escapeHtml(product.name) + '\')"><i class="fas fa-times"></i></button></div></td>';
    tbody.insertBefore(row, tbody.firstChild);
    updatePendingCount();
}
function addDispute(dispute) {
    const tbody = document.getElementById('disputesBody'); if (!tbody) return;
    if (tbody.querySelector('[data-order-id="' + dispute.id + '"]')) return;
    const reason = dispute.dispute_reason || 'No reason provided';
    const row = document.createElement('tr');
    row.className = 'dispute-item new-row'; row.dataset.orderId = dispute.id;
    row.innerHTML = '<td><strong>' + escapeHtml(dispute.order_id) + '</strong></td><td>' + escapeHtml(dispute.buyer_name) + '</td><td>' + escapeHtml(dispute.product_name) + '</td><td>KES ' + Number(dispute.total_amount).toLocaleString() + '</td><td><small style="color:#d32f2f">' + escapeHtml(reason.substring(0, 40)) + '...</small></td><td><div class="admin-actions"><form method="POST" style="display:inline" onsubmit="return confirm(\'Refund?\')"><input type="hidden" name="action" value="resolve_dispute"><input type="hidden" name="order_id" value="' + dispute.id + '"><input type="hidden" name="resolution" value="refund"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-warning btn-sm">Refund</button></form><form method="POST" style="display:inline" onsubmit="return confirm(\'Release?\')"><input type="hidden" name="action" value="resolve_dispute"><input type="hidden" name="order_id" value="' + dispute.id + '"><input type="hidden" name="resolution" value="release"><input type="hidden" name="csrf_token" value="<?=$csrf_token?>"><button class="btn btn-success btn-sm">Release</button></form></div></td>';
    tbody.insertBefore(row, tbody.firstChild);
    updateDisputeCount();
}
function updatePendingCount() {
    const pp = document.querySelectorAll('#pendingPaymentsBody tr').length;
    const pr = document.querySelectorAll('#pendingProductsBody tr').length;
    const b1 = document.getElementById('pendingPaymentsCount'); if (b1) b1.textContent = pp;
    const b2 = document.getElementById('pendingProductsCount'); if (b2) b2.textContent = pr;
    const sb = document.getElementById('sidebarPendingCount'); if (sb) sb.textContent = pp + pr;
}
function updateDisputeCount() {
    const count = document.querySelectorAll('#disputesBody tr').length;
    const badge = document.getElementById('disputesCount'); if (badge) badge.textContent = count;
    const sb = document.getElementById('sidebarDisputesCount'); if (sb) sb.textContent = count;
}
function updateBadgeCounts(unreadCount) {
    const badge = document.getElementById('notifBadge');
    if (badge) { badge.style.display = unreadCount > 0 ? 'flex' : 'none'; if (unreadCount > 0) badge.textContent = unreadCount; }
}
function updateSidebarCounts(pendingPayments, pendingProducts, disputes) {
    const sb1 = document.getElementById('sidebarPendingCount'); if (sb1) sb1.textContent = (pendingPayments || 0) + (pendingProducts || 0);
    const sb2 = document.getElementById('sidebarDisputesCount'); if (sb2) sb2.textContent = disputes || 0;
}

const INACTIVITY_TIMEOUT = 180;
let inactivityTimer = null;
function logoutDueToInactivity() {
    if (inactivityTimer) clearTimeout(inactivityTimer);
    if (pollingInterval) clearInterval(pollingInterval);
    window.location.href = 'login.php?msg=' + encodeURIComponent('Session expired due to inactivity.');
}
function resetInactivityTimer() { if (inactivityTimer) clearTimeout(inactivityTimer); inactivityTimer = setTimeout(logoutDueToInactivity, INACTIVITY_TIMEOUT * 1000); }
<?php if($isLoggedIn): ?>
['mousemove','mousedown','click','keypress','scroll','touchstart','touchmove','focus'].forEach(function(evt) { document.addEventListener(evt, resetInactivityTimer, {passive:true}); });
document.addEventListener('visibilitychange', function() { if (!document.hidden) resetInactivityTimer(); });
resetInactivityTimer();
<?php endif; ?>

function toggleSidebar() { document.getElementById('sidebar').classList.toggle('open'); }
document.addEventListener('click', function(e) {
    const sidebar = document.getElementById('sidebar'); const toggle = document.querySelector('.menu-toggle');
    if (window.innerWidth <= 992 && !sidebar.contains(e.target) && !toggle?.contains(e.target)) sidebar.classList.remove('open');
});
function toggleNotifications(e){ if(e) e.stopPropagation(); document.getElementById('notifDropdown').classList.toggle('show'); }
function markNotificationRead(id){
    fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=mark_read&notif_id='+id+'&csrf_token=<?=$csrf_token?>'})
    .then(function() { const item = document.querySelector('.notif-dropdown-item[data-id="' + id + '"]'); if (item) item.classList.remove('unread'); updateBadgeCountFromServer(); });
}
function markAllRead(e){
    if(e) e.preventDefault();
    fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:'action=mark_all_read&csrf_token=<?=$csrf_token?>'})
    .then(function(r) { return r.json(); }).then(function(d) {
        if(d.success) { document.querySelectorAll('.notif-dropdown-item').forEach(function(i) { i.classList.remove('unread'); }); const ma = document.querySelector('.mark-all-read'); if (ma) ma.style.display = 'none'; updateBadgeCountFromServer(); }
    });
}
function updateBadgeCountFromServer(){
    fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=get_notifications&csrf_token=<?=$csrf_token?>'})
    .then(function(r) { return r.json(); }).then(function(d) { updateBadgeCounts(d.unread_count || 0); });
}
document.addEventListener('click', function(e){
    const d = document.getElementById('notifDropdown'); const b = document.querySelector('.notif-btn');
    if(d && !d.contains(e.target) && !b?.contains(e.target)) d.classList.remove('show');
});
function showRejectPaymentModal(id, ref){ document.getElementById('rejectPaymentOrderIdInput').value = id; document.getElementById('rejectPaymentOrderId').textContent = ref; document.getElementById('rejectPaymentModal').style.display = 'flex'; }
function closeRejectPaymentModal(){ document.getElementById('rejectPaymentModal').style.display = 'none'; }
function showRejectProductModal(id, name){ document.getElementById('rejectProductId').value = id; document.getElementById('rejectProductName').textContent = name; document.getElementById('rejectProductModal').style.display = 'flex'; }
function closeRejectProductModal(){ document.getElementById('rejectProductModal').style.display = 'none'; }
function viewDisputeDetails(orderId, reason, orderRef) { document.getElementById('disputeOrderIdDisplay').textContent = orderRef || orderId; document.getElementById('disputeReasonDisplay').textContent = reason; document.getElementById('disputeDetailsModal').style.display = 'flex'; }
function closeDisputeDetailsModal(){ document.getElementById('disputeDetailsModal').style.display = 'none'; }
function editProduct(id,n,p,q,u,c,d,neg,min){
    document.getElementById('editProductId').value = id; document.getElementById('editProductName').value = n;
    document.getElementById('editProductPrice').value = p; document.getElementById('editProductQty').value = q;
    document.getElementById('editProductUnit').value = u; document.getElementById('editProductCategory').value = c;
    document.getElementById('editProductDesc').value = d || ''; document.getElementById('editProductNegotiable').value = neg ? 1 : 0;
    document.getElementById('editProductMinPrice').value = min || ''; document.getElementById('editProductModal').style.display = 'flex';
}
function closeEditProductModal(){ document.getElementById('editProductModal').style.display = 'none'; }

document.addEventListener('keydown', function(e){ if(e.key === 'Escape') document.querySelectorAll('.modal').forEach(function(m){ m.style.display = 'none'; }); });
window.onclick = function(e){ if(e.target.classList.contains('modal')) e.target.style.display = 'none'; };
document.addEventListener('DOMContentLoaded', function() { startRealTimePolling(); });

function requestSuperAdminAction(userId, userName, requestType) {
    // We use a custom modal instead of prompt() for professionalism
    document.getElementById('ticketUserId').value = userId;
    document.getElementById('ticketUserName').textContent = userName;
    document.getElementById('ticketType').value = requestType;
    
    // Dynamic title based on request
    const titles = {
        'data_export': 'Request Data Export',
        'account_deletion': 'Request Account Deletion',
        'kyc_approval': 'Request KYC Approval'
    };
    document.getElementById('ticketModalTitle').textContent = titles[requestType] || 'Request Super Admin Action';
    
    document.getElementById('ticketModal').style.display = 'flex';
}

function changeUserCounty(id, currentCounty, name) {
    document.getElementById('countyUserId').value = id;
    document.getElementById('countyUserName').textContent = name;
    document.getElementById('newCountySelect').value = currentCounty;
    document.getElementById('countyModal').style.display = 'flex';
}

function showRejectDeletionModal(id) { 
    document.getElementById('rejectDeletionRequestId').value = id; 
    document.getElementById('rejectDeletionModal').style.display = 'flex'; 
}

</script>
</body>
</html>