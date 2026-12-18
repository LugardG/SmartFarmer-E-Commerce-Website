<?php
// search_ajax.php - Real-time product search endpoint
require_once 'db.php';

header('Content-Type: application/json');

$search = trim($_GET['q'] ?? '');
$category = $_GET['category'] ?? 'all';
$location = $_GET['location'] ?? 'all';

if (strlen($search) < 2) {
    echo json_encode([]);
    exit;
}

$sql = "SELECT p.id, p.name, p.price, p.quantity, p.unit, p.category, p.location, p.description, 
        u.name as seller_name, u.location as seller_location
        FROM products p 
        JOIN users u ON p.seller_id = u.id 
        WHERE p.is_available = 1 AND p.quantity > 0 
        AND (p.name LIKE ? OR p.description LIKE ? OR p.category LIKE ? OR u.name LIKE ?)";

$params = ["%$search%", "%$search%", "%$search%", "%$search%"];

if ($category !== 'all') {
    $sql .= " AND p.category = ?";
    $params[] = $category;
}

if ($location !== 'all') {
    $sql .= " AND (p.location = ? OR u.location = ?)";
    $params[] = $location;
    $params[] = $location;
}

$sql .= " ORDER BY p.created_at DESC LIMIT 15";

$results = db_get_rows($sql, $params);

// Add service fee and format for display
foreach ($results as &$product) {
    $product['service_fee'] = getServiceFee($product['price']);
    $product['total_with_fee'] = $product['price'] + $product['service_fee'];
    $product['formatted_price'] = 'KES ' . number_format($product['price'], 0);
    $product['formatted_total'] = 'KES ' . number_format($product['total_with_fee'], 0);
    $product['payment_methods'] = $product['payment_methods'] ?? 'mpesa,bank';
}

function getServiceFee($amount) {
    $fees = [[0,999,97],[1000,9999,185],[10000,19999,360],[20000,29999,712],[30000,39999,1412],[40000,49999,2746],[50000,59999,4800],[60000,69999,5600],[70000,79999,7970],[80000,89999,9986],[90000,99999,12659],[100000,124999,15850],[125000,149999,18010],[150000,199999,20063],[200000,274999,22948],[275000,349999,25070],[350000,499999,27289],[500000,749999,29399],[750000,999999,32021],[1000000,4999999,33329],[5000000,19999999,35698],[20000000,99999999,38030],[100000000,PHP_INT_MAX,41000]];
    foreach($fees as $f) if($amount>=$f[0]&&$amount<=$f[1]) return $f[2];
    return 41000;
}

echo json_encode(array_values($results));