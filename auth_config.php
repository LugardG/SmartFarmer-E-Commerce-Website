<?php
// auth_config.php - Unified Authentication Configuration
// Save this file in your root directory

// Prevent duplicate session starts
if (session_status() === PHP_SESSION_NONE) {
    session_name('SMARTFARMER_SESSION');
    session_set_cookie_params([
        'lifetime' => 7200,
        'path' => '/',
        'secure' => false,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

// Initialize cart
if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

/**
 * Check if user is logged in - works with multiple session formats
 */
function isLoggedIn() {
    // Check index.php style session
    if (isset($_SESSION['user']) && !empty($_SESSION['user']['id'])) {
        return true;
    }
    // Check dashboard.php style session
    if (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
        return true;
    }
    return false;
}

/**
 * Get current user data - works with multiple session formats
 */
function getCurrentUser() {
    // Return index.php style session if available
    if (isset($_SESSION['user']) && !empty($_SESSION['user']['id'])) {
        return $_SESSION['user'];
    }
    // Return dashboard.php style session if available
    if (isset($_SESSION['user_id'])) {
        return [
            'id' => $_SESSION['user_id'],
            'name' => $_SESSION['user_name'] ?? '',
            'email' => $_SESSION['user_email'] ?? '',
            'role' => $_SESSION['user_role'] ?? 'buyer',
            'location' => $_SESSION['user_location'] ?? 'Nairobi',
            'phone' => $_SESSION['user_phone'] ?? ''
        ];
    }
    return null;
}

/**
 * Require login - redirect to login.php if not logged in
 */
function requireLogin($redirectPage = 'login.php') {
    if (!isLoggedIn()) {
        header('Location: ' . $redirectPage);
        exit;
    }
}

/**
 * Login user - sets ALL session formats for maximum compatibility
 */
function loginUser($userData) {
    // Format 1: index.php style
    $_SESSION['user'] = [
        'id' => $userData['id'],
        'name' => $userData['name'],
        'email' => $userData['email'] ?? '',
        'role' => $userData['role'],
        'location' => $userData['location'] ?? 'Nairobi',
        'phone' => $userData['phone'] ?? ''
    ];
    
    // Format 2: dashboard.php style (for backward compatibility)
    $_SESSION['user_id'] = $userData['id'];
    $_SESSION['user_name'] = $userData['name'];
    $_SESSION['user_email'] = $userData['email'] ?? '';
    $_SESSION['user_role'] = $userData['role'];
    $_SESSION['user_location'] = $userData['location'] ?? 'Nairobi';
    $_SESSION['user_phone'] = $userData['phone'] ?? '';
    $_SESSION['user_verified'] = $userData['is_verified'] ?? 0;
    
    $_SESSION['login_time'] = time();
    return true;
}

/**
 * Logout user - completely destroy session
 */
function logoutUser() {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();
}

/**
 * Redirect based on role
 */
function redirectByRole($role) {
    header('Location: dashboard.php');
    exit;
}