<?php
// maintenance_gate.php
// Guard for LOGGED-IN pages only. Do NOT include in: index.php, login.php,
// signup.php, maintenance.php, super_admin_dashboard.php, logout.php, or AJAX endpoints.

if (!function_exists('db_get_value')) {
    require_once __DIR__ . '/db.php';
}

try {
    $__mm = db_get_value("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
} catch (Exception $e) {
    $__mm = '0';
}

if ($__mm == '1') {
    $__role = $_SESSION['user']['role'] ?? $_SESSION['user_role'] ?? '';

    // Admins bypass everything
    if (!in_array($__role, ['admin', 'super_admin'], true)) {

        // AJAX requests get a JSON error instead of a redirect
        $__isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
                 && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

        if ($__isAjax) {
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'maintenance', 'message' => 'System under maintenance']);
            exit;
        }

        header('Location: maintenance.php');
        exit;
    }
}