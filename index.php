<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/logs/error.log');
if (!file_exists(__DIR__ . '/logs')) mkdir(__DIR__ . '/logs', 0755, true);

session_name('SMARTFARMER_SESSION');
// NOTE: secure=false + samesite=Lax works for localhost AND ngrok HTTPS.
// If you ONLY serve over HTTPS (production), flip 'secure' to true.
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

// ============ SESSION TIMEOUT (2 minutes inactivity) ============
$timeout = 120;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout)) {
    $hadUser = isset($_SESSION['user']) || isset($_SESSION['user_id']);
    $_SESSION = [];
    session_destroy();
    session_start();

    if ($hadUser) {
        $currentScript = basename($_SERVER['PHP_SELF']);
        $publicScripts = ['index.php', 'login.php', 'signup.php', 'search_ajax.php'];
        if (!in_array($currentScript, $publicScripts, true)) {
            $qs = 'page=login&msg=' . urlencode('Session expired. Please login again.');
            if (!empty($_SERVER['REQUEST_URI'])) {
                $qs .= '&redirect=' . urlencode($_SERVER['REQUEST_URI']);
            }
            header('Location: index.php?' . $qs);
            exit;
        }
        if (in_array($currentScript, ['search_ajax.php'], true)) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'session_expired']);
            exit;
        }
    }
}
$_SESSION['last_activity'] = time();

require_once 'db.php';

// Force logout if password was reset elsewhere
validateSessionToken();

define('APP_NAME', 'SmartFarm Kenya');
define('APP_VERSION', '2.7.0');
define('CONTACT_EMAIL', 'machariageorgy@gmail.com');
define('CONTACT_PHONE', '+254703378569');
define('CONTACT_WHATSAPP', '254703378569');
define('COPYRIGHT_YEAR', '2026');

// ============ MAINTENANCE CHECK ============
$__maintenanceOn = false;
try {
    $__mm = db_get_value("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
    $__maintenanceOn = ($__mm == '1');
} catch (Exception $e) {
    $__maintenanceOn = false;
}

function getPaymentMethodLabel($method) {
    switch($method) {
        case 'mpesa': return 'M-Pesa';
        case 'airtel': return 'Airtel Money';
        case 'bank': return 'Bank Transfer';
        case 'cash': return 'Cash';
        default: return 'Multiple';
    }
}

function getServiceFee($amount) {
    $fees = [[0,999,97],[1000,9999,185],[10000,19999,360],[20000,29999,712],[30000,39999,1412],[40000,49999,2746],[50000,59999,4800],[60000,69999,5600],[70000,79999,7970],[80000,89999,9986],[90000,99999,12659],[100000,124999,15850],[125000,149999,18010],[150000,199999,20063],[200000,274999,22948],[275000,349999,25070],[350000,499999,27289],[500000,749999,29399],[750000,999999,32021],[1000000,4999999,33329],[5000000,19999999,35698],[20000000,99999999,38030],[100000000,PHP_INT_MAX,41000]];
    foreach($fees as $f) if($amount>=$f[0]&&$amount<=$f[1]) return $f[2];
    return 41000;
}

function showMsg($m, $t = 'success') {
    return "<div class='msg msg-" . htmlspecialchars($t) . "'>" . $m . "</div>";
}

// ============================================================
// KENYA'S 47 COUNTIES (hardcoded canonical list)
// ============================================================
function kenyaCounties() {
    return [
        'Baringo','Bomet','Bungoma','Busia','Elgeyo-Marakwet','Embu','Garissa',
        'Homa Bay','Isiolo','Kajiado','Kakamega','Kericho','Kiambu','Kilifi',
        'Kirinyaga','Kisii','Kisumu','Kitui','Kwale','Laikipia','Lamu','Machakos',
        'Makueni','Mandera','Marsabit','Meru','Migori','Mombasa',"Murang'a",
        'Nairobi','Nakuru','Nandi','Narok','Nyamira','Nyandarua','Nyeri','Samburu',
        'Siaya','Taita-Taveta','Tana River','Tharaka-Nithi','Trans Nzoia','Turkana',
        'Uasin Gishu','Vihiga','Wajir','West Pokot'
    ];
}

// ============================================================
// IDENTITY RECONCILIATION
// ============================================================
$isLoggedIn = false;
$currentUser = null;
$role = 'guest';
$userId = null;

if (isset($_SESSION['user']['id'], $_SESSION['user_id'])
    && (int)$_SESSION['user']['id'] !== (int)$_SESSION['user_id']) {
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: index.php?page=login&msg=' . urlencode('Session conflict detected. Please login again.'));
    exit;
}

$candidateId = null;
if (isset($_SESSION['user']['id'])) {
    $candidateId = (int)$_SESSION['user']['id'];
} elseif (isset($_SESSION['user_id'])) {
    $candidateId = (int)$_SESSION['user_id'];
}

if ($candidateId) {
    $dbUser = db_get_row(
        "SELECT id, name, email, phone, role, location, is_active, is_banned, ban_reason, banned_at, verification_status
           FROM users WHERE id = ?",
        [$candidateId]
    );

    if ($dbUser && (int)$dbUser['is_active'] === 1 && empty($dbUser['is_banned'])) {
        $currentUser = $dbUser;
        $role        = $dbUser['role'];
        $userId      = (int)$dbUser['id'];
        $isLoggedIn  = true;

        $_SESSION['user'] = [
            'id'       => (int)$dbUser['id'],
            'name'     => $dbUser['name'],
            'email'    => $dbUser['email'],
            'phone'    => $dbUser['phone'] ?? null,
            'role'     => $dbUser['role'],
            'location' => $dbUser['location'] ?? 'Nairobi',
        ];
        $_SESSION['user_id']    = (int)$dbUser['id'];
        $_SESSION['user_name']  = $dbUser['name'];
        $_SESSION['user_email'] = $dbUser['email'];
        $_SESSION['user_role']  = $dbUser['role'];
    } else {
        $_SESSION = [];
        session_regenerate_id(true);
        if ($dbUser && !empty($dbUser['is_banned'])) {
            $reason = !empty($dbUser['ban_reason']) ? htmlspecialchars($dbUser['ban_reason']) : 'Violation of Terms.';
            header('Location: index.php?page=login&msg=' . urlencode("Account banned: {$reason}"));
        } else {
            header('Location: index.php?page=login&msg=' . urlencode('Please login again.'));
        }
        exit;
    }
}

function getOrCreateConversation($productId, $buyerId, $sellerId) {
    try {
        $existing = db_get_row("SELECT id FROM conversations WHERE product_id = ? AND buyer_id = ? AND seller_id = ?", [$productId, $buyerId, $sellerId]);
        if ($existing) return $existing['id'];
        return db_insert('conversations', ['product_id' => $productId, 'buyer_id' => $buyerId, 'seller_id' => $sellerId, 'last_message_at' => date('Y-m-d H:i:s'), 'is_active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
    } catch (Exception $e) { return 0; }
}

function sendMessage($conversationId, $senderId, $receiverId, $message, $messageType = 'normal', $offeredPrice = null) {
    try {
        $data = ['conversation_id' => $conversationId, 'sender_id' => $senderId, 'receiver_id' => $receiverId, 'message' => $message, 'message_type' => $messageType, 'is_read' => 0, 'created_at' => date('Y-m-d H:i:s')];
        if ($offeredPrice !== null) $data['offered_price'] = $offeredPrice;
        db_insert('messages', $data);
        db_query("UPDATE conversations SET last_message_at = NOW() WHERE id = ?", [$conversationId]);
        $conversation = db_get_row("SELECT c.*, p.name as product_name FROM conversations c JOIN products p ON c.product_id = p.id WHERE c.id = ?", [$conversationId]);
        if ($conversation) {
            $sender = db_get_row("SELECT name FROM users WHERE id = ?", [$senderId]);
            $productName = $conversation['product_name'];
            $notificationTitle = 'New Message';
            $notificationMessage = "{$sender['name']} sent you a message about \"{$productName}\"";
            if ($messageType === 'price_offer') { $notificationTitle = 'Price Offer Received'; $notificationMessage = "{$sender['name']} offered KES " . number_format($offeredPrice, 0) . " for \"{$productName}\""; }
            elseif ($messageType === 'price_accept') { $notificationTitle = 'Price Offer Accepted'; $notificationMessage = "{$sender['name']} accepted your price offer for \"{$productName}\""; }
            elseif ($messageType === 'price_reject') { $notificationTitle = 'Price Offer Rejected'; $notificationMessage = "{$sender['name']} rejected your price offer for \"{$productName}\""; }
            db_insert('notifications', ['notification_id' => 'NOT' . date('Ymd') . rand(1000, 9999), 'user_id' => $receiverId, 'type' => 'new_message', 'title' => $notificationTitle, 'message' => $notificationMessage . "\n\nMessage: " . substr($message, 0, 100), 'is_read' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        }
        return true;
    } catch (Exception $e) { return false; }
}

function timeAgo($datetime) {
    if (!$datetime) return '';
    $time = strtotime($datetime);
    if (!$time) return '';
    $diff = time() - $time;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return floor($diff/60) . 'm ago';
    if ($diff < 86400) return floor($diff/3600) . 'h ago';
    if ($diff < 604800) return floor($diff/86400) . 'd ago';
    return date('M d', $time);
}

$message = $error = '';
$redirectParam = $_GET['redirect'] ?? '';
$redirectId = $_GET['id'] ?? '';

$loginUrl = 'index.php?page=login';
if ($redirectParam) $loginUrl .= '&redirect=' . urlencode($redirectParam);
if ($redirectId) $loginUrl .= '&id=' . urlencode($redirectId);

$signupUrl = 'index.php?page=signup';
if ($redirectParam) $signupUrl .= '&redirect=' . urlencode($redirectParam);
if ($redirectId) $signupUrl .= '&id=' . urlencode($redirectId);

// ============ POST HANDLERS ============
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $postRedirect = $_POST['redirect'] ?? '';
    $postRedirectId = $_POST['redirect_id'] ?? '';

    if ($action === 'start_conversation' && $isLoggedIn) {
        $productId = intval($_POST['product_id'] ?? 0);
        $sellerId = intval($_POST['seller_id'] ?? 0);
        $initialMessage = trim($_POST['initial_message'] ?? "Hello, I'm interested in your product.");
        if (strlen($initialMessage) < 3) {
            $error = "Message must be at least 3 characters.";
        } else {
            $conversationId = getOrCreateConversation($productId, $userId, $sellerId);
            if ($conversationId) {
                sendMessage($conversationId, $userId, $sellerId, $initialMessage, 'normal');
                header('Location: dashboard.php?conversation=' . $conversationId);
                exit;
            }
            $error = "Failed to start conversation.";
        }
    }

    // ============ SIGNUP (role removed; admin assigns later) ============
    if ($action === 'signup') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($name === '' || $email === '' || $phone === '' || $password === '' || $location === '') {
            $error = 'Please fill in all required fields.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } elseif (strlen($password) < 6) {
            $error = 'Password must be at least 6 characters.';
        } elseif ($password !== $confirmPassword) {
            $error = 'Passwords do not match. Please re-enter them.';
        } elseif (!in_array($location, kenyaCounties(), true)) {
            $error = 'Please select a valid county.';
        } else {
            $existing = db_get_row("SELECT id FROM users WHERE email = ? OR phone = ? LIMIT 1", [$email, $phone]);
            if ($existing) {
                $error = 'An account with that email or phone already exists.';
            } else {
                $result = db_insert('users', [
                    'user_id' => 'USR' . date('Ymd') . rand(1000, 9999),
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'location' => $location,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'role' => 'pending',
                    'is_active' => 1,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                if ($result) {
                    // Notify all admins that a new user needs a role assigned
                    try {
                        $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin','super_admin') AND is_active = 1");
                        foreach ($admins as $adm) {
                            db_insert('notifications', [
                                'notification_id' => 'NOT' . date('Ymd') . rand(1000, 9999),
                                'user_id' => (int)$adm['id'],
                                'type' => 'user_pending_role',
                                'title' => '👤 New User Awaiting Role',
                                'message' => "{$name} ({$email}) from {$location} just signed up and is awaiting role assignment.\n\nAssign them a role from Users → Pending Role.",
                                'is_read' => 0,
                                'created_at' => date('Y-m-d H:i:s'),
                            ]);
                        }
                    } catch (Exception $e) {
                        error_log('Failed to notify admins of new signup: ' . $e->getMessage());
                    }

                    $url = 'index.php?page=login&msg=' . urlencode('Account created! An administrator will assign your role shortly.');
                    if ($postRedirect) $url .= '&redirect=' . urlencode($postRedirect);
                    if ($postRedirectId) $url .= '&id=' . urlencode($postRedirectId);
                    header('Location: ' . $url);
                    exit;
                }
                $error = 'Registration failed. Please try again.';
            }
        }
    }

    if ($action === 'login') {
        $loginField = trim($_POST['name'] ?? '');
        $password   = $_POST['password'] ?? '';

        if ($loginField === '' || $password === '') {
            $error = 'Please enter both email/name and password.';
        } else {
            $candidates = [];

            if (filter_var($loginField, FILTER_VALIDATE_EMAIL)) {
                $candidates = db_get_rows("SELECT * FROM users WHERE email = ? LIMIT 2", [$loginField]);
            } elseif (preg_match('/^\+?[0-9\s\-()]{7,}$/', $loginField)) {
                $phoneDigits = preg_replace('/\D/', '', $loginField);
                $candidates = db_get_rows(
                    "SELECT * FROM users WHERE REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+','') = ? LIMIT 2",
                    [$phoneDigits]
                );
            } else {
                $candidates = db_get_rows("SELECT * FROM users WHERE name = ? LIMIT 2", [$loginField]);
            }

            if (count($candidates) > 1) {
                $error = 'Multiple accounts match that identifier. Please sign in with your <strong>email</strong> instead.';
            } elseif (count($candidates) === 0) {
                $error = 'No account found. Please <a href="' . htmlspecialchars($signupUrl) . '">create an account</a>.';
            } else {
                $user = $candidates[0];

                if (!empty($user['is_banned'])) {
                    $reason   = !empty($user['ban_reason']) ? htmlspecialchars($user['ban_reason']) : 'Violation of terms of service.';
                    $bannedAt = !empty($user['banned_at']) ? date('M j, Y', strtotime($user['banned_at'])) : 'N/A';
                    $error = "🚫 Your account has been <strong>banned</strong>.<br>"
                           . "<small>Reason: {$reason}<br>Banned on: {$bannedAt}<br>"
                           . "Contact <a href='mailto:" . CONTACT_EMAIL . "'>" . CONTACT_EMAIL . "</a> to appeal.</small>";
                        } elseif (!isset($user['is_active']) || (int)$user['is_active'] !== 1) {
            $error = 'This account has been deleted or deactivated. If you believe this is an error, please contact support.';
        } elseif (!password_verify($password, $user['password_hash'])) {
                    $error = 'Invalid password. Please try again.';
                } elseif ($__maintenanceOn && !in_array($user['role'], ['admin', 'super_admin'], true)) {
                    $error = "🔧 The system is currently under <strong>maintenance</strong>.<br>"
                           . "<small>Only administrators can sign in right now.<br>"
                           . "Please try again later or <a href='index.php'>return to the home page</a>.</small>";
                                } else {
                    $_SESSION = [];
                    session_regenerate_id(true);

                    // 1. Generate a new session token
                    $newSessionToken = bin2hex(random_bytes(32));
                    
                    // 2. Save it to the database AND update last_login
                    db_exec("UPDATE users SET last_login = NOW(), session_token = ? WHERE id = ?", [$newSessionToken, $user['id']]);

                    // 3. Set session variables
                    $_SESSION['user'] = [
                        'id'       => (int)$user['id'],
                        'name'     => $user['name'],
                        'email'    => $user['email'],
                        'phone'    => $user['phone'] ?? null,
                        'role'     => $user['role'],
                        'location' => $user['location'] ?? 'Nairobi',
                    ];
                    $_SESSION['user_id']    = (int)$user['id'];
                    $_SESSION['user_name']  = $user['name'];
                    $_SESSION['user_email'] = $user['email'];
                    $_SESSION['user_role']  = $user['role'];
                    $_SESSION['login_time'] = time();
                    $_SESSION['last_activity'] = time();
                    
                    // 4. Store the token in the session
                    $_SESSION['session_token'] = $newSessionToken;

                    
                    $redirect  = $postRedirect ?: $redirectParam;
                    $articleId = $postRedirectId ?: $redirectId;
                    if ($redirect === 'article_pdf' && $articleId) {
                        header('Location: get_article.php?id=' . (int)$articleId . '&format=pdf');
                        exit;
                    }
                    header('Location: ' . (in_array($user['role'], ['admin','super_admin'], true)
                        ? 'super_admin_dashboard.php'
                        : 'dashboard.php'));
                    exit;
                }
            }
        }
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: index.php');
        exit;
    }

    if ($action === 'add_product' && $isLoggedIn) {
        $pname = trim($_POST['name'] ?? '');
        $pprice = floatval($_POST['price'] ?? 0);
        $pqty = floatval($_POST['quantity'] ?? 0);
        $punit = trim($_POST['unit'] ?? 'kg');
        if ($pname === '' || $pprice <= 0 || $pqty <= 0) {
            $error = 'Please provide a valid product name, price, and quantity.';
        } else {
            $methods = $_POST['payment_methods'] ?? ['mpesa'];
            if (!is_array($methods) || empty($methods)) $methods = ['mpesa'];
            $methods = array_values(array_filter(array_map('strval', $methods)));
            db_insert('products', [
                'product_id' => 'PRD' . date('Ymd') . rand(1000, 9999),
                'seller_id' => $currentUser['id'] ?? $_SESSION['user_id'],
                'name' => $pname,
                'category' => $_POST['category'] ?? 'crops',
                'price' => $pprice,
                'quantity' => $pqty,
                'unit' => $punit,
                'description' => $_POST['description'] ?? '',
                'location' => $currentUser['location'] ?? 'Nairobi',
                'payment_methods' => implode(',', $methods),
                'negotiable' => isset($_POST['negotiable']) ? 1 : 0,
                'min_price' => null,
                'is_available' => 1,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $message = 'Product listed successfully!';
        }
    }

    if ($action === 'buy_product' && $isLoggedIn) {
        $productId = intval($_POST['product_id'] ?? 0);
        $buyQty = floatval($_POST['buy_quantity'] ?? 0);
        $product = db_get_row("SELECT * FROM products WHERE id = ?", [$productId]);
        if (!$product) {
            $error = 'Product not found.';
        } elseif ($buyQty <= 0) {
            $error = 'Please enter a valid quantity.';
        } elseif ($product['quantity'] < $buyQty) {
            $error = 'Insufficient quantity available.';
        } else {
            $sub = $product['price'] * $buyQty;
            $sf = getServiceFee($sub);
            $tot = $sub + $sf;
            $oid = 'ORD' . date('Ymd') . rand(1000, 9999);
            $code = strtoupper(substr(md5(uniqid()), 0, 6));
            db_insert('orders', [
                'order_id' => $oid,
                'buyer_id' => $currentUser['id'] ?? $_SESSION['user_id'],
                'buyer_name' => $_POST['buyer_name'] ?? ($currentUser['name'] ?? $_SESSION['user_name'] ?? 'Buyer'),
                'seller_id' => $product['seller_id'],
                'product_id' => $productId,
                'product_name' => $product['name'],
                'quantity' => $buyQty,
                'unit_price' => $product['price'],
                'subtotal' => $sub,
                'service_fee' => $sf,
                'total_amount' => $tot,
                'pickup_code' => $code,
                'status' => 'payment_held',
                'payment_status' => 'paid',
                'payment_method' => $_POST['payment_method'] ?? 'mpesa',
                'escrow_hold_until' => date('Y-m-d H:i:s', strtotime('+24 hours')),
                'payment_verified' => 0,
                'funds_released' => 0,
                'dispatched' => 0,
                'dispute' => 0,
                'ordered_at' => date('Y-m-d H:i:s'),
            ]);
            db_update('products', ['quantity' => $product['quantity'] - $buyQty], 'id = ?', [$productId]);
            $message = "Payment held in ESCROW! Order #{$oid} | Total: KES " . number_format($tot, 0) . " | Code: <strong>{$code}</strong>";
        }
    }
}

$page = $_GET['page'] ?? 'home';

// ============ FETCH DATA ============
$allDbProducts = db_get_rows("SELECT p.*, u.name as seller_name, u.phone as seller_phone, u.location as seller_location, u.verification_status as seller_verified FROM products p JOIN users u ON p.seller_id = u.id WHERE p.is_available = 1 AND p.quantity > 0 ORDER BY p.created_at DESC");
$stats = [
    'total_users'     => db_get_value("SELECT COUNT(*) FROM users") ?: 0,
    'total_products'  => count($allDbProducts),
    'total_orders'    => db_get_value("SELECT COUNT(*) FROM orders") ?: 0,
    'verified_users'  => db_get_value("SELECT COUNT(*) FROM users WHERE verification_status = 'verified'") ?: 0,
    'total_volume'    => db_get_value("SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE payment_status = 'paid'") ?: 0,
];

$jsProducts = [];
$ratingPool = [5, 4, 5, 3, 5, 4, 5, 4, 3, 5, 4, 5, 4, 3, 5, 4, 5, 4, 3, 5];
foreach ($allDbProducts as $i => $p) {
    $qty = floatval($p['quantity'] ?? 0);
    $jsProducts[] = [
        'id' => $p['id'],
        'name' => $p['name'],
        'price' => floatval($p['price']),
        'quantity' => $qty,
        'quantityDisplay' => number_format($qty, $qty == floor($qty) ? 0 : 1) . ' ' . ($p['unit'] ?? 'unit'),
        'unit' => $p['unit'] ?? 'unit',
        'seller' => $p['seller_name'] ?? 'Unknown',
        'seller_id' => $p['seller_id'] ?? 0,
        'sellerRating' => $ratingPool[$i % count($ratingPool)],
        'sellerVerified' => ($p['seller_verified'] ?? '') === 'verified',
        'location' => $p['location'] ?? 'Unknown',
        'category' => $p['category'] ?? 'general',
        'emoji' => '📦',
        'phone' => $p['seller_phone'] ?? 'N/A',
        'createdAt' => $p['created_at'] ?? date('Y-m-d H:i:s'),
        'description' => $p['description'] ?? '',
        'payment_methods' => $p['payment_methods'] ?? 'mpesa,bank',
        'service_fee' => getServiceFee(floatval($p['price'])),
        'negotiable' => isset($p['negotiable']) ? (int)$p['negotiable'] : 1,
    ];
}

$marketPrices = db_get_rows("SELECT product_name, category, min_price, max_price, avg_price, unit, county FROM market_prices ORDER BY category ASC, product_name ASC LIMIT 15");

$lastUpdate = db_get_row("SELECT MAX(recorded_at) as last_update FROM market_prices");
$lastUpdateText = 'Updated recently';
if ($lastUpdate && !empty($lastUpdate['last_update'])) {
    $diff = time() - strtotime($lastUpdate['last_update']);
    if ($diff < 60) $lastUpdateText = 'Updated just now';
    elseif ($diff < 3600) $lastUpdateText = 'Updated ' . floor($diff/60) . 'm ago';
    elseif ($diff < 86400) $lastUpdateText = 'Updated ' . floor($diff/3600) . 'h ago';
    else $lastUpdateText = 'Updated ' . date('M d', strtotime($lastUpdate['last_update']));
}

$recentlySold = db_get_rows("SELECT o.product_name, o.quantity, o.unit_price, o.ordered_at, o.status,
    b.name as buyer_name, b.location as buyer_location,
    s.name as seller_name, s.location as seller_location
    FROM orders o
    JOIN users b ON o.buyer_id = b.id
    JOIN users s ON o.seller_id = s.id
    WHERE o.status IN ('completed', 'delivered', 'payment_released', 'payment_held')
    ORDER BY o.ordered_at DESC LIMIT 5");

$searchQuery = $_GET['search'] ?? '';
$categoryFilter = $_GET['category'] ?? 'all';
$articlesSql = "SELECT a.*, u.name as author_name, u.verification_status FROM articles a JOIN users u ON a.author_id = u.id WHERE a.is_published = 1";
$articlesParams = [];
if ($categoryFilter !== 'all') { $articlesSql .= " AND a.category = ?"; $articlesParams[] = $categoryFilter; }
if ($searchQuery) { $articlesSql .= " AND (a.title LIKE ? OR a.excerpt LIKE ?)"; $articlesParams[] = "%$searchQuery%"; $articlesParams[] = "%$searchQuery%"; }
$articlesSql .= " ORDER BY a.published_at DESC LIMIT 50";
$articles = db_get_rows($articlesSql, $articlesParams);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?=APP_NAME?> - <?=ucfirst($page)?></title>
    <meta name="description" content="SmartFarm Kenya connects farmers directly with buyers. Trade fresh produce securely with ESCROW protection. Join Kenya's premier agricultural marketplace.">
    <meta name="keywords" content="Kenya farming, agricultural marketplace, buy farm produce, sell crops Kenya, ESCROW farming, SmartFarm Kenya">
    <meta property="og:title" content="SmartFarm Kenya - Empowering Farmers to Trade Smarter">
    <meta property="og:description" content="Connect directly with buyers. Secure ESCROW payments. Expert advisory. Join today.">
    <meta property="og:type" content="website">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🌱</text></svg>">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --p: #1B4332;
            --p-light: #2D6A4F;
            --a: #52B788;
            --a-light: #D8F3DC;
            --bg: #F9FBF9;
            --surface: #FFFFFF;
            --text-main: #111827;
            --text-muted: #6B7280;
            --border: #E5E7EB;
            --radius-sm: 8px;
            --radius-md: 12px;
            --radius-lg: 16px;
            --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            --transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        html, body { overflow-x: hidden; }

        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: var(--bg);
            color: var(--text-main);
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }

        .main-content { flex: 1; }

        /* --- Navbar --- */
        .navbar {
            background: rgba(255, 255, 255, 0.85);
            backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--border);
            position: sticky;
            top: 0;
            z-index: 1000;
            transition: var(--transition);
        }
        .nav-container {
            max-width: 1280px;
            margin: 0 auto;
            padding: 0 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            height: 72px;
        }
        .logo { display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .logo-icon {
            width: 40px; height: 40px;
            background: linear-gradient(135deg, var(--p), var(--a));
            border-radius: var(--radius-sm);
            display: flex; align-items: center; justify-content: center;
            color: #fff; font-size: 1.2rem;
        }
        .logo-text { font-size: 1.4rem; font-weight: 800; color: var(--p); letter-spacing: -0.5px; }
        .logo-text span { color: var(--a); }

        .nav-links { display: flex; gap: 0.5rem; align-items: center; }
        .nav-link {
            padding: 0.5rem 1rem; text-decoration: none;
            color: var(--text-muted); font-weight: 600; font-size: 0.9rem;
            border-radius: var(--radius-sm); transition: var(--transition);
        }
        .nav-link:hover, .nav-link.active { color: var(--p); background: var(--a-light); }

        .btn-login-nav {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 0.6rem 1.5rem; background: var(--p); color: #fff;
            text-decoration: none; border-radius: var(--radius-sm);
            font-weight: 600; font-size: 0.9rem; transition: var(--transition);
            box-shadow: var(--shadow-sm);
        }
        .btn-login-nav:hover { background: var(--p-light); transform: translateY(-1px); box-shadow: var(--shadow-md); }

        /* --- Market Price Ticker --- */
        .price-ticker {
            background: linear-gradient(90deg, #1B4332, #2D6A4F);
            color: #fff;
            height: 38px;
            display: flex;
            align-items: center;
            overflow: hidden;
            position: relative;
            font-size: 0.8rem;
            font-weight: 500;
            border-bottom: 1px solid rgba(255,255,255,0.08);
            z-index: 999;
        }
        .ticker-label {
            background: #52B788;
            color: #1B4332;
            padding: 0 1rem;
            height: 100%;
            display: flex;
            align-items: center;
            gap: 6px;
            font-weight: 800;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            white-space: nowrap;
            flex-shrink: 0;
            z-index: 2;
            position: relative;
        }
        .ticker-label::after {
            content: '';
            position: absolute;
            right: -10px;
            top: 0;
            width: 20px;
            height: 100%;
            background: linear-gradient(90deg, #52B788, transparent);
        }
        .ticker-track-wrapper { flex: 1; overflow: hidden; position: relative; height: 100%; }
        .ticker-track {
            display: flex; align-items: center; height: 100%;
            animation: scrollTicker 60s linear infinite;
            white-space: nowrap; padding-left: 20px;
        }
        .price-ticker:hover .ticker-track { animation-play-state: paused; }
        .ticker-item {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 0 1.5rem; border-right: 1px solid rgba(255,255,255,0.1);
            color: #fff; text-decoration: none;
            transition: color 0.2s ease;
            height: 100%; cursor: pointer;
        }
        .ticker-item:hover { color: #95D5B2; }
        .ticker-crop { font-weight: 700; color: #fff; }
        .ticker-unit { color: rgba(255,255,255,0.55); font-size: 0.7rem; font-weight: 400; }
        .ticker-price { font-weight: 700; color: #fff; }
        .ticker-trend { font-size: 0.65rem; padding: 0.1rem 0.35rem; border-radius: 3px; font-weight: 800; }
        .trend-up { color: #52B788; }
        .trend-down { color: #FF6B6B; }
        .trend-stable { color: rgba(255,255,255,0.4); }
        .ticker-updated {
            padding: 0 1rem; font-size: 0.7rem;
            color: rgba(255,255,255,0.55);
            white-space: nowrap;
            border-left: 1px solid rgba(255,255,255,0.1);
            height: 100%; display: flex; align-items: center; gap: 6px;
            flex-shrink: 0;
        }
        @keyframes scrollTicker {
            0% { transform: translateX(0); }
            100% { transform: translateX(-50%); }
        }

        /* --- Hero --- */
        .hero {
            position: relative;
            background: linear-gradient(135deg, rgba(27, 67, 50, 0.9) 0%, rgba(45, 106, 79, 0.8) 100%),
                        url('https://images.unsplash.com/photo-1625246333195-78d9c38ad449?q=80&w=2070&auto=format&fit=crop');
            background-size: cover; background-position: center;
            min-height: 85vh;
            display: flex; align-items: center; justify-content: center;
            text-align: center; color: #fff; padding: 2rem;
        }
        .hero-content { max-width: 800px; animation: fadeUp 0.8s ease-out; width: 100%; }
        .hero-badge {
            display: inline-block; padding: 0.4rem 1rem;
            background: rgba(255, 255, 255, 0.15);
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 50px; font-size: 0.85rem; font-weight: 600;
            margin-bottom: 1.5rem; backdrop-filter: blur(4px);
        }
        .hero h1 {
            font-size: 3.5rem; font-weight: 800; line-height: 1.1;
            margin-bottom: 1.5rem; letter-spacing: -1px;
        }
        .hero p { font-size: 1.2rem; opacity: 0.9; margin-bottom: 2.5rem; font-weight: 400; }

        .hero-search {
            display: flex; gap: 0.5rem; background: rgba(255, 255, 255, 0.95);
            padding: 0.5rem; border-radius: var(--radius-lg);
            max-width: 600px; margin: 0 auto 2rem; box-shadow: var(--shadow-lg);
            width: 100%;
        }
        .hero-search input {
            flex: 1; border: none; outline: none; padding: 0.8rem 1rem;
            font-size: 1rem; font-family: inherit; background: transparent;
            min-width: 0;
        }
        .hero-search button {
            padding: 0.8rem 1.5rem; background: var(--p); color: #fff;
            border: none; border-radius: var(--radius-md);
            font-weight: 600; cursor: pointer; transition: var(--transition);
            white-space: nowrap;
        }
        .hero-search button:hover { background: var(--p-light); }
        .hero-buttons { display: flex; gap: 1rem; justify-content: center; flex-wrap: wrap; }

        /* --- Trust Bar --- */
        .trust-bar { background: var(--surface); border-bottom: 1px solid var(--border); padding: 1rem 2rem; }
        .trust-inner {
            max-width: 1280px; margin: 0 auto;
            display: flex; justify-content: center; gap: 2.5rem;
            flex-wrap: wrap; align-items: center;
        }
        .trust-item {
            display: flex; align-items: center; gap: 8px;
            font-size: 0.85rem; color: var(--text-muted); font-weight: 500;
        }
        .trust-item i { color: var(--a); font-size: 1rem; }

        /* --- Stats --- */
        .stats-section { background: var(--surface); border-bottom: 1px solid var(--border); padding: 2.5rem 2rem; }
        .stats-grid {
            max-width: 1280px; margin: 0 auto;
            display: grid; grid-template-columns: repeat(4, 1fr);
            gap: 2rem; text-align: center;
        }
        .stat-item { display: flex; flex-direction: column; align-items: center; gap: 0.5rem; }
        .stat-icon { font-size: 1.5rem; color: var(--a); margin-bottom: 0.5rem; }
        .stat-number { font-size: 2.2rem; font-weight: 800; color: var(--p); line-height: 1; }
        .stat-label { color: var(--text-muted); font-size: 0.9rem; font-weight: 500; }

        /* --- Compare (Why SmartFarm vs Brokers) --- */
        .compare-section { background: var(--surface); border-bottom: 1px solid var(--border); padding: 3rem 2rem; }
        .compare-inner { max-width: 1000px; margin: 0 auto; }
        .compare-title { text-align: center; font-size: 1.6rem; font-weight: 800; color: var(--p); margin-bottom: 0.5rem; }
        .compare-sub { text-align: center; color: var(--text-muted); font-size: 0.95rem; margin-bottom: 2rem; }
        .compare-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; }
        .compare-col { padding: 1.5rem; border-radius: var(--radius-lg); border: 1px solid var(--border); }
        .compare-col.bad { background: #FEF2F2; border-color: #FECACA; }
        .compare-col.good { background: var(--a-light); border-color: var(--a); }
        .compare-col h4 { font-size: 1rem; font-weight: 700; margin-bottom: 1rem; display: flex; align-items: center; gap: 8px; }
        .compare-col.bad h4 { color: #991B1B; }
        .compare-col.good h4 { color: var(--p); }
        .compare-col ul { list-style: none; }
        .compare-col li { font-size: 0.88rem; padding: 0.5rem 0; display: flex; gap: 8px; align-items: flex-start; color: var(--text-main); }
        .compare-col.bad li i { color: #EF4444; margin-top: 4px; }
        .compare-col.good li i { color: #059669; margin-top: 4px; }

        /* --- Recently Sold --- */
        .recently-sold-section { background: var(--bg); padding: 3rem 2rem; border-bottom: 1px solid var(--border); }
        .recently-sold-inner { max-width: 1280px; margin: 0 auto; }
        .recently-sold-header {
            display: flex; align-items: center; justify-content: space-between;
            margin-bottom: 1.5rem; flex-wrap: wrap; gap: 1rem;
        }
        .recently-sold-title {
            font-size: 1.1rem; font-weight: 700; color: var(--p);
            display: flex; align-items: center; gap: 8px;
        }
        .live-pulse {
            width: 8px; height: 8px; background: #10B981; border-radius: 50%;
            animation: pulse 2s infinite;
        }
        @keyframes pulse {
            0%, 100% { opacity: 1; box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.5); }
            50% { opacity: 0.8; box-shadow: 0 0 0 8px rgba(16, 185, 129, 0); }
        }
        .recently-sold-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 1rem; }
        .sold-card {
            background: var(--surface); border: 1px solid var(--border);
            border-radius: var(--radius-md); padding: 1rem;
            display: flex; align-items: center; gap: 0.8rem;
            transition: var(--transition);
        }
        .sold-card:hover { border-color: var(--a); box-shadow: var(--shadow-sm); }
        .sold-avatar {
            width: 40px; height: 40px; border-radius: 50%;
            background: var(--a-light); color: var(--p);
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: 0.9rem; flex-shrink: 0;
        }
        .sold-info { flex: 1; min-width: 0; }
        .sold-product { font-weight: 700; font-size: 0.9rem; color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sold-meta { font-size: 0.75rem; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sold-price { font-weight: 700; color: var(--p); font-size: 0.85rem; white-space: nowrap; }

        /* --- Sections & Feature Cards --- */
        .section { padding: 5rem 2rem; max-width: 1280px; margin: 0 auto; }
        .section-header { text-align: center; margin-bottom: 3rem; }
        .section-title { font-size: 2.2rem; font-weight: 800; color: var(--p); letter-spacing: -0.5px; }
        .section-subtitle { color: var(--text-muted); font-size: 1.1rem; margin-top: 0.5rem; }

        .card-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem; }
        .feature-card {
            background: var(--surface); padding: 2rem;
            border-radius: var(--radius-lg); border: 1px solid var(--border);
            transition: var(--transition); position: relative; overflow: hidden;
            cursor: pointer;
        }
        .feature-card::before {
            content: ''; position: absolute; top: 0; left: 0; width: 100%; height: 4px;
            background: var(--a); transform: scaleX(0); transform-origin: left;
            transition: transform 0.3s ease;
        }
        .feature-card:hover { transform: translateY(-5px); box-shadow: var(--shadow-lg); border-color: transparent; }
        .feature-card:hover::before { transform: scaleX(1); }
        .feature-icon {
            width: 48px; height: 48px; border-radius: var(--radius-md);
            background: var(--a-light); color: var(--p);
            display: flex; align-items: center; justify-content: center;
            font-size: 1.5rem; margin-bottom: 1.5rem;
        }
        .feature-card h3 { font-size: 1.2rem; font-weight: 700; margin-bottom: 0.5rem; color: var(--p); }
        .feature-card p { color: var(--text-muted); font-size: 0.95rem; }

        /* --- How It Works --- */
        .how-it-works { background: var(--surface); border-top: 1px solid var(--border); border-bottom: 1px solid var(--border); }
        .steps-grid {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 2rem; max-width: 1000px; margin: 0 auto; text-align: center;
        }
        .step-number {
            width: 60px; height: 60px;
            background: var(--a-light); color: var(--p);
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.5rem; font-weight: 800;
            margin: 0 auto 1rem;
        }
        .step-title { font-size: 1.1rem; font-weight: 700; margin-bottom: 0.5rem; color: var(--p); }
        .step-desc { color: var(--text-muted); font-size: 0.95rem; }

        /* --- Testimonials --- */
        .testimonial-quote { font-style: italic; color: var(--text-muted); margin-bottom: 1.5rem; line-height: 1.7; }
        .testimonial-avatar {
            width: 40px; height: 40px;
            background: var(--a-light); border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            color: var(--p); font-weight: 700; flex-shrink: 0;
        }
        .testimonial-name { font-weight: 700; font-size: 0.9rem; color: var(--text-main); }
        .testimonial-role { font-size: 0.8rem; color: var(--text-muted); }

        /* --- FAQ --- */
        .faq-list { max-width: 800px; margin: 0 auto; }
        .faq-item {
            background: var(--surface); border: 1px solid var(--border);
            border-radius: var(--radius-md); margin-bottom: 0.8rem;
            overflow: hidden; transition: var(--transition);
        }
        .faq-item:hover { border-color: var(--a); }
        .faq-question {
            padding: 1.2rem 1.5rem; cursor: pointer;
            display: flex; justify-content: space-between; align-items: center;
            font-weight: 600; font-size: 0.95rem; color: var(--text-main);
            user-select: none; transition: var(--transition);
        }
        .faq-question:hover { color: var(--p); }
        .faq-icon { color: var(--a); transition: transform 0.3s ease; font-size: 1rem; }
        .faq-item.open .faq-icon { transform: rotate(45deg); }
        .faq-answer {
            max-height: 0; overflow: hidden;
            transition: max-height 0.3s ease, padding 0.3s ease;
            padding: 0 1.5rem; color: var(--text-muted);
            font-size: 0.9rem; line-height: 1.7;
        }
        .faq-item.open .faq-answer { max-height: 500px; padding: 0 1.5rem 1.2rem; }

        /* --- CTA Banner --- */
        .cta-banner {
            background: linear-gradient(135deg, var(--p), var(--a));
            padding: 4rem 2rem; text-align: center; color: #fff;
        }
        .cta-banner h2 { font-size: 2.2rem; font-weight: 800; margin-bottom: 1rem; }
        .cta-banner p { font-size: 1.1rem; opacity: 0.9; margin-bottom: 2rem; max-width: 700px; margin-left: auto; margin-right: auto; }
        .cta-buttons { display: flex; gap: 1rem; justify-content: center; flex-wrap: wrap; }
        .cta-guarantees { display: flex; gap: 1.5rem; justify-content: center; margin-top: 2rem; flex-wrap: wrap; }
        .cta-guarantee { display: flex; align-items: center; gap: 6px; font-size: 0.8rem; color: rgba(255,255,255,0.85); }

        /* --- Buttons --- */
        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            padding: 0.8rem 1.8rem; border-radius: var(--radius-md);
            font-weight: 600; font-size: 0.95rem; font-family: inherit;
            border: none; cursor: pointer; transition: var(--transition); text-decoration: none;
        }
        .btn-primary { background: var(--p); color: #fff; }
        .btn-primary:hover { background: var(--p-light); transform: translateY(-2px); box-shadow: var(--shadow-md); }
        .btn-secondary { background: #fff; color: var(--p); border: 1px solid var(--border); }
        .btn-secondary:hover { background: var(--bg); border-color: var(--a); }
        .btn-block { width: 100%; }

        /* --- FORMS (responsive) --- */
        .form-container {
            max-width: 480px;
            margin: 3rem auto;
            background: var(--surface);
            padding: 2.5rem;
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-lg);
            border: 1px solid var(--border);
            width: calc(100% - 2rem);
            box-sizing: border-box;
        }
        .form-group { margin-bottom: 1.2rem; }
        .form-group label { display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 0.85rem; color: var(--text-main); }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%; padding: 0.8rem 1rem; border: 1px solid var(--border);
            border-radius: var(--radius-sm); font-size: 0.95rem; font-family: inherit;
            background: var(--bg); transition: var(--transition);
            box-sizing: border-box;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none; border-color: var(--a); background: #fff; box-shadow: 0 0 0 3px var(--a-light);
        }

        /* --- Marketplace --- */
        .filter-bar {
            display: flex; gap: 1rem; flex-wrap: wrap; margin-bottom: 2rem;
            padding: 1rem; background: var(--surface);
            border-radius: var(--radius-lg);
            border: 1px solid var(--border); align-items: center;
        }
        .filter-bar select, .filter-bar input {
            padding: 0.7rem 1rem; border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            font-family: inherit; font-size: 0.9rem; background: var(--bg);
        }

        /* --- Verified badge --- */
        .verified-badge {
            display: inline-flex; align-items: center; gap: 3px;
            color: #059669; font-size: 0.7rem; font-weight: 700;
        }

        /* --- Footer --- */
        .footer { background: var(--p); color: #fff; padding: 4rem 2rem 2rem; margin-top: auto; }
        .footer-grid { max-width: 1280px; margin: 0 auto; display: grid; grid-template-columns: 2fr 1fr 1fr 1.5fr; gap: 3rem; }
        .footer-col h4 { font-size: 1rem; font-weight: 700; margin-bottom: 1.5rem; color: #fff; }
        .footer-col ul { list-style: none; }
        .footer-col ul li { margin-bottom: 0.8rem; }
        .footer-col ul li a { color: rgba(255,255,255,0.7); text-decoration: none; font-size: 0.9rem; transition: var(--transition); }
        .footer-col ul li a:hover { color: #fff; padding-left: 4px; }
        .footer-bottom {
            max-width: 1280px; margin: 3rem auto 0; padding-top: 2rem;
            border-top: 1px solid rgba(255,255,255,0.1);
            display: flex; justify-content: space-between; align-items: center;
            font-size: 0.85rem; color: rgba(255,255,255,0.6);
            flex-wrap: wrap; gap: 1rem;
        }

        /* --- Floating Buttons --- */
        .fab-whatsapp {
            position: fixed; bottom: 20px; right: 20px;
            background: #25D366; color: #fff;
            width: 60px; height: 60px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.8rem;
            box-shadow: 0 4px 12px rgba(37, 211, 102, 0.4);
            z-index: 9999; transition: transform 0.2s, box-shadow 0.2s;
            text-decoration: none;
        }
        .fab-whatsapp:hover { transform: scale(1.1); box-shadow: 0 6px 20px rgba(37, 211, 102, 0.6); color: #fff; }
        .fab-top {
            position: fixed; bottom: 90px; right: 25px;
            background: var(--p); color: #fff;
            width: 50px; height: 50px; border-radius: 50%;
            border: none; cursor: pointer;
            display: none; align-items: center; justify-content: center;
            font-size: 1.2rem;
            box-shadow: 0 4px 12px rgba(0,0,0,0.2);
            z-index: 9998; transition: transform 0.2s;
        }
        .fab-top:hover { transform: translateY(-3px); }
        .fab-top.show { display: flex; }

        /* --- Modals --- */
        .modal {
            display: none; position: fixed; top: 0; left: 0;
            width: 100%; height: 100%;
            background: rgba(0,0,0,0.5); backdrop-filter: blur(4px);
            z-index: 2000; align-items: center; justify-content: center;
            padding: 1rem;
        }
        .modal.show { display: flex; }
        .modal-content {
            background: var(--surface); border-radius: var(--radius-lg);
            max-width: 700px; width: 100%; max-height: 85vh;
            overflow-y: auto; padding: 2rem; position: relative;
            box-shadow: var(--shadow-lg); animation: scaleIn 0.3s ease;
        }
        .modal-close {
            position: absolute; top: 1rem; right: 1rem;
            background: var(--bg); border: none;
            width: 32px; height: 32px; border-radius: 50%;
            font-size: 1rem; cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: var(--transition);
        }
        .modal-close:hover { background: #EF4444; color: #fff; }

        .msg { padding: 1rem; border-radius: var(--radius-sm); margin-bottom: 1.5rem; font-weight: 500; font-size: 0.9rem; border-left: 4px solid; }
        .msg-success { background: #D1FAE5; border-color: #10B981; color: #065F46; }
        .msg-error { background: #FEE2E2; border-color: #EF4444; color: #991B1B; }
        .msg-info { background: #FFF8E1; border-color: #F59E0B; color: #92400E; }

        /* --- Search results dropdown --- */
        .search-results {
            display: none; position: absolute; top: 100%; left: 0; right: 0;
            background: #fff; border: 1px solid var(--border); border-radius: var(--radius-sm);
            max-height: 400px; overflow-y: auto; z-index: 1001;
            box-shadow: var(--shadow-lg); margin-top: 4px;
        }
        .sr-item {
            padding: 1rem; border-bottom: 1px solid var(--border);
            cursor: pointer; transition: var(--transition);
            display: flex; align-items: center; gap: 1rem;
        }
        .sr-item:hover { background: var(--bg); }
        .sr-empty { padding: 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem; }

        @keyframes fadeUp { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes scaleIn { from { opacity: 0; transform: scale(0.95); } to { opacity: 1; transform: scale(1); } }

        /* --- Responsive --- */
        @media (max-width: 768px) {
            .nav-container { padding: 0 1rem; }
            .hero h1 { font-size: 2.2rem; }
            .hero p { font-size: 1rem; }
            .hero-search { flex-direction: column; }
            .hero-search button { width: 100%; }
            .stats-grid { grid-template-columns: 1fr 1fr; }
            .footer-grid { grid-template-columns: 1fr; gap: 2rem; }
            .footer-bottom { flex-direction: column; text-align: center; }
            .nav-links { display: none; }
            .nav-links.show {
                display: flex; flex-direction: column;
                position: absolute; top: 72px; left: 0; right: 0;
                background: #fff; padding: 1rem;
                box-shadow: var(--shadow-md); z-index: 1002;
            }
            .menu-toggle { display: block !important; }

            .price-ticker { height: 34px; font-size: 0.72rem; }
            .ticker-item { padding: 0 1rem; gap: 6px; }
            .ticker-updated { display: none; }
            .ticker-track { animation-duration: 40s; }

            .cta-banner h2 { font-size: 1.6rem; }
            .section-title { font-size: 1.6rem; }
            .section { padding: 3rem 1rem; }
            .compare-grid { grid-template-columns: 1fr; }
            .trust-inner { gap: 1rem; }
            .modal-content { padding: 1.5rem; }
        }

        @media (max-width: 500px) {
            .form-container {
                margin: 1.5rem auto;
                padding: 1.5rem 1.25rem;
                border-radius: var(--radius-md);
            }
            .hero-search { padding: 0.4rem; }
            .hero-search input { padding: 0.7rem 0.8rem; font-size: 0.95rem; }
            .hero-search button { padding: 0.7rem 1rem; }
        }
    </style>
</head>
<body>

<?php if(!empty($marketPrices)): ?>
<div class="price-ticker">
    <div class="ticker-label">
        <i class="fas fa-chart-line"></i> Live Market
    </div>
    <div class="ticker-track-wrapper">
        <div class="ticker-track">
            <?php
            $tickerItems = array_merge($marketPrices, $marketPrices);
            foreach($tickerItems as $mp):
                $midpoint = ($mp['min_price'] + $mp['max_price']) / 2;
                $trend = 'stable'; $trendIcon = '—';
                if ($mp['avg_price'] > $midpoint * 1.02) { $trend = 'up'; $trendIcon = '▲'; }
                elseif ($mp['avg_price'] < $midpoint * 0.98) { $trend = 'down'; $trendIcon = '▼'; }
                $priceDisplay = 'KES ' . number_format($mp['min_price'], 0) . '–' . number_format($mp['max_price'], 0);
            ?>
                <a href="?page=marketplace&search=<?=urlencode($mp['product_name'])?>" class="ticker-item" title="<?=htmlspecialchars($mp['product_name'])?> in <?=htmlspecialchars($mp['county'])?>">
                    <span class="ticker-crop"><?=htmlspecialchars($mp['product_name'])?></span>
                    <span class="ticker-price"><?=$priceDisplay?></span>
                    <span class="ticker-unit">/ <?=htmlspecialchars($mp['unit'])?></span>
                    <span class="ticker-trend trend-<?=$trend?>"><?=$trendIcon?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="ticker-updated">
        <i class="fas fa-sync-alt"></i> <?=$lastUpdateText?>
    </div>
</div>
<?php endif; ?>

<div class="main-content">
    <nav class="navbar">
        <div class="nav-container">
            <a href="?page=home" class="logo">
                <div class="logo-icon"><i class="fas fa-seedling"></i></div>
                <div class="logo-text">Smart<span>Farm</span></div>
            </a>
            <button class="menu-toggle" onclick="toggleMenu()" style="display:none;background:none;border:none;font-size:1.5rem;color:var(--p);cursor:pointer"><i class="fas fa-bars"></i></button>
            <div class="nav-links" id="navLinks">
                <a href="?page=home" class="nav-link <?=$page==='home'?'active':''?>">Home</a>
                <a href="?page=marketplace" class="nav-link <?=$page==='marketplace'?'active':''?>">Marketplace</a>
                <a href="?page=advice" class="nav-link <?=$page==='advice'?'active':''?>">Advisory</a>
                <?php if(!$isLoggedIn): ?>
                    <a href="<?=$signupUrl?>" class="nav-link">Sign Up</a>
                    <a href="<?=$loginUrl?>" class="btn-login-nav">
                        <i class="fas fa-sign-in-alt"></i> Login
                    </a>
                <?php else: ?>
                    <a href="<?=in_array($role, ['admin', 'super_admin'], true) ? 'super_admin_dashboard.php' : 'dashboard.php'?>" class="btn-login-nav">
                        <i class="fas fa-tachometer-alt"></i> Dashboard
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </nav>

    <?php if($page==='home'): ?>
    <section class="hero">
        <div class="hero-content">
            <div class="hero-badge">🌱 Kenya's Premier Agricultural Ecosystem</div>
            <h1>Empowering Kenyan Farmers to Trade Smarter</h1>
            <p>Connect directly with buyers, access expert advisory, and grow your agribusiness with secure ESCROW-protected payments. No brokers. No middlemen. Just fair prices.</p>

            <div class="hero-search">
                <input type="text" placeholder="Search for maize, tomatoes, livestock..." id="heroSearchInput">
                <button onclick="window.location.href='?page=marketplace&search=' + encodeURIComponent(document.getElementById('heroSearchInput').value)"><i class="fas fa-search"></i> Search</button>
            </div>

            <div class="hero-buttons">
                <a href="<?=$signupUrl?>" class="btn btn-primary" style="background:#fff;color:var(--p)">Join the Network — Free</a>
                <a href="?page=marketplace" class="btn btn-secondary" style="background:rgba(255,255,255,0.1);color:#fff;border-color:rgba(255,255,255,0.3)">Explore Marketplace</a>
            </div>
        </div>
    </section>

    <!-- ============ TRUST BAR ============ -->
    <div class="trust-bar">
        <div class="trust-inner">
            <div class="trust-item"><i class="fas fa-shield-alt"></i> ESCROW Protected Payments</div>
            <div class="trust-item"><i class="fas fa-check-circle"></i> <?=number_format($stats['verified_users'])?> Verified Farmers</div>
            <div class="trust-item"><i class="fas fa-lock"></i> M-Pesa Secured</div>
            <div class="trust-item"><i class="fas fa-headset"></i> 24/7 Support</div>
            <div class="trust-item"><i class="fas fa-money-bill-wave"></i> No Hidden Fees</div>
        </div>
    </div>

    <section class="stats-section">
        <div class="stats-grid">
            <div class="stat-item">
                <div class="stat-icon"><i class="fas fa-users"></i></div>
                <div class="stat-number"><?=$stats['total_users']?>+</div>
                <div class="stat-label">Active Users</div>
            </div>
            <div class="stat-item">
                <div class="stat-icon"><i class="fas fa-box"></i></div>
                <div class="stat-number"><?=$stats['total_products']?>+</div>
                <div class="stat-label">Products Listed</div>
            </div>
            <div class="stat-item">
                <div class="stat-icon"><i class="fas fa-handshake"></i></div>
                <div class="stat-number"><?=$stats['total_orders']?>+</div>
                <div class="stat-label">Successful Orders</div>
            </div>
            <div class="stat-item">
                <div class="stat-icon"><i class="fas fa-map-marker-alt"></i></div>
                <div class="stat-number">47</div>
                <div class="stat-label">Counties Covered</div>
            </div>
        </div>
    </section>

    <!-- ============ WHY SMARTFARM VS BROKERS ============ -->
    <section class="compare-section">
        <div class="compare-inner">
            <h2 class="compare-title">Why Farmers Are Leaving Brokers Behind</h2>
            <p class="compare-sub">The difference is real, and it shows up in your earnings.</p>
            <div class="compare-grid">
                <div class="compare-col bad">
                    <h4><i class="fas fa-times-circle"></i> Selling Through Brokers</h4>
                    <ul>
                        <li><i class="fas fa-times"></i> Prices set by middlemen — often 40-60% below market</li>
                        <li><i class="fas fa-times"></i> No visibility into where your produce goes</li>
                        <li><i class="fas fa-times"></i> Payment delayed or disputed with no recourse</li>
                        <li><i class="fas fa-times"></i> No record of transactions or credit history</li>
                        <li><i class="fas fa-times"></i> You travel to markets and hope for the best</li>
                    </ul>
                </div>
                <div class="compare-col good">
                    <h4><i class="fas fa-check-circle"></i> Selling on SmartFarm</h4>
                    <ul>
                        <li><i class="fas fa-check"></i> You set your own price — no forced discounts</li>
                        <li><i class="fas fa-check"></i> Direct chat with verified buyers nationwide</li>
                        <li><i class="fas fa-check"></i> ESCROW holds payment before you dispatch</li>
                        <li><i class="fas fa-check"></i> Build a trade history that unlocks credit</li>
                        <li><i class="fas fa-check"></i> List from your farm — buyers come to you</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- ============ RECENTLY SOLD ============ -->
    <?php if(!empty($recentlySold)): ?>
    <section class="recently-sold-section">
        <div class="recently-sold-inner">
            <div class="recently-sold-header">
                <div class="recently-sold-title">
                    <span class="live-pulse"></span>
                    <i class="fas fa-check-circle"></i> Recently Sold — Live
                </div>
                <span style="font-size:0.8rem;color:var(--text-muted)">Real transactions happening on SmartFarm right now</span>
            </div>
            <div class="recently-sold-grid">
                <?php foreach($recentlySold as $order):
                    $buyerInitials = strtoupper(substr($order['buyer_name'], 0, 1) . (strpos($order['buyer_name'], ' ') !== false ? substr($order['buyer_name'], strpos($order['buyer_name'], ' ')+1, 1) : ''));
                ?>
                <div class="sold-card">
                    <div class="sold-avatar"><?=htmlspecialchars($buyerInitials)?></div>
                    <div class="sold-info">
                        <div class="sold-product"><?=htmlspecialchars($order['product_name'])?></div>
                        <div class="sold-meta">
                            <?=number_format($order['quantity'], 0)?> units · <?=timeAgo($order['ordered_at'])?>
                        </div>
                    </div>
                    <div class="sold-price">KES <?=number_format($order['unit_price'] * $order['quantity'], 0)?></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <section class="section">
        <div class="section-header">
            <h2 class="section-title">Everything You Need to Succeed</h2>
            <p class="section-subtitle">A complete suite of tools designed for the modern Kenyan farmer.</p>
        </div>
        <div class="card-grid">
            <div class="feature-card" onclick="location.href='?page=marketplace'">
                <div class="feature-icon"><i class="fas fa-store"></i></div>
                <h3>Secure Marketplace</h3>
                <p>Buy and sell farm produce with confidence. All transactions are protected by our ESCROW system — funds only release when the buyer confirms delivery.</p>
            </div>
            <div class="feature-card" onclick="location.href='?page=advice'">
                <div class="feature-icon"><i class="fas fa-book-open"></i></div>
                <h3>Expert Advisory Hub</h3>
                <p>Access a rich library of farming guides, pest control tips, and market trends curated by verified agricultural specialists.</p>
            </div>
            <div class="feature-card">
                <div class="feature-icon"><i class="fas fa-comments"></i></div>
                <h3>Direct Negotiation</h3>
                <p>Chat directly with buyers and sellers to negotiate prices, quantities, and delivery terms — no third parties involved.</p>
            </div>
            <div class="feature-card">
                <div class="feature-icon"><i class="fas fa-truck"></i></div>
                <h3>Nationwide Logistics</h3>
                <p>Track your deliveries from farm to market with our integrated logistics network spanning all 47 counties.</p>
            </div>
            <div class="feature-card">
                <div class="feature-icon"><i class="fas fa-mobile-alt"></i></div>
                <h3>M-Pesa & Bank Payments</h3>
                <p>Pay and get paid via M-Pesa, Airtel Money, or direct bank transfer. Fast, secure, and familiar.</p>
            </div>
            <div class="feature-card">
                <div class="feature-icon"><i class="fas fa-chart-line"></i></div>
                <h3>Live Market Prices</h3>
                <p>See real-time prices from markets across Kenya before you list or buy. Know your worth.</p>
            </div>
        </div>
    </section>

    <!-- ============ HOW IT WORKS ============ -->
    <section class="section how-it-works">
        <div class="section-header">
            <h2 class="section-title">How It Works</h2>
            <p class="section-subtitle">Get started in three simple steps.</p>
        </div>
        <div class="steps-grid">
            <div>
                <div class="step-number">1</div>
                <h3 class="step-title">Create a Free Account</h3>
                <p class="step-desc">Sign up in under a minute. No fees to join, no credit card required.</p>
            </div>
            <div>
                <div class="step-number">2</div>
                <h3 class="step-title">List or Browse Products</h3>
                <p class="step-desc">Farmers list their harvest. Buyers browse fresh produce directly from the source.</p>
            </div>
            <div>
                <div class="step-number">3</div>
                <h3 class="step-title">Trade with ESCROW Protection</h3>
                <p class="step-desc">Pay securely. Funds are only released when the buyer receives the goods.</p>
            </div>
        </div>
    </section>

    <!-- ============ TESTIMONIALS ============ -->
    <section class="section">
        <div class="section-header">
            <h2 class="section-title">Trusted by Farmers Across Kenya</h2>
            <p class="section-subtitle">Here is what our early users are saying.</p>
        </div>
        <div class="card-grid" style="max-width:1000px;margin:0 auto">
            <div class="feature-card" style="cursor:default">
                <div style="color:#F59E0B;font-size:1.2rem;margin-bottom:1rem">★★★★★</div>
                <p class="testimonial-quote">"I used to sell my tomatoes to brokers at a loss. Now I list them here and buyers come directly to my farm in Nakuru. The ESCROW system gives me peace of mind."</p>
                <div style="display:flex;align-items:center;gap:0.8rem">
                    <div class="testimonial-avatar">JK</div>
                    <div>
                        <div class="testimonial-name">John Kamau</div>
                        <div class="testimonial-role">Tomato Farmer, Nakuru</div>
                    </div>
                </div>
            </div>
            <div class="feature-card" style="cursor:default">
                <div style="color:#F59E0B;font-size:1.2rem;margin-bottom:1rem">★★★★★</div>
                <p class="testimonial-quote">"As a restaurant owner, I need consistent quality. Being able to negotiate directly with farmers and track delivery has transformed my supply chain."</p>
                <div style="display:flex;align-items:center;gap:0.8rem">
                    <div class="testimonial-avatar">MW</div>
                    <div>
                        <div class="testimonial-name">Mary Wanjiku</div>
                        <div class="testimonial-role">Restaurant Owner, Nairobi</div>
                    </div>
                </div>
            </div>
            <div class="feature-card" style="cursor:default">
                <div style="color:#F59E0B;font-size:1.2rem;margin-bottom:1rem">★★★★★</div>
                <p class="testimonial-quote">"The advisory hub alone is worth joining for. I learned better pest control methods and my maize yield increased by 30% this season."</p>
                <div style="display:flex;align-items:center;gap:0.8rem">
                    <div class="testimonial-avatar">PO</div>
                    <div>
                        <div class="testimonial-name">Peter Ochieng</div>
                        <div class="testimonial-role">Maize Farmer, Kisumu</div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ============ FAQ ============ -->
    <section class="section" style="background:var(--surface);border-top:1px solid var(--border);border-bottom:1px solid var(--border)">
        <div class="section-header">
            <h2 class="section-title">Frequently Asked Questions</h2>
            <p class="section-subtitle">Everything you need to know before you get started.</p>
        </div>
        <div class="faq-list">
            <div class="faq-item">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <span>Is SmartFarm free to use?</span>
                    <i class="fas fa-plus faq-icon"></i>
                </div>
                <div class="faq-answer">
                    Yes. Creating an account, browsing products, and listing your produce is completely free. We only charge a small ESCROW service fee when a transaction is completed, which covers payment processing and buyer protection.
                </div>
            </div>
            <div class="faq-item">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <span>How is SmartFarm different from brokers?</span>
                    <i class="fas fa-plus faq-icon"></i>
                </div>
                <div class="faq-answer">
                    Brokers buy from you at a price they set and resell at a profit — often 40–60% above what they paid you. On SmartFarm, you set your own price, communicate directly with buyers, and keep the full value of your produce. The platform only takes a small transaction fee to cover ESCROW protection and logistics — not a cut of your profit.
                </div>
            </div>
            <div class="faq-item">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <span>How does the ESCROW system protect me?</span>
                    <i class="fas fa-plus faq-icon"></i>
                </div>
                <div class="faq-answer">
                    When a buyer pays, their money is held securely by SmartFarm — not sent directly to the seller. The seller is notified to dispatch the goods. Once the buyer confirms receipt and quality, the funds are released to the seller. If there is a dispute, our team mediates before any money changes hands.
                </div>
            </div>
            <div class="faq-item">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <span>How do I get paid as a farmer?</span>
                    <i class="fas fa-plus faq-icon"></i>
                </div>
                <div class="faq-answer">
                    Once the buyer confirms they have received your produce and are satisfied, the ESCROW funds are released. You can receive payment via M-Pesa, Airtel Money, or direct bank transfer — whichever you prefer.
                </div>
            </div>
            <div class="faq-item">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <span>What if the buyer doesn't pay?</span>
                    <i class="fas fa-plus faq-icon"></i>
                </div>
                <div class="faq-answer">
                    With ESCROW, buyers must pay before the seller dispatches. The funds are held by SmartFarm until delivery is confirmed. This means sellers never have to worry about non-payment, and buyers never have to worry about not receiving their goods.
                </div>
            </div>
            <div class="faq-item">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <span>Which counties do you cover?</span>
                    <i class="fas fa-plus faq-icon"></i>
                </div>
                <div class="faq-answer">
                    We operate in all 47 counties of Kenya. Our logistics network handles deliveries nationwide, and you can filter products by your county to find local sellers.
                </div>
            </div>
        </div>
    </section>

    <!-- ============ BOTTOM CTA ============ -->
    <section class="cta-banner">
        <h2>Ready to Grow Your Agribusiness?</h2>
        <p>Join thousands of Kenyan farmers and buyers already trading on SmartFarm. No fees to join, no credit card required, and a verified buyer network waiting for your produce.</p>
        <div class="cta-buttons">
            <a href="<?=$signupUrl?>" class="btn" style="background:#fff;color:var(--p);font-weight:700"><i class="fas fa-user-plus"></i> Create Free Account</a>
            <a href="?page=marketplace" class="btn" style="background:rgba(255,255,255,0.15);color:#fff;border:1px solid rgba(255,255,255,0.4)"><i class="fas fa-store"></i> Browse First</a>
        </div>
        <div class="cta-guarantees">
            <div class="cta-guarantee"><i class="fas fa-shield-alt"></i> ESCROW Protected</div>
            <div class="cta-guarantee"><i class="fas fa-lock"></i> M-Pesa Secured</div>
            <div class="cta-guarantee"><i class="fas fa-check-circle"></i> Verified Buyers</div>
            <div class="cta-guarantee"><i class="fas fa-headset"></i> 24/7 Support</div>
        </div>
    </section>

    <?php elseif($page==='signup'): ?>
    <div class="form-container">
        <h2 style="font-size:1.8rem;margin-bottom:0.5rem;color:var(--p)">Create Your Account</h2>
        <p style="color:var(--text-muted);margin-bottom:2rem;font-size:0.95rem">Join thousands of Kenyan farmers and buyers. Free forever, no credit card.</p>
        <?php if($error) echo showMsg($error,'error'); ?>
        <form method="POST" id="signupForm">
            <input type="hidden" name="action" value="signup">
            <input type="hidden" name="redirect" value="<?=htmlspecialchars($redirectParam)?>">
            <input type="hidden" name="redirect_id" value="<?=htmlspecialchars($redirectId)?>">
            <div class="form-group"><label>Full Name</label><input type="text" name="name" required placeholder="e.g., John Kamau" value="<?=htmlspecialchars($_POST['name'] ?? '')?>"></div>
            <div class="form-group"><label>Email Address</label><input type="email" name="email" required placeholder="john@example.com" value="<?=htmlspecialchars($_POST['email'] ?? '')?>"></div>
            <div class="form-group"><label>Phone Number</label><input type="tel" name="phone" required placeholder="0712 345 678" value="<?=htmlspecialchars($_POST['phone'] ?? '')?>"></div>
            <div class="form-group">
                <label>County</label>
                <select name="location" required>
                    <option value="">Select your county</option>
                    <?php foreach(kenyaCounties() as $c): ?>
                        <option value="<?=htmlspecialchars($c)?>" <?=($_POST['location']??'')===$c?'selected':''?>><?=htmlspecialchars($c)?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Password</label>
                <div style="position:relative;">
                    <input type="password" name="password" id="password" required minlength="6" style="padding-right:40px;">
                    <button type="button" onclick="togglePassword('password')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; width:auto; padding:0;">
                        <i class="fas fa-eye" id="password-icon" style="color:#666;"></i>
                    </button>
                </div>
            </div>
            <div class="form-group">
                <label>Confirm Password</label>
                <div style="position:relative;">
                    <input type="password" name="confirm_password" id="confirm_password" required minlength="6" style="padding-right:40px;">
                    <button type="button" onclick="togglePassword('confirm_password')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; width:auto; padding:0;">
                         <i class="fas fa-eye" id="confirm_password-icon" style="color:#666;"></i>
                    </button>
                </div>
                <small id="passwordMatchMsg" style="display:none;font-size:0.8rem;margin-top:0.35rem"></small>
            </div>
            <!-- Role selector intentionally removed — administrator assigns roles -->
            <button type="submit" class="btn btn-primary btn-block" style="margin-top:1rem">Create Free Account</button>
            <p style="text-align:center;margin-top:1.5rem;font-size:0.9rem;color:var(--text-muted)">Already have an account? <a href="<?=$loginUrl?>" style="color:var(--p);font-weight:600;text-decoration:none">Log in here</a></p>
        </form>
    </div>

    <?php elseif($page==='login'): ?>
    <div class="form-container">
        <h2 style="font-size:1.8rem;margin-bottom:0.5rem;color:var(--p)">Welcome Back</h2>
        <p style="color:var(--text-muted);margin-bottom:2rem;font-size:0.95rem">Sign in with your email, phone, or full name.</p>

        <?php if($__maintenanceOn): ?>
            <div class="msg msg-info">
                <i class="fas fa-tools"></i> <strong>Maintenance in progress.</strong><br>
                <small>Only administrators can sign in right now.</small>
            </div>
        <?php endif; ?>

        <?php if(!empty($_GET['msg'])) echo showMsg(htmlspecialchars($_GET['msg'])); ?>
        <?php if($error) echo showMsg($error,'error'); ?>

        <form method="POST">
    <input type="hidden" name="action" value="login">
    <input type="hidden" name="redirect" value="<?=htmlspecialchars($redirectParam)?>">
    <input type="hidden" name="redirect_id" value="<?=htmlspecialchars($redirectId)?>">

    <div class="form-group">
        <label>Email, Phone or Full Name</label>
        <input type="text" name="name" required placeholder="e.g., john@example.com or 0712345678" value="<?=htmlspecialchars($_POST['name'] ?? '')?>">
    </div>

    <div class="form-group">
        <label>Password</label>
        <input type="password" name="password" required placeholder="Enter your password">
    </div>

    <div style="text-align:right; margin-top:-8px; margin-bottom:12px;">
        <a href="forgot_password.php" style="font-size:13px; color:var(--p); font-weight:600; text-decoration:none;">
            Forgot password?
        </a>
    </div>

    <button type="submit" class="btn btn-primary btn-block" style="margin-top:1rem">
        <i class="fas fa-sign-in-alt"></i> Log In
    </button>

    <p style="text-align:center;margin-top:1.5rem;font-size:0.9rem;color:var(--text-muted)">
        Don't have an account? 
        <a href="<?=$signupUrl?>" style="color:var(--p);font-weight:600;text-decoration:none">Sign up free</a>
    </p>
</form>
    </div>

    <?php elseif($page==='marketplace'): ?>
    <div style="max-width:1280px;margin:2rem auto;padding:0 2rem">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:2rem;flex-wrap:wrap;gap:1rem">
            <div>
                <h1 style="font-size:2rem;font-weight:800;color:var(--p)">Marketplace</h1>
                <p style="color:var(--text-muted);font-size:0.95rem">Browse fresh produce and inputs from verified farmers across Kenya.</p>
            </div>
            <?php if($isLoggedIn): ?>
                <button class="btn btn-primary" onclick="showAPM()"><i class="fas fa-plus"></i> List a Product</button>
            <?php endif; ?>
        </div>

        <?php if($message) echo showMsg($message); ?>
        <?php if($error) echo showMsg($error,'error'); ?>

        <div class="filter-bar">
            <select id="cf" onchange="filterMP()" style="flex:1;min-width:150px">
                <option value="all">All Categories</option>
                <option value="crops">🌾 Crops</option>
                <option value="livestock">🐄 Livestock</option>
                <option value="inputs">🧪 Inputs</option>
                <option value="equipment">🚜 Equipment</option>
            </select>
            <select id="lf" onchange="filterMP()" style="flex:1;min-width:150px">
                <option value="all">All Locations</option>
                <option value="Nairobi">Nairobi</option>
                <option value="Kiambu">Kiambu</option>
                <option value="Nakuru">Nakuru</option>
                <option value="Kisumu">Kisumu</option>
            </select>
            <div class="search-wrapper" style="flex:2;min-width:250px;position:relative">
                <input type="text" id="sf" value="<?=htmlspecialchars($_GET['search'] ?? '')?>" placeholder="🔍 Search products, sellers, or keywords..." autocomplete="off" onkeyup="handleSearch()" onfocus="handleSearch()" style="width:100%">
                <div id="searchResults" class="search-results"></div>
            </div>
        </div>

        <div id="rc" style="margin-bottom:1rem;font-size:0.9rem;color:var(--text-muted)"></div>
        <div id="mpg" class="card-grid"></div>
    </div>

    <?php elseif($page==='advice'): ?>
    <div style="max-width:1280px;margin:2rem auto;padding:0 2rem">
        <?php if(isset($_SESSION['article_msg'])): echo showMsg($_SESSION['article_msg'], $_SESSION['article_msg_type']??'success'); unset($_SESSION['article_msg'],$_SESSION['article_msg_type']); endif; ?>

        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;margin-bottom:2rem">
            <div>
                <h1 style="font-size:2rem;font-weight:800;color:var(--p)">Advisory Hub</h1>
                <p style="color:var(--text-muted);font-size:0.95rem">Expert farming guides, market trends, and best practices.</p>
            </div>
            <?php $urole = $currentUser['role'] ?? ''; if($isLoggedIn && in_array($urole, ['specialist','admin','super_admin'])): ?>
                <button class="btn btn-primary" onclick="showArticleForm()"><i class="fas fa-pen"></i> Write Article</button>
            <?php elseif(!$isLoggedIn): ?>
                <a href="<?=$loginUrl?>" class="btn btn-primary"><i class="fas fa-sign-in-alt"></i> Login to Write</a>
            <?php endif; ?>
        </div>

        <form method="GET" class="filter-bar" style="margin-bottom:2rem">
            <input type="hidden" name="page" value="advice">
            <input type="text" name="search" value="<?=htmlspecialchars($searchQuery)?>" placeholder="🔍 Search articles..." style="flex:2;min-width:200px">
            <select name="category" onchange="this.form.submit()" style="flex:1;min-width:150px">
                <option value="all" <?=$categoryFilter==='all'?'selected':''?>>All Categories</option>
                <option value="crops" <?=$categoryFilter==='crops'?'selected':''?>>🌾 Crops</option>
                <option value="livestock" <?=$categoryFilter==='livestock'?'selected':''?>>🐄 Livestock</option>
                <option value="organic" <?=$categoryFilter==='organic'?'selected':''?>>🌱 Organic</option>
                <option value="pest" <?=$categoryFilter==='pest'?'selected':''?>>🐛 Pest Control</option>
                <option value="soil" <?=$categoryFilter==='soil'?'selected':''?>>🪴 Soil Health</option>
                <option value="weather" <?=$categoryFilter==='weather'?'selected':''?>>🌤️ Weather</option>
                <option value="general" <?=$categoryFilter==='general'?'selected':''?>>📖 General</option>
            </select>
            <button type="submit" class="btn btn-primary">Search</button>
            <?php if($searchQuery || $categoryFilter!=='all'): ?><a href="?page=advice" class="btn btn-secondary">Clear</a><?php endif; ?>
        </form>

        <div class="card-grid">
            <?php if(empty($articles)): ?>
            <div style="grid-column:1/-1;text-align:center;padding:4rem;color:var(--text-muted)">
                <i class="fas fa-book-open" style="font-size:3rem;opacity:0.2;margin-bottom:1rem"></i>
                <h3 style="color:var(--p)">No Articles Found</h3>
                <p><?=$searchQuery ? "No results for \"".htmlspecialchars($searchQuery)."\"" : "Check back soon for farming guides!"?></p>
            </div>
            <?php else: foreach($articles as $a): $emojis=['crops'=>'🌾','livestock'=>'🐄','organic'=>'🌱','pest'=>'🐛','soil'=>'🪴','weather'=>'🌤️','general'=>'📚']; $emoji=$emojis[$a['category']]??'📚'; ?>
            <div class="feature-card" onclick="viewArticle(<?=(int)$a['id']?>)" style="cursor:pointer;display:flex;flex-direction:column">
                <div style="font-size:2.5rem;margin-bottom:1rem"><?=$emoji?></div>
                <h3 style="font-size:1.1rem;line-height:1.4;margin-bottom:0.5rem"><?=htmlspecialchars($a['title'])?></h3>
                <p style="font-size:0.8rem;color:var(--text-muted);margin-bottom:1rem"><i class="fas fa-user"></i> <?=htmlspecialchars($a['author_name'])?> · <?=timeAgo($a['published_at']??$a['created_at'])?></p>
                <p style="font-size:0.9rem;color:var(--text-muted);flex:1"><?=htmlspecialchars(substr($a['excerpt']??'',0,120))?>...</p>
                <div style="display:flex;gap:0.5rem;margin-top:1rem;font-size:0.75rem;color:var(--text-muted)">
                    <span style="background:var(--a-light);color:var(--p);padding:0.2rem 0.6rem;border-radius:4px;font-weight:600"><?=ucfirst(htmlspecialchars($a['category']))?></span>
                    <span><i class="fas fa-eye"></i> <?=(int)$a['views_count']?> views</span>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Floating WhatsApp Button -->
<a href="https://wa.me/<?=CONTACT_WHATSAPP?>?text=Hello%20SmartFarm%2C%20I%20am%20interested%20in%20your%20services." target="_blank" class="fab-whatsapp" title="Chat with us on WhatsApp">
    <i class="fab fa-whatsapp"></i>
</a>

<!-- Back to Top Button -->
<button class="fab-top" id="backToTop" onclick="window.scrollTo({top:0,behavior:'smooth'})" title="Back to top">
    <i class="fas fa-arrow-up"></i>
</button>

<!-- Chat Modal -->
<div id="chatModal" class="modal">
    <div class="modal-content" style="max-width:500px">
        <button class="modal-close" onclick="closeChatModal()">✕</button>
        <h3 style="margin-bottom:0.5rem;font-size:1.3rem;color:var(--p)"><i class="fas fa-comment"></i> Contact Seller</h3>
        <p style="font-size:0.9rem;color:var(--text-muted);margin-bottom:1.5rem">Send a message to <strong id="chatProductName"></strong> to negotiate or ask questions.</p>
        <form method="POST" id="chatForm">
            <input type="hidden" name="action" value="start_conversation">
            <input type="hidden" name="product_id" id="chatProductId">
            <input type="hidden" name="seller_id" id="chatSellerId">
            <div class="form-group">
                <label>Your Message</label>
                <textarea name="initial_message" id="chatInitialMessage" rows="4" required style="resize:vertical"></textarea>
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%"><i class="fas fa-paper-plane"></i> Send Message</button>
        </form>
    </div>
</div>

<div id="gm" class="modal"></div>

<footer class="footer">
    <div class="footer-grid">
        <div class="footer-col">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:1.5rem">
                <div class="logo-icon" style="width:36px;height:36px;font-size:1rem"><i class="fas fa-seedling"></i></div>
                <span style="font-size:1.4rem;font-weight:800;color:#fff">Smart<span style="color:var(--a)">Farm</span></span>
            </div>
            <p style="color:rgba(255,255,255,0.7);font-size:0.9rem;line-height:1.6;max-width:300px">Empowering Kenyan farmers through innovative technology, direct market access, and expert knowledge.</p>
            <div style="display:flex;gap:1rem;margin-top:1.5rem">
                <a href="#" style="color:rgba(255,255,255,0.7);font-size:1.2rem;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.7)'"><i class="fab fa-facebook"></i></a>
                <a href="#" style="color:rgba(255,255,255,0.7);font-size:1.2rem;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.7)'"><i class="fab fa-twitter"></i></a>
                <a href="#" style="color:rgba(255,255,255,0.7);font-size:1.2rem;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.7)'"><i class="fab fa-instagram"></i></a>
                <a href="https://wa.me/<?=CONTACT_WHATSAPP?>" style="color:rgba(255,255,255,0.7);font-size:1.2rem;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.7)'"><i class="fab fa-whatsapp"></i></a>
            </div>
        </div>
        <div class="footer-col">
            <h4>Quick Links</h4>
            <ul>
                <li><a href="?page=home">Home</a></li>
                <li><a href="?page=marketplace">Marketplace</a></li>
                <li><a href="?page=advice">Advisory Hub</a></li>
                <li><a href="dashboard.php">Dashboard</a></li>
            </ul>
        </div>
        <div class="footer-col">
            <h4>Resources</h4>
            <ul>
                <li><a href="?page=advice">Farming Guides</a></li>
                <li><a href="?page=marketplace">Market Prices</a></li>
                <li><a href="dashboard.php">Dashboard</a></li>
                <li><a href="mailto:<?=CONTACT_EMAIL?>">Help Center</a></li>
            </ul>
        </div>
        <div class="footer-col">
            <h4>Contact Us</h4>
            <ul style="color:rgba(255,255,255,0.7);font-size:0.9rem">
                <li style="display:flex;gap:10px;margin-bottom:0.8rem"><i class="fas fa-map-marker-alt" style="color:var(--a);margin-top:4px"></i> Nairobi, Kenya</li>
                <li style="display:flex;gap:10px;margin-bottom:0.8rem"><i class="fas fa-phone" style="color:var(--a);margin-top:4px"></i> <?=CONTACT_PHONE?></li>
                <li style="display:flex;gap:10px;margin-bottom:0.8rem"><i class="fas fa-envelope" style="color:var(--a);margin-top:4px"></i> <?=CONTACT_EMAIL?></li>
            </ul>
        </div>
    </div>
    <div class="footer-bottom">
        <div>&copy; <?=COPYRIGHT_YEAR?> SmartFarm Technologies. All rights reserved.</div>
        <div style="display:flex;gap:1.5rem;flex-wrap:wrap;justify-content:center">
            <a href="privacy.php" style="color:rgba(255,255,255,0.6);text-decoration:none;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.6)'">Privacy Policy</a>
            <a href="terms.php" style="color:rgba(255,255,255,0.6);text-decoration:none;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.6)'">Terms of Service</a>
            <a href="cookies.php" style="color:rgba(255,255,255,0.6);text-decoration:none;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.6)'">Cookie Policy</a>
            <a href="gdpr.php" style="color:rgba(255,255,255,0.6);text-decoration:none;transition:var(--transition)" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,0.6)'">GDPR</a>
        </div>
        <div style="display:flex;align-items:center;gap:0.5rem;background:rgba(255,255,255,0.05);padding:0.4rem 0.8rem;border-radius:20px;font-size:0.75rem;color:var(--a)">
            <i class="fas fa-shield-alt"></i> Secure Platform
        </div>
    </div>
</footer>

<script>
// ============ UI HELPERS ============
function toggleMenu(){document.getElementById('navLinks').classList.toggle('show')}
function showModal(c){const m=document.getElementById('gm');m.innerHTML=`<div class="modal-content"><button class="modal-close" onclick="closeModal()">✕</button>${c}</div>`;m.classList.add('show');m.onclick=function(e){if(e.target===m)closeModal()}}
function closeModal(){document.getElementById('gm').classList.remove('show')}
function closeChatModal(){document.getElementById('chatModal').classList.remove('show')}
function openChatModal(pid,sid,name){document.getElementById('chatProductId').value=pid;document.getElementById('chatSellerId').value=sid;document.getElementById('chatProductName').textContent=name;document.getElementById('chatModal').classList.add('show');document.getElementById('chatInitialMessage').value="Hello, I'm interested in your product."}

// ============ FAQ ACCORDION ============
function toggleFaq(el) {
    const item = el.parentElement;
    const wasOpen = item.classList.contains('open');
    document.querySelectorAll('.faq-item').forEach(i => i.classList.remove('open'));
    if (!wasOpen) item.classList.add('open');
}

// ============ BACK TO TOP ============
window.addEventListener('scroll', function() {
    const btn = document.getElementById('backToTop');
    if (btn) {
        if (window.scrollY > 400) btn.classList.add('show');
        else btn.classList.remove('show');
    }
});

// ============ SIGNUP PASSWORD MATCH ============
(function() {
    const pw = document.getElementById('signupPassword');
    const cpw = document.getElementById('signupConfirmPassword');
    const msg = document.getElementById('passwordMatchMsg');
    const form = document.getElementById('signupForm');
    if (!pw || !cpw || !msg) return;

    function checkMatch() {
        if (!cpw.value) { msg.style.display = 'none'; return; }
        if (pw.value === cpw.value) {
            msg.style.display = 'block';
            msg.style.color = '#059669';
            msg.innerHTML = '<i class="fas fa-check-circle"></i> Passwords match';
        } else {
            msg.style.display = 'block';
            msg.style.color = '#DC2626';
            msg.innerHTML = '<i class="fas fa-times-circle"></i> Passwords do not match';
        }
    }

    pw.addEventListener('input', checkMatch);
    cpw.addEventListener('input', checkMatch);

    if (form) {
        form.addEventListener('submit', function(e) {
            if (pw.value !== cpw.value) {
                e.preventDefault();
                msg.style.display = 'block';
                msg.style.color = '#DC2626';
                msg.innerHTML = '<i class="fas fa-times-circle"></i> Passwords do not match';
                cpw.focus();
            }
        });
    }
})();

// ============ MARKETPLACE LOGIC ============
const PD=<?=json_encode(array_values($jsProducts))?>;
const isLoggedIn=<?=$isLoggedIn?'true':'false'?>;
const currentUserId=<?=$userId?:0?>;

function sortFR(p){return[...p].sort((a,b)=>{const d=(b.sellerRating||0)-(a.sellerRating||0);return d===0?new Date(a.createdAt)-new Date(b.createdAt):d})}
function getSP(f={}){let s=sortFR(PD);if(f.cat&&f.cat!=='all')s=s.filter(p=>p.category===f.cat);if(f.loc&&f.loc!=='all')s=s.filter(p=>p.location===f.loc);if(f.s){const q=f.s.toLowerCase();s=s.filter(p=>p.name.toLowerCase().includes(q)||p.seller.toLowerCase().includes(q)||(p.description||'').toLowerCase().includes(q))}return s}

function displayMP(fp){
    const g = document.getElementById('mpg');
    const rc = document.getElementById('rc');
    if(!g) return;

    if(rc) rc.innerHTML = `<strong>${fp.length}</strong> products found`;

    if(!fp.length) {
        g.innerHTML = '<div style="grid-column:1/-1;text-align:center;padding:4rem;color:var(--text-muted)"><i class="fas fa-box-open" style="font-size:3rem;opacity:0.2;margin-bottom:1rem"></i><h3 style="color:var(--p)">No Products Found</h3><p>Try adjusting your filters or search query.</p></div>';
        return;
    }

    let h = fp.map((p,i) => {
        const st = Array.from({length:5},(_,x) => x < (p.sellerRating||0) ? '<span style="color:#F59E0B">★</span>' : '<span style="color:#D1D5DB">☆</span>').join('');
        const dl = Math.floor((new Date() - new Date(p.createdAt)) / 86400000);
        const lta = dl === 0 ? 'Today' : dl === 1 ? '1d ago' : dl < 7 ? `${dl}d ago` : `${Math.floor(dl/30)}mo ago`;
        const payMethods = (p.payment_methods || 'mpesa,bank').split(',');
        const isNeg = p.negotiable !== undefined ? p.negotiable : 1;
        const canNeg = isLoggedIn && currentUserId !== p.seller_id && isNeg;
        const isOwner = currentUserId === p.seller_id;
        const verifiedBadge = p.sellerVerified ? '<span class="verified-badge"><i class="fas fa-check-circle"></i> Verified</span>' : '';

        return `
        <div class="feature-card" data-product-id="${p.id}" style="padding:0;overflow:hidden;cursor:default">
            <div style="height:160px;background:linear-gradient(135deg,var(--a-light),#fff);display:flex;align-items:center;justify-content:center;font-size:3rem;position:relative">
                📦
                <span style="position:absolute;top:1rem;right:1rem;background:rgba(255,255,255,0.9);padding:0.2rem 0.6rem;border-radius:4px;font-size:0.7rem;font-weight:700;color:var(--p)">#${i+1}</span>
            </div>
            <div style="padding:1.5rem;display:flex;flex-direction:column;flex:1">
                <h3 style="font-size:1.1rem;margin-bottom:0.2rem">${p.name}</h3>
                <div style="font-size:0.85rem;margin-bottom:0.5rem">${st} ${verifiedBadge}</div>
                <div style="font-size:1.4rem;font-weight:800;color:var(--p);margin:0.5rem 0">KES ${p.price.toLocaleString()} <small style="font-size:0.8rem;font-weight:500;color:var(--text-muted)">/ ${p.unit}</small>
                    ${isNeg ? '<span style="background:#FEF3C7;color:#D97706;padding:0.2rem 0.5rem;border-radius:4px;font-size:0.65rem;font-weight:700;margin-left:0.5rem">Negotiable</span>' : ''}
                </div>
                <p style="font-size:0.85rem;color:var(--text-muted);margin-bottom:1rem"><i class="fas fa-user"></i> ${p.seller} · <i class="fas fa-map-marker-alt"></i> ${p.location}</p>
                <p style="font-size:0.8rem;color:var(--text-muted);margin-bottom:1.5rem"><i class="fas fa-box"></i> ${p.quantityDisplay} available · <i class="fas fa-clock"></i> Listed ${lta}</p>

                <div style="margin-top:auto">
                    ${isLoggedIn ? (
                        isOwner ?
                        `<div style="background:var(--bg);border-radius:var(--radius-sm);padding:0.8rem;text-align:center;font-size:0.85rem;color:var(--text-muted)">This is your listing</div>` :
                        `
                        ${canNeg ? `<button class="btn btn-primary" onclick="openChatModal(${p.id},${p.seller_id},'${p.name.replace(/'/g,"\\'")}')" style="width:100%;margin-bottom:0.8rem;background:#F59E0B;border:none"><i class="fas fa-comment"></i> Negotiate Price</button>` : ''}
                        <form method="POST" style="display:flex;flex-direction:column;gap:0.8rem">
                            <input type="hidden" name="action" value="buy_product">
                            <input type="hidden" name="product_id" value="${p.id}">

                            <div>
                                <small style="color:var(--text-muted);font-size:0.75rem;display:block;margin-bottom:0.3rem">Payment Method:</small>
                                <div style="display:flex;gap:0.3rem;flex-wrap:wrap">
                                    ${payMethods.map(m => `
                                        <label style="display:flex;align-items:center;gap:4px;padding:0.4rem 0.8rem;border:1px solid var(--border);border-radius:var(--radius-sm);cursor:pointer;font-size:0.8rem;background:var(--bg)">
                                            <input type="radio" name="payment_method" value="${m.trim()}" ${m.trim()==='mpesa'?'checked':''} style="margin:0"> ${m.trim().toUpperCase()}
                                        </label>
                                    `).join('')}
                                </div>
                            </div>

                            <div style="display:flex;gap:0.5rem">
                                <input type="number" name="buy_quantity" min="1" max="${p.quantity}" value="1" required style="width:70px;padding:0.6rem;border:1px solid var(--border);border-radius:var(--radius-sm);text-align:center">
                                <button class="btn btn-primary" style="flex:1">🔒 Buy Now</button>
                            </div>
                            <small style="color:var(--text-muted);font-size:0.7rem;text-align:center">+ KES ${(p.service_fee||0).toLocaleString()} ESCROW fee</small>
                        </form>
                        `
                    ) : `
                    <div style="background:var(--bg);border-radius:var(--radius-sm);padding:1rem;text-align:center">
                        <i class="fas fa-lock" style="color:var(--text-muted);font-size:1.2rem;margin-bottom:0.5rem"></i>
                        <p style="font-size:0.85rem;color:var(--text-muted);margin-bottom:1rem">Log in to purchase or negotiate</p>
                        <a href="<?=$loginUrl?>" class="btn btn-primary" style="width:100%">Log In</a>
                    </div>
                    `}
                </div>
            </div>
        </div>`;
    }).join('');
    g.innerHTML = h;
}

function filterMP(){displayMP(getSP({cat:document.getElementById('cf')?.value||'all',loc:document.getElementById('lf')?.value||'all',s:(document.getElementById('sf')?.value||'').trim()}))}

let searchTimeout;
function handleSearch(){
    clearTimeout(searchTimeout);
    const q = document.getElementById('sf')?.value?.trim();
    const rd = document.getElementById('searchResults');
    if(!q || q.length < 2) {
        if(rd) rd.style.display = 'none';
        filterMP();
        return;
    }
    searchTimeout = setTimeout(() => {
        fetch(`search_ajax.php?q=${encodeURIComponent(q)}&category=${document.getElementById('cf')?.value||'all'}&location=${document.getElementById('lf')?.value||'all'}`, {
            headers: { 'ngrok-skip-browser-warning': '1' }
        })
        .then(r => r.json())
        .then(d => {
            if(!rd) return;
            rd.innerHTML = (Array.isArray(d) && d.length === 0)
                ? `<div class="sr-empty">No results for "${q}"</div>`
                : d.map(p => `
                    <div class="sr-item" onclick="selectSearchResult('${p.id}')">
                        <div style="font-size:1.5rem">📦</div>
                        <div style="flex:1">
                            <div style="font-weight:600;font-size:0.9rem">${p.name}</div>
                            <div style="font-size:0.75rem;color:var(--text-muted)">${p.formatted_price}/ ${p.unit} · ${p.seller_name} · 📍 ${p.location}</div>
                        </div>
                    </div>
                `).join('');
            rd.style.display = 'block';
        })
        .catch(() => { if(rd){ rd.innerHTML = `<div class="sr-empty">Search unavailable</div>`; rd.style.display='block'; } });
    }, 300);
}

function selectSearchResult(id){
    document.getElementById('searchResults').style.display = 'none';
    document.getElementById('sf').value = '';
    filterMP();
    setTimeout(() => {
        const c = document.querySelector(`[data-product-id="${id}"]`);
        if(c){
            c.scrollIntoView({behavior:'smooth', block:'center'});
            c.style.boxShadow = '0 0 0 4px var(--a)';
            setTimeout(() => { c.style.boxShadow = ''; }, 2500);
        }
    }, 400);
}

document.addEventListener('click', function(e){
    const sw = document.querySelector('.search-wrapper');
    const rd = document.getElementById('searchResults');
    if(sw && rd && !sw.contains(e.target)) rd.style.display = 'none';
});

document.addEventListener('keydown', function(e){
    if(e.key === 'Escape'){
        const rd = document.getElementById('searchResults');
        if(rd) rd.style.display = 'none';
        closeModal();
        closeChatModal();
    }
});

window.onclick = function(e){
    const cm = document.getElementById('chatModal');
    if(e.target === cm) cm.classList.remove('show');
};

function showAPM(){
    showModal(`
    <h2 style="font-size:1.5rem;margin-bottom:1.5rem;color:var(--p)"><i class="fas fa-plus-circle"></i> List New Product</h2>
    <form method="POST">
        <input type="hidden" name="action" value="add_product">
        <div class="form-group"><label>Product Name *</label><input type="text" name="name" required placeholder="e.g., Fresh Tomatoes"></div>
        <div class="form-group">
            <label>Category *</label>
            <select name="category">
                <option value="crops">🌾 Crops</option>
                <option value="livestock">🐄 Livestock</option>
                <option value="inputs">🧪 Inputs</option>
                <option value="equipment">🚜 Equipment</option>
            </select>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:1rem">
            <div class="form-group"><label>Price (KES)</label><input type="number" name="price" step="0.01" min="0" required placeholder="0.00"></div>
            <div class="form-group"><label>Quantity</label><input type="number" name="quantity" step="0.01" min="0" required placeholder="0"></div>
            <div class="form-group"><label>Unit</label><input type="text" name="unit" required placeholder="e.g., kg, bag"></div>
        </div>
        <div class="form-group">
            <label>Negotiable</label>
            <select name="negotiable">
                <option value="1">✅ Yes, allow negotiation</option>
                <option value="0">❌ No, fixed price</option>
            </select>
        </div>
        <div class="form-group">
            <label>Payment Methods</label>
            <div style="display:flex;flex-wrap:wrap;gap:0.5rem">
                <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer"><input type="checkbox" name="payment_methods[]" value="mpesa" checked> M-Pesa</label>
                <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer"><input type="checkbox" name="payment_methods[]" value="airtel"> Airtel Money</label>
                <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer"><input type="checkbox" name="payment_methods[]" value="bank"> Bank Transfer</label>
                <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer"><input type="checkbox" name="payment_methods[]" value="cash"> Cash</label>
            </div>
        </div>
        <div class="form-group"><label>Description</label><textarea name="description" rows="3" placeholder="Describe your product..."></textarea></div>
        <button type="submit" class="btn btn-primary btn-block" style="margin-top:1rem">List Product</button>
    </form>`);
}

function viewArticle(id){
    showModal('<div style="text-align:center;padding:3rem"><i class="fas fa-spinner fa-spin" style="font-size:2rem;color:var(--p)"></i><p style="margin-top:1rem;color:var(--text-muted)">Loading article...</p></div>');
    fetch(`get_article.php?id=${id}`, { headers: { 'ngrok-skip-browser-warning': '1' } }).then(r=>r.json()).then(a=>{
        if(a.error){showModal(`<div style="text-align:center;padding:3rem"><i class="fas fa-exclamation-circle" style="font-size:3rem;color:#EF4444"></i><h2>Error</h2><p>${a.error}</p></div>`);return}
        const pdfBtn = a.can_download ? `<a href="get_article.php?id=${a.id}&format=pdf" class="btn btn-primary" style="background:#EF4444;border:none" title="Download as PDF"><i class="fas fa-file-pdf"></i> Download PDF</a>` : `<button class="btn btn-secondary" onclick="promptLoginForPDF(${a.id})" title="Login to download PDF"><i class="fas fa-lock"></i> Login to Download</button>`;
        showModal(`
        <div>
            <div style="display:flex;align-items:start;gap:1rem;margin-bottom:1.5rem;flex-wrap:wrap">
                <div style="flex:1">
                    <span style="background:var(--a-light);color:var(--p);padding:0.2rem 0.6rem;border-radius:4px;font-size:0.75rem;font-weight:600">${a.category}</span>
                    <span style="background:var(--bg);color:var(--text-muted);padding:0.2rem 0.6rem;border-radius:4px;font-size:0.75rem;margin-left:0.3rem"><i class="fas fa-clock"></i> ${a.read_time}</span>
                    ${a.author_verified?'<span style="background:#D1FAE5;color:#065F46;padding:0.2rem 0.6rem;border-radius:4px;font-size:0.75rem;margin-left:0.3rem"><i class="fas fa-check-circle"></i> Verified</span>':''}
                    <h2 style="font-size:1.5rem;margin:0.8rem 0;color:var(--p);line-height:1.3">${a.title}</h2>
                    <p style="font-size:0.85rem;color:var(--text-muted);margin:0"><i class="fas fa-user"></i> ${a.author} <span style="font-size:0.75rem">(${a.author_role})</span> · <i class="fas fa-calendar"></i> ${a.date} · <i class="fas fa-eye"></i> ${a.views} views</p>
                </div>
                ${pdfBtn}
            </div>
            ${a.excerpt?`<div style="background:var(--bg);padding:1rem;border-radius:var(--radius-sm);margin-bottom:1.5rem;border-left:4px solid var(--a);font-style:italic;color:var(--text-muted);font-size:0.9rem">📝 ${a.excerpt}</div>`:''}
            <div style="background:var(--surface);padding:1.5rem;border-radius:var(--radius-sm);line-height:1.8;max-height:55vh;overflow-y:auto;font-size:0.95rem;border:1px solid var(--border)">${a.content}</div>
            <div style="margin-top:1.5rem;padding-top:1.5rem;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem">
                <div style="font-size:0.8rem;color:var(--text-muted)"><i class="fas fa-shield-alt"></i> SmartFarm Kenya · Advisory Article</div>
                ${a.can_download?`<a href="get_article.php?id=${a.id}&format=pdf" class="btn btn-primary" style="background:#EF4444;border:none"><i class="fas fa-file-pdf"></i> Download as PDF</a>`:`<button class="btn btn-primary" onclick="promptLoginForPDF(${a.id})"><i class="fas fa-lock"></i> Login to Download PDF</button>`}
            </div>
        </div>`);
    }).catch(()=>showModal('<div style="text-align:center;padding:3rem"><i class="fas fa-exclamation-circle" style="font-size:3rem;color:#EF4444"></i><h2>Error</h2><p>Failed to load article</p></div>'));
}

function promptLoginForPDF(articleId){
    showModal(`
    <div style="text-align:center;max-width:400px;margin:0 auto">
        <i class="fas fa-file-pdf" style="font-size:3rem;color:#EF4444;margin-bottom:1rem"></i>
        <h3 style="font-size:1.3rem;color:var(--p);margin-bottom:0.5rem">Login Required for PDF Download</h3>
        <p style="color:var(--text-muted);margin-bottom:1.5rem;font-size:0.9rem">Create a free account to download articles as PDF. It takes less than a minute!</p>
        <div style="display:flex;gap:0.5rem;justify-content:center;flex-wrap:wrap">
            <a href="?page=login&redirect=article_pdf&id=${articleId}" class="btn btn-primary"><i class="fas fa-sign-in-alt"></i> Login</a>
            <a href="?page=signup&redirect=article_pdf&id=${articleId}" class="btn btn-secondary"><i class="fas fa-user-plus"></i> Create Account</a>
        </div>
        <p style="margin-top:1rem;font-size:0.8rem;color:var(--text-muted)">Benefits: Download PDFs, comment, save articles, and more!</p>
    </div>`);
}

function showArticleForm(){
    showModal(`
    <div style="max-width:650px;margin:0 auto">
        <h2 style="font-size:1.5rem;margin-bottom:0.5rem;color:var(--p)"><i class="fas fa-pen"></i> Write Advisory Article</h2>
        <p style="color:var(--text-muted);margin-bottom:1.5rem;font-size:0.9rem">Share your farming knowledge. Articles can be downloaded as PDF by registered users.</p>
        <form method="POST" action="save_article.php">
            <div class="form-group"><label>Title * (min 10 chars)</label><input type="text" name="title" required minlength="10" placeholder="e.g., Complete Guide to Tomato Farming"></div>
            <div class="form-group">
                <label>Category *</label>
                <select name="category" required>
                    <option value="">Select</option>
                    <option value="crops">🌾 Crops</option>
                    <option value="livestock">🐄 Livestock</option>
                    <option value="organic">🌱 Organic</option>
                    <option value="pest">🐛 Pest Control</option>
                    <option value="soil">🪴 Soil</option>
                    <option value="weather">🌤️ Weather</option>
                    <option value="general">📖 General</option>
                </select>
            </div>
            <div class="form-group"><label>Excerpt * (min 20 chars)</label><textarea name="excerpt" rows="2" required minlength="20" placeholder="Brief summary..."></textarea></div>
            <div class="form-group"><label>Content * (min 100 chars)</label><textarea name="content" rows="8" required minlength="100" placeholder="Write your article..."></textarea></div>
            <button type="submit" class="btn btn-primary btn-block" style="margin-top:1rem"><i class="fas fa-paper-plane"></i> Publish Article</button>
        </form>
    </div>`);
}

// ============ INIT MARKETPLACE ============
if(document.getElementById('mpg')){
    const urlParams = new URLSearchParams(window.location.search);
    const initialSearch = urlParams.get('search');
    if(initialSearch && document.getElementById('sf')){
        document.getElementById('sf').value = initialSearch;
        filterMP();
    } else {
        displayMP(sortFR(PD));
    }
}

function togglePassword(fieldId) {
    const field = document.getElementById(fieldId);
    const icon = document.getElementById(fieldId + '-icon');
    if (field.type === 'password') {
        field.type = 'text';
        icon.classList.remove('fa-eye');
        icon.classList.add('fa-eye-slash');
    } else {
        field.type = 'password';
        icon.classList.remove('fa-eye-slash');
        icon.classList.add('fa-eye');
    }
}

</script>
</body>
</html