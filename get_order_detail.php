<?php
// get_order_detail.php — Returns JSON with full order details + timeline.
// Used by the Order Detail Modal in super_admin_dashboard.php.

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

require_once 'db.php';

// ============ AUTHENTICATION GUARD ============
$isLoggedIn = (isset($_SESSION['user']) || isset($_SESSION['user_id']));
if (!$isLoggedIn) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Authentication required.']);
    exit;
}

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
    echo json_encode(['error' => 'Access denied.']);
    exit;
}

// ============ INPUT VALIDATION ============
$orderId = $_GET['id'] ?? null;
if (!$orderId || !is_numeric($orderId)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid order ID.']);
    exit;
}

// ============ FETCH ORDER WITH JOINS ============
$order = db_get_row(
    "SELECT o.*, 
            u_b.name AS buyer_name, u_b.email AS buyer_email, u_b.phone AS buyer_phone,
            u_s.name AS seller_name, u_s.email AS seller_email, u_s.phone AS seller_phone
     FROM orders o
     LEFT JOIN users u_b ON o.buyer_id = u_b.id
     LEFT JOIN users u_s ON o.seller_id = u_s.id
     WHERE o.id = ?",
    [(int)$orderId]
);

if (!$order) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Order not found.']);
    exit;
}

// ============ FETCH DELIVERY ASSIGNMENT (if any) ============
$assignment = null;
try {
    $assignment = db_get_row(
        "SELECT da.*, u_d.name AS driver_name, u_d.phone AS driver_phone, 
                dr.vehicle_type, dr.vehicle_plate
         FROM delivery_assignments da
         LEFT JOIN drivers dr ON da.driver_id = dr.id
         LEFT JOIN users u_d ON dr.user_id = u_d.id
         WHERE da.order_id = ?
         ORDER BY da.id DESC LIMIT 1",
        [(int)$orderId]
    );
} catch (Exception $e) {
    // Silently fail — order may not have a driver yet
}

// ============ FETCH DELIVERY NOTES / GRNs ============
$deliveryNote = null;
$goodsReceivedNote = null;
try {
    if (!empty($order['delivery_note_id'])) {
        $deliveryNote = db_get_row("SELECT * FROM delivery_notes WHERE id = ?", [(int)$order['delivery_note_id']]);
    }
    if (!empty($order['receipt_note_id'])) {
        $goodsReceivedNote = db_get_row("SELECT * FROM goods_received_notes WHERE id = ?", [(int)$order['receipt_note_id']]);
    }
} catch (Exception $e) {}

// ============ BUILD TIMELINE ============
$timeline = [];

$timeline[] = [
    'date' => $order['ordered_at'] ? date('M d, Y g:i A', strtotime($order['ordered_at'])) : '—',
    'event' => '🛒 Order placed by ' . ($order['buyer_name'] ?: 'Buyer'),
    'icon' => 'cart',
];

if (!empty($order['payment_verified']) && $order['payment_verified'] == 1) {
    $timeline[] = [
        'date' => $order['ordered_at'] ? date('M d, Y g:i A', strtotime($order['ordered_at']) + 60) : '—',
        'event' => '✅ Payment verified — funds in escrow',
        'icon' => 'check',
    ];
}

if (!empty($assignment)) {
    $timeline[] = [
        'date' => $assignment['assigned_at'] ? date('M d, Y g:i A', strtotime($assignment['assigned_at'])) : '—',
        'event' => '🚚 Driver assigned: ' . ($assignment['driver_name'] ?: '—') . 
                   ($assignment['vehicle_plate'] ? ' (' . $assignment['vehicle_plate'] . ')' : ''),
        'icon' => 'truck',
    ];
    if (!empty($assignment['accepted_at'])) {
        $timeline[] = [
            'date' => date('M d, Y g:i A', strtotime($assignment['accepted_at'])),
            'event' => '✅ Driver accepted the delivery',
            'icon' => 'check',
        ];
    }
    if (!empty($assignment['pickup_at'])) {
        $timeline[] = [
            'date' => date('M d, Y g:i A', strtotime($assignment['pickup_at'])),
            'event' => '📦 Goods picked up from seller',
            'icon' => 'box',
        ];
    }
    if (!empty($assignment['delivered_at'])) {
        $timeline[] = [
            'date' => date('M d, Y g:i A', strtotime($assignment['delivered_at'])),
            'event' => '🏠 Goods delivered to buyer',
            'icon' => 'home',
        ];
    }
}

if ($deliveryNote) {
    $timeline[] = [
        'date' => !empty($deliveryNote['generated_at']) ? date('M d, Y g:i A', strtotime($deliveryNote['generated_at'])) : '—',
        'event' => '📄 Delivery Note generated (' . ($deliveryNote['note_number'] ?? '—') . ')',
        'icon' => 'file',
    ];
}

if ($goodsReceivedNote) {
    $timeline[] = [
        'date' => !empty($goodsReceivedNote['generated_at']) ? date('M d, Y g:i A', strtotime($goodsReceivedNote['generated_at'])) : '—',
        'event' => '✅ Goods Received Note generated (' . ($goodsReceivedNote['note_number'] ?? '—') . ')',
        'icon' => 'check-circle',
    ];
}

if (!empty($order['funds_released']) && $order['funds_released'] == 1) {
    $timeline[] = [
        'date' => !empty($order['completed_at']) ? date('M d, Y g:i A', strtotime($order['completed_at'])) : '—',
        'event' => '💰 Funds released to seller — order complete',
        'icon' => 'money',
    ];
}

if (!empty($order['dispute']) && $order['dispute'] == 1) {
    $timeline[] = [
        'date' => !empty($order['dispute_at']) ? date('M d, Y g:i A', strtotime($order['dispute_at'])) : '—',
        'event' => '🔴 Dispute opened: ' . ($order['dispute_reason'] ?? 'No reason provided'),
        'icon' => 'alert',
    ];
}

if (!empty($order['status']) && in_array($order['status'], ['refunded', 'completed'], true)) {
    if ($order['status'] === 'refunded') {
        $timeline[] = [
            'date' => !empty($order['dispute_resolved_at']) ? date('M d, Y g:i A', strtotime($order['dispute_resolved_at'])) : '—',
            'event' => '↩️ Order refunded to buyer (escrow only)',
            'icon' => 'undo',
        ];
    }
}

// Sort timeline by date ascending
usort($timeline, function($a, $b) {
    $ta = strtotime($a['date']) ?: 0;
    $tb = strtotime($b['date']) ?: 0;
    return $ta <=> $tb;
});

// ============ BUILD RESPONSE ============
$response = [
    'id' => (int)$order['id'],
    'order_id' => $order['order_id'] ?? '—',
    'status' => $order['status'] ?? 'unknown',
    'product_name' => $order['product_name'] ?? '—',
    'quantity' => $order['quantity'] ?? 0,
    'unit' => $order['unit'] ?? '',
    'subtotal' => (float)($order['subtotal'] ?? 0),
    'service_fee' => (float)($order['service_fee'] ?? 0),
    'total_amount' => (float)($order['total_amount'] ?? 0),
    'ordered_at' => $order['ordered_at'] ?? null,
    'completed_at' => $order['completed_at'] ?? null,
    'buyer_id' => (int)($order['buyer_id'] ?? 0),
    'buyer_name' => $order['buyer_name'] ?? '—',
    'buyer_email' => $order['buyer_email'] ?? '—',
    'buyer_phone' => $order['buyer_phone'] ?? '—',
    'seller_id' => (int)($order['seller_id'] ?? 0),
    'seller_name' => $order['seller_name'] ?? '—',
    'seller_email' => $order['seller_email'] ?? '—',
    'seller_phone' => $order['seller_phone'] ?? '—',
    'payment_method' => $order['payment_method'] ?? '—',
    'payment_status' => $order['payment_status'] ?? '—',
    'payment_verified' => (int)($order['payment_verified'] ?? 0),
    'funds_released' => (int)($order['funds_released'] ?? 0),
    'pickup_address' => $order['pickup_address'] ?? '—',
    'dropoff_address' => $order['dropoff_address'] ?? '—',
    'timeline' => $timeline,
];

// Attach driver info if assignment exists
if ($assignment) {
    $response['driver'] = [
        'name' => $assignment['driver_name'] ?? '—',
        'phone' => $assignment['driver_phone'] ?? '—',
        'vehicle_type' => $assignment['vehicle_type'] ?? '—',
        'vehicle_plate' => $assignment['vehicle_plate'] ?? '—',
        'status' => $assignment['status'] ?? '—',
        'planned_distance_km' => (float)($assignment['planned_distance_km'] ?? 0),
        'total_earnings' => (float)($assignment['total_earnings'] ?? 0),
    ];
}

// Attach notes if available
if ($deliveryNote) {
    $response['delivery_note'] = [
        'note_number' => $deliveryNote['note_number'] ?? '—',
        'generated_at' => $deliveryNote['generated_at'] ?? null,
    ];
}
if ($goodsReceivedNote) {
    $response['goods_received_note'] = [
        'note_number' => $goodsReceivedNote['note_number'] ?? '—',
        'generated_at' => $goodsReceivedNote['generated_at'] ?? null,
    ];
}

// ============ LOG ACCESS ============
try {
    $adminId = $_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0;
    db_insert('audit_logs', [
        'log_id' => 'LOG'.date('YmdHis').rand(100,999),
        'user_id' => (int)$adminId,
        'action' => 'order_detail_viewed',
        'target_user_id' => (int)($order['buyer_id'] ?? 0),
        'details' => "Admin viewed order #" . ($order['order_id'] ?? '—'),
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        'created_at' => date('Y-m-d H:i:s')
    ]);
} catch (Exception $e) {}

header('Content-Type: application/json');
echo json_encode($response);
exit;