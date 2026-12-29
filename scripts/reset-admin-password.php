<?php
/**
 * CLI-only admin password reset.
 *
 * Intended for developers/ops who need to reset an admin's password when the
 * admin is locked out (forgotten password, no current password to use the
 * Settings -> Change Password flow, and admins are excluded from the
 * email-based forgot/reset flow).
 *
 * This script is deliberately NOT reachable via the web server:
 *   - it refuses to run unless php_sapi_name() === 'cli'
 *   - it performs no session auth (the admin may be locked out)
 *   - it hashes the new password with the app's existing bcrypt cost-10 config
 *   - it wipes the target admin's remember_tokens (kills all remember-me sessions)
 *   - it writes an audit row to activity_logs
 *
 * Usage (run on the server, e.g. via SSH):
 *   php /path/to/EE/scripts/reset-admin-password.php admin@example.com NewTemp@123
 *
 * The new plaintext password is printed once to stdout. Deliver it to the admin
 * out-of-band (encrypted note, phone, in person). Never email it.
 */

declare(strict_types=1);

// ---- CLI-only guard: cannot be triggered through Apache / the browser ----
if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "ERROR: this script may only be run from the command line.\n");
    exit(2);
}

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php {$argv[0]} <admin_email> <new_password>\n");
    exit(2);
}

$email = $argv[1] ?? '';
$password = $argv[2] ?? '';

// ---- Load the app's config + DB helpers (bcrypt hash, PDO connection) ----
$root = dirname(__DIR__);
require_once $root . '/app/config/config.php';

// ---- Input validation ----
if (!validate_email($email)) {
    fwrite(STDERR, "ERROR: invalid email address: $email\n");
    exit(2);
}

$pwLen = mb_strlen($password);
if ($pwLen < PASSWORD_MIN_LENGTH || $pwLen > PASSWORD_MAX_LENGTH) {
    fwrite(STDERR, "ERROR: password must be between " . PASSWORD_MIN_LENGTH . " and " . PASSWORD_MAX_LENGTH . " characters.\n");
    exit(2);
}

$db = getDB();

try {
    // Find an active admin row by email.
    $stmt = $db->prepare("SELECT id, email, name, status FROM admins WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    $admin = $stmt->fetch();
    if (!$admin) {
        fwrite(STDERR, "ERROR: no active admin found for email: $email\n");
        exit(1);
    }
    if ($admin['status'] !== 'active') {
        fwrite(STDERR, "ERROR: admin account is not active: $email (status={$admin['status']})\n");
        exit(1);
    }

    $adminId = (int)$admin['id'];

    $db->beginTransaction();

    // 1. Set the new bcrypt hash.
    $newHash = hash_password($password);
    $db->prepare("UPDATE admins SET password = ? WHERE id = ?")
        ->execute([$newHash, $adminId]);

    // 2. Wipe all remember-me tokens for this admin so any stolen cookie/session
    //    dies immediately after the reset.
    $db->prepare("DELETE FROM remember_tokens WHERE user_id = ? AND user_type = 'admin'")
        ->execute([$adminId]);

    // 3. Audit trail.
    $db->prepare(
        "INSERT INTO activity_logs (admin_id, action, resource_type, resource_id, details, created_at)
         VALUES (?, 'admin_password_reset', 'admin', ?, ?, NOW())"
    )->execute([
        $adminId,
        $adminId,
        json_encode(['reset_by' => 'cli_developer', 'email' => $email]),
    ]);

    $db->commit();

    // Print the plaintext password exactly once so the developer can copy it.
    // It is never written to a log file or stored anywhere in plaintext.
    echo "OK" . PHP_EOL;
    echo "Admin: {$admin['email']} (id={$adminId}, name={$admin['name']})" . PHP_EOL;
    echo "New password: $password" . PHP_EOL;
    echo "Deliver this password to the admin out-of-band. The admin should log in and change it via Settings -> Change Password." . PHP_EOL;
    exit(0);

} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}