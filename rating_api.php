<?php

// rating_api.php — Star ratings for buyer/seller/driver + dimension stars + rewards recalculation
session_name('SMARTFARMER_SESSION');
session_start();
require_once 'db.php';

header('Content-Type: application/json');

// ============ PREVENT SELF-RATING ============
$orderId   = (int) ($_POST['order_id'] ?? 0);
$raterId   = $_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? null;
$roleRated = $_POST['role_rated'] ?? '';

$order = db_get_row("SELECT buyer_id, seller_id FROM orders WHERE id = ?", [$orderId]);
if (!$order) { echo json_encode(['ok'=>false, 'error'=>'Order not found.']); exit; }

// Block seller rating themselves
if ($roleRated === 'seller' && (int)$order['seller_id'] === (int)$raterId) {
    echo json_encode(['ok'=>false, 'error'=>'You cannot rate your own seller account.']); exit;
}
// Block buyer rating themselves
if ($roleRated === 'buyer' && (int)$order['buyer_id'] === (int)$raterId) {
    echo json_encode(['ok'=>false, 'error'=>'You cannot rate your own buyer account.']); exit;
}
// Only buyer can rate seller/driver, only seller can rate buyer
if ($roleRated === 'seller' || $roleRated === 'driver') {
    if ((int)$order['buyer_id'] !== (int)$raterId) {
        echo json_encode(['ok'=>false, 'error'=>'Only the buyer of this order can rate the seller/driver.']); exit;
    }
}
if ($roleRated === 'buyer') {
    if ((int)$order['seller_id'] !== (int)$raterId) {
        echo json_encode(['ok'=>false, 'error'=>'Only the seller of this order can rate the buyer.']); exit;
    }
}

/* ============ AUTH ============ */
if (!isset($_SESSION['user']) && !isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not authenticated']);
    exit;
}
$userId = $_SESSION['user']['id'] ?? $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => 'POST only']);
    exit;
}

/* ============ CSRF ============ */
$token = $_POST['csrf_token'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

/* ============ INPUT ============ */
$orderId   = (int)($_POST['order_id'] ?? 0);
$roleRated = $_POST['role_rated'] ?? '';
$stars     = (int)($_POST['stars'] ?? 0);
$comment   = trim($_POST['comment'] ?? '');
$dimsRaw   = $_POST['dimensions'] ?? '{}';
$dims      = json_decode($dimsRaw, true);
if (!is_array($dims)) $dims = [];

/* ============ VALIDATION ============ */
if (!$orderId || !in_array($roleRated, ['buyer', 'seller', 'driver'], true)) {
    echo json_encode(['ok' => false, 'error' => 'Invalid parameters']);
    exit;
}
if ($stars < 1 || $stars > 5) {
    echo json_encode(['ok' => false, 'error' => 'Stars must be 1–5']);
    exit;
}
if (strlen($comment) > 1000) {
    echo json_encode(['ok' => false, 'error' => 'Comment too long']);
    exit;
}

/* ============ ORDER ACCESS CHECK ============ */
$order = db_get_row("SELECT * FROM orders WHERE id = ?", [$orderId]);
if (!$order || ($order['buyer_id'] != $userId && $order['seller_id'] != $userId)) {
    echo json_encode(['ok' => false, 'error' => 'Order not found or access denied']);
    exit;
}

/* ============ DETERMINE RATED USER ============ */
$ratedUserId  = 0;
$assignmentId = null;

if ($roleRated === 'seller') {
    if ($order['buyer_id'] != $userId) {
        echo json_encode(['ok' => false, 'error' => 'Only the buyer can rate the seller']);
        exit;
    }
    $ratedUserId = (int)$order['seller_id'];
} elseif ($roleRated === 'buyer') {
    if ($order['seller_id'] != $userId) {
        echo json_encode(['ok' => false, 'error' => 'Only the seller can rate the buyer']);
        exit;
    }
    $ratedUserId = (int)$order['buyer_id'];
} elseif ($roleRated === 'driver') {
    if ($order['buyer_id'] != $userId) {
        echo json_encode(['ok' => false, 'error' => 'Only the buyer can rate the driver']);
        exit;
    }
    $da = db_get_row("SELECT id, driver_id FROM delivery_assignments WHERE order_id = ? ORDER BY id DESC LIMIT 1", [$orderId]);
    if (!$da) {
        echo json_encode(['ok' => false, 'error' => 'No driver assigned to this order']);
        exit;
    }
    $assignmentId = (int)$da['id'];
    $driverUser = db_get_row("SELECT user_id FROM drivers WHERE id = ?", [$da['driver_id']]);
    if (!$driverUser) {
        echo json_encode(['ok' => false, 'error' => 'Driver record not found']);
        exit;
    }
    $ratedUserId = (int)$driverUser['user_id'];
}

if (!$ratedUserId || $ratedUserId === (int)$userId) {
    echo json_encode(['ok' => false, 'error' => 'Invalid rating target']);
    exit;
}

/* ============ PREVENT DUPLICATE ============ */
$existing = db_get_row("
    SELECT id FROM user_ratings
    WHERE order_id = ? AND rater_user_id = ? AND role_rated = ?
", [$orderId, $userId, $roleRated]);
if ($existing) {
    echo json_encode(['ok' => false, 'error' => 'You already rated this ' . $roleRated]);
    exit;
}

/* ============ REWARDS RECALCULATION ============ */
if (!function_exists('recalcUserRewards')) {
    function recalcUserRewards($userId) {
        try {
            $row = db_get_row("
                SELECT COUNT(*) AS cnt, COALESCE(AVG(rating), 0) AS avg_rating
                FROM user_ratings
                WHERE rated_user_id = ?
            ", [$userId]) ?: ['cnt' => 0, 'avg_rating' => 0];

            $cnt = (int)$row['cnt'];
            $avg = round((float)$row['avg_rating'], 2);

            $tier = 'bronze'; $discount = 0;
            if ($cnt >= 50 && $avg >= 4.7)      { $tier = 'platinum'; $discount = 10; }
            elseif ($cnt >= 25 && $avg >= 4.5)  { $tier = 'gold';     $discount = 7; }
            elseif ($cnt >= 10 && $avg >= 4.2)  { $tier = 'silver';   $discount = 4; }
            elseif ($cnt >= 3)                  { $tier = 'bronze';   $discount = 2; }

            db_query("
                INSERT INTO user_rewards (user_id, review_count, total_reviews, avg_rating, discount_pct, tier)
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                  review_count = VALUES(review_count),
                  total_reviews = VALUES(total_reviews),
                  avg_rating   = VALUES(avg_rating),
                  discount_pct = VALUES(discount_pct),
                  tier         = VALUES(tier)
            ", [$userId, $cnt, $cnt, $avg, $discount, $tier]);

            return ['tier' => $tier, 'discount_pct' => $discount, 'reviews' => $cnt, 'avg' => $avg];
        } catch (Exception $e) {
            return ['tier' => 'bronze', 'discount_pct' => 0, 'reviews' => 0, 'avg' => 0];
        }
    }
}

/* ============ INSERT RATING ============ */
try {
    db_insert('user_ratings', [
        'rater_user_id' => $userId,
        'rated_user_id' => $ratedUserId,
        'order_id'      => $orderId,
        'role_rated'    => $roleRated,
        'assignment_id' => $assignmentId,
        'rating'        => $stars,
        'review'        => $comment ?: null,
        'dimensions'    => json_encode($dims),
        'created_at'    => date('Y-m-d H:i:s'),
    ]);

    /* Update driver aggregate */
    if ($roleRated === 'driver' && $assignmentId) {
        $da = db_get_row("SELECT driver_id FROM delivery_assignments WHERE id = ?", [$assignmentId]);
        if ($da) {
            $agg = db_get_row("
                SELECT AVG(rating) AS avg_r, COUNT(*) AS c
                FROM user_ratings
                WHERE rated_user_id = ? AND role_rated = 'driver'
            ", [$ratedUserId]);
            db_update('drivers', [
                'rating'       => round((float)$agg['avg_r'], 2),
                'rating_count' => (int)$agg['c'],
            ], 'id = ?', [$da['driver_id']]);
        }
    }

    /* Recalculate rewards */
    $rewards = recalcUserRewards($ratedUserId);

    /* Notify rated user about the rating */
    try {
        db_insert('notifications', [
            'notification_id' => 'NOT' . date('Ymd') . rand(1000, 9999),
            'user_id'         => $ratedUserId,
            'type'            => 'new_rating',
            'title'           => '⭐ You received a rating',
            'message'         => "You were rated {$stars}/5 stars on order #{$order['order_id']}." .
                                 ($comment ? "\n\nComment: " . substr($comment, 0, 160) : ''),
            'is_read'         => 0,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
    } catch (Exception $e) {}

    /* Notify rated user about reward tier (only after min. threshold) */
    if (!empty($rewards['tier']) && ($rewards['reviews'] ?? 0) >= 3) {
        try {
            db_insert('notifications', [
                'notification_id' => 'NOT' . date('Ymd') . rand(1000, 9999),
                'user_id'         => $ratedUserId,
                'type'            => 'reward_update',
                'title'           => '🎁 Rewards updated',
                'message'         => "Your new tier: {$rewards['tier']} — you now get "
                                   . number_format($rewards['discount_pct'], 1)
                                   . "% off service fees on your next orders!",
                'is_read'         => 0,
                'created_at'      => date('Y-m-d H:i:s'),
            ]);
        } catch (Exception $e) {}
    }

    echo json_encode([
        'ok'          => true,
        'stars'       => $stars,
        'message'     => 'Thank you for your feedback!',
        'reward_tier' => $rewards['tier'] ?? null,
        'reward_pct'  => $rewards['discount_pct'] ?? 0,
    ]);
} catch (Exception $e) {
    echo json_encode(['ok' => false, 'error' => 'Could not save rating: ' . $e->getMessage()]);
}