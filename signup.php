<?php
session_start();
require_once 'db.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name     = trim($_POST['name'] ?? '');
    $email    = strtolower(trim($_POST['email'] ?? ''));
    $phone    = preg_replace('/\D/', '', $_POST['phone'] ?? '');
    $location = isset($_POST['location']) ? trim($_POST['location']) : null;
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    
    // The intended role they clicked (for the admin to review later)
    $intended_role = $_POST['role'] ?? '';
    
    // FORCE the actual role to 'customer' so they can log in immediately
    $role = 'customer'; 

    // Map farmer category to valid values
    $farmer_category_raw = $_POST['farmer_category'] ?? null;
    $farmer_category = null;

    $category_mapping = [
        'staple' => 'staple', 'horticulture' => 'horticulture',
        'livestock' => 'livestock', 'speciality' => 'speciality',
        'mixed' => 'mixed', 'pastoralist' => 'pastoralist',
        'organic' => 'organic'
    ];

    if ($farmer_category_raw && isset($category_mapping[$farmer_category_raw])) {
        $farmer_category = $category_mapping[$farmer_category_raw];
    }

    // Validation
    if (empty($name) || empty($email) || empty($phone) || empty($password)) {
        $error = "Please fill all required fields";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address";
    } elseif (!preg_match('/^[0-9]{9,15}$/', $phone)) {
        $error = "Please enter a valid phone number (digits only, 9-15 digits)";
    } elseif (strlen($password) < 6) {
        $error = "Password must be at least 6 characters";
    } elseif ($password !== $confirm_password) {
        $error = "Passwords do not match";
    } elseif (empty($intended_role)) {
        $error = "Please select the role you want to apply for";
    } elseif (empty($location)) {
        // COUNTY IS NOW MANDATORY FOR EVERYONE
        $error = "Please select your county/location";
    } else {

        // Duplicate checks
        $emailTaken = db_get_value("SELECT COUNT(*) FROM users WHERE email = ?", [$email]);
        $phoneTaken = db_get_value("SELECT COUNT(*) FROM users WHERE phone = ?", [$phone]);

        if ($emailTaken) {
            $error = "Email already registered. Please login instead.";
        } elseif ($phoneTaken) {
            $error = "Phone number already registered. Please login instead.";
        } else {

            // Create user
            $user_id = 'USR' . date('Y') . rand(10000, 99999);
            $password_hash = password_hash($password, PASSWORD_DEFAULT);

            try {
                $result = db_insert('users', [
                    'user_id'         => $user_id,
                    'name'            => $name,
                    'email'           => $email,
                    'phone'           => $phone,
                    'location'        => $location,
                    'county'          => $location, // Save county for Geo-Fencing
                    'password_hash'   => $password_hash,
                    'role'            => $role, // Always 'customer'
                    'intended_role'   => $intended_role, // What they actually want to be
                    'farmer_category' => $farmer_category,
                    'is_verified'     => 0,
                    'is_active'       => 1,
                    'is_banned'       => 0,
                    'created_at'      => date('Y-m-d H:i:s')
                ]);

                if ($result) {
                    $success = "Account created successfully! You can now <a href='login.php'>login here</a>. An admin will review your account shortly to assign your full role.";
                    $_POST = [];
                } else {
                    $error = "Registration failed. Please try again.";
                }
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $error = "That email or phone number is already registered.";
                } else {
                    $error = "Registration failed. Please try again.";
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign Up - SmartFarmer</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
        }
        .container {
            max-width: 550px;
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
        label { display: block; margin-bottom: 8px; font-weight: 600; color: #333; }
        input, select, textarea {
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
            width: 100%;
            padding: 14px;
            background: #2e7d32;
            color: white;
            border: none;
            border-radius: 8px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.3s;
        }
        button:hover { background: #1b5e20; }
        .error {
            background: #f8d7da;
            color: #721c24;
            padding: 12px;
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
        .link { text-align: center; margin-top: 20px; }
        a { color: #2e7d32; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .farmer-category { display: none; }
        .info-text {
            font-size: 12px;
            color: #666;
            margin-top: 5px;
        }
        .role-card {
            background: #f8f9fa;
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 10px;
            cursor: pointer;
            transition: all 0.3s;
        }
        .role-card:hover {
            border-color: #2e7d32;
            background: #f0fdf4;
        }
        .role-card.selected {
            border-color: #2e7d32;
            background: #e8f5e9;
        }
        .role-card h4 { color: #2e7d32; margin-bottom: 5px; }
        .role-card p { color: #666; font-size: 12px; }
        .role-radio { display: none; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🚜 SmartFarmer</h1>
            <p>Create Your Account</p>
        </div>
        <div class="content">
            <?php if ($error): ?>
                <div class="error">❌ <?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="success">✅ <?php echo $success; ?></div>
            <?php endif; ?>

            <form method="POST" id="signupForm">
                <div class="form-group">
                    <label>Full Name *</label>
                    <input type="text" name="name" value="<?php echo htmlspecialchars($_POST['name'] ?? ''); ?>" required>
                </div>

                <div class="form-group">
                    <label>Email Address *</label>
                    <input type="email" name="email" value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" required>
                </div>

                <div class="form-group">
                    <label>Phone Number *</label>
                    <input type="tel" name="phone" value="<?php echo htmlspecialchars($_POST['phone'] ?? ''); ?>" required placeholder="0712345678">
                    <div class="info-text">Format: 0712345678</div>
                </div>

                <!-- Role Selection -->
                <div class="form-group">
                    <label>What do you want to do? *</label>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px;">
                        <div class="role-card" onclick="selectRole('farmer')" id="role-farmer">
                            <input type="radio" name="role" value="farmer" id="radio-farmer" class="role-radio">
                            <h4>🌾 Farmer</h4>
                            <p>Sell your produce</p>
                        </div>
                        <div class="role-card" onclick="selectRole('buyer')" id="role-buyer">
                            <input type="radio" name="role" value="buyer" id="radio-buyer" class="role-radio">
                            <h4>🛒 Buyer</h4>
                            <p>Buy fresh produce</p>
                        </div>
                        <div class="role-card" onclick="selectRole('driver')" id="role-driver">
                            <input type="radio" name="role" value="driver" id="radio-driver" class="role-radio">
                            <h4>🚚 Driver</h4>
                            <p>Transport services</p>
                        </div>
                        <div class="role-card" onclick="selectRole('input_seller')" id="role-input_seller">
                            <input type="radio" name="role" value="input_seller" id="radio-input_seller" class="role-radio">
                            <h4>🏪 Input Seller</h4>
                            <p>Sell farm inputs</p>
                        </div>
                        <div class="role-card" onclick="selectRole('specialist')" id="role-specialist">
                            <input type="radio" name="role" value="specialist" id="radio-specialist" class="role-radio">
                            <h4>👨‍🔬 Specialist</h4>
                            <p>Share expert advice</p>
                        </div>
                    </div>
                </div>

                <!-- Location Field (NOW ALWAYS VISIBLE) -->
                <div class="form-group" id="locationField">
                    <label>County/Location *</label>
                    <select name="location" id="location" required>
                        <option value="">Select County</option>
                        <option value="Nairobi">Nairobi</option>
                        <option value="Kiambu">Kiambu</option>
                        <option value="Nakuru">Nakuru</option>
                        <option value="Kisumu">Kisumu</option>
                        <option value="Mombasa">Mombasa</option>
                        <option value="Uasin Gishu">Uasin Gishu</option>
                        <option value="Machakos">Machakos</option>
                        <option value="Kirinyaga">Kirinyaga</option>
                        <option value="Meru">Meru</option>
                        <option value="Kakamega">Kakamega</option>
                        <!-- Add the rest of your 47 counties here -->
                    </select>
                    <div class="info-text" id="locationHelp">Select your primary farming/business location. Your local County Admin will handle your account.</div>
                </div>

                <!-- Farmer Category -->
                <div class="form-group farmer-category" id="farmerCategoryDiv">
                    <label>🌾 Farmer Category</label>
                    <select name="farmer_category" id="farmer_category">
                        <option value="">Select Category</option>
                        <option value="staple">🌽 Staple Crop Farmer (Maize, Rice, Wheat)</option>
                        <option value="horticulture">🍅 Horticultural Farmer (Fruits, Vegetables)</option>
                        <option value="livestock">🐄 Livestock Farmer (Dairy, Poultry, Pigs)</option>
                        <option value="speciality">☕ Speciality Crop Farmer (Coffee, Tea, Avocado)</option>
                        <option value="mixed">🌾 Mixed Farmer</option>
                        <option value="pastoralist">🐪 Pastoralist</option>
                        <option value="organic">🌱 Organic Farmer</option>
                    </select>
                    <div class="info-text">Select your primary farming activity</div>
                </div>

                <div class="form-group">
    <label>Password *</label>
    <div style="position:relative;">
        <input type="password" name="password" id="password" required minlength="6" style="padding-right: 40px;">
        <button type="button" onclick="togglePassword('password', 'toggleIcon1')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:#666; font-size:1.1rem;">
            <i class="fas fa-eye" id="toggleIcon1"></i>
        </button>
    </div>
    <div class="info-text">Minimum 6 characters</div>
</div>

                <div class="form-group">
    <label>Confirm Password *</label>
    <div style="position:relative;">
        <input type="password" name="confirm_password" id="confirm_password" required style="padding-right: 40px;">
        <button type="button" onclick="togglePassword('confirm_password', 'toggleIcon2')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:#666; font-size:1.1rem;">
            <i class="fas fa-eye" id="toggleIcon2"></i>
        </button>
    </div>
</div>

                <button type="submit">Create Account</button>
            </form>

            <div class="link">
                Already have an account? <a href="login.php">Login</a>
            </div>
        </div>
    </div>

    <script>
        function selectRole(role) {
            document.querySelectorAll('.role-card').forEach(card => {
                card.classList.remove('selected');
            });
            document.getElementById(`role-${role}`).classList.add('selected');
            document.getElementById(`radio-${role}`).checked = true;

            const farmerCategoryDiv = document.getElementById('farmerCategoryDiv');
            const locationHelp      = document.getElementById('locationHelp');

            // Show/Hide farmer category
            if (role === 'farmer') {
                farmerCategoryDiv.style.display = 'block';
                document.getElementById('farmer_category').required = true;
            } else {
                farmerCategoryDiv.style.display = 'none';
                document.getElementById('farmer_category').required = false;
            }

            // Customize the location text based on role
            if (role === 'farmer') {
                locationHelp.innerHTML = 'Select your county where you do your farming. Your local County Admin will handle your account.';
            } else if (role === 'buyer') {
                locationHelp.innerHTML = 'Select your county for local product recommendations. Your local County Admin will handle your account.';
            } else if (role === 'driver') {
                locationHelp.innerHTML = 'Select the county you primarily operate in. Your local County Admin will handle your account.';
            } else {
                locationHelp.innerHTML = 'Select your primary location. Your local County Admin will handle your account.';
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            const selectedRole = document.querySelector('input[name="role"]:checked');
            if (selectedRole) {
                selectRole(selectedRole.value);
            }
        });
    function togglePassword(inputId, iconId) {
        const input = document.getElementById(inputId);
        const icon = document.getElementById(iconId);
        
        if (input.type === 'password') {
            input.type = 'text';
            icon.classList.remove('fa-eye');
            icon.classList.add('fa-eye-slash');
        } else {
            input.type = 'password';
            icon.classList.remove('fa-eye-slash');
            icon.classList.add('fa-eye');
        }
    }
    </script>
</body>
</html>