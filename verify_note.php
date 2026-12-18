<?php
// verify_note.php — Public QR verification page
// The QR code on every note links here with ?type=...&number=...&hash=...
// If the params match a real row in the corresponding table, the note is declared authentic.
// No personal data is ever shown on this page — only a summary.

require_once 'db.php';

$type   = $_GET['type']   ?? 'delivery';
$number = trim($_GET['number'] ?? '');
$hash   = trim($_GET['hash']   ?? '');

$isValid = false;
$note    = null;

if ($number !== '' && $hash !== '' && in_array($type, ['delivery', 'receipt'], true)) {
    $table = ($type === 'receipt') ? 'goods_received_notes' : 'delivery_notes';
    $note  = db_get_row("SELECT * FROM {$table} WHERE note_number = ? AND verification_hash = ?", [$number, $hash]);
    if ($note) $isValid = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Verify Note · SmartFarm Kenya</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
    *{margin:0;padding:0;box-sizing:border-box}
    body{font-family:'Inter',sans-serif;background:#F8FAF9;color:#1B4332;padding:2rem;display:flex;align-items:center;justify-content:center;min-height:100vh}
    .card{background:#fff;border-radius:16px;padding:2rem;max-width:560px;width:100%;box-shadow:0 8px 32px rgba(0,0,0,.08);text-align:center}
    .brand{display:flex;align-items:center;justify-content:center;gap:.6rem;font-weight:800;font-size:1.4rem;color:#2D6A4F;margin-bottom:1.5rem}
    .brand .logo{width:38px;height:38px;background:linear-gradient(135deg,#2D6A4F,#52B788);color:#fff;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:1.1rem}
    .badge{display:block;padding:1.5rem;border-radius:12px;font-weight:700;font-size:1rem;margin-bottom:1rem;line-height:1.4}
    .badge.ok{background:#D8F3DC;color:#2D6A4F;border:1px solid #B7E4C7}
    .badge.no{background:#FFD6D6;color:#A4161A;border:1px solid #F5C2C2}
    .badge .icon{display:block;font-size:2.5rem;margin-bottom:.6rem}
    .row{display:flex;justify-content:space-between;padding:.65rem 0;border-bottom:1px solid #F0F4F2;font-size:.9rem;text-align:left}
    .row:last-child{border-bottom:none}
    .row .lbl{color:#6B9080;font-weight:600}
    .row .val{font-weight:700;color:#1B4332;text-align:right;max-width:60%;word-break:break-word}
    .hint{font-size:.78rem;color:#6B9080;margin-top:1rem;line-height:1.5}
    .footer{margin-top:1.5rem;padding-top:1rem;border-top:1px solid #F0F4F2;font-size:.75rem;color:#95B7A8}
</style>
</head>
<body>
<div class="card">
    <div class="brand"><div class="logo">🌱</div> SmartFarm Kenya</div>

    <?php if ($isValid): ?>
        <div class="badge ok">
            <span class="icon">✅</span>
            This document is authentic and was issued by SmartFarm Kenya.
        </div>
        <div class="row">
            <span class="lbl">Note Type</span>
            <span class="val"><?=htmlspecialchars(ucfirst($type))?> Note</span>
        </div>
        <div class="row">
            <span class="lbl">Note Number</span>
            <span class="val"><?=htmlspecialchars($note['note_number'])?></span>
        </div>
        <div class="row">
            <span class="lbl">Product</span>
            <span class="val"><?=htmlspecialchars($note['product_name'] ?? '—')?></span>
        </div>
        <div class="row">
            <span class="lbl">Quantity</span>
            <span class="val"><?=number_format((float)$note['quantity'], 2)?> <?=htmlspecialchars($note['unit'] ?? '')?></span>
        </div>
        <div class="row">
            <span class="lbl">Issued On</span>
            <span class="val"><?=date('M j, Y · g:i A', strtotime($note['generated_at']))?></span>
        </div>
        <p class="hint">
            For your privacy, this page only confirms authenticity.
            Full details (names, contact, addresses) appear only on the original printed note.
        </p>
    <?php else: ?>
        <div class="badge no">
            <span class="icon">❌</span>
            This document could not be verified.
        </div>
        <p class="hint">
            The note number or verification code does not match any document issued by SmartFarm Kenya.
            The note may have been altered, copied, or never issued by the platform.
        </p>
        <p class="hint" style="margin-top:1rem">
            If you believe this is in error, please contact customer care at
            <strong>+254 703 378 569</strong>.
        </p>
    <?php endif; ?>

    <div class="footer">
        SmartFarm Kenya · <?=date('Y')?>
    </div>
</div>
</body>
</html>