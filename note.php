<?php
// note.php — Printable Delivery Note OR Goods Received Note
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/note_error_log.txt');

session_name('SMARTFARMER_SESSION');
session_start();
require_once 'db.php';

$type = $_GET['type'] ?? 'delivery';
$id   = (int)($_GET['id'] ?? 0);
$hash = trim($_GET['hash'] ?? '');

if (!$id) { die('Note ID missing.'); }

if ($type === 'receipt') {
    $note = db_get_row("SELECT * FROM goods_received_notes WHERE id = ?", [$id]);
    $title = 'GOODS RECEIVED NOTE';
} else {
    $note = db_get_row("SELECT * FROM delivery_notes WHERE id = ?", [$id]);
    $title = 'DELIVERY NOTE';
}

if (!$note) { die('Note not found in database.'); }

// Safe access control
$allowed = false;
$storedHash = $note['verification_hash'] ?? '';
if ($hash && $storedHash && hash_equals($storedHash, $hash)) $allowed = true;

$sessUser = $_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0;
$sessRole = $_SESSION['user']['role'] ?? $_SESSION['user_role'] ?? '';

if ($sessUser && in_array((int)$sessUser, [(int)($note['buyer_id'] ?? 0), (int)($note['seller_id'] ?? 0), (int)($note['driver_user_id'] ?? 0)], true)) $allowed = true;
if ($sessRole === 'admin' || $sessRole === 'super_admin') $allowed = true;

if (!$allowed) { die('Access denied. Invalid hash or session.'); }

// Safe variable extraction
$isCopy      = !empty($note['is_copy']);
$genBy       = $note['generated_by_role'] ?? 'driver';
$origId      = (int)($note['original_id'] ?? 0);
$origNum     = null;

if ($isCopy && $origId > 0) {
    $orig = ($type === 'receipt') ? db_get_row("SELECT note_number FROM goods_received_notes WHERE id = ?", [$origId]) : db_get_row("SELECT note_number FROM delivery_notes WHERE id = ?", [$origId]);
    if ($orig) $origNum = $orig['note_number'];
}

// Build URL safely
$proto = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
$host  = $_SERVER['HTTP_HOST'] ?? 'localhost';
$dir   = rtrim(dirname($_SERVER['PHP_SELF'] ?? ''), '/\\');
$vUrl  = $proto . '://' . $host . $dir . '/verify_note.php?type=' . urlencode($type) . '&number=' . urlencode($note['note_number'] ?? '') . '&hash=' . urlencode($storedHash);
$qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=140x140&data=' . urlencode($vUrl);

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?=$title?> · <?=htmlspecialchars($note['note_number'] ?? 'N/A')?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
<style>
body{font-family:'Inter',sans-serif;background:#F8FAF9;padding:2rem;color:#1B4332}
.note{max-width:800px;margin:0 auto;background:#fff;padding:2rem;border-radius:14px;box-shadow:0 4px 20px rgba(0,0,0,.06);position:relative;overflow:hidden}
.head{display:flex;justify-content:space-between;border-bottom:2px solid #2D6A4F;padding-bottom:1rem;margin-bottom:1.5rem;z-index:2;position:relative}
.title{text-align:center;font-size:1.5rem;font-weight:800;color:#0B8457;margin-bottom:1.5rem;position:relative;z-index:2}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:1rem;position:relative;z-index:2}
.box{background:#F8FAF9;padding:1rem;border-radius:8px;border-left:3px solid #52B788}
.lbl{font-size:.7rem;text-transform:uppercase;color:#6B9080;font-weight:800;margin-bottom:.2rem}
.val{font-size:.9rem;font-weight:600}
.qr{margin-top:1.5rem;padding-top:1.5rem;border-top:1px dashed #E8ECEA;display:flex;justify-content:space-between;align-items:center;position:relative;z-index:2}
.footer{margin-top:2rem;padding-top:1rem;border-top:1px solid #E8ECEA;font-size:.7rem;color:#95B7A8;text-align:center;position:relative;z-index:2}
.watermark{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%) rotate(-35deg);font-size:140px;font-weight:900;color:rgba(239,71,111,0.10);pointer-events:none;z-index:0;letter-spacing:12px}
.badge-copy{position:absolute;top:14px;right:14px;background:#EF476F;color:#fff;padding:.3rem .8rem;border-radius:6px;font-size:.7rem;font-weight:800;z-index:10}
.btn{display:inline-block;background:#2D6A4F;color:#fff;padding:.6rem 1.2rem;border-radius:8px;text-decoration:none;font-weight:600;font-size:.8rem;margin-left:.5rem}
@media print{.btn{display:none}body{background:#fff;padding:0}}
</style>
</head>
<body>
<div style="max-width:800px;margin:0 auto 1rem;text-align:right">
    <a href="#" class="btn" onclick="window.print()">Print / Save PDF</a>
    <a href="javascript:history.back()" class="btn" style="background:#fff;color:#2D6A4F;border:2px solid #2D6A4F">Back</a>
</div>
<div class="note">
    <?php if($isCopy): ?>
        <div class="watermark">COPY</div>
        <div class="badge-copy">COPY · Orig. <?=ucfirst(htmlspecialchars($genBy))?></div>
    <?php endif; ?>
    
    <div class="head">
        <div style="font-weight:800;color:#2D6A4F;font-size:1.2rem">🌱 SmartFarm Kenya</div>
        <div style="text-align:right;font-size:.8rem;color:#6B9080">
            <strong style="display:block;color:#1B4332;font-size:1rem"><?=$title?></strong>
            <?=htmlspecialchars($note['note_number'] ?? '')?><br>
            <?=date('M j, Y · g:i A', strtotime($note['generated_at'] ?? 'now'))?>
        </div>
    </div>
    
    <div class="title"><?=$title?></div>
    
    <div class="grid">
        <div class="box"><div class="lbl">Product</div><div class="val"><?=htmlspecialchars($note['product_name'] ?? '—')?></div></div>
        <div class="box"><div class="lbl">Quantity</div><div class="val"><?=number_format((float)($note['quantity'] ?? 0), 2)?> <?=htmlspecialchars($note['unit'] ?? '')?></div></div>
        <div class="box"><div class="lbl">Seller</div><div class="val"><?=htmlspecialchars($note['seller_name'] ?? '—')?></div></div>
        <div class="box"><div class="lbl">Buyer</div><div class="val"><?=htmlspecialchars($note['buyer_name'] ?? '—')?></div></div>
        <div class="box"><div class="lbl">Driver</div><div class="val"><?=htmlspecialchars($note['driver_name'] ?? '—')?></div></div>
        <div class="box"><div class="lbl">Vehicle</div><div class="val"><?=htmlspecialchars($note['vehicle_label'] ?? '—')?> · <?=htmlspecialchars($note['vehicle_plate'] ?? '')?></div></div>
        <div class="box" style="grid-column:span 2"><div class="lbl">Pickup</div><div class="val"><?=htmlspecialchars($note['pickup_address'] ?? '—')?></div></div>
        <div class="box" style="grid-column:span 2"><div class="lbl">Drop-off</div><div class="val"><?=htmlspecialchars($note['dropoff_address'] ?? '—')?></div></div>
    </div>

    <div class="qr">
        <div style="font-size:.8rem;color:#6B9080;flex:1">
            <strong>Verify Authenticity</strong><br>
            Scan to verify this document at <?=htmlspecialchars($vUrl)?>
        </div>
        <img src="<?=$qrUrl?>" alt="QR Code">
    </div>

    <div class="footer">
        Document ID: <?=htmlspecialchars($storedHash)?> · Generated by SmartFarm
    </div>
</div>
</body>
</html>