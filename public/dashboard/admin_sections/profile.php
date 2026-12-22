<?php
require_once dirname(__DIR__, 3) . '/app/config/config.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Auth.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Csrf.php';

Auth::requireUserType('admin');
// CSRF gate on the state-changing POST only — the GET renders this same file
// as the profile form (loaded via loadSection), and must not be token-gated.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validate();
}
$admin_id = Auth::getCurrentUserId();
$db = getDB();

// Handle profile updates via POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $name = sanitize($_POST['name'] ?? '');
    $phone = sanitize($_POST['phone'] ?? '');
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // Audit row 5: server-side mirror of the client checks. Bounds come from
    // config.php so the DB column limits and client layers cannot drift.
    $fail = function ($msg) {
        echo json_encode(['status' => 'error', 'message' => $msg]);
        exit;
    };
    $name_len = mb_strlen($name);
    if ($name_len < NAME_MIN_LENGTH || $name_len > NAME_MAX_LENGTH) {
        $fail('Name must be between ' . NAME_MIN_LENGTH . ' and ' . NAME_MAX_LENGTH . ' characters.');
    }
    if ($phone !== '' && !validate_phone($phone)) {
        $fail('Invalid phone number. Expected format: +977 98XXXXXXXX or 98XXXXXXXX.');
    }

    $wants_password_change = ($current_password !== '' || $new_password !== '' || $confirm_password !== '');
    $new_hash = null;
    if ($wants_password_change) {
        if ($current_password === '') {
            $fail('Current password is required to change your password.');
        }
        $new_len = mb_strlen($new_password);
        if ($new_len < PASSWORD_MIN_LENGTH || $new_len > PASSWORD_MAX_LENGTH) {
            $fail('New password must be between ' . PASSWORD_MIN_LENGTH . ' and ' . PASSWORD_MAX_LENGTH . ' characters.');
        }
        if ($new_password !== $confirm_password) {
            $fail('New password and confirmation do not match.');
        }

        $stmt = $db->prepare('SELECT password FROM admins WHERE id = ?');
        $stmt->execute([$admin_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !password_verify($current_password, $row['password'])) {
            $fail('Current password is incorrect.');
        }
        if (password_verify($new_password, $row['password'])) {
            $fail('New password must be different from your current password.');
        }
        $new_hash = hash_password($new_password);
    }

    try {
        if ($new_hash !== null) {
            $stmt = $db->prepare('UPDATE admins SET name = ?, phone = ?, password = ? WHERE id = ?');
            $stmt->execute([$name, $phone, $new_hash, $admin_id]);
        } else {
            $stmt = $db->prepare('UPDATE admins SET name = ?, phone = ? WHERE id = ?');
            $stmt->execute([$name, $phone, $admin_id]);
        }
        log_message('info', 'Admin profile updated: admin_id=' . $admin_id . ($new_hash !== null ? ' (password changed)' : ''));

        echo json_encode(['status' => 'success', 'message' => $new_hash !== null ? 'Profile and password updated successfully.' : 'Profile updated successfully.']);
    } catch (PDOException $e) {
        log_message('error', 'Admin profile update failed: ' . $e->getMessage());
        echo json_encode(['status' => 'error', 'message' => 'A database error occurred. Please try again.']);
    }
    exit;
}

// GET: render the section
$stmt = $db->prepare('SELECT name, email, phone FROM admins WHERE id = ?');
$stmt->execute([$admin_id]);
$admin = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$admin) {
    echo '<div class="dashboard-section-card"><p>Admin record not found.</p></div>';
    return; // stops rendering this include only
}
// ponytail: no avatar upload here — the admins table has no picture column
?>
<div class="profile-container">
    <h2><i class="fas fa-user-cog" style="margin-right:8px;color:var(--muted-foreground);"></i> Profile Settings</h2>
    <p style="color:var(--gray); margin-bottom:24px;">Manage your administrator account details.</p>

    <div class="dashboard-section-card">
        <form id="admin-profile-form" method="POST" onsubmit="saveAdminProfile(event)">
            <div class="form-grid">
                <div class="form-control-group">
                    <label for="admin-name">Full Name <span style="color:#FF3B30;">*</span></label>
                    <input type="text" id="admin-name" name="name" value="<?php echo htmlspecialchars($admin['name'] ?? ''); ?>" maxlength="100" required>
                </div>
                <div class="form-control-group">
                    <label for="admin-phone">Phone</label>
                    <input type="tel" id="admin-phone" name="phone" value="<?php echo htmlspecialchars($admin['phone'] ?? ''); ?>" placeholder="+977 98XXXXXXXX">
                </div>
                <div class="form-control-group">
                    <label for="admin-email">Email</label>
                    <input type="email" id="admin-email" value="<?php echo htmlspecialchars($admin['email'] ?? ''); ?>" disabled>
                    <small style="color:var(--gray);">Email cannot be changed.</small>
                </div>
            </div>

            <h4 style="margin:24px 0 8px;"><i class="fas fa-lock" style="margin-right:6px;"></i> Change Password <span style="font-weight:normal;color:var(--gray);">(optional)</span></h4>
            <div class="form-grid">
                <div class="form-control-group">
                    <label for="admin-current-password">Current Password</label>
                    <input type="password" id="admin-current-password" name="current_password" autocomplete="current-password">
                </div>
                <div class="form-control-group">
                    <label for="admin-new-password">New Password (<?php echo PASSWORD_MIN_LENGTH; ?>-<?php echo PASSWORD_MAX_LENGTH; ?> chars)</label>
                    <input type="password" id="admin-new-password" name="new_password" minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" maxlength="<?php echo PASSWORD_MAX_LENGTH; ?>" autocomplete="new-password">
                </div>
                <div class="form-control-group">
                    <label for="admin-confirm-password">Confirm New Password</label>
                    <input type="password" id="admin-confirm-password" name="confirm_password" autocomplete="new-password">
                </div>
            </div>

            <button type="submit" class="btn-submit" style="margin-top:20px;">
                <i class="fas fa-save"></i> Save Profile
            </button>
        </form>
    </div>
</div>

