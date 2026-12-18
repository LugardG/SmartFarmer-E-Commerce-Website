<?php
// notifications.php — Full notification history page for users
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
require_once 'db.php';
require_once 'maintenance_gate.php';

// ============ AUTH ============
if (!isset($_SESSION['user']) && !isset($_SESSION['user_id'])) {
    header('Location: login.php?msg=' . urlencode('Please login to view your notifications.'));
    exit;
}

$userId = $_SESSION['user']['id'] ?? $_SESSION['user_id'];
$userName = $_SESSION['user']['name'] ?? 'User';
$userRole = $_SESSION['user']['role'] ?? $_SESSION['user_role'] ?? 'buyer';

// Admins go to their own dashboard
if (in_array($userRole, ['admin', 'super_admin'], true)) {
    // Allow admin to view their notifications too, but show a banner
    // (don't redirect)
}

// ============ CSRF ============
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf_token = $_SESSION['csrf_token'];

// ============ FILTER ============
$filter = $_GET['filter'] ?? 'all';     // all | unread | read | identity | order | system
$pageNum = max(1, intval($_GET['p'] ?? 1));
$perPage = 20;
$offset = ($pageNum - 1) * $perPage;

// ============ HANDLE POST ============
$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "Security validation failed.";
    } else {
        $action = $_POST['action'] ?? '';

        // ---------- MARK SINGLE AS READ ----------
        if ($action === 'mark_read') {
            $notifId = intval($_POST['notif_id'] ?? 0);
            if ($notifId) {
                try {
                    db_query("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?", [$notifId, $userId]);
                    $success = "Marked as read.";
                } catch (Exception $e) {
                    $error = "Failed to update.";
                }
            }
        }

        // ---------- MARK ALL AS READ ----------
        if ($action === 'mark_all_read') {
            try {
                db_query("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0", [$userId]);
                $success = "All notifications marked as read.";
            } catch (Exception $e) {
                $error = "Failed to mark all as read.";
            }
        }

        // ---------- DELETE SINGLE ----------
        if ($action === 'delete') {
            $notifId = intval($_POST['notif_id'] ?? 0);
            if ($notifId) {
                try {
                    db_query("DELETE FROM notifications WHERE id = ? AND user_id = ?", [$notifId, $userId]);
                    $success = "Notification deleted.";
                } catch (Exception $e) {
                    $error = "Failed to delete.";
                }
            }
        }

        // ---------- DELETE ALL READ ----------
        if ($action === 'delete_all_read') {
            try {
                db_query("DELETE FROM notifications WHERE user_id = ? AND is_read = 1", [$userId]);
                $success = "All read notifications deleted.";
            } catch (Exception $e) {
                $error = "Failed to delete.";
            }
        }
    }

    // Redirect to avoid resubmit on refresh
    header('Location: notifications.php?filter=' . urlencode($filter) . '&p=' . $pageNum . '&msg=' . urlencode($success ?: $error) . '&type=' . ($success ? 'success' : 'error'));
    exit;
}

// Flash message from redirect
if (isset($_GET['msg'])) {
    if (($_GET['type'] ?? '') === 'success') $success = $_GET['msg'];
    else $error = $_GET['msg'];
}

// ============ BUILD QUERY ============
$where = ["user_id = ?"];
$params = [$userId];

if ($filter === 'unread') {
    $where[] = "is_read = 0";
} elseif ($filter === 'read') {
    $where[] = "is_read = 1";
} elseif ($filter === 'identity') {
    $where[] = "(type LIKE 'identity_change%' OR category = 'identity')";
} elseif ($filter === 'order') {
    $where[] = "(type LIKE '%order%' OR type LIKE '%payment%' OR type = 'product_dispatched' OR type = 'funds_released')";
} elseif ($filter === 'system') {
    $where[] = "(type = 'system' OR type = 'maintenance' OR type = 'broadcast')";
}

$whereSql = 'WHERE ' . implode(' AND ', $where);

// Get total count for pagination
$totalCount = 0;
try {
    $totalCount = (int) db_get_value("SELECT COUNT(*) FROM notifications $whereSql", $params) ?: 0;
} catch (Exception $e) {}
$totalPages = max(1, (int) ceil($totalCount / $perPage));

// Fetch notifications
$notifications = [];
try {
    $notifications = db_get_rows(
        "SELECT * FROM notifications $whereSql ORDER BY created_at DESC LIMIT $perPage OFFSET $offset",
        $params
    );
} catch (Exception $e) { $notifications = []; }

// Stats
$unreadTotal = 0;
$totalAll = 0;
$readTotal = 0;
try {
    $unreadTotal = (int) db_get_value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0", [$userId]) ?: 0;
    $totalAll = (int) db_get_value("SELECT COUNT(*) FROM notifications WHERE user_id = ?", [$userId]) ?: 0;
    $readTotal = $totalAll - $unreadTotal;
} catch (Exception $e) {}

// ============ HELPERS ============
function notifIcon($type) {
    $icons = [
        'identity_change_submitted' => ['📩', '#1976D2'],
        'identity_change_approved' => ['✅', '#2D6A4F'],
        'identity_change_rejected' => ['❌', '#EF476F'],
        'identity_change_request' => ['🛡️', '#FFD166'],
        'new_order' => ['🛒', '#52B788'],
        'new_order_pending' => ['🆕', '#FFD166'],
        'payment_verified' => ['✅', '#2D6A4F'],
        'payment_rejected' => ['❌', '#EF476F'],
        'product_verified' => ['✅', '#2D6A4F'],
        'product_rejected' => ['❌', '#EF476F'],
        'product_dispatched' => ['🚚', '#118AB2'],
        'funds_released' => ['💰', '#06D6A0'],
        'dispute_reported' => ['🔴', '#EF476F'],
        'dispute_resolved' => ['✅', '#2D6A4F'],
        'new_message' => ['💬', '#6A1B9A'],
        'broadcast' => ['📢', '#FFD166'],
        'maintenance' => ['🔧', '#FFD166'],
        'account_status' => ['👤', '#6B9080'],
        'role_changed' => ['🔄', '#118AB2'],
        'refund_request' => ['🔴', '#EF476F'],
        'system' => ['⚙️', '#6B9080']
    ];
    return $icons[$type] ?? ['🔔', '#6B9080'];
}

function notifCategoryLabel($type) {
    if (strpos($type, 'identity') === 0) return 'Identity';
    if (strpos($type, 'order') !== false || strpos($type, 'payment') !== false) return 'Order';
    if (strpos($type, 'product') !== false) return 'Product';
    if (strpos($type, 'dispute') !== false || strpos($type, 'refund') !== false) return 'Dispute';
    if (strpos($type, 'message') !== false) return 'Message';
    if (strpos($type, 'maintenance') !== false || $type === 'broadcast' || $type === 'system') return 'System';
    return 'General';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Notifications - SmartFarm</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
    :root{--p:#2D6A4F;--pd:#1B4332;--a:#52B788;--d:#EF476F;--w:#FFD166;--bg:#F8FAF9;--b2:#FFF;--b3:#F0F4F2;--t:#1B4332;--tm:#6B9080;--bc:#D8E2DC;--bl:#E8F0EC;--r:12px;--rx:20px;--tr:all .3s ease}
    *{margin:0;padding:0;box-sizing:border-box}
    body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--t);line-height:1.5;min-height:100vh;display:flex;flex-direction:column}
    .navbar{background:var(--b2);border-bottom:1px solid var(--bl);position:sticky;top:0;z-index:100;box-shadow:0 2px 8px rgba(0,0,0,.04)}
    .nav-container{max-width:1100px;margin:0 auto;padding:0 1.5rem;display:flex;justify-content:space-between;align-items:center;height:64px}
    .logo{display:flex;align-items:center;gap:10px;text-decoration:none;color:var(--t)}
    .logo-icon{width:36px;height:36px;background:linear-gradient(135deg,var(--p),var(--a));border-radius:10px;display:flex;align-items:center;justify-content:center;color:#fff;font-size:1rem}
    .logo-text{font-size:1.2rem;font-weight:800;letter-spacing:-.5px}
    .logo-text span{color:var(--p)}
    .nav-links{display:flex;gap:.4rem;align-items:center}
    .nav-link{display:flex;align-items:center;gap:6px;padding:.45rem .9rem;text-decoration:none;color:var(--t);font-weight:500;font-size:.85rem;border-radius:18px;transition:var(--tr)}
    .nav-link:hover{background:var(--b3);color:var(--p)}
    .nav-link.active{background:var(--p);color:#fff}
    .nav-link .badge-nav{background:var(--d);color:#fff;font-size:.6rem;padding:.1rem .45rem;border-radius:10px;font-weight:700;margin-left:2px}
    .menu-toggle{display:none;background:none;border:none;font-size:1.3rem;color:var(--t);cursor:pointer}
    .main{max-width:1100px;margin:0 auto;padding:2rem 1.5rem;flex:1;width:100%}
    .page-head{display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;margin-bottom:1.5rem}
    .page-head h1{font-size:1.6rem;font-weight:800;display:flex;align-items:center;gap:.6rem}
    .page-head .sub{font-size:.85rem;color:var(--tm);margin-top:.3rem}
    .head-actions{display:flex;gap:.5rem;flex-wrap:wrap}
    .btn{display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:18px;font-weight:600;border:none;cursor:pointer;font-size:.82rem;text-decoration:none;white-space:nowrap;font-family:'Inter',sans-serif;transition:var(--tr);box-shadow:0 2px 8px rgba(0,0,0,.06)}
    .btn:hover{transform:translateY(-1px);box-shadow:0 4px 16px rgba(0,0,0,.1)}
    .btn-primary{background:var(--p);color:#fff}
    .btn-primary:hover{background:var(--pd)}
    .btn-outline{background:transparent;border:2px solid var(--p);color:var(--p)}
    .btn-outline:hover{background:var(--p);color:#fff}
    .btn-danger{background:var(--d);color:#fff}
    .btn-danger:hover{background:#c62828}
    .btn-ghost{background:var(--b3);color:var(--t);box-shadow:none}
    .btn-ghost:hover{background:var(--bc)}
    .btn-sm{padding:5px 12px;font-size:.72rem;border-radius:14px}
    .msg{padding:.85rem 1.2rem;border-radius:10px;font-weight:600;font-size:.85rem;border-left:5px solid;margin-bottom:1rem}
    .msg-success{background:#D8F3DC;border-color:#2D6A4F;color:#1B4332}
    .msg-error{background:#FFD6D6;border-color:#A4161A;color:#660708}
    .stats-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:.7rem;margin-bottom:1.5rem}
    .stat-card{background:var(--b2);border:1px solid var(--bl);border-radius:var(--r);padding:1rem;text-align:center;transition:var(--tr)}
    .stat-card:hover{border-color:var(--a);transform:translateY(-2px);box-shadow:0 4px 12px rgba(45,106,79,.08)}
    .stat-num{font-size:1.6rem;font-weight:800;color:var(--p);line-height:1}
    .stat-lbl{font-size:.72rem;color:var(--tm);text-transform:uppercase;letter-spacing:.4px;font-weight:600;margin-top:.3rem}
    .filters{display:flex;gap:.4rem;flex-wrap:wrap;margin-bottom:1rem;padding:.7rem;background:var(--b2);border-radius:var(--r);border:1px solid var(--bl);align-items:center}
    .filter-chip{padding:.4rem 1rem;border-radius:18px;background:var(--b3);color:var(--tm);text-decoration:none;font-size:.78rem;font-weight:600;transition:var(--tr);border:1.5px solid transparent}
    .filter-chip:hover{background:var(--bl);color:var(--p)}
    .filter-chip.active{background:var(--p);color:#fff}
    .filter-chip .cnt{opacity:.75;font-size:.7rem;margin-left:.3rem}
    .notif-list{display:flex;flex-direction:column;gap:.6rem}
    .notif-item{background:var(--b2);border:1px solid var(--bl);border-radius:14px;padding:1rem 1.2rem;display:flex;gap:1rem;align-items:flex-start;transition:var(--tr);position:relative}
    .notif-item:hover{border-color:var(--a);box-shadow:0 4px 14px rgba(45,106,79,.08)}
    .notif-item.unread{background:#F0F7F4;border-left:5px solid var(--p)}
    .notif-item .icon-wrap{width:44px;height:44px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:1.4rem;flex-shrink:0;background:#fff;border:1px solid var(--bl)}
    .notif-item .body{flex:1;min-width:0}
    .notif-item .title{font-weight:700;font-size:.92rem;color:var(--t);margin-bottom:.25rem}
    .notif-item .message{font-size:.83rem;color:var(--t);white-space:pre-line;line-height:1.55}
    .notif-item .meta{margin-top:.5rem;display:flex;gap:1rem;flex-wrap:wrap;font-size:.7rem;color:var(--tm);align-items:center}
    .notif-item .meta .tag{padding:.15rem .55rem;border-radius:10px;background:var(--b3);font-weight:600;text-transform:uppercase;letter-spacing:.3px;font-size:.62rem}
    .notif-item .actions{margin-top:.7rem;display:flex;gap:.4rem;flex-wrap:wrap}
    .notif-item .dot-unread{width:9px;height:9px;border-radius:50%;background:var(--d);position:absolute;top:1rem;right:1rem}
    .empty-state{text-align:center;padding:4rem 2rem;color:var(--tm);background:var(--b2);border:1px dashed var(--bc);border-radius:var(--rx)}
    .empty-state i{font-size:3.5rem;opacity:.25;display:block;margin-bottom:1rem}
    .empty-state h3{color:var(--t);font-size:1.1rem;margin-bottom:.4rem}
    .empty-state p{font-size:.85rem;margin-bottom:1rem}
    .pagination{display:flex;justify-content:center;gap:.4rem;margin-top:1.5rem;flex-wrap:wrap}
    .pagination a,.pagination span{padding:.45rem .85rem;border-radius:10px;text-decoration:none;font-size:.82rem;font-weight:600;transition:var(--tr)}
    .pagination a{background:var(--b2);border:1px solid var(--bl);color:var(--t)}
    .pagination a:hover{background:var(--p);color:#fff;border-color:var(--p)}
    .pagination .current{background:var(--p);color:#fff;border:1px solid var(--p)}
    .pagination .disabled{opacity:.4;cursor:not-allowed;background:var(--b2);border:1px solid var(--bl);color:var(--tm)}
    .footer{background:var(--t);color:#95D5B2;padding:1.5rem;text-align:center;font-size:.75rem;margin-top:auto}
    .footer a{color:#95D5B2;text-decoration:none}
    @media(max-width:768px){
        .main{padding:1rem}
        .nav-links{display:none;position:absolute;top:64px;left:0;right:0;background:var(--b2);flex-direction:column;padding:1rem;box-shadow:0 8px 20px rgba(0,0,0,.1);gap:.2rem}
        .nav-links.show{display:flex}
        .menu-toggle{display:block}
        .page-head h1{font-size:1.2rem}
        .stats-row{grid-template-columns:repeat(2,1fr)}
        .notif-item{padding:.8rem}
        .notif-item .icon-wrap{width:38px;height:38px;font-size:1.15rem}
    }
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
            <a href="profile.php" class="nav-link"><i class="fas fa-user"></i> Profile</a>
            <a href="notifications.php" class="nav-link active"><i class="fas fa-bell"></i> Notifications <?php if($unreadTotal > 0): ?><span class="badge-nav"><?=$unreadTotal?></span><?php endif; ?></a>
            <a href="dashboard.php?logout=1" class="nav-link"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
        <button class="menu-toggle" onclick="toggleMenu()"><i class="fas fa-bars"></i></button>
    </div>
</nav>

<div class="main">

    <div class="page-head">
        <div>
            <h1><i class="fas fa-bell" style="color:var(--p)"></i> Notifications</h1>
            <p class="sub">All your alerts, updates, and decisions in one place.</p>
        </div>
        <div class="head-actions">
            <?php if($unreadTotal > 0): ?>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="action" value="mark_all_read">
                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-check-double"></i> Mark all as read</button>
                </form>
            <?php endif; ?>
            <?php if($readTotal > 0): ?>
                <form method="POST" style="display:inline" onsubmit="return confirm('Delete all read notifications? This cannot be undone.')">
                    <input type="hidden" name="action" value="delete_all_read">
                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                    <button type="submit" class="btn btn-outline btn-sm"><i class="fas fa-trash"></i> Delete read</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if($success): ?><div class="msg msg-success"><i class="fas fa-check-circle"></i> <?=htmlspecialchars($success)?></div><?php endif; ?>
    <?php if($error): ?><div class="msg msg-error"><i class="fas fa-exclamation-circle"></i> <?=htmlspecialchars($error)?></div><?php endif; ?>

    <div class="stats-row">
        <div class="stat-card">
            <div class="stat-num"><?=number_format($totalAll)?></div>
            <div class="stat-lbl">📬 Total</div>
        </div>
        <div class="stat-card" style="border-left:3px solid var(--d)">
            <div class="stat-num" style="color:var(--d)"><?=number_format($unreadTotal)?></div>
            <div class="stat-lbl">🔴 Unread</div>
        </div>
        <div class="stat-card" style="border-left:3px solid var(--a)">
            <div class="stat-num" style="color:var(--a)"><?=number_format($readTotal)?></div>
            <div class="stat-lbl">✅ Read</div>
        </div>
    </div>

    <div class="filters">
        <span style="font-size:.75rem;color:var(--tm);font-weight:600;margin-right:.3rem;">Filter:</span>
        <a href="notifications.php?filter=all" class="filter-chip <?=$filter==='all'?'active':''?>">All <span class="cnt">(<?=$totalAll?>)</span></a>
        <a href="notifications.php?filter=unread" class="filter-chip <?=$filter==='unread'?'active':''?>">Unread <span class="cnt">(<?=$unreadTotal?>)</span></a>
        <a href="notifications.php?filter=identity" class="filter-chip <?=$filter==='identity'?'active':''?>">🛡️ Identity</a>
        <a href="notifications.php?filter=order" class="filter-chip <?=$filter==='order'?'active':''?>">🛒 Orders</a>
        <a href="notifications.php?filter=system" class="filter-chip <?=$filter==='system'?'active':''?>">⚙️ System</a>
    </div>

    <?php if(empty($notifications)): ?>
        <div class="empty-state">
            <i class="fas fa-bell-slash"></i>
            <h3>No notifications<?= $filter !== 'all' ? ' in this filter' : '' ?></h3>
            <p>
                <?php if($filter === 'unread'): ?>
                    You're all caught up! No unread notifications.
                <?php elseif($filter === 'identity'): ?>
                    No identity change updates yet.
                <?php elseif($filter === 'order'): ?>
                    No order notifications yet.
                <?php elseif($filter === 'system'): ?>
                    No system notifications yet.
                <?php else: ?>
                    When something happens on your account, you'll see it here.
                <?php endif; ?>
            </p>
            <?php if($filter !== 'all'): ?>
                <a href="notifications.php?filter=all" class="btn btn-outline"><i class="fas fa-list"></i> View all</a>
            <?php else: ?>
                <a href="dashboard.php" class="btn btn-primary"><i class="fas fa-home"></i> Back to Dashboard</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="notif-list">
            <?php foreach($notifications as $n): 
                [$icon, $color] = notifIcon($n['type']);
                $category = notifCategoryLabel($n['type']);
                $isUnread = !$n['is_read'];
            ?>
                <div class="notif-item <?=$isUnread ? 'unread' : ''?>">
                    <?php if($isUnread): ?><span class="dot-unread" title="Unread"></span><?php endif; ?>
                    <div class="icon-wrap" style="color:<?=$color?>"><?=$icon?></div>
                    <div class="body">
                        <div class="title"><?=htmlspecialchars($n['title'])?></div>
                        <div class="message"><?=htmlspecialchars($n['message'])?></div>
                        <div class="meta">
                            <span class="tag"><?=$category?></span>
                            <span><i class="fas fa-clock"></i> <?=date('M j, Y · g:i A', strtotime($n['created_at']))?></span>
                            <?php if(!empty($n['action_url']) && !empty($n['action_label'])): ?>
                                <a href="<?=htmlspecialchars($n['action_url'])?>" style="color:var(--p);font-weight:700;text-decoration:none">
                                    <i class="fas fa-arrow-right"></i> <?=htmlspecialchars($n['action_label'])?>
                                </a>
                            <?php endif; ?>
                        </div>
                        <div class="actions">
                            <?php if($isUnread): ?>
                                <form method="POST" style="display:inline">
                                    <input type="hidden" name="action" value="mark_read">
                                    <input type="hidden" name="notif_id" value="<?=$n['id']?>">
                                    <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                                    <button type="submit" class="btn btn-ghost btn-sm"><i class="fas fa-check"></i> Mark read</button>
                                </form>
                            <?php endif; ?>
                            <form method="POST" style="display:inline" onsubmit="return confirm('Delete this notification?')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="notif_id" value="<?=$n['id']?>">
                                <input type="hidden" name="csrf_token" value="<?=$csrf_token?>">
                                <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--d)"><i class="fas fa-trash"></i> Delete</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if($totalPages > 1): ?>
        <div class="pagination">
            <?php if($pageNum > 1): ?>
                <a href="notifications.php?filter=<?=urlencode($filter)?>&p=<?=$pageNum-1?>"><i class="fas fa-chevron-left"></i> Prev</a>
            <?php else: ?>
                <span class="disabled"><i class="fas fa-chevron-left"></i> Prev</span>
            <?php endif; ?>

            <?php 
            $start = max(1, $pageNum - 2);
            $end = min($totalPages, $pageNum + 2);
            for($i = $start; $i <= $end; $i++): 
            ?>
                <?php if($i === $pageNum): ?>
                    <span class="current"><?=$i?></span>
                <?php else: ?>
                    <a href="notifications.php?filter=<?=urlencode($filter)?>&p=<?=$i?>"><?=$i?></a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if($pageNum < $totalPages): ?>
                <a href="notifications.php?filter=<?=urlencode($filter)?>&p=<?=$pageNum+1?>">Next <i class="fas fa-chevron-right"></i></a>
            <?php else: ?>
                <span class="disabled">Next <i class="fas fa-chevron-right"></i></span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    <?php endif; ?>

</div>

<footer class="footer">
    <p>&copy; <?=date('Y')?> SmartFarm Technologies · <a href="dashboard.php">Dashboard</a> · <a href="profile.php">Profile</a></p>
</footer>

<script>
function toggleMenu() {
    document.getElementById('navLinks').classList.toggle('show');
}
document.addEventListener('click', function(e) {
    const navLinks = document.getElementById('navLinks');
    const toggle = document.querySelector('.menu-toggle');
    if (navLinks.classList.contains('show') && !navLinks.contains(e.target) && !toggle.contains(e.target)) {
        navLinks.classList.remove('show');
    }
});
</script>
</body>
</html>