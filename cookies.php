<?php $pageTitle = 'Cookie Policy'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cookie Policy - SmartFarm Kenya</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root{--p:#2D6A4F;--pd:#1B4332;--a:#52B788;--bg:#F8FAF9;--b2:#FFF;--t:#1B4332;--tm:#6B9080;--bl:#E8F0EC;--r:12px;--rx:20px}
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--t);line-height:1.7}
        .navbar{background:var(--b2);border-bottom:1px solid var(--bl);padding:0 1.5rem;display:flex;align-items:center;height:60px;position:sticky;top:0;z-index:100}
        .logo{display:flex;align-items:center;gap:8px;text-decoration:none;color:var(--t);font-size:1.3rem;font-weight:800}
        .logo-icon{width:36px;height:36px;background:linear-gradient(135deg,var(--p),#40916C);border-radius:10px;display:flex;align-items:center;justify-content:center;color:#fff;font-size:1rem}
        .logo span{color:var(--p)}
        .container{max-width:900px;margin:2rem auto;padding:0 1.5rem}
        .policy-card{background:var(--b2);border-radius:var(--rx);padding:2.5rem;border:1px solid var(--bl);box-shadow:0 2px 8px rgba(0,0,0,.05)}
        h1{font-size:2rem;color:var(--pd);margin-bottom:.5rem}
        .last-updated{color:var(--tm);font-size:.85rem;margin-bottom:2rem;padding-bottom:1rem;border-bottom:1px solid var(--bl)}
        h2{font-size:1.3rem;color:var(--p);margin:1.8rem 0 .8rem}
        p{margin-bottom:.8rem;font-size:.9rem}
        ul{margin:.5rem 0 1rem 1.5rem;font-size:.9rem}
        li{margin-bottom:.4rem}
        table{width:100%;border-collapse:collapse;margin:1rem 0;font-size:.85rem}
        th{background:var(--p);color:#fff;padding:.6rem .8rem;text-align:left}
        td{padding:.6rem .8rem;border-bottom:1px solid var(--bl)}
        tr:nth-child(even){background:#f9fafb}
        .highlight-box{background:#e8f5e9;padding:1rem 1.2rem;border-radius:8px;border-left:4px solid var(--p);margin:1rem 0;font-size:.9rem}
        .footer{text-align:center;padding:2rem;color:var(--tm);font-size:.8rem;margin-top:3rem}
        .footer a{color:var(--p);text-decoration:none}
        @media(max-width:768px){.policy-card{padding:1.5rem}h1{font-size:1.5rem}}
    </style>
</head>
<body>

<nav class="navbar">
    <a href="index.php" class="logo">
        <div class="logo-icon"><i class="fas fa-seedling"></i></div>
        Smart<span>Farm</span>
    </a>
</nav>

<div class="container">
    <div class="policy-card">
        <h1>🍪 Cookie Policy</h1>
        <p class="last-updated">Last updated: <?=date('F j, Y')?></p>
        
        <p>This Cookie Policy explains how SmartFarm Kenya uses cookies and similar technologies to recognize you when you visit our platform.</p>

        <h2>1. What Are Cookies?</h2>
        <p>Cookies are small text files that are placed on your device when you visit a website. They are widely used to make websites work more efficiently and provide information to the site owners.</p>

        <h2>2. Types of Cookies We Use</h2>
        
        <table>
            <thead>
                <tr><th>Cookie Type</th><th>Purpose</th><th>Duration</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td><strong>Essential Cookies</strong></td>
                    <td>Required for platform functionality - session management, security, and user authentication</td>
                    <td>Session (deleted when browser closes)</td>
                </tr>
                <tr>
                    <td><strong>Preference Cookies</strong></td>
                    <td>Remember your settings and preferences (language, location)</td>
                    <td>30 days</td>
                </tr>
                <tr>
                    <td><strong>Analytics Cookies</strong></td>
                    <td>Help us understand how users interact with the platform to improve services</td>
                    <td>2 years</td>
                </tr>
                <tr>
                    <td><strong>Security Cookies</strong></td>
                    <td>Protect against fraud, unauthorized access, and maintain platform integrity</td>
                    <td>Session</td>
                </tr>
            </tbody>
        </table>

        <h2>3. Specific Cookies We Use</h2>
        <table>
            <thead>
                <tr><th>Cookie Name</th><th>Purpose</th><th>Type</th></tr>
            </thead>
            <tbody>
                <tr><td>SMARTFARMER_SESSION</td><td>Maintains your login session and cart data</td><td>Essential</td></tr>
                <tr><td>user_preferences</td><td>Stores your location and display preferences</td><td>Preference</td></tr>
                <tr><td>csrf_token</td><td>Protects against cross-site request forgery attacks</td><td>Security</td></tr>
                <tr><td>last_visit</td><td>Tracks last visit for activity monitoring</td><td>Analytics</td></tr>
            </tbody>
        </table>

        <h2>4. Third-Party Cookies</h2>
        <p>We may use third-party services that set their own cookies:</p>
        <ul>
            <li><strong>Google Fonts:</strong> For consistent typography</li>
            <li><strong>Font Awesome:</strong> For icon display</li>
        </ul>
        <p>These third parties have their own privacy and cookie policies.</p>

        <h2>5. How to Control Cookies</h2>
        <p>You can control and manage cookies through your browser settings:</p>
        <ul>
            <li><strong>Chrome:</strong> Settings → Privacy and Security → Cookies</li>
            <li><strong>Firefox:</strong> Options → Privacy & Security → Cookies</li>
            <li><strong>Safari:</strong> Preferences → Privacy → Cookies</li>
            <li><strong>Edge:</strong> Settings → Cookies and Site Permissions</li>
        </ul>

        <div class="highlight-box">
            <strong>⚠️ Important:</strong> Disabling essential cookies will prevent you from logging in and using core platform features like marketplace transactions and messaging.
        </div>

        <h2>6. Changes to Cookie Policy</h2>
        <p>We may update this policy periodically. Changes will be posted on this page with an updated date.</p>

        <h2>7. Contact</h2>
        <div class="highlight-box">
            <strong>SmartFarm Kenya</strong><br>
            📧 <a href="mailto:machariageorgy@gmail.com" style="color:var(--p)">machariageorgy@gmail.com</a>
        </div>
    </div>
</div>

<div class="footer">
    <p>&copy; <?=date('Y')?> SmartFarm Technologies. All rights reserved.</p>
    <p>
        <a href="privacy.php">Privacy Policy</a> | 
        <a href="terms.php">Terms of Service</a> | 
        <a href="cookies.php">Cookie Policy</a> | 
        <a href="gdpr.php">GDPR</a> | 
        <a href="index.php">Home</a>
    </p>
</div>

</body>
</html>