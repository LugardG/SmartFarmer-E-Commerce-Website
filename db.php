<?php
// Database Configuration - Use YOUR MySQL Workbench credentials
define('DB_HOST', '127.0.0.1');  // or 'localhost'
define('DB_PORT', 3306);
define('DB_NAME', 'smartfarmer_db');
define('DB_USER', 'root');
define('DB_PASS', 'Luc1601ky@2025');
define('DB_CHARSET', 'utf8mb4');

// Start session if not started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function getDBConnection() {
    try {
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]
        );
        return $pdo;
    } catch(PDOException $e) {
        die("Database Connection Failed: " . $e->getMessage());
    }
}

function db_query($sql, $params = []) {
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (PDOException $e) {
        error_log("db_query error: " . $e->getMessage() . " - SQL: " . $sql);
        throw $e;
    }
}

function db_get_row($sql, $params = []) {
    try {
        return db_query($sql, $params)->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("db_get_row error: " . $e->getMessage() . " - SQL: " . $sql);
        return null;
    }
}

function db_get_rows($sql, $params = []) {
    try {
        return db_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("db_get_rows error: " . $e->getMessage() . " - SQL: " . $sql);
        return [];
    }
}

function db_get_value($sql, $params = []) {
    try {
        $result = db_query($sql, $params)->fetchColumn();
        return $result !== false ? $result : null;
    } catch (PDOException $e) {
        error_log("db_get_value error: " . $e->getMessage() . " - SQL: " . $sql);
        return null;
    }
}

function db_insert($table, $data) {
    try {
        $pdo = getDBConnection();
        $columns = implode(',', array_keys($data));
        $placeholders = implode(',', array_fill(0, count($data), '?'));
        $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($data));
        return (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        error_log("db_insert error: " . $e->getMessage() . " - Table: " . $table);
        throw $e;
    }
}

function db_update($table, $data, $where, $whereValue) {
    try {
        $pdo = getDBConnection();
        $set = [];
        $params = [];
        
        foreach ($data as $key => $value) {
            $set[] = "{$key} = ?";
            $params[] = $value;
        }
        
        $sql = "UPDATE {$table} SET " . implode(', ', $set) . " WHERE {$where}";
        
        if (is_array($whereValue)) {
            $params = array_merge($params, $whereValue);
        } else {
            $params[] = $whereValue;
        }
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    } catch (PDOException $e) {
        error_log("db_update error: " . $e->getMessage() . " - SQL: " . $sql);
        throw $e;
    }
}

function db_delete($table, $where, $whereValue) {
    try {
        $sql = "DELETE FROM {$table} WHERE {$where} = ?";
        $stmt = db_query($sql, [$whereValue]);
        return $stmt->rowCount();
    } catch (PDOException $e) {
        error_log("db_delete error: " . $e->getMessage() . " - Table: " . $table);
        return 0;
    }
}

/**
 * Execute a raw SQL statement (UPDATE, DELETE, INSERT, etc.)
 * and return the number of affected rows.
 *
 * Use this for one-off statements where db_update() / db_delete()
 * don't fit. Example:
 *     db_exec("UPDATE users SET last_login = NOW() WHERE id = ?", [$userId]);
 */
function db_exec($sql, $params = []) {
    try {
        $stmt = db_query($sql, $params);
        return $stmt->rowCount();
    } catch (PDOException $e) {
        error_log("db_exec error: " . $e->getMessage() . " - SQL: " . $sql);
        return 0;
    }
}

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit;
    }
}

function getCurrentUser() {
    if (!isLoggedIn()) return null;
    return db_get_row("SELECT * FROM users WHERE id = ?", [$_SESSION['user_id']]);
}

// ============ TABLE CHECK FUNCTIONS ============
function tableExists($tableName) {
    try {
        $pdo = getDBConnection();
        $result = $pdo->query("SHOW TABLES LIKE '{$tableName}'");
        return $result->rowCount() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

function columnExists($tableName, $columnName) {
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("SHOW COLUMNS FROM {$tableName} LIKE ?");
        $stmt->execute([$columnName]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

function validateSessionToken() {
    // If not logged in, nothing to check
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['session_token'])) {
        return true; 
    }

    // Fetch the current token from the database
    $user = db_get_row("SELECT session_token FROM users WHERE id = ?", [$_SESSION['user_id']]);

    // If the token in the DB doesn't match the token in the session, force logout
    if (!$user || $user['session_token'] !== $_SESSION['session_token']) {
        $_SESSION = [];
        session_destroy();
        header('Location: index.php?page=login&msg=' . urlencode('Your session has expired because your password was changed. Please log in again.'));
        exit;
    }
}

// ============ ENSURE REQUIRED TABLES AND COLUMNS ============
function ensureDatabaseStructure() {
    try {
        $pdo = getDBConnection();
        
        // Create system_settings table if it doesn't exist
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS system_settings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                setting_key VARCHAR(100) NOT NULL UNIQUE,
                setting_value TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        
        // Create broadcast_messages table if it doesn't exist
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS broadcast_messages (
                id INT AUTO_INCREMENT PRIMARY KEY,
                broadcast_id VARCHAR(50) NOT NULL UNIQUE,
                subject VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                recipient_type VARCHAR(50) DEFAULT 'all',
                recipient_count INT DEFAULT 0,
                sent_by INT,
                sent_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");
        
        // Create account_deletion_requests table if it doesn't exist
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS account_deletion_requests (
                id INT AUTO_INCREMENT PRIMARY KEY,
                request_id VARCHAR(50) NOT NULL UNIQUE,
                user_id INT NOT NULL,
                reason TEXT,
                status VARCHAR(20) DEFAULT 'pending',
                requested_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                processed_at DATETIME NULL,
                processed_by INT NULL
            )
        ");
        
        // Create data_deletion_requests table if it doesn't exist
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS data_deletion_requests (
                id INT AUTO_INCREMENT PRIMARY KEY,
                request_id VARCHAR(50) NOT NULL UNIQUE,
                user_id INT NOT NULL,
                data_type VARCHAR(50) DEFAULT 'all',
                reason TEXT,
                status VARCHAR(20) DEFAULT 'pending',
                rejection_reason TEXT NULL,
                requested_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                processed_at DATETIME NULL,
                processed_by INT NULL
            )
        ");
        
        // Create data_exports table if it doesn't exist
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS data_exports (
                id INT AUTO_INCREMENT PRIMARY KEY,
                export_id VARCHAR(50) NOT NULL UNIQUE,
                user_id INT NOT NULL,
                data LONGTEXT,
                format VARCHAR(20) DEFAULT 'json',
                exported_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                created_by INT NULL
            )
        ");
        
        // Insert default maintenance settings
        $pdo->exec("
            INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES 
            ('maintenance_mode', '0'),
            ('maintenance_message', 'Under maintenance. Please check back later.')
        ");
        
        // Ensure orders table has required columns
        $tablesToCheck = ['orders' => ['dispute_resolved_at', 'completed_at', 'dispatched_at', 'escrow_hold_until', 'dispute_at']];
        foreach ($tablesToCheck as $table => $columns) {
            if (tableExists($table)) {
                foreach ($columns as $column) {
                    if (!columnExists($table, $column)) {
                        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} DATETIME NULL DEFAULT NULL");
                    }
                }
            }
        }
        
        return true;
    } catch (PDOException $e) {
        error_log("ensureDatabaseStructure error: " . $e->getMessage());
        return false;
    }
}

// Run database structure check
ensureDatabaseStructure();
?>
