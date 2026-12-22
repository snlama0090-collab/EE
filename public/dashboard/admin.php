<?php
require_once '../../app/config/config.php';
require_once '../../app/helpers/Auth.php';
require_once '../../app/helpers/Csrf.php';

Auth::requireUserType('admin');
Auth::requireProfileComplete(); // defensive symmetry; admins are never provisional

// Server-side initial page — no flicker
$allowed = ['overview', 'analytics', 'orders', 'customers', 'invoices', 'users', 'stations', 'reviews', 'reports', 'notifications', 'settings', 'support', 'profile'];
$page = in_array($_GET['page'] ?? '', $allowed) ? $_GET['page'] : 'overview';

// ponytail: project branding
$project_name = 'WattPulse';
$role_subtitles = ['admin' => 'Admin Portal', 'owner' => 'Station Owner Portal', 'driver' => 'Driver Portal'];
$user_role = Auth::getCurrentUserType();
$role_subtitle = $role_subtitles[$user_role] ?? 'Portal';

$db = getDB();

// Get admin details
$admin_id = Auth::getCurrentUserId();
$stmt = $db->prepare("SELECT * FROM admins WHERE id = ?");
$stmt->execute([$admin_id]);
$admin = $stmt->fetch();

// Bell data — same scope rules as api/notifications.php (single source: Notifications helper)
require_once '../../app/helpers/Notifications.php';
$notif = Notifications::summary($db, $user_role, $admin_id);
$unread = (int) $notif['unread_count'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - EV Charging Station</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(Csrf::token()); ?>">
    <script src="../assets/js/csrf.js"></script>
    <script src="../assets/js/validators.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="../assets/js/modal.js"></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
</head>
<body class="role-admin">
<!-- FIXED TOP HEADER (full width) -->
<div class="top-header">
    <div class="header-left">
        <div class="header-brand">
            <span class="brand-name"><?php echo htmlspecialchars($project_name); ?></span>
            <span class="brand-sub"><?php echo htmlspecialchars($role_subtitle); ?></span>
        </div>
    </div>
    <div class="header-right">
        <!-- Theme Toggle -->
        <button type="button" class="header-btn" id="theme-toggle" title="Toggle theme">
            <i class="fas fa-moon"></i>
        </button>
        <!-- Notifications -->
        <button type="button" class="header-btn<?php echo $unread > 0 ? ' has-unread' : ''; ?>" id="notif-btn" title="Notifications">
            <i class="fas fa-bell"></i>
            <span class="notification-dot"></span>
            <?php if ($unread > 0): ?><span class="notification-count"><?php echo $unread > 99 ? '99+' : $unread; ?></span><?php endif; ?>
        </button>
        <!-- Notifications Dropdown -->
        <div class="dropdown" id="notif-dropdown">
            <div class="dropdown-header">Notifications</div>
            <div class="dropdown-body" id="notif-items">
                <?php if (empty($notif['items'])): ?>
                    <div class="dropdown-item muted">No new notifications</div>
                <?php else: ?>
                    <?php foreach ($notif['items'] as $n): ?>
                    <div class="dropdown-item" title="<?php echo htmlspecialchars((string)($n['details'] ?? ''), ENT_QUOTES); ?>">
                        <strong><?php echo htmlspecialchars($n['action']); ?></strong><br>
                        <small><?php echo htmlspecialchars((string)($n['details'] ?? '')); ?></small>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <div class="dropdown-footer" onclick="loadSection('notifications')">View all notifications</div>
        </div>
        <!-- Profile Avatar / Trigger -->
        <div class="header-profile-pic" id="profile-btn" style="display:flex; align-items:center; justify-content:center; background:var(--muted); color:var(--foreground); font-size:14px; cursor:pointer;">A</div>
        <!-- Profile Dropdown -->
        <div class="dropdown profile-dropdown" id="profile-dropdown">
            <div class="dropdown-user">
                <div class="user-name"><?php echo htmlspecialchars($admin['name']); ?></div>
                <div class="user-email"><?php echo htmlspecialchars($admin['email']); ?></div>
            </div>
            <div class="dropdown-body">
                <div class="dropdown-item" onclick="loadSection('settings')"><i class="fas fa-cog" style="width:16px;"></i> Settings</div>
            </div>
            <div class="dropdown-footer" onclick="logout()"><i class="fas fa-sign-out-alt"></i> Logout</div>
        </div>
    </div>
</div>

<div class="dashboard-container">
    <!-- SIDEBAR -->
    <div class="sidebar" id="sidebar">
        <button type="button" class="sidebar-toggle-btn" id="sidebar-toggle" title="Toggle sidebar">
            <i class="fas fa-chevron-left"></i>
        </button>

        <div class="sidebar-inner">
        <div class="sidebar-nav">
            <button type="button" class="nav-btn<?php echo $page === 'overview' ? ' active' : ''; ?>" data-section="overview" onclick="loadSection('overview')">
                <i class="fas fa-chart-pie"></i> <span>Overview</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'analytics' ? ' active' : ''; ?>" data-section="analytics" onclick="loadSection('analytics')">
                <i class="fas fa-chart-bar"></i> <span>Analytics</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'orders' ? ' active' : ''; ?>" data-section="orders" onclick="loadSection('orders')">
                <i class="fas fa-shopping-cart"></i> <span>Orders</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'customers' ? ' active' : ''; ?>" data-section="customers" onclick="loadSection('customers')">
                <i class="fas fa-user-friends"></i> <span>Customers</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'invoices' ? ' active' : ''; ?>" data-section="invoices" onclick="loadSection('invoices')">
                <i class="fas fa-file-invoice-dollar"></i> <span>Invoices</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'users' ? ' active' : ''; ?>" data-section="users" onclick="loadSection('users')">
                <i class="fas fa-users"></i> <span>Users</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'stations' ? ' active' : ''; ?>" data-section="stations" onclick="loadSection('stations')">
                <i class="fas fa-charging-station"></i> <span>Stations</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'reviews' ? ' active' : ''; ?>" data-section="reviews" onclick="loadSection('reviews')">
                <i class="fas fa-star"></i> <span>Reviews</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'reports' ? ' active' : ''; ?>" data-section="reports" onclick="loadSection('reports')">
                <i class="fas fa-file-alt"></i> <span>Reports</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'notifications' ? ' active' : ''; ?>" data-section="notifications" onclick="loadSection('notifications')">
                <i class="fas fa-bell"></i> <span>Notifications</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'settings' ? ' active' : ''; ?>" data-section="settings" onclick="loadSection('settings')">
                <i class="fas fa-cog"></i> <span>Settings</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'profile' ? ' active' : ''; ?>" data-section="profile" onclick="loadSection('profile')">
                <i class="fas fa-user-cog"></i> <span>Profile</span>
            </button>
            <button type="button" class="nav-btn<?php echo $page === 'support' ? ' active' : ''; ?>" data-section="support" onclick="loadSection('support')">
                <i class="fas fa-question-circle"></i> <span>Support</span>
            </button>
        </div>

        <div class="sidebar-logout">
            <button type="button" onclick="logout()" class="logout-btn">
                <i class="fas fa-sign-out-alt"></i> <span>Logout</span>
            </button>
        </div>
        </div><!-- end sidebar-inner -->
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        <div id="content-area">
            <?php include "admin_sections/{$page}.php"; ?>
        </div>
    </div>
</div>

<script>
    let currentSection = '<?php echo $page; ?>';

    function loadSection(sectionName, force = false) {
        // Guard: skip reload if already on this section (unless forced)
        if (!force && currentSection === sectionName) return;

        if (currentSection !== sectionName) {
            history.pushState(null, '', `?page=${sectionName}`);
        }

        currentSection = sectionName;
        const contentArea = document.getElementById('content-area');

        // Show loading
        contentArea.innerHTML = `
            <div style="padding: 32px; text-align: center; color: #8E8E93;">
                <i class="fas fa-spinner fa-spin" style="font-size: 48px; display: block; margin-bottom: 16px;"></i>
                <p>Loading ${sectionName}...</p>
            </div>
        `;

        // Update nav
        document.querySelectorAll('.nav-btn').forEach(btn => {
            btn.classList.remove('active');
            btn.style.background = '';
            btn.style.boxShadow = '';
            btn.style.borderColor = '';
            btn.style.transform = '';
        });

        const activeBtn = document.querySelector(`.nav-btn[data-section="${sectionName}"]`);
        if (activeBtn) {
            activeBtn.classList.add('active');
        }

        // Fetch section content
        fetch(`admin_sections/${sectionName}.php`)
            .then(response => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.text();
            })
            .then(html => {
                // Expired session: Auth::boot() 302s to login.php and fetch follows it
                // transparently — never inject the login page into the dashboard.
                if (html.includes('id="login-form"')) { window.location.href = '../login.php'; return; }
                contentArea.innerHTML = html;
                // Re-wire Columns/Export tools for the freshly injected section
                if (window.initAdminTableTools) window.initAdminTableTools();
            })
            .catch(error => {
                console.error('Failed to load section:', error);
                contentArea.innerHTML = `
                    <div style="padding: 32px; text-align: center; color: #FF3B30;">
                        <i class="fas fa-exclamation-circle" style="font-size: 48px; display: block; margin-bottom: 16px;"></i>
                        <p>Failed to load this section</p>
                        <button type="button" onclick="loadSection('${sectionName}', true)" style="margin-top: 16px; padding: 8px 16px; background: #FF6B6B; color: white; border: none; border-radius: 8px; cursor: pointer;">
                            Try Again
                        </button>
                    </div>
                `;
            });
    }

    function approveStation(stationId) {
        showConfirm('Approve this station?', function() {
            fetch(`/EE/api/stations.php?action=approve&id=${stationId}`, { method: 'POST' })
                .then(r => r.json()).then(data => {
                    if (data.status === 'success') loadSection(currentSection, true);
                });
        });
    }

    function rejectStation(stationId) {
        const reason = prompt('Reason for rejection:');
        if (reason) {
            fetch(`/EE/api/stations.php?action=reject&id=${stationId}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ reason })
            }).then(r => r.json()).then(data => {
                if (data.status === 'success') loadSection(currentSection, true);
            });
        }
    }

    function deactivateStation(stationId) {
        // Admin deactivation requires a reason
        var reason = prompt('Reason for deactivation (required):');
        if (!reason || reason.trim() === '') {
            showToast('A reason is required to deactivate a station.', 'error');
            return;
        }
        showConfirm('Deactivate this station? It will no longer be bookable, but all booking and payment history will be preserved.\n\nReason: ' + reason, function() {
            fetch('/EE/api/stations.php?action=deactivate&id=' + stationId, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: stationId, reason: reason.trim() })
            }).then(r => r.json()).then(data => {
                if (data.status === 'success') loadSection(currentSection, true);
                else showToast(data.message || 'Failed to deactivate station', 'error');
            }).catch(() => showToast('Network error', 'error'));
        }, { confirmLabel: 'Deactivate', confirmClass: 'btn-danger' });
    }

    function reactivateStation(stationId) {
        showConfirm('Reactivate this station? It will become bookable again.', function() {
            fetch('/EE/api/stations.php?action=reactivate&id=' + stationId, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: stationId })
            }).then(r => r.json()).then(data => {
                if (data.status === 'success') loadSection(currentSection, true);
                else showToast(data.message || 'Failed to reactivate station', 'error');
            });
        });
    }

    let detailMap = null;
    let detailStationId = null;

    function closeStationDetail() {
        document.getElementById('station-detail-modal').style.display = 'none';
        if (detailMap) { detailMap.remove(); detailMap = null; }
    }

    function viewStationDetails(stationId) {
        detailStationId = stationId;
        document.getElementById('station-detail-modal').style.display = 'flex';
        document.getElementById('station-detail-actions').style.display = 'none';

        fetch(`/EE/api/stations.php?id=${stationId}`)
            .then(r => r.json())
            .then(result => {
                if (result.status !== 'success') throw new Error(result.message || 'Failed');
                const s = result.data;
                const content = document.getElementById('station-detail-content');

                let chargerRows = '';
                (s.chargers || []).forEach(c => {
                    const badge = c.status === 'available' ? 'badge-success' : c.status === 'maintenance' ? 'badge-info' : c.status === 'charging' ? 'badge-warning' : 'badge-danger';
                    chargerRows += `<tr><td>#${c.charger_number}</td><td>${c.charger_type}</td><td>${c.wattage_kw} kW</td><td><span class="badge ${badge}">${c.status}</span></td></tr>`;
                });

                content.innerHTML = `
                    <h2 style="margin-bottom:8px;"><i class="fas fa-plug"></i> ${s.name}</h2>
                    <p style="color:var(--gray); margin-bottom:16px;">${s.description || ''}</p>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:16px; font-size:14px;">
                        <div><strong>Owner:</strong> ${s.owner_company || 'N/A'}</div>
                        <div><strong>Submitted:</strong> ${new Date(s.created_at).toLocaleDateString()}</div>
                        <div><strong>Address:</strong> ${s.address || ''}, ${s.city || ''}</div>
                        <div><strong>Status:</strong> <span class="badge badge-warning">${s.approval_status}</span></div>
                    </div>
                    <div id="detail-map" style="height:200px; border-radius:10px; border:1px solid var(--border); margin-bottom:16px;"></div>
                    <h4 style="margin-bottom:8px;"><i class="fas fa-plug" style="margin-right:6px;"></i> Chargers</h4>
                    <div class="table-responsive">
                        <table>
                            <thead><tr><th>#</th><th>Type</th><th>Wattage</th><th>Status</th></tr></thead>
                            <tbody>${chargerRows || '<tr><td colspan="4" style="text-align:center;color:var(--gray);">No chargers</td></tr>'}</tbody>
                        </table>
                    </div>
                `;

                // Init Leaflet on the detail map container
                setTimeout(function() {
                    if (detailMap) detailMap.remove();
                    const lat = parseFloat(s.latitude) || 27.7172;
                    const lng = parseFloat(s.longitude) || 85.3240;
                    detailMap = L.map('detail-map', { scrollWheelZoom: false }).setView([lat, lng], 14);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap contributors', maxZoom: 19 }).addTo(detailMap);
                    L.marker([lat, lng]).addTo(detailMap);
                    detailMap.invalidateSize();
                    detailMap.on('click', function() { detailMap.scrollWheelZoom.enable(); });
                    document.addEventListener('click', function(e) { if (!e.target.closest('#detail-map')) { if (detailMap) detailMap.scrollWheelZoom.disable(); } });
                }, 150);

                document.getElementById('station-detail-actions').style.display = 'flex';
                document.getElementById('modal-approve-btn').onclick = function() { doModalApprove(s.id); };
                document.getElementById('modal-reject-btn').onclick = function() { doModalReject(s.id); };
            })
            .catch(function() {
                document.getElementById('station-detail-content').innerHTML = `
                    <div style="text-align:center;padding:32px;color:#FF3B30;">
                        <i class="fas fa-exclamation-circle" style="font-size:48px;display:block;margin-bottom:16px;"></i>
                        <p>Failed to load station details.</p>
                    </div>`;
            });
    }

    function doModalApprove(id) {
        showConfirm('Approve this station?', function() {
            fetch(`/EE/api/stations.php?action=approve&id=${id || detailStationId}`, { method: 'POST' })
                .then(r => r.json()).then(function(data) {
                    if (data.status === 'success') { closeStationDetail(); loadSection(currentSection, true); }
                });
        });
    }

    function doModalReject(id) {
        var sid = id || detailStationId;
        showConfirm('Reject this station? A rejection reason is required.', function() {
            var reason = prompt('Reason for rejection:');
            if (reason) {
                fetch(`/EE/api/stations.php?action=reject&id=${sid}`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ reason: reason })
                }).then(r => r.json()).then(function(data) {
                    if (data.status === 'success') { closeStationDetail(); loadSection(currentSection, true); }
                });
            }
        }, { confirmLabel: 'Reject Station', confirmClass: 'btn-danger' });
    }

    // --- owner warnings (Users section; modal markup lives in the users fragment) ---
    function openWarnModal(ownerId, ownerName) {
        document.getElementById('warn-owner-id').value = ownerId;
        document.getElementById('warn-owner-label').textContent = 'Owner: ' + ownerName + ' — this warning is logged on their account.';
        document.getElementById('warn-reason').value = '';
        document.getElementById('warn-modal').classList.add('show');
    }

    function closeWarnModal() {
        document.getElementById('warn-modal').classList.remove('show');
    }

    function submitWarn() {
        var ownerId = parseInt(document.getElementById('warn-owner-id').value, 10);
        var reason = document.getElementById('warn-reason').value.trim();
        if (!reason) { showToast('A reason is required.', 'error'); return; }
        fetch('/EE/api/reviews.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'warn', owner_id: ownerId, reason: reason })
        }).then(function (r) { return r.json(); }).then(function (res) {
            if (res.status === 'success') {
                showToast(res.message || 'Warning issued.', 'success');
                closeWarnModal();
                loadSection('users', true);
            } else {
                showToast(res.message || 'Failed to issue warning.', 'error');
            }
        }).catch(function () { showToast('Network error — try again.', 'error'); });
    }

    // --- admin profile (admin_sections/profile.php) ---
    async function saveAdminProfile(event) {
        event.preventDefault();
        const form = document.getElementById('admin-profile-form');
        // Server mirrors these checks (admin_sections/profile.php) - fail fast client-side.
        var AV = window.AuthValidators || {};
        var nameV = (form.elements.name.value || '').trim();
        var phoneV = (form.elements.phone.value || '').trim();
        var currentPw = form.elements.current_password.value;
        var newPw = form.elements.new_password.value;
        var confirmPw = form.elements.confirm_password.value;
        if (AV.isLen && !AV.isLen(nameV, 2, 100)) { showToast('Name must be between 2 and 100 characters.', 'error'); return; }
        if (phoneV !== '' && AV.isValidPhone && !AV.isValidPhone(phoneV)) { showToast('Enter a valid Nepali phone number (e.g., +977 98XXXXXXXX).', 'error'); return; }
        if (newPw !== '' && newPw.length < 8) { showToast('New password must be at least 8 characters.', 'error'); return; }
        if (newPw !== '' && newPw.length > 128) { showToast('New password must be at most 128 characters.', 'error'); return; }
        if (newPw !== confirmPw) { showToast('New password and confirmation do not match.', 'error'); return; }
        if (newPw !== '' && currentPw === '') { showToast('Current password is required to change your password.', 'error'); return; }

        try {
            const response = await fetch('/EE/public/dashboard/admin_sections/profile.php', {
                method: 'POST',
                body: new FormData(form)
            });
            const data = await response.json();
            if (data.status === 'success') {
                showToast(data.message || 'Profile updated', 'success');
                form.elements.current_password.value = '';
                form.elements.new_password.value = '';
                form.elements.confirm_password.value = '';
            } else {
                showToast(data.message || 'Failed to save profile', 'error');
            }
        } catch (e) {
            showToast('Network error — try again.', 'error');
        }
    }

    function logout() {
        window.location.href = '../logout.php';
    }

    function toggleSidebar() {
        document.getElementById('sidebar').classList.toggle('active');
    }

    // Close sidebar on mobile when clicking outside
    document.addEventListener('click', function(e) {
        var sidebar = document.getElementById('sidebar');
        var menuBtn = document.getElementById('mobile-menu-btn');
        if (window.innerWidth <= 768 && sidebar.classList.contains('active') && !sidebar.contains(e.target) && !menuBtn.contains(e.target)) {
            sidebar.classList.remove('active');
        }
    });

    // Show mobile menu button on small screens
    function checkMobile() {
        var btn = document.getElementById('mobile-menu-btn');
        if (btn) btn.style.display = window.innerWidth <= 768 ? 'flex' : 'none';
    }
    window.addEventListener('resize', checkMobile);
    document.addEventListener('DOMContentLoaded', checkMobile);
</script>
<!-- Station Detail Modal (hidden by default) -->
<div id="station-detail-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center;">
    <div style="background:white; border-radius:16px; width:90%; max-width:720px; max-height:90vh; overflow-y:auto; box-shadow:0 8px 40px rgba(0,0,0,0.3); padding:28px; position:relative;">
        <button onclick="closeStationDetail()" style="position:absolute; top:16px; right:16px; background:none; border:none; font-size:24px; cursor:pointer; color:#8E8E93; line-height:1;">&times;</button>
        <div id="station-detail-content">
            <div style="text-align:center; padding:32px; color:#8E8E93;"><i class="fas fa-spinner fa-spin" style="font-size:48px; display:block; margin-bottom:16px;"></i><p>Loading details...</p></div>
        </div>
        <div id="station-detail-actions" style="display:none; margin-top:20px; padding-top:16px; border-top:1px solid var(--border); gap:12px; justify-content:flex-end;">
            <button class="btn btn-sm btn-secondary" onclick="closeStationDetail()">Cancel</button>
            <button class="btn btn-sm btn-primary" id="modal-approve-btn">Approve</button>
            <button class="btn btn-sm btn-danger" id="modal-reject-btn">Reject</button>
        </div>
    </div>
</div>

    <script>window.userRole='<?php echo $user_role; ?>';</script>
    <script src="../assets/js/admin-table-tools.js"></script>
    <script src="../assets/js/dashboard.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/dashboard.js'); ?>"></script>
</body>
</html>