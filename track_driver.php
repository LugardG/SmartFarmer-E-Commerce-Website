<?php
// track_driver.php — Live driver position + ETA + fuel estimate for buyer/seller
session_name('SMARTFARMER_SESSION');
session_start();
require_once 'db.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!isset($_SESSION['user']) && !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

$userId  = $_SESSION['user']['id'] ?? $_SESSION['user_id'];
$orderId = (int)($_GET['order_id'] ?? 0);

if (!$orderId) { echo json_encode(['error' => 'Missing order_id']); exit; }

// ============ LOCAL HELPERS (so this file is self-contained) ============
function _haversineKm($lat1, $lng1, $lat2, $lng2) {
    if (!$lat1 || !$lng1 || !$lat2 || !$lng2) return 0;
    $R = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat/2)**2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2)**2;
    return round($R * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
}
function _estimateEta($km, $speed = 30) {
    if ($km <= 0) return 0;
    if ($speed < 5) $speed = 25;
    return (int)ceil(($km / $speed) * 60);
}
function _vehicleSpecs($type) {
    $s = [
        'motorcycle' => ['kmpl'=>45.0, 'label'=>'Motorcycle'],
        'tuk_tuk'    => ['kmpl'=>30.0, 'label'=>'Tuk-tuk'],
        'car'        => ['kmpl'=>15.0, 'label'=>'Car'],
        'pickup'     => ['kmpl'=>10.0, 'label'=>'Pickup'],
        'van'        => ['kmpl'=>12.0, 'label'=>'Van'],
        'truck'      => ['kmpl'=>5.5,  'label'=>'Truck'],
        'bicycle'    => ['kmpl'=>9999, 'label'=>'Bicycle'],
    ];
    return $s[$type] ?? $s['motorcycle'];
}
function _fuelEstimate($driver, $distanceKm) {
    $vType = $driver['vehicle_type'] ?? 'van';
    $spec  = _vehicleSpecs($vType);
    $kmpl  = (float)($driver['fuel_consumption_kmpl'] ?? $spec['kmpl']);
    if ($kmpl <= 0) $kmpl = $spec['kmpl'];
    $fuelP = (float)($driver['fuel_price_per_litre'] ?? 185.00);
    $litres = $distanceKm > 0 ? ($distanceKm / $kmpl) : 0;
    return [
        'litres'    => round($litres, 3),
        'cost_kes'  => round($litres * $fuelP, 2),
        'vehicle'   => $spec['label'],
        'kmpl'      => $kmpl,
    ];
}

// ============ LOOKUP ORDER ============
$order = db_get_row("
    SELECT o.*,
           da.id AS assignment_id, da.driver_id, da.status AS assignment_status,
           d.current_lat AS driver_lat, d.current_lng AS driver_lng,
           d.last_location_update, d.vehicle_type,
           d.fuel_consumption_kmpl, d.fuel_price_per_litre,
           d.base_fee, d.fuel_rate_per_km,
           du.name AS driver_name, du.phone AS driver_phone
    FROM orders o
    LEFT JOIN delivery_assignments da
        ON da.order_id = o.id
        AND da.status IN ('accepted','en_route_pickup','at_pickup','picked_up','en_route_delivery')
    LEFT JOIN drivers d ON da.driver_id = d.id
    LEFT JOIN users  du ON d.user_id = du.id
    WHERE o.id = ? AND (o.buyer_id = ? OR o.seller_id = ?)
    LIMIT 1
", [$orderId, $userId, $userId]);

if (!$order) { echo json_encode(['error' => 'Order not found or access denied']); exit; }

if (!$order['driver_id']) {
    echo json_encode([
        'assigned' => false,
        'message'  => 'No driver assigned yet',
        'order_status' => $order['status'],
    ]);
    exit;
}

$isPickupPhase = in_array($order['assignment_status'],
    ['accepted','en_route_pickup','at_pickup','picked_up'], true);

$targetLat = $isPickupPhase ? ($order['pickup_lat']  ?? null) : ($order['dropoff_lat'] ?? null);
$targetLng = $isPickupPhase ? ($order['pickup_lng']  ?? null) : ($order['dropoff_lng'] ?? null);
$targetAddr = $isPickupPhase
    ? ($order['pickup_address']  ?? '')
    : ($order['dropoff_address'] ?? '');

$driverLat = (float)$order['driver_lat'];
$driverLng = (float)$order['driver_lng'];

$remainingKm = 0;
if ($driverLat && $driverLng && $targetLat && $targetLng) {
    $remainingKm = _haversineKm($driverLat, $driverLng, (float)$targetLat, (float)$targetLng);
}

// ============ AVG SPEED FROM RECENT LOGS ============
$avgSpeed = 30;
try {
    $recent = db_get_rows("
        SELECT lat, lng, recorded_at FROM driver_location_logs
        WHERE driver_id = ? ORDER BY id DESC LIMIT 8
    ", [$order['driver_id']]);

    if (count($recent) >= 2) {
        $newest = $recent[0];
        $oldest = $recent[count($recent) - 1];
        $d = _haversineKm((float)$oldest['lat'], (float)$oldest['lng'],
                          (float)$newest['lat'], (float)$newest['lng']);
        $t = strtotime($newest['recorded_at']) - strtotime($oldest['recorded_at']);
        if ($t > 5 && $d > 0) {
            $avgSpeed = max(10, min(80, ($d / ($t / 3600))));
        }
    }
} catch (Exception $e) {}

$eta = _estimateEta($remainingKm, $avgSpeed);

$fuelEstimate = _fuelEstimate([
    'vehicle_type'          => $order['vehicle_type'] ?? 'van',
    'fuel_consumption_kmpl' => $order['fuel_consumption_kmpl'] ?? null,
    'fuel_price_per_litre'  => $order['fuel_price_per_litre'] ?? null,
], $remainingKm);

$statusLabels = [
    'accepted'          => 'Driver accepted — heading to pickup',
    'en_route_pickup'   => 'Driver on the way to pickup',
    'at_pickup'         => 'Driver at pickup point',
    'picked_up'         => 'Product picked up — heading to you',
    'en_route_delivery' => 'Driver on the way to you',
    'delivered'         => 'Delivered',
];

echo json_encode([
    'assigned'  => true,
    'phase'     => $isPickupPhase ? 'to_pickup' : 'to_dropoff',
    'status'    => $order['assignment_status'],
    'status_label' => $statusLabels[$order['assignment_status']] ?? $order['assignment_status'],
    'order_status' => $order['status'],
    'driver' => [
        'name'         => $order['driver_name'] ?? 'Driver',
        'phone'        => $order['driver_phone'] ?? null,
        'lat'          => $driverLat,
        'lng'          => $driverLng,
        'last_update'  => $order['last_location_update'],
        'vehicle_type' => $order['vehicle_type'] ?? 'van',
        'vehicle_label'=> _vehicleSpecs($order['vehicle_type'] ?? 'van')['label'],
    ],
    'target' => [
        'lat'     => $targetLat ? (float)$targetLat : null,
        'lng'     => $targetLng ? (float)$targetLng : null,
        'address' => $targetAddr,
    ],
    'remaining_km'  => round($remainingKm, 2),
    'eta_minutes'   => $eta,
    'avg_speed_kmh' => round($avgSpeed, 1),
    'fuel_estimate' => $fuelEstimate,
    'timestamp'     => date('Y-m-d H:i:s'),
]);