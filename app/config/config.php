<?php
/**
 * EV Charging Station - Application Configuration
 * 
 * This file contains all configuration settings for the application
 * including database credentials, API keys, and other settings.
 */

// ===== ENVIRONMENT SETUP =====
define('ENV', 'development'); // development, production

// ===== LOAD .ENV CREDENTIALS =====
require_once __DIR__ . '/../../vendor/autoload.php';
$envDir = dirname(__DIR__, 2); // EE project root
if (file_exists($envDir . '/.env')) {
    $dotenv = Dotenv\Dotenv::createImmutable($envDir);
    $dotenv->load();
}

define('GMAIL_USER', $_ENV['GMAIL_USER'] ?? '');
define('GMAIL_APP_PASSWORD', $_ENV['GMAIL_APP_PASSWORD'] ?? '');

define('PAYMENT_DRIVER', $_ENV['PAYMENT_DRIVER'] ?? 'simulated');   // simulated | esewa
/* ===== PAYMENT GATEWAY (eSewa) ===== */
define('ESEWA_FORM_URL', $_ENV['ESEWA_FORM_URL'] ?? 'https://rc-epay.esewa.com.np/api/epay/main/v2/form');
define('ESEWA_STATUS_URL', $_ENV['ESEWA_STATUS_URL'] ?? 'https://rc.esewa.com.np/api/epay/transaction/status/');
define('ESEWA_PRODUCT_CODE', $_ENV['ESEWA_PRODUCT_CODE'] ?? '');
define('ESEWA_SECRET_KEY', $_ENV['ESEWA_SECRET_KEY'] ?? '');

// ===== DATABASE CONFIGURATION =====
// Reads from environment variables (PandaStack injects these); falls back to local defaults.
define('DB_HOST', $_ENV['DB_HOST'] ?? 'localhost');
define('DB_USER', $_ENV['DB_USER'] ?? 'root');
define('DB_PASS', $_ENV['DB_PASS'] ?? '');
define('DB_NAME', $_ENV['DB_NAME'] ?? 'ev_charging_db');
define('DB_PORT', (int)($_ENV['DB_PORT'] ?? 3306));
define('DB_CHARSET', 'utf8mb4');

// ===== APPLICATION PATHS =====
// ponytail: __FILE__ arrives with mixed separators from require chains, so double-dirname
// resolved to EE/app instead of EE root — uploads/logs silently landed inside app/. __DIR__
// is natively normalized, making this robust on Windows and Linux.
define('APP_ROOT', dirname(__DIR__, 2));
define('PUBLIC_PATH', APP_ROOT . '/public');
define('LOGS_PATH', APP_ROOT . '/logs');

// ===== APPLICATION URLs =====
define('APP_URL', 'http://localhost/EE');

// ===== SESSION CONFIGURATION =====
define('SESSION_TIMEOUT', 3600); // 1 hour in seconds
// MUST become true before any real (non-localhost) deployment — without
// HTTPS the session cookie travels in cleartext and is interceptable.
define('SESSION_COOKIE_SECURE', false); // Set to true for HTTPS production deployments.
// When true, the session cookie will only be sent over HTTPS connections.
// For local XAMPP development without HTTPS, keep false.
// NOTE: Setting this to true without HTTPS will break all session functionality.
define('SESSION_COOKIE_HTTPONLY', true);
define('SESSION_COOKIE_SAMESITE', 'Lax');

// ===== SECURITY CONFIGURATION =====
define('PASSWORD_HASH_ALGO', PASSWORD_BCRYPT);
define('PASSWORD_HASH_COST', 10);

// ===== BOOKING CONFIGURATION =====
define('BOOKING_ARRIVAL_DEADLINE_MINUTES', 20); // Minutes to reach station

// ===== CHARGING CONFIGURATION =====
define('ELECTRICITY_RATE_PER_KWH', 10); // In NPR
define('BOOKING_BASE_FEE', 50); // In NPR

// ===== LOCATION CONFIGURATION =====
define('DEFAULT_SEARCH_RADIUS_KM', 5);

// ===== FILE UPLOAD CONFIGURATION =====
define('MAX_UPLOAD_SIZE', 5 * 1024 * 1024); // 5 MB

// ===== API CONFIGURATION =====
define('API_RATE_LIMIT_REQUESTS', 100); // requests per hour
define('API_RATE_LIMIT_WINDOW', 3600); // 1 hour in seconds

// ===== LOGIN THROTTLING (brute-force protection, enforced by app/helpers/LoginThrottle.php) =====
define('LOGIN_MAX_ATTEMPTS', 5);      // failed logins per email+IP before that pair locks out
define('LOGIN_IP_MAX_ATTEMPTS', 20);  // failed logins per IP across ALL emails (spray net)
define('LOGIN_LOCKOUT_WINDOW', 900);  // lockout window in seconds (shared by both layers)

// ===== LOGGING CONFIGURATION =====
define('LOG_PATH', LOGS_PATH . '/app.log');
define('LOG_MAX_SIZE', 10 * 1024 * 1024); // 10 MB

// ===== VALIDATION CONFIGURATION =====
// Length-only password policy (2026-10 audit decision): no complexity rules
// anywhere. Single source of truth for every PHP password check; the client
// mirror lives in public/assets/js/validators.js fed via window.PW_CONFIG.
define('PASSWORD_MIN_LENGTH', 8);
define('PASSWORD_MAX_LENGTH', 128);

define('NAME_MIN_LENGTH', 2);
define('NAME_MAX_LENGTH', 100);

// Shared profile/station field rules (audit Areas 2-3): every server check and
// the validators.js client mirror read these, so the layers cannot drift.
// Bounds mirror the database column limits (database/schema.sql).
define('BATTERY_MIN_KWH', 0.1);          // users.car_full_capacity_kwh is DECIMAL(5,2)
define('BATTERY_MAX_KWH', 999.99);       // column ceiling - 1000 itself would not fit
define('CAR_MODEL_MAX_LENGTH', 100);     // users.car_model VARCHAR(100)
define('COMPANY_NAME_MAX_LENGTH', 150);  // owners.company_name VARCHAR(150)
define('BANK_ACCOUNT_MIN_DIGITS', 5);
define('BANK_ACCOUNT_MAX_DIGITS', 20);
define('STATION_NAME_MAX_LENGTH', 150);      // stations.name VARCHAR(150)
define('STATION_ADDRESS_MAX_LENGTH', 255);   // stations.address VARCHAR(255)
define('STATION_CITY_MAX_LENGTH', 50);       // stations.city VARCHAR(50)
define('CHARGER_WATTAGE_MIN_KW', 1);
define('CHARGER_WATTAGE_MAX_KW', 350);       // mirrors the owner station form input max
define('CHARGER_TYPES', ['DC Fast', 'AC 22kW', 'AC 11kW', 'AC 7.4kW', 'GB/T Fast DC']);

// ===== SUPPORT TICKET LIMITS (server-enforced in api/support.php; mirrored in the support sections) =====
define('SUPPORT_MAX_OPEN_TICKETS', 3);    // max unresolved (open/in_progress) tickets per user
define('SUPPORT_MAX_TICKETS_PER_DAY', 5); // max tickets per user in a rolling 24h window

// ===== FEATURE FLAGS =====
// Client ID is public but environment-specific — keep it in .env (see .env.example).
define('GOOGLE_CLIENT_ID', $_ENV['GOOGLE_CLIENT_ID'] ?? '');

// ===== EMAIL (OTP via Gmail SMTP) =====
define('OTP_EXPIRY_MINUTES', 10);
define('OTP_MAX_ATTEMPTS', 5);

// ===== TIMEZONE =====
date_default_timezone_set('Asia/Kathmandu');

// ===== ERROR REPORTING =====
if (ENV === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
    ini_set('log_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
}

ini_set('error_log', LOG_PATH);

// ===== DATABASE CONNECTION CLASS =====
class Database {
    private static $instance = null;
    private $connection = null;

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function connect() {
        try {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
            
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_PERSISTENT => false,
            ];

            $this->connection = new PDO($dsn, DB_USER, DB_PASS, $options);
            
            return $this->connection;
        } catch (PDOException $e) {
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode([
                'status' => 'error',
                'message' => 'Database connection failed. Please try again later.'
            ]);
            error_log('DB connection failed: ' . $e->getMessage());
            exit;
        }
    }

    public function getConnection() {
        if ($this->connection === null) {
            $this->connect();
        }
        return $this->connection;
    }

    public function disconnect() {
        $this->connection = null;
    }
}

// ===== HELPER FUNCTIONS =====

/**
 * Get database connection
 */
function getDB() {
    return Database::getInstance()->getConnection();
}

/**
 * Log a message
 */
function log_message($level, $message) {
    $timestamp = date('Y-m-d H:i:s');
    $log_message = "[$timestamp] [$level] $message\n";
    
    if (!is_dir(LOGS_PATH)) {
        mkdir(LOGS_PATH, 0755, true);
    }
    
    // Standing issue #22: enforce LOG_MAX_SIZE. Rename to a timestamped archive
    // (forensic history kept, newest 5 archived files retained, older pruned).
    // PHP error_log() writes to the same file bypass this gate and are swept up
    // by the next log_message() call. Windows rename races: on failure we simply
    // keep appending and rotate on a later call - no data loss either way.
    if (file_exists(LOG_PATH) && filesize(LOG_PATH) >= LOG_MAX_SIZE) {
        @rename(LOG_PATH, LOGS_PATH . '/app-' . date('Ymd-His') . '.log');
        $archives = glob(LOGS_PATH . '/app-*.log');
        if (is_array($archives) && count($archives) > 5) {
            sort($archives);
            foreach (array_slice($archives, 0, count($archives) - 5) as $old) @unlink($old);
        }
    }
    file_put_contents(LOG_PATH, $log_message, FILE_APPEND);
}

/**
 * Resize + re-encode an uploaded image to a real JPEG profile picture.
 * Scales to fit $maxDim x $maxDim (never upscales), flattens transparency
 * onto white (JPEG has no alpha), quality 82. GIF animation is dropped by
 * design (accepted tradeoff for a profile picture).
 * Returns true when $targetPath now holds the compressed JPEG; false on any
 * GD failure so callers can fall back to storing the raw upload.
 */
function resize_profile_image($sourcePath, $targetPath, $maxDim = 512) {
    $info = @getimagesize($sourcePath);
    if ($info === false) return false;
    [$w, $h] = $info;
    switch ($info[2]) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($sourcePath); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng($sourcePath);  break;
        case IMAGETYPE_GIF:  $src = @imagecreatefromgif($sourcePath);  break;
        default: return false;
    }
    if (!$src) return false;

    $scale = min($maxDim / $w, $maxDim / $h, 1);
    $nw = max(1, (int) round($w * $scale));
    $nh = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if (!$dst) { imagedestroy($src); return false; }

    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefill($dst, 0, 0, $white);
    if (!imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h)) {
        imagedestroy($src);
        imagedestroy($dst);
        return false;
    }
    $ok = imagejpeg($dst, $targetPath, 82);
    imagedestroy($src);
    imagedestroy($dst);
    return (bool) $ok;
}

/**
 * Preset avatar/logo catalog. The preset FILES under assets/img/presets/ are
 * user-provided and gitignored — they may be absent in any given checkout, so
 * the catalog is SCANNED FROM DISK (not hardcoded): callers only ever see
 * presets that actually exist, and a fresh clone simply yields an empty set.
 */
function preset_keys() {
    $out = [];
    foreach (glob(PUBLIC_PATH . '/assets/img/presets/preset_*.jpg') ?: [] as $f) {
        if (preg_match('/^(preset_\d{2})\.jpg$/', basename($f), $m)) $out[] = $m[1];
    }
    sort($out);
    return $out;
}

function preset_is_available($key) {
    return in_array($key, preset_keys(), true);
}

/**
 * Copy a preset image over the user's picture slot (same fixed-name
 * convention as uploads, so all existing display sites render it unchanged).
 * Returns false for unknown keys or missing files — callers treat that as
 * "gracefully skip", never an error (fresh-clone degradation).
 */
function apply_preset($key, $targetPath) {
    if (!preset_is_available($key)) return false;
    return @copy(PUBLIC_PATH . "/assets/img/presets/$key.jpg", $targetPath);
}

/**
 * Hash a password
 */
function hash_password($password) {
    return password_hash($password, PASSWORD_HASH_ALGO, ['cost' => PASSWORD_HASH_COST]);
}

/**
 * Verify a password
 */
function verify_password($password, $hash) {
    return password_verify($password, $hash);
}

/**
 * Humanize activity_logs.details for display: some loggers write JSON
 * (e.g. google_login {"email":"...","user_type":"owner"}) — decode it into
 * readable "Email: x · User type: owner"; pass plain strings through.
 */
function format_log_details($details) {
    if (!is_string($details) || $details === '') return '';
    $decoded = json_decode($details, true);
    if (is_array($decoded)) {
        $parts = [];
        foreach ($decoded as $k => $v) {
            if (is_scalar($v)) $parts[] = ucfirst(str_replace('_', ' ', $k)) . ': ' . $v;
        }
        if ($parts) return implode(' · ', $parts);
    }
    return $details;
}

/**
 * Sanitize input
 */
function sanitize($input) {
    if (is_array($input)) {
        return array_map('sanitize', $input);
    }
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

/**
 * Validate email
 */
function validate_email($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Validate Gmail address only
 */
function validate_gmail($email) {
    return preg_match('/@gmail\.com$/i', trim($email)) === 1;
}

/**
 * Validate Nepali phone number
 * Accepts: +977 98XXXXXXXX, +97798XXXXXXXX, 98XXXXXXXX, 97XXXXXXXX
 */
function validate_phone($phone) {
    return preg_match('/^(?:\+977\s?)?9[78]\d{8}$/', trim($phone)) === 1;
}

/**
 * Generate random token
 */
function generate_token($length = 32) {
    return bin2hex(random_bytes($length));
}

/**
 * Format currency
 */
function format_currency($amount) {
    return 'NPR ' . number_format($amount, 2);
}

/**
 * Get profile picture URL with 3-tier fallback:
 * 1. Uploaded file on disk (highest priority — manual upload always wins)
 * 2. Google avatar URL from users.profile_pic column
 * 3. Default avatar (lowest priority)
 *
 * @param int    $user_id     User ID
 * @param string $user_type   'driver', 'owner', or 'admin'
 * @param string $profile_pic Google avatar URL from DB (may be empty/null)
 * @return string             URL/path to use as <img src>
 */
function get_profile_picture_url($user_id, $user_type, $profile_pic = '') {
    // Determine filename prefix based on user type
    $prefix = ($user_type === 'owner') ? 'owner_' : '';
    $filename = $prefix . $user_id . '.jpg';

    // Tier 1: Check if uploaded file exists on disk
    $absolute_path = PUBLIC_PATH . "/assets/uploads/pfp/{$filename}";
    // ponytail: root-absolute so the URL survives both canonical and rewritten
    // short URLs (page-relative ../assets broke under /EE/dashboard/driver.php)
    if (file_exists($absolute_path)) {
        return "/EE/public/assets/uploads/pfp/{$filename}";
    }

    // Tier 2: Use Google avatar URL if available
    if (!empty($profile_pic)) {
        return $profile_pic;
    }

    // Tier 3: Fall back to default avatar
    return '/EE/public/assets/img/default-avatar.svg';
}

/**
 * Send JSON response
 */
function json_response($status, $message = '', $data = null) {
    header('Content-Type: application/json');
    echo json_encode([
        'status' => $status,
        'message' => $message,
        'data' => $data
    ]);
    exit;
}


?>