<?php $pageTitle = 'Privacy Policy'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Privacy Policy - SmartFarm Kenya</title>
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
        h3{font-size:1rem;color:var(--t);margin:1.2rem 0 .5rem}
        p{margin-bottom:.8rem;font-size:.9rem}
        ul{margin:.5rem 0 1rem 1.5rem;font-size:.9rem}
        li{margin-bottom:.4rem}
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
        <h1>🔒 Privacy Policy</h1>
        <p class="last-updated">Last updated: <?=date('F j, Y')?></p>
        
        <p>SmartFarm Kenya ("we," "our," or "us") is committed to protecting your privacy. This Privacy Policy explains how we collect, use, disclose, and safeguard your information when you use our platform.</p>
        
        <div class="highlight-box">
            <strong>Summary:</strong> We collect only necessary information to provide our agricultural marketplace services. We never sell your personal data to third parties.
        </div>

        <h2>1. Information We Collect</h2>
        
        <h3>1.1 Personal Information</h3>
        <p>When you register on SmartFarm, we collect:</p>
        <ul>
            <li><strong>Full Name</strong> - To identify you on the platform</li>
            <li><strong>Email Address</strong> - For account verification and communications</li>
            <li><strong>Phone Number</strong> - For transaction coordination and urgent notifications</li>
            <li><strong>Location/County</strong> - To connect you with nearby farmers and buyers</li>
            <li><strong>Farm Details</strong> - Farm size, experience, and categories (for farmers)</li>
        </ul>

        <h3>1.2 Transaction Information</h3>
        <ul>
            <li>Product listings and purchases</li>
            <li>Payment method preferences (we do NOT store payment credentials)</li>
            <li>Order history and escrow transactions</li>
            <li>Messages between buyers and sellers</li>
        </ul>

        <h3>1.3 Automatically Collected Information</h3>
        <ul>
            <li>IP address and browser type</li>
            <li>Device information</li>
            <li>Pages visited and time spent on platform</li>
            <li>Cookies for session management and preferences</li>
        </ul>

        <h2>2. How We Use Your Information</h2>
        <ul>
            <li><strong>Platform Operation:</strong> To facilitate marketplace transactions, escrow services, and messaging</li>
            <li><strong>Communication:</strong> To send order updates, notifications, and important account alerts</li>
            <li><strong>Improvement:</strong> To analyze usage patterns and improve our services</li>
            <li><strong>Security:</strong> To detect and prevent fraud, abuse, and unauthorized access</li>
            <li><strong>Legal Compliance:</strong> To comply with applicable laws and regulations</li>
        </ul>

        <h2>3. Information Sharing</h2>
        <p>We share your information only in the following circumstances:</p>
        <ul>
            <li><strong>Between Users:</strong> When you engage in a transaction, your name and location are shared with the other party</li>
            <li><strong>Service Providers:</strong> With trusted third parties who help us operate our platform (hosting, email services)</li>
            <li><strong>Legal Requirements:</strong> When required by law, court order, or government regulation</li>
            <li><strong>Business Transfers:</strong> In connection with a merger, sale, or acquisition</li>
        </ul>
        <p><strong>We NEVER sell your personal data to third parties.</strong></p>

        <h2>4. Data Security</h2>
        <p>We implement industry-standard security measures to protect your data:</p>
        <ul>
            <li>SSL/TLS encryption for all data transmission</li>
            <li>Password hashing using bcrypt algorithm</li>
            <li>Secure session management with HTTP-only cookies</li>
            <li>Regular security audits and vulnerability assessments</li>
            <li>Limited access to personal data by authorized personnel only</li>
        </ul>

        <h2>5. Data Retention</h2>
        <p>We retain your personal information for as long as your account is active or as needed to provide services. You can request deletion of your account and associated data at any time by contacting us.</p>
        <ul>
            <li>Account data: Retained until account deletion</li>
            <li>Transaction records: Retained for 7 years (legal requirement)</li>
            <li>Messages: Retained for 2 years after conversation ends</li>
            <li>Activity logs: Retained for 1 year</li>
        </ul>

        <h2>6. Your Rights</h2>
        <p>Under Kenyan data protection laws, you have the right to:</p>
        <ul>
            <li>Access your personal data</li>
            <li>Correct inaccurate data</li>
            <li>Delete your account and data</li>
            <li>Object to data processing</li>
            <li>Data portability</li>
            <li>Withdraw consent at any time</li>
        </ul>
        <p>To exercise these rights, contact us at <strong>machariageorgy@gmail.com</strong></p>

        <h2>7. Cookies</h2>
        <p>We use cookies to:</p>
        <ul>
            <li>Maintain your session (essential cookie)</li>
            <li>Remember your preferences</li>
            <li>Analyze platform usage</li>
        </ul>
        <p>You can control cookies through your browser settings. Note that disabling essential cookies may affect platform functionality.</p>

        <h2>8. Children's Privacy</h2>
        <p>SmartFarm is not intended for users under 18 years of age. We do not knowingly collect information from children.</p>

        <h2>9. Changes to This Policy</h2>
        <p>We may update this Privacy Policy periodically. We will notify you of significant changes via email or platform notification. Continued use after changes constitutes acceptance.</p>

        <h2>10. Contact Us</h2>
        <div class="highlight-box">
            <strong>SmartFarm Kenya</strong><br>
            📍 Nairobi, Kenya<br>
            📧 <a href="mailto:machariageorgy@gmail.com" style="color:var(--p)">machariageorgy@gmail.com</a><br>
            📱 <a href="tel:+254703378569" style="color:var(--p)">+254 703 378 569</a>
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