<?php
/**
 * SmartFarmer Database Installation Script
 * Access: http://localhost/SmartFarmer/install.php
 */

session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if already installed
if (file_exists(__DIR__ . '/.installed')) {
    die("
    <!DOCTYPE html>
    <html>
    <head><title>Already Installed</title></head>
    <body style='font-family: Arial; text-align: center; padding: 50px;'>
        <h1>✅ SmartFarmer is already installed!</h1>
        <p>To reinstall, delete the <strong>.installed</strong> file in the SmartFarmer folder.</p>
        <a href='login.php' style='background: #2e7d32; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px;'>Go to Login →</a>
    </body>
    </html>
    ");
}

// Create necessary folders
if (!file_exists(__DIR__ . '/data')) {
    mkdir(__DIR__ . '/data', 0777, true);
}
if (!file_exists(__DIR__ . '/logs')) {
    mkdir(__DIR__ . '/logs', 0777, true);
}

$message = '';
$error = '';
$step = 1;

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db_host = $_POST['db_host'];
    $db_port = $_POST['db_port'];
    $db_name = $_POST['db_name'];
    $db_user = $_POST['db_user'];
    $db_pass = $_POST['db_pass']; // This can be empty!
    $admin_name = $_POST['admin_name'];
    $admin_email = $_POST['admin_email'];
    $admin_phone = $_POST['admin_phone'];
    $admin_password = $_POST['admin_password'];
    
    try {
        // Step 1: Connect to MySQL (using empty password for XAMPP)
        $pdo = new PDO("mysql:host={$db_host};port={$db_port}", $db_user, $db_pass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        // Step 2: Create database
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$db_name}`");
        
        // Step 3: Create tables
        $sql = getDatabaseSchema();
        $statements = array_filter(array_map('trim', explode(';', $sql)));
        $tableCount = 0;
        
        foreach ($statements as $statement) {
            if (!empty($statement)) {
                try {
                    $pdo->exec($statement);
                    $tableCount++;
                } catch (PDOException $e) {
                    // Skip "already exists" errors
                    if (strpos($e->getMessage(), 'already exists') === false) {
                        // Log but don't fail
                    }
                }
            }
        }
        
        // Step 4: Create admin user
        $hashedPassword = password_hash($admin_password, PASSWORD_DEFAULT);
        $userId = 'ADM' . date('Y') . rand(1000, 9999);
        
        // Check if users table exists and create admin
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'users'");
        $stmt->execute([$db_name]);
        $tableExists = $stmt->fetchColumn();
        
        if ($tableExists) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
            $stmt->execute([$admin_email]);
            $adminExists = $stmt->fetchColumn();
            
            if (!$adminExists) {
                $stmt = $pdo->prepare("INSERT INTO users (user_id, name, email, phone, password_hash, role, is_verified, is_active, created_at) 
                                       VALUES (?, ?, ?, ?, ?, 'admin', 1, 1, NOW())");
                $stmt->execute([$userId, $admin_name, $admin_email, $admin_phone, $hashedPassword]);
            }
        }
        
        // Step 5: Create config file (db.php)
        $configContent = "<?php
// Database Configuration - Auto-generated on " . date('Y-m-d H:i:s') . "
define('DB_HOST', '{$db_host}');
define('DB_PORT', {$db_port});
define('DB_NAME', '{$db_name}');
define('DB_USER', '{$db_user}');
define('DB_PASS', '{$db_pass}');
define('DB_CHARSET', 'utf8mb4');

function getDBConnection() {
    try {
        \$pdo = new PDO(
            \"mysql:host=\" . DB_HOST . \";port=\" . DB_PORT . \";dbname=\" . DB_NAME . \";charset=\" . DB_CHARSET,
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        return \$pdo;
    } catch(PDOException \$e) {
        die(\"Database Connection Failed: \" . \$e->getMessage());
    }
}

// Helper functions
function db_query(\$sql, \$params = []) {
    \$pdo = getDBConnection();
    \$stmt = \$pdo->prepare(\$sql);
    \$stmt->execute(\$params);
    return \$stmt;
}

function db_get_row(\$sql, \$params = []) {
    return db_query(\$sql, \$params)->fetch();
}

function db_get_rows(\$sql, \$params = []) {
    return db_query(\$sql, \$params)->fetchAll();
}

function db_get_value(\$sql, \$params = []) {
    return db_query(\$sql, \$params)->fetchColumn();
}

function db_insert(\$table, \$data) {
    \$pdo = getDBConnection();
    \$fields = array_keys(\$data);
    \$placeholders = ':' . implode(', :', \$fields);
    \$sql = \"INSERT INTO {\$table} (\" . implode(', ', \$fields) . \") VALUES ({\$placeholders})\";
    \$stmt = \$pdo->prepare(\$sql);
    \$stmt->execute(\$data);
    return \$pdo->lastInsertId();
}

function db_update(\$table, \$data, \$where, \$whereParams = []) {
    \$pdo = getDBConnection();
    \$set = [];
    foreach (\$data as \$key => \$value) {
        \$set[] = \"{\$key} = :{\$key}\";
    }
    \$sql = \"UPDATE {\$table} SET \" . implode(', ', \$set) . \" WHERE {\$where}\";
    \$params = array_merge(\$data, \$whereParams);
    \$stmt = \$pdo->prepare(\$sql);
    \$stmt->execute(\$params);
    return \$stmt->rowCount();
}

function isLoggedIn() {
    return isset(\$_SESSION['user_id']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }
}

function getCurrentUser() {
    if (!isLoggedIn()) return null;
    return db_get_row(\"SELECT * FROM users WHERE id = ?\", [\$_SESSION['user_id']]);
}
";
        
        file_put_contents(__DIR__ . '/db.php', $configContent);
        
        // Step 6: Create .installed file
        file_put_contents(__DIR__ . '/.installed', date('Y-m-d H:i:s'));
        
        // Success - redirect to login
        header('Location: login.php?installed=1');
        exit;
        
    } catch (PDOException $e) {
        $error = "Installation Failed: " . $e->getMessage();
        
        // Provide helpful tips based on error
        if (strpos($e->getMessage(), 'Access denied') !== false) {
            $error .= "<br><br><strong>💡 Troubleshooting Tips:</strong><br>
                       • For XAMPP, leave the password field <strong>EMPTY</strong><br>
                       • Username is usually <strong>root</strong><br>
                       • Make sure MySQL is running in XAMPP Control Panel<br>
                       • Try clicking the \"Test Connection\" button below first";
        }
    }
}

// Test connection function
$test_result = '';
$test_error = '';

if (isset($_GET['test'])) {
    $test_host = $_GET['host'] ?? 'localhost';
    $test_port = $_GET['port'] ?? 3306;
    $test_user = $_GET['user'] ?? 'root';
    $test_pass = $_GET['pass'] ?? '';
    
    try {
        $test_pdo = new PDO("mysql:host={$test_host};port={$test_port}", $test_user, $test_pass);
        $test_pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $test_result = "✅ Successfully connected to MySQL!";
    } catch (PDOException $e) {
        $test_error = "❌ Connection failed: " . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SmartFarmer - Database Installation</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
        }
        .container {
            max-width: 650px;
            margin: 30px auto;
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(135deg, #2e7d32, #1b5e20);
            color: white;
            padding: 30px;
            text-align: center;
        }
        .header h1 { font-size: 2em; margin-bottom: 10px; }
        .content { padding: 30px; }
        .form-group { margin-bottom: 20px; }
        label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            color: #333;
        }
        input, select {
            width: 100%;
            padding: 12px;
            border: 2px solid #e0e0e0;
            border-radius: 8px;
            font-size: 14px;
            transition: border-color 0.3s;
        }
        input:focus, select:focus {
            outline: none;
            border-color: #2e7d32;
        }
        button {
            background: #2e7d32;
            color: white;
            border: none;
            padding: 14px 30px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 16px;
            font-weight: 600;
            width: 100%;
            transition: background 0.3s;
        }
        button:hover { background: #1b5e20; }
        .btn-test {
            background: #6c757d;
            margin-bottom: 10px;
        }
        .btn-test:hover { background: #5a6268; }
        .error {
            background: #f8d7da;
            color: #721c24;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #f5c6cb;
        }
        .success {
            background: #d4edda;
            color: #155724;
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #c3e6cb;
        }
        .info {
            background: #d1ecf1;
            color: #0c5460;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        .test-result {
            margin: 15px 0;
            padding: 10px;
            border-radius: 8px;
            font-size: 14px;
        }
        .test-success { background: #d4edda; color: #155724; }
        .test-error { background: #f8d7da; color: #721c24; }
        hr { margin: 20px 0; border: none; border-top: 1px solid #e0e0e0; }
        small { color: #666; font-size: 12px; display: block; margin-top: 5px; }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>🚜 SmartFarmer</h1>
        <p>Database Installation Wizard</p>
    </div>
    <div class="content">
        
        <div class="info">
            💡 <strong>XAMPP Users:</strong><br>
            • Host: <strong>localhost</strong><br>
            • Username: <strong>root</strong><br>
            • Password: <strong>LEAVE EMPTY</strong><br>
            • Make sure MySQL is <strong>RUNNING</strong> in XAMPP Control Panel
        </div>
        
        <?php if ($error): ?>
            <div class="error">❌ <?php echo $error; ?></div>
        <?php endif; ?>
        
        <!-- Test Connection Form -->
        <form method="GET" style="margin-bottom: 20px;">
            <input type="hidden" name="test" value="1">
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr auto; gap: 10px; align-items: end;">
                <div>
                    <label>Host</label>
                    <input type="text" name="host" value="localhost" style="margin-bottom: 0;">
                </div>
                <div>
                    <label>Port</label>
                    <input type="text" name="port" value="3306" style="margin-bottom: 0;">
                </div>
                <div>
                    <label>Username</label>
                    <input type="text" name="user" value="root" style="margin-bottom: 0;">
                </div>
                <div>
                    <label>Password</label>
                    <input type="password" name="pass" value="" style="margin-bottom: 0;">
                </div>
                <div>
                    <button type="submit" class="btn-test" style="padding: 12px; white-space: nowrap;">Test Connection</button>
                </div>
            </div>
        </form>
        
        <?php if ($test_result): ?>
            <div class="test-result test-success"><?php echo $test_result; ?></div>
        <?php endif; ?>
        
        <?php if ($test_error): ?>
            <div class="test-result test-error"><?php echo $test_error; ?></div>
        <?php endif; ?>
        
        <hr>
        
        <form method="POST">
            <h3 style="margin-bottom: 20px;">📡 Database Settings</h3>
            
            <div class="form-group">
                <label>Database Host *</label>
                <input type="text" name="db_host" value="localhost" required>
                <small>Usually 'localhost' for local development</small>
            </div>
            
            <div class="form-group">
                <label>Database Port *</label>
                <input type="text" name="db_port" value="3306" required>
                <small>Default MySQL port is 3306</small>
            </div>
            
            <div class="form-group">
                <label>Database Name *</label>
                <input type="text" name="db_name" value="smartfarmer_db" required>
                <small>Name of the database to create</small>
            </div>
            
            <div class="form-group">
                <label>Database Username *</label>
                <input type="text" name="db_user" value="root" required>
                <small>XAMPP default: root</small>
            </div>
            
            <div class="form-group">
                <label>Database Password</label>
                <input type="password" name="db_pass" value="">
                <small><strong>⚠️ For XAMPP, leave this EMPTY</strong> (no password)</small>
            </div>
            
            <hr>
            
            <h3 style="margin-bottom: 20px;">👑 Admin Account</h3>
            
            <div class="form-group">
                <label>Admin Name *</label>
                <input type="text" name="admin_name" value="Administrator" required>
            </div>
            
            <div class="form-group">
                <label>Admin Email *</label>
                <input type="email" name="admin_email" value="admin@smartfarmer.com" required>
            </div>
            
            <div class="form-group">
                <label>Admin Phone *</label>
                <input type="tel" name="admin_phone" value="0712345678" required>
            </div>
            
            <div class="form-group">
                <label>Admin Password *</label>
                <input type="password" name="admin_password" required minlength="6">
                <small>Minimum 6 characters</small>
            </div>
            
            <button type="submit">🚀 Install SmartFarmer</button>
        </form>
    </div>
</div>
</body>
</html>

<?php
function getDatabaseSchema() {
    return "
-- Users table
CREATE TABLE IF NOT EXISTS users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id VARCHAR(50) UNIQUE NOT NULL,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    phone VARCHAR(20) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('farmer', 'buyer', 'input_seller', 'driver', 'admin') DEFAULT 'farmer',
    farmer_category VARCHAR(50) NULL,
    location VARCHAR(100),
    county VARCHAR(50),
    profile_image VARCHAR(255),
    bio TEXT,
    is_verified BOOLEAN DEFAULT FALSE,
    is_active BOOLEAN DEFAULT TRUE,
    last_login DATETIME,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_email (email),
    INDEX idx_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Products table
CREATE TABLE IF NOT EXISTS products (
    id INT PRIMARY KEY AUTO_INCREMENT,
    product_id VARCHAR(50) UNIQUE NOT NULL,
    seller_id INT NOT NULL,
    name VARCHAR(200) NOT NULL,
    category VARCHAR(50) DEFAULT 'crops',
    price DECIMAL(10,2) NOT NULL,
    quantity DECIMAL(10,2),
    unit VARCHAR(50),
    description TEXT,
    images TEXT,
    location VARCHAR(100),
    is_available BOOLEAN DEFAULT TRUE,
    is_featured BOOLEAN DEFAULT FALSE,
    views_count INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (seller_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_seller (seller_id),
    INDEX idx_available (is_available)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Orders table
CREATE TABLE IF NOT EXISTS orders (
    id INT PRIMARY KEY AUTO_INCREMENT,
    order_id VARCHAR(50) UNIQUE NOT NULL,
    buyer_id INT NOT NULL,
    seller_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity DECIMAL(10,2) NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    total_amount DECIMAL(10,2) NOT NULL,
    status VARCHAR(50) DEFAULT 'pending',
    payment_status VARCHAR(50) DEFAULT 'pending',
    shipping_address TEXT,
    ordered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    delivered_at DATETIME,
    FOREIGN KEY (buyer_id) REFERENCES users(id),
    FOREIGN KEY (seller_id) REFERENCES users(id),
    FOREIGN KEY (product_id) REFERENCES products(id),
    INDEX idx_buyer (buyer_id),
    INDEX idx_seller (seller_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Messages table
CREATE TABLE IF NOT EXISTS messages (
    id INT PRIMARY KEY AUTO_INCREMENT,
    sender_id INT NOT NULL,
    receiver_id INT NOT NULL,
    subject VARCHAR(200),
    message TEXT NOT NULL,
    is_read BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sender_id) REFERENCES users(id),
    FOREIGN KEY (receiver_id) REFERENCES users(id),
    INDEX idx_receiver (receiver_id, is_read),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Articles table (Advisory)
CREATE TABLE IF NOT EXISTS articles (
    id INT PRIMARY KEY AUTO_INCREMENT,
    article_id VARCHAR(50) UNIQUE NOT NULL,
    title VARCHAR(200) NOT NULL,
    slug VARCHAR(200) UNIQUE NOT NULL,
    category VARCHAR(50) DEFAULT 'general',
    content LONGTEXT NOT NULL,
    excerpt TEXT,
    author_id INT NOT NULL,
    featured_image VARCHAR(255),
    views_count INT DEFAULT 0,
    is_published BOOLEAN DEFAULT FALSE,
    published_at DATETIME,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (author_id) REFERENCES users(id),
    INDEX idx_category (category),
    INDEX idx_published (is_published)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Farmer categories table
CREATE TABLE IF NOT EXISTS farmer_categories (
    id INT PRIMARY KEY AUTO_INCREMENT,
    category_key VARCHAR(50) UNIQUE NOT NULL,
    name VARCHAR(100) NOT NULL,
    description TEXT,
    icon VARCHAR(50),
    sort_order INT DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Insert default categories
INSERT INTO farmer_categories (category_key, name, description, icon, sort_order) VALUES
('staple', 'Staple Crop Farmers', 'Maize, Rice, Wheat, Sorghum', '🌽', 1),
('horticulture', 'Horticultural Farmers', 'Fruits, Vegetables, Flowers', '🍅', 2),
('livestock', 'Livestock Farmers', 'Dairy, Poultry, Pigs, Sheep', '🐄', 3),
('speciality', 'Speciality Crop Farmers', 'Coffee, Tea, Avocado, Macadamia', '☕', 4),
('mixed', 'Mixed Farmers', 'Mixed crop-livestock farming', '🌾', 5),
('pastoralist', 'Pastoralists', 'Cattle, Camels, Goats', '🐪', 6),
('organic', 'Organic Farmers', 'Organic farming practitioners', '🌱', 7)
ON DUPLICATE KEY UPDATE name=name;

-- Insert sample article
INSERT INTO articles (article_id, title, slug, category, content, excerpt, author_id, is_published, published_at) VALUES
('ART001', 'Welcome to SmartFarmer', 'welcome-to-smartfarmer', 'general', 
'<h2>Welcome to SmartFarmer!</h2><p>Your complete agricultural platform connecting farmers, buyers, and experts in Kenya.</p><p>Here you can:</p><ul><li>List and sell your farm products</li><li>Connect with buyers and sellers</li><li>Get expert farming advice</li><li>Access market prices and trends</li></ul>', 
'Welcome to SmartFarmer - Your complete agricultural platform', 1, 1, NOW())
ON DUPLICATE KEY UPDATE title=title;
";
}
?>