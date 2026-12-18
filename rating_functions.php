<?php
// Functions for rating system

function rateUser($rater_id, $rated_id, $rating, $category, $comment = null, $order_id = null) {
    $rating_id = 'RAT' . date('Ymd') . rand(1000, 9999);
    
    return db_insert('ratings', [
        'rating_id' => $rating_id,
        'rated_user_id' => $rated_id,
        'rater_user_id' => $rater_id,
        'rating_value' => $rating,
        'category' => $category,
        'comment' => $comment,
        'order_id' => $order_id,
        'created_at' => date('Y-m-d H:i:s')
    ]);
}

function getUserRating($user_id) {
    $result = db_get_row("SELECT rating, total_ratings FROM users WHERE id = ?", [$user_id]);
    return [
        'average' => $result['rating'] ?? 0,
        'total' => $result['total_ratings'] ?? 0
    ];
}

function getRatingBreakdown($user_id) {
    return db_get_row("
        SELECT 
            COUNT(CASE WHEN rating_value >= 9 THEN 1 END) as five_star,
            COUNT(CASE WHEN rating_value >= 7 AND rating_value < 9 THEN 1 END) as four_star,
            COUNT(CASE WHEN rating_value >= 5 AND rating_value < 7 THEN 1 END) as three_star,
            COUNT(CASE WHEN rating_value >= 3 AND rating_value < 5 THEN 1 END) as two_star,
            COUNT(CASE WHEN rating_value < 3 THEN 1 END) as one_star
        FROM ratings 
        WHERE rated_user_id = ?
    ", [$user_id]);
}

function displayStarRating($rating) {
    $full = floor($rating / 2);
    $half = ($rating / 2) - $full >= 0.5;
    $html = '';
    for($i = 1; $i <= 5; $i++) {
        if($i <= $full) $html .= '★';
        elseif($half && $i == $full + 1) $html .= '½';
        else $html .= '☆';
    }
    return $html;
}
?>