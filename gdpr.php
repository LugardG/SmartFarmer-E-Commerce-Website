<?php $pageTitle = 'GDPR Compliance'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GDPR Compliance - SmartFarm Kenya</title>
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
        table{width:100%;border-collapse:collapse;margin:1rem 0;font-size:.85rem}
        th{background:var(--p);color:#fff;padding:.6rem .8rem;text-align:left}
        td{padding:.6rem .8rem;border-bottom:1px solid var(--bl)}
        tr:nth-child(even){background:#f9fafb}
        .highlight-box{background:#e8f5e9;padding:1rem 1.2rem;border-radius:8px;border-left:4px solid var(--p);margin:1rem 0;font-size:.9rem}
        .warning-box{background:#FFF3CD;padding:1rem 1.2rem;border-radius:8px;border-left:4px solid var(--d);margin:1rem 0;font-size:.9rem}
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
        <h1>🛡️ GDPR Compliance</h1>
        <p class="last-updated">Last updated: <?=date('F j, Y')?></p>

        <p>SmartFarm Kenya is committed to protecting the personal data of all users, including those located in the European Economic Area (EEA). This page explains how we comply with the General Data Protection Regulation (GDPR) and the rights available to you.</p>

        <div class="highlight-box">
            <strong>Our commitment:</strong> We process personal data lawfully, fairly, and transparently — and only for the purposes we have clearly disclosed.
        </div>

        <h2>1. Scope</h2>
        <p>This GDPR Compliance page applies to individuals located in the European Economic Area (EEA), the United Kingdom, and Switzerland. In addition to GDPR, SmartFarm complies with the Kenya Data Protection Act (2019). Where the two frameworks differ, we apply the higher standard of protection.</p>

        <h2>2. Data Controller</h2>
        <div class="highlight-box">
            <strong>SmartFarm Technologies</strong> is the data controller responsible for your personal data.<br>
            📍 Nairobi, Kenya<br>
            📧 <a href="mailto:machariageorgy@gmail.com" style="color:var(--p)">machariageorgy@gmail.com</a><br>
            📱 <a href="tel:+254703378569" style="color:var(--p)">+254 703 378 569</a>
        </div>

        <h2>3. Lawful Bases for Processing</h2>
        <p>We rely on the following lawful bases under Article 6 of the GDPR:</p>
        <table>
            <thead>
                <tr><th>Purpose</th><th>Lawful Basis</th></tr>
            </thead>
            <tbody>
                <tr><td>Account creation and platform operation</td><td>Contract performance</td></tr>
                <tr><td>Escrow payments and transaction processing</td><td>Contract performance</td></tr>
                <tr><td>Fraud prevention and platform security</td><td>Legitimate interests</td></tr>
                <tr><td>Service improvement and analytics</td><td>Legitimate interests / Consent</td></tr>
                <tr><td>Marketing communications</td><td>Consent (opt-in)</td></tr>
                <tr><td>Legal record retention</td><td>Legal obligation</td></tr>
            </tbody>
        </table>

        <h2>4. Your GDPR Rights</h2>
        <p>As a data subject under GDPR, you have the following rights:</p>
        <ul>
            <li><strong>Right of Access (Art. 15):</strong> Request a copy of the personal data we hold about you</li>
            <li><strong>Right to Rectification (Art. 16):</strong> Correct inaccurate or incomplete data</li>
            <li><strong>Right to Erasure (Art. 17):</strong> Request deletion of your data ("right to be forgotten")</li>
            <li><strong>Right to Restrict Processing (Art. 18):</strong> Limit how we use your data</li>
            <li><strong>Right to Data Portability (Art. 20):</strong> Receive your data in a structured, machine-readable format</li>
            <li><strong>Right to Object (Art. 21):</strong> Object to processing based on legitimate interests</li>
            <li><strong>Rights Related to Automated Decision-Making (Art. 22):</strong> Not be subject to purely automated decisions with significant effects</li>
            <li><strong>Right to Withdraw Consent (Art. 7):</strong> Withdraw consent at any time where processing is consent-based</li>
            <li><strong>Right to Lodge a Complaint (Art. 77):</strong> File a complaint with your local supervisory authority</li>
        </ul>

        <h2>5. Exercising Your Rights</h2>
        <p>To exercise any of these rights, email us at <strong>machariageorgy@gmail.com</strong> with the subject line "GDPR Request."</p>
        <ul>
            <li>We will respond within <strong>30 days</strong> of receiving your request</li>
            <li>We may request identity verification to protect your data</li>
            <li>There is no fee, unless requests are manifestly unfounded or excessive</li>
            <li>We may extend the deadline by 60 days for complex requests, with notice</li>
        </ul>

        <h2>6. International Data Transfers</h2>
        <p>SmartFarm is based in Kenya. If you access the platform from the EEA, your data may be transferred to and processed in Kenya. We safeguard these transfers through:</p>
        <ul>
            <li>Standard Contractual Clauses (SCCs) approved by the European Commission</li>
            <li>Assessment of the destination country's data protection laws</li>
            <li>Additional technical and organizational safeguards where required</li>
        </ul>

        <h2>7. Data Retention</h2>
        <p>We retain personal data only as long as necessary for the purposes for which it was collected:</p>
        <ul>
            <li>Account data: Until account deletion</li>
            <li>Transaction records: 7 years (legal requirement)</li>
            <li>Messages: 2 years after conversation ends</li>
            <li>Activity logs: 1 year</li>
        </ul>

        <h2>8. Data Protection Officer</h2>
        <p>For GDPR-related inquiries, you may contact our Data Protection Officer:</p>
        <div class="highlight-box">
            📧 <a href="mailto:machariageorgy@gmail.com" style="color:var(--p)">machariageorgy@gmail.com</a><br>
            📱 <a href="tel:+254703378569" style="color:var(--p)">+254 703 378 569</a>
        </div>

        <h2>9. Supervisory Authority</h2>
        <p>If you believe we have not handled your data lawfully, you have the right to lodge a complaint with your local data protection authority in the EEA. In Kenya, you may contact the Office of the Data Protection Commissioner (ODPC).</p>

        <h2>10. Changes to This Page</h2>
        <p>We may update this GDPR Compliance page to reflect changes in law or our practices. Material changes will be communicated via email or platform notification.</p>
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