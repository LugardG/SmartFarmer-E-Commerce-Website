<?php
// download_export_pdf.php - Generate and download PDF from data export
// Uses HTML with print styles but forces download

session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

require_once 'db.php';

// ============ CHECK LOGIN STATUS ============
if (isset($_SESSION['user'])) {
    $userData = $_SESSION['user'];
    $role = $userData['role'] ?? 'guest';
    $userId = $userData['id'] ?? null;
    $userName = $userData['name'] ?? 'Admin';
} elseif (isset($_SESSION['user_id'])) {
    $userId = $_SESSION['user_id'];
    $role = $_SESSION['user_role'] ?? 'guest';
    $userName = $_SESSION['user_name'] ?? 'Admin';
} else {
    $role = 'guest';
    $userId = null;
    $userName = 'Guest';
}

// ============ CHECK IF USER IS ADMIN ============
if (!($role === 'admin' || $role === 'super_admin')) {
    die('Unauthorized access');
}

// ============ GET EXPORT ID ============
$exportId = isset($_GET['id']) ? trim($_GET['id']) : null;

if (empty($exportId)) {
    die('Export ID is required');
}

// ============ FETCH EXPORT DATA ============
try {
    $export = db_get_row("SELECT e.*, u.name, u.email, u.phone, u.location, u.role, u.created_at as user_created_at
                         FROM data_exports e 
                         JOIN users u ON e.user_id = u.id 
                         WHERE e.export_id = ?", [$exportId]);
    
    if (!$export) {
        die('Export not found');
    }
    
    // Decode the JSON data
    $data = json_decode($export['data'], true);
    
    if (!$data) {
        $data = ['raw_data' => $export['data']];
    }
    
    // ============ GENERATE HTML REPORT ============
    $html = generateReportHTML($data, $export, $userName, $role);
    
    // ============ CHECK IF THIS IS A DOWNLOAD REQUEST ============
    $download = isset($_GET['download']) && $_GET['download'] === 'true';
    
    if ($download) {
        // Force download as HTML file that can be saved as PDF
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="user_data_export_' . $exportId . '_' . date('Y-m-d') . '.html"');
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');
        echo $html;
        exit;
    } else {
        // Display in browser for printing
        header('Content-Type: text/html; charset=UTF-8');
        echo $html;
        exit;
    }
    
} catch (Exception $e) {
    die('Error: ' . $e->getMessage());
}

// ============ FUNCTION TO GENERATE HTML REPORT ============
function generateReportHTML($data, $export, $userName, $role) {
    ob_start();
    ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Data Export - SmartFarm</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Arial', sans-serif; 
            background: #f5f5f5; 
            padding: 20px;
            color: #1B4332;
        }
        .container {
            max-width: 1100px;
            margin: 0 auto;
            background: #ffffff;
            padding: 40px;
            border-radius: 12px;
            box-shadow: 0 2px 20px rgba(0,0,0,0.08);
        }
        .header { 
            text-align: center; 
            border-bottom: 3px solid #2D6A4F; 
            padding-bottom: 20px; 
            margin-bottom: 25px; 
        }
        .header h1 { 
            color: #2D6A4F; 
            margin: 0; 
            font-size: 26px; 
            letter-spacing: 1px;
        }
        .header .subtitle { 
            color: #6B9080; 
            font-size: 13px; 
            margin: 5px 0; 
            font-weight: normal;
        }
        .header .meta { 
            font-size: 11px; 
            color: #6B9080; 
            margin-top: 12px; 
            padding: 10px;
            background: #F8FAF9;
            border-radius: 6px;
            border: 1px solid #E8F0EC;
        }
        .header .meta span { margin: 0 8px; }
        .badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: bold;
        }
        .badge-success { background: #D8F3DC; color: #2D6A4F; }
        .badge-warning { background: #FFF3CD; color: #856404; }
        .badge-danger { background: #FFD6D6; color: #A4161A; }
        .badge-info { background: #D1ECF1; color: #0C5460; }
        
        .section { margin: 25px 0; }
        .section-title { 
            background: #E8F5E9; 
            padding: 10px 15px; 
            font-size: 15px; 
            font-weight: bold; 
            color: #1B4332; 
            border-left: 4px solid #2D6A4F;
            border-radius: 4px;
            margin-bottom: 12px;
        }
        .field { 
            padding: 6px 15px; 
            font-size: 13px; 
            display: flex; 
            border-bottom: 1px solid #E8F0EC; 
            align-items: center;
        }
        .field .label { 
            font-weight: bold; 
            width: 180px; 
            flex-shrink: 0; 
            color: #4A7A6A;
        }
        .field .value { flex: 1; }
        .field.highlight { background: #FFF8E1; }
        .field.highlight .value { font-weight: bold; color: #2D6A4F; }
        
        table { 
            width: 100%; 
            font-size: 12px; 
            border-collapse: collapse; 
            margin: 8px 0; 
        }
        table th { 
            background: #E3F2FD; 
            padding: 8px 10px; 
            text-align: left; 
            font-weight: bold; 
            border: 1px solid #D8E2DC;
            font-size: 11px;
            text-transform: uppercase;
            color: #1B4332;
        }
        table td { 
            padding: 6px 10px; 
            border: 1px solid #D8E2DC; 
            vertical-align: middle;
        }
        table tr:nth-child(even) { background: #FAFBFC; }
        table tr:hover { background: #F0F7F4; }
        
        .footer-section { 
            margin-top: 30px; 
            padding: 20px; 
            background: #F8FAF9; 
            border: 1px solid #D8E2DC; 
            border-radius: 6px;
            font-size: 11px; 
            color: #6B9080; 
        }
        .footer-section strong { color: #1B4332; }
        .footer-section .ref { 
            margin-top: 8px; 
            padding-top: 8px; 
            border-top: 1px solid #E8F0EC;
        }
        
        .toolbar {
            text-align: center;
            padding: 15px;
            background: #fff;
            position: sticky;
            top: 0;
            z-index: 1000;
            border-bottom: 2px solid #2D6A4F;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .toolbar button {
            padding: 10px 30px;
            background: #2D6A4F;
            color: #fff;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
            margin: 0 8px;
            transition: background 0.3s;
        }
        .toolbar button:hover { background: #1B4332; }
        .toolbar button.download {
            background: #2196F3;
        }
        .toolbar button.download:hover { background: #1976D2; }
        .toolbar button.close {
            background: #dc3545;
        }
        .toolbar button.close:hover { background: #c82333; }
        
        @media print {
            .toolbar { display: none !important; }
            .container { 
                box-shadow: none; 
                padding: 20px; 
                border-radius: 0;
            }
            body { background: #fff; padding: 0; }
            .field { border-bottom: 1px solid #ddd; }
            table th { background: #e9ecef; }
            table td { border: 1px solid #ddd; }
        }
        
        @media (max-width: 768px) {
            .container { padding: 15px; }
            .field { flex-direction: column; align-items: flex-start; padding: 8px 12px; }
            .field .label { width: 100%; margin-bottom: 2px; }
            table { font-size: 11px; }
            table th, table td { padding: 4px 6px; }
            .header h1 { font-size: 20px; }
            .header .meta { font-size: 10px; }
            .toolbar button { padding: 8px 16px; font-size: 12px; }
        }
    </style>
</head>
<body>

<!-- ============ TOOLBAR ============ -->
<div class="toolbar">
    <button onclick="window.print()">🖨️ Print / Save as PDF</button>
    <button class="download" onclick="downloadPDF()">📥 Download PDF</button>
    <button class="close" onclick="window.close()">✕ Close</button>
</div>

<!-- ============ MAIN CONTENT ============ -->
<div class="container" id="reportContent">
    
    <!-- HEADER -->
    <div class="header">
        <h1>🌱 SMARTFARM - DATA EXPORT REPORT</h1>
        <div class="subtitle">Complete User Data Export - GDPR Right to Data Portability (Article 20)</div>
        <div class="meta">
            <span><strong>Export ID:</strong> <?=htmlspecialchars($export['export_id'])?></span>
            <span><strong>Exported:</strong> <?=date('F j, Y g:i A', strtotime($export['exported_at']))?></span>
            <span><strong>Printed by:</strong> <?=htmlspecialchars($userName)?> (<?=htmlspecialchars($role)?>)</span>
            <span><strong>Printed on:</strong> <?=date('F j, Y g:i A')?></span>
        </div>
    </div>
    
    <!-- 1. USER PROFILE -->
    <div class="section">
        <div class="section-title">1. USER PROFILE</div>
        <?php if (isset($data['user_profile'])): 
            $profile = $data['user_profile']; ?>
        <div class="field"><span class="label">User ID</span><span class="value"><?=htmlspecialchars($profile['id'] ?? 'N/A')?></span></div>
        <div class="field"><span class="label">Name</span><span class="value"><?=htmlspecialchars($profile['name'] ?? 'N/A')?></span></div>
        <div class="field"><span class="label">Email</span><span class="value"><?=htmlspecialchars($profile['email'] ?? 'N/A')?></span></div>
        <div class="field"><span class="label">Phone</span><span class="value"><?=htmlspecialchars($profile['phone'] ?? 'N/A')?></span></div>
        <div class="field"><span class="label">Location</span><span class="value"><?=htmlspecialchars($profile['location'] ?? 'N/A')?></span></div>
        <div class="field"><span class="label">Role</span><span class="value"><?=htmlspecialchars($profile['role'] ?? 'N/A')?></span></div>
        <div class="field"><span class="label">Status</span><span class="value"><?=htmlspecialchars($profile['is_active'] ?? 'N/A')?></span></div>
        <div class="field highlight"><span class="label">Account Created</span><span class="value"><?=htmlspecialchars($profile['account_created_date'] ?? $profile['account_created_at'] ?? 'N/A')?></span></div>
        <?php if (isset($data['summary']['account_age_days'])): ?>
        <div class="field"><span class="label">Account Age</span><span class="value"><?=$data['summary']['account_age_days']?> days</span></div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    
    <!-- 2. ORDERS -->
    <?php if (isset($data['orders']) && !empty($data['orders']['list'])): ?>
    <div class="section">
        <div class="section-title">2. ORDERS (<?=$data['orders']['total']?>)</div>
        <table>
            <thead>
                <tr><th>Order ID</th><th>Product</th><th>Amount</th><th>Qty</th><th>Status</th><th>Date</th></tr>
            </thead>
            <tbody>
            <?php $count = 0; foreach ($data['orders']['list'] as $order): 
                if ($count >= 30) { echo '<tr><td colspan="6" style="text-align:center;font-style:italic;color:#6B9080;">... and ' . (count($data['orders']['list']) - 30) . ' more orders</td></tr>'; break; }
                $statusClass = $order['status'] === 'completed' ? 'success' : ($order['status'] === 'pending_payment' ? 'warning' : 'info');
            ?>
                <tr>
                    <td><?=htmlspecialchars(substr($order['order_id'] ?? 'N/A', 0, 15))?></td>
                    <td><?=htmlspecialchars(substr($order['product_name'] ?? 'N/A', 0, 25))?></td>
                    <td>KES <?=number_format($order['total_amount'] ?? 0, 0)?></td>
                    <td><?=$order['quantity'] ?? '1'?></td>
                    <td><span class="badge badge-<?=$statusClass?>"><?=htmlspecialchars($order['status'] ?? 'N/A')?></span></td>
                    <td><?=date('M d, Y', strtotime($order['ordered_at'] ?? 'now'))?></td>
                </tr>
            <?php $count++; endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    
    <!-- 3. PRODUCTS -->
    <?php if (isset($data['products']) && !empty($data['products']['list'])): ?>
    <div class="section">
        <div class="section-title">3. PRODUCTS (<?=$data['products']['total']?>)</div>
        <table>
            <thead>
                <tr><th>Product Name</th><th>Price</th><th>Qty</th><th>Unit</th><th>Category</th><th>Date Listed</th></tr>
            </thead>
            <tbody>
            <?php $count = 0; foreach ($data['products']['list'] as $product):
                if ($count >= 30) { echo '<tr><td colspan="6" style="text-align:center;font-style:italic;color:#6B9080;">... and ' . (count($data['products']['list']) - 30) . ' more products</td></tr>'; break; }
            ?>
                <tr>
                    <td><?=htmlspecialchars(substr($product['name'] ?? 'N/A', 0, 30))?></td>
                    <td>KES <?=number_format($product['price'] ?? 0, 0)?></td>
                    <td><?=$product['quantity'] ?? '0'?></td>
                    <td><?=htmlspecialchars($product['unit'] ?? 'N/A')?></td>
                    <td><?=htmlspecialchars($product['category'] ?? 'N/A')?></td>
                    <td><?=date('M d, Y', strtotime($product['created_at'] ?? 'now'))?></td>
                </tr>
            <?php $count++; endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    
    <!-- 4. AUDIT LOGS -->
    <?php if (isset($data['audit_logs']) && !empty($data['audit_logs']['list'])): ?>
    <div class="section">
        <div class="section-title">4. AUDIT LOGS (<?=$data['audit_logs']['total']?>)</div>
        <table>
            <thead>
                <tr><th>Action</th><th>Entity Type</th><th>Entity ID</th><th>Details</th><th>Date</th></tr>
            </thead>
            <tbody>
            <?php $count = 0; foreach ($data['audit_logs']['list'] as $log):
                if ($count >= 30) { echo '<tr><td colspan="5" style="text-align:center;font-style:italic;color:#6B9080;">... and ' . (count($data['audit_logs']['list']) - 30) . ' more audit entries</td></tr>'; break; }
            ?>
                <tr>
                    <td><?=htmlspecialchars(substr($log['action'] ?? 'N/A', 0, 15))?></td>
                    <td><?=htmlspecialchars(substr($log['entity_type'] ?? 'N/A', 0, 20))?></td>
                    <td><?=htmlspecialchars(substr($log['entity_id'] ?? 'N/A', 0, 15))?></td>
                    <td><?=htmlspecialchars(substr($log['details'] ?? 'N/A', 0, 35))?></td>
                    <td><?=date('M d, Y H:i', strtotime($log['created_at'] ?? 'now'))?></td>
                </tr>
            <?php $count++; endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    
    <!-- 5. SUMMARY -->
    <div class="section">
        <div class="section-title">5. SUMMARY</div>
        <?php if (isset($data['summary'])): 
            $summary = $data['summary']; ?>
        <div class="field"><span class="label">Total Orders</span><span class="value"><?=$summary['total_orders'] ?? '0'?></span></div>
        <div class="field"><span class="label">Total Products</span><span class="value"><?=$summary['total_products'] ?? '0'?></span></div>
        <div class="field"><span class="label">Total Conversations</span><span class="value"><?=$summary['total_conversations'] ?? '0'?></span></div>
        <div class="field"><span class="label">Total Notifications</span><span class="value"><?=$summary['total_notifications'] ?? '0'?></span></div>
        <div class="field"><span class="label">Total Messages</span><span class="value"><?=$summary['total_messages'] ?? '0'?></span></div>
        <div class="field"><span class="label">Total Audit Entries</span><span class="value"><?=$summary['total_audit_entries'] ?? '0'?></span></div>
        <div class="field highlight"><span class="label">Account Age</span><span class="value"><strong><?=$summary['account_age_days'] ?? '0'?> days</strong></span></div>
        <?php endif; ?>
    </div>
    
    <!-- FOOTER -->
    <div class="footer-section">
        <strong>📋 Legal & Reference Information</strong><br>
        This document is a complete data export of the user's information as per GDPR Article 20 (Right to Data Portability).<br>
        It can be used for legal proceedings, fraud investigation, or account verification purposes.
        <div class="ref">
            <strong>Generated by:</strong> <?=htmlspecialchars($userName)?> (<?=htmlspecialchars($role)?>) on <?=date('F j, Y g:i A')?><br>
            <strong>Document Reference:</strong> <?=htmlspecialchars($export['export_id'])?><br>
            <strong>SmartFarm Technologies</strong> - <?=date('Y')?> All Rights Reserved.
        </div>
    </div>
    
</div>

<!-- ============ JAVASCRIPT ============ -->
<script>
function downloadPDF() {
    // Get the current URL and add download parameter
    var url = window.location.href;
    if (url.indexOf('?') > -1) {
        url += '&download=true';
    } else {
        url += '?download=true';
    }
    window.location.href = url;
}

// Auto-trigger download if download parameter is present
<?php if (isset($_GET['download']) && $_GET['download'] === 'true'): ?>
window.onload = function() {
    // This will download the HTML file
    // The server will handle the download
};
<?php endif; ?>
</script>

</body>
</html>
    <?php
    return ob_get_clean();
}
?>