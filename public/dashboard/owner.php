<?php
require_once '../../app/config/config.php';
require_once '../../app/helpers/Auth.php';
require_once '../../app/helpers/Csrf.php';

// Require owner login
Auth::requireUserType('owner');
Auth::requireProfileComplete(); // Google sign-up: unfinished profiles route to complete-profile.php

$user_id = Auth::getCurrentUserId();

// Server-side initial page — no flicker
$allowed = ['overview', 'analytics', 'invoices', 'stations', 'bookings', 'team', 'notifications', 'settings', 'support', 'profile'];
$page = in_array($_GET['page'] ?? '', $allowed) ? $_GET['page'] : 'overview';
// ponytail: project branding
$project_name = 'WattPulse';
$role_subtitles = ['admin' => 'Admin Portal', 'owner' => 'Station Owner Portal', 'driver' => 'Driver Portal'];
$user_role = Auth::getCurrentUserType();
$role_subtitle = $role_subtitles[$user_role] ?? 'Portal';

$db = getDB();

// Get owner details
$stmt = $db->prepare("SELECT * FROM owners WHERE id = ?");
$stmt->execute([$user_id]);
$owner = $stmt->fetch();

// Bell data — same scope rules as api/notifications.php (single source: Notifications helper)
require_once '../../app/helpers/Notifications.php';
$notif = Notifications::summary($db, $user_role, $user_id);
$unread = (int) $notif['unread_count'];

// Profile picture path (3-tier: uploaded file → Google avatar → default)
$profilePicPath = get_profile_picture_url($user_id, 'owner', $user['profile_pic'] ?? '');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Owner Dashboard - EV Charging Station</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(Csrf::token()); ?>">
    <script src="../assets/js/csrf.js"></script>
    <script src="../assets/js/validators.js"></script>
    <script>
        // showToast + logout defined early (head): section partials - server-rendered
        // below and AJAX-injected - reference these before dashboard.js and the
        // main script block at the end of <body> have parsed. Same early-availability
        // fallback pattern as login.php / register.php (dashboard.js redefines
        // showToast identically once it loads).
        function showToast(message, type, duration) {
            type = type || 'info';
            duration = duration || 4000;
            var container = document.getElementById('toast-container');
            if (!container) {
                container = document.createElement('div');
                container.id = 'toast-container';
                container.className = 'toast-container';
                document.body.appendChild(container);
            }
            var toast = document.createElement('div');
            toast.className = 'toast ' + type;
            toast.textContent = message;
            container.appendChild(toast);
            setTimeout(function () {
                toast.className = toast.className + ' toast-hiding';
                setTimeout(function () { if (toast.parentNode) toast.parentNode.removeChild(toast); }, 200);
            }, duration);
        }
        function logout() { window.location.href = '../logout.php'; }
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <style>
        /* Owner-specific overrides */
        /* .form-grid/.form-full/.form-control-group live in dashboard.css now
           (shared with the driver/admin profile forms). */
        .charger-config-row {
            display: flex; gap: 8px; align-items: center; margin-bottom: 8px;
        }
        .status-toggle {
            cursor: pointer;
            padding: 6px 12px;
            border-radius: var(--radius);
            border: 1px solid var(--border);
            background: var(--muted);
            font-size: 12px;
            font-weight: 600;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .status-toggle.active {
            background: #dcfce7;
            border-color: #bbf7d0;
            color: #166534;
        }
        .status-toggle.offline {
            background: #fef2f2;
            border-color: #fecaca;
            color: #991b1b;
        }
        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
        }
        .header-actions {
            display: flex;
            gap: 8px;
        }
        .btn-icon {
            background: var(--card);
            border: 1px solid var(--border);
            padding: 6px 10px;
            border-radius: var(--radius);
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            color: var(--muted-foreground);
        }
        .btn-icon:hover {
            background: var(--accent);
            border-color: var(--ring);
            color: var(--accent-foreground);
        }
        .chart-wrapper { height: 300px; position: relative; }
        .station-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--border);
        }
        .station-header h2 {
            font-size: 16px;
            color: var(--foreground);
            font-weight: 600;
        }
    </style>
</head>
<body class="role-owner">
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
        <!-- Profile/logout nav + pfp live in the sidebar only; the old duplicate
             header dropdown AND its leftover avatar square were removed -->
    </div>
</div>

<div class="dashboard-container">
    <!-- SIDEBAR -->
    <div class="sidebar" id="sidebar">
        <button type="button" class="sidebar-toggle-btn" id="sidebar-toggle" title="Toggle sidebar">
            <i class="fas fa-chevron-left"></i>
        </button>

        <div class="sidebar-inner">
            <div class="sidebar-profile">
                <img src="<?php echo htmlspecialchars($profilePicPath); ?>" alt="Profile" class="profile-pic" style="border-color: #34C759;">
                <div class="profile-name"><?php echo htmlspecialchars($owner['company_name']); ?></div>
            </div>

            <!-- Navigation Buttons -->
            <div class="sidebar-nav">
                <button type="button" class="nav-btn<?php echo $page === 'overview' ? ' active' : ''; ?>" data-section="overview" onclick="loadSection('overview')">
                    <i class="fas fa-chart-pie"></i> <span>Overview</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'analytics' ? ' active' : ''; ?>" data-section="analytics" onclick="loadSection('analytics')">
                    <i class="fas fa-chart-bar"></i> <span>Analytics</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'invoices' ? ' active' : ''; ?>" data-section="invoices" onclick="loadSection('invoices')">
                    <i class="fas fa-file-invoice-dollar"></i> <span>Invoices</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'stations' ? ' active' : ''; ?>" data-section="stations" onclick="loadSection('stations')">
                    <i class="fas fa-charging-station"></i> <span>My Stations</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'bookings' ? ' active' : ''; ?>" data-section="bookings" onclick="loadSection('bookings')">
                    <i class="fas fa-receipt"></i> <span>Bookings</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'reviews' ? ' active' : ''; ?>" data-section="reviews" onclick="loadSection('reviews')">
                    <i class="fas fa-star"></i> <span>Reviews</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'team' ? ' active' : ''; ?>" data-section="team" onclick="loadSection('team')">
                    <i class="fas fa-users"></i> <span>Team</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'notifications' ? ' active' : ''; ?>" data-section="notifications" onclick="loadSection('notifications')">
                    <i class="fas fa-bell"></i> <span>Notifications</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'settings' ? ' active' : ''; ?>" data-section="settings" onclick="loadSection('settings')">
                    <i class="fas fa-cog"></i> <span>Settings</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'support' ? ' active' : ''; ?>" data-section="support" onclick="loadSection('support')">
                    <i class="fas fa-question-circle"></i> <span>Support</span>
                </button>
                <button type="button" class="nav-btn<?php echo $page === 'profile' ? ' active' : ''; ?>" data-section="profile" onclick="loadSection('profile')">
                    <i class="fas fa-store"></i> <span>Company Profile</span>
                </button>
            </div>

            <!-- Logout Button -->
            <div class="sidebar-logout">
                <button type="button" onclick="logout()" class="logout-btn">
                    <i class="fas fa-sign-out-alt"></i> <span>Logout</span>
                </button>
            </div>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        <div id="content-area">
            <?php include "owner_sections/{$page}.php"; ?>
        </div>
    </div>
</div>

    <script src="../assets/js/modal.js"></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script>
        let currentSection = '<?php echo $page; ?>';
        let map = null;
        let stationMarker = null;
        let revenueChart = null;
        let kwhChart = null;

        function loadSection(sectionName, force = false) {
            // Guard: skip reload if already on this section (unless forced)
            if (!force && currentSection === sectionName) return;

            if (currentSection !== sectionName) {
                history.pushState(null, '', `?page=${sectionName}`);
            }

            currentSection = sectionName;
            const contentArea = document.getElementById('content-area');
            
            contentArea.innerHTML = `
                <div style="padding: 32px; text-align: center; color: #8E8E93;">
                    <i class="fas fa-spinner fa-spin" style="font-size: 48px; display: block; margin-bottom: 16px;"></i>
                    <p>Loading ${sectionName}...</p>
                </div>
            `;

        document.querySelectorAll('.nav-btn').forEach(btn => {
            btn.classList.remove('active');
            // Reset styles
            btn.style.background = '';
            btn.style.boxShadow = '';
            btn.style.borderColor = '';
        });

        const activeBtn = document.querySelector(`.nav-btn[data-section="${sectionName}"]`);
        if (activeBtn) {
            activeBtn.classList.add('active');
            // Apply green theme active style to match driver page
            activeBtn.style.background = 'linear-gradient(135deg, #34C759 0%, #20c997 100%)';
            activeBtn.style.borderColor = '#34C759';
            activeBtn.style.boxShadow = '0 4px 12px rgba(52, 199, 89, 0.4)';
            activeBtn.style.transform = 'translateX(4px)';
        }

            fetch('/EE/public/dashboard/owner_sections/' + sectionName + '.php')
                .then(response => {
                    if (!response.ok) {
                        throw new Error(`HTTP ${response.status}`);
                    }
                    return response.text();
                })
                .then(html => {
                    // Expired session: Auth::boot() 302s to login.php and fetch follows it
                    // transparently — never inject the login page into the dashboard.
                    if (html.includes('id="login-form"')) { window.location.href = '../login.php'; return; }
                    contentArea.innerHTML = html;
                    // innerHTML-inserted <script> tags never execute - recreate
                    // each one so section partials (support form etc.) hydrate
                    // on AJAX navigation without a manual page refresh.
                    contentArea.querySelectorAll('script').forEach(function (old) {
                        var s = document.createElement('script');
                        s.textContent = old.textContent;
                        old.replaceWith(s);
                    });
                    initializeSection(sectionName);
                })
                .catch(error => {
                    console.error('Failed to load section:', error);
                    contentArea.innerHTML = `
                        <div style="padding: 32px; text-align: center; color: #FF3B30;">
                            <i class="fas fa-exclamation-circle" style="font-size: 48px; display: block; margin-bottom: 16px;"></i>
                            <p>Failed to load this section</p>
                            <button onclick="loadSection('${sectionName}', true)" style="margin-top: 16px; padding: 8px 16px; background: #34C759; color: white; border: none; border-radius: 8px; cursor: pointer;">
                                Try Again
                            </button>
                        </div>
                    `;
                });
        }

        function switchFinancialView(period) {
            document.querySelectorAll('[id^="view-"]').forEach(b => { b.className = 'btn btn-sm btn-secondary'; });
            document.getElementById('view-' + period).className = 'btn btn-sm btn-primary';

            const mockData = {
                days:  { rev: [1200, 980, 1500, 2100, 1800, 2400, 1600], fee: [360, 294, 450, 630, 540, 720, 480], kwh: [120, 98, 150, 210, 180, 240, 160] },
                months: { rev: [45000, 52000, 48000, 61000, 55000, 72000], fee: [13500, 15600, 14400, 18300, 16500, 21600], kwh: [4500, 5200, 4800, 6100, 5500, 7200] },
                years: { rev: [520000, 580000, 650000], fee: [156000, 174000, 195000], kwh: [52000, 58000, 65000] }
            };
            var data = mockData[period];
            if (!data) return;

            if (revenueChart) revenueChart.destroy();
            if (kwhChart) kwhChart.destroy();

            var revCtx = document.getElementById('revenueChart').getContext('2d');
            revenueChart = new Chart(revCtx, {
                type: 'bar',
                data: {
                    labels: data.rev.map(function(_, i) { return period === 'days' ? 'Day ' + (i+1) : period === 'months' ? 'Month ' + (i+1) : 'Year ' + (i+1); }),
                    datasets: [
                        { label: 'Gross Revenue', data: data.rev, backgroundColor: 'rgba(52, 199, 89, 0.6)', borderColor: '#34C759', borderWidth: 1 },
                        { label: 'Platform Fee', data: data.fee, backgroundColor: 'rgba(255, 149, 0, 0.6)', borderColor: '#FF9500', borderWidth: 1 }
                    ]
                },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
            });

            var kwhCtx = document.getElementById('kwhChart').getContext('2d');
            kwhChart = new Chart(kwhCtx, {
                type: 'line',
                data: {
                    labels: data.kwh.map(function(_, i) { return period === 'days' ? 'Day ' + (i+1) : period === 'months' ? 'Month ' + (i+1) : 'Year ' + (i+1); }),
                    datasets: [{
                        label: 'kWh Consumed',
                        data: data.kwh,
                        backgroundColor: 'rgba(0, 122, 255, 0.1)',
                        borderColor: '#007AFF',
                        fill: true,
                        tension: 0.4
                    }]
                },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
            });
        }

        function initializeSection(sectionName) {
            if (sectionName === 'stations') {
                setTimeout(initLocationPickerMap, 200);
            }
            if (sectionName === 'financials') {
                setTimeout(function() { switchFinancialView('months'); }, 50);
            }
        }

        // Run once on initial page load for the pre-rendered section
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function() { initializeSection(currentSection); });
        } else {
            initializeSection(currentSection);
        }

        // Shared reverse-geocode → fills the register form's address/city inputs.
        // Also called once on form open for the default marker so the fields
        // never sit empty before the user interacts with the map.
        function geocodeToInputs(lat, lon) {
            fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${lat}&lon=${lon}`)
                .then(r => r.json())
                .then(data => {
                    const addrInput = document.getElementById('address-input');
                    const cityInput = document.getElementById('city-input');
                    if (addrInput) addrInput.value = data.display_name || '';
                    if (cityInput) cityInput.value = data.address.city || data.address.town || data.address.village || '';
                });
        }

        function initLocationPickerMap() {
            const mapPicker = document.getElementById('map-picker');
            if (!mapPicker) return;

            const latInput = document.getElementById('lat-input');
            const lonInput = document.getElementById('lon-input');
            
            let startLat = parseFloat(latInput.value) || 27.7172;
            let startLon = parseFloat(lonInput.value) || 85.3240;

            map = L.map('map-picker', { scrollWheelZoom: false }).setView([startLat, startLon], 13);
            
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '© OpenStreetMap contributors',
                maxZoom: 19
            }).addTo(map);

            map.on('click', function() { map.scrollWheelZoom.enable(); });
            document.addEventListener('click', function(e) { if (!e.target.closest('#map-picker')) { map.scrollWheelZoom.disable(); } });

            stationMarker = L.marker([startLat, startLon], {
                draggable: true
            }).addTo(map);

            stationMarker.on('dragend', function(e) {
                const position = stationMarker.getLatLng();
                latInput.value = position.lat.toFixed(6);
                lonInput.value = position.lng.toFixed(6);
                
                // Get location details via reverse geocoding
                geocodeToInputs(position.lat, position.lng);
            });

            map.on('click', function(e) {
                stationMarker.setLatLng(e.latlng);
                latInput.value = e.latlng.lat.toFixed(6);
                lonInput.value = e.latlng.lng.toFixed(6);
                
                // Trigger geocoding
                geocodeToInputs(e.latlng.lat, e.latlng.lng);
            });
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

        // --- stations.php (station & charger management) ---
        let chargerCount = 0;

        function toggleStationView(viewId) {
            if (!document.getElementById(viewId)) return; // stations section not in DOM (AJAX swap race)
            document.getElementById('list-view').style.display = 'none';
            document.getElementById('register-view').style.display = 'none';
            document.getElementById('chargers-management-view').style.display = 'none';
            document.getElementById(viewId).style.display = 'block';

            // The + Register button is redundant while the form (with its own
            // Cancel button) is open — hide it until we're back on the list.
            var regBtn = document.getElementById('register-station-btn');
            if (regBtn) regBtn.style.display = (viewId === 'list-view') ? '' : 'none';

            // Leaflet renders at the size its container was when initialized.
            // If the container was hidden (display:none), tiles only load partially.
            // Force a recalculation after the container layout is settled.
            if (viewId === 'register-view') {
                setTimeout(function() { if (map) map.invalidateSize(); }, 100);

                // Auto-add a default charger row so the form isn't empty
                if (document.querySelectorAll('.charger-config-row').length === 0) {
                    addChargerRow();
                }

                // Pre-fill address/city from the default marker position so the
                // fields don't look empty/disabled before the user touches the map.
                var addrEl = document.getElementById('address-input');
                var latEl = document.getElementById('lat-input');
                var lonEl = document.getElementById('lon-input');
                if (addrEl && !addrEl.value.trim() && latEl && lonEl) {
                    geocodeToInputs(latEl.value, lonEl.value);
                }
            }
        }

        function addChargerRow() {
            chargerCount++;
            const container = document.getElementById('chargers-builder-container');
            const row = document.createElement('div');
            row.className = 'charger-config-row';
            row.id = `charger-row-${chargerCount}`;
            // flex row so select/input/unit/delete sit on one line (children use flex:2/flex:1)
            row.style.cssText = 'display:flex; gap:8px; align-items:center;';
            row.innerHTML = `
                <select class="sort-select" style="margin: 0; flex: 2;" required name="charger_type_${chargerCount}">
                    <option value="DC Fast">DC Fast (CCS2)</option>
                    <option value="AC 22kW">AC 22kW Type 2</option>
                    <option value="AC 11kW">AC 11kW Type 2</option>
                    <option value="AC 7.4kW">AC 7.4kW Type 2</option>
                    <option value="GB/T Fast DC">GB/T Fast DC</option>
                </select>
                <input type="number" class="location-input" style="flex: 1;" aria-label="Wattage (kW)" placeholder="Wattage (kW)" min="1" max="350" required name="charger_wattage_${chargerCount}" value="22">
                <span style="align-self:center; font-size:13px; font-weight:600; color:var(--muted-foreground); white-space:nowrap;">kW</span>
                <button type="button" class="btn btn-danger" style="padding: 12px;" onclick="removeChargerRow(${chargerCount})">
                    <i class="fas fa-trash"></i>
                </button>
            `;
            container.appendChild(row);
        }

        function removeChargerRow(id) {
            const row = document.getElementById(`charger-row-${id}`);
            if (row) row.remove();
        }

        async function submitStation(event) {
            event.preventDefault();
            if (!document.getElementById('station-register-form')) return; // section swapped mid-submit
            const name = document.getElementById('name').value;
            const description = document.getElementById('description').value;
            const latitude = document.getElementById('lat-input').value;
            const longitude = document.getElementById('lon-input').value;
            const address = document.getElementById('address-input').value;
            const city = document.getElementById('city-input').value;

            // Server mirrors these checks (api/stations.php POST/PUT) - fail fast client-side.
            if (name.trim().length < 2 || name.trim().length > 150) { showAlert('Station name must be between 2 and 150 characters.', 'error'); return; }
            if (address.trim() === '' || address.trim().length > 255) { showAlert('Street address is required (max 255 characters).', 'error'); return; }
            if (city.trim() === '' || city.trim().length > 50) { showAlert('City is required (max 50 characters).', 'error'); return; }
            var latV = parseFloat(latitude), lonV = parseFloat(longitude);
            if (isNaN(latV) || latV < -90 || latV > 90 || isNaN(lonV) || lonV < -180 || lonV > 180) { showAlert('Invalid coordinates picked on the map.', 'error'); return; }

            const chargers = [];
            const container = document.getElementById('chargers-builder-container');
            const rows = container.querySelectorAll('.charger-config-row');
            if (rows.length === 0) {
                showAlert('Please add at least one charger to this station.', 'error');
                return;
            }
            var badWattage = false;
            rows.forEach(row => {
                const selects = row.querySelectorAll('select');
                const inputs = row.querySelectorAll('input');
                var wattV = parseFloat(inputs[0].value);
                if (isNaN(wattV) || wattV < 1 || wattV > 350) { badWattage = true; } // server: CHARGER_WATTAGE_MIN/MAX_KW
                chargers.push({ type: selects[0].value, wattage: inputs[0].value });
            });
            if (badWattage) { showAlert('Every charger wattage must be between 1 and 350 kW.', 'error'); return; }
            const data = { name, description, latitude, longitude, address, city, chargers };
            try {
                const response = await fetch('/EE/api/stations.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(data)
                });
                const result = await response.json();
                if (result.status === 'success') {
                    showAlert('Station submitted successfully for admin approval.', 'success');
                    loadSection('stations', true);
                    toggleStationView('list-view');
                } else {
                    showAlert(result.message || 'Failed to submit station.', 'error');
                }
            } catch (e) {
                console.error('Error submitting station:', e);
                showAlert('Network error. Try again.', 'error');
            }
        }

        async function manageStationChargers(stationId, stationName) {
            document.getElementById('manage-chargers-title').textContent = `Chargers for "${stationName}"`;
            toggleStationView('chargers-management-view');
            const body = document.getElementById('chargers-table-body');
            body.innerHTML = `<tr><td colspan="5" style="text-align:center;"><i class="fas fa-spinner fa-spin"></i> Loading...</td></tr>`;
            try {
                const response = await fetch(`/EE/api/stations.php?id=${stationId}`);
                const result = await response.json();
                if (result.status === 'success') {
                    body.innerHTML = '';
                    const chargers = result.data.chargers || [];
                    if (chargers.length === 0) {
                        body.innerHTML = `<tr><td colspan="5" style="text-align:center;">No chargers added yet.</td></tr>`;
                        return;
                    }
                    chargers.forEach(charger => {
                        const row = document.createElement('tr');
                        row.innerHTML = `
                            <td>#<strong>${charger.charger_number}</strong></td>
                            <td>${htmlspecialchars(charger.charger_type)}</td>
                            <td>${charger.wattage_kw} kW</td>
                            <td><span class="badge ${getChargerBadge(charger.status)}">${charger.status}</span></td>
                            <td>
                                <select onchange="updateChargerStatus(${charger.id}, this.value, ${stationId}, '${stationName}')" class="sort-select" style="margin: 0; padding: 4px 8px; font-size: 12px; width: auto; height: auto;">
                                    <option value="available" ${charger.status === 'available' ? 'selected' : ''}>Available</option>
                                    <option value="maintenance" ${charger.status === 'maintenance' ? 'selected' : ''}>Maintenance</option>
                                    <option value="offline" ${charger.status === 'offline' ? 'selected' : ''}>Offline</option>
                                    <option value="charging" ${charger.status === 'charging' ? 'selected' : ''} disabled>Charging (In Session)</option>
                                </select>
                            </td>
                        `;
                        body.appendChild(row);
                    });
                } else {
                    body.innerHTML = `<tr><td colspan="5" style="text-align:center; color:var(--danger);">${result.message}</td></tr>`;
                }
            } catch (e) {
                body.innerHTML = `<tr><td colspan="5" style="text-align:center; color:var(--danger);">Error loading details.</td></tr>`;
            }
        }

        function getChargerBadge(status) {
            if (status === 'available') return 'badge-success';
            if (status === 'charging') return 'badge-warning';
            if (status === 'maintenance') return 'badge-info';
            return 'badge-danger';
        }

        async function updateChargerStatus(chargerId, newStatus, stationId, stationName) {
            try {
                const response = await fetch(`/EE/api/stations.php?action=update_charger_status`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ charger_id: chargerId, status: newStatus })
                });
                const result = await response.json();
                if (result.status === 'success') {
                    manageStationChargers(stationId, stationName);
                } else {
                    showAlert(result.message || 'Failed to update status.', 'error');
                }
            } catch (e) {
                console.error(e);
                showAlert('Error updating charger status.', 'error');
            }
        }

        function deleteStation(id) {
            showConfirm('Are you absolutely sure you want to delete this station? All charger slots and related bookings will be deleted.', function() {
                doDeleteStation(id);
            }, { confirmLabel: 'Delete Station', confirmClass: 'btn-danger' });
        }

        async function doDeleteStation(id) {
            try {
                const response = await fetch(`/EE/api/stations.php?id=${id}`, {
                    method: 'DELETE'
                });
                const result = await response.json();
                if (result.status === 'success') {
                    showAlert('Station deleted successfully.', 'success');
                    loadSection('stations', true);
                } else {
                    showAlert(result.message || 'Failed to delete.', 'error');
                }
            } catch (e) {
                showAlert('Connection error.', 'error');
            }
        }

    

    function deactivateStation(id) {
        showConfirm('Deactivate this station? It will no longer be bookable, but all booking and payment history will be preserved.', function() {
            fetch('/EE/api/stations.php?action=deactivate&id=' + id, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: id })
            }).then(r => r.json()).then(data => {
                if (data.status === 'success') {
                    showAlert('Station deactivated.', 'success');
                    loadSection('stations', true);
                } else {
                    showAlert(data.message || 'Failed to deactivate.', 'error');
                }
            }).catch(() => showAlert('Connection error.', 'error'));
        }, { confirmLabel: 'Deactivate', confirmClass: 'btn-danger' });
    }

    function reactivateStation(id) {
        showConfirm('Reactivate this station? It will become bookable again.', function() {
            fetch('/EE/api/stations.php?action=reactivate&id=' + id, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: id })
            }).then(r => r.json()).then(data => {
                if (data.status === 'success') {
                    showAlert('Station reactivated.', 'success');
                    loadSection('stations', true);
                } else {
                    showAlert(data.message || 'Failed to reactivate.', 'error');
                }
            }).catch(() => showAlert('Connection error.', 'error'));
        }, { confirmLabel: 'Reactivate', confirmClass: 'btn-primary' });
    }

    function appealDeactivation(stationId) {
        // Create a support ticket appealing the deactivation
        var subject = 'Appeal: Station #' + stationId + ' Deactivation';
        var message = 'I would like to appeal the deactivation of my station (ID: ' + stationId + ').\n\n[Please explain why you believe this deactivation should be reversed]';
        fetch('/EE/api/support.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'create', category: 'station_approval', subject: subject, message: message })
        }).then(function(r) { return r.json(); }).then(function(data) {
            if (data.status === 'success') {
                showAlert('Appeal submitted. An admin will review your case.', 'success');
            } else {
                showAlert(data.message || 'Failed to submit appeal.', 'error');
            }
        }).catch(function() { showAlert('Network error.', 'error'); });
    }

    function htmlspecialchars(str) {
        var amp = '&' + 'amp;';
        var lt = '&' + 'lt;';
        var gt = '&' + 'gt;';
            var quot = '&' + 'quot;';
            var apos = '&' + '#039;';
            return str.replace(/&/g, amp).replace(/</g, lt).replace(/>/g, gt).replace(/"/g, quot).replace(/'/g, apos);
        }

        // --- bookings.php (session complete only — start is now driver-initiated) ---
        function completeSession(bookingId) {
            showConfirm('Complete charging session and generate billing receipt?', function() {
                doCompleteSession(bookingId);
            });
        }

        async function doCompleteSession(bookingId) {
            try {
                const response = await fetch(`/EE/api/bookings.php?id=${bookingId}`, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'complete_session' })
                });
                const result = await response.json();
                if (result.status === 'success') {
                    showAlert(result.message, 'success');
                    loadSection('bookings', true);
                } else {
                    showAlert(result.message || 'Operation failed.', 'error');
                }
            } catch (e) {
                console.error(e);
                showAlert('Error completing session. Try again.', 'error');
            }
        }

        // --- preset logo picker (profile form) ---
        function selectPreset(key, el) {
            var inp = document.getElementById('preset-input');
            if (!inp) return;
            if (inp.value === key) { inp.value = ''; el.style.borderColor = 'transparent'; return; } // click again = deselect
            inp.value = key;
            var imgs = document.querySelectorAll('.preset-picker img');
            for (var i = 0; i < imgs.length; i++) imgs[i].style.borderColor = 'transparent';
            el.style.borderColor = 'var(--primary)';
        }

        // --- reviews (Phase 2): flag a review on own stations ---
        var flagReviewId = 0;
        function flagReview(reviewId) {
            flagReviewId = reviewId;
            document.getElementById('flag-reason').value = '';
            document.getElementById('flag-modal').classList.add('show');
        }
        function closeFlagModal() {
            document.getElementById('flag-modal').classList.remove('show');
        }
        function submitFlag() {
            var reason = document.getElementById('flag-reason').value.trim();
            if (!reason) { showToast('A reason is required to flag a review.', 'error'); return; }
            var btn = document.getElementById('flag-submit');
            btn.disabled = true;
            fetch('/EE/api/reviews.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'flag', review_id: flagReviewId, reason: reason })
            }).then(function (r) { return r.json(); }).then(function (res) {
                btn.disabled = false;
                if (res.status === 'success') {
                    closeFlagModal();
                    showToast('Review flagged for moderation.', 'success');
                    loadSection('reviews', true);
                } else {
                    showToast(res.message || 'Could not flag review.', 'error');
                }
            }).catch(function () { btn.disabled = false; showToast('Network error — try again.', 'error'); });
        }

        // --- profile.php (owner profile form) ---
        async function saveProfile(event) {
            event.preventDefault();
            const form = document.getElementById('owner-profile-form');
            const formData = new FormData(form);

            // Server mirrors these checks (owner_sections/profile.php) - fail fast client-side.
            var AV = window.AuthValidators || {};
            var nameV = (form.elements.name.value || '').trim();
            var phoneV = (form.elements.phone.value || '').trim();
            var companyV = (form.elements.company_name.value || '').trim();
            var bankV = (form.elements.bank_account_number.value || '').trim();
            var bankNameV = (form.elements.bank_name.value || '').trim();
            var holderV = (form.elements.account_holder_name.value || '').trim();
            if (AV.isLen && !AV.isLen(nameV, 2, 100)) { showAlert('Contact person name must be between 2 and 100 characters.', 'error'); return; }
            if (companyV === '' || companyV.length > 150) { showAlert('Company name is required (max 150 characters).', 'error'); return; }
            if (AV.isValidPhone && !AV.isValidPhone(phoneV)) { showAlert('Enter a valid Nepali phone number (e.g., +977 98XXXXXXXX).', 'error'); return; }
            if (bankV !== '' && AV.isValidBankAccount && !AV.isValidBankAccount(bankV)) { showAlert('Bank account must be 5-20 digits.', 'error'); return; }
            if (bankNameV.length > 100 || holderV.length > 100) { showAlert('Bank name and account holder name are limited to 100 characters.', 'error'); return; }

            try {
                const response = await fetch('/EE/public/dashboard/owner_sections/profile.php', {
                    method: 'POST',
                    body: formData
                });
                const result = await response.json();
                if (result.status === 'success') {
                    showAlert(result.message, 'success');
                    setTimeout(function() { location.reload(); }, 500);
                } else if (result.error_code === 'upload_failed') {
                    showAlert('Failed to upload your company logo — your profile was NOT saved. Please try a JPG/PNG under 5MB.', 'error');
                } else {
                    showAlert(result.message || 'Failed to update profile.', 'error');
                }
            } catch (e) {
                console.error(e);
                showAlert('Error updating profile. Try again.', 'error');
            }
        }
    </script>
    <script>window.userRole='<?php echo $user_role; ?>';</script>
    <script src="../assets/js/dashboard.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/dashboard.js'); ?>"></script>
</body>
</html>
