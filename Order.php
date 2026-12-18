<?php
require_once __DIR__ . '/../config/database.php';

class Order extends Model {
    protected $table = 'orders';
    protected $fillable = [
        'order_id', 'buyer_id', 'seller_id', 'product_id',
        'quantity', 'unit_price', 'total_amount', 'status',
        'payment_status', 'payment_method', 'transaction_id',
        'shipping_address', 'delivery_notes'
    ];
    
    /**
     * Create new order
     */
    public function createOrder($data) {
        $data['order_id'] = $this->generateOrderId();
        $data['total_amount'] = $data['quantity'] * $data['unit_price'];
        
        $this->db->beginTransaction();
        
        try {
            // Create order
            $orderId = $this->create($data);
            
            // Update product quantity
            $this->updateProductQuantity($data['product_id'], $data['quantity']);
            
            // Create notification for seller
            $this->createOrderNotification($data['seller_id'], $data['order_id']);
            
            $this->db->commit();
            return $orderId;
            
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }
    }
    
    /**
     * Get order with details
     */
    public function getOrderWithDetails($orderId) {
        $sql = "SELECT 
                    o.*,
                    p.name as product_name,
                    p.images as product_images,
                    buyer.name as buyer_name,
                    buyer.phone as buyer_phone,
                    seller.name as seller_name,
                    seller.phone as seller_phone
                FROM orders o
                JOIN products p ON o.product_id = p.id
                JOIN users buyer ON o.buyer_id = buyer.id
                JOIN users seller ON o.seller_id = seller.id
                WHERE o.order_id = ?";
        
        return $this->db->getRow($sql, [$orderId]);
    }
    
    /**
     * Get user orders
     */
    public function getUserOrders($userId, $role = 'buyer', $limit = 20, $offset = 0) {
        $field = $role === 'buyer' ? 'buyer_id' : 'seller_id';
        
        $sql = "SELECT o.*, p.name as product_name
                FROM orders o
                JOIN products p ON o.product_id = p.id
                WHERE o.{$field} = ?
                ORDER BY o.ordered_at DESC
                LIMIT {$limit} OFFSET {$offset}";
        
        return $this->db->getRows($sql, [$userId]);
    }
    
    /**
     * Update order status
     */
    public function updateStatus($orderId, $status) {
        return $this->db->update(
            $this->table,
            ['status' => $status],
            'order_id = ?',
            [$orderId]
        );
    }
    
    /**
     * Update payment status
     */
    public function updatePaymentStatus($orderId, $paymentStatus, $transactionId = null) {
        $data = ['payment_status' => $paymentStatus];
        if ($transactionId) {
            $data['transaction_id'] = $transactionId;
        }
        
        return $this->db->update($this->table, $data, 'order_id = ?', [$orderId]);
    }
    
    /**
     * Get order statistics for seller
     */
    public function getSellerStats($sellerId) {
        $sql = "SELECT 
                    COUNT(*) as total_orders,
                    SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as completed_orders,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_orders,
                    SUM(total_amount) as total_revenue,
                    AVG(total_amount) as avg_order_value
                FROM orders
                WHERE seller_id = ?";
        
        return $this->db->getRow($sql, [$sellerId]);
    }
    
    /**
     * Generate unique order ID
     */
    private function generateOrderId() {
        $prefix = 'ORD';
        $date = date('Ymd');
        $random = rand(1000, 9999);
        return "{$prefix}{$date}{$random}";
    }
    
    /**
     * Update product quantity after order
     */
    private function updateProductQuantity($productId, $quantity) {
        $sql = "UPDATE products SET quantity = quantity - ? WHERE id = ?";
        return $this->db->query($sql, [$quantity, $productId]);
    }
    
    /**
     * Create notification for seller
     */
    private function createOrderNotification($sellerId, $orderId) {
        $sql = "INSERT INTO notifications (notification_id, user_id, type, title, message, link)
                VALUES (?, ?, 'order', 'New Order Received', 'You have received a new order', ?)";
        
        $notificationId = 'NOT' . uniqid();
        $link = "/orders/{$orderId}";
        
        return $this->db->query($sql, [$notificationId, $sellerId, $link]);
    }
    
    /**
     * Get pending orders count for seller
     */
    public function getPendingOrdersCount($sellerId) {
        $sql = "SELECT COUNT(*) FROM orders 
                WHERE seller_id = ? AND status = 'pending'";
        
        return $this->db->getValue($sql, [$sellerId]);
    }
}