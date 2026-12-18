<?php
/**
 * Database Management Tool
 * Access this file to manage your database (Backup, Restore, Optimize)
 */

session_start();
require_once __DIR__ . '/../config/database.php';

// Check if user is admin
if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
    die("Access denied. Admin only.");
}

$db = Database::getInstance();
$action = $_GET['action'] ?? '';

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($_POST['action'] === 'backup') {
        createBackup();
    } elseif ($_POST['action'] === 'optimize') {
        optimizeTables();
    } elseif ($_POST['action'] === 'clear_logs') {
        clearLogs();
    }
}

function createBackup() {
    global $db;
    $config = DatabaseConfig::getConfig();
    $backupDir = __DIR__ . '/../backups/';
    
    if (!file_exists($backupDir)) {
        mkdir($backupDir, 0755, true);
    }
    
    $filename = $backupDir . 'backup_' . date('Y-m-d_H-i-s') . '.sql';
    $command = sprintf(
        'mysqldump -h%s -P%d -u%s %s > %s',
        escapeshellarg($config['host']),
        $config['port'],
        escapeshellarg($config['username']),
        escapeshellarg($config['database']),
        escapeshellarg($filename)
    );
    
    if ($config['password']) {
        $command = str_replace('-u%s', '-u%s -p%s', $command);
        $command = sprintf($command, $config['password']);
    }
    
    exec($command, $output, $returnCode);
    
    if ($returnCode === 0) {
        $_SESSION['message'] = "Backup created successfully: " . basename($filename);
    } else {
        $_SESSION['error'] = "Backup failed. Please check your database configuration.";
    }
    
    header('Location: ?action=backup');
    exit;
}

function optimizeTables() {
    global $db;
    $tables = $db->getRows("SHOW TABLES");
    $optimized = 0;
    
    foreach ($tables as $table) {
        $tableName = reset($table);
        $db->query("OPTIMIZE TABLE {$tableName}");
        $optimized++;
    }
    
    $_SESSION['message'] = "Optimized {$optimized} tables successfully.";
    header('Location: ?action=optimize');
    exit;
}

function clearLogs() {
    $logFiles = ['logs/db_errors.log', 'logs/error.log'];
    $cleared = 0;
    
    foreach ($logFiles as $logFile) {
        $fullPath = __DIR__ . '/../' . $logFile;
        if (file_exists($fullPath)) {
            file_put_contents($fullPath, '');
            $cleared++;
        }
    }
    
    $_SESSION['message'] = "Cleared {$cleared} log files.";
    header('Location: ?action=logs');
    exit;
}

// Get database statistics
$stats = [];
$stats['total_users'] = $db->getValue("SELECT COUNT(*) FROM users");
$stats['total_products'] = $db->getValue("SELECT COUNT(*) FROM products");
$stats['total_orders'] = $db->getValue("SELECT COUNT(*) FROM orders");
$stats['total_articles'] = $db->getValue("SELECT COUNT(*) FROM articles");
$stats['db_size'] = getDatabaseSize();

function getDatabaseSize() {
    global $db;
    $config = DatabaseConfig::getConfig();
    $result = $db->getRow("
        SELECT SUM(data_length + index_length) as size 
        FROM information_schema.tables 
        WHERE table_schema = ?
    ", [$config['database']]);
    
    return formatBytes($result['size'] ?? 0);
}

function formatBytes($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}

// Get backup files
$backupFiles = glob(__DIR__ . '/../backups/*.sql');
rsort($backupFiles);
?>

<!DOCTYPE html>
<html>
<head>
    <title>Database Manager - SmartFarmer</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f5f5f5;
            padding: 20px;
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
        }
        .header {
            background: linear-gradient(135deg, #2e7d32, #1b5e20);
            color: white;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 20px;
        }
        .stat-card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            text-align: center;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        .stat-number {
            font-size: 2em;
            font-weight: bold;
            color: #2e7d32;
        }
        .card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        .message {
            padding: 10px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        .message-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .message-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        button {
            background: #2e7d32;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 5px;
            cursor: pointer;
            font-size: 14px;
            margin: 5px;
        }
        button:hover { background: #1b5e20; }
        .btn-danger { background: #c62828; }
        .btn-danger:hover { background: #b71c1c; }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            padding: 10px;
            text-align: left;
            border-bottom: 1px solid #ddd;
        }
        th {
            background: #f5f5f5;
            font-weight: bold;
        }
        .badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 3px;
            font-size: 12px;
            font-weight: bold;
        }
        .badge-success { background: #d4edda; color: #155724; }
        .badge-warning { background: #fff3cd; color: #856404; }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>🗄️ SmartFarmer Database Manager</h1>
        <p>Manage your database, create backups, and monitor performance</p>
    </div>
    
    <?php if (isset($_SESSION['message'])): ?>
        <div class="message message-success"><?php echo $_SESSION['message']; unset($_SESSION['message']); ?></div>
    <?php endif; ?>
    
    <?php if (isset($_SESSION['error'])): ?>
        <div class="message message-error"><?php echo $_SESSION['error']; unset($_SESSION['error']); ?></div>
    <?php endif; ?>
    
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-number"><?php echo $stats['total_users']; ?></div>
            <div>Total Users</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?php echo $stats['total_products']; ?></div>
            <div>Total Products</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?php echo $stats['total_orders']; ?></div>
            <div>Total Orders</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?php echo $stats['total_articles']; ?></div>
            <div>Total Articles</div>
        </div>
        <div class="stat-card">
            <div class="stat-number"><?php echo $stats['db_size']; ?></div>
            <div>Database Size</div>
        </div>
    </div>
    
    <div class="card">
        <h2>🛠️ Database Maintenance</h2>
        <form method="POST" style="display: inline;">
            <input type="hidden" name="action" value="backup">
            <button type="submit"><i class="fas fa-download"></i> Create Backup</button>
        </form>
        <form method="POST" style="display: inline;">
            <input type="hidden" name="action" value="optimize">
            <button type="submit"><i class="fas fa-chart-line"></i> Optimize Tables</button>
        </form>
        <form method="POST" style="display: inline;">
            <input type="hidden" name="action" value="clear_logs">
            <button type="submit" class="btn-danger"><i class="fas fa-trash"></i> Clear Logs</button>
        </form>
    </div>
    
    <div class="card">
        <h2>📦 Database Backups</h2>
        <?php if (empty($backupFiles)): ?>
            <p>No backups found. Click "Create Backup" to create your first backup.</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>Backup File</th>
                        <th>Size</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($backupFiles as $file): ?>
                        <tr>
                            <td><?php echo basename($file); ?></td>
                            <td><?php echo formatBytes(filesize($file)); ?></td>
                            <td><?php echo date('Y-m-d H:i:s', filemtime($file)); ?></td>
                            <td>
                                <a href="<?php echo str_replace(__DIR__, '', $file); ?>" download>
                                    <button>Download</button>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    
    <div class="card">
        <h2>📊 System Information</h2>
        <table>
            <tr>
                <th>PHP Version</th>
                <td><?php echo phpversion(); ?></td>
                <td class="badge <?php echo version_compare(phpversion(), '7.4', '>=') ? 'badge-success' : 'badge-warning'; ?>">
                    <?php echo version_compare(phpversion(), '7.4', '>=') ? '✓ OK' : '⚠️ Update recommended'; ?>
                </td>
            </tr>
            <tr>
                <th>MySQL Version</th>
                <td><?php echo $db->getValue("SELECT VERSION()"); ?></td>
                <td class="badge badge-success">✓ OK</td>
            </tr>
            <tr>
                <th>Server Software</th>
                <td><?php echo $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown'; ?></td>
                <td></td>
            </tr>
            <tr>
                <th>Upload Max Size</th>
                <td><?php echo ini_get('upload_max_filesize'); ?></td>
                <td></td>
            </tr>
            <tr>
                <th>Memory Limit</th>
                <td><?php echo ini_get('memory_limit'); ?></td>
                <td></td>
            </tr>
            <tr>
                <th>Max Execution Time</th>
                <td><?php echo ini_get('max_execution_time'); ?> seconds</td>
                <td></td>
            </tr>
        </table>
    </div>
    
    <div class="card">
        <h2>🔧 Quick SQL Query</h2>
        <form method="POST" action="query.php">
            <textarea name="sql_query" rows="5" style="width: 100%; padding: 10px; font-family: monospace;" placeholder="SELECT * FROM users LIMIT 10"></textarea>
            <button type="submit" style="margin-top: 10px;">Execute Query</button>
        </form>
        <p style="margin-top: 10px; font-size: 12px; color: #666;">
            ⚠️ Warning: Only run queries if you know what you're doing!
        </p>
    </div>
</div>
</body>
</html>