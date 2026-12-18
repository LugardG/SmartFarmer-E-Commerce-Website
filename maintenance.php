<?php
// maintenance.php - Click-safe version
http_response_code(503);
header('Retry-After: 3600');

session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

$maintenanceMode    = '1';
$maintenanceMessage = 'We are upgrading our systems. Please check back shortly.';
$updatedAt          = '';

if (function_exists('db_get_value')) {
    try {
        $v = db_get_value("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
        if ($v !== null) $maintenanceMode = $v;

        $m = db_get_value("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_message'");
        if (!empty($m)) $maintenanceMessage = $m;

        $u = db_get_value("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_updated_at'");
        if (!empty($u)) $updatedAt = $u;
    } catch (Exception $e) {}
}

if ($maintenanceMode != '1') {
    header('Location: index.php');
    exit;
}

$role = $_SESSION['user']['role'] ?? $_SESSION['user_role'] ?? '';
if (in_array($role, ['admin', 'super_admin'], true)) {
    header('Location: super_admin_dashboard.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Under Maintenance — SmartFarm</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
    :root{--p:#2D6A4F;--pd:#1B4332;--a:#52B788}
    *{margin:0;padding:0;box-sizing:border-box}

    html, body {
        min-height: 100%;
    }

    body{
        font-family:'Inter',sans-serif;
        background: linear-gradient(135deg,#0F2419 0%,#1B4332 55%,#0F2419 100%);
        color:#fff;
        display:flex;
        align-items:center;
        justify-content:center;
        padding:2rem;
        min-height:100vh;
    }

    .wrap{
        max-width:640px;
        width:100%;
        text-align:center;
        position:relative;
        z-index:10;
    }

    .brand{
        display:inline-flex;align-items:center;gap:.6rem;
        font-size:1.6rem;font-weight:800;
        margin-bottom:2rem;
        color:#fff;text-decoration:none;
        letter-spacing:-.5px;
    }
    .brand .icon{
        width:44px;height:44px;border-radius:12px;
        background:linear-gradient(135deg,var(--p),var(--a));
        display:flex;align-items:center;justify-content:center;font-size:1.3rem;
        box-shadow:0 8px 24px rgba(82,183,136,.35);
    }
    .brand span{color:var(--a)}

    .card{
        background:rgba(255,255,255,.05);
        border:1px solid rgba(255,255,255,.08);
        border-radius:28px;
        padding:3rem 2.5rem;
        box-shadow:0 24px 64px rgba(0,0,0,.4);
    }

    .icon-wrap{
        width:96px;height:96px;
        border-radius:50%;
        background:rgba(82,183,136,.1);
        border:2px solid rgba(82,183,136,.3);
        display:flex;align-items:center;justify-content:center;
        margin:0 auto 1.5rem;
    }
    .icon-wrap i{
        font-size:2.4rem;
        color:var(--a);
    }

    h1{
        font-size:2rem;
        font-weight:800;
        letter-spacing:-.5px;
        margin-bottom:.8rem;
    }
    h1 .accent{color:var(--a)}

    .subtitle{
        color:rgba(255,255,255,.7);
        font-size:.95rem;
        line-height:1.6;
        margin-bottom:1.8rem;
    }

    .message-box{
        background:rgba(82,183,136,.08);
        border:1px solid rgba(82,183,136,.2);
        border-left:4px solid var(--a);
        border-radius:14px;
        padding:1.2rem 1.4rem;
        text-align:left;
        margin-bottom:2rem;
        font-size:.9rem;
        line-height:1.6;
        color:rgba(255,255,255,.9);
        white-space:pre-line;
    }
    .message-box .label{
        display:flex;align-items:center;gap:.5rem;
        font-size:.7rem;font-weight:700;text-transform:uppercase;
        letter-spacing:1.5px;color:var(--a);
        margin-bottom:.6rem;
    }

    /* ============ BUTTONS — direct, clickable ============ */
    .actions{
        display:flex;
        gap:.75rem;
        justify-content:center;
        flex-wrap:wrap;
        margin-bottom:1.5rem;
        position:relative;
        z-index:20;
    }

    .btn{
        display:inline-flex;
        align-items:center;
        justify-content:center;
        gap:.5rem;
        padding:16px 28px;
        border-radius:40px;
        font-weight:600;
        font-size:.9rem;
        font-family:'Inter',sans-serif;
        cursor:pointer;
        transition:all .25s ease;
        text-decoration:none;
        border:none;
        position:relative;
        z-index:21;
        min-width:180px;
    }

    .btn-primary{
        background:linear-gradient(135deg,var(--p),var(--a));
        color:#fff;
        box-shadow:0 8px 24px rgba(82,183,136,.3);
    }
    .btn-primary:hover{
        transform:translateY(-2px);
        box-shadow:0 12px 32px rgba(82,183,136,.5);
    }
    .btn-primary:active{
        transform:translateY(0);
    }

    .btn-ghost{
        background:rgba(255,255,255,.08);
        color:#fff;
        border:1.5px solid rgba(255,255,255,.2);
    }
    .btn-ghost:hover{
        background:rgba(255,255,255,.15);
        border-color:rgba(255,255,255,.35);
    }
    .btn-ghost:active{
        transform:scale(.98);
    }

    .status-row{
        display:flex;justify-content:center;gap:2rem;
        flex-wrap:wrap;
        padding-top:1.5rem;
        border-top:1px solid rgba(255,255,255,.06);
    }
    .status-item{text-align:center}
    .status-item .lbl{
        font-size:.65rem;text-transform:uppercase;letter-spacing:1.2px;
        color:rgba(255,255,255,.4);margin-bottom:.3rem;font-weight:600;
    }
    .status-item .val{
        font-size:.85rem;color:#fff;font-weight:600;
        display:flex;align-items:center;gap:.4rem;justify-content:center;
    }
    .status-item .val .dot{
        width:8px;height:8px;border-radius:50%;background:#EF476F;
        animation:pulse 1.5s ease-in-out infinite;
    }
    @keyframes pulse{0%,100%{opacity:1}50%{opacity:.4}}

    .footer-note{
        margin-top:2rem;
        font-size:.75rem;
        color:rgba(255,255,255,.4);
        line-height:1.6;
    }
    .footer-note a{color:var(--a);text-decoration:none}
    .footer-note a:hover{text-decoration:underline}

    @media(max-width:520px){
        .card{padding:2rem 1.5rem;border-radius:22px}
        h1{font-size:1.5rem}
        .icon-wrap{width:76px;height:76px}
        .icon-wrap i{font-size:1.8rem}
        .status-row{gap:1.2rem}
        .actions{flex-direction:column;width:100%}
        .btn{width:100%;min-width:0}
    }
</style>
</head>
<body>
<div class="wrap">

    <a href="index.php" class="brand">
        <div class="icon"><i class="fas fa-seedling"></i></div>
        Smart<span>Farm</span>
    </a>

    <div class="card">
        <div class="icon-wrap">
            <i class="fas fa-cog"></i>
        </div>

        <h1>We'll be back <span class="accent">soon</span></h1>
        <p class="subtitle">
            SmartFarm is currently undergoing scheduled maintenance.<br>
            We're making things better for you — thanks for your patience.
        </p>

        <div class="message-box">
            <div class="label"><i class="fas fa-info-circle"></i> Message from our team</div>
            <?= htmlspecialchars($maintenanceMessage) ?>
        </div>

        <div class="actions">
            <a href="index.php" class="btn btn-primary" id="homeBtn">
                <i class="fas fa-home"></i> Back to Home
            </a>
            <button type="button" class="btn btn-ghost" id="retryBtn" onclick="location.reload();">
                <i class="fas fa-sync-alt"></i> Retry Now
            </button>
        </div>

        <div class="status-row">
            <div class="status-item">
                <div class="lbl">System Status</div>
                <div class="val"><span class="dot"></span> Maintenance</div>
            </div>
            <?php if($updatedAt): ?>
            <div class="status-item">
                <div class="lbl">Since</div>
                <div class="val"><?= date('M j, Y · g:i A', strtotime($updatedAt)) ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <p class="footer-note">
        &copy; <?= date('Y') ?> SmartFarm Technologies · Kenya<br>
        For urgent matters, email <a href="mailto:support@smartfarm.co.ke">support@smartfarm.co.ke</a>
    </p>

</div>

<script>
// Belt-and-suspenders: attach click handlers via JS too
// in case CSS or something else is blocking the default navigation.
document.addEventListener('DOMContentLoaded', function () {
    var homeBtn = document.getElementById('homeBtn');
    if (homeBtn) {
        homeBtn.addEventListener('click', function (e) {
            // Let the default navigation happen naturally.
            // This just logs to console so you can verify the click fires.
            console.log('Back to Home clicked → navigating to index.php');
        });
    }

    var retryBtn = document.getElementById('retryBtn');
    if (retryBtn) {
        retryBtn.addEventListener('click', function (e) {
            console.log('Retry Now clicked → reloading page');
        });
    }
});
</script>
</body>
</html>