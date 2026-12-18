<?php
// trust_engine.php
require_once 'db.php';

/**
 * Calculate and persist a user's trust score.
 * Base 30 + Profile 30 + KYC 10 + Orders 30 (proportional, 39 orders = full 30).
 */
function calculateUserTrustScore($userId) {
    $userId = (int)$userId;
    if ($userId <= 0) return 0;

    $user = db_get_row("SELECT * FROM users WHERE id = ?", [$userId]);
    if (!$user) return 0;

    $score = 30; // Base account

    // ---- Profile completion (30%) ----
    $fields = ['name','email','phone','location','sub_county','ward',
               'profile_image','bio','farm_size','years_experience'];
    $filled = 0;
    foreach ($fields as $f) {
        $v = $user[$f] ?? null;
        if ($f === 'bio') {
            if (!empty($v) && strlen($v) >= 20) $filled++;
        } elseif ($f === 'farm_size' || $f === 'years_experience') {
            if (!empty($v) && (float)$v > 0) $filled++;
        } else {
            if (!empty($v)) $filled++;
        }
    }
    if ($filled === count($fields)) $score += 30;

    // ---- KYC verified (10%) ----
    if (($user['verification_status'] ?? '') === 'verified') $score += 10;

    // ---- Completed orders (30%, 39 orders = full) ----
    // Strictly completed AND funds released. Excludes refunded orders.
    $completedOrders = (int) db_get_value("
        SELECT COUNT(*) FROM orders
        WHERE (buyer_id = ? OR seller_id = ?)
          AND status = 'completed'
          AND funds_released = 1
    ", [$userId, $userId]) ?: 0;
    $score += min(30, ($completedOrders / 39) * 30);

    $finalScore = (int) round(max(30, min(100, $score)));

    try {
        db_update('users', ['trust_score' => $finalScore], 'id = ?', [$userId]);
    } catch (Exception $e) {
        error_log("trust_engine: failed to save score for user {$userId}: " . $e->getMessage());
    }

    return $finalScore;
}