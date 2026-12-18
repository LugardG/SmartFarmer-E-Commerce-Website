<?php
/**
 * Database Installation Script
 * Run this file once to set up the database
 */

session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if already installed
if (file_exists(__DIR__ . '/.installed')) {
    die("SmartFarmer is already installed. Delete .installed file to reinstall.");
}

echo "<!DOCTYPE html>
<html>
<head>
    <title>SmartFarmer Database Installation</title>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            max-width: 800px;
            margin: 50px auto;
            padding: 20px;
            background: #f5f5f5;
        }
        .container {
            background: white;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .success { color: #2e7d32; background: #e8f5e9; padding: 10px; border-radius: 5px; margin: 10px 0; }
        .error { color: #c62828; background: #ffebee; padding: 10px; border-radius: 5px; margin: 10px 0; }
        .info { color: #1565c0; background: #e3f2fd; padding: 10px; border-radius: 5px; margin: 10px 0; }
        .step { margin: 20px 0; padding: 15px; background: #f9f9f9; border-left: 4px solid #2e7d32; }
        h1 { color: #2e7d32; }
        button {
            background: #2e7d32;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 5px;
            cursor: pointer;
            font-size: 16px;
        }
        button:hover { background: #1b5e20; }
        input, select {
            width: 100%;
            padding: 8px;
            margin: 5px 0 15px;
            border: 1px solid #ddd;
            border-radius: 4px;
        }
        label {
            font-weight: bold;
            display: block;
            margin-top: 10px;
        }
    </style>
</head>
<body>
<div class='container'>
    <h1>🚜 SmartFarmer Database Installation</h1>
    <p>Welcome! Let's set up your database for the SmartFarmer platform.</p>";

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db_host = $_POST['db_host'];
    $db_port = $_POST['db_port'];
    $db_name = $_POST['db_name'];
    $db_user = $_POST['db_user'];
    $db_pass = $_POST['db_pass'];
    $admin_name = $_POST['admin_name'];
    $admin_email = $_POST['admin_email'];
    $admin_phone = $_POST['admin_phone'];
    $admin_password = $_POST['admin_password'];
    
    try {
        // Step 1: Connect to MySQL
        echo "<div class='step'>📡 Step 1: Connecting to MySQL Server...</div>";
        $pdo = new PDO("mysql:host={$db_host};port={$db_port}", $db_user, $db_pass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        echo "<div class='success'>✓ Connected to MySQL server successfully!</div>";
        
        // Step 2: Create database
        echo "<div class='step'>🗄️ Step 2: Creating database...</div>";
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$db_name}`");
        echo "<div class='success'>✓ Database '{$db_name}' created/selected successfully!</div>";
        
        // Step 3: Read and execute SQL schema
        echo "<div class='step'>📝 Step 3: Creating tables...</div>";
        $sql = file_get_contents(__DIR__ . '/database.sql');
        
        // Split SQL statements
        $statements = explode(';', $sql);
        $count = 0;
        
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if (!empty($statement)) {
                try {
                    $pdo->exec($statement);
                    $count++;
                } catch (PDOException $e) {
                    // Skip errors for duplicate entries
                    if (strpos($e->getMessage(), 'Duplicate') === false) {
                        echo "<div class='error'>⚠️ SQL Warning: " . $e->getMessage() . "</div>";
                    }
                }
            }
        }
        
        echo "<div class='success'>✓ {$count} SQL statements executed successfully!</div>";
        
        // Step 4: Create admin user
        echo "<div class='step'>👑 Step 4: Creating admin user...</div>";
        
        // Check if admin exists
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
        $stmt->execute([$admin_email]);
        $adminExists = $stmt->fetchColumn();
        
        if (!$adminExists) {
            $user_id = 'ADM' . date('Y') . strtoupper(substr(uniqid(), -6));
            $password_hash = password_hash($admin_password, PASSWORD_DEFAULT);
            
            $stmt = $pdo->prepare("INSERT INTO users (user_id, name, email, phone, password_hash, role, is_verified, is_active) 
                                   VALUES (?, ?, ?, ?, ?, 'admin', 1, 1)");
            $stmt->execute([$user_id, $admin_name, $admin_email, $admin_phone, $password_hash]);
            echo "<div class='success'>✓ Admin user created successfully!</div>";
        } else {
            echo "<div class='info'>ℹ️ Admin user already exists. Skipping creation.</div>";
        }
        
        // Step 5: Update configuration file
        echo "<div class='step'>⚙️ Step 5: Updating configuration...</div>";
        
        $configContent = "<?php
/**
 * Database Configuration - Auto-generated on " . date('Y-m-d H:i:s') . "
 * Do not edit this file directly. Use the installation script to update.
 */

class DatabaseConfig {
    private static \$config = [
        'host' => '{$db_host}',
        'port' => {$db_port},
        'database' => '{$db_name}',
        'username' => '{$db_user}',
        'password' => '{$db_pass}',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => ''
    ];
    
    public static function getConfig() {
        return self::\$config;
    }
    
    public static function getDSN() {
        return sprintf(
            \"mysql:host=%s;port=%d;dbname=%s;charset=%s\",
            self::\$config['host'],
            self::\$config['port'],
            self::\$config['database'],
            self::\$config['charset']
        );
    }
    
    public static function getOptions() {
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => \"SET NAMES \" . self::\$config['charset']
        ];
    }
}
";
        
        file_put_contents(__DIR__ . '/config/database_config.php', $configContent);
        echo "<div class='success'>✓ Configuration file updated successfully!</div>";
        
        // Step 6: Create installation marker
        file_put_contents(__DIR__ . '/.installed', date('Y-m-d H:i:s'));
        
        echo "<div class='success' style='margin-top: 20px;'>
                <strong>✅ Installation Complete!</strong><br>
                Your SmartFarmer database has been successfully set up.<br><br>
                <strong>Admin Login Details:</strong><br>
                Email: {$admin_email}<br>
                Password: [the password you entered]<br><br>
                <a href='index.php'><button>Go to SmartFarmer →</button></a>
              </div>";
              
    } catch (PDOException $e) {
        echo "<div class='error'>❌ Installation Failed: " . $e->getMessage() . "</div>";
    }
} else {
    // Display installation form
    echo "<form method='POST'>
            <h3>Database Configuration</h3>
            <label>Database Host</label>
            <input type='text' name='db_host' value='localhost' required>
            
            <label>Database Port</label>
            <input type='text' name='db_port' value='3306' required>
            
            <label>Database Name</label>
            <input type='text' name='db_name' value='smartfarmer_db' required>
            
            <label>Database Username</label>
            <input type='text' name='db_user' value='root' required>
            
            <label>Database Password</label>
            <input type='password' name='db_pass'>
            
            <h3>Admin Account Setup</h3>
            <label>Admin Name</label>
            <input type='text' name='admin_name' value='Administrator' required>
            
            <label>Admin Email</label>
            <input type='email' name='admin_email' value='admin@smartfarmer.com' required>
            
            <label>Admin Phone</label>
            <input type='tel' name='admin_phone' value='0712345678' required>
            
            <label>Admin Password</label>
            <input type='password' name='admin_password' required>
            
            <button type='submit' style='margin-top: 20px;'>Install SmartFarmer</button>
          </form>";
}

echo "</div></body></html>";
?>