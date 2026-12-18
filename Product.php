<?php
require_once __DIR__ . '/../config/database.php';

class Product extends Model {
    protected $table = 'products';
    protected $fillable = [
        'product_id', 'seller_id', 'name', 'category', 'sub_category',
        'price', 'quantity', 'unit', 'description', 'images', 'location'
    ];
    
    /**
     * Create new product
     */
    public function createProduct($data) {
        $data['product_id'] = $this->generateProductId();
        return $this->create($data);
    }
    
    /**
     * Get product with seller info
     */
    public function getProductWithSeller($productId) {
        $sql = "SELECT 
                    p.*,
                    u.name as seller_name,
                    u.phone as seller_phone,
                    u.email as seller_email,
                    u.location as seller_location,
                    u.rating as seller_rating
                FROM products p
                JOIN users u ON p.seller_id = u.id
                WHERE p.product_id = ? AND p.is_available = 1";
        
        return $this->db->getRow($sql, [$productId]);
    }
    
    /**
     * Get products with filters
     */
    public function getProducts($filters = [], $limit = 20, $offset = 0) {
        $sql = "SELECT p.*, u.name as seller_name, u.location as seller_location 
                FROM products p
                JOIN users u ON p.seller_id = u.id
                WHERE p.is_available = 1";
        $params = [];
        
        if (!empty($filters['category'])) {
            $sql .= " AND p.category = ?";
            $params[] = $filters['category'];
        }
        
        if (!empty($filters['location'])) {
            $sql .= " AND p.location = ?";
            $params[] = $filters['location'];
        }
        
        if (!empty($filters['min_price'])) {
            $sql .= " AND p.price >= ?";
            $params[] = $filters['min_price'];
        }
        
        if (!empty($filters['max_price'])) {
            $sql .= " AND p.price <= ?";
            $params[] = $filters['max_price'];
        }
        
        if (!empty($filters['search'])) {
            $sql .= " AND (p.name LIKE ? OR p.description LIKE ?)";
            $params[] = "%{$filters['search']}%";
            $params[] = "%{$filters['search']}%";
        }
        
        $sql .= " ORDER BY p.created_at DESC LIMIT {$limit} OFFSET {$offset}";
        
        return $this->db->getRows($sql, $params);
    }
    
    /**
     * Get seller's products
     */
    public function getSellerProducts($sellerId, $limit = null) {
        $sql = "SELECT * FROM products WHERE seller_id = ? ORDER BY created_at DESC";
        if ($limit) {
            $sql .= " LIMIT {$limit}";
        }
        return $this->db->getRows($sql, [$sellerId]);
    }
    
    /**
     * Update product availability
     */
    public function updateAvailability($productId, $isAvailable) {
        return $this->db->update(
            $this->table,
            ['is_available' => $isAvailable],
            'product_id = ?',
            [$productId]
        );
    }
    
    /**
     * Increment product views
     */
    public function incrementViews($productId) {
        $sql = "UPDATE products SET views_count = views_count + 1 WHERE product_id = ?";
        return $this->db->query($sql, [$productId]);
    }
    
    /**
     * Get featured products
     */
    public function getFeaturedProducts($limit = 10) {
        $sql = "SELECT p.*, u.name as seller_name 
                FROM products p
                JOIN users u ON p.seller_id = u.id
                WHERE p.is_featured = 1 AND p.is_available = 1
                ORDER BY p.created_at DESC
                LIMIT ?";
        
        return $this->db->getRows($sql, [$limit]);
    }
    
    /**
     * Generate unique product ID
     */
    private function generateProductId() {
        $prefix = 'PRD';
        $random = strtoupper(substr(uniqid(), -8));
        return "{$prefix}{$random}";
    }
    
    /**
     * Search products
     */
    public function searchProducts($keyword, $limit = 20) {
        $sql = "SELECT p.*, u.name as seller_name,
                MATCH(p.name, p.description) AGAINST(?) as relevance
                FROM products p
                JOIN users u ON p.seller_id = u.id
                WHERE MATCH(p.name, p.description) AGAINST(?)
                AND p.is_available = 1
                ORDER BY relevance DESC
                LIMIT ?";
        
        return $this->db->getRows($sql, [$keyword, $keyword, $limit]);
    }
    
    /**
     * Get product statistics
     */
    public function getProductStats($sellerId = null) {
        $sql = "SELECT 
                    COUNT(*) as total_products,
                    SUM(CASE WHEN is_available = 1 THEN 1 ELSE 0 END) as active_products,
                    SUM(views_count) as total_views,
                    AVG(price) as avg_price
                FROM products";
        $params = [];
        
        if ($sellerId) {
            $sql .= " WHERE seller_id = ?";
            $params[] = $sellerId;
        }
        
        return $this->db->getRow($sql, $params);
    }
}