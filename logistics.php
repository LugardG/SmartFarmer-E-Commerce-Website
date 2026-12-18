<?php
// logistics.php - Delivery Management
session_start();
require_once 'db.php';
requireLogin();

$user = getCurrentUser();

// Handle delivery assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['assign_driver']) && $user['role'] === 'admin') {
        db_insert('deliveries', [
            'order_id' => $_POST['order_id'],
            'driver_id' => $_POST['driver_id'],
            'status' => 'assigned',
            'pickup_location' => $_POST['pickup_location'],
            'delivery_location' => $_POST['delivery_location'],
            'estimated_delivery' => $_POST['estimated_delivery'],
            'created_at' => date('Y-m-d H:i:s')
        ]);
    }
    
    // Update delivery status (for drivers)
    if (isset($_POST['update_delivery']) && $user['role'] === 'driver') {
        $updates = ['status' => $_POST['status']];
        
        if ($_POST['status'] === 'delivered') {
            $updates['delivered_at'] = date('Y-m-d H:i:s');
            $updates['delivery_proof'] = $_POST['delivery_proof'] ?? '';
        }
        
        db_update('deliveries', $updates, 'id = ?', [$_POST['delivery_id']]);
    }
}

// Get deliveries
if ($user['role'] === 'driver') {
    $deliveries = db_get_rows("
        SELECT d.*, o.order_id as order_number, u.name as customer_name, u.phone as customer_phone 
        FROM deliveries d 
        JOIN orders o ON d.order_id = o.id 
        JOIN users u ON o.buyer_id = u.id 
        WHERE d.driver_id = ? 
        ORDER BY d.created_at DESC
    ", [$user['id']]);
} else {
    // For buyers and sellers
    $deliveries = db_get_rows("
        SELECT d.*, o.order_id as order_number, u.name as driver_name 
        FROM deliveries d 
        JOIN orders o ON d.order_id = o.id 
        LEFT JOIN users u ON d.driver_id = u.id 
        WHERE o.buyer_id = ? OR o.seller_id = ? 
        ORDER BY d.created_at DESC
    ", [$user['id'], $user['id']]);
}
?>