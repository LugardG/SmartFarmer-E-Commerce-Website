<?php
session_start();
require_once 'db.php';
require_once 'maintenance_gate.php'; 
requireLogin();

$user = getCurrentUser();
$message = '';
$error = '';

// Handle product listing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add_product') {
        $product_id = 'PRD' . date('Ymd') . rand(1000, 9999);
        
        $result = db_insert('products', [
            'product_id' => $product_id,
            'seller_id' => $user['id'],
            'name' => $_POST['name'],
            'category' => $_POST['category'],
            'price' => $_POST['price'],
            'quantity' => $_POST['quantity'],
            'unit' => $_POST['unit'],
            'description' => $_POST['description'],
            'location' => $user['location'],
            'is_available' => 1,
            'created_at' => date('Y-m-d H:i:s')
        ]);
        
        if ($result) {
            $message = "Product listed successfully!";
        } else {
            $error = "Failed to list product.";
        }
    }
}

// Handle product deletion
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    db_update('products', ['is_available' => 0], 'id = ? AND seller_id = ?', [$_GET['delete'], $user['id']]);
    header('Location: marketplace.php');
    exit;
}

// Get filters
$category = $_GET['category'] ?? 'all';
$search = $_GET['search'] ?? '';

// Build query
$sql = "SELECT p.*, u.name as seller_name, u.phone as seller_phone 
        FROM products p 
        JOIN users u ON p.seller_id = u.id 
        WHERE p.is_available = 1 AND p.quantity > 0";
$params = [];

if ($category !== 'all') {
    $sql .= " AND p.category = ?";
    $params[] = $category;
}

if (!empty($search)) {
    $sql .= " AND (p.name LIKE ? OR p.description LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$sql .= " ORDER BY p.created_at DESC";
$products = db_get_rows($sql, $params);

// Get user's products
$myProducts = db_get_rows("SELECT * FROM products WHERE seller_id = ? ORDER BY created_at DESC", [$user['id']]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Marketplace - SmartFarm</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #2D6A4F;
            --primary-dark: #1B4332;
            --primary-light: #40916C;
            --accent: #52B788;
            --accent-light: #95D5B2;
            --success: #06D6A0;
            --warning: #FFD166;
            --danger: #EF476F;
            --info: #118AB2;
            --bg-primary: #F8FAF9;
            --bg-secondary: #FFFFFF;
            --bg-tertiary: #F0F4F2;
            --text-primary: #1B4332;
            --text-secondary: #2D6A4F;
            --text-muted: #6B9080;
            --text-light: #A4C3B2;
            --border-color: #D8E2DC;
            --border-light: #E8F0EC;
            --shadow-sm: 0 1px 3px rgba(27, 67, 50, 0.08);
            --shadow-md: 0 4px 12px rgba(27, 67, 50, 0.1);
            --shadow-lg: 0 10px 30px rgba(27, 67, 50, 0.12);
            --radius-sm: 8px;
            --radius-md: 12px;
            --radius-lg: 16px;
            --radius-xl: 20px;
            --radius-2xl: 24px;
            --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg-primary);
            color: var(--text-primary);
            line-height: 1.6;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            -webkit-font-smoothing: antialiased;
        }

        /* Navigation */
        .navbar {
            background: var(--bg-secondary);
            border-bottom: 1px solid var(--border-light);
            padding: 0;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: var(--shadow-sm);
        }

        .nav-container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 0 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            height: 72px;
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
        }

        .logo-icon {
            width: 40px;
            height: 40px;
            background: linear-gradient(135deg, var(--primary), var(--primary-light));
            border-radius: var(--radius-md);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.2rem;
        }

        .logo-text {
            font-size: 1.4rem;
            font-weight: 700;
            color: var(--text-primary);
            letter-spacing: -0.5px;
        }

        .logo-text span { color: var(--primary); }

        .nav-links {
            display: flex;
            gap: 0.5rem;
            align-items: center;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 0.5rem 1rem;
            text-decoration: none;
            color: var(--text-secondary);
            font-weight: 500;
            font-size: 0.9rem;
            border-radius: var(--radius-lg);
            transition: var(--transition);
        }

        .nav-link:hover { background: var(--bg-tertiary); color: var(--primary); }
        .nav-link.active { background: var(--primary); color: white; }

        .user-menu {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.5rem 1rem;
            background: var(--bg-tertiary);
            border-radius: var(--radius-xl);
        }

        .user-avatar {
            width: 36px;
            height: 36px;
            background: linear-gradient(135deg, var(--primary), var(--accent));
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 600;
            font-size: 0.9rem;
        }

        .user-name {
            font-weight: 600;
            font-size: 0.85rem;
            color: var(--text-primary);
        }

        .user-role {
            font-size: 0.75rem;
            color: var(--text-muted);
            text-transform: capitalize;
        }

        .menu-toggle {
            display: none;
            background: none;
            border: none;
            color: var(--text-primary);
            font-size: 1.5rem;
            cursor: pointer;
        }

        /* Main Container */
        .main-container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 2rem;
            flex: 1;
            width: 100%;
        }

        /* Page Header */
        .page-header { margin-bottom: 2rem; }

        .breadcrumb {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 0.75rem;
            font-size: 0.85rem;
            color: var(--text-muted);
        }

        .breadcrumb a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 500;
        }

        .welcome-section {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .welcome-text h1 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--text-primary);
            letter-spacing: -0.5px;
        }

        .welcome-text p { color: var(--text-muted); font-size: 0.95rem; }

        /* Filter Bar */
        .filter-bar {
            background: var(--bg-secondary);
            padding: 1.5rem;
            border-radius: var(--radius-xl);
            margin-bottom: 2rem;
            border: 1px solid var(--border-light);
            display: flex;
            gap: 1rem;
            flex-wrap: wrap;
            align-items: center;
            box-shadow: var(--shadow-sm);
        }

        .filter-input {
            padding: 0.75rem 1rem;
            border: 1.5px solid var(--border-color);
            border-radius: var(--radius-lg);
            font-size: 0.9rem;
            font-family: 'Inter', sans-serif;
            transition: var(--transition);
            flex: 1;
            min-width: 200px;
            background: var(--bg-primary);
        }

        .filter-input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(45, 106, 79, 0.1);
        }

        /* Buttons */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem 1.5rem;
            border-radius: var(--radius-lg);
            font-weight: 500;
            font-size: 0.875rem;
            border: none;
            cursor: pointer;
            transition: var(--transition);
            text-decoration: none;
            font-family: 'Inter', sans-serif;
            white-space: nowrap;
        }

        .btn-primary {
            background: var(--primary);
            color: white;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
            transform: translateY(-1px);
            box-shadow: var(--shadow-md);
        }

        .btn-danger {
            background: var(--danger);
            color: white;
        }

        .btn-danger:hover { background: #DC3545; }

        .btn-outline {
            background: transparent;
            border: 1.5px solid var(--border-color);
            color: var(--text-secondary);
        }

        .btn-outline:hover {
            border-color: var(--primary);
            color: var(--primary);
            background: var(--bg-tertiary);
        }

        .btn-sm { padding: 0.5rem 1rem; font-size: 0.8rem; }

        /* Alerts */
        .alert {
            padding: 1rem 1.25rem;
            border-radius: var(--radius-md);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            font-size: 0.9rem;
            font-weight: 500;
            border-left: 4px solid;
            animation: slideIn 0.3s ease;
        }

        @keyframes slideIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .alert-success {
            background: #D8F3DC;
            border-color: #2D6A4F;
            color: #1B4332;
        }

        .alert-error {
            background: #FFD6D6;
            border-color: #A4161A;
            color: #660708;
        }

        /* Product Grid */
        .product-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
            gap: 1.25rem;
        }

        .product-card {
            background: var(--bg-secondary);
            border: 1px solid var(--border-light);
            border-radius: var(--radius-xl);
            overflow: hidden;
            transition: var(--transition);
            display: flex;
            flex-direction: column;
        }

        .product-card:hover {
            border-color: var(--accent);
            box-shadow: var(--shadow-lg);
            transform: translateY(-4px);
        }

        .product-image {
            height: 200px;
            background: linear-gradient(135deg, var(--primary-light), var(--primary));
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 4rem;
            position: relative;
            overflow: hidden;
        }

        .product-image::after {
            content: '';
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            height: 50%;
            background: linear-gradient(to top, rgba(0,0,0,0.3), transparent);
        }

        .product-category-badge {
            position: absolute;
            top: 1rem;
            right: 1rem;
            background: rgba(255,255,255,0.95);
            padding: 0.35rem 0.75rem;
            border-radius: var(--radius-lg);
            font-size: 0.75rem;
            font-weight: 600;
            color: var(--primary);
            z-index: 1;
            backdrop-filter: blur(4px);
        }

        .product-body {
            padding: 1.5rem;
            flex: 1;
            display: flex;
            flex-direction: column;
        }

        .product-name {
            font-size: 1.15rem;
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.75rem;
        }

        .product-meta {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            margin-bottom: 1rem;
            font-size: 0.85rem;
            color: var(--text-muted);
        }

        .product-meta span {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .product-meta i {
            width: 16px;
            color: var(--primary);
        }

        .product-price {
            margin-top: auto;
            padding-top: 1rem;
            border-top: 1px solid var(--border-light);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .price-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--primary);
        }

        .price-unit {
            font-size: 0.85rem;
            color: var(--text-muted);
            font-weight: 500;
        }

        .product-actions {
            display: flex;
            gap: 0.5rem;
            margin-top: 0.75rem;
        }

        /* Section Title */
        .section-title {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin: 3rem 0 1.5rem;
            padding-bottom: 1rem;
            border-bottom: 2px solid var(--border-light);
        }

        .section-title h2 {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--text-primary);
        }

        .section-title .badge {
            background: var(--primary);
            color: white;
            padding: 0.25rem 0.75rem;
            border-radius: var(--radius-lg);
            font-size: 0.8rem;
            font-weight: 600;
        }

        /* Modal */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            backdrop-filter: blur(4px);
            z-index: 2000;
            align-items: center;
            justify-content: center;
        }

        .modal-content {
            background: var(--bg-secondary);
            border-radius: var(--radius-2xl);
            max-width: 560px;
            width: 90%;
            max-height: 85vh;
            overflow-y: auto;
            animation: scaleIn 0.3s ease;
            box-shadow: var(--shadow-xl);
        }

        @keyframes scaleIn {
            from { opacity: 0; transform: scale(0.95) translateY(20px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }

        .modal-header {
            padding: 1.5rem 1.5rem 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .modal-body { padding: 1.5rem; }

        .modal-close {
            background: none;
            border: none;
            font-size: 1.5rem;
            color: var(--text-muted);
            cursor: pointer;
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: var(--transition);
        }

        .modal-close:hover { background: var(--bg-tertiary); color: var(--text-primary); }

        /* Form */
        .form-group { margin-bottom: 1.25rem; }

        .form-label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 500;
            color: var(--text-primary);
            font-size: 0.875rem;
        }

        .form-input, .form-select, .form-textarea {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1.5px solid var(--border-color);
            border-radius: var(--radius-md);
            font-size: 0.9rem;
            font-family: 'Inter', sans-serif;
            transition: var(--transition);
            background: var(--bg-secondary);
            color: var(--text-primary);
        }

        .form-input:focus, .form-select:focus, .form-textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(45, 106, 79, 0.1);
        }

        .form-textarea { resize: vertical; min-height: 100px; }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 3rem 1.5rem;
            color: var(--text-muted);
        }

        .empty-state i {
            font-size: 4rem;
            margin-bottom: 1rem;
            opacity: 0.3;
        }

        .empty-state h3 {
            font-size: 1.2rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: var(--text-secondary);
        }

        /* Footer */
        .footer {
            background: var(--text-primary);
            color: var(--text-light);
            margin-top: auto;
        }

        .footer-content {
            max-width: 1400px;
            margin: 0 auto;
            padding: 2rem 2rem 1.5rem;
        }

        .footer-bottom {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            font-size: 0.85rem;
        }

        .footer-bottom a {
            color: var(--text-light);
            text-decoration: none;
            transition: var(--transition);
        }

        .footer-bottom a:hover { color: var(--accent); }

        /* Responsive */
        @media (max-width: 768px) {
            .main-container { padding: 1rem; }
            
            .nav-links {
                display: none;
                position: absolute;
                top: 72px;
                left: 0;
                right: 0;
                background: var(--bg-secondary);
                border-bottom: 1px solid var(--border-light);
                padding: 1rem;
                flex-direction: column;
                box-shadow: var(--shadow-lg);
            }

            .nav-links.show { display: flex; }
            .menu-toggle { display: block; }

            .product-grid { grid-template-columns: 1fr; }
            .form-row { grid-template-columns: 1fr; }
            .filter-bar { flex-direction: column; }
        }
    </style>
</head>
<body>

<!-- Navigation -->
<nav class="navbar">
    <div class="nav-container">
        <a href="dashboard.php" class="logo">
            <div class="logo-icon"><i class="fas fa-seedling"></i></div>
            <div class="logo-text">Smart<span>Farm</span></div>
        </a>
        
        <div class="nav-links" id="navLinks">
            <a href="dashboard.php" class="nav-link"><i class="fas fa-th-large"></i> Dashboard</a>
            <a href="marketplace.php" class="nav-link active"><i class="fas fa-store"></i> Marketplace</a>
            <a href="advice.php" class="nav-link"><i class="fas fa-lightbulb"></i> Advisory</a>
            <a href="profile.php" class="nav-link"><i class="fas fa-user"></i> Profile</a>
            <a href="logout.php" class="nav-link"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
        
        <div class="user-menu">
            <div class="user-avatar"><?php echo strtoupper(substr($user['name'], 0, 1)); ?></div>
            <div>
                <div class="user-name"><?php echo htmlspecialchars($user['name']); ?></div>
                <div class="user-role"><?php echo ucfirst($user['role']); ?></div>
            </div>
        </div>
        
        <button class="menu-toggle" onclick="toggleMenu()"><i class="fas fa-bars"></i></button>
    </div>
</nav>

<!-- Main Content -->
<div class="main-container">
    <!-- Page Header -->
    <div class="page-header">
        <div class="breadcrumb">
            <a href="dashboard.php"><i class="fas fa-home"></i> Home</a>
            <i class="fas fa-chevron-right"></i>
            <span>Marketplace</span>
        </div>
        <div class="welcome-section">
            <div class="welcome-text">
                <h1><i class="fas fa-store" style="color: var(--primary); margin-right: 0.5rem;"></i>Marketplace</h1>
                <p>Buy and sell farm products directly with other farmers</p>
            </div>
            <button class="btn btn-primary" onclick="showAddProductModal()">
                <i class="fas fa-plus"></i> List Your Product
            </button>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>
    
    <?php if ($error): ?>
        <div class="alert alert-error">
            <i class="fas fa-exclamation-circle"></i>
            <?php echo htmlspecialchars($error); ?>
        </div>
    <?php endif; ?>

    <!-- Filter Bar -->
    <div class="filter-bar">
        <select id="categoryFilter" class="filter-input" onchange="filterProducts()" style="max-width: 250px;">
            <option value="all" <?php echo $category == 'all' ? 'selected' : ''; ?>>All Categories</option>
            <option value="crops" <?php echo $category == 'crops' ? 'selected' : ''; ?>>🌾 Crops</option>
            <option value="livestock" <?php echo $category == 'livestock' ? 'selected' : ''; ?>>🐄 Livestock</option>
            <option value="inputs" <?php echo $category == 'inputs' ? 'selected' : ''; ?>>🧪 Farm Inputs</option>
            <option value="equipment" <?php echo $category == 'equipment' ? 'selected' : ''; ?>>🚜 Equipment</option>
        </select>
        <input type="text" id="searchInput" class="filter-input" placeholder="Search products..." value="<?php echo htmlspecialchars($search); ?>" onkeyup="filterProducts()">
        <button class="btn btn-outline" onclick="filterProducts()">
            <i class="fas fa-search"></i> Search
        </button>
    </div>

    <!-- Products Grid -->
    <div id="productsGrid" class="product-grid">
        <?php if (empty($products)): ?>
            <div class="empty-state" style="grid-column: 1 / -1;">
                <i class="fas fa-store-slash"></i>
                <h3>No Products Found</h3>
                <p>Be the first to list a product or try different search terms.</p>
                <button class="btn btn-primary" onclick="showAddProductModal()" style="margin-top: 1rem;">
                    <i class="fas fa-plus"></i> List Your Product
                </button>
            </div>
        <?php else: ?>
            <?php foreach ($products as $product): ?>
                <div class="product-card">
                    <div class="product-image">
                        <?php echo getProductEmoji($product['category']); ?>
                        <span class="product-category-badge"><?php echo ucfirst($product['category']); ?></span>
                    </div>
                    <div class="product-body">
                        <h3 class="product-name"><?php echo htmlspecialchars($product['name']); ?></h3>
                        <div class="product-meta">
                            <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($product['seller_name']); ?></span>
                            <span><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($product['location']); ?></span>
                            <span><i class="fas fa-boxes"></i> <?php echo $product['quantity']; ?> <?php echo $product['unit']; ?> available</span>
                        </div>
                        <?php if (!empty($product['description'])): ?>
                            <p style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 0.5rem;">
                                <?php echo htmlspecialchars(substr($product['description'], 0, 100)); ?>...
                            </p>
                        <?php endif; ?>
                        <div class="product-price">
                            <div>
                                <div class="price-value">KES <?php echo number_format($product['price'], 0); ?></div>
                                <div class="price-unit">per <?php echo $product['unit']; ?></div>
                            </div>
                        </div>
                        <div class="product-actions">
                            <button class="btn btn-primary btn-sm" style="flex: 1;" onclick="contactSeller('<?php echo htmlspecialchars($product['seller_name']); ?>', '<?php echo htmlspecialchars($product['seller_phone']); ?>')">
                                <i class="fas fa-phone"></i> Contact
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- My Products -->
    <?php if (!empty($myProducts)): ?>
        <div class="section-title">
            <h2><i class="fas fa-box"></i> Your Listings</h2>
            <span class="badge"><?php echo count($myProducts); ?> items</span>
        </div>
        <div class="product-grid">
            <?php foreach ($myProducts as $product): ?>
                <div class="product-card">
                    <div class="product-image">
                        <?php echo getProductEmoji($product['category']); ?>
                        <span class="product-category-badge"><?php echo $product['is_available'] ? 'Available' : 'Sold Out'; ?></span>
                    </div>
                    <div class="product-body">
                        <h3 class="product-name"><?php echo htmlspecialchars($product['name']); ?></h3>
                        <div class="product-meta">
                            <span><i class="fas fa-boxes"></i> <?php echo $product['quantity']; ?> <?php echo $product['unit']; ?></span>
                        </div>
                        <div class="product-price">
                            <div class="price-value">KES <?php echo number_format($product['price'], 0); ?></div>
                        </div>
                        <div class="product-actions">
                            <button class="btn btn-danger btn-sm" style="flex: 1;" onclick="deleteProduct(<?php echo $product['id']; ?>)">
                                <i class="fas fa-trash"></i> Remove
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Footer -->
<footer class="footer">
    <div class="footer-content">
        <div class="footer-bottom">
            <div>&copy; <?php echo date('Y'); ?> SmartFarm Technologies. All rights reserved.</div>
            <div>
                <a href="#">Privacy Policy</a> · 
                <a href="#">Terms of Service</a> · 
                <a href="#">Contact</a>
            </div>
        </div>
    </div>
</footer>

<!-- Add Product Modal -->
<div id="addProductModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 style="font-size: 1.3rem; font-weight: 600;">
                <i class="fas fa-plus-circle" style="color: var(--primary);"></i> List New Product
            </h2>
            <button class="modal-close" onclick="closeModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_product">
                
                <div class="form-group">
                    <label class="form-label">Product Name *</label>
                    <input type="text" name="name" class="form-input" placeholder="e.g., Fresh Tomatoes" required>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Category *</label>
                        <select name="category" class="form-select" required>
                            <option value="">Select category</option>
                            <option value="crops">🌾 Crops</option>
                            <option value="livestock">🐄 Livestock</option>
                            <option value="inputs">🧪 Farm Inputs</option>
                            <option value="equipment">🚜 Equipment</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Unit *</label>
                        <input type="text" name="unit" class="form-input" placeholder="kg / bag / piece" required>
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Price (KES) *</label>
                        <input type="number" name="price" class="form-input" step="0.01" placeholder="0.00" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Quantity *</label>
                        <input type="number" name="quantity" class="form-input" step="0.01" placeholder="0" required>
                    </div>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Description</label>
                    <textarea name="description" class="form-textarea" rows="3" placeholder="Describe your product..."></textarea>
                </div>
                
                <div style="display: flex; gap: 0.75rem; justify-content: flex-end; margin-top: 1.5rem;">
                    <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> List Product</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    function toggleMenu() {
        document.getElementById('navLinks').classList.toggle('show');
    }
    
    function filterProducts() {
        const category = document.getElementById('categoryFilter').value;
        const search = document.getElementById('searchInput').value;
        window.location.href = `?category=${category}&search=${encodeURIComponent(search)}`;
    }
    
    function showAddProductModal() {
        document.getElementById('addProductModal').style.display = 'flex';
    }
    
    function closeModal() {
        document.getElementById('addProductModal').style.display = 'none';
    }
    
    function contactSeller(name, phone) {
        alert(`📞 Contact ${name}\nPhone: ${phone}`);
    }
    
    function deleteProduct(id) {
        if (confirm('Are you sure you want to remove this product?')) {
            window.location.href = `?delete=${id}`;
        }
    }
    
    window.onclick = function(event) {
        const modal = document.getElementById('addProductModal');
        if (event.target === modal) closeModal();
    }
    
    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') closeModal();
    });
    
    document.addEventListener('click', function(event) {
        const navLinks = document.getElementById('navLinks');
        const menuToggle = document.querySelector('.menu-toggle');
        if (navLinks.classList.contains('show') && !navLinks.contains(event.target) && !menuToggle.contains(event.target)) {
            navLinks.classList.remove('show');
        }
    });
</script>
</body>
</html>

<?php
function getProductEmoji($category) {
    $emojis = [
        'crops' => '🌾',
        'livestock' => '🐄',
        'inputs' => '🧪',
        'equipment' => '🚜'
    ];
    return $emojis[$category] ?? '📦';
}
?>