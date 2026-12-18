<?php
session_start();
require_once 'db.php';

if(!isset($_SESSION['user_id'])) { header('Location: index.php?page=login'); exit; }

$user = db_get_row("SELECT role FROM users WHERE id = ?", [$_SESSION['user_id']]);
if(!in_array($user['role'], ['specialist','admin','super_admin'])) {
    $_SESSION['article_msg'] = 'Only specialists can write articles.';
    $_SESSION['article_msg_type'] = 'error';
    header('Location: index.php?page=advice'); exit;
}

if($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $category = $_POST['category'] ?? 'general';
    $excerpt = trim($_POST['excerpt'] ?? '');
    $content = trim($_POST['content'] ?? '');
    
    $errors = [];
    if(strlen($title) < 10) $errors[] = 'Title too short (min 10 chars)';
    if(strlen($excerpt) < 20) $errors[] = 'Excerpt too short (min 20 chars)';
    if(strlen($content) < 100) $errors[] = 'Content too short (min 100 chars)';
    
    if($errors) {
        $_SESSION['article_msg'] = implode('<br>', $errors);
        $_SESSION['article_msg_type'] = 'error';
    } else {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/','-',$title)) . '-' . time();
        db_insert('articles', [
            'article_id' => 'ART'.date('Ymd').rand(1000,9999),
            'title' => $title, 'slug' => $slug, 'category' => $category,
            'content' => $content, 'excerpt' => $excerpt,
            'author_id' => $_SESSION['user_id'],
            'is_published' => 1,
            'published_at' => date('Y-m-d H:i:s')
        ]);
        $_SESSION['article_msg'] = 'Article published successfully!';
        $_SESSION['article_msg_type'] = 'success';
    }
    header('Location: index.php?page=advice'); exit;
}