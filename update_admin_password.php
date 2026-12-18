<?php
require_once 'db.php';

echo "<h2>Update Admin Password</h2>";

// First, check if the admin user exists
try {
    // Check if user exists
    $user = db_get_row("SELECT id, email, name FROM users WHERE email = ?", ['lugardg60@gmail.com']);
    
    if (!$user) {
        echo "❌ Admin user not found. Let's create one.<br><br>";
        
        // Create admin user
        $desired_password = 'admin123';
        $hash = password_hash($desired_password, PASSWORD_DEFAULT);
        $user_id = 'ADM' . date('Y') . rand(1000, 9999);
        
        $result = db_insert('users', [
            'user_id' => $user_id,
            'name' => 'Administrator',
            'email' => 'lugardg60@gmail.com',
            'phone' => '0703378569',
            'password_hash' => $hash,
            'role' => 'admin',
            'is_verified' => 1,
            'is_active' => 1
        ]);
        
        if ($result) {
            echo "✅ Admin user created successfully!<br>";
            echo "Email: lugardg60@gmail.com<br>";
            echo "Password: " . $desired_password . "<br>";
            echo "<br><a href='login.php'>Go to Login →</a>";
        } else {
            echo "❌ Failed to create admin user.";
        }
    } else {
        echo "✅ Admin user found: " . $user['name'] . "<br><br>";
        
        // Update password
        $desired_password = 'admin123';  // Change this to your desired password
        $hash = password_hash($desired_password, PASSWORD_DEFAULT);
        
        $result = db_update('users', 
            ['password_hash' => $hash], 
            'email = ?', 
            'lugardg60@gmail.com'
        );
        
        if ($result) {
            echo "✅ Admin password updated successfully!<br>";
            echo "Email: lugardg60@gmail.com<br>";
            echo "Password: " . $desired_password . "<br>";
            echo "<br><a href='login.php'>Go to Login →</a>";
        } else {
            echo "❌ Failed to update password.";
        }
    }
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "<br><br>";
    echo "<strong>Troubleshooting:</strong><br>";
    echo "1. Make sure your database credentials in db.php are correct<br>";
    echo "2. Check that MySQL is running<br>";
    echo "3. Verify the database 'smartfarmer_db' exists";
}
?>