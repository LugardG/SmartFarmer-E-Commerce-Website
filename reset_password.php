<?php
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime'=>7200,'path'=>'/','secure'=>false,'httponly'=>true,'samesite'=>'Strict']);
session_start();
require_once 'db.php';

$err  = '';
$msg  = '';
$done = false;

$rawToken = $_GET['token'] ?? $_POST['token'] ?? '';

if ($rawToken === '') {
    header('Location: forgot_password.php');
    exit;
}

$tokenHash = hash('sha256', $rawToken);

// Look up the token
$record = db_get_row(
    "SELECT * FROM password_resets WHERE token_hash = ? LIMIT 1",
    [$tokenHash]
);

$tokenValid = $record
    && (int)$record['used'] === 0
    && strtotime($record['expires_at']) > time();

if (!$tokenValid) {
    $err = "This reset link is invalid or has expired. Please request a new one.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tokenValid) {
    $newPassword     = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (strlen($newPassword) < 6) {
        $err = "Password must be at least 6 characters.";
    } elseif ($newPassword !== $confirmPassword) {
        $err = "Passwords do not match.";
    } else {
        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

        // Check if new password is the same as the old one.
        $currentUser = db_get_row("SELECT password_hash FROM users WHERE user_id = ?", [$record['user_id']]);
        if ($currentUser && password_verify($newPassword, $currentUser['password_hash'])) {
            $err = "Your new password cannot be the same as your old password.";
        } else {
                    // 1. Get the actual user's integer ID first (aligning with your login logic)
        $actualUser = db_get_row("SELECT id FROM users WHERE user_id = ?", [$record['user_id']]);
        
        if ($actualUser) {
            // 2. Update password AND invalidate the session token
            db_exec("UPDATE users SET password_hash = ?, session_token = NULL WHERE id = ?", 
                    [$newHash, $actualUser['id']]);

            // 3. Mark this token used
            db_exec("UPDATE password_resets SET used = 1 WHERE id = ?", [$record['id']]);

            // 4. Invalidate any other tokens for this user
            db_exec("UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0",
                       [$record['user_id']]);

            $done = true;
            $msg  = "Your password has been reset successfully. Any other active sessions have been logged out. You can now log in with your new password.";
        } else {
            $err = "Something went wrong. User not found.";
        }
    }
}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - SmartFarmer</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;
               background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);
               min-height:100vh; padding:20px; display:flex; align-items:center; justify-content:center; }
        .container { max-width:450px; width:100%; background:#fff; border-radius:20px;
                     box-shadow:0 20px 60px rgba(0,0,0,0.3); overflow:hidden; }
        .header { background:linear-gradient(135deg,#2e7d32,#1b5e20); color:#fff; padding:30px; text-align:center; }
        .header h1 { font-size:1.8em; margin-bottom:8px; }
        .content { padding:30px; }
        label { display:block; margin-bottom:8px; font-weight:600; color:#333; }
        .pwd-wrap { position:relative; }
        input { width:100%; padding:12px; padding-right:40px; border:2px solid #e0e0e0;
                border-radius:8px; font-size:14px; transition:border-color .3s; }
        input:focus { outline:none; border-color:#2e7d32; }
        .toggle-btn { position:absolute; right:10px; top:50%; transform:translateY(-50%);
                      background:none; border:none; cursor:pointer; color:#666; font-size:1.1rem; }
        .form-group { margin-bottom:18px; }
        button.submit { width:100%; padding:14px; margin-top:10px; background:#2e7d32; color:#fff;
                        border:none; border-radius:8px; font-size:16px; font-weight:600; cursor:pointer; }
        button.submit:hover { background:#1b5e20; }
        .error { background:#f8d7da; color:#721c24; padding:12px; border-radius:8px;
                 margin-bottom:20px; border:1px solid #f5c6cb; }
        .success { background:#d4edda; color:#155724; padding:12px; border-radius:8px;
                   margin-bottom:20px; border:1px solid #c3e6cb; }
        .link { text-align:center; margin-top:20px; font-size:14px; }
        a { color:#2e7d32; text-decoration:none; }
        a:hover { text-decoration:underline; }
        .info-text { font-size:12px; color:#666; margin-top:5px; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🔒 Reset Password</h1>
            <p>Choose a new password</p>
        </div>
        <div class="content">
            <?php if ($err): ?>
                <div class="error">❌ <?php echo htmlspecialchars($err); ?></div>
            <?php endif; ?>
            <?php if ($msg): ?>
                <div class="success">✅ <?php echo htmlspecialchars($msg); ?></div>
            <?php endif; ?>

            <?php if ($done): ?>
                <div class="link">
                    <a href="index.php?page=login">→ Go to Login</a>
                </div>
            <?php elseif ($tokenValid): ?>
                <form method="POST">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($rawToken); ?>">

                    <div class="form-group">
                        <label>New Password</label>
                        <div class="pwd-wrap">
                            <input type="password" name="password" id="password" required minlength="6">
                            <button type="button" class="toggle-btn" onclick="togglePwd('password','icon1')">
                                <i class="fas fa-eye" id="icon1"></i>
                            </button>
                        </div>
                        <div class="info-text">Minimum 6 characters</div>
                    </div>

                    <div class="form-group">
                        <label>Confirm New Password</label>
                        <div class="pwd-wrap">
                            <input type="password" name="confirm_password" id="confirm_password" required>
                            <button type="button" class="toggle-btn" onclick="togglePwd('confirm_password','icon2')">
                                <i class="fas fa-eye" id="icon2"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="submit">Reset Password</button>
                </form>
            <?php else: ?>
                <div class="link">
                    <a href="forgot_password.php">→ Request a new reset link</a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        function togglePwd(id, iconId) {
            const input = document.getElementById(id);
            const icon  = document.getElementById(iconId);
            if (input.type === 'password') {
                input.type = 'text';
                icon.classList.replace('fa-eye','fa-eye-slash');
            } else {
                input.type = 'password';
                icon.classList.replace('fa-eye-slash','fa-eye');
            }
        }
    </script>
</body>
</html>