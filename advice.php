<?php
session_start();
require_once 'db.php';
requireLogin();

$user = getCurrentUser();
$category = $_GET['category'] ?? 'all';
$search = $_GET['search'] ?? '';

// Build query
$sql = "SELECT a.*, u.name as author_name FROM articles a JOIN users u ON a.author_id = u.id WHERE a.is_published = 1";
$params = [];

if ($category !== 'all') {
    $sql .= " AND a.category = ?";
    $params[] = $category;
}

if (!empty($search)) {
    $sql .= " AND (a.title LIKE ? OR a.content LIKE ? OR a.excerpt LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$sql .= " ORDER BY a.published_at DESC";
$articles = db_get_rows($sql, $params);

// Get featured article
$featured = db_get_row("SELECT a.*, u.name as author_name FROM articles a JOIN users u ON a.author_id = u.id WHERE a.is_published = 1 ORDER BY a.views_count DESC LIMIT 1");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Advisory Hub - SmartFarm</title>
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

        .welcome-text h1 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--text-primary);
            letter-spacing: -0.5px;
        }

        .welcome-text p { color: var(--text-muted); font-size: 0.95rem; }

        /* Featured Article */
        .featured-card {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            padding: 3rem;
            border-radius: var(--radius-2xl);
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
            box-shadow: var(--shadow-lg);
        }

        .featured-card::before {
            content: '📖';
            font-size: 200px;
            position: absolute;
            right: -20px;
            bottom: -60px;
            opacity: 0.1;
            pointer-events: none;
        }

        .featured-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            background: rgba(255,255,255,0.2);
            padding: 0.4rem 1rem;
            border-radius: var(--radius-lg);
            font-size: 0.85rem;
            font-weight: 500;
            margin-bottom: 1rem;
            backdrop-filter: blur(4px);
        }

        .featured-card h2 {
            font-size: 2rem;
            font-weight: 700;
            margin-bottom: 0.75rem;
            position: relative;
        }

        .featured-card p {
            font-size: 1rem;
            opacity: 0.9;
            margin-bottom: 1.5rem;
            max-width: 600px;
            position: relative;
        }

        .featured-meta {
            display: flex;
            gap: 1.5rem;
            font-size: 0.85rem;
            opacity: 0.8;
            margin-bottom: 1.5rem;
            position: relative;
        }

        .featured-meta span {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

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
            background: white;
            color: var(--primary);
        }

        .btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-md);
        }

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

        .btn-submit {
            background: var(--primary);
            color: white;
        }

        .btn-submit:hover {
            background: var(--primary-dark);
        }

        /* Article Grid */
        .article-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
            gap: 1.5rem;
        }

        .article-card {
            background: var(--bg-secondary);
            border: 1px solid var(--border-light);
            border-radius: var(--radius-xl);
            overflow: hidden;
            transition: var(--transition);
            cursor: pointer;
            display: flex;
            flex-direction: column;
        }

        .article-card:hover {
            border-color: var(--accent);
            box-shadow: var(--shadow-lg);
            transform: translateY(-4px);
        }

        .article-image {
            height: 180px;
            background: linear-gradient(135deg, var(--primary-light), var(--primary));
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 3rem;
            color: white;
            position: relative;
        }

        .article-category {
            position: absolute;
            top: 1rem;
            left: 1rem;
            background: rgba(255,255,255,0.95);
            padding: 0.35rem 0.75rem;
            border-radius: var(--radius-lg);
            font-size: 0.75rem;
            font-weight: 600;
            color: var(--primary);
        }

        .article-body {
            padding: 1.5rem;
            flex: 1;
            display: flex;
            flex-direction: column;
        }

        .article-title {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.75rem;
            line-height: 1.4;
        }

        .article-excerpt {
            font-size: 0.9rem;
            color: var(--text-muted);
            margin-bottom: 1rem;
            flex: 1;
            line-height: 1.6;
        }

        .article-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 0.8rem;
            color: var(--text-light);
            padding-top: 1rem;
            border-top: 1px solid var(--border-light);
        }

        .article-meta span {
            display: flex;
            align-items: center;
            gap: 0.35rem;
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
            max-width: 700px;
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
            align-items: flex-start;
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

        .article-content {
            line-height: 1.8;
            font-size: 0.95rem;
            color: var(--text-primary);
        }

        .article-content h2,
        .article-content h3 {
            margin: 1.5rem 0 0.75rem;
            color: var(--primary);
        }

        .question-section {
            margin-top: 2rem;
            padding-top: 2rem;
            border-top: 2px solid var(--border-light);
        }

        .question-section h4 {
            font-size: 1.1rem;
            font-weight: 600;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .form-textarea {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 1.5px solid var(--border-color);
            border-radius: var(--radius-md);
            font-size: 0.9rem;
            font-family: 'Inter', sans-serif;
            transition: var(--transition);
            resize: vertical;
            min-height: 100px;
            background: var(--bg-primary);
        }

        .form-textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(45, 106, 79, 0.1);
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

            .article-grid { grid-template-columns: 1fr; }
            .featured-card { padding: 2rem; }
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
            <a href="marketplace.php" class="nav-link"><i class="fas fa-store"></i> Marketplace</a>
            <a href="advice.php" class="nav-link active"><i class="fas fa-lightbulb"></i> Advisory</a>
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
            <span>Advisory Hub</span>
        </div>
        <div class="welcome-text">
            <h1><i class="fas fa-lightbulb" style="color: var(--warning); margin-right: 0.5rem;"></i>Advisory Hub</h1>
            <p>Expert farming advice and agricultural knowledge</p>
        </div>
    </div>

    <!-- Featured Article -->
    <?php if ($featured): ?>
    <div class="featured-card">
        <div class="featured-badge">
            <i class="fas fa-star"></i> Featured Article
        </div>
        <h2><?php echo htmlspecialchars($featured['title']); ?></h2>
        <p><?php echo htmlspecialchars(substr($featured['excerpt'], 0, 250)); ?>...</p>
        <div class="featured-meta">
            <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($featured['author_name']); ?></span>
            <span><i class="fas fa-calendar"></i> <?php echo date('M d, Y', strtotime($featured['published_at'])); ?></span>
            <span><i class="fas fa-eye"></i> <?php echo $featured['views_count']; ?> views</span>
        </div>
        <button class="btn btn-primary" onclick="viewArticle(<?php echo $featured['id']; ?>, '<?php echo htmlspecialchars($featured['title']); ?>', `<?php echo htmlspecialchars($featured['content']); ?>`)">
            <i class="fas fa-book-open"></i> Read Full Article
        </button>
    </div>
    <?php endif; ?>

    <!-- Filter Bar -->
    <div class="filter-bar">
        <select id="categoryFilter" class="filter-input" onchange="filterArticles()" style="max-width: 250px;">
            <option value="all" <?php echo $category == 'all' ? 'selected' : ''; ?>>All Topics</option>
            <option value="crops" <?php echo $category == 'crops' ? 'selected' : ''; ?>>🌾 Crop Farming</option>
            <option value="livestock" <?php echo $category == 'livestock' ? 'selected' : ''; ?>>🐄 Livestock</option>
            <option value="organic" <?php echo $category == 'organic' ? 'selected' : ''; ?>>🌱 Organic Farming</option>
            <option value="pest" <?php echo $category == 'pest' ? 'selected' : ''; ?>>🐛 Pest Control</option>
            <option value="soil" <?php echo $category == 'soil' ? 'selected' : ''; ?>>🪴 Soil Health</option>
            <option value="general" <?php echo $category == 'general' ? 'selected' : ''; ?>>📚 General</option>
        </select>
        <input type="text" id="searchInput" class="filter-input" placeholder="Search articles..." value="<?php echo htmlspecialchars($search); ?>" onkeyup="filterArticles()">
        <button class="btn btn-outline" onclick="filterArticles()">
            <i class="fas fa-search"></i> Search
        </button>
    </div>

    <!-- Articles Grid -->
    <div class="article-grid">
        <?php if (empty($articles)): ?>
            <div class="empty-state" style="grid-column: 1 / -1;">
                <i class="fas fa-newspaper"></i>
                <h3>No Articles Found</h3>
                <p>Check back later for new content or try different search terms.</p>
            </div>
        <?php else: ?>
            <?php foreach ($articles as $article): ?>
                <div class="article-card" onclick="viewArticle(<?php echo $article['id']; ?>, '<?php echo htmlspecialchars($article['title']); ?>', `<?php echo htmlspecialchars($article['content']); ?>`)">
                    <div class="article-image">
                        <?php echo getCategoryIcon($article['category']); ?>
                        <span class="article-category"><?php echo ucfirst($article['category']); ?></span>
                    </div>
                    <div class="article-body">
                        <h3 class="article-title"><?php echo htmlspecialchars($article['title']); ?></h3>
                        <p class="article-excerpt"><?php echo htmlspecialchars(substr($article['excerpt'], 0, 150)); ?>...</p>
                        <div class="article-meta">
                            <span><i class="fas fa-calendar"></i> <?php echo date('M d, Y', strtotime($article['published_at'])); ?></span>
                            <span><i class="fas fa-eye"></i> <?php echo $article['views_count']; ?> views</span>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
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

<!-- Article Modal -->
<div id="articleModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 id="articleTitle" style="font-size: 1.5rem; font-weight: 700;"></h2>
            <button class="modal-close" onclick="closeModal()"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-body">
            <div id="articleContent" class="article-content"></div>
            <div class="question-section">
                <h4><i class="fas fa-question-circle" style="color: var(--primary);"></i> Have a question about this article?</h4>
                <textarea id="questionText" class="form-textarea" rows="3" placeholder="Type your question here..."></textarea>
                <button class="btn btn-submit" style="margin-top: 1rem;" onclick="askQuestion()">
                    <i class="fas fa-paper-plane"></i> Submit Question
                </button>
            </div>
        </div>
    </div>
</div>

<script>
    let currentArticleId = null;
    
    function toggleMenu() {
        document.getElementById('navLinks').classList.toggle('show');
    }
    
    function filterArticles() {
        const category = document.getElementById('categoryFilter').value;
        const search = document.getElementById('searchInput').value;
        window.location.href = `?category=${category}&search=${encodeURIComponent(search)}`;
    }
    
    function viewArticle(id, title, content) {
        currentArticleId = id;
        document.getElementById('articleTitle').textContent = title;
        document.getElementById('articleContent').innerHTML = content;
        document.getElementById('articleModal').style.display = 'flex';
    }
    
    function closeModal() {
        document.getElementById('articleModal').style.display = 'none';
        document.getElementById('questionText').value = '';
    }
    
    function askQuestion() {
        const question = document.getElementById('questionText').value;
        if (question.trim() === '') {
            alert('Please enter your question');
            return;
        }
        alert('✓ Question submitted! Our experts will respond within 24 hours.');
        document.getElementById('questionText').value = '';
        closeModal();
    }
    
    window.onclick = function(event) {
        const modal = document.getElementById('articleModal');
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
function getCategoryIcon($category) {
    $icons = [
        'crops' => '🌾',
        'livestock' => '🐄',
        'organic' => '🌱',
        'pest' => '🐛',
        'soil' => '🪴',
        'general' => '📚'
    ];
    return $icons[$category] ?? '📖';
}
?>