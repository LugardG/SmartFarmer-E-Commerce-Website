<?php $pageTitle = 'Terms of Service'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Terms of Service - SmartFarm Kenya</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root{--p:#2D6A4F;--pd:#1B4332;--a:#52B788;--bg:#F8FAF9;--b2:#FFF;--t:#1B4332;--tm:#6B9080;--bl:#E8F0EC;--r:12px;--rx:20px;--d:#EF476F}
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
        .warning-box{background:#FFF3CD;padding:1rem 1.2rem;border-radius:8px;border-left:4px solid var(--d);margin:1rem 0;font-size:.9rem}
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
        <h1>📋 Terms of Service</h1>
        <p class="last-updated">Last updated: <?=date('F j, Y')?></p>

        <div class="warning-box">
            <strong>⚠️ Please read these terms carefully before using SmartFarm Kenya.</strong> By accessing or using our platform, you agree to be bound by these terms.
        </div>

        <h2>1. Acceptance of Terms</h2>
        <p>By creating an account or using SmartFarm Kenya ("the Platform"), you agree to these Terms of Service. If you do not agree, please do not use the Platform.</p>

        <h2>2. Eligibility</h2>
        <p>To use SmartFarm, you must:</p>
        <ul>
            <li>Be at least 18 years of age</li>
            <li>Provide accurate and complete registration information</li>
            <li>Maintain the security of your account credentials</li>
            <li>Not have been previously banned from the Platform</li>
        </ul>

        <h2>3. User Accounts</h2>
        <h3>3.1 Account Responsibility</h3>
        <p>You are responsible for all activities under your account. Notify us immediately of any unauthorized use.</p>

        <h3>3.2 Account Types</h3>
        <ul>
            <li><strong>Farmer:</strong> Can list and sell agricultural products</li>
            <li><strong>Buyer:</strong> Can browse and purchase products</li>
            <li><strong>Specialist:</strong> Can publish advisory articles</li>
            <li><strong>Driver:</strong> Can offer transportation services</li>
        </ul>

        <h3>3.3 Verification</h3>
        <p>We may require identity verification for certain accounts. Verified accounts enjoy higher trust and transaction limits.</p>

        <h2>4. Marketplace Rules</h2>
        <h3>4.1 Listing Products</h3>
        <ul>
            <li>Products must be accurately described with correct pricing</li>
            <li>Prohibited items: illegal substances, counterfeit goods, stolen property</li>
            <li>Products must comply with Kenyan agricultural standards</li>
            <li>Sellers must have legal right to sell listed products</li>
        </ul>

        <h3>4.2 Purchasing</h3>
        <ul>
            <li>Buyers agree to pay the full amount including service fees</li>
            <li>Payment must be completed within 24 hours of order</li>
            <li>Buyers cannot purchase their own products</li>
        </ul>

        <h3>4.3 Pricing</h3>
        <p>All prices are in Kenyan Shillings (KES). Service fees are calculated based on transaction amount and displayed before purchase confirmation.</p>

        <h2>5. ESCROW Payment System</h2>
        <div class="highlight-box">
            <strong>🔒 How ESCROW Works:</strong> SmartFarm holds buyer's payment until the product is received and confirmed. This protects both buyers and sellers.
        </div>
        <ul>
            <li>Payment is held in escrow after verification</li>
            <li>Seller dispatches product after payment verification</li>
            <li>Buyer confirms receipt to release funds to seller</li>
            <li>Disputes are reviewed by SmartFarm admin within 48 hours</li>
        </ul>

        <h2>6. Delivery Handover and Digital Confirmation</h2>
        <div class="highlight-box">
            <strong>📄 Delivery Notes and Goods Received Notes:</strong> Every handover generates a signed digital document that both parties can download or print.
        </div>
        <h3>6.1 Pickup Handover</h3>
        <ul>
            <li>The seller and driver each inspect the goods at the pickup station</li>
            <li>The driver enters the seller's pickup code to confirm handover</li>
            <li>A <strong>Delivery Note</strong> is generated and issued to both parties</li>
            <li>The buyer is notified to prepare to receive the goods</li>
        </ul>
        <h3>6.2 Delivery Handover</h3>
        <ul>
            <li>The buyer inspects the goods on arrival before providing their collect code</li>
            <li>The driver enters the buyer's collect code to confirm handover</li>
            <li>A <strong>Goods Received Note</strong> is generated and issued to both parties</li>
            <li>Providing a code constitutes a formal declaration that the goods are in the agreed condition</li>
        </ul>
        <div class="warning-box">
            <strong>⚠️ Important:</strong> Codes are binding. Only provide your code after you have personally verified the goods are in good condition, correct quantity, and correct quality. Once a code is entered, the corresponding document is generated and cannot be reversed.
        </div>

        <h2>7. Messaging and Communication</h2>
        <ul>
            <li>Use messaging for transaction-related communication only</li>
            <li>No spam, harassment, or abusive language</li>
            <li>No sharing of personal contact information to circumvent the platform</li>
            <li>All transaction negotiations should occur on-platform</li>
            <li>Order-scoped chats between buyer, seller, and driver must remain professional</li>
        </ul>

        <h2>8. Fees and Payments</h2>
        <ul>
            <li>Service fees are non-refundable unless transaction is cancelled</li>
            <li>Payment methods: M-Pesa, Airtel Money, Bank Transfer, Cash</li>
            <li>SmartFarm reserves the right to modify fees with 30 days notice</li>
        </ul>

        <h2>9. Disputes and Refunds</h2>
        <ul>
            <li>Buyers can request refund if product is not as described</li>
            <li>Disputes must be filed within 7 days of delivery</li>
            <li>SmartFarm admin reviews disputes and makes final decision</li>
            <li>Refunds are processed within 5 business days of resolution</li>
        </ul>

        <h2>10. Prohibited Activities</h2>
        <ul>
            <li>Fraudulent transactions or misrepresentation</li>
            <li>Creating multiple accounts for malicious purposes</li>
            <li>Attempting to bypass escrow system</li>
            <li>Harassing or threatening other users</li>
            <li>Uploading malicious code or attempting to breach security</li>
            <li>Using the platform for illegal activities</li>
        </ul>

        <h2>11. Complaints and Account Suspension</h2>
        <p>SmartFarm maintains a fair-use complaint system to protect buyers, sellers, and drivers:</p>
        <ul>
            <li>A <strong>complaint</strong> is a dispute that SmartFarm's customer care investigates and rules against you.</li>
            <li>Complaints are tracked <strong>cumulatively</strong> on your account and are <strong>not reset</strong> after any suspension.</li>
            <li><strong>Every 3 upheld complaints</strong> triggers a <strong>2-month account suspension</strong>. Your account will be automatically reactivated at the end of the 2-month period unless it crosses the permanent-ban threshold.</li>
            <li><strong>6 or more upheld complaints</strong> results in <strong>permanent deregistration</strong> from the platform, with no option to re-register.</li>
            <li>Deactivated accounts are <strong>flagged internally</strong> for behaviour monitoring so that any future registration attempts by the same identity are reviewed by SmartFarm staff.</li>
            <li>You may appeal any complaint by contacting customer care within 14 days of the ruling.</li>
        </ul>
        <div class="warning-box">
            <strong>⚠️ Important:</strong> Repeatedly providing false information at handover (falsely declaring goods received in good condition, or falsely claiming damages) will be treated as a complaint against your account.
        </div>

        <h2>12. Intellectual Property</h2>
        <p>All content on SmartFarm including logos, designs, and software is owned by SmartFarm Technologies. Articles published by specialists remain their intellectual property but grant SmartFarm a license to display them.</p>

        <h2>13. Termination</h2>
        <p>We reserve the right to suspend or terminate accounts for:</p>
        <ul>
            <li>Violation of these terms</li>
            <li>Fraudulent or illegal activity</li>
            <li>Extended inactivity (12+ months)</li>
            <li>At user's request</li>
        </ul>

        <h2>14. Limitation of Liability</h2>
        <div class="warning-box">
            SmartFarm acts as a marketplace facilitator. We are not responsible for the quality of products listed by sellers. Our liability is limited to the service fees collected for the specific transaction.
        </div>

        <h2>15. Contact</h2>
        <div class="highlight-box">
            <strong>SmartFarm Kenya</strong><br>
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