<?php
/**
 * Admin portal sign-in — deliberately UNLINKED from the public site (index,
 * login page, footer, sitemaps). Reachable only by typing the full URL.
 *
 * Security model:
 *   - Every GET sets $_SESSION['admin_portal'] — api/auth/login.php and
 *     api/auth/google.php REQUIRE this flag for admin authentication, so
 *     removing the public admin tab cannot be bypassed with direct API calls.
 *   - The flag survives login (session data survives regenerate_id) and is
 *     wiped on expiry/logout — admins must return to this URL.
 *   - Password-only: admins never self-register, and the forgot/reset flow
 *     excludes admins by design, so no links to either are offered here.
 */
require_once dirname(__DIR__) . '/app/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/Auth.php';
require_once dirname(__DIR__) . '/app/helpers/Csrf.php';

// Already signed in as admin -> straight to the dashboard.
if (Auth::isUserType('admin') && Auth::isSessionValid()) {
    header('Location: ' . APP_URL . '/public/dashboard/admin.php');
    exit;
}

// The enforcement flag — only this page ever sets it.
$_SESSION['admin_portal'] = true;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(Csrf::token(), ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="robots" content="noindex, nofollow">
    <title>WattPulse — Administrator Sign-In</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Self-contained design tokens — matches the app's language without
           depending on dashboard.css (this page stands alone). */
        :root {
            --background: #f4f4f5; --foreground: #09090b; --muted-foreground: #71717a;
            --border: #e4e4e7; --input: #e4e4e7; --card: #ffffff; --radius: 0.5rem;
            --primary: #18181b; --primary-foreground: #fafafa; --danger: #ef4444;
        }
        [data-theme="dark"] {
            --background: #18181b; --foreground: #fafafa; --muted-foreground: #a1a1aa;
            --border: #3f3f46; --input: #3f3f46; --card: #202024;
            --primary: #fafafa; --primary-foreground: #18181b;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: var(--background); color: var(--foreground);
            min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 24px; -webkit-font-smoothing: antialiased;
        }
        .auth-card {
            background: var(--card); border: 1px solid var(--border);
            border-radius: calc(var(--radius) * 1.5); box-shadow: 0 8px 30px rgba(0,0,0,0.08);
            width: 100%; max-width: 400px; padding: 32px;
        }
        .auth-head { text-align: center; margin-bottom: 20px; }
        .auth-head .shield { font-size: 34px; color: var(--muted-foreground); margin-bottom: 10px; }
        h1 { font-size: 22px; font-weight: 700; letter-spacing: -0.02em; margin-bottom: 4px; }
        .auth-head p { color: var(--muted-foreground); font-size: 13px; }
        .error-message {
            display: none; padding: 10px 12px; border-radius: var(--radius);
            font-size: 13px; margin-bottom: 14px;
            background: rgba(239,68,68,0.08); color: var(--danger);
        }
        .error-message.show { display: block; }
        label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
        .form-group { margin-bottom: 16px; }
        input[type=email], input[type=password] {
            width: 100%; padding: 10px 12px; border: 1px solid var(--input);
            border-radius: var(--radius); font-size: 14px;
            background: var(--card); color: var(--foreground);
        }
        input:focus { outline: none; border-color: var(--foreground); box-shadow: 0 0 0 3px rgba(120,120,128,0.15); }
        .remember-row { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--muted-foreground); margin-bottom: 18px; }
        .remember-row label { margin: 0; }
        .auth-btn {
            width: 100%; padding: 11px; border: none; border-radius: var(--radius);
            background: var(--primary); color: var(--primary-foreground);
            font-size: 14px; font-weight: 600; cursor: pointer;
        }
        .auth-btn:disabled { opacity: 0.6; cursor: default; }
    </style>
</head>
<body>
    <div class="auth-card">
        <div class="auth-head">
            <i class="fas fa-shield-alt shield"></i>
            <h1>Administrator Sign-In</h1>
            <p>Restricted area — authorized staff only</p>
        </div>
        <div class="error-message" id="error-message"></div>
        <form id="admin-login-form" novalidate autocomplete="off" onsubmit="handleAdminLogin(event)">
            <div class="form-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" autocomplete="off" required>
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" required>
            </div>
            <div class="remember-row">
                <input type="checkbox" id="remember" name="remember">
                <label for="remember">Keep me signed in</label>
            </div>
            <button type="submit" class="auth-btn" id="login-btn">Sign In</button>
        </form>
    </div>
    <script>
        function showError(msg) {
            var el = document.getElementById('error-message');
            el.textContent = msg;
            el.classList.add('show');
        }
        async function handleAdminLogin(event) {
            event.preventDefault();
            var btn = document.getElementById('login-btn');
            btn.disabled = true;
            try {
                // Root-absolute (host-agnostic): the old APP_URL echo became a
                // cross-origin fetch (CSP connect-src 'self' block + broken
                // session cookie) whenever the site was opened via 127.0.0.1
                // instead of the hardcoded 'localhost' in APP_URL.
                var res = await fetch('/EE/api/auth/login.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
                    },
                    body: JSON.stringify({
                        email: document.getElementById('email').value,
                        password: document.getElementById('password').value,
                        user_type: 'admin',
                        remember: document.getElementById('remember').checked
                    })
                });
                var data = await res.json();
                if (data.status === 'success') {
                    window.location.href = '/EE/public/dashboard/admin.php';
                } else {
                    showError(data.message || 'Invalid credentials.');
                    btn.disabled = false;
                }
            } catch (e) {
                showError('Network error. Please try again.');
                btn.disabled = false;
            }
        }
    </script>
</body>
</html>