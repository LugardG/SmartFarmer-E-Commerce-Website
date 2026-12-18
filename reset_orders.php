<?php
// reset_orders.php — ONE-TIME RESET. DELETE THIS FILE AFTER USE.
// Resets all order lifecycle data so you can test the full flow fresh.
session_start();
require_once 'db.php';

// Simple hard-coded token — change this before running.
$REQUIRED_TOKEN = 'RESET-ORDERS-2026-ONCE';
$confirmed = ($_GET['confirm'] ?? '') === $REQUIRED_TOKEN;

?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Order Reset</title>
<style>
body{font-family:system-ui,sans-serif;max-width:820px;margin:2rem auto;padding:0 1rem;color:#1B4332}
h1{color:#E5484D}
.box{background:#FFF8E1;border-left:5px solid #FFB020;padding:1rem 1.2rem;border-radius:10px;margin:1rem 0}
.ok{background:#E8FFF3;border-left-color:#0B8457}
table{width:100%;border-collapse:collapse;font-size:.85rem;margin:1rem 0}
th,td{padding:.5rem .7rem;border-bottom:1px solid #E8ECEA;text-align:left}
th{background:#F4F7F6;font-size:.72rem;text-transform:uppercase;letter-spacing:.5px}
code{background:#F0F4F2;padding:.15rem .4rem;border-radius:5px;font-size:.85rem}
.btn{display:inline-block;padding:.7rem 1.4rem;border-radius:12px;background:#E5484D;color:#fff;text-decoration:none;font-weight:700;border:none;cursor:pointer;font-size:.9rem}
.btn.secondary{background:#6B8A7D}
</style></head><body>
<h1>⚠️ Order Lifecycle Reset</h1>
<div class="box">
    <strong>This will permanently delete:</strong>
    <ul>
        <li>All rows in <code>orders</code></li>
        <li>All rows in <code>delivery_assignments</code></li>
        <li>All rows in <code>delivery_notes</code></li>
        <li>All rows in <code>goods_received_notes</code></li>
        <li>All rows in <code>order_messages</code> (order-scoped chats)</li>
        <li>All rows in <code>driver_location_logs</code></li>
        <li>All rows in <code>disputes</code> where <code>order_id IS NOT NULL</code></li>
        <li>All rows in <code>user_ratings</code> where <code>order_id IS NOT NULL</code></li>
    </ul>
    <strong>It will NOT touch:</strong> users, products, conversations, messages (non-order), articles, notifications, drivers, testimonials.
    <br><br>
    <strong>It WILL restore product stock</strong> by adding back quantities that were decremented at purchase.
</div>

<?php
// Count what we're about to nuke
function countTable($table, $where = '') {
    try {
        $sql = "SELECT COUNT(*) FROM `{$table}`" . ($where ? " WHERE {$where}" : '');
        return (int) db_get_value($sql);
    } catch (Exception $e) { return null; }
}

$counts = [
    'orders'                => countTable('orders'),
    'delivery_assignments'  => countTable('delivery_assignments'),
    'delivery_notes'        => countTable('delivery_notes'),
    'goods_received_notes'  => countTable('goods_received_notes'),
    'order_messages'        => countTable('order_messages'),
    'driver_location_logs'  => countTable('driver_location_logs'),
    'disputes (with order)' => countTable('disputes', 'order_id IS NOT NULL'),
    'user_ratings (order)'  => countTable('user_ratings', 'order_id IS NOT NULL'),
];
?>

<h2>Current row counts</h2>
<table>
<tr><th>Table</th><th>Rows</th></tr>
<?php foreach ($counts as $t => $n): ?>
<tr><td><code><?=htmlspecialchars($t)?></code></td><td><?= $n === null ? '<em>missing</em>' : number_format($n) ?></td></tr>
<?php endforeach; ?>
</table>

<?php if (!$confirmed): ?>
    <div class="box">
        <strong>Dry run only.</strong> Nothing has been deleted yet.<br>
        To actually run the reset, click the button below (it will ask for confirmation once more).
    </div>
    <p style="text-align:center;margin:2rem 0">
        <a href="?confirm=<?=urlencode($REQUIRED_TOKEN)?>"
           onclick="return confirm('FINAL WARNING: This will permanently delete all order data. Continue?');"
           class="btn">🗑️ Yes, delete all order lifecycle data</a>
    </p>
<?php else:
    // ---- EXECUTE RESET ----
    $log = [];

    // 1. Restore product stock BEFORE deleting orders
    try {
        $orders = db_get_rows("SELECT product_id, quantity FROM orders WHERE product_id IS NOT NULL") ?: [];
        $restored = 0;
        foreach ($orders as $o) {
            if (!empty($o['product_id']) && (float)$o['quantity'] > 0) {
                db_query("UPDATE products SET quantity = quantity + ? WHERE id = ?",
                    [(float)$o['quantity'], (int)$o['product_id']]);
                $restored++;
            }
        }
        $log[] = "✅ Restored stock on {$restored} products";
    } catch (Exception $e) { $log[] = "⚠️ Stock restore failed: " . $e->getMessage(); }

    // 2. Delete children first (order matters for FKs)
    $deleteOrder = [
        'driver_location_logs'  => '1=1',
        'order_messages'        => '1=1',
        'goods_received_notes'  => '1=1',
        'delivery_notes'        => '1=1',
        'delivery_assignments'  => '1=1',
        'disputes'              => 'order_id IS NOT NULL',
        'user_ratings'          => 'order_id IS NOT NULL',
        'orders'                => '1=1',
    ];
    foreach ($deleteOrder as $table => $where) {
        try {
            db_query("DELETE FROM `{$table}` WHERE {$where}");
            $log[] = "✅ Cleared `{$table}`";
        } catch (Exception $e) {
            $log[] = "⚠️ Could not clear `{$table}`: " . $e->getMessage();
        }
    }

    // 3. Reset AUTO_INCREMENT on orders if you want IDs to start from 1 again
    try { db_query("ALTER TABLE orders AUTO_INCREMENT = 1"); $log[] = "✅ Reset orders AUTO_INCREMENT"; }
    catch (Exception $e) { $log[] = "ℹ️ Could not reset AUTO_INCREMENT: " . $e->getMessage(); }

    // 4. Reset delivery assignment AUTO_INCREMENT too
    try { db_query("ALTER TABLE delivery_assignments AUTO_INCREMENT = 1"); }
    catch (Exception $e) {}
    ?>
    <div class="box ok">
        <strong>✅ Reset complete.</strong>
        <ul>
            <?php foreach ($log as $l): ?><li><?=htmlspecialchars($l)?></li><?php endforeach; ?>
        </ul>
    </div>
    <p style="text-align:center;margin:2rem 0">
        <strong style="color:#E5484D">🔴 NOW DELETE THIS FILE: <code>reset_orders.php</code></strong>
    </p>
    <p style="text-align:center">
        <a href="dashboard.php" class="btn secondary">← Back to Dashboard</a>
    </p>
<?php endif; ?>
</body></html>