<?php
// profile.php — Full profile management with locked identity + document upload
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
require_once 'db.php';
if (file_exists(__DIR__ . '/maintenance_gate.php')) {
    require_once __DIR__ . '/maintenance_gate.php';
}

// ============================================================
// INACTIVITY GUARD — 30 minutes (matches dashboard.php)
// ============================================================
$timeout = 240; // 4 minutes inactivity timeout
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout)) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?msg=' . urlencode('Session expired due to inactivity. Please login again.'));
    exit;
}
$_SESSION['last_activity'] = time();

// ============================================================
// SESSION SHAPE — accept whatever dashboard.php wrote
// ============================================================
if (!isset($_SESSION['user']['id']) && isset($_SESSION['user_id'])) {
    $legacyId  = (int)$_SESSION['user_id'];
    $legacyRow = db_get_row("SELECT id, name, role, location, phone, email FROM users WHERE id = ? AND is_active = 1", [$legacyId]);
    if ($legacyRow) {
        $_SESSION['user'] = $legacyRow;
    }
}

// ============================================================
// LOGIN REQUIRED
// ============================================================
if (!isset($_SESSION['user']['id'])) {
    header('Location: login.php?msg=' . urlencode('Please login to view your profile.'));
    exit;
}

// ============================================================
// FETCH FRESH USER FROM DB (so password_hash, created_at, verification_status, etc. are all present)
// ============================================================
$userId = (int)$_SESSION['user']['id'];

// Only include columns that actually exist, so missing columns don't blow up
$cols = [
    'id','user_id','name','role','location','phone','email','password_hash',
    'is_active','verification_status','created_at',
    'profile_image','bio','sub_county','ward','farm_size','years_experience',
    'farmer_category'
];
$select = [];
foreach ($cols as $c) {
    $select[] = "`$c`";
}
$user = db_get_row("SELECT " . implode(',', $select) . " FROM users WHERE id = ?", [$userId]);

if (!$user || (int)$user['is_active'] !== 1) {
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: login.php?msg=' . urlencode('Your account is no longer active.'));
    exit;
}

// Keep session user in sync with the canonical dashboard.php shape
$_SESSION['user'] = [
    'id'       => (int)$user['id'],
    'name'     => $user['name'],
    'role'     => $user['role'],
    'location' => $user['location'] ?? 'Nairobi',
    'phone'    => $user['phone'] ?? '',
    'email'    => $user['email'] ?? '',
];
unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['user_name'], $_SESSION['user_location'], $_SESSION['user_phone']);

// ============================================================
// Shims in case other code in this file calls the old helpers
// ============================================================
if (!function_exists('getCurrentUser')) {
    function getCurrentUser() {
        global $user;
        return $user;
    }
}

$message = '';
$error = '';

// ============ DRIVER CONTEXT ============
$isDriver = ($user['role'] === 'driver');
$driverData = null;
if ($isDriver) {
    // Auto-create driver row if missing (matches dashboard.php behaviour)
    $driverData = db_get_row("SELECT * FROM drivers WHERE user_id = ?", [$user['id']]);
    if (!$driverData) {
        try {
            db_insert('drivers', [
                'user_id' => $user['id'],
                'vehicle_type' => 'motorcycle',
                'is_available' => 1,
                'commission_rate' => 12.00,
                'fuel_rate_per_km' => 25.00,
                'base_fee' => 50.00,
                'created_at' => date('Y-m-d H:i:s')
            ]);
        } catch (Exception $e) {}
        $driverData = db_get_row("SELECT * FROM drivers WHERE user_id = ?", [$user['id']]);
    }

    // Ensure the newer driver columns exist (mirrors dashboard.php migrations)
    try {
        $dcols = db_get_rows("SHOW COLUMNS FROM drivers");
        $dcolNames = array_column($dcols, 'Field');
        $needed = [
            'vehicle_make'           => "VARCHAR(60) DEFAULT NULL",
            'vehicle_model'          => "VARCHAR(60) DEFAULT NULL",
            'vehicle_year'           => "INT DEFAULT NULL",
            'fuel_consumption_kmpl'  => "DECIMAL(5,2) DEFAULT 45.00",
            'fuel_price_per_litre'   => "DECIMAL(8,2) DEFAULT 185.00",
            'license_number'         => "VARCHAR(40) DEFAULT NULL",
            'rating'                 => "DECIMAL(3,2) DEFAULT 5.00",
            'rating_count'           => "INT DEFAULT 0",
            'total_trips'            => "INT DEFAULT 0",
            'current_lat'            => "DECIMAL(10,7) DEFAULT NULL",
            'current_lng'            => "DECIMAL(10,7) DEFAULT NULL",
            'last_location_update'   => "DATETIME DEFAULT NULL",
        ];
        foreach ($needed as $col => $spec) {
            if (!in_array($col, $dcolNames)) {
                try { db_query("ALTER TABLE drivers ADD COLUMN {$col} {$spec}"); } catch (Exception $e) {}
            }
        }
        $driverData = db_get_row("SELECT * FROM drivers WHERE user_id = ?", [$user['id']]);
    } catch (Exception $e) {}
}

// Vehicle fuel defaults — used for hints + fallbacks
function vfd($type) {
    $s = [
        'motorcycle' => ['kmpl'=>45.0, 'label'=>'Motorcycle (boda)'],
        'tuk_tuk'    => ['kmpl'=>30.0, 'label'=>'Tuk-tuk'],
        'car'        => ['kmpl'=>15.0, 'label'=>'Car / Saloon'],
        'pickup'     => ['kmpl'=>10.0, 'label'=>'Pickup truck'],
        'van'        => ['kmpl'=>12.0, 'label'=>'Van'],
        'truck'      => ['kmpl'=>5.5,  'label'=>'Lorry / Truck'],
        'bicycle'    => ['kmpl'=>9999, 'label'=>'Bicycle'],
    ];
    return $s[$type] ?? $s['motorcycle'];
}

// ============ CSRF ============
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf_token = $_SESSION['csrf_token'];
function verifyCSRFToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// ============ AUTO-CREATE / MIGRATE TABLES ============
try {
    db_query("CREATE TABLE IF NOT EXISTS identity_change_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        request_id VARCHAR(50) UNIQUE NOT NULL,
        user_id INT NOT NULL,
        field_name VARCHAR(20) NOT NULL,
        old_value VARCHAR(255),
        new_value VARCHAR(255) NOT NULL,
        reason TEXT NOT NULL,
        document_path VARCHAR(255) NULL,
        document_type VARCHAR(50) NULL,
        document_notes VARCHAR(500) NULL,
        status ENUM('pending','approved','rejected') DEFAULT 'pending',
        admin_notes TEXT,
        reviewed_by INT,
        reviewed_at DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user (user_id),
        INDEX idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Exception $e) {}

// Add document columns if missing
try {
    $cols = db_get_rows("SHOW COLUMNS FROM identity_change_requests");
    $colNames = array_column($cols, 'Field');
    if (!in_array('document_path', $colNames)) {
        db_query("ALTER TABLE identity_change_requests ADD COLUMN document_path VARCHAR(255) NULL AFTER reason");
    }
    if (!in_array('document_type', $colNames)) {
        db_query("ALTER TABLE identity_change_requests ADD COLUMN document_type VARCHAR(50) NULL AFTER document_path");
    }
    if (!in_array('document_notes', $colNames)) {
        db_query("ALTER TABLE identity_change_requests ADD COLUMN document_notes VARCHAR(500) NULL AFTER document_type");
    }
} catch (Exception $e) {}

// Ensure notifications table has action_url/category (optional migration)
try {
    $ncols = db_get_rows("SHOW COLUMNS FROM notifications");
    $ncolNames = array_column($ncols, 'Field');
    if (!in_array('action_url', $ncolNames)) {
        db_query("ALTER TABLE notifications ADD COLUMN action_url VARCHAR(255) NULL AFTER message");
    }
    if (!in_array('action_label', $ncolNames)) {
        db_query("ALTER TABLE notifications ADD COLUMN action_label VARCHAR(50) NULL AFTER action_url");
    }
    if (!in_array('category', $ncolNames)) {
        db_query("ALTER TABLE notifications ADD COLUMN category VARCHAR(30) NULL AFTER type");
    }
} catch (Exception $e) {}

// ============ HANDLE POST ============
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $error = "Security validation failed. Please try again.";
    } else {

        // ---------- UPDATE PROFILE ----------
        if (isset($_POST['update_profile'])) {
            $updateData = [];
            if (!empty($_POST['phone'])) $updateData['phone'] = preg_replace('/\D/', '', $_POST['phone']);
            if (!empty($_POST['location'])) $updateData['location'] = $_POST['location'];
            if (isset($_POST['sub_county'])) $updateData['sub_county'] = trim($_POST['sub_county']);
            if (isset($_POST['ward'])) $updateData['ward'] = trim($_POST['ward']);
            if (isset($_POST['bio'])) $updateData['bio'] = trim($_POST['bio']);
            if (!empty($_POST['farm_size'])) $updateData['farm_size'] = floatval($_POST['farm_size']);
            if (!empty($_POST['years_experience'])) $updateData['years_experience'] = (int)$_POST['years_experience'];

            if (!empty($_FILES['profile_image']['name'])) {
                $allowed = ['image/jpeg', 'image/png', 'image/webp'];
                $maxSize = 2 * 1024 * 1024;
                $file = $_FILES['profile_image'];
                if (!in_array($file['type'], $allowed)) {
                    $error = "Photo must be JPG, PNG, or WebP.";
                } elseif ($file['size'] > $maxSize) {
                    $error = "Photo must be under 2MB.";
                } else {
                    // Absolute path on disk — always use __DIR__ so it resolves to /SmartFarmer/uploads/profiles
                    $uploadDir = __DIR__ . '/uploads/profiles';
                    if (!is_dir($uploadDir)) {
                        if (!@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                            $error = "Server could not create the profile photos folder.";
                        }
                    }
                    if (!$error) {
                        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                            $error = "Invalid image extension.";
                        } else {
                            $filename     = 'PROFILE_' . $user['id'] . '_' . time() . '.' . $ext;
                            $absolutePath = $uploadDir . '/' . $filename;
                            $relativePath = 'uploads/profiles/' . $filename;   // no leading slash

                            if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
                                $error = "Failed to upload photo. Please try again.";
                                error_log("profile.php avatar upload failed: " . ($file['error'] ?? 'unknown') . " src={$file['tmp_name']} dst={$absolutePath}");
                            } else {
                                // Delete old avatar if it exists and is inside /uploads/profiles
                                if (!empty($user['profile_image'])) {
                                    $old = __DIR__ . '/' . ltrim($user['profile_image'], '/');
                                    $oldReal = realpath($old);
                                    $baseReal = realpath($uploadDir);
                                    if ($oldReal && $baseReal
                                        && strpos(str_replace('\\','/',$oldReal), str_replace('\\','/',$baseReal) . '/') === 0) {
                                        @unlink($oldReal);
                                    }
                                }
                                $updateData['profile_image'] = $relativePath;
                                @chmod($absolutePath, 0644);
                            }
                        }
                    }
                }
            }

            if (!$error && !empty($updateData)) {
                $result = db_update('users', $updateData, 'id = ?', [$user['id']]);
                if ($result !== false) {
                    $message = "Profile updated successfully!";
                    $user = getCurrentUser();
                    $_SESSION['user'] = $user;
                } else {
                    $error = "Failed to update profile.";
                }
            }
        }

        // ---------- CHANGE PASSWORD ----------
        if (isset($_POST['change_password'])) {
            $current = $_POST['current_password'] ?? '';
            $new = $_POST['new_password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';

            if (password_verify($current, $user['password_hash'])) {
                if ($new === $confirm && strlen($new) >= 6) {
                    $new_hash = password_hash($new, PASSWORD_DEFAULT);
                    db_update('users', ['password_hash' => $new_hash], 'id = ?', [$user['id']]);
                    $message = "Password changed successfully!";
                } else {
                    $error = "New password must be at least 6 characters and match confirmation.";
                }
            } else {
                $error = "Current password is incorrect.";
            }
        }
// ---------- UPDATE DRIVER PROFILE (vehicle + license) ----------
if (isset($_POST['update_driver']) && $isDriver && $driverData) {
    $updates = [
        'vehicle_type'          => $_POST['vehicle_type'] ?? 'motorcycle',
        'vehicle_plate'         => strtoupper(trim($_POST['vehicle_plate'] ?? '')),
        'vehicle_make'          => trim($_POST['vehicle_make'] ?? ''),
        'vehicle_model'         => trim($_POST['vehicle_model'] ?? ''),
        'vehicle_year'          => !empty($_POST['vehicle_year']) ? (int)$_POST['vehicle_year'] : null,
        'fuel_consumption_kmpl' => !empty($_POST['fuel_consumption_kmpl']) ? (float)$_POST['fuel_consumption_kmpl'] : null,
        'fuel_price_per_litre'  => !empty($_POST['fuel_price_per_litre']) ? (float)$_POST['fuel_price_per_litre'] : null,
        'license_number'        => trim($_POST['license_number'] ?? ''),
    ];

    // Driver can toggle their own availability
    if (isset($_POST['is_available'])) {
        $updates['is_available'] = ((int)$_POST['is_available']) ? 1 : 0;
    }

    // Light validation
    if ($updates['vehicle_year'] && ($updates['vehicle_year'] < 1980 || $updates['vehicle_year'] > (int)date('Y') + 1)) {
        $error = "Vehicle year looks invalid.";
    } elseif ($updates['fuel_consumption_kmpl'] !== null && $updates['fuel_consumption_kmpl'] <= 0) {
        $error = "Fuel consumption must be greater than 0.";
    } elseif ($updates['fuel_price_per_litre'] !== null && $updates['fuel_price_per_litre'] < 0) {
        $error = "Fuel price cannot be negative.";
    } else {
        $ok = db_update('drivers', $updates, 'id = ?', [$driverData['id']]);
        if ($ok !== false) {
            $message = "Vehicle profile updated successfully!";
            $driverData = db_get_row("SELECT * FROM drivers WHERE user_id = ?", [$user['id']]);

            // Audit
            try {
                db_insert('audit_logs', [
                    'log_id' => 'LOG' . date('YmdHis') . rand(100, 999),
                    'user_id' => $user['id'],
                    'action' => 'driver_profile_updated',
                    'entity_type' => 'driver',
                    'entity_id' => $driverData['id'],
                    'details' => "Driver updated vehicle profile: {$updates['vehicle_type']} {$updates['vehicle_plate']}",
                    'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                    'created_at' => date('Y-m-d H:i:s')
                ]);
            } catch (Exception $e) {}
        } else {
            $error = "Failed to update vehicle profile.";
        }
    }
}
        // ---------- REQUEST IDENTITY CHANGE (with document) ----------
        if (isset($_POST['request_identity_change'])) {
            $field = $_POST['field'] ?? '';
            $newValue = trim($_POST['new_value'] ?? '');
            $reason = trim($_POST['reason'] ?? '');
            $docType = trim($_POST['document_type'] ?? '');
            $docNotes = trim($_POST['document_notes'] ?? '');

            if (!in_array($field, ['name', 'email'], true)) {
                $error = "Invalid field.";
            } elseif (strlen($newValue) < 3) {
                $error = "New value is too short.";
            } elseif (strlen($reason) < 20) {
                $error = "Please provide a detailed reason (at least 20 characters).";
            } elseif ($field === 'email' && !filter_var($newValue, FILTER_VALIDATE_EMAIL)) {
                $error = "Please provide a valid email address.";
            } elseif (empty($docType)) {
                $error = "Please select a document type — proof is required for identity changes.";
            } elseif (empty($_FILES['identity_document']['name'])) {
                $error = "Please upload a supporting document. Admin cannot approve without proof.";
            } else {
                $allowed = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
                $maxSize = 5 * 1024 * 1024;
                $file = $_FILES['identity_document'];
                $uploadError = '';
                $dest = '';

                if (!in_array($file['type'], $allowed)) {
                    $uploadError = "Document must be JPG, PNG, WebP, or PDF.";
                } elseif ($file['size'] > $maxSize) {
                    $uploadError = "Document must be under 5MB.";
                } else {
                    // Absolute path on disk — always use __DIR__ so it resolves to /SmartFarmer/uploads/identity_docs
                    $uploadDir = __DIR__ . '/uploads/identity_docs';
                    if (!is_dir($uploadDir)) {
                        if (!@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                            $uploadError = "Server could not create the uploads folder. Contact support.";
                        }
                    }
                    if (!$uploadError) {
                        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
                            $uploadError = "Invalid file extension.";
                        } else {
                            $filename     = 'IDC_' . $user['id'] . '_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
                            $absolutePath = $uploadDir . '/' . $filename;

                            if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
                                $uploadError = "Failed to save document on server. Please try again.";
                                error_log("profile.php identity doc upload failed: " . ($file['error'] ?? 'unknown') . " src={$file['tmp_name']} dst={$absolutePath}");
                            } else {
                                // Relative path (no leading slash) — this is what gets stored in DB
                                $dest = 'uploads/identity_docs/' . $filename;
                                @chmod($absolutePath, 0644);
                            }
                        }
                    }
                }

                if ($uploadError) {
                    $error = $uploadError;
                } else {
                    $current = db_get_row("SELECT name, email FROM users WHERE id = ?", [$user['id']]);
                    $oldValue = $field === 'name' ? $current['name'] : $current['email'];
                    $requestId = 'IDC' . date('Ymd') . rand(1000, 9999);

                    db_insert('identity_change_requests', [
                        'request_id' => $requestId,
                        'user_id' => $user['id'],
                        'field_name' => $field,
                        'old_value' => $oldValue,
                        'new_value' => $newValue,
                        'reason' => $reason,
                        'document_path' => $dest,
                        'document_type' => $docType,
                        'document_notes' => $docNotes,
                        'status' => 'pending',
                        'created_at' => date('Y-m-d H:i:s')
                    ]);

                    // Notify admins
                    $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin','super_admin')");
                    foreach ($admins as $admin) {
                        try {
                            db_insert('notifications', [
                                'notification_id' => 'NOT' . date('Ymd') . rand(1000, 9999),
                                'user_id' => $admin['id'],
                                'type' => 'identity_change_request',
                                'category' => 'admin_action',
                                'title' => '🛡️ Identity Change Request (Action Required)',
                                'message' => "{$user['name']} requested to change their " . ucfirst($field) . ".\n\nOld: {$oldValue}\nNew: {$newValue}\n\nDocument: " . ucfirst(str_replace('_', ' ', $docType)) . "\nReason: " . substr($reason, 0, 200) . "\n\nReview now in the admin dashboard.",
                                'action_url' => 'super_admin_dashboard.php?page=identity-changes',
                                'action_label' => 'Review Request',
                                'is_read' => 0,
                                'created_at' => date('Y-m-d H:i:s')
                            ]);
                        } catch (Exception $e) {}
                    }

                    try {
                        db_insert('audit_logs', [
                            'log_id' => 'LOG' . date('YmdHis') . rand(100, 999),
                            'user_id' => $user['id'],
                            'action' => 'identity_change_requested',
                            'entity_type' => 'user',
                            'entity_id' => $user['id'],
                            'details' => "Requested {$field} change. Doc: {$docType}. Reason: {$reason}",
                            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                            'created_at' => date('Y-m-d H:i:s')
                        ]);
                    } catch (Exception $e) {}

                    // Confirm to user
                    try {
                        db_insert('notifications', [
                            'notification_id' => 'NOT' . date('Ymd') . rand(1000, 9999),
                            'user_id' => $user['id'],
                            'type' => 'identity_change_submitted',
                            'category' => 'identity',
                            'title' => '📩 Identity Change Submitted',
                            'message' => "Your request to change your " . ucfirst($field) . " from \"{$oldValue}\" to \"{$newValue}\" is now under review.\n\nWe received your " . str_replace('_', ' ', $docType) . ".\n\nExpected turnaround: 3–5 business days.\n\nWe'll notify you here as soon as it's decided.",
                            'action_url' => 'profile.php',
                            'action_label' => 'Track Request',
                            'is_read' => 0,
                            'created_at' => date('Y-m-d H:i:s')
                        ]);
                    } catch (Exception $e) {}

                    $message = "Request submitted with your document! An admin will review within 3–5 business days. Your current {$field} remains active until then.";
                }
            }
        }
    }
}

// ============ PROFILE COMPLETION ============
$weights = [
    'name'             => ['value' => !empty($user['name']),                                             'weight' => 10, 'label' => 'Full name',           'locked' => true],
    'email'            => ['value' => !empty($user['email']),                                            'weight' => 10, 'label' => 'Email address',       'locked' => true],
    'phone'            => ['value' => !empty($user['phone']),                                            'weight' => 10, 'label' => 'Phone number',        'locked' => false],
    'location'         => ['value' => !empty($user['location']),                                         'weight' => 10, 'label' => 'County',              'locked' => false],
    'sub_county'       => ['value' => !empty($user['sub_county']),                                       'weight' => 5,  'label' => 'Sub-county',          'locked' => false],
    'ward'             => ['value' => !empty($user['ward']),                                             'weight' => 5,  'label' => 'Ward',                'locked' => false],
    'profile_image'    => ['value' => !empty($user['profile_image']),                                    'weight' => 15, 'label' => 'Profile photo',       'locked' => false],
    'bio'              => ['value' => !empty($user['bio']) && strlen($user['bio']) >= 20,                 'weight' => 10, 'label' => 'Bio (20+ chars)',     'locked' => false],
    'farm_size'        => ['value' => !empty($user['farm_size']) && $user['farm_size'] > 0,               'weight' => 5,  'label' => 'Farm size',           'locked' => false],
    'years_experience' => ['value' => !empty($user['years_experience']) && $user['years_experience'] > 0, 'weight' => 5,  'label' => 'Years of experience', 'locked' => false],
    'verified'         => ['value' => ($user['verification_status'] ?? '') === 'verified',                'weight' => 15, 'label' => 'Verified account',    'locked' => true]
];
$earned = 0; $missing = [];
foreach ($weights as $k => $w) {
    if ($w['value']) $earned += $w['weight'];
    else $missing[] = $w;
}
$completion = $earned;

// Pending identity requests
$pendingRequests = [];
try {
    $pendingRequests = db_get_rows("SELECT * FROM identity_change_requests WHERE user_id = ? AND status = 'pending' ORDER BY created_at DESC", [$user['id']]);
} catch (Exception $e) {}

// Past decisions (approved/rejected) for quick reference
$pastRequests = [];
try {
    $pastRequests = db_get_rows("SELECT * FROM identity_change_requests WHERE user_id = ? AND status IN ('approved','rejected') ORDER BY reviewed_at DESC LIMIT 5", [$user['id']]);
} catch (Exception $e) {}

// ============ PROFILE STATS ============
// Products Listed — products the user is actively selling
$total_products = (int) db_get_value(
    "SELECT COUNT(*) FROM products WHERE seller_id = ?", 
    [$user['id']]
) ?: 0;

// Orders Received — the user (as a buyer) has actually received and released
$total_orders_as_seller = (int) db_get_value(
    "SELECT COUNT(*) FROM orders 
     WHERE buyer_id = ? 
       AND (status = 'completed' OR funds_released = 1)", 
    [$user['id']]
) ?: 0;

// Orders Placed — all orders the user placed as a buyer (any status)
$total_orders_as_buyer = (int) db_get_value(
    "SELECT COUNT(*) FROM orders WHERE buyer_id = ?", 
    [$user['id']]
) ?: 0;

// Reviews — reviews this user has written (their contribution)
$total_reviews = (int) db_get_value(
    "SELECT COUNT(*) FROM user_ratings WHERE rater_user_id = ?", 
    [$user['id']]
) ?: 0;

// Reviews About Me — reviews OTHERS wrote about this user (their reputation)
$total_reviews_about_me = (int) db_get_value(
    "SELECT COUNT(*) FROM user_ratings WHERE rated_user_id = ?", 
    [$user['id']]
) ?: 0;

// Average rating of this user (0 if no reviews yet)
$avg_rating_about_me = (float) db_get_value(
    "SELECT COALESCE(AVG(rating),0) FROM user_ratings WHERE rated_user_id = ?", 
    [$user['id']]
) ?: 0;

// Driver-specific stats
$driver_completed_trips  = 0;
$driver_total_earnings   = 0;
$driver_total_km         = 0;
$driver_avg_rating       = 0;
if ($isDriver && $driverData) {
    try {
        $row = db_get_row("
            SELECT COUNT(*) AS trips,
                   COALESCE(SUM(total_earnings), 0) AS earnings,
                   COALESCE(SUM(actual_distance_km), 0) AS km
            FROM delivery_assignments
            WHERE driver_id = ? AND status = 'delivered'
        ", [$driverData['id']]);
        $driver_completed_trips = (int)($row['trips'] ?? 0);
        $driver_total_earnings  = (float)($row['earnings'] ?? 0);
        $driver_total_km        = (float)($row['km'] ?? 0);
        $driver_avg_rating      = (float)($driverData['rating'] ?? 5.00);
    } catch (Exception $e) {}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile - SmartFarm</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
    :root{--primary:#2D6A4F;--primary-dark:#1B4332;--primary-light:#40916C;--accent:#52B788;--accent-light:#95D5B2;--success:#06D6A0;--warning:#FFD166;--danger:#EF476F;--info:#118AB2;--bg-primary:#F8FAF9;--bg-secondary:#FFFFFF;--bg-tertiary:#F0F4F2;--text-primary:#1B4332;--text-secondary:#2D6A4F;--text-muted:#6B9080;--text-light:#A4C3B2;--border-color:#D8E2DC;--border-light:#E8F0EC;--shadow-sm:0 1px 3px rgba(27,67,50,.08);--shadow-md:0 4px 12px rgba(27,67,50,.1);--shadow-lg:0 10px 30px rgba(27,67,50,.12);--radius-sm:8px;--radius-md:12px;--radius-lg:16px;--radius-xl:20px;--radius-2xl:24px;--transition:all .3s cubic-bezier(.4,0,.2,1)}
    *{margin:0;padding:0;box-sizing:border-box}
    body{font-family:'Inter',-apple-system,BlinkMacSystemFont,sans-serif;background:var(--bg-primary);color:var(--text-primary);line-height:1.6;min-height:100vh;display:flex;flex-direction:column;-webkit-font-smoothing:antialiased}
    .navbar{background:var(--bg-secondary);border-bottom:1px solid var(--border-light);padding:0;position:sticky;top:0;z-index:1000;box-shadow:var(--shadow-sm)}
    .nav-container{max-width:1400px;margin:0 auto;padding:0 2rem;display:flex;justify-content:space-between;align-items:center;height:72px}
    .logo{display:flex;align-items:center;gap:12px;text-decoration:none}
    .logo-icon{width:40px;height:40px;background:linear-gradient(135deg,var(--primary),var(--primary-light));border-radius:var(--radius-md);display:flex;align-items:center;justify-content:center;color:white;font-size:1.2rem}
    .logo-text{font-size:1.4rem;font-weight:700;color:var(--text-primary);letter-spacing:-.5px}
    .logo-text span{color:var(--primary)}
    .nav-links{display:flex;gap:.5rem;align-items:center}
    .nav-link{display:flex;align-items:center;gap:8px;padding:.5rem 1rem;text-decoration:none;color:var(--text-secondary);font-weight:500;font-size:.9rem;border-radius:var(--radius-lg);transition:var(--transition)}
    .nav-link:hover{background:var(--bg-tertiary);color:var(--primary)}
    .nav-link.active{background:var(--primary);color:white}
    .user-menu{display:flex;align-items:center;gap:12px;padding:.5rem 1rem;background:var(--bg-tertiary);border-radius:var(--radius-xl)}
    .user-avatar{width:36px;height:36px;background:linear-gradient(135deg,var(--primary),var(--accent));border-radius:50%;display:flex;align-items:center;justify-content:center;color:white;font-weight:600;font-size:.9rem;overflow:hidden;background-size:cover;background-position:center}
    .user-name{font-weight:600;font-size:.85rem;color:var(--text-primary)}
    .user-role{font-size:.75rem;color:var(--text-muted);text-transform:capitalize}
    .menu-toggle{display:none;background:none;border:none;color:var(--text-primary);font-size:1.5rem;cursor:pointer}
    .main-container{max-width:1000px;margin:0 auto;padding:2rem;flex:1;width:100%}
    .page-header{margin-bottom:2rem}
    .breadcrumb{display:flex;align-items:center;gap:8px;margin-bottom:.75rem;font-size:.85rem;color:var(--text-muted)}
    .breadcrumb a{color:var(--primary);text-decoration:none;font-weight:500}
    .welcome-text h1{font-size:2rem;font-weight:700;color:var(--text-primary);letter-spacing:-.5px}
    .profile-header{background:var(--bg-secondary);border-radius:var(--radius-2xl);padding:2.5rem;text-align:center;margin-bottom:2rem;border:1px solid var(--border-light);box-shadow:var(--shadow-sm)}
    .profile-avatar{width:100px;height:100px;background:linear-gradient(135deg,var(--primary),var(--accent));border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 1.5rem;font-size:2.5rem;color:white;font-weight:700;box-shadow:var(--shadow-md);overflow:hidden;background-size:cover;background-position:center}
    .profile-name{font-size:1.5rem;font-weight:700;color:var(--text-primary);margin-bottom:.5rem}
    .profile-role{display:inline-flex;align-items:center;gap:.5rem;background:var(--bg-tertiary);padding:.4rem 1rem;border-radius:var(--radius-lg);font-size:.85rem;color:var(--text-secondary);font-weight:500;margin-bottom:1rem}
    .profile-info{display:flex;justify-content:center;gap:2rem;flex-wrap:wrap;margin-top:1.5rem}
    .profile-info-item{display:flex;align-items:center;gap:.5rem;font-size:.9rem;color:var(--text-muted)}
    .profile-info-item i{color:var(--primary);width:20px}
    .stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:1rem;margin-bottom:2rem}
    .stat-card{background:var(--bg-secondary);padding:1.5rem;border-radius:var(--radius-lg);text-align:center;border:1px solid var(--border-light);transition:var(--transition)}
    .stat-card:hover{border-color:var(--accent);box-shadow:var(--shadow-md);transform:translateY(-2px)}
    .stat-icon{font-size:1.5rem;margin-bottom:.5rem}
    .stat-number{font-size:2rem;font-weight:700;color:var(--primary);line-height:1.2}
    .stat-label{font-size:.8rem;color:var(--text-muted);font-weight:500}
    .card{background:var(--bg-secondary);border-radius:var(--radius-xl);border:1px solid var(--border-light);overflow:hidden;margin-bottom:1.5rem;box-shadow:var(--shadow-sm)}
    .card-header{padding:1.25rem 1.5rem;border-bottom:1px solid var(--border-light);background:var(--bg-primary)}
    .card-header h3{font-size:1.1rem;font-weight:600;color:var(--text-primary);display:flex;align-items:center;gap:.75rem}
    .card-header h3 i{color:var(--primary)}
    .card-body{padding:1.5rem}
    .form-group{margin-bottom:1.25rem}
    .form-label{display:block;margin-bottom:.5rem;font-weight:500;color:var(--text-primary);font-size:.875rem}
    .form-input,.form-select,.form-textarea{width:100%;padding:.75rem 1rem;border:1.5px solid var(--border-color);border-radius:var(--radius-md);font-size:.9rem;font-family:'Inter',sans-serif;transition:var(--transition);background:var(--bg-secondary);color:var(--text-primary)}
    .form-input:focus,.form-select:focus,.form-textarea:focus{outline:none;border-color:var(--primary);box-shadow:0 0 0 3px rgba(45,106,79,.1)}
    .form-input:disabled{background:var(--bg-tertiary);color:var(--text-muted);cursor:not-allowed}
    .form-textarea{resize:vertical;min-height:80px}
    .form-row{display:grid;grid-template-columns:1fr 1fr;gap:1.5rem}
    .hint{font-size:.75rem;color:var(--text-muted);margin-top:.35rem}
    .btn{display:inline-flex;align-items:center;gap:.5rem;padding:.75rem 1.5rem;border-radius:var(--radius-lg);font-weight:500;font-size:.875rem;border:none;cursor:pointer;transition:var(--transition);font-family:'Inter',sans-serif;text-decoration:none}
    .btn-primary{background:var(--primary);color:white}
    .btn-primary:hover{background:var(--primary-dark);transform:translateY(-1px);box-shadow:var(--shadow-md)}
    .btn-danger{background:var(--danger);color:white}
    .btn-danger:hover{background:#DC3545}
    .btn-outline{background:transparent;border:2px solid var(--primary);color:var(--primary)}
    .btn-outline:hover{background:var(--primary);color:#fff}
    .btn-warning{background:var(--warning);color:var(--text-primary)}
    .btn-warning:hover{background:#F5C74A}
    .btn-sm{padding:.5rem 1rem;font-size:.8rem}
    .alert{padding:1rem 1.25rem;border-radius:var(--radius-md);margin-bottom:1.5rem;display:flex;align-items:center;gap:.75rem;font-size:.9rem;font-weight:500;border-left:4px solid;animation:slideIn .3s ease}
    @keyframes slideIn{from{opacity:0;transform:translateY(-10px)}to{opacity:1;transform:translateY(0)}}
    .alert-success{background:#D8F3DC;border-color:#2D6A4F;color:#1B4332}
    .alert-error{background:#FFD6D6;border-color:#A4161A;color:#660708}
    .info-list{list-style:none;padding:0}
    .info-list li{display:flex;justify-content:space-between;align-items:center;padding:.75rem 0;border-bottom:1px solid var(--border-light)}
    .info-list li:last-child{border-bottom:none}
    .info-label{font-weight:500;color:var(--text-secondary);display:flex;align-items:center;gap:.75rem}
    .info-label i{color:var(--primary);width:20px}
    .info-value{color:var(--text-primary);font-weight:600}
    .badge-success{display:inline-flex;align-items:center;gap:4px;background:#D8F3DC;color:#2D6A4F;padding:.25rem .75rem;border-radius:var(--radius-lg);font-size:.8rem;font-weight:600}
    .badge-warning{display:inline-flex;align-items:center;gap:4px;background:#FFF3CD;color:#856404;padding:.25rem .75rem;border-radius:var(--radius-lg);font-size:.8rem;font-weight:600}
    .badge-danger{display:inline-flex;align-items:center;gap:4px;background:#FFD6D6;color:#A4161A;padding:.25rem .75rem;border-radius:var(--radius-lg);font-size:.8rem;font-weight:600}
    .progress-card{background:var(--bg-secondary);border:1px solid var(--border-light);border-radius:var(--radius-2xl);padding:2rem;margin-bottom:2rem;text-align:center;box-shadow:var(--shadow-sm)}
    .progress-ring{width:130px;height:130px;margin:0 auto 1rem;position:relative}
    .progress-ring svg{transform:rotate(-90deg)}
    .progress-ring .bg{stroke:#E8F0EC;stroke-width:10;fill:none}
    .progress-ring .fg{stroke:url(#grad);stroke-width:10;fill:none;stroke-linecap:round;stroke-dasharray:339.3;stroke-dashoffset:339.3;transition:stroke-dashoffset 1.4s ease-out}
    .progress-ring .val{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);font-size:1.8rem;font-weight:800;color:var(--primary)}
    .progress-card h2{font-size:1.15rem;margin-bottom:.3rem}
    .progress-card .subtitle{font-size:.85rem;color:var(--text-muted);margin-bottom:1rem}
    .missing-list{list-style:none;text-align:left;max-width:520px;margin:1rem auto 0;display:grid;gap:.4rem}
    .missing-list li{display:flex;align-items:center;gap:.6rem;font-size:.82rem;padding:.5rem .8rem;background:#FFF8E1;border-left:3px solid var(--warning);border-radius:8px;color:#856404}
    .locked-badge{display:inline-flex;align-items:center;gap:.4rem;background:var(--bg-tertiary);color:var(--text-muted);font-size:.65rem;font-weight:700;padding:.2rem .6rem;border-radius:8px;margin-left:.4rem;text-transform:uppercase;letter-spacing:.5px}
    .info-box{background:#E3F2FD;border-left:4px solid #1976D2;border-radius:8px;padding:.9rem 1.1rem;font-size:.82rem;color:#0C5460;margin-bottom:1rem}
    .info-box.warn{background:#FFF8E1;border-left-color:var(--warning);color:#856404}
    .pending-request{background:#FFF8E1;border-left:4px solid var(--warning);border-radius:10px;padding:.8rem 1rem;margin-top:.6rem;font-size:.8rem;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.5rem}
    .pending-request .status{background:var(--warning);color:var(--text-primary);padding:.15rem .6rem;border-radius:10px;font-size:.65rem;font-weight:700}
    .past-request{background:#F8FAF9;border-left:4px solid var(--border-color);border-radius:10px;padding:.8rem 1rem;margin-top:.6rem;font-size:.8rem}
    .past-request.approved{border-left-color:var(--success);background:#D8F3DC}
    .past-request.rejected{border-left-color:var(--danger);background:#FFD6D6}
    .divider{border:none;border-top:1px solid var(--border-light);margin:1.5rem 0}
    .footer{background:var(--text-primary);color:var(--text-light);margin-top:auto}
    .footer-content{max-width:1400px;margin:0 auto;padding:2rem 2rem 1.5rem}
    .footer-bottom{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;font-size:.85rem}
    .footer-bottom a{color:var(--text-light);text-decoration:none;transition:var(--transition)}
    .footer-bottom a:hover{color:var(--accent)}
    .modal{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.5);z-index:2000;align-items:center;justify-content:center;backdrop-filter:blur(2px)}
    .modal.show{display:flex}
    .modal-content{background:#fff;border-radius:var(--radius-xl);max-width:560px;width:92%;padding:1.5rem;position:relative;box-shadow:var(--shadow-lg);max-height:90vh;overflow-y:auto}
    .modal-close{position:absolute;top:.6rem;right:.6rem;background:var(--bg-tertiary);border:none;width:32px;height:32px;border-radius:50%;cursor:pointer;font-size:.9rem;transition:var(--transition)}
    .modal-close:hover{background:var(--danger);color:#fff}
    @media(max-width:768px){.main-container{padding:1rem}.nav-links{display:none;position:absolute;top:72px;left:0;right:0;background:var(--bg-secondary);border-bottom:1px solid var(--border-light);padding:1rem;flex-direction:column;box-shadow:var(--shadow-lg)}.nav-links.show{display:flex}.menu-toggle{display:block}.form-row{grid-template-columns:1fr}.profile-info{flex-direction:column;gap:1rem;align-items:center}.stats-grid{grid-template-columns:1fr 1fr}}
</style>
</head>
<body>

<nav class="navbar">
    <div class="nav-container">
        <a href="dashboard.php" class="logo">
            <div class="logo-icon"><i class="fas fa-seedling"></i></div>
            <div class="logo-text">Smart<span>Farm</span></div>
        </a>
        <div class="nav-links" id="navLinks">
            <a href="dashboard.php" class="nav-link"><i class="fas fa-th-large"></i> Dashboard</a>
            <a href="dashboard.php?section=marketplace" class="nav-link"><i class="fas fa-store"></i> Marketplace</a>
            <a href="index.php?page=advice" class="nav-link"><i class="fas fa-lightbulb"></i> Advisory</a>
            <a href="profile.php" class="nav-link active"><i class="fas fa-user"></i> Profile</a>
            <a href="dashboard.php?logout=1" class="nav-link"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
        <div class="user-menu">
            <div class="user-avatar" <?php if(!empty($user['profile_image'])): ?>style="background-image:url('<?=htmlspecialchars($user['profile_image'])?>')"<?php endif; ?>>
                <?php if(empty($user['profile_image'])): ?><?php echo strtoupper(substr($user['name'], 0, 1)); ?><?php endif; ?>
            </div>
            <div>
                <div class="user-name"><?php echo htmlspecialchars($user['name']); ?></div>
                <div class="user-role"><?php echo ucfirst($user['role']); ?></div>
            </div>
        </div>
        <button class="menu-toggle" onclick="toggleMenu()"><i class="fas fa-bars"></i></button>
    </div>
</nav>

<div class="main-container">
    <div class="page-header">
        <div class="breadcrumb">
            <a href="dashboard.php"><i class="fas fa-home"></i> Home</a>
            <i class="fas fa-chevron-right"></i>
            <span>My Profile</span>
        </div>
        <div class="welcome-text">
            <h1><i class="fas fa-user-circle" style="color: var(--primary); margin-right: 0.5rem;"></i>My Profile</h1>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <div class="progress-card">
        <div class="progress-ring">
            <svg width="130" height="130" viewBox="0 0 120 120">
                <defs>
                    <linearGradient id="grad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" style="stop-color:#2D6A4F"/>
                        <stop offset="100%" style="stop-color:#52B788"/>
                    </linearGradient>
                </defs>
                <circle class="bg" cx="60" cy="60" r="54"></circle>
                <circle class="fg" cx="60" cy="60" r="54" style="stroke-dashoffset:<?=339.3 - (339.3 * $completion / 100)?>"></circle>
            </svg>
            <div class="val"><?=$completion?>%</div>
        </div>
        <h2>Profile Completion</h2>
        <p class="subtitle">
            <?php if($completion === 100): ?>
                🎉 Your profile is complete! Buyers trust complete profiles 3× more.
            <?php else: ?>
                Complete your profile to build trust and unlock faster sales.
            <?php endif; ?>
        </p>
        <?php if(!empty($missing)): ?>
        <ul class="missing-list">
            <?php foreach($missing as $m): ?>
                <li><i class="fas fa-circle-notch"></i> <strong><?=$m['label']?></strong> — worth <?=$m['weight']?>%</li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>

    <div class="profile-header">
        <div class="profile-avatar" <?php if(!empty($user['profile_image'])): ?>style="background-image:url('<?=htmlspecialchars($user['profile_image'])?>')"<?php endif; ?>>
            <?php if(empty($user['profile_image'])): ?><?php echo strtoupper(substr($user['name'], 0, 2)); ?><?php endif; ?>
        </div>
        <h2 class="profile-name"><?php echo htmlspecialchars($user['name']); ?></h2>
        <div class="profile-role">
    <i class="fas fa-<?php echo $user['role'] === 'farmer' ? 'tractor' : ($user['role'] === 'buyer' ? 'shopping-cart' : ($user['role'] === 'driver' ? 'motorcycle' : ($user['role'] === 'specialist' ? 'flask' : 'shield-alt'))); ?>"></i>
    <?php echo ucfirst($user['role']); ?>
    <?php if (!empty($user['farmer_category'])): ?> · <?php echo ucfirst($user['farmer_category']); ?><?php endif; ?>
    <?php if ($isDriver && $driverData): ?>
        · <span style="color:#FFB020"><i class="fas fa-star"></i> <?=number_format($driver_avg_rating, 1)?></span>
        (<?=(int)($driverData['rating_count'] ?? 0)?>)
        <?php if (!empty($driverData['vehicle_type'])): ?>
            · <?=htmlspecialchars(vfd($driverData['vehicle_type'])['label'])?>
        <?php endif; ?>
        <?php if (!empty($driverData['vehicle_plate'])): ?>
            · <strong><?=htmlspecialchars($driverData['vehicle_plate'])?></strong>
        <?php endif; ?>
    <?php endif; ?>
</div>
        <div class="profile-info">
            <div class="profile-info-item"><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($user['location'] ?? 'Location not set'); ?></div>
            <div class="profile-info-item"><i class="fas fa-envelope"></i> <?php echo htmlspecialchars($user['email']); ?></div>
            <div class="profile-info-item"><i class="fas fa-phone"></i> <?php echo htmlspecialchars($user['phone'] ?? 'Phone not set'); ?></div>
        </div>
    </div>

   <?php if ($isDriver): ?>
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-icon">🚚</div>
            <div class="stat-number"><?=(int)$driver_completed_trips?></div>
            <div class="stat-label">Completed Trips</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">🛣️</div>
            <div class="stat-number"><?=number_format($driver_total_km, 0)?></div>
            <div class="stat-label">KM Driven</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">💰</div>
            <div class="stat-number">KES <?=number_format($driver_total_earnings, 0)?></div>
            <div class="stat-label">Total Earnings</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">⭐</div>
            <div class="stat-number"><?=number_format($driver_avg_rating, 1)?></div>
            <div class="stat-label">Rating (<?=(int)($driverData['rating_count'] ?? 0)?>)</div>
        </div>
    </div>
<?php else: ?>
    <div class="stats-grid">
    <div class="stat-card">
        <div class="stat-icon">📦</div>
        <div class="stat-number"><?=$total_products?></div>
        <div class="stat-label">Products Listed</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon">📥</div>
        <div class="stat-number"><?=$total_orders_as_seller?></div>
        <div class="stat-label">Orders Received</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon">📤</div>
        <div class="stat-number"><?=$total_orders_as_buyer?></div>
        <div class="stat-label">Orders Placed</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon">⭐</div>
        <div class="stat-number"><?=$total_reviews?></div>
        <div class="stat-label">Reviews Written</div>
        <?php if($total_reviews_about_me > 0): ?>
            <div style="font-size:.72rem;color:var(--text-muted);margin-top:.3rem">
                You have <strong style="color:var(--primary)"><?=number_format($avg_rating_about_me, 1)?>★</strong> from <?=$total_reviews_about_me?> review<?=$total_reviews_about_me == 1 ? '' : 's'?>
            </div>
        <?php else: ?>
            <div style="font-size:.72rem;color:var(--text-muted);margin-top:.3rem">No reviews about you yet</div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-id-card" style="color:var(--danger)"></i> Identity Information <span class="locked-badge"><i class="fas fa-lock"></i> Locked</span></h3>
        </div>
        <div class="card-body">
            <div class="info-box warn">
                <strong>⚠️ Locked for fraud prevention</strong>
                To change your name or email, you must submit a change request with <strong>legal proof</strong>. Admin will verify your document before approving. Processing takes 3–5 business days.
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Full Name</label>
                    <input type="text" class="form-input" value="<?php echo htmlspecialchars($user['name']); ?>" disabled>
                </div>
                <div class="form-group">
                    <label class="form-label">Email Address</label>
                    <input type="email" class="form-input" value="<?php echo htmlspecialchars($user['email']); ?>" disabled>
                </div>
            </div>

            <div style="display:flex;gap:.6rem;flex-wrap:wrap;margin-top:.5rem">
                <button type="button" class="btn btn-outline btn-sm" onclick="showChangeRequest('name')"><i class="fas fa-edit"></i> Request Name Change</button>
                <button type="button" class="btn btn-outline btn-sm" onclick="showChangeRequest('email')"><i class="fas fa-edit"></i> Request Email Change</button>
            </div>

            <?php if(!empty($pendingRequests)): ?>
                <hr class="divider">
                <h4 style="font-size:.85rem;margin-bottom:.5rem;color:var(--text-muted)">⏳ Pending Change Requests</h4>
                <?php foreach($pendingRequests as $pr): ?>
                    <div class="pending-request">
                        <div>
                            <strong><?=ucfirst($pr['field_name'])?> change:</strong>
                            <?=htmlspecialchars($pr['old_value'])?> → <?=htmlspecialchars($pr['new_value'])?>
                            <?php if(!empty($pr['document_type'])): ?>
                                <br><small style="color:var(--text-muted)"><i class="fas fa-paperclip"></i> <?=ucfirst(str_replace('_', ' ', $pr['document_type']))?> attached</small>
                            <?php endif; ?>
                        </div>
                        <span class="status"><i class="fas fa-clock"></i> <?=ucfirst($pr['status'])?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if(!empty($pastRequests)): ?>
                <hr class="divider">
                <h4 style="font-size:.85rem;margin-bottom:.5rem;color:var(--text-muted)">📜 Recent Decisions</h4>
                <?php foreach($pastRequests as $pr): 
                    $cls = $pr['status'] === 'approved' ? 'approved' : 'rejected';
                    $icon = $pr['status'] === 'approved' ? '✅' : '❌';
                ?>
                    <div class="past-request <?=$cls?>">
                        <div>
                            <strong><?=$icon?> <?=ucfirst($pr['field_name'])?> change <?=$pr['status']?>:</strong>
                            <?=htmlspecialchars($pr['old_value'])?> → <?=htmlspecialchars($pr['new_value'])?>
                            <br><small style="color:var(--text-secondary);font-size:.72rem">
                                <?=date('M j, Y', strtotime($pr['reviewed_at'] ?? $pr['created_at']))?>
                                <?php if(!empty($pr['admin_notes'])): ?> — <?=htmlspecialchars($pr['admin_notes'])?><?php endif; ?>
                            </small>
                        </div>
                    </div>
                <?php endforeach; ?>
                <p style="font-size:.75rem;color:var(--text-muted);margin-top:.6rem;text-align:right">
                    <a href="notifications.php" style="color:var(--primary);font-weight:600">View all notifications →</a>
                </p>
            <?php endif; ?>
        </div>
    </div>
<?php if ($isDriver && $driverData): ?>
<div class="card">
    <div class="card-header">
        <h3><i class="fas fa-motorcycle" style="color:var(--primary)"></i> Vehicle Profile
            <span class="locked-badge" style="background:#E8FFF3;color:#0B8457">
                <i class="fas fa-info-circle"></i> Powers auto fuel & earnings calc
            </span>
        </h3>
    </div>
    <div class="card-body">
        <div class="info-box">
            <strong>🚀 Keep this accurate</strong>
            The system uses your <strong>km/L</strong> and <strong>fuel price</strong> to auto-calculate:
            driver earnings per delivery, buyer-visible fuel estimate, and expense tracking.
        </div>

        <form method="POST">
            <input type="hidden" name="update_driver" value="1">
            <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Vehicle Type *</label>
                    <select name="vehicle_type" id="vType" class="form-select" required>
                        <?php
                        $vTypes = ['motorcycle','tuk_tuk','car','pickup','van','truck','bicycle'];
                        $currentV = $driverData['vehicle_type'] ?? 'motorcycle';
                        foreach ($vTypes as $vt):
                            $spec = vfd($vt);
                        ?>
                            <option value="<?=$vt?>" <?=$currentV === $vt ? 'selected' : ''?>>
                                <?=$spec['label']?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Number Plate</label>
                    <input type="text" name="vehicle_plate" class="form-input"
                           value="<?=htmlspecialchars($driverData['vehicle_plate'] ?? '')?>"
                           placeholder="KDA 123X" maxlength="15" style="text-transform:uppercase">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Make</label>
                    <input type="text" name="vehicle_make" class="form-input"
                           value="<?=htmlspecialchars($driverData['vehicle_make'] ?? '')?>"
                           placeholder="Toyota, Bajaj, Honda…">
                </div>
                <div class="form-group">
                    <label class="form-label">Model</label>
                    <input type="text" name="vehicle_model" class="form-input"
                           value="<?=htmlspecialchars($driverData['vehicle_model'] ?? '')?>"
                           placeholder="Probox, Boxer 150…">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Year</label>
                    <input type="number" name="vehicle_year" class="form-input"
                           value="<?=htmlspecialchars($driverData['vehicle_year'] ?? '')?>"
                           min="1980" max="<?=date('Y')+1?>" placeholder="2018">
                </div>
                <div class="form-group">
                    <label class="form-label">License Number</label>
                    <input type="text" name="license_number" class="form-input"
                           value="<?=htmlspecialchars($driverData['license_number'] ?? '')?>"
                           placeholder="DL-1234567">
                </div>
            </div>

            <hr class="divider">

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Fuel Consumption (km / litre) *</label>
                    <input type="number" name="fuel_consumption_kmpl" id="kmplInput"
                           class="form-input" step="0.1" min="1"
                           value="<?=htmlspecialchars($driverData['fuel_consumption_kmpl'] ?? vfd($driverData['vehicle_type'] ?? 'motorcycle')['kmpl'])?>">
                    <div class="hint" id="kmplHint">
                        Default for <span id="vTypeName">this vehicle</span>: <strong><?=vfd($driverData['vehicle_type'] ?? 'motorcycle')['kmpl']?></strong> km/L
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Fuel Price (KES / litre) *</label>
                    <input type="number" name="fuel_price_per_litre" class="form-input"
                           step="0.01" min="0"
                           value="<?=htmlspecialchars($driverData['fuel_price_per_litre'] ?? 185.00)?>">
                    <div class="hint">Kenya average currently ~KES 185/L. Update weekly if it shifts.</div>
                </div>
            </div>

            <hr class="divider">

            <div class="form-group">
                <label class="form-label">
                    Availability
                    <?php if ((int)($driverData['is_available'] ?? 1)): ?>
                        <span class="badge-success" style="margin-left:.5rem"><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#06D6A0;margin-right:4px"></span>Online</span>
                    <?php else: ?>
                        <span class="badge-warning" style="margin-left:.5rem"><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#FFD166;margin-right:4px"></span>Offline</span>
                    <?php endif; ?>
                </label>
                <select name="is_available" class="form-select">
                    <option value="1" <?=(int)($driverData['is_available'] ?? 1) === 1 ? 'selected' : ''?>>🟢 Online — Ready for deliveries</option>
                    <option value="0" <?=(int)($driverData['is_available'] ?? 1) === 0 ? 'selected' : ''?>>⚪ Offline — Do not assign jobs</option>
                </select>
                <div class="hint">You can also toggle this from your Driver Dashboard.</div>
            </div>

            <button type="submit" class="btn btn-primary">
                <i class="fas fa-save"></i> Save Vehicle Profile
            </button>
        </form>
    </div>
</div>
<?php endif; ?>

    <div class="form-row">
        <div class="card">
            <div class="card-header"><h3><i class="fas fa-edit"></i> Edit Profile</h3></div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="update_profile" value="1">
                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">

                    <div class="form-group">
                        <label class="form-label">Profile Photo</label>
                        <input type="file" name="profile_image" accept="image/*" class="form-input">
                        <div class="hint">JPG, PNG or WebP. Max 2MB. A clear photo builds trust.</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Phone Number</label>
                        <input type="tel" name="phone" class="form-input" value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>">
                    </div>

                    <div class="form-group">
                        <label class="form-label">County</label>
                        <select name="location" class="form-select">
                            <option value="">Select County</option>
                            <?php foreach(['Nairobi','Kiambu','Nakuru','Kisumu','Mombasa','Machakos','Uasin Gishu','Kirinyaga','Meru','Kakamega'] as $c): ?>
                                <option value="<?=$c?>" <?=($user['location'] ?? '') === $c ? 'selected' : ''?>><?=$c?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Sub-County</label>
                            <input type="text" name="sub_county" class="form-input" value="<?php echo htmlspecialchars($user['sub_county'] ?? ''); ?>" placeholder="e.g., Ruiru">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Ward</label>
                            <input type="text" name="ward" class="form-input" value="<?php echo htmlspecialchars($user['ward'] ?? ''); ?>" placeholder="e.g., Kahawa Sukari">
                        </div>
                    </div>

                    <?php if (!$isDriver): ?>
<div class="form-row">
    <div class="form-group">
        <label class="form-label">Farm Size (acres)</label>
        <input type="number" name="farm_size" step="0.1" min="0" class="form-input" value="<?php echo htmlspecialchars($user['farm_size'] ?? ''); ?>" placeholder="e.g., 2.5">
    </div>
    <div class="form-group">
        <label class="form-label">Years of Experience</label>
        <input type="number" name="years_experience" min="0" max="80" class="form-input" value="<?php echo htmlspecialchars($user['years_experience'] ?? ''); ?>" placeholder="e.g., 5">
    </div>
</div>
<?php endif; ?>

                    <div class="form-group">
                        <label class="form-label">Bio (Optional)</label>
                        <textarea name="bio" class="form-textarea" rows="3" placeholder="Tell buyers about yourself — what you grow, your farming practices, etc."><?php echo htmlspecialchars($user['bio'] ?? ''); ?></textarea>
                        <div class="hint">Minimum 20 characters. This appears on your profile and products.</div>
                    </div>

                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Update Profile</button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-lock"></i> Change Password</h3></div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="change_password" value="1">
                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">

                    <div class="form-group">
                        <label class="form-label">Current Password</label>
                        <input type="password" name="current_password" class="form-input" placeholder="Enter current password" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">New Password</label>
                        <input type="password" name="new_password" class="form-input" placeholder="Min. 6 characters" required minlength="6">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Confirm New Password</label>
                        <input type="password" name="confirm_password" class="form-input" placeholder="Re-enter new password" required>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-key"></i> Change Password</button>
                </form>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-info-circle"></i> Account Information</h3></div>
        <div class="card-body">
            <ul class="info-list">
                <li>
                    <span class="info-label"><i class="fas fa-calendar"></i> Member Since</span>
                    <span class="info-value"><?php echo date('F d, Y', strtotime($user['created_at'])); ?></span>
                </li>
                <li>
                    <span class="info-label"><i class="fas fa-check-circle"></i> Account Status</span>
                    <span><?php echo ($user['verification_status'] ?? '') === 'verified' ? '<span class="badge-success">✅ Verified</span>' : '<span class="badge-warning">⚠️ Not Verified</span>'; ?></span>
                </li>
                <li>
                    <span class="info-label"><i class="fas fa-id-card"></i> User ID</span>
                    <span class="info-value" style="font-family: monospace;"><?php echo $user['user_id'] ?? $user['id']; ?></span>
                </li>
                <li>
                    <span class="info-label"><i class="fas fa-shield-alt"></i> Role</span>
                    <span class="info-value"><?php echo ucfirst($user['role']); ?></span>
                </li>
            </ul>
        </div>
    </div>
</div>

<footer class="footer">
    <div class="footer-content">
        <div class="footer-bottom">
            <div>&copy; <?php echo date('Y'); ?> SmartFarm Technologies. All rights reserved.</div>
            <div>
                <a href="#">Privacy Policy</a> · 
                <a href="#">Terms of Service</a> · 
                <a href="#">Contact</a>
            </div>
        </div>
    </div>
</footer>

<div class="modal" id="identityModal">
    <div class="modal-content">
        <button class="modal-close" onclick="closeIdentityModal()">✕</button>
        <h3 style="margin-bottom:.5rem"><i class="fas fa-exclamation-triangle" style="color:var(--warning)"></i> Request Identity Change</h3>

        <div class="info-box warn">
            <strong>⚠️ This is a legal process</strong>
            Changing your <span id="fieldLabel">name or email</span> requires admin review and <strong>legal proof</strong>. You must upload one of these documents:
            <ul style="margin-top:.5rem;padding-left:1.2rem">
                <li>Government-issued ID (National ID / Passport)</li>
                <li>Marriage Certificate (name change after marriage)</li>
                <li>Deed Poll or Court Order (legal name change)</li>
                <li>Proof of email ownership (for email changes)</li>
            </ul>
            Processing takes 3–5 business days. You'll be notified once a decision is made.
        </div>

        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="request_identity_change" value="1">
            <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
            <input type="hidden" name="field" id="identityField" value="">

            <div class="form-group">
                <label class="form-label">Current Value</label>
                <input type="text" class="form-input" id="currentValue" disabled>
            </div>
            <div class="form-group">
                <label class="form-label">New Value *</label>
                <input type="text" name="new_value" class="form-input" id="newValue" required>
            </div>
            <div class="form-group">
                <label class="form-label">Reason for Change * (min 20 chars)</label>
                <textarea name="reason" class="form-textarea" rows="3" required minlength="20" placeholder="Explain why you need this change (e.g., legal name change after marriage, incorrect data entry at signup, etc.)"></textarea>
            </div>

            <hr class="divider">

            <div class="form-group">
                <label class="form-label">Document Type *</label>
                <select name="document_type" class="form-select" required>
                    <option value="">-- Select the proof you're uploading --</option>
                    <option value="national_id">🪪 National ID / Passport</option>
                    <option value="marriage_certificate">💍 Marriage Certificate</option>
                    <option value="deed_poll">📜 Deed Poll (Legal Name Change)</option>
                    <option value="birth_certificate">👶 Birth Certificate</option>
                    <option value="court_order">⚖️ Court Order</option>
                    <option value="email_ownership">📧 Proof of Email Ownership</option>
                    <option value="other">📄 Other Legal Document</option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label">Upload Document * (JPG, PNG, WebP, or PDF — max 5MB)</label>
                <input type="file" name="identity_document" class="form-input" accept="image/*,application/pdf" required>
                <div class="hint">Your document is stored securely and visible only to administrators.</div>
            </div>

            <div class="form-group">
                <label class="form-label">Additional Notes (optional)</label>
                <textarea name="document_notes" class="form-textarea" rows="2" placeholder="Anything else the admin should know about this document..."></textarea>
            </div>

            <div style="display:flex;gap:.5rem;margin-top:.5rem">
                <button type="submit" class="btn btn-warning" style="flex:1"><i class="fas fa-paper-plane"></i> Submit Request</button>
                <button type="button" class="btn btn-outline" onclick="closeIdentityModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleMenu() {
    document.getElementById('navLinks').classList.toggle('show');
}
document.addEventListener('click', function(event) {
    const navLinks = document.getElementById('navLinks');
    const menuToggle = document.querySelector('.menu-toggle');
    if (navLinks.classList.contains('show') && !navLinks.contains(event.target) && !menuToggle.contains(event.target)) {
        navLinks.classList.remove('show');
    }
});
function showChangeRequest(field) {
    const current = field === 'name' ? <?=json_encode($user['name'])?> : <?=json_encode($user['email'])?>;
    document.getElementById('identityField').value = field;
    document.getElementById('currentValue').value = current;
    document.getElementById('fieldLabel').textContent = field;
    document.getElementById('newValue').placeholder = field === 'email' ? 'new@example.com' : 'New full name';
    document.getElementById('identityModal').classList.add('show');
}
function closeIdentityModal() {
    document.getElementById('identityModal').classList.remove('show');
}
/* ============ DRIVER VEHICLE FORM HELPERS ============ */
(function() {
    const specs = {
        motorcycle: { kmpl: 45.0,  label: 'Motorcycle (boda)' },
        tuk_tuk:    { kmpl: 30.0,  label: 'Tuk-tuk' },
        car:        { kmpl: 15.0,  label: 'Car / Saloon' },
        pickup:     { kmpl: 10.0,  label: 'Pickup truck' },
        van:        { kmpl: 12.0,  label: 'Van' },
        truck:      { kmpl: 5.5,   label: 'Lorry / Truck' },
        bicycle:    { kmpl: 9999,  label: 'Bicycle' }
    };

    const vType    = document.getElementById('vType');
    const kmplIn   = document.getElementById('kmplInput');
    const hint     = document.getElementById('kmplHint');
    const nameSpan = document.getElementById('vTypeName');

    if (!vType || !kmplIn) return;

    function refresh(skipValue) {
        const spec = specs[vType.value] || specs.motorcycle;
        if (nameSpan) nameSpan.textContent = spec.label;

        // Auto-fill kmpl if the user hasn't manually set it, or on vehicle switch
        if (!skipValue) {
            kmplIn.value = spec.kmpl;
            kmplIn.dataset.autofilled = '1';
        }
        if (hint) {
            hint.innerHTML = 'Default for <span>' + spec.label + '</span>: <strong>' + spec.kmpl + '</strong> km/L';
        }
    }

    vType.addEventListener('change', () => refresh(false));

    // If driver edits kmpl manually, stop auto-overwriting
    kmplIn.addEventListener('input', function () {
        this.dataset.autofilled = '0';
    });

    // Initial render — don't overwrite the server value
    refresh(true);
})();
</script>
</body>
</html>