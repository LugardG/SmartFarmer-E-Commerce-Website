<?php
// get_export.php - Retrieve and display data export
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

require_once 'db.php';

// ============ CHECK LOGIN STATUS ============
if (isset($_SESSION['user'])) {
    $userData = $_SESSION['user'];
    $role = $userData['role'] ?? 'guest';
    $userId = $userData['id'] ?? null;
    $userName = $userData['name'] ?? 'Admin';
} elseif (isset($_SESSION['user_id'])) {
    $userId = $_SESSION['user_id'];
    $role = $_SESSION['user_role'] ?? 'guest';
    $userName = $_SESSION['user_name'] ?? 'Admin';
} else {
    $role = 'guest';
    $userId = null;
    $userName = 'Guest';
}

// ============ CHECK IF USER IS ADMIN ============
if (!($role === 'admin' || $role === 'super_admin')) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unauthorized access']);
    exit;
}

// ============ GET EXPORT ID ============
$exportId = isset($_GET['id']) ? trim($_GET['id']) : null;

if (empty($exportId)) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Export ID is required']);
    exit;
}

// ============ FETCH EXPORT DATA ============
try {
    $export = db_get_row("SELECT e.*, u.name, u.email, u.phone, u.location, u.role, u.created_at as user_created_at
                         FROM data_exports e 
                         JOIN users u ON e.user_id = u.id 
                         WHERE e.export_id = ?", [$exportId]);
    
    if (!$export) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Export not found']);
        exit;
    }
    
    $data = json_decode($export['data'], true);
    
    if (!$data) {
        $data = ['raw_data' => $export['data']];
    }
    
    $response = [
        'export_info' => [
            'export_id' => $export['export_id'],
            'exported_at' => $export['exported_at'],
            'exported_by' => $userName,
            'format' => $export['format'] ?? 'json',
            'user_id' => $export['user_id'],
            'user_name' => $export['name'],
            'user_email' => $export['email'],
            'user_phone' => $export['phone'] ?? 'N/A',
            'user_location' => $export['location'] ?? 'N/A',
            'user_role' => $export['role'],
            'user_created_at' => $export['user_created_at']
        ]
    ];
    
    if (is_array($data)) {
        $response = array_merge($response, $data);
    } else {
        $response['data'] = $data;
    }
    
    header('Content-Type: application/json');
    echo json_encode($response, JSON_PRETTY_PRINT);
    
} catch (Exception $e) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Failed to load export data: ' . $e->getMessage()]);
}