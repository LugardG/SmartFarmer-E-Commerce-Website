<?php
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime'=>7200,'path'=>'/','secure'=>false,'httponly'=>true,'samesite'=>'Strict']);
session_start();
require_once 'db.php';

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = "Please enter a valid email address.";
    } else {
        // ALWAYS show the same message (prevents user enumeration)
        $msg = "If an account exists with that email, a reset link has been sent. Check your inbox (and spam folder).";

        $user = db_get_row("SELECT user_id, email, name FROM users WHERE email = ? LIMIT 1", [$email]);

        if ($user) {
            // 1. Invalidate all previous unused tokens for this user
            db_exec("UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0", [$user['user_id']]);

            // 2. Generate cryptographically secure token
            $rawToken   = bin2hex(random_bytes(32));          // 64 hex chars
            $tokenHash  = hash('sha256', $rawToken);
            $expiresAt  = date('Y-m-d H:i:s', time() + 3600); // 1 hour

            db_insert('password_resets', [
                'user_id'    => $user['user_id'],
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'used'       => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            // 3. Build reset URL — adjust base URL to your real domain
            $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                     . '://' . $_SERVER['HTTP_HOST']
                     . rtrim(dirname($_SERVER['PHP_SELF']), '/\\');
            $resetLink = $baseUrl . '/reset_password.php?token=' . urlencode($rawToken);

            // 4. Send email (or log it locally for testing)
            $subject = "Reset your SmartFarmer password";
            $body    = "Hi " . $user['name'] . ",\n\n"
                     . "We received a request to reset your SmartFarmer password.\n\n"
                     . "Click the link below to set a new password (valid for 1 hour):\n\n"
                     . $resetLink . "\n\n"
                     . "If you did not request this, you can safely ignore this email.\n\n"
                     . "— SmartFarmer Team";

            $headers = "From: no-reply@smartfarmer.co.ke\r\n"
                     . "Reply-To: support@smartfarmer.co.ke\r\n"
                     . "Content-Type: text/plain; charset=UTF-8\r\n";

            // Local testing fallback: if on localhost, log the link instead of trying to send an email
            if (in_array($_SERVER['HTTP_HOST'], ['localhost', '127.0.0.1'])) {
                error_log("=========================================");
                error_log("PASSWORD RESET LINK FOR: " . $email);
                error_log($resetLink);
                error_log("=========================================");
            } else {
                @mail($email, $subject, $body, $headers);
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
    <title>Forgot Password - SmartFarmer</title>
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
        input { width:100%; padding:12px; border:2px solid #e0e0e0; border-radius:8px;
                font-size:14px; transition:border-color .3s; }
        input:focus { outline:none; border-color:#2e7d32; }
        button { width:100%; padding:14px; margin-top:20px; background:#2e7d32; color:#fff;
                 border:none; border-radius:8px; font-size:16px; font-weight:600; cursor:pointer; }
        button:hover { background:#1b5e20; }
        .error { background:#f8d7da; color:#721c24; padding:12px; border-radius:8px;
                 margin-bottom:20px; border:1px solid #f5c6cb; }
        .success { background:#d4edda; color:#155724; padding:12px; border-radius:8px;
                   margin-bottom:20px; border:1px solid #c3e6cb; }
        .link { text-align:center; margin-top:20px; font-size:14px; }
        a { color:#2e7d32; text-decoration:none; }
        a:hover { text-decoration:underline; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🔑 Forgot Password</h1>
            <p>We'll email you a reset link</p>
        </div>
        <div class="content">
            <?php if ($err): ?>
                <div class="error">❌ <?php echo htmlspecialchars($err); ?></div>
            <?php endif; ?>
            <?php if ($msg): ?>
                <div class="success">✅ <?php echo htmlspecialchars($msg); ?></div>
            <?php endif; ?>

            <?php if (!$msg): ?>
            <form method="POST">
                <label>Email Address</label>
                <input type="email" name="email" required autofocus
                       value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>"
                       placeholder="you@example.com">
                <button type="submit">Send Reset Link</button>
            </form>
            <?php endif; ?>

            <div class="link">
                <a href="index.php?page=login">← Back to Login</a>
            </div>
        </div>
    </div>
</body>
</html>