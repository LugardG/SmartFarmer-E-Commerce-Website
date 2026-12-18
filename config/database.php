<?php
/**
 * Database Configuration for SmartFarmer
 * Update these settings with your database credentials
 */

class DatabaseConfig {
    // Database connection parameters
    private static $config = [
        'host' => 'localhost',           // Database host (usually localhost)
        'port' => 3306,                  // MySQL port (default 3306)
        'database' => 'smartfarmer_db',  // Database name
        'username' => 'root',            // Database username
        'password' => 'Luc1601ky@2025',                // Database password
        'charset' => 'utf8mb4',          // Character set
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => ''                   // Table prefix (optional)
    ];
    
    // Connection pool settings
    private static $connection = null;
    private static $is_connected = false;
    
    /**
     * Get database configuration
     */
    public static function getConfig() {
        return self::$config;
    }
    
    /**
     * Update database configuration (for dynamic setups)
     */
    public static function updateConfig($key, $value) {
        if (array_key_exists($key, self::$config)) {
            self::$config[$key] = $value;
            return true;
        }
        return false;
    }
    
    /**
     * Get DSN (Data Source Name)
     */
    public static function getDSN() {
        return sprintf(
            "mysql:host=%s;port=%d;dbname=%s;charset=%s",
            self::$config['host'],
            self::$config['port'],
            self::$config['database'],
            self::$config['charset']
        );
    }
    
    /**
     * Get connection options
     */
    public static function getOptions() {
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . self::$config['charset']
        ];
    }
}

/**
 * Database Manager Class
 * Handles all database operations with prepared statements
 */
class Database {
    private static $instance = null;
    private $connection;
    private $query_count = 0;
    private $queries = [];
    
    /**
     * Private constructor for singleton pattern
     */
    private function __construct() {
        $this->connect();
    }
    
    /**
     * Get database instance (Singleton)
     */
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Connect to database
     */
    private function connect() {
        try {
            $config = DatabaseConfig::getConfig();
            $dsn = DatabaseConfig::getDSN();
            $options = DatabaseConfig::getOptions();
            
            $this->connection = new PDO($dsn, $config['username'], $config['password'], $options);
            
            // Set timezone
            $this->connection->exec("SET time_zone = '+03:00'"); // East Africa Time
            
        } catch (PDOException $e) {
            die("Database Connection Failed: " . $e->getMessage());
        }
    }
    
    /**
     * Execute query with prepared statement
     */
    public function query($sql, $params = []) {
        try {
            $this->query_count++;
            $this->queries[] = ['sql' => $sql, 'params' => $params, 'time' => microtime(true)];
            
            $stmt = $this->connection->prepare($sql);
            $stmt->execute($params);
            
            return $stmt;
        } catch (PDOException $e) {
            $this->logError($e, $sql, $params);
            throw new Exception("Database Error: " . $e->getMessage());
        }
    }
    
    /**
     * Get single row
     */
    public function getRow($sql, $params = []) {
        $stmt = $this->query($sql, $params);
        return $stmt->fetch();
    }
    
    /**
     * Get multiple rows
     */
    public function getRows($sql, $params = []) {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchAll();
    }
    
    /**
     * Get single value
     */
    public function getValue($sql, $params = []) {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchColumn();
    }
    
    /**
     * Insert record and return last insert ID
     */
    public function insert($table, $data) {
        $fields = array_keys($data);
        $placeholders = ':' . implode(', :', $fields);
        
        $sql = "INSERT INTO {$table} (" . implode(', ', $fields) . ") VALUES (" . $placeholders . ")";
        
        $this->query($sql, $data);
        return $this->connection->lastInsertId();
    }
    
    /**
     * Update records
     */
    public function update($table, $data, $where, $whereParams = []) {
        $set = [];
        foreach ($data as $key => $value) {
            $set[] = "{$key} = :{$key}";
        }
        
        $sql = "UPDATE {$table} SET " . implode(', ', $set) . " WHERE {$where}";
        $params = array_merge($data, $whereParams);
        
        $stmt = $this->query($sql, $params);
        return $stmt->rowCount();
    }
    
    /**
     * Delete records
     */
    public function delete($table, $where, $params = []) {
        $sql = "DELETE FROM {$table} WHERE {$where}";
        $stmt = $this->query($sql, $params);
        return $stmt->rowCount();
    }
    
    /**
     * Begin transaction
     */
    public function beginTransaction() {
        return $this->connection->beginTransaction();
    }
    
    /**
     * Commit transaction
     */
    public function commit() {
        return $this->connection->commit();
    }
    
    /**
     * Rollback transaction
     */
    public function rollback() {
        return $this->connection->rollBack();
    }
    
    /**
     * Get last insert ID
     */
    public function lastInsertId() {
        return $this->connection->lastInsertId();
    }
    
    /**
     * Get number of affected rows
     */
    public function rowCount() {
        return $this->query_count;
    }
    
    /**
     * Escape string (for non-prepared statements)
     */
    public function escape($string) {
        return $this->connection->quote($string);
    }
    
    /**
     * Log database errors
     */
    private function logError($error, $sql, $params) {
        $log = [
            'timestamp' => date('Y-m-d H:i:s'),
            'error' => $error->getMessage(),
            'sql' => $sql,
            'params' => $params,
            'trace' => $error->getTraceAsString()
        ];
        
        $logFile = __DIR__ . '/../logs/db_errors.log';
        file_put_contents($logFile, json_encode($log) . PHP_EOL, FILE_APPEND);
    }
    
    /**
     * Get query statistics
     */
    public function getStats() {
        return [
            'total_queries' => $this->query_count,
            'queries' => $this->queries
        ];
    }
    
    /**
     * Check connection
     */
    public function isConnected() {
        return $this->connection !== null;
    }
    
    /**
     * Close connection
     */
    public function close() {
        $this->connection = null;
        self::$instance = null;
    }
}

/**
 * Database Model Base Class
 * Extend this for specific models
 */
class Model {
    protected $db;
    protected $table;
    protected $primaryKey = 'id';
    protected $fillable = [];
    protected $hidden = ['password_hash'];
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * Find record by ID
     */
    public function find($id) {
        $sql = "SELECT * FROM {$this->table} WHERE {$this->primaryKey} = ?";
        return $this->db->getRow($sql, [$id]);
    }
    
    /**
     * Find by custom field
     */
    public function findBy($field, $value) {
        $sql = "SELECT * FROM {$this->table} WHERE {$field} = ?";
        return $this->db->getRow($sql, [$value]);
    }
    
    /**
     * Get all records with pagination
     */
    public function all($limit = null, $offset = 0) {
        $sql = "SELECT * FROM {$this->table}";
        if ($limit) {
            $sql .= " LIMIT {$limit} OFFSET {$offset}";
        }
        return $this->db->getRows($sql);
    }
    
    /**
     * Create new record
     */
    public function create($data) {
        $filtered = array_intersect_key($data, array_flip($this->fillable));
        return $this->db->insert($this->table, $filtered);
    }
    
    /**
     * Update record
     */
    public function update($id, $data) {
        $filtered = array_intersect_key($data, array_flip($this->fillable));
        return $this->db->update($this->table, $filtered, "{$this->primaryKey} = ?", [$id]);
    }
    
    /**
     * Delete record
     */
    public function delete($id) {
        return $this->db->delete($this->table, "{$this->primaryKey} = ?", [$id]);
    }
    
    /**
     * Count records
     */
    public function count($where = null, $params = []) {
        $sql = "SELECT COUNT(*) FROM {$this->table}";
        if ($where) {
            $sql .= " WHERE {$where}";
        }
        return $this->db->getValue($sql, $params);
    }
    
    /**
     * Paginate results
     */
    public function paginate($page = 1, $perPage = 20) {
        $offset = ($page - 1) * $perPage;
        $total = $this->count();
        $data = $this->all($perPage, $offset);
        
        return [
            'data' => $data,
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => ceil($total / $perPage)
        ];
    }
}