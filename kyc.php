<?php
// kyc.php — KYC Verification Submission Page

session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

require_once 'db.php';
require_once 'maintenance_gate.php';

// ============================================================
// AUTHENTICATION GUARD
// ============================================================
if (!isset($_SESSION['user']['id'])) {
    header('Location: login.php?msg=' . urlencode('Please login to access KYC verification.'));
    exit;
}

$userId = (int)$_SESSION['user']['id'];
$dbUser = db_get_row("SELECT id, name, email, phone, role, verification_status FROM users WHERE id = ? AND is_active = 1", [$userId]);

if (!$dbUser) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?msg=' . urlencode('Account not found or deactivated.'));
    exit;
}

$userName = $dbUser['name'];
$userEmail = $dbUser['email'];
$currentStatus = $dbUser['verification_status'] ?? 'unverified';

// FIX: If the status is 'pending', make sure a real request exists in the kyc_requests table.
if ($currentStatus === 'pending') {
    $hasRealRequest = db_get_row("SELECT id FROM kyc_requests WHERE user_id = ? AND status = 'pending' AND document_front_path IS NOT NULL AND document_front_path != ''", [$userId]);
    
    if (!$hasRealRequest) {
        // The user is marked pending but never uploaded anything. Reset them so they see the form.
        db_update('users', ['verification_status' => 'unverified'], 'id = ?', [$userId]);
        $currentStatus = 'unverified';
    }
}

$success = $error = '';

// ============================================================
// HANDLE FORM SUBMISSION
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF Check
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
        $error = "❌ Security validation failed. Please refresh and try again.";
    } elseif ($currentStatus === 'verified') {
        $error = "❌ Your account is already verified.";
    } elseif ($currentStatus === 'pending') {
        $error = "⏳ You already have a pending request. Please wait for admin review.";
    } else {
        $docType = $_POST['document_type'] ?? 'national_id';
        $docNumber = trim($_POST['document_number'] ?? '');
        
        $allowedTypes = ['national_id', 'passport', 'drivers_license'];
        if (!in_array($docType, $allowedTypes, true)) {
            $error = "❌ Invalid document type selected.";
        } elseif (empty($_FILES['document_front']['name'])) {
            $error = "❌ Please upload the front of your document.";
        } else {
            // Setup upload directory
            $uploadDir = __DIR__ . '/uploads/kyc/';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }

            $maxSize = 5 * 1024 * 1024; // 5MB
            $allowedMimes = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'application/pdf' => 'pdf'
            ];

            $uploadedFiles = [];
            $hasError = false;

            // Helper function to process upload
            $processUpload = function($fileKey, $prefix, $subFolder) use ($maxSize, $allowedMimes) {
                if (empty($_FILES[$fileKey]['name']) || ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    return null; // Optional file
                }
                
                $file = $_FILES[$fileKey];
                if ($file['error'] !== UPLOAD_ERR_OK) {
                    return ['error' => "Upload failed for {$prefix}. Code: " . $file['error']];
                }
                if ($file['size'] > $maxSize) {
                    return ['error' => "{$prefix} exceeds the 5MB limit."];
                }

                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($file['tmp_name']);
                if (!isset($allowedMimes[$mime])) {
                    return ['error' => "Invalid file type for {$prefix}. Use JPG, PNG, WEBP, or PDF."];
                }

                $ext = $allowedMimes[$mime];
                $filename = $prefix . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
                
                // Create the specific subfolder (front, back, or selfies)
                $uploadDir = __DIR__ . '/uploads/kyc/' . $subFolder . '/';
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0755, true);
                }

                $destPath = $uploadDir . $filename;

                if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                    return ['error' => "Could not save {$prefix}. Check folder permissions."];
                }

                // Return relative path for DB (e.g., uploads/kyc/front/front_123.jpg)
                return 'uploads/kyc/' . $subFolder . '/' . $filename;
            };

            // 1. Front Document (Required)
            $frontPath = $processUpload('document_front', 'front', 'front');
            if (is_array($frontPath) && isset($frontPath['error'])) {
                $error = "❌ " . $frontPath['error'];
                $hasError = true;
            }

            // 2. Back Document (Optional)
            $backPath = null;
            if (!$hasError) {
                $res = $processUpload('document_back', 'back', 'back');
                if (is_array($res) && isset($res['error'])) {
                    $error = "❌ " . $res['error'];
                    $hasError = true;
                } else {
                    $backPath = $res;
                }
            }

            // 3. Selfie (Optional but recommended)
            $selfiePath = null;
            if (!$hasError) {
                $res = $processUpload('selfie', 'selfie', 'selfie');
                if (is_array($res) && isset($res['error'])) {
                    $error = "❌ " . $res['error'];
                    $hasError = true;
                } else {
                    $selfiePath = $res;
                }
            }

            // Save to Database
            if (!$hasError) {
                try {
                    $requestId = 'KYC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    
                    db_insert('kyc_requests', [
                        'request_id' => $requestId,
                        'user_id' => $userId,
                        'document_type' => $docType,
                        'document_number' => $docNumber,
                        'document_front_path' => $frontPath,
                        'document_back_path' => $backPath,
                        'selfie_path' => $selfiePath,
                        'status' => 'pending',
                        'created_at' => date('Y-m-d H:i:s')
                    ]);

                    // Update user status to pending
                    db_update('users', ['verification_status' => 'pending'], 'id = ?', [$userId]);

                    // Notify Admin
                    $admins = db_get_rows("SELECT id FROM users WHERE role IN ('admin', 'super_admin') AND is_active = 1") ?: [];
                    foreach ($admins as $admin) {
                        if (function_exists('notifyUser')) {
                            notifyUser(
                                $admin['id'], 
                                'kyc_request', 
                                '🪪 New KYC Submission', 
                                "User {$userName} ({$userEmail}) has submitted their KYC documents for review."
                            );
                        }
                    }

                    $success = "✅ KYC documents submitted successfully! Your account is now pending review. We usually verify accounts within 24 hours.";
                    $currentStatus = 'pending'; // Update local state

                } catch (Exception $e) {
                    $error = "❌ Database error: Could not save your request. Please try again.";
                }
            }
        }
    }
}

// Generate CSRF Token if not exists
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KYC Verification - SmartFarm</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --p: #2D6A4F;
            --pd: #1B4332;
            --a: #52B788;
            --bg: #F8FAF9;
            --b2: #FFF;
            --t: #1B4332;
            --tm: #6B9080;
            --bl: #E8F0EC;
            --d: #EF476F;
            --w: #FFD166;
            --r: 12px;
            --rx: 20px;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', sans-serif;
            background: var(--bg);
            color: var(--t);
            line-height: 1.6;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .navbar {
            background: #fff;
            border-bottom: 1px solid var(--bl);
            padding: 0 2rem;
            height: 68px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 100;
        }
        .logo {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: var(--t);
            font-size: 1.2rem;
            font-weight: 800;
        }
        .logo-icon {
            width: 40px;
            height: 40px;
            background: linear-gradient(135deg, var(--p), var(--a));
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-size: 1.1rem;
        }
        .logo span { color: var(--p); }
        .btn-back {
            color: var(--p);
            text-decoration: none;
            font-weight: 600;
            font-size: .85rem;
            display: flex;
            align-items: center;
            gap: .5rem;
            transition: color .2s;
        }
        .btn-back:hover { color: var(--pd); }
        
        .container {
            max-width: 800px;
            margin: 2rem auto;
            padding: 0 1.5rem;
            flex: 1;
            width: 100%;
        }
        .page-header {
            text-align: center;
            margin-bottom: 2rem;
        }
        .page-header h1 {
            font-size: 1.8rem;
            color: var(--pd);
            font-weight: 800;
            margin-bottom: .5rem;
        }
        .page-header p {
            color: var(--tm);
            font-size: .95rem;
        }

        .card {
            background: #fff;
            border-radius: var(--rx);
            border: 1px solid var(--bl);
            box-shadow: 0 4px 20px rgba(0,0,0,0.03);
            overflow: hidden;
            margin-bottom: 1.5rem;
        }
        .card-header {
            padding: 1.2rem 1.5rem;
            border-bottom: 1px solid var(--bl);
            background: #F8FAF9;
            font-weight: 700;
            color: var(--pd);
            display: flex;
            align-items: center;
            gap: .6rem;
        }
        .card-body { padding: 1.5rem; }

        /* Status Banners */
        .status-banner {
            padding: 1.5rem;
            border-radius: var(--r);
            margin-bottom: 2rem;
            text-align: center;
        }
        .status-verified { background: #ECFDF5; border: 1px solid #A7F3D0; color: #065F46; }
        .status-pending { background: #FFFBEB; border: 1px solid #FDE68A; color: #92400E; }
        .status-rejected { background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B; }
        .status-icon { font-size: 3rem; margin-bottom: 1rem; display: block; }
        .status-banner h2 { font-size: 1.3rem; margin-bottom: .5rem; font-weight: 800; }
        .status-banner p { font-size: .9rem; opacity: .9; }

        /* Forms */
        .form-group { margin-bottom: 1.2rem; }
        .form-group label {
            display: block;
            font-size: .85rem;
            font-weight: 600;
            color: var(--tm);
            margin-bottom: .4rem;
        }
        .form-group input[type="text"],
        .form-group select {
            width: 100%;
            padding: .7rem 1rem;
            border: 1.5px solid var(--bl);
            border-radius: 10px;
            font-family: 'Inter', sans-serif;
            font-size: .9rem;
            background: #fff;
            transition: all .2s;
        }
        .form-group input:focus,
        .form-group select:focus {
            outline: none;
            border-color: var(--p);
            box-shadow: 0 0 0 3px rgba(45,106,79,.1);
        }
        
        .file-upload-box {
            border: 2px dashed var(--bl);
            border-radius: 12px;
            padding: 1.5rem;
            text-align: center;
            cursor: pointer;
            transition: all .2s;
            background: #FAFCFB;
            position: relative;
        }
        .file-upload-box:hover {
            border-color: var(--a);
            background: #F0F7F4;
        }
        .file-upload-box input[type="file"] {
            position: absolute;
            top: 0; left: 0; width: 100%; height: 100%;
            opacity: 0;
            cursor: pointer;
        }
        .file-upload-box i { font-size: 2rem; color: var(--a); margin-bottom: .5rem; display: block; }
        .file-upload-box span { font-size: .9rem; font-weight: 600; color: var(--p); }
        .file-upload-box small { display: block; font-size: .75rem; color: var(--tm); margin-top: .3rem; }

        .alert {
            padding: 1rem 1.2rem;
            border-radius: 10px;
            margin-bottom: 1.5rem;
            font-size: .9rem;
            font-weight: 500;
        }
        .alert-error { background: #FEF2F2; border-left: 4px solid #EF4444; color: #991B1B; }
        .alert-success { background: #ECFDF5; border-left: 4px solid #10B981; color: #065F46; }

        .btn-submit {
            width: 100%;
            padding: 1rem;
            background: var(--p);
            color: #fff;
            border: none;
            border-radius: 12px;
            font-weight: 700;
            font-size: 1rem;
            cursor: pointer;
            transition: background .2s;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: .5rem;
        }
        .btn-submit:hover { background: var(--pd); }
        .btn-submit:disabled { background: #9CA3AF; cursor: not-allowed; }

        .tips-box {
            background: #F0F7F4;
            border-left: 4px solid var(--a);
            padding: 1rem 1.2rem;
            border-radius: 0 10px 10px 0;
            font-size: .85rem;
            color: var(--pd);
            margin-bottom: 2rem;
        }
        .tips-box ul { margin-top: .5rem; margin-left: 1.2rem; }
        .tips-box li { margin-bottom: .3rem; }

        .preview-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(100px, 1fr));
            gap: .8rem;
            margin-top: .8rem;
        }
        .preview-item {
            position: relative;
            aspect-ratio: 1;
            border-radius: 10px;
            overflow: hidden;
            border: 1px solid var(--bl);
            background: #F0F4F2;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .preview-item img { width: 100%; height: 100%; object-fit: cover; }
        .preview-item i { font-size: 1.5rem; color: var(--tm); }

        @media (max-width: 600px) {
            .navbar { padding: 0 1rem; }
            .container { padding: 0 1rem; margin: 1rem auto; }
            .page-header h1 { font-size: 1.5rem; }
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="dashboard.php" class="logo">
        <div class="logo-icon"><i class="fas fa-seedling"></i></div>
        Smart<span>Farm</span>
    </a>
    <a href="dashboard.php" class="btn-back">
        <i class="fas fa-arrow-left"></i> Back to Dashboard
    </a>
</nav>

<div class="container">
    <div class="page-header">
        <h1>🪪 Identity Verification (KYC)</h1>
        <p>Verify your identity to unlock higher transaction limits and build trust with the SmartFarm community.</p>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    
    <?php if ($success): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <?php if ($currentStatus === 'verified'): ?>
        <div class="status-banner status-verified">
            <i class="fas fa-check-circle status-icon"></i>
            <h2>You are Verified! ✅</h2>
            <p>Your identity has been successfully verified. You now have full access to all SmartFarm features and a verified badge on your profile.</p>
            <div style="margin-top: 1.5rem;">
                <a href="dashboard.php" class="btn-submit" style="text-decoration: none; width: auto; padding: .8rem 2rem; display: inline-flex;">Return to Dashboard</a>
            </div>
        </div>

    <?php elseif ($currentStatus === 'pending'): ?>
        <div class="status-banner status-pending">
            <i class="fas fa-clock status-icon"></i>
            <h2>Verification Pending ⏳</h2>
            <p>Your documents have been submitted and are currently under review by our admin team. This usually takes less than 24 hours.</p>
            <p style="margin-top: .5rem; font-size: .8rem;">You will receive a notification once the review is complete.</p>
            <div style="margin-top: 1.5rem;">
                <a href="dashboard.php" class="btn-submit" style="text-decoration: none; width: auto; padding: .8rem 2rem; display: inline-flex;">Return to Dashboard</a>
            </div>
        </div>

    <?php else: ?>
        
        <?php if ($currentStatus === 'rejected'): ?>
            <div class="status-banner status-rejected" style="margin-bottom: 1.5rem;">
                <i class="fas fa-times-circle status-icon"></i>
                <h2>Previous Request Rejected</h2>
                <p>Your previous KYC submission was not approved. Please ensure your documents are clear, valid, and match your profile details, then try again below.</p>
            </div>
        <?php endif; ?>

        <div class="tips-box">
            <strong><i class="fas fa-lightbulb"></i> Tips for a fast approval:</strong>
            <ul>
                <li>Ensure all text and photos on the document are clear and readable.</li>
                <li>Use a well-lit environment when taking the selfie.</li>
                <li>Make sure the document is valid (not expired).</li>
                <li>Accepted formats: JPG, PNG, WEBP, PDF. Max size: 5MB per file.</li>
            </ul>
        </div>

        <div class="card">
            <div class="card-header">
                <i class="fas fa-id-card"></i> Submit Verification Documents
            </div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data" id="kycForm">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1.2rem;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>Document Type *</label>
                            <select name="document_type" required>
                                <option value="national_id">🇰🇪 National ID</option>
                                <option value="passport">🛂 Passport</option>
                                <option value="drivers_license">🚗 Driver's License</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>Document Number (Optional)</label>
                            <input type="text" name="document_number" placeholder="e.g., 12345678">
                        </div>
                    </div>

                    <!-- Front Document -->
                    <div class="form-group">
                        <label>Front of Document *</label>
                        <div class="file-upload-box" id="box_front">
                            <i class="fas fa-cloud-upload-alt"></i>
                            <span>Click or drag to upload front</span>
                            <small>JPG, PNG, WEBP or PDF (Max 5MB)</small>
                            <input type="file" name="document_front" id="file_front" accept="image/jpeg,image/png,image/webp,application/pdf" required>
                        </div>
                        <div class="preview-grid" id="preview_front"></div>
                    </div>

                    <!-- Back Document -->
                    <div class="form-group">
                        <label>Back of Document (If applicable)</label>
                        <div class="file-upload-box" id="box_back">
                            <i class="fas fa-cloud-upload-alt"></i>
                            <span>Click or drag to upload back</span>
                            <small>JPG, PNG, WEBP or PDF (Max 5MB)</small>
                            <input type="file" name="document_back" id="file_back" accept="image/jpeg,image/png,image/webp,application/pdf">
                        </div>
                        <div class="preview-grid" id="preview_back"></div>
                    </div>

                    <!-- Selfie -->
                    <div class="form-group">
                        <label>Selfie with Document (Recommended)</label>
                        <div class="file-upload-box" id="box_selfie">
                            <i class="fas fa-camera"></i>
                            <span>Click or drag to upload selfie</span>
                            <small>JPG, PNG, WEBP (Max 5MB)</small>
                            <input type="file" name="selfie" id="file_selfie" accept="image/jpeg,image/png,image/webp">
                        </div>
                        <div class="preview-grid" id="preview_selfie"></div>
                    </div>

                    <button type="submit" class="btn-submit" id="submitBtn">
                        <i class="fas fa-shield-alt"></i> Submit Documents for Review
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
// Handle file previews
function setupFileUpload(inputId, boxId, previewId) {
    const input = document.getElementById(inputId);
    const box = document.getElementById(boxId);
    const preview = document.getElementById(previewId);
    
    if (!input) return;

    input.addEventListener('change', function() {
        preview.innerHTML = '';
        const file = this.files[0];
        if (!file) {
            box.style.borderColor = 'var(--bl)';
            box.style.background = '#FAFCFB';
            return;
        }

        if (file.size > 5 * 1024 * 1024) {
            alert('File is too large. Max 5MB.');
            this.value = '';
            return;
        }

        box.style.borderColor = 'var(--a)';
        box.style.background = '#F0F7F4';

        const div = document.createElement('div');
        div.className = 'preview-item';
        
        if (file.type.startsWith('image/')) {
            const url = URL.createObjectURL(file);
            div.innerHTML = `<img src="${url}" alt="preview">`;
        } else {
            div.innerHTML = `<i class="fas fa-file-pdf" style="color:#EF476F"></i>`;
        }
        
        preview.appendChild(div);
    });
}

setupFileUpload('file_front', 'box_front', 'preview_front');
setupFileUpload('file_back', 'box_back', 'preview_back');
setupFileUpload('file_selfie', 'box_selfie', 'preview_selfie');

// Handle submit button state
document.getElementById('kycForm')?.addEventListener('submit', function() {
    const btn = document.getElementById('submitBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Uploading Documents...';
});
</script>

</body>
</html>