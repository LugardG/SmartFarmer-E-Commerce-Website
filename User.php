<?php
require_once __DIR__ . '/../config/database.php';

class User extends Model {
    protected $table = 'users';
    protected $fillable = [
        'user_id', 'name', 'email', 'phone', 'password_hash',
        'role', 'farmer_category', 'location', 'county',
        'sub_county', 'ward', 'profile_image', 'bio',
        'farm_size', 'years_experience'
    ];
    protected $hidden = ['password_hash'];
    
    /**
     * Create new user
     */
    public function createUser($data) {
        // Generate unique user ID
        $data['user_id'] = $this->generateUserId();
        
        // Hash password
        $data['password_hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
        unset($data['password']);
        
        return $this->create($data);
    }
    
    /**
     * Authenticate user
     */
    public function authenticate($email, $password) {
        $user = $this->findBy('email', $email);
        
        if ($user && password_verify($password, $user['password_hash'])) {
            // Update last login
            $this->db->query(
                "UPDATE {$this->table} SET last_login = NOW() WHERE id = ?",
                [$user['id']]
            );
            
            // Remove sensitive data
            unset($user['password_hash']);
            return $user;
        }
        
        return false;
    }
    
    /**
     * Get user by ID with additional info
     */
    public function getUserWithStats($id) {
        $sql = "SELECT 
                    u.*,
                    (SELECT COUNT(*) FROM products WHERE seller_id = u.id) as total_products,
                    (SELECT COUNT(*) FROM orders WHERE seller_id = u.id) as total_sales,
                    (SELECT COUNT(*) FROM orders WHERE buyer_id = u.id) as total_purchases,
                    (SELECT AVG(rating) FROM user_ratings WHERE rated_user_id = u.id) as avg_rating,
                    (SELECT COUNT(*) FROM user_ratings WHERE rated_user_id = u.id) as total_reviews
                FROM users u
                WHERE u.id = ?";
        
        $user = $this->db->getRow($sql, [$id]);
        if ($user) {
            unset($user['password_hash']);
        }
        return $user;
    }
    
    /**
     * Get all farmers with filters
     */
    public function getFarmers($filters = [], $limit = 20, $offset = 0) {
        $sql = "SELECT * FROM users WHERE role = 'farmer'";
        $params = [];
        
        if (!empty($filters['category'])) {
            $sql .= " AND farmer_category = ?";
            $params[] = $filters['category'];
        }
        
        if (!empty($filters['location'])) {
            $sql .= " AND location = ?";
            $params[] = $filters['location'];
        }
        
        if (!empty($filters['search'])) {
            $sql .= " AND (name LIKE ? OR email LIKE ?)";
            $params[] = "%{$filters['search']}%";
            $params[] = "%{$filters['search']}%";
        }
        
        $sql .= " ORDER BY created_at DESC LIMIT {$limit} OFFSET {$offset}";
        
        return $this->db->getRows($sql, $params);
    }
    
    /**
     * Generate unique user ID
     */
    private function generateUserId() {
        $prefix = 'USR';
        $year = date('Y');
        $random = strtoupper(substr(uniqid(), -6));
        return "{$prefix}{$year}{$random}";
    }
    
    /**
     * Update user profile
     */
    public function updateProfile($userId, $data) {
        $allowed = ['name', 'phone', 'location', 'county', 'sub_county', 'ward', 'bio', 'farm_size', 'years_experience'];
        $updateData = array_intersect_key($data, array_flip($allowed));
        
        return $this->update($userId, $updateData);
    }
    
    /**
     * Change password
     */
    public function changePassword($userId, $oldPassword, $newPassword) {
        $user = $this->find($userId);
        
        if (password_verify($oldPassword, $user['password_hash'])) {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            return $this->db->update(
                $this->table,
                ['password_hash' => $newHash],
                'id = ?',
                [$userId]
            );
        }
        
        return false;
    }
    
    /**
     * Get top rated farmers
     */
    public function getTopFarmers($limit = 10) {
        $sql = "SELECT 
                    u.*,
                    AVG(ur.rating) as avg_rating,
                    COUNT(ur.id) as review_count
                FROM users u
                LEFT JOIN user_ratings ur ON u.id = ur.rated_user_id
                WHERE u.role = 'farmer' AND u.is_active = 1
                GROUP BY u.id
                HAVING review_count > 0
                ORDER BY avg_rating DESC
                LIMIT ?";
        
        return $this->db->getRows($sql, [$limit]);
    }
}