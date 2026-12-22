<?php
require_once dirname(__DIR__, 3) . '/app/config/config.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Auth.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Csrf.php';

Auth::requireUserType('owner');
// CSRF gate on the state-changing POST only — the GET renders this same file
// as the profile form (loaded via loadSection), and must not be token-gated.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validate();
}
$user_id = Auth::getCurrentUserId();
$db = getDB();

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    
    $description = sanitize($_POST['description'] ?? '');
    $company_name = sanitize($_POST['company_name'] ?? '');
    $name = sanitize($_POST['name'] ?? '');
    $phone = sanitize($_POST['phone'] ?? '');
    $bank_account_number = sanitize($_POST['bank_account_number'] ?? '');
    $bank_name = sanitize($_POST['bank_name'] ?? '');
    $account_holder_name = sanitize($_POST['account_holder_name'] ?? '');
    
    if (empty($company_name) || empty($name) || empty($phone)) {
        echo json_encode(['status' => 'error', 'message' => 'Company Name, Contact Person, and Phone are required.']);
        exit;
    }

    // Audit row 7: server-side mirror of the client checks (config.php constants
    // + validate_phone). Bank account stays optional like at signup.
    $fail = function ($msg) {
        echo json_encode(['status' => 'error', 'message' => $msg]);
        exit;
    };
    $name_len = mb_strlen($name);
    if ($name_len < NAME_MIN_LENGTH || $name_len > NAME_MAX_LENGTH) {
        $fail('Contact person name must be between ' . NAME_MIN_LENGTH . ' and ' . NAME_MAX_LENGTH . ' characters.');
    }
    if (mb_strlen($company_name) > COMPANY_NAME_MAX_LENGTH) {
        $fail('Company name is too long (maximum ' . COMPANY_NAME_MAX_LENGTH . ' characters).');
    }
    if (!validate_phone($phone)) {
        $fail('Invalid phone number. Expected format: +977 98XXXXXXXX or 98XXXXXXXX.');
    }
    if ($bank_account_number !== '' && !preg_match('/^[0-9]{' . BANK_ACCOUNT_MIN_DIGITS . ',' . BANK_ACCOUNT_MAX_DIGITS . '}$/', $bank_account_number)) {
        $fail('Bank account must be ' . BANK_ACCOUNT_MIN_DIGITS . '-' . BANK_ACCOUNT_MAX_DIGITS . ' digits.');
    }
    // owners.bank_name / account_holder_name are VARCHAR(100).
    if (mb_strlen($bank_name) > 100 || mb_strlen($account_holder_name) > 100) {
        $fail('Bank name and account holder name are limited to 100 characters.');
    }
    
    try {
        $db->beginTransaction();
        $stmt = $db->prepare("
            UPDATE owners 
            SET description = ?, company_name = ?, name = ?, phone = ?, bank_account_number = ?, bank_name = ?, account_holder_name = ?
            WHERE id = ?
        ");
        $stmt->execute([$description, $company_name, $name, $phone, $bank_account_number, $bank_name, $account_holder_name, $user_id]);
        
        // Handle Logo File Upload
        if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['logo'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            // Real image validation — rejects non-images even if extension/declared MIME lied
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif']) || getimagesize($file['tmp_name']) === false) {
                $db->rollBack();
                echo json_encode(['status' => 'error', 'error_code' => 'invalid_image', 'message' => 'Invalid logo type. Only JPG, PNG or GIF images are allowed.']);
                exit;
            }
            if ($file['size'] > MAX_UPLOAD_SIZE) {
                $db->rollBack();
                echo json_encode(['status' => 'error', 'error_code' => 'file_too_large', 'message' => 'Logo must be 5MB or smaller.']);
                exit;
            }

            $logoDir = PUBLIC_PATH . "/assets/uploads/pfp";
            if (!is_dir($logoDir) && !mkdir($logoDir, 0755, true)) {
                $db->rollBack();
                log_message('ERROR', "Logo: could not create upload dir $logoDir");
                echo json_encode(['status' => 'error', 'error_code' => 'upload_failed', 'message' => 'Profile update failed: logo could not be saved on the server.']);
                exit;
            }
            $targetPath = $logoDir . "/owner_{$user_id}.jpg";

            // Compression: re-encode to a real JPEG (max 512px, q82). On any GD
            // failure fall back to the raw move so uploads never regress.
            if (resize_profile_image($file['tmp_name'], $targetPath)) {
                // compressed image written directly to the target
            } elseif (move_uploaded_file($file['tmp_name'], $targetPath)) {
                log_message('WARNING', "Logo: GD compression unavailable/failed - raw upload stored for owner {$user_id}");
            } else {
                $db->rollBack();
                log_message('ERROR', "Logo: could not store image for owner {$user_id} -> $targetPath");
                echo json_encode(['status' => 'error', 'error_code' => 'upload_failed', 'message' => 'Profile update failed: logo could not be saved on the server.']);
                exit;
            }
        }

        // Preset selection (optional; an uploaded logo wins if both are present)
        $preset = sanitize($_POST['preset'] ?? '');
        if ($preset !== '' && !(isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK)) {
            if (apply_preset($preset, PUBLIC_PATH . "/assets/uploads/pfp/owner_{$user_id}.jpg")) {
                // preset copied over the logo slot
            } else {
                log_message('WARNING', "Logo: preset '$preset' unavailable - skipped for owner {$user_id}");
            }
        }

        $db->commit();
        echo json_encode(['status' => 'success', 'message' => 'Company Profile updated successfully.']);
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        log_message('ERROR', "Profile update failed: " . $e->getMessage());
        echo json_encode(['status' => 'error', 'message' => 'Failed to save changes. Please try again.']);
    }
    exit;
}

// Fetch owner details
$stmt = $db->prepare("SELECT * FROM owners WHERE id = ?");
$stmt->execute([$user_id]);
$owner = $stmt->fetch();
?>

<div class="profile-container">
    <h2><i class="fas fa-building" style="margin-right:8px;color:var(--muted-foreground);"></i> Manage Company Profile</h2>
    <p style="color:var(--gray); margin-bottom:24px;">Update details for your charging station business and billing details.</p>

    <div class="dashboard-section-card">
        <form id="owner-profile-form" method="POST" onsubmit="saveProfile(event)" enctype="multipart/form-data">
            <h3 style="margin-bottom: 16px; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Business Information</h3>
            <div class="form-grid">
                <div class="form-control-group">
                    <label for="company_name">Company / Business Name *</label>
                    <input type="text" id="company_name" name="company_name" required value="<?php echo htmlspecialchars($owner['company_name']); ?>">
                </div>

                <div class="form-control-group">
                    <label for="name">Contact Person Name *</label>
                    <input type="text" id="name" name="name" required value="<?php echo htmlspecialchars($owner['name'] ?? ''); ?>">
                </div>

                <div class="form-control-group">
                    <label for="phone">Phone Number *</label>
                    <input type="text" id="phone" name="phone" required value="<?php echo htmlspecialchars($owner['phone'] ?? ''); ?>">
                </div>

                <div class="form-control-group">
                    <label for="email">Business Email (Read-only)</label>
                    <input type="email" id="email" readonly value="<?php echo htmlspecialchars($owner['email']); ?>" style="background-color: var(--light); color: var(--gray); cursor: not-allowed;">
                </div>
            </div>

            <h3 style="margin: 24px 0 16px 0; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Bank Details (Payout Setup)</h3>
            <div class="form-grid">
                <div class="form-control-group">
                    <label for="bank_name">Bank Name</label>
                    <input type="text" id="bank_name" name="bank_name" placeholder="e.g. Nabil Bank" value="<?php echo htmlspecialchars($owner['bank_name'] ?? ''); ?>">
                </div>

                <div class="form-control-group">
                    <label for="bank_account_number">Bank Account Number</label>
                    <input type="text" id="bank_account_number" name="bank_account_number" placeholder="Account Number" value="<?php echo htmlspecialchars($owner['bank_account_number'] ?? ''); ?>">
                </div>

                <div class="form-control-group form-full">
                    <label for="account_holder_name">Account Holder Name</label>
                    <input type="text" id="account_holder_name" name="account_holder_name" placeholder="Name as in bank records" value="<?php echo htmlspecialchars($owner['account_holder_name'] ?? ''); ?>">
                </div>

                <div class="form-control-group form-full">
                    <label for="description">Company Description</label>
                    <textarea id="description" name="description" rows="3" placeholder="Tell us about your company..."><?php echo htmlspecialchars($owner['description'] ?? ''); ?></textarea>
                </div>
            </div>

            <!-- Preset picker (optional; an uploaded logo wins if both used) -->
            <?php $presetList = preset_keys(); if ($presetList): ?>
            <div style="margin-bottom:16px;">
                <div style="font-size:13px;color:var(--gray);margin-bottom:8px;">Or pick a preset logo:</div>
                <div class="preset-picker" style="display:flex;gap:8px;flex-wrap:wrap;">
                <?php foreach ($presetList as $pk): ?>
                    <img src="../assets/img/presets/<?php echo $pk; ?>.jpg" alt="<?php echo $pk; ?>"
                         onclick="selectPreset('<?php echo $pk; ?>', this)"
                         style="width:48px;height:48px;border-radius:50%;cursor:pointer;border:3px solid transparent;object-fit:cover;">
                <?php endforeach; ?>
                </div>
                <input type="hidden" id="preset-input" name="preset" value="">
            </div>
            <?php endif; ?>

            <h3 style="margin: 24px 0 16px 0; border-bottom: 1px solid var(--border); padding-bottom: 8px;">Company Logo</h3>
            <div style="display:flex; align-items:center; gap:20px; margin-bottom:24px;">
                <?php
                // Company logo (3-tier: uploaded file → Google avatar → default)
                $logoPath = get_profile_picture_url($user_id, 'owner', $owner['profile_pic'] ?? '');
                ?>
                <div style="position:relative; display:inline-block;">
                    <img src="<?php echo htmlspecialchars($logoPath); ?>?t=<?php echo time(); ?>" alt="Logo" style="width:90px; height:90px; border-radius:50%; object-fit:cover; border:3px solid var(--secondary);">
                    <label for="logo-input" style="position:absolute; bottom:0; right:0; background:var(--secondary); color:white; border-radius:50%; width:32px; height:32px; display:flex; align-items:center; justify-content:center; cursor:pointer; box-shadow:0 2px 6px rgba(0,0,0,0.2);">
                        <i class="fas fa-camera" style="font-size:14px;"></i>
                    </label>
                    <input type="file" id="logo-input" name="logo" accept="image/*" style="display:none;">
                </div>
                <div>
                    <h4 style="margin-bottom:6px;">Upload Logo</h4>
                    <p style="font-size:11px; color:var(--gray); margin-top:4px;">PNG, JPG, or GIF up to 5MB.</p>
                </div>
            </div>

            <div style="margin-top: 24px;">
                <button type="submit" class="btn-submit">
                    <i class="fas fa-save"></i> Save Profile Settings
                </button>
            </div>
        </form>
    </div>
</div>