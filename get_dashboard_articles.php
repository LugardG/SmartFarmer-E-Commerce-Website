<?php
session_start();
require_once 'db.php';
header('Content-Type: application/json');

$articleId = $_GET['id'] ?? '';
if(!$articleId) { echo json_encode(['error'=>'Invalid ID']); exit; }

$article = db_get_row("
    SELECT a.*, u.name as author_name, u.role as author_role, u.verification_status,
           (SELECT COUNT(*) FROM comments WHERE article_id=a.article_id AND is_approved=1) as comment_count
    FROM articles a JOIN users u ON a.author_id = u.id 
    WHERE a.article_id = ? AND a.is_published = 1
", [$articleId]);

if(!$article) { echo json_encode(['error'=>'Article not found']); exit; }

db_query("UPDATE articles SET views_count = views_count + 1 WHERE article_id = ?", [$articleId]);

echo json_encode([
    'id' => $article['article_id'],
    'title' => htmlspecialchars($article['title']),
    'category' => ucfirst($article['category']),
    'content' => nl2br(htmlspecialchars($article['content'])),
    'author' => htmlspecialchars($article['author_name']),
    'author_role' => ucfirst($article['author_role']),
    'author_verified' => $article['verification_status'] === 'verified',
    'views' => $article['views_count'] + 1,
    'comments' => $article['comment_count'],
    'date' => date('F j, Y', strtotime($article['published_at'] ?? $article['created_at'])),
    'read_time' => ceil(str_word_count(strip_tags($article['content']))/200) . ' min read',
    'excerpt' => htmlspecialchars($article['excerpt'] ?? ''),
    'can_download' => isset($_SESSION['user_id'])
]);