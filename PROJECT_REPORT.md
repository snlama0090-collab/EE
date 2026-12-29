# EV Charging Station Finder — Project Architecture Report

> **Generated:** 2026-07-15  
> **Last updated:** 2026-12-27  
> **Project Root:** `d:/Xampp/htdocs/EE`  
> **Mode:** Read-only analysis

---

## 1. Executive Summary & Project Objective

### High-Level Purpose

This is a full-stack web application for **finding, booking, and managing EV charging stations**. It serves three distinct user types — **Drivers** (EV owners who book chargers), **Station Owners** (who register stations and manage charging sessions), and **Admins** (who moderate the platform). The application operates as a marketplace: drivers search for nearby stations on an interactive Leaflet map, pay a prepaid fee, and charge their vehicles; owners submit stations for admin approval, monitor charger statuses, and start/complete sessions; admins approve/reject stations, manage users, and view reports.

### Core Business Logic & Primary User Journeys

| Journey | Actor | Flow |
|---|---|---|
| **Registration** | Driver / Owner | Multi-step form → user type selection → account details → password → terms → POST to `api/auth/register.php` → redirect to login |
| **Authentication** | All roles | email + password → `api/auth/login.php` → session start via `Auth::startSession()` → dashboard redirect (role-based). Admin sign-in lives on a separate unlinked page (`admin-login.php`) that sets a session flag required by the login API |
| **Google OAuth** | Driver / Owner | Google One Tap → `api/auth/google.php` → verify token → find-or-create user → session start → dashboard redirect (new/provisional Google accounts and existing accounts without a phone re-route through `complete-profile.php` first). Admin Google sign-in additionally requires the session flag set by `admin-login.php` |
| **Find & Book** | Driver | Landing page → leaflet map → station cards with distance/battery details → modal with charger selection → `initiate_payment` → `confirm_payment` → booking held as `booked` (reservation fee paid); charging starts separately, driver-initiated, via `initiate_charging_payment` / `confirm_charging_payment` |
| **Charging Lifecycle** | Owner + Driver | `booked` → `pending_payment` (driver pays reservation fee) → `booked` (awaiting arrival) → `charging` (driver confirms charging payment) → `stopped`/`completed` (driver stops early or auto-completes via `SessionTicker`) → release charger |
| **Station Management** | Owner | Register station with location picker → add charger rows → submit for approval → admin approves → manage charger status (available/maintenance/offline) |
| **Admin Moderation** | Admin | Review pending stations → approve/reject with reason → manage users, reviews, and view reports |
| **Session Auto-Completion** | System | `SessionTicker` piggybacks on each booking API call → detects overdue sessions → calculates kWh/cost → marks as completed → releases charger |

---

## 2. Architecture & Tech Stack

### Language & Frameworks

| Layer | Technology | Notes |
|---|---|---|
| **Backend** | PHP 8.x (procedural + OOP) | No framework — vanilla PHP with simple autoload via `require_once` |
| **Frontend** | HTML5, CSS3, Vanilla JavaScript | No SPA framework — server-rendered PHP pages with AJAX partial loads |
| **Database** | MySQL 8.x via PDO | `ev_charging_db` with 18 tables |
| **Server** | Apache / XAMPP | `.htaccess` rewrite at root |

### Key Dependencies

| Dependency | Usage | Source |
|---|---|---|
| **Font Awesome 6.4** | Icons throughout (eye, car, plug, chart, etc.) | CDN |
| **Leaflet 1.9.4** | Interactive maps (station search, location picker, detail maps) | CDN + unpkg |
| **Chart.js 4.4.7** | Owner financial dashboards (revenue / kWh charts) | CDN |
| **Google Identity Services (GSI)** | OAuth 2.0 sign-in/up (One Tap) | CDN |
| **Nominatim (OpenStreetMap)** | Reverse geocoding for location detection | REST API |


### Database Schema Overview (18 tables)

```
users ──┬── favorites
         ├── bookings ──┬── charging_sessions
         │               └── payment_transactions
         ├── ratings_reviews ──── owner_replies
         └── support_tickets
               
owners ──┬── stations ──── chargers
         └── activity_logs

admins ────── activity_logs
               
remember_tokens (standalone — hashed, per user_type)
verification_tokens (standalone — OTP + password reset, per user_type)
login_attempts (standalone — brute-force throttle counters)
api_rate_limits (standalone — public-API rate limiter)
registration_otps (standalone — email verification codes)
```

---

## 3. File & Directory Structure Map

```
d:/Xampp/htdocs/EE/
│
├── .clinerules              # Agent behavior rules (ponytail mode active)
├── .htaccess                # Apache rewrite rules + tests/logs web-access deny
├── .env.example             # Template of every environment variable the app reads
├── Dockerfile / .dockerignore # PandaStack/Docker container build (php:8.2-apache)
├── composer.json / composer.lock # PHPMailer (OTP email) + phpdotenv (.env)
├── README.md / LICENSE
├── DEPLOYMENT.md            # PandaStack Docker deployment guide (env vars, volumes)
├── PROJECT_REPORT.md        # This file
├── COMBINED_AUDIT_REPORT_1.md / audit_notifications.md  # Historical audit snapshots
│
├── docs/
│   ├── privacy.php / terms.php # Live privacy/terms pages (linked from app)
│   ├── audit-report.md      # Historical audit record
│   └── diagrams/            # 10 report diagrams (drawio + mermaid sources + README)
│
├── app/
│   ├── config/
│   │   └── config.php       # App constants, Database singleton, helper functions
│   ├── helpers/
│   │   ├── ApiRateLimiter.php # Public-API rate limiter (dormant until ENV=production)
│   │   ├── Auth.php          # Session management, login/logout, access control
│   │   ├── Csrf.php          # Session-bound CSRF token mint/validate
│   │   ├── EsewaPayment.php  # eSewa ePay v2: signed checkout form + status-API verification
│   │   ├── Location.php      # Haversine distance calculation + nearby filtering (§6/§9.5)
│   │   ├── LoginThrottle.php # Two-layer brute-force protection (email+IP / IP-spray)
│   │   ├── Mailer.php        # OTP email sending (PHPMailer via Gmail SMTP)
│   │   ├── Notifications.php # Bell/notification scoping (single source)
│   │   └── SessionTicker.php # Auto-complete overdue charging sessions
│   └── logs/                 # (historical path; runtime logs rotate in /logs at project root)
│
├── api/
│   ├── _rate_limit.php      # Shared ApiRateLimiter bootstrap for public endpoints
│   ├── admin-export.php      # GET: admin CSV exports (users/orders/analytics/stations)
│   ├── bookings.php          # GET/POST/PUT/DELETE: full booking lifecycle (eSewa-aware, §20)
│   ├── nearby-stations.php   # GET: public no-auth station discovery (bounding box + Haversine)
│   ├── notifications.php     # GET/POST: role-scoped notifications, mark-all-read
│   ├── reviews.php           # GET/POST: reviews, public pagination, moderation actions
│   ├── stations.php          # GET/POST/PUT/DELETE: stations, chargers, admin actions
│   ├── stats.php             # GET: platform-wide statistics
│   ├── support.php           # GET/POST: support tickets + replies
│   └── auth/
│       ├── forgot-password.php # POST: generic password-reset link (cooldown, no enumeration)
│       ├── google.php        # POST: Google OAuth token verification + auto-register
│       ├── login.php         # POST: email + password authentication (throttled)
│       ├── otp.php           # POST: 6-digit OTP generation + verification (Gmail SMTP)
│       ├── profile-picture.php # GET/POST: avatar upload (GD re-encode) + presets
│       ├── register.php      # POST: driver/owner account creation
│       └── reset-password.php # POST: single-use hashed-token password reset
│       (api/auth/logout.php was DELETED — public/logout.php is the only logout path)
│
├── database/
│   └── schema.sql            # Full DDL for all 18 tables + sample data
│
├── public/
│   ├── index.php             # Landing page (role cards, map)
│   ├── login.php             # Login page (driver/owner tabs, email/password, Google One Tap)
│   ├── admin-login.php       # Admin portal sign-in — unlinked, full-URL-only; sets $_SESSION['admin_portal'] flag
│   ├── register.php          # 2-step registration (type selection → full form)
│   ├── forgot-password.php / reset-password.php # Token-based password reset flow
│   ├── complete-profile.php  # Post-Google profile completion (phone + terms gate)
│   ├── profile-picture.php   # Avatar upload + preset picker
│   ├── logout.php            # Logout + redirect
│   │
│   ├── assets/
│   │   ├── css/
│   │   │   └── dashboard.css # Dashboard layout, sidebar, cards, tables, modals, responsive
│   │   ├── js/
│   │   │   ├── admin-table-tools.js # Admin table search/export helpers
│   │   │   ├── auth.js        # Shared auth-form validation + password visibility toggle
│   │   │   ├── csrf.js       # Global fetch wrapper injecting X-CSRF-Token
│   │   │   ├── dashboard.js  # Sidebar, theme toggle, notification-bell polling
│   │   │   ├── landing.js    # Landing page interactivity (map, tabs, location)
│   │   │   ├── location.js     # Shared Haversine distance (single source of truth)
│   │   │   ├── modal.js      # Themed modal/alert/confirm system (IIFE)
│   │   │   └── validators.js  # Shared client validators (window.AuthValidators)
│   │   └── img/              # Static images (default avatar; presets/ + uploads/ gitignored)
│   │
│   └── payment/
│       └── esewa-return.php  # eSewa v2 callback (HMAC + status-API verified, idempotent)
│   │
│   └── dashboard/
│       ├── driver.php         # Driver dashboard shell (sidebar, map, booking modal)
│       ├── owner.php          # Owner dashboard shell (station management, charts)
│       ├── admin.php          # Admin dashboard shell (station moderation, users)
│       │
│       ├── sections/          # Driver dashboard content loaded via AJAX
│       │   ├── dashboard.php
│       │   ├── find-stations.php
│       │   ├── bookings.php
│       │   ├── receipts.php
│       │   ├── favorites.php
│       │   ├── notifications.php
│       │   ├── profile.php
│       │   └── support.php
│       │
│       ├── owner_sections/    # Owner sub-pages loaded via AJAX
│       │   ├── overview.php
│       │   ├── analytics.php
│       │   ├── invoices.php
│       │   ├── stations.php
│       │   ├── bookings.php
│       │   ├── financials.php
│       │   ├── reviews.php
│       │   ├── team.php
│       │   ├── notifications.php
│       │   ├── settings.php
│       │   ├── support.php
│       │   └── profile.php
│       │
│       └── admin_sections/    # Admin sub-pages loaded via AJAX
│           ├── overview.php
│           ├── analytics.php
│           ├── orders.php
│           ├── customers.php
│           ├── invoices.php
│           ├── stations.php
│           ├── users.php
│           ├── reviews.php
│           ├── reports.php
│           ├── profile.php
│           ├── notifications.php
│           ├── settings.php
│           └── support.php
│
├── scripts/
│   └── reset-admin-password.php # CLI-only developer tool: resets any admin's bcrypt password + wipes remember tokens + writes audit row
│
├── tests/
│   ├── integration_test.php  # cURL suite: 257 checks (lifecycle, payments, CSRF, throttling, §81 distance)
│   ├── cdp_paths_check.mjs   # headless-Chrome DOM/CSP verification
│   └── esewa_roundtrip_test.php # offline eSewa round-trip (12 checks)
│   (throwaway probes + cookie jars are gitignored — regenerated per run)
│
└── logs/                    # Runtime app.log (10 MB rotation, timestamped archives)
```

---

## 4. System Roles & User Types

### Implemented Roles

| Role | Database Table | Auth Guard Method | Redirect Target |
|---|---|---|---|
| **Driver** | `users` | `Auth::requireUserType('driver')` | `dashboard/driver.php` |
| **Owner** | `owners` | `Auth::requireUserType('owner')` | `dashboard/owner.php` |
| **Admin** | `admins` | `Auth::requireUserType('admin')` | `dashboard/admin.php` |

Additionally, a **Guest** (unauthenticated) role exists, which can only access `index.php`, `login.php`, and `register.php`. All other pages and API endpoints enforce authentication.

### Role Enforcement Points

1. **Auth.php** — `requireUserType($type)` (line 93) calls `requireLogin()` then checks `$_SESSION['user_type']`. If mismatch → HTTP 403 "Access Denied".

2. **Dashboard entry files** — Each dashboard file calls `Auth::requireUserType(...)` at the top:
   - `driver.php` line 6: `Auth::requireUserType('driver')`
   - `owner.php` line 6: `Auth::requireUserType('owner')`
   - `admin.php` line 5: `Auth::requireUserType('admin')`

3. **API endpoints** — `stations.php` and `bookings.php` call `Auth::requireLogin()` and then switch logic based on `Auth::getCurrentUserType()`. Each action validates the user type before execution (e.g., only drivers can `confirm_charging_payment`/`stop_session`, only owners can `complete_session`, only admins can `approve` stations).

4. **Admin sub-roles** — The `admins` table has a `role` column (`super_admin` / `moderator`) with granular permission flags (`can_approve_stations`, `can_manage_users`, `can_moderate_reviews`), though these are not yet enforced in the code — only basic `admin` user-type checks are in place.

### Session Security Mechanisms

- **Auth.php** `startSession()` (line 14): stores `user_id`, `user_type`, `login_time`, and `user_agent`
- **Auth.php** `isSessionValid()` (line 59): checks timeout (`SESSION_TIMEOUT` = 1 hour), User Agent match (hijacking detection)
- **Auto-logout**: `Auth.php` line 165 — on every page load, expired or invalid sessions are destroyed with redirect
- **"Remember Me"**: `generateRememberToken()` inserts a SHA-256 hashed token into `remember_tokens` with 30-day expiry; `verifyRememberToken()` validates and starts a new session
- **Password hashing**: `PASSWORD_BCRYPT` with cost 10 (`config.php` line 39)

---

## 5. Deep File-by-File Breakdown (Core Files)

### 5.1 `app/config/config.php`

**Purpose:** Application-wide constants, database connection singleton (`Database` class), and global helper functions.

**Key Elements:**
- `Database` class (line 100-146) — singleton PDO wrapper with `getInstance()`, `connect()`, `getConnection()`, `disconnect()`. Uses `PDO::ERRMODE_EXCEPTION` and `FETCH_ASSOC`.
- `getDB()` (line 153) — convenience global function returning a PDO connection.
- `hash_password()` / `verify_password()` (lines 174-182) — wraps PHP `password_hash`/`password_verify` with bcrypt.
- `sanitize()` (line 188) — `htmlspecialchars()` + trim, recursive for arrays.
- `validate_email()` / `validate_phone()` — email via `filter_var`, phone via regex `/^(?:\+977\s?)?9[78]\d{8}$/`.
- `json_response()` (line 227) — standardized JSON response output.
- `generate_token()` — `bin2hex(random_bytes(32))` for CSRF/remember tokens.
- `log_message()` — appends to file in `app/logs/`.

### 5.2 `app/helpers/Auth.php`

**Purpose:** Session management, login/logout, access control, "Remember Me" token handling.

**Key Functions:**
| Method | Line | Description |
|---|---|---|
| `startSession()` | 14 | Sets `$_SESSION` vars (`user_id`, `user_type`, `login_time`, `user_agent`); optionally sets 30-day remember cookie |
| `isLoggedIn()` | 31 | Checks `$_SESSION['user_id']` and `$_SESSION['user_type']` exist |
| `getCurrentUserId()` | 38 | Returns `$_SESSION['user_id']` or null |
| `getCurrentUserType()` | 45 | Returns `$_SESSION['user_type']` or null |
| `isUserType($type)` | 52 | Compares session type to argument |
| `isSessionValid()` | 59 | Checks timeout + User Agent consistency |
| `requireLogin()` | 83 | Redirects to login page if session invalid |
| `requireUserType($type)` | 93 | Calls `requireLogin()` then type-check; 403 on failure |
| `logout()` | 105 | `session_destroy()`, clears remember cookie, logs event |
| `generateRememberToken()` | 121 | Creates token, stores SHA-256 hash in `remember_tokens` |
| `verifyRememberToken()` | 136 | Looks up hash, starts session, deletes used token |

**Global auto-execution** (lines 159-174): Initializes session, validates on every load, and auto-logs in via remember cookie if available.

### 5.3 `api/auth/login.php`

**Purpose:** Authenticate user via email + password against the appropriate table (users/owners/admins) based on user type.

**Key Logic:**
- Line 33-41: Routes query to `users`, `owners`, or `admins` table depending on `user_type`
- Lines 34-42: `LoginThrottle::check()` brute-force gate runs BEFORE the credential query — returns HTTP 429 + `Retry-After: 900` when either layer trips, with a body identical whether or not the account exists (no enumeration leak)
- Line 47: `verify_password($password, $user['password'])` via bcrypt
- Line 54: `Auth::startSession($user['id'], $user_type, $remember)`
- On success: `LoginThrottle::reset($db, $email, $ip)` clears only this email+IP pair's failure rows
- Line 48: Failed attempts logged via `log_message('WARNING', ...)` plus `LoginThrottle::recordFailure()` into `login_attempts`

### 5.4 `api/auth/register.php`

**Purpose:** Create new driver or owner account with validated inputs.

**Key Logic:**
- Input validation: email (filter_var), password length (8–128, `PASSWORD_MIN_LENGTH`/`PASSWORD_MAX_LENGTH`), phone (regex), terms acceptance (empty `terms` rejected before the DB/OTP step)
- Line 39-48: Driver registration inserts into `users` with `car_model`, `car_full_capacity_kwh`
- Line 50-59: Owner registration inserts into `owners` with `company_name`, `bank_account_number`
- Line 70: Duplicate email detection via `PDOException` message matching `'Duplicate'`

**Notable:** Does NOT auto-login after registration — redirects user to `login.php` with success message.

### 5.5 `api/auth/google.php`

**Purpose:** Google OAuth sign-in/sign-up. Verifies ID token against Google's `tokeninfo` endpoint, then finds or creates user.

**Key Logic:**
- Line 23: Calls `https://oauth2.googleapis.com/tokeninfo?id_token=...` via cURL
- Line 45: Verifies `payload['aud']` matches `GOOGLE_CLIENT_ID`
- Lines 63-121: Per-user-type logic:
  - **Driver**: If existing → session start; if new → auto-register with random password, generic car model "Generic EV", 50 kWh capacity
  - **Owner**: If existing → session start; if new → auto-register with random password, `{$name} Enterprise` as company name, auto-approved
  - **Admin**: Cannot auto-register — must pre-exist; otherwise returns error
- Line 124: `Auth::startSession($user_id, $user_type, false)` — for existing accounts the session's `profile_complete` flag mirrors the DB row, with an empty `phone` treated as incomplete (those accounts re-enter the completion flow on next login); `Auth::requireProfileComplete()` (Auth.php:119-124) redirects dashboard access to `complete-profile.php` until completion, while password logins set no flag and are unaffected
- `complete_profile` action: validates name, phone (`validate_phone`) and terms acceptance server-side before the UPDATEs, which write `phone` and flip `profile_complete = TRUE`
- Line 130: Logs authentication to `activity_logs`

### 5.6 `api/bookings.php`

**Purpose:** Full booking CRUD with prepaid payment flow and driver-initiated session management.

**Key Endpoints:**
| Method + Action | Line | Description |
|---|---|---|
| `GET` | 19-48 | Fetch bookings (user-specific or owner-specific) |
| `POST / initiate_payment` | 61-153 | Driver submits charger ID → flat reservation fee → inserts `pending_payment` booking with `arrival_deadline` |
| `POST / confirm_payment` | 156-228 | Driver confirms reservation payment → status to `booked`, inserts first `payment_transactions` record (reservation fee) |
| `POST / confirm_charging_payment` | 205-296 | Driver arrives, confirms charging payment → transitions `booked` → `charging`, calculates fee from battery % + capacity + wattage, inserts second `payment_transactions` record (charging fee), creates `charging_sessions`, sets `session_ends_at` timer, logs `session_started` |
| `POST / initiate_charging_payment` | 298-347 | Driver requests cost quote for charging → returns `charging_cost`, `charge_time_minutes`, `kwh_needed` without mutating state |
| `POST / stop_session` | 349-396 | Driver stops active charging early → transitions `charging` → `stopped`, sets `payment_status = 'completed'` and `payment_amount = estimated_total_cost`, releases charger, logs `session_stopped` (no refund); updates station stats `total_bookings`/`total_revenue`/`total_kwh_consumed` on the actual end-battery kWh + base fee (2026-09-17 — previously only `complete_session`/SessionTicker counted stopped sessions) |
| `PUT / complete_session` | 421+ | Owner completes session → calculates kWh, cost, updates station stats, releases charger (sessions are started exclusively by drivers; owners only complete) |
| `DELETE` | 442-448 | Cancel booking (status → `cancelled`) |

**Queue Management:** Lines 80-109 — maximum 2 active bookings per charger; if 1 existing booking is `booked`/`pending_payment`/`charging`, new booking is rejected.

**Lazy Tick:** Line 17 calls `tickChargingSessions($db)` on every request.

### 5.7 `api/stations.php`

**Purpose:** Station and charger CRUD with location-based search and admin moderation.

**Key Endpoints:**
| Method + Query | Line | Description |
|---|---|---|
| `GET ?id=` | 13-87 | Station detail with chargers, active booking counts, bookable status, reviews |
| `GET ?lat&lng&radius` | 89-133 | Nearby stations: SQL bounding box pre-filter + Haversine post-filter via `Location::getNearbyLocations()` |
| `GET` (authenticated) | 136-181 | Owner's stations or all stations (admin) |
| `POST ?action=approve` | 198-206 | Admin approves station, logs to `activity_logs` |
| `POST ?action=reject` | 209-221 | Admin rejects station with reason |
| `POST ?action=update_charger_status` | 232-255 | Owner sets charger to available/maintenance/offline |
| `POST` (owner) | 257-306 | Create station + chargers in a transaction |
| `PUT` | 313-351 | Owner updates station details (resets to `pending` approval) |
| `DELETE` | 353-385 | Owner or admin deletes station |

### 5.8 `app/helpers/SessionTicker.php`

**Purpose:** Auto-completes overdue charging sessions. Called piggyback on every `api/bookings.php` request.

**Logic:**
- Query bookings where `status = 'charging'` AND `session_ends_at <= NOW()` (limit 10)
- For each overdue session:
  1. Calculate kWh consumed based on `car_full_capacity_kwh` and `battery_start_percent`
  2. Compute `electricity_cost` = kWh × `ELECTRICITY_RATE_PER_KWH` + `base_fee`
  3. Update `charging_sessions` with end time, end battery (100%), kWh, payment
  4. Update booking to `completed` with race-safe `WHERE status = 'charging'` guard
  5. Release charger (status → `available`)
  6. Update station stats (`total_bookings`, `total_revenue`, `total_kwh_consumed`)

### 5.9 `public/login.php`

**Purpose:** Login page with user type tabs (**driver/owner** — the admin tab was removed 2026-12-28; admin sign-in moved to the separate unlinked `admin-login.php`), email/password form, Google One Tap button.

**Key Functions:**
- `switchUserType(type)` — updates hidden input + active tab styling; `type === 'admin'` falls through to `'driver'` (the public page can never select admin)
- `handleLogin(event)` — async fetch to `api/auth/login.php`, handles loading state, redirects on success
- ~~`togglePasswordVisibility()` — hardcoded for `#password` / `#eye-icon`~~ removed 2026-09-14 — shared parameterized version now in `assets/js/auth.js`
- `handleGoogleSignIn(response)` — passes credential to `api/auth/google.php`, handles errors, re-renders Google button on failure

### 5.9a `public/admin-login.php`

**Purpose:** Admin portal sign-in — a standalone page deliberately **unlinked** from every public surface (index, login, footer, sitemap). Reachable only by typing the full URL. Added 2026-12-28.

**Security model:**
- Every GET sets `$_SESSION['admin_portal'] = true` — this flag is REQUIRED by `api/auth/login.php` and `api/auth/google.php` for `user_type = 'admin'`, so removing the public admin tab cannot be bypassed with direct API calls
- The flag survives login (`session_regenerate_id()` preserves `$_SESSION` data) and is wiped on expiry/logout — admins must return to this URL after session expiry
- Returns the same generic "Invalid credentials" error as a wrong password — never reveals the portal's existence
- Password-only: no Google One Tap button (admin Google sign-in still works via the API if the flag is set, but the portal page itself is password-only)
- `noindex, nofollow` meta tag — excluded from search engines
- Already-logged-in admins are redirected to `dashboard/admin.php`

**Key Functions:**
- `handleAdminLogin(event)` — async fetch to `api/auth/login.php` with `user_type: 'admin'`, CSRF token from page meta, redirect on success

**API enforcement** (in `api/auth/login.php` line 52-60 and `api/auth/google.php` line 258-265):
```php
if (empty($_SESSION['admin_portal'])) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid credentials']);
    exit;
}
```

### 5.10 `public/register.php`

**Purpose:** Two-step registration (type selection → form), supports both driver (with car details, battery, preferred charger) and owner (company, bank details, description).

**Key Functions:**
- `selectUserType(element, type)` — toggles driver/owner form sections, disables fields for inactive type
- `goToStep(step, skipPush)` — navigates between step 1 (type selection) and step 2 (form), updates progress bar; advancing pushes a `{wizardStep: 2}` history entry so browser Back works step-wise (popstate repaints; programmatic repaints pass `skipPush` to avoid double entries)
- `goBackToStep1()` — Back button from step 2 returns to role selection via `history.back()`; a reload on step 2 repaints step 2
- `handleRegister(event)` — validates password match, terms, length (8–128) via `AuthValidators`; POST to `api/auth/register.php`
- `togglePasswordVisibility(inputId, iconId)` — ~~parameterized version (not in login.php)~~ moved to `assets/js/auth.js` 2026-09-14, shared by both pages — supports both password and confirm-password fields

### 5.11 `public/dashboard/driver.php`

**Purpose:** Driver dashboard shell — sidebar navigation, Leaflet map, search, station booking modal, polling loop for active timers.

**Key Functions:**
- `loadSection(sectionName)` — AJAX loads section content, updates URL with `history.pushState`, handles errors with retry button
- `initMap()` — initializes Leaflet map, enables scroll-wheel zoom on click
- `detectLocation()` — uses Navigator Geolocation API, reverse geocodes via Nominatim
- `searchStations()` / `filterStations()` / `sortStations()` — station card filtering by distance, charger type
- `bookStation(stationId)` — creates modal with charger selector, calls `initiate_payment` (flat reservation fee); in simulated mode payment then renders via the SIMULATED-badged eSewa-styled checkout — `showEsewaCheckout()` (see §20)
- `startCharging(bookingId)` — opens battery % input modal, calls `initiate_charging_payment` for quote, then `confirm_charging_payment` to start session (charging fee also paid via `showEsewaCheckout()` in simulated mode)
- `confirmPayment(bookingId)` — POST to `confirm_payment`, starts polling
- `startPollingIfNeeded()` / `pollTick()` — polls every 12s for active bookings, updates live countdown timers
- `initCountdowns()` — wires `startCountdown()` to elements with `.countdown[data-countdown-to]`
- `startCountdown(targetIso, element, onExpire)` — live ticking countdown helper (M:SS format)
- `stopCharging(bookingId)` / `doStopCharging(bookingId)` — POST to `stop_session`, no refund
- `cancelBooking(id)` / `doCancelBooking(id)` — DELETE to `api/bookings.php`

### 5.12 `public/dashboard/sections/bookings.php`

**Purpose:** Driver bookings list with live countdown timers and session actions.

**Key UI Elements:**
- For `booked` status: shows **"Arrive in M:SS"** countdown from `arrival_deadline`, with Cancel and Start Charging buttons
- For `charging` status: shows **"Ends in M:SS"** countdown from `session_ends_at`, with Stop Charging button
- Countdowns use `.countdown[data-countdown-to]` attributes wired by `initCountdowns()` in `driver.php`
- Completed bookings show actual charge time and kWh consumed

### 5.13 `public/dashboard/owner.php`

**Purpose:** Owner dashboard — station registration with Leaflet location picker (draggable marker), charger management, booking completion oversight, financial charts.

**Key Functions:**
- `initLocationPickerMap()` — draggable marker on Leaflet map, reverse geocodes on drag/click
- `submitStation(event)` — collects form data + charger rows, POST to `api/stations.php`
- `manageStationChargers(stationId, stationName)` — AJAX load charger list with status dropdowns
- `updateChargerStatus(chargerId, newStatus, stationId, stationName)` — POST to `update_charger_status`
- `completeSession(bookingId)` / `doCompleteSession(bookingId)` — confirmation dialog → PUT `complete_session` (session start is driver-initiated; owner only completes)
- `switchFinancialView(period)` — Chart.js bar/line chart switching between days/months/years
- `deleteStation(id)` — confirmation + DELETE to `api/stations.php`

### 5.14 `public/dashboard/admin.php`

**Purpose:** Admin dashboard — station review/moderation with detail modal (Leaflet map, charger table), approve/reject flow.

**Key Functions:**
- `loadSection(sectionName)` — AJAX loads admin section partials
- `approveStation(stationId)` / `rejectStation(stationId)` — POST to `api/stations.php?action=approve|reject`
- `viewStationDetails(stationId)` — opens modal with Leaflet map, charger table, approve/reject buttons
- `doModalApprove(id)` / `doModalReject(id)` — confirm dialog → API call → close modal + reload section

---

## 6. Critical Workflows (Step-by-Step)

### 6.1 Driver Charging Lifecycle

```
1. DRIVER RESERVES CHARGER
   File: public/dashboard/driver.php → bookStation(stationId)
   - Modal with charger selector → POST /api/bookings.php { action: 'initiate_payment', charger_id }
   - Server inserts booking with status='pending_payment', base_fee = BOOKING_BASE_FEE, arrival_deadline = now + BOOKING_ARRIVAL_DEADLINE_MINUTES

2. DRIVER CONFIRMS RESERVATION PAYMENT
   File: public/dashboard/driver.php → confirmPayment(bookingId)
   - POST /api/bookings.php { action: 'confirm_payment', booking_id }  (simulated mode; in esewa mode the lookup-verified gateway callback completes this — see §20)
   - Server sets status='booked', payment_status='completed', inserts first payment_transactions row (reservation fee)
   - Driver can now cancel or start charging before arrival_deadline expires

3. DRIVER ARRIVES AND STARTS CHARGING
   File: public/dashboard/driver.php → startCharging(bookingId)
   - Step A: Modal asks for current battery % → POST { action: 'initiate_charging_payment' } to get quote
   - Step B: eSewa-styled checkout (`showEsewaCheckout()` in simulated mode — see §20) → POST { action: 'confirm_charging_payment', battery_percent }
   - Server transitions status='charging':
       * Calculates kWh_needed = (100 - battery_percent) / 100 * car_full_capacity_kwh
       * Calculates charge_time_minutes = ceil(kWh_needed / wattage_kw * 60)
       * Calculates charging_cost = kWh_needed * ELECTRICITY_RATE_PER_KWH
       * Sets session_ends_at = NOW() + 5 min buffer + charge_time_minutes
       * Updates car_current_battery_percent, calculated_charge_time_minutes
       * Sets charger status='charging'
       * Inserts charging_sessions record
       * Inserts second payment_transactions row (charging fee) with '-CHG' suffix
       * Logs activity_logs 'session_started' with plain-text details

4. LIVE COUNTDOWN TIMERS
   File: public/dashboard/driver.php → pollTick() + initCountdowns()
   - pollTick() runs every 12s while active bookings exist
   - For each booking card with [data-booking-id]:
       * Shows green "⚡ Charging — M:SS remaining" from session start
         (the orange "Owner connecting..." buffer phase — dead UI keyed on `buffer_ends_at`, never set by any API path — was removed from pollTick() entirely on 2026-09-14; see §7.3)
       * After session_ends_at: stops polling, reloads section (SessionTicker may auto-complete)
   - initCountdowns() wires startCountdown() to .countdown elements in bookings.php template
   - CORRECTION 2026-09-14 (live-verified in-browser): pollTick's green display above never rendered while the bug existed — its per-card guard early-returned on always-NULL `buffer_ends_at` on every tick (the bookings-page countdown ran solely via initCountdowns()); the guard now keys on `session_ends_at` and the display renders again on the dashboard section.

5. DRIVER STOPS CHARGING EARLY
   File: public/dashboard/driver.php → stopCharging(bookingId)
   - Confirmation dialog warns "NO REFUND"
   - POST { action: 'stop_session' }
   - Server sets status='stopped', payment_amount=estimated_total_cost, payment_status='completed'
   - Ends charging_sessions, releases charger to 'available'
   - Logs activity_logs 'session_stopped' with plain-text details

6. SESSION AUTO-COMPLETION (FALLBACK)
   File: app/helpers/SessionTicker.php → tickChargingSessions()
   - Triggered lazily on every api/bookings.php request
   - Finds bookings where status='charging' AND session_ends_at <= NOW()
   - Calculates kWh from car_full_capacity_kwh and battery_start_percent (assumes 100% end)
   - Updates charging_sessions and bookings to 'completed', releases charger, updates station stats
```

### 6.2 Authentication Flow

```
1. USER VISITS LOGIN PAGE
   File: public/login.php  (driver/owner — admins use the separate admin-login.php)
   - PHP: checks Auth::isLoggedIn() → redirects to dashboard if already authenticated
   - Render: login form with 2 user-type tabs (driver/owner), email input, password input with eye toggle, Google One Tap
   - Admin sign-in: type the full URL to public/admin-login.php — no links from any public page

1a. ADMIN VISITS THE ADMIN PORTAL PAGE (separate flow)
   File: public/admin-login.php
   - Every GET sets $_SESSION['admin_portal'] = true (the enforcement flag)
   - Render: standalone email/password form (password-only, no Google button, no links)
   - Already-logged-in admin → redirected to dashboard/admin.php

2. USER SUBMITS CREDENTIALS (email + password)
   File: public/login.php → function handleLogin(event) (line 256)
   - Validates email format (AuthValidators) + password not empty — deliberately NO password policy at login (legacy passwords stay valid)
   - Shows loading spinner, disables button
   - POST to /EE/api/auth/login.php with JSON body: { email, password, user_type, remember }

3. API HANDLES AUTHENTICATION
   File: api/auth/login.php
   - Reads JSON input, sanitizes fields
   - Brute-force gate FIRST: LoginThrottle::check() — if either layer trips → HTTP 429 + Retry-After: 900, identical response regardless of account existence or credential validity
   - Admin guard: user_type='admin' REJECTED unless $_SESSION['admin_portal'] is set (only admin-login.php sets it) — returns generic "Invalid credentials" without revealing the portal's existence
   - Routes query to correct table based on user_type (users/owners/admins) — line 33-42
   - Executes: SELECT id, password, name FROM {table} WHERE email = ? AND status = 'active'
   - If no user found OR verify_password() fails → logs warning, records failure row, returns { status: 'error', message: 'Invalid credentials' }
   - If success → calls Auth::startSession($user['id'], $user_type, $remember) — line 54, then resets this email+IP pair's throttle counter

4. SESSION IS ESTABLISHED
   File: app/helpers/Auth.php → startSession() (line 14)
   - Sets $_SESSION['user_id'], $_SESSION['user_type'], $_SESSION['login_time'], $_SESSION['user_agent']
   - $_SESSION['admin_portal'] survives the session_id regeneration (session data persists)
   - If remember flag → generates token, stores SHA-256 hash in remember_tokens table, sets 30-day cookie

5. RESPONSE SENT TO CLIENT
   File: api/auth/login.php (line 56-64)
   - Returns { status: 'success', data: { user_id, name, type } }

6. CLIENT REDIRECTS
   File: public/login.php → handleLogin() (line 314-323)  /  public/admin-login.php → handleAdminLogin()
   - On success → window.location.href = 'dashboard/{driver|owner}.php'  (from public login)
   - Admin → window.location.href = 'dashboard/admin.php'  (from admin-login.php)

7. DASHBOARD VERIFIES SESSION
   File: e.g., public/dashboard/driver.php (line 6) → Auth::requireUserType('driver')
   - Calls requireLogin() → isSessionValid() → checks login_time timeout and user_agent match
   - If invalid → redirects to login.php?session=expired (admins land on the public login which has no admin tab — they must re-type the admin-login.php URL)

SUBSEQUENT REQUESTS:
   File: app/helpers/Auth.php (lines 159-174)
   - Auto-executed on every page load: starts session, validates, auto-login from remember token
   - All API endpoints require Auth::requireLogin() / Auth::requireUserType()
```

### 6.3 Registration Flow

```
1. USER VISITS REGISTRATION PAGE
   File: public/register.php
   - PHP: checks Auth::isLoggedIn() → redirects if already logged in
   - Two-step UI: step 1 = user type selection (driver / owner), step 2 = full form

2. STEP 1: USER SELECTS TYPE
   File: public/register.php → function selectUserType(element, type) (line 492)
   - Updates hidden #user-type input
   - Toggles visibility of #driver-form / #owner-form
   - Disables inactive form fields via setFormFieldsState()

3. USER CLICKS "CONTINUE"
   File: public/register.php → function goToStep(2) (line 533)
   - Shows step 2, updates progress bar to 100%

4. STEP 2: USER FILLS FORM
   - Driver: name, email, phone, car model (datalist), battery capacity (dropdown + custom), preferred charger
   - Owner: name, company name, email, phone, bank account, description
   - BOTH: password, confirm password, terms checkbox

5. USER SUBMITS FORM
   File: public/register.php → async function handleRegister(event) (line 552)
   - Client-side validation:
     - If battery_capacity === 'other' → swaps custom value (line 560-567)
     - Passwords must match (line 577-579)
     - Password length 8–128 via AuthValidators / window.PW_CONFIG
     - Terms must be accepted (mirrored server-side in api/auth/register.php)
   - Shows loading state: "Creating account..."
   - POST to /EE/api/auth/register.php with JSON body

6. API CREATES ACCOUNT
   File: api/auth/register.php
   - Validates email (filter_var), password length (8–128), phone (Nepali regex), terms acceptance
   - If driver → INSERT INTO users (email, password, name, phone, car_model, car_full_capacity_kwh)
   - If owner → INSERT INTO owners (email, password, name, company_name, phone, bank_account_number)
   - Uses hash_password() (bcrypt, cost 10)
   - On duplicate email → returns "Email already registered"
   - Returns { status: 'success', message: 'Registration successful' }

7. CLIENT SHOWS SUCCESS, REDIRECTS
   File: public/register.php → handleRegister() (line 620-631)
   - On success → shows green success message "Account created successfully!"
   - After 2s delay → redirects to login.php?type={driver|owner}

8. Alternative: GOOGLE ONE-TAP REGISTRATION
   File: public/register.php → async function handleGoogleRegister(response) (line 679)
   - Passes credential + user_type to api/auth/google.php
   - Endpoint verifies token, auto-registers if new (with random password), starts session immediately
   - On success → new Google accounts and phoneless existing accounts land on complete-profile.php (name, phone, terms) before any dashboard — a Google signup cannot skip the phone + terms requirements
```

---

## 7. Schema & Data Model Notes

### 7.1 activity_logs.details Column

The `activity_logs.details` column is defined as `TEXT` in `database/schema.sql` (line 368). It stores plain-text notification messages across all roles:
- Driver notifications: `"Charging session started. Total cost: NPR X.XX (NPR 50.00 reservation + NPR Y.YY charging)."`
- Driver notifications: `"Charging stopped early. Payment already made is NOT refunded."`
- This supports notification rendering in `driver.php`, `owner_sections/notifications.php`, and `admin_sections/notifications.php` without JSON parsing.

**Update 2026-12-28:** a central `format_log_details()` helper in `config.php` now humanizes JSON payloads (e.g., `google_login` details `{"email":"...","user_type":"owner"}` → `"Email: x · User type: owner"`) before rendering. Applied in `Notifications::summary()` (covers all bell dropdowns) and all three notifications tables. Plain-text details pass through unchanged.

Three notification actions are actively written for driver-facing alerts: `session_started` (`api/bookings.php:283`), `session_stopped` (`api/bookings.php:385`), and `booking_expired` (`app/helpers/SessionTicker.php:43`). Each inserts into `activity_logs` scoped to the affected `user_id`, rendered by `sections/notifications.php`.

### 7.2 bookings.status ENUM

The `bookings.status` column includes six states (schema.sql line 184):
```sql
ENUM('booked', 'pending_payment', 'charging', 'completed', 'cancelled', 'stopped') DEFAULT 'booked'
```

- `stopped` is used exclusively for driver-initiated early session termination (`stop_session` action).
- `cancelled` is used for driver-initiated reservation cancellation before payment confirmation.
- `completed` is used for sessions that run to full estimated duration (via `complete_session` or `SessionTicker`).

### 7.3 buffer_ends_at Deprecation

The `buffer_ends_at` column (schema.sql line 180) is deprecated in the current implementation:
- It remains in the schema for backward compatibility but is never set by the current API.
- Timers and countdowns rely exclusively on `arrival_deadline` (reservation expiry) and `session_ends_at` (charging session expiry).
- ~~The polling logic in `driver.php` checks `buffer_ends_at` but will skip display if NULL, falling back to `session_ends_at` behavior.~~ **Corrected 2026-09-14:** pollTick()'s per-card guard keys directly on `session_ends_at` (the only check — not a fallback), and the dead `buffer_ends_at`-keyed "Owner connecting..." branch was removed from pollTick() entirely. Bug record: the old guard early-returned on always-NULL `buffer_ends_at` on every tick, so pollTick's live countdown display never rendered at all — presented as an "intentional fallback" but actually a silent no-op (live-verified in-browser, then fixed).

## 8. Financial Logic & Reporting

### 8.1 Payment Flow & Transactions

A single booking generates up to two `payment_transactions` records:
1. **Reservation fee** — inserted during `confirm_payment` (amount = `BOOKING_BASE_FEE`, transaction_id = `TXN{time}{booking_id}`)
2. **Charging fee** — inserted during `confirm_charging_payment` (amount = `kwh_needed * ELECTRICITY_RATE_PER_KWH`, transaction_id = `TXN{time}{booking_id}-CHG`)

Both rows have `status='completed'` and `currency='NPR'`.

### 8.2 Revenue Filtering Rule

All driver receipts, owner invoices, and admin financial reports must filter strictly on `payment_status = 'completed'` (not booking `status`). This ensures:
- `stopped` sessions (driver early termination) are counted in revenue because `booking.payment_status` is set to `'completed'`
- `cancelled` sessions are excluded because they never reach payment confirmation
- Only fully paid sessions contribute to financial totals

### 8.3 Cost Calculation

| Component | Source | Formula |
|---|---|---|
| Reservation fee | `BOOKING_BASE_FEE` config constant | Flat fee (NPR 50) |
| Charging cost | `ELECTRICITY_RATE_PER_KWH` × kWh needed | `(100 - battery_percent) / 100 * car_full_capacity_kwh * rate` |
| Total session cost | `base_fee + charging_cost` | Stored in `estimated_total_cost` after `confirm_charging_payment` |

**Resolved 2026-08-31 (audit #8):** `stop_session` now captures the driver's actual `end_battery_percent` and recalculates `charging_sessions.kwh_consumed` / `electricity_cost` on the real delta (record-accuracy only — the already-captured `payment_transactions` row is NOT modified; no refunds, matching existing policy). `complete_session` and `SessionTicker` are untouched — for sessions that run to full timer expiry, the 100%-end approximation remains reasonable.

## 9. Architectural Observations & Recommendations

### 1. ✅ Duplicate Password Toggle Logic — RESOLVED 2026-09-14

**Location:** `public/login.php` (line 348) and `public/register.php` (line 688)

~~Both files define a `togglePasswordVisibility()` function with nearly identical logic. `login.php` hardcodes element IDs (`#password`, `#eye-icon`) while `register.php` uses a parameterized version (`(inputId, iconId)`). The login version is brittle and cannot be reused for additional fields.~~ **Resolved 2026-09-14:** the shared parameterized version now lives in `assets/js/auth.js`; both inline copies were deleted.

~~**Recommendation:** Extract a single `togglePasswordVisibility(inputId, iconId)` into `assets/js/auth.js` (a new shared JS file) and include it on both pages. Update `login.php` to call it with the explicit IDs. This eliminates duplication and makes maintenance easier.~~ **Implemented exactly as recommended 2026-09-14** (both pages already loaded `auth.js`; login's button now calls `('password', 'eye-icon')`).

**Effort:** ~10 minutes. Low risk since it's isolated inline JavaScript.

---

### 2. ✅ CSRF Protection on API Endpoints — RESOLVED 2026-08-24

**Location:** `api/bookings.php`, `api/stations.php`, `api/notifications.php` (+ helper `app/helpers/Csrf.php`)

~~None of the POST/PUT/DELETE API endpoints validate a CSRF token.~~ **Implemented:** session-bound token minted in `Auth::startSession()`, validated via `hash_equals()` against the `X-CSRF-Token` header on every authenticated state-changing request; delivered through `<meta name="csrf-token">` + a global fetch wrapper (`public/assets/js/csrf.js`). Full design, exemptions table, and test coverage: **§13 below**. (Correction 2026-09-17: "every request" was briefly overbroad — the PUT branch of `api/bookings.php` shipped ungated on 2026-08-24 and was missed by the original sweep; gated 2026-09-17, see §13 Coverage.)

> Correction to this entry's original text: it claimed the session was isolated via `SESSION_COOKIE_SAMESITE = 'Lax'`, but those constants only configured the remember-me cookie — the session cookie ran on php.ini defaults until 2026-08-24, when `session_set_cookie_params()` was wired up in `Auth.php`.

---

### 3. ✅ Password Complexity / Validation Gaps — RESOLVED 2026-08-24

**Location:** `api/auth/register.php`, `public/assets/js/auth.js`, `public/login.php`

~~Config defined `PASSWORD_REQUIRE_UPPERCASE`/`PASSWORD_REQUIRE_NUMBERS` but nothing enforced them; registration only checked minimum length.~~ **Implemented:** the server now honors all three password flags (`PASSWORD_REQUIRE_SPECIAL_CHARS` remains intentionally `false`) plus `NAME_MIN_LENGTH`/`NAME_MAX_LENGTH` (2–100) — both previously dead config. Role fields gained real validation too: driver battery capacity must be > 0 and car model non-empty; owner company name non-empty and bank account digits-only (5–20). Client side mirrors everything: live ticking checklist under both password fields driven by a `window.PW_CONFIG` object injected from the same constants (can't drift), plus submit-time toasts; login's stale "6 characters" hint aligned to `PASSWORD_MIN_LENGTH`. **Superseded 2026-10-04:** the complexity flags were removed from config and enforcement entirely — the policy is now length-only (8–128) by audit decision; see the 2026-10-04 batch entry in §9.3.

Regression coverage: integration suite checks 44–48 — each rejection message asserted against the live endpoint (validation runs before the OTP gate, so no SMTP needed), with check 48 proving a fully valid payload still clears every rule and reaches the gate.

**Client layer unified (2026-08-24):** both auth forms now run under a shared declarative validation engine (`public/assets/js/auth.js`) with `novalidate` + inline `.field-error` messages and red borders on every field — including login's email format (previously native-browser-only) — with rules mirrored from the same server constants via an injected `window.PW_CONFIG`; behavior verified by a headless-Chrome DOM matrix across every field/rule (invalid AND valid cases), incl. focus-first-offender ordering and a real authenticated-login round-trip.

---

### 4. 🟢 Inline JavaScript in Every Page — No Centralized Module

**Location:** `public/driver.php`, `public/owner.php`, `public/admin.php`, `public/login.php`, `public/register.php`, `public/index.html`

Each dashboard page contains hundreds of lines of inline JavaScript (driver.php: ~500 lines, owner.php: ~450 lines, admin.php: ~200 lines). This prevents caching, bloats HTML responses, and makes it impossible to use modern JS tooling (linting, TypeScript, bundling). The only shared JS file is `assets/js/modal.js` (96 lines).

**Recommendation:** Incrementally refactor common logic into separate JS modules:
- `assets/js/auth.js` — login/register/Google handlers, ~~password toggle~~ (toggle shipped 2026-09-14: the shared `togglePasswordVisibility` now lives here; handlers remain inline)
- `assets/js/dashboard-base.js` — `loadSection()`, polling, logout, `showAlert`/`showConfirm` imports
- `assets/js/map.js` — Leaflet initialization, markers, geocoding
- `assets/js/booking-modal.js` — booking modal, payment flow

Leave role-specific code (owner charger management, driver polling, admin moderation) inline until the shared module foundation is stable.

**Effort:** ~4-6 hours for initial extraction. No functional change — purely organizational.

---

### 5. 🟢 Distance calculation: Haversine (chosen, consolidated, tested)

**Location:** `app/helpers/Location.php` (server), `public/assets/js/location.js` (shared client)

**Decision:** Distance between two places is calculated with the **Haversine great-circle formula** (Earth radius 6371 km), exposed as:
- Server: `Location::calculateDistance($lat1, $lon1, $lat2, $lon2)` + `Location::getNearbyLocations()` — used by `api/nearby-stations.php` and `api/stations.php`, with a SQL bounding-box pre-filter for performance.
- Client: shared `calculateDistance()` in `assets/js/location.js`, included on both the landing page (`index.php`) and driver dashboard (`driver.php`).

**Why Haversine:** city-scale discovery (Kathmandu Valley, ≤15 km radius), straight-line "as the crow flies" is what users expect, ~0.5% accurate, dependency-free, cheap. Alternatives rejected: Vincenty (millimeter ellipsoid precision — overkill), spherical law of cosines (floating-point cancellation on short distances — worse than Haversine), routing/distance-matrix APIs (driving distance ≠ straight-line; needs API key + latency — wrong abstraction for nearby discovery), MySQL spatial functions (adds spatial-index/schema dependency on a vanilla PDO DB). The SQL bounding box is a pre-filter only — Haversine corrects any imprecision as the final filter.

**Consolidation:** the same Haversine logic previously existed in three places (`Location.php`, `landing.js`, inline in `driver.php`). Extracted to a single `assets/js/location.js` and included on both pages — one edit point for any future formula change.

**Tests:** `tests/integration_test.php` §81 (checks 81a–81k) covers `calculateDistance()` (identical coords → 0, KTM↔Bha ≈11–13 km, KTM↔Pokhara ≈140–145 km, symmetry, null/non-numeric/empty validation) and `getNearbyLocations()` (radius filter, ascending sort, distance key populated, empty input).

**Effort:** ~30 minutes (extraction + tests + docs).

### 6. ✅ Hardcoded Currency Symbol and Pricing Values — RESOLVED 2026-12-27

~~**Location:** `app/helpers/Auth.php` line 53 — INR symbol `₹` in `format_currency()`.~~
~~`public/index.html` lines 227, 233, 239 — pricing section shows `₹20`, `₹8-12`, `₹50`.~~

**Resolved (doc-audit 2026-12-27):** `format_currency()` lives in `app/config/config.php` (~line 351) and outputs `'NPR ' . number_format($amount, 2)` — no `₹` remains anywhere in the codebase. The legacy `index.html` (with its `₹` pricing literals) was replaced by `index.php`, which has no pricing section at all. Every dashboard renders NPR through `format_currency()`. Audit-matrix issue #20 closed. Historical note: the original observation also misattributed the function to `Auth.php` — the doc-audit sweep corrected this.

---

### Summary of Recommendations

| Priority | Issue | Effort | Impact |
|---|---|---|---|
| 🔴 High | Duplicate password toggle logic ✅ DONE 2026-09-14 (see §9.1 / issue #18) | 10 min | Maintenance burden, brittle code |
| 🟡 Medium | No CSRF protection | 2-3 hrs | Security gap for state-changing operations |
| 🟡 Medium | Password rules not enforced server-side | 15 min | Config intent not honored |
| 🟢 Low | No centralized JS modules | 4-6 hrs | Code organization, caching, tooling |
| 🟢 Low | Wrong currency symbol | 30 min | Brand accuracy |

---

## 10. Development Progress & Milestones

### Dashboard Standardization (2026-07-20)

The platform was audited and refactored to align with a standardized **9-page dashboard architecture** across three roles.

#### 9 Core Pages

| # | Page | Admin | Station Owner | Driver |
|---|---|---|---|---|
| 1 | **Overview / Dashboard** | `overview.php` | `overview.php` | `dashboard.php` |
| 2 | **Analytics** | `analytics.php` | `analytics.php` | — |
| 3 | **Orders / Sessions** | `orders.php` | `bookings.php` | `bookings.php` |
| 4 | **Customers / Drivers** | `customers.php` | — | — |
| 5 | **Invoices & Billing** | `invoices.php` | `invoices.php` | `receipts.php` |
| 6 | **Users & Team** | `users.php` | `team.php` | — |
| 7 | **Notifications** | `notifications.php` | `notifications.php` | — |
| 8 | **Settings** | `settings.php` | `settings.php` | `profile.php` |
| 9 | **Help & Support** | `support.php` | `support.php` | `support.php` |

#### Files Created (10 new section files)

**Admin (6 new):**
- `admin_sections/analytics.php` — Platform-wide metrics (bookings, revenue, kWh, active sessions)
- `admin_sections/orders.php` — All platform bookings with status filters
- `admin_sections/customers.php` — EV driver database (separated from users.php)
- `admin_sections/invoices.php` — Payment transactions and billing records
- `admin_sections/notifications.php` — Activity log feed
- `admin_sections/support.php` — Help resources and system info

**Station Owner (5 new):**
- `owner_sections/analytics.php` — Owner-specific performance metrics
- `owner_sections/invoices.php` — Revenue logs with paid/pending summaries
- `owner_sections/team.php` — Staff management placeholder
- `owner_sections/notifications.php` — Owner-scoped activity feed
- `owner_sections/settings.php` — Company info and preferences
- `owner_sections/support.php` — Owner-specific help resources

**Driver (2 new):**
- `sections/receipts.php` — Completed session payment receipts
- `sections/support.php` — Driver help and FAQ

#### RBAC Sidebar Navigation Updated

| Dashboard | Nav Items | Pages |
|---|---|---|
| `admin.php` | 12 | Overview, Analytics, Orders, Customers, Invoices, Users, Stations, Reviews, Reports, Notifications, Settings, Support |
| `owner.php` | 10 | Overview, Analytics, Invoices, My Stations, Bookings, Team, Notifications, Settings, Support, Company Profile |
| `driver.php` | 7 | My Hub, Find Stations, Charging Sessions, My Receipts, Favorites, Profile, Support |

#### Data Scoping Patterns

- **Admin:** `SELECT *` — global platform-wide data
- **Station Owner:** `WHERE owner_id = :current_user_id` — station-scoped queries
- **Driver:** `WHERE user_id = :current_user_id` — self-scoped queries

#### Deliberate Omissions

CRM, SaaS subscription management, and advanced charting dashboards were deliberately omitted to maintain a lean architecture focused on the core EV charging marketplace functionality.

---

### Entry Page Zenith UI Alignment (2026-07-20)

#### Landing Page (`public/index.php`)
- **Converted from `.html` to `.php`** with PHP session redirect at top — authenticated users bypass landing and go straight to their role dashboard
- **Zenith CSS Integration:** Replaced `landing.css` with `assets/css/dashboard.css`. All styling uses CSS variables (`--background`, `--card`, `--primary`, `--foreground`, `--border`, `--radius`, `--muted-foreground`, `--header-height`)
- **Option 2 Topbar:** Fixed header with `WattPulse` brand title + `EV Charging Network` subtitle; Login (`.btn-sm .btn-secondary`) and Register (`.btn-sm .btn-primary`) buttons
- **2 Role Cards:** `.role-card` grid with Driver Hub and Station Owner Portal — each with contextual CTA buttons. ~~Admin Access card~~ removed 2026-12-28 (admin sign-in now on the unlinked `admin-login.php` only)
- **Responsive:** 3-column role cards → 1-column on mobile; feature grid 3→2→1; footer 4→2→1

#### Login Page (`public/login.php`)
- **Zenith Card Wrapper:** `.auth-card` uses `var(--card)`, `var(--border)`, `var(--radius)` — matches dashboard component styling
- **Dark Gradient Background:** `linear-gradient(135deg, var(--primary) 0%, #1a1a2e 100%)` consistent with dashboard theme
- **Dynamic Role Badge:** Updates to "Admin" / "Station Owner" / "Driver" on tab switch
- **Input-Group Password Toggle:** `.input-group` with `var(--muted-foreground)` icon — consistent with dashboard form styling

#### Registration Page (`public/register.php`)
- **Same `.auth-card` wrapper** for visual parity with login page
- **Role Selection:** Segmented control grid using dashboard CSS variables
- **Dual Password Toggles:** Both Password and Confirm Password fields use `.input-group` pattern
- **Progress Bar:** `var(--primary)` fill, matches dark theme

#### CSS Audit
- Note: the `.sidebar-collapsed` rules remain present in `dashboard.css` and are **live** — `dashboard.js` toggles the class on the dashboard container. An earlier draft of this report wrongly claimed they were pruned; corrected per audit item #23.
- All utility classes, layout variables, and responsive breakpoints preserved
- No visual regressions — only dead code removed

---

## 11. Cross-Role UI Leakage & System Architecture Audit

> **Audit Date:** 2026-07-21  
> **Source:** `COMBINED_AUDIT_REPORT_1.md` (merged static-review + Cline analysis passes)

### 9.1 UI Scoping Strategy

To prevent CSS and JS changes in one role's dashboard from breaking another, a **role-scoped body class** architecture was implemented:

| Role | Body Class | File |
|---|---|---|
| Admin | `<body class="role-admin">` | `public/dashboard/admin.php` |
| Station Owner | `<body class="role-owner">` | `public/dashboard/owner.php` |
| Driver | `<body class="role-driver">` | `public/dashboard/driver.php` |

This enables targeted CSS overrides without global pollution:

```css
.role-admin .sidebar { ... }
.role-owner .nav-btn.active { background: linear-gradient(135deg, #34C759 0%, #20c997 100%); }
.role-driver .station-card { ... }
```

**Dark mode isolation:** Each role stores its theme preference under a role-scoped localStorage key (`dashboard-theme-{role}`). The landing page explicitly resets `data-theme` on load to prevent dark mode bleed from any dashboard.

### 9.2 JavaScript Safety & Modularization

**Event listener guards:** All `addEventListener` calls in `landing.js` are wrapped in null-checks to prevent `TypeError` crashes when elements don't exist in the current page context:

```js
if (getLocationBtn) {
    getLocationBtn.addEventListener('click', () => { ... });
}
```

**localStorage key scoping:** Sidebar collapse and theme state are stored per-role:

| State | Key Pattern | Scope |
|---|---|---|
| Sidebar collapsed | `sidebar-collapsed-{role}` | Per-role, per-browser |
| Dark mode | `dashboard-theme-{role}` | Per-role, per-browser |

**Global function isolation:** `showToast()` remains a global utility but is guarded against missing DOM elements. `window.bookStation` and `window.fetchNearbyStations` from `landing.js` are namespaced to prevent accidental cross-script collisions.

### 9.3 Audit Findings & Vulnerability Matrix

The following table summarizes all findings from the combined audit, ranked by severity:

| # | Issue | Affected Files / Roles | Severity | Status |
|---|---|---|---|---|
| 1 | Payment system is entirely simulated — no real gateway integration | `api/bookings.php` | 🔴 Critical | Unresolved |
| 2 | Booking queue race condition (charger double-booking via missing `FOR UPDATE`) | `api/bookings.php` | 🔴 Critical | ✅ Resolved 2026-09-01 (FOR UPDATE added to the count query inside the existing transaction) |
| 3 | No brute-force / rate limiting on login despite config constants existing | `api/auth/login.php`, `app/config/config.php` | 🔴 Critical | Unresolved |
| 4 | No CSRF protection on any state-changing endpoint | All `api/*.php` endpoints | 🔴 Critical | ✅ Resolved 2026-08-24 (PUT gap in `api/bookings.php` found & closed 2026-09-17 — see §13 Coverage) |
| 5 | File upload validation trusts client-supplied `$_FILES['type']` | `dashboard/sections/profile.php`, `dashboard/owner_sections/profile.php` | 🔴 Critical | ✅ Resolved 2026-08-22 (`getimagesize()` validation + move failure checks implemented) |
| 6 | Owner can start charging sessions without payment (legacy `booked`-status path) | `api/bookings.php` | 🟠 High | ✅ Resolved 2026-08-22 (`start_session` removed entirely; charging exclusively driver-initiated and payment-gated) |
| 7 | Buffer/arrival timing inconsistent with config (`BOOKING_ARRIVAL_DEADLINE_MINUTES` vs hardcoded 5 min) | `api/bookings.php` | 🟠 High | Unresolved |
| 8 | kWh billing assumes every session charges to 100% — no end-battery input | `app/helpers/SessionTicker.php`, `api/bookings.php` | 🟠 High | ✅ Resolved 2026-08-31 (`stop_session` captures `end_battery_percent`, recalculates `charging_sessions` kWh/cost on actual delta; record-accuracy only — already-captured `payment_transactions` unchanged, no refunds. `complete_session`/`SessionTicker` untouched — 100% is a reasonable approximation for full-duration sessions) |
| 9 | Google OAuth auto-approves new owner accounts (bypasses admin moderation) | `api/auth/google.php` | 🟠 High | ✅ Resolved 2026-09-03 (INSERT now omits `approval_status`, falling through to schema default `'pending'` — same as the regular `register.php` path; all owner accounts now require admin approval) |
| 10 | AJAX session-expiry breaks silently — login page HTML injected into dashboard | `app/helpers/Auth.php`, `loadSection()` in all dashboards | 🟠 High | ✅ Resolved 2026-09-14 (loadSection()'s fetch handler now checks the response for the login-page marker (`id="login-form"`) before injecting and hard-redirects to login.php instead — driver/owner/admin dashboards; suite case 79: expired-session fragment fetch returns 302, no login HTML with 200) |
| 11 | Cascade-delete destroys financial history (no soft-delete on stations) | `database/schema.sql`, `api/stations.php` | 🟠 High | ✅ Resolved 2026-09-03 (hard DELETE blocked via 409 when station has booking/payment history; deactivate/reactivate actions added — deactivated stations hidden from public/booking flows but preserved with history intact in owner/admin views) |
| 12 | No audit trail for bookings or payments | `api/bookings.php` | 🟡 Medium | Unresolved |
| 13 | Server-side password complexity rules are dead config (never enforced) | `api/auth/register.php`, `app/config/config.php` | 🟡 Medium | **Resolved 2026-10-04** — complexity flags removed entirely by audit decision; policy is now length-only (8–128) enforced on register/reset; login is deliberately policy-free (legacy passwords stay valid). |
| 14 | Debug-mode errors leak raw exception text to client | `api/bookings.php`, `api/stations.php` | 🟡 Medium | Unresolved |
| 15 | No input length validation (`NAME_MAX_LENGTH` defined but never enforced) | `api/auth/register.php`, `api/stations.php` | 🟡 Medium | Unresolved |
| 16 | Google OAuth data run through `sanitize()` before storage (corrupts special chars) | `api/auth/google.php` | 🟡 Medium | ✅ Resolved 2026-09-14 (`sanitize()` removed from `$email`/`$name`/`$picture`; email is `trim()`'d only; storage is parameterized PDO and dashboards still `htmlspecialchars()` at render time) |
| 17 | Inconsistent use of `sanitize()` on string inputs | `api/bookings.php`, `api/stations.php` | 🟡 Medium | Unresolved |
| 18 | Duplicate password-toggle logic across login/register pages | `public/login.php`, `public/register.php` | 🟢 Low | ✅ Resolved 2026-09-14 (single parameterized `togglePasswordVisibility(inputId, iconId)` now lives once in `assets/js/auth.js`, shared by both pages; login.php's button calls it with `('password', 'eye-icon')`) |
| 19 | Native `alert()` still used in `searchStations()` instead of themed `showAlert()` | `public/dashboard/driver.php` | 🟢 Low | ✅ Resolved 2026-09-14 (`searchStations()` now calls `showAlert(..., 'error')`) |
| 20 | Currency symbol mismatch — `format_currency()` outputs `₹` (INR) instead of NPR | `app/config/config.php` | 🟢 Low | ✅ **Resolved 2026-12-27** — `format_currency()` outputs `NPR ` (config.php ~line 351); the `₹` pricing section died with the `index.html` → `index.php` rewrite. (The original finding had also misattributed the function to `Auth.php`.) |
| 21 | No timeout on Nominatim reverse-geocode calls (can hang UI) | `public/dashboard/driver.php`, `public/assets/js/landing.js` | 🟢 Low | 🟡 **Partial 2026-12-27** — `landing.js` now wraps its Nominatim call in a 10s `AbortController` timeout; the three reverse-geocode `fetch()`es in `driver.php` (`getDefaultLocationPlaceName`, `detectLocation`, `autoDetectLocation`) remain un-timed — pending |
| 22 | Log file has no rotation (`LOG_MAX_SIZE` defined but never enforced) | `app/config/config.php`, `app/helpers/Auth.php` | 🟢 Low | ✅ **Fixed 2026-08-29** — `log_message()` enforces the 10 MB cap: renames to a timestamped `app-*.log` archive (forensic history kept; newest 5 archives retained, older pruned) then appends fresh. Live-tested with a temporarily lowered threshold (417 KB log rotated to `app-20260829-154129.log`, clean restart verified). Caveat: PHP-native `error_log()` writes bypass the gate until the next `log_message()` call. |
| 23 | `PROJECT_REPORT.md` stale claim — `.sidebar-collapsed` CSS was reported as pruned but is still present in `dashboard.css` | `PROJECT_REPORT.md` (this file) | 🟢 Low | ✅ Fixed (documentation corrected) |
| 24 | `tests/` and `logs/` web-executable — destructive `tests/integration_test.php`, session cookie jars (.txt), and app logs all served over HTTP | `.htaccess` | 🟠 High | ✅ Resolved 2026-09-14 (path-scoped `RewriteRule ^(tests\|logs)(/|$) - [F,L]` + dual `<IfModule>` authz: modern `Require all denied` via `<If>` URI match, legacy `Order/Deny` fallback — holds whichever Apache authz module stack is loaded. Live-verified 403 on `tests/integration_test.php`, `tests/dc.txt`, `logs/app.log`; public pages unaffected. XAMPP httpd.conf loads both `mod_authz_core` and `mod_access_compat`) |

**Security hardening 2026-09-14 (post-audit batch) — CORRECTED 2026-09-23:** the batch's rate-limiter work is real (detailed below), but its headline claim — "`app/config/config.php` flipped to `ENV='production'` / `DEBUG=false`" — was **never true in committed history**. Git archaeology (`git log -G "define('ENV'" -- app/config/config.php`, blobs inspected): `'production'` existed only for ~2 hours on 2026-07-15 — introduced by `099d139` (4:51 PM), reverted the same day by `347c0d9` (6:45 PM) back to `'development'` — and the ENV define has not been touched by any commit since. The running config therefore remains `ENV='development'`; `DEBUG` was still `true` until 2026-09-23, when the never-consumed constant was removed entirely (dead code). Consequence: the `ApiRateLimiter` (skipped whenever `ENV !== 'production'`, `ApiRateLimiter.php:34/:92`) **remains dormant** in the running config. Loopback + RFC1918 private-range IPs are additionally exempt by design (`filter_var` with `NO_PRIV_RANGE|NO_RES_RANGE` + explicit `127.0.0.1`/`::1` checks) — this is a local XAMPP deployment not exposed to the public internet, and the integration suite fires hundreds of rapid calls from 127.0.0.1. The limiter's real enforcement path IS covered independently of the ENV constant: suite cases 74a-74f call `ApiRateLimiter::check()` with `$forceProduction=true`, exercising the 100 req/hour cap (disposable TEST-NET `203.0.113.x` IPs) and the exemption itself (case 74e: loopback seeded 100-over-cap stays `limited=false`). See **"Pre-deployment checklist"** below for the consolidated production flip.

**Security & UX hardening 2026-09-17 (post-audit batch):** (1) **PUT `/api/bookings.php` hardened** — `Csrf::validate()` added (the 2026-08-24 sweep missed this branch; §13 Coverage corrected) and the driver PUT body now whitelists `status` to `cancelled` only (every other transition is owned by a dedicated action: `confirm_payment`→`booked`, `confirm_charging_payment`→`charging`, `stop_session`→`stopped`, owner/ticker→`completed`). (2) **`stop_session` now updates station stats** — `total_bookings`/`total_revenue`/`total_kwh_consumed` increment on early-stopped sessions (mirrors `complete_session`, using actual end-battery kWh + base fee), closing the aggregate drift that had motivated the owner overview stat's live-COUNT switch — the live count stays; suite case 77b re-pointed to assert counter +1 per stop with the rendered stat decoupled from the counter. (3) **Dead code removed** — the duplicated owner-branch deactivate/reactivate block in `api/stations.php` (unreachable: the shared block exits on every path first) and a stray terminal-capture file at repo root (`t-Path apphelpersLoginThrottle.php`; was never git-tracked). (4) **`GOOGLE_CLIENT_ID` moved to `.env`** (`config.php` now reads `$_ENV['GOOGLE_CLIENT_ID'] ?? ''`; `.env.example` already documented the key) — deploys must set it or Google sign-in fails. (5) **Content-Security-Policy header** added to `.htaccess` (self + unpkg/cdnjs/jsdelivr for Leaflet/Font Awesome/Chart.js, accounts.google.com for GSI, Google Fonts, OpenStreetMap tiles + Nominatim; `unsafe-inline` required for script/style by the app's inline `onclick=` handlers and style attributes). (6) **Driver UX: "Save Station" prompt** on completed/stopped booking rows in the bookings section — one click, wired to the previously-dead `addFavorite()` helper → the existing CSRF-gated `sections/favorites.php` endpoint; skipped when the station is already favorited. Suite: 198/0 after re-pointing 77b. Flagged, deliberately NOT changed this batch: the `ENV='production'` claim in the paragraph above contradicts `config.php` (`ENV='development'`) — rate limiter remains dormant in dev; `owner_replies` remains schema-only/future.

**Auth data-integrity fix 2026-09-17 (follow-up):** `register.php` now writes `email_verified = TRUE` on both INSERTs (drivers `:127`, owners `:135`, mirroring `google.php`'s `TRUE`) — previously every password-registered account was created with the column at its `FALSE` default even though the OTP gate (`register.php:95-107`) had already proven the address; the seed INSERTs in `schema.sql` were made consistent and the live rows backfilled (backup: `_users_owners_pre_emailverified_backfill_20260917.sql`, kept local — contains hashes). **Investigated and deliberately deferred:** a post-registration resend/verify/re-verification flow (login gate + endpoints + UI) would be dead code today — no code path creates an unverified account (password = OTP-gated, Google = Google-verified); build it only if an email-change feature or admin-created accounts ever ship, and re-word the Mailer template copy (`Mailer.php:56-59`, currently "complete your registration") if it is.

**Google Sign-Up on register page (2026-09-21):** "Sign up with Google" added to the register wizard — divider + flicker-locked GIS slot (`min-height: 44px` reservation + ratchet `MutationObserver`, verbatim from login) at the bottom of step 1, before the Continue button; the active role tab carries into `api/auth/google.php`'s provisional find-or-create (driver/owner branches) and the existing `complete-profile.php` completion flow. **Backend required no changes** — the endpoint already auto-created provisional accounts for unknown Google emails, so this was a frontend-only wire-up of the previously orphaned `handleGoogleRegister` (now the `data-callback`). Register's `data-client_id` is sourced from the `GOOGLE_CLIENT_ID` env-backed constant; **login.php's copy is still hardcoded** — known inconsistency to unify later (deliberately deferred). `tests/cdp_paths_check.mjs` extended with a register-page GSI stage: button + rendered iframe verified on both role tabs, `handleGoogleRegister` binds the live `selectedUserType` (owner + driver via fetch spy), wrapper height monotonic (no flicker), zero CSP violations. Suite 198/0.

**Password reset flow SHIPPED (2026-09-23):** "Forgot password?" on login → `forgot-password.php` → `api/auth/forgot-password.php` issues a single-use 30-minute link (`verification_tokens`, `token_type='password_reset'`, SHA-256-stored — raw token only ever in the emailed URL; drivers + owners only, admins excluded) with a 60s per-identity cooldown; `reset-password.php` validates server-side before rendering, then `api/auth/reset-password.php` flips the password (`hash_password`, same bcrypt config) in a transaction, marks `is_used=TRUE`, wipes that identity's `remember_tokens`, redirects to login — no auto-login. Anti-enumeration: identical generic response for known vs unknown emails; mail-send failures log but do not change the response. New Mailer method `sendPasswordResetEmail()` (reset copy; `sendOtpEmail` untouched). Backend rides the long-dead `verification_tokens` table + the previously-unused `token_type='password_reset'` enum — no migration. Coverage: suite cases 80a-80j (CSRF 403s, no-enumeration equality, cooldown, reissue invalidation, full reset flip incl. login-old-fails/login-new-succeeds, expired + replay rejection, wrong-role pairing) + CDP forgot/reset UI stage (generic-message equality on both emails, invalid-token error card with no password field, live checklist, client-side mismatch block, success + redirect) — 208/0 suite, 0 CSP violations. Docs note: the "❌ Missing" password-reset rows in the external audit document (§3/§7) are now outdated; this file never claimed them missing.

**Auth hardening 2026-10-04 (8-fix audit batch):** all rows of `docs/audit-report.md` closed. (1) **Length-only password policy 8–128** — `PASSWORD_MAX_LENGTH` added to config; complexity flags removed by decision; enforced on register (`api/auth/register.php`) and reset (`api/auth/reset-password.php`), while login is deliberately policy-free (legacy passwords stay valid; empty-password rejected only). (2) **Server-side terms gate** — register rejects an empty `terms` field before the DB/OTP step; `api/auth/google.php`'s `complete_profile` rejects a missing one; Google's initial signup has no terms checkbox, so acceptance happens on `complete-profile.php`'s checkbox, which now sends `terms` in both the driver and owner payloads. (3) **Google phone requirement** — login SELECTs fetch `phone`/`profile_pic`/`profile_complete`; accounts without a phone re-enter the completion step (session `profile_complete=false` + `Auth::requireProfileComplete()` dashboard gate, Auth.php:119-124); `complete_profile` validates phone format server-side on both role UPDATEs. (4) **Shared validators** — new `public/assets/js/validators.js` (`AuthValidators`: email/gmail/phone regex + password bounds), with the bounds injected from the PHP constants via `window.PW_CONFIG` on every auth page so the client mirror cannot drift. (5) **Login/forgot/reset UX** — login validates email format + empty-password only with an Enter-key flow (email → password → submit) and no policy hint; forgot validates email before POST (same rule as the server); reset shows an 8–128 live length checklist, confirm-match indicator and eye toggles driven by `window.PW_CONFIG`. (6) **Signup back button** — register wizard pushes a `{wizardStep: 2}` history entry on advance, `popstate` repaints, Back from step 2 → role selection, Back from role selection leaves the page normally, and a reload on step 2 repaints step 2. Suite: **222 PASS / 0 FAIL**, including new checks 44c-44g (register password bounds + terms), 81a-81d (reset bounds), 82 (empty-password login), 83a-83c (Google completion phone/terms via zero-DB-write probes) and 84 (google.php source shape); the back button itself is client-only UX, not exercisable by the HTTP suite (same scope note as checks 70h-70k).

**Server-side field validation + profile settings batch (2026-09-23→2026-10-04):** `app/config/config.php` added shared constants (`BATTERY_MIN/MAX_KWH`, `CAR_MODEL_MAX_LENGTH`, `COMPANY_NAME_MAX_LENGTH`, `BANK_ACCOUNT_MIN/MAX_DIGITS`, `STATION_*_MAX_LENGTH`, `CHARGER_WATTAGE_MIN/MAX_KW`, `CHARGER_TYPES`) mirroring `database/schema.sql` column bounds so server and client layers cannot drift. `api/auth/register.php` / `api/auth/google.php` now validate driver battery/car-model and owner company-name using the new constants. `api/stations.php` gained `validate_station_fields()` used in both POST create and PUT update, plus charger type whitelist (`CHARGER_TYPES`) + wattage bounds (1–350 kW). All three profile pages (driver `sections/profile.php`, owner `owner_sections/profile.php`, admin `admin_sections/profile.php`) have role auth guard, method-scoped CSRF (`Csrf::validate()` on POST only — GET renders the form), server-side validation mirroring config constants, and current-password required for password change. `public/assets/js/validators.js` provides shared `AuthValidators` (`isLen`, `isValidPhone`, `isValidBankAccount`, `isNumInRange`) referenced by all three dashboards. Dashboards (`driver.php`, `owner.php`, `admin.php`) load `validators.js` and add client-side fail-fast validation calling `window.AuthValidators` + `showAlert`/`showToast`; zero console errors on fresh load. Suite: pending browser verification; no DB state mutation.

**Integration test suite (run after commit 97ea0fa): php `tests/integration_test.php` executed against local XAMPP deployment (Apache2.4 + MySQL, `ev_charging_db`, `.env` with `PAYMENT_DRIVER=simulated`). cURL-based assertions across 88 test cases + 246 sub-assertions spanning booking lifecycle, reviews, favorites, notifications, CSRF, throttling, registration validation, station validation, profile saves (driver/owner/admin), StopSession kWh-billing fix. **Result: 246 PASS / 0 FAIL** (most recent full re-run, 2026-12-27, `PAYMENT_DRIVER=simulated`, after the §81 distance-calculation tests: **257 PASS / 0 FAIL**). No automated test covers the "Save Station" button's show/hide condition (`empty($favorited[$station_id])` in `sections/bookings.php:154`); browser verification pending — zero-console-errors checklist for profile save, password changes, registration, station create/edit, and Save Station on unsaved vs already-saved stations requires in-browser or headless-Chrome/CDP harness (curl-only passes are insufficient for JS/DOM features per established rule).

### 9.3.1 Pre-Deployment Checklist (NOT yet done — this is a local XAMPP coursework deployment)

Consolidates the deployment blockers previously scattered across the audit findings, §5 security notes, and the 2026-09-14/23 entries above. **All items are REQUIRED before any public-facing deploy:**

1. **`app/config/config.php` → `define('ENV', 'production')`** — currently `'development'` (`:10`). Activates the API rate limiter for public IPs and silences PHP error display (`:105-113`). (The 2026-09-14 claim that this was already done was wrong — see the corrected entry above.)
2. **`SESSION_COOKIE_SECURE = true` + HTTPS termination** in front of the app (`config.php:53`, currently `false` — NOT coupled to ENV; session cookies travel in cleartext until flipped). `APP_URL` (`config.php:47`, hardcoded `http://localhost/EE`) must also point at the deployed origin.
3. **`.env` for the real environment**: `GOOGLE_CLIENT_ID` + `PAYMENT_DRIVER=esewa` (default `simulated`), mail credentials.
4. **`DEBUG` constant: removed 2026-09-23** — was defined (`config.php:11`) but consumed nowhere (dead code); nothing pending here.
5. **Secrets + persistence per `DEPLOYMENT.md`**: `.env` never committed; `public/assets/uploads/pfp/` requires a persistent volume (uploads are lost on redeploy otherwise); `logs/` ephemeral.
6. **Post-cutover verification**: re-run `tests/integration_test.php` and `tests/cdp_paths_check.mjs` against the deployed origin — rate-limiter cases 74a-f exercise enforcement via `$forceProduction=true` regardless of ENV, so they validate the limiter itself, not the deployment's ENV setting.

### 9.4 Persistent UI State Management

**Current model — Hybrid localStorage + Session:**

| State | Storage | Persistence | Scope |
|---|---|---|---|
| Sidebar collapsed | `localStorage` key `sidebar-collapsed-{role}` | Browser-only, per-role | Per-browser, survives refresh |
| Dark/light theme | `localStorage` key `dashboard-theme-{role}` + `<html data-theme>` attribute | Browser-only, per-role | Per-browser, survives refresh |
| Active dashboard section | URL query string (`?page=overview`) | Session-only | Per-tab, lost on navigation |
| User session | `$_SESSION` (server-side) | Session-only | Per-browser, expires after timeout |

**Planned — Database-backed UI preferences (future):**

A `user_ui_preferences` table is proposed to sync sidebar and theme state across devices:

```sql
CREATE TABLE user_ui_preferences (
    user_id INT NOT NULL,
    user_type ENUM('admin', 'owner', 'driver') NOT NULL,
    preferences JSON NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, user_type)
);
```

The JSON payload would store:
```json
{
    "sidebar_collapsed": true,
    "theme": "dark",
    "last_section": "overview"
}
```

**Sync strategy:**
1. On page load → read from `localStorage` (instant, no network)
2. On preference change → write to `localStorage` + POST to `/api/preferences.php` (async, fire-and-forget)
3. On login from new device → fetch from DB, merge into `localStorage`, apply

This avoids blocking UI paint on network requests while still providing cross-device sync.

### 9.5 Future Refactoring & Roadmap

#### Week 1 — Critical (blocking production deployment)

| Task | Files | Effort |
|---|---|---|
| Real payment gateway integration + signature verification | `api/bookings.php` | 2-3 days |
| Booking queue row-locking (`SELECT ... FOR UPDATE`) | `api/bookings.php` | 2-4 hours |
| Login rate limiting / brute-force protection | `api/auth/login.php`, new table or cache | 4-6 hours |
| CSRF tokens on all state-changing endpoints | All `api/*.php` + new middleware | 2-3 hours |
| ~~File upload content validation via `getimagesize()`~~ ✅ Done 2026-08-22 | `dashboard/sections/profile.php`, `dashboard/owner_sections/profile.php` | 1 hour |

#### Week 2 — High

| Task | Files | Effort |
|---|---|---|
| ~~Require payment before session start~~ ✅ Done 2026-08-22 (`start_session` removed; driver-initiated flow) | `api/bookings.php` | 1-2 hours |
| Fix buffer/arrival timing drift | `api/bookings.php` | 1 hour |
| ~~Real end-battery kWh billing~~ ✅ Done 2026-08-31 (`stop_session` captures end-battery %, recalculates charging_sessions; payment unchanged) | `api/bookings.php`, `public/dashboard/driver.php` | 2-3 hours |
| Owner stations default to `pending` regardless of signup method | `api/auth/google.php` | 30 min |
| ~~Fix AJAX session-expiry redirect~~ ✅ DONE 2026-09-14 (see issue #10) | `app/helpers/Auth.php`, `loadSection()` in all dashboards | 1-2 hours |
| Soft-delete stations instead of cascading | `database/schema.sql`, `api/stations.php` | 2-3 hours |

#### Week 3 — Medium

| Task | Files | Effort |
|---|---|---|
| Audit trail logging for bookings/payments | `api/bookings.php` | 2-3 hours |
| Server-side password complexity enforcement | `api/auth/register.php` | 30 min |
| Stop leaking raw exception messages | `api/bookings.php`, `api/stations.php` | 30 min |
| Input length validation | `api/auth/register.php`, `api/stations.php` | 30 min |
| ~~Stop `sanitize()`-ing OAuth payload data~~ ✅ DONE 2026-09-14 (see issue #16) | `api/auth/google.php` | 15 min |
| Normalize `sanitize()` usage | `api/bookings.php`, `api/stations.php` | 30 min |

#### Week 4 — Low / Polish

| Task | Files | Effort |
|---|---|---|
| ~~Extract shared password-toggle JS module~~ ✅ DONE 2026-09-14 (see issue #18) | `public/login.php`, `public/register.php`, new `assets/js/auth.js` | 30 min |
| ~~Replace `alert()` with `showAlert()` in driver search~~ ✅ DONE 2026-09-14 (see issue #19) | `public/dashboard/driver.php` | 15 min |
| Fix currency symbol to NPR | `app/config/config.php` | 15 min |
| Add AbortController timeout to Nominatim calls | `public/dashboard/driver.php`, `public/assets/js/landing.js` | 30 min |
| Implement log rotation | `app/helpers/Auth.php` | 30 min |

#### Template Layout Partials (Architecture)

To eliminate the triple-duplication of dashboard HTML, create role-scoped layout partials:

```
templates/
  ├── layout_admin.php
  ├── layout_owner.php
  ├── layout_driver.php
  └── layout_landing.php
```

Each contains the full `<head>`, `<body>`, sidebar, header, and footer with only the elements needed for that role. This ensures a CSS/JS fix applied to one role's layout automatically propagates to all roles without manual triple-application.

#### API-Level Data Scoping

All database queries in `api/stations.php` and `api/bookings.php` must enforce strict user-ID filtering:

| Endpoint | Current Scope | Required Scope |
|---|---|---|
| `GET /api/stations.php` (owner) | `WHERE owner_id = ?` | ✅ Already scoped |
| `GET /api/bookings.php` (driver) | `WHERE user_id = ?` | ✅ Already scoped |
| `GET /api/stations.php` (admin) | No filter (global) | ✅ Correct for admin |
| `DELETE /api/stations.php` | Owner or admin | ⚠️ Verify owner_id matches session before delete |

### 9.6 Overall Risk Assessment

| Category | Rating | Notes |
|---|---|---|
| **Authentication** | ✅ Solid | bcrypt, session timeout, user-agent check |
| **Authorization** | ✅ Consistent | Role guards applied across all endpoints |
| **Payments** | ❌ Not real | Blocks production readiness |
| **Concurrency safety** | ❌ Exploitable | Booking queue race condition under load |
| **CSRF hardening** | ✅ Closed 2026-08-24 (PUT gap closed 2026-09-17) | Session-bound tokens on all state-changing endpoints (§13); login/logout exemptions documented there |
| **File upload validation** | ❌ Still absent | Client-supplied data trusted — separate backlog item |
| **Financial integrity** | ⚠️ Weak | No audit trail, cascade-deletes destroy history, billing assumes ideal-case charging |

**Bottom line:** The application is further along than a prototype but is not production-ready. The payment simulation, concurrency gap, and file upload validation need to close before this touches real money or real users. (CSRF protection closed 2026-08-24 — see §13.)

---

## 10. Known Fragility — Relative API Paths (2026-08-23)

> **RESOLVED 2026-08-29:** all 24 remaining client-side fetch targets migrated to the root-absolute pattern — `public/dashboard/driver.php` (9), `owner.php` (5), `admin.php` (5), and the three support fragments + `complete-profile.php`/`register.php` (1 each, these were `APP_URL`-echoed and carried the origin-mismatch variant of the bug). Verified live from the browser: the old `../api/…` shape 404s from the canonical URL while `/EE/api/…` returns 200 from BOTH the canonical and rewritten shapes. Original finding: ~15 inline `fetch('../api/…')` calls across `public/dashboard/{driver,owner,admin}.php` only resolved correctly under rewritten short URLs; under canonical `/EE/public/dashboard/*.php` paths they broke exactly like the notification-bell bug (`dashboard.js` bell fetches had already been moved to root-absolute `/EE/api/…`, matching `auth.js`/`landing.js`).
>
> **Related fix (2026-08-23, server-side):** `APP_URL` in `app/config/config.php` still pointed at the nonexistent legacy directory `ev-charging-station`, sending expired-session redirects (via `app/helpers/Auth.php`) to a 404 — same URL-structure fragility, redirect layer instead of fetch layer. Now `http://localhost/EE`.
>
> **Known cosmetic issue (2026-08-23, Firefox only):** Google Sign-In shows minor intra-button visual churn specifically in Firefox — caused by Firefox's lack of full FedCM support forcing GIS into its legacy account-detection flow inside Google's own iframe. Confirmed non-functional (inert injected marker class on `<body>`, zero matching CSS rules anywhere) and confined to the button's reserved space (no page layout shift). Investigated and accepted as-is — outside our code's control, Google-owned rendering.
>
> **RESOLVED 2026-08-31: `.htaccess` AH00124 internal-redirect loops.** Root cause: the root rewrite rule `RewriteRule ^(.*)$ public/$1 [L]` had no guard against matching its own output, so any non-existent path under `/EE` (e.g. the deleted `api/auth/logout.php`) was rewritten to `public/...`, then re-matched and rewritten again to `public/public/...`, looping until Apache hit its 10-redirect limit and returned 500. Fix: added `RewriteCond %{REQUEST_URI} !^/EE/public/` before the existing `!-f`/`!-d` conditions so the rule stops firing once a URL is already inside `public/` — missing paths now return a clean 404. Verified: the deleted `api/auth/logout.php` returns 404 (was 500), all real pages (dashboard, login, assets, API) unaffected. Suite 30c expectation tightened from "not 302" to explicit `code === 404`.
>
> **Original finding (2026-08-24, pre-existing):** Apache's error log recorded `Request exceeded the limit of 10 internal redirects` episodes — at least once on 2026-08-23 (referer: `driver.php`) and again 2026-08-24 during integration-test runs, i.e. the fragility **predates the CSRF work**. Suspected cause was recursion between the rewrite rules and relative-path redirects; confirmed and fixed as above.
> **RESOLVED 2026-09-01 (recurring): Apache2.4 / MySQL managed-service startup.** The `Apache2.4` and `MySQL` Windows services were correctly installed (binary paths, `AUTO_START`, `LocalSystem` — all verified via `sc.exe qc`) but had **never once been successfully started as a service**. Every Apache launch since the project's first day was a raw `httpd.exe -d D:/Xampp/apache` binary spawn (the XAMPP control-panel default), and every MySQL launch was a raw `mysqld.exe`. A prior session (two sessions ago, 2026-08-29) believed it had "fixed" the service setup — the same elevation path was described — but the fix never actually took hold: the error log confirms zero service-started entries across the entire log history, only raw-binary command lines, plus two `(OS 5) Access is denied. : AH10014: Failed to open the 'Apache2.4' service` entries on 2026-08-29 proving the service control manager was never reachable from the non-elevated shell being used. Today's session discovered this via a fresh error-log investigation: the `Access is denied` was a UAC token-filtering issue — the user's token carries `BUILTIN\Administrators` as "deny-only" (standard UAC), so `Start-Service` and `sc.exe start` both fail with error 5. The service's security descriptor grants start/stop only to `SY` (LocalSystem) and `BA` (full Administrators). Resolution required genuine elevation: the user stopped the port-holding raw binaries (`Stop-Process`), then started both services from an elevated PowerShell prompt where the unfiltered admin token satisfies the `BA` ACE. Both services now show `STATE: 4 RUNNING` via `sc.exe query` and the app is reachable end-to-end (suite 126/126). **Note for future sessions:** starting these services without elevation will keep failing with `Access is denied` — there is no non-elevated path unless the service's security descriptor is explicitly modified via `sc.exe sdset` to grant the interactive user start/stop rights (one-time admin setup).
>
>
> **RESOLVED 2026-08-29: `api/auth/logout.php` open redirect - endpoint DELETED, not whitelist-patched.** Rationale: repo-wide sweep found ZERO callers (all four UI logout links target `public/logout.php`, which hardcodes `Location: index.php` and never carried the parameter in any committed version). Deleting dead code removes the vector outright; no validation logic was added to keep an unlinked endpoint alive. Suite guards: 30c (deleted endpoint must never reappear as a redirect) and 30d (public logout redirects in-app only). Original 2026-08-24 finding below, kept for the record.
> **Security backlog (2026-08-24): `api/auth/logout.php` open redirect.** The endpoint feeds `$_GET['redirect']` straight into `header('Location: …')` with no validation, allowing attacker-crafted post-logout redirects (phishing vector). Low severity, trivial fix: allowlist relative paths only (e.g. reject values starting with a scheme or `//`). Related context: the logout-CSRF exemption rationale lives in §13.

---

## 11. Remember Me — Token Rotation & Logout Hardening (2026-08-23)

The Remember Me checkbox was previously non-functional end-to-end: the token was stored hashed correctly, but the boot sequence ran the session-expiry bail **before** the auto-login hook (destroying the remember cookie on the exact path the feature targets), consumed tokens were never rotated, `logout()` left DB rows alive, and `public/logout.php` bypassed `Auth::logout()` entirely (hand-rolled session wipe — meaning Logout didn't actually log out).

**Now implemented** (`app/helpers/Auth.php`):
- **Ordered boot gate** — `Auth::boot()` runs on every request: valid sessions continue; stale sessions are wiped (session only) and offered a remember-me rescue; unrescuable stale sessions redirect to `?session=expired` exactly as before; plain guests fall through to the unchanged `requireLogin()`/`requireUserType()` gates.
- **Single-use tokens with rotation** — every successful auto-login consumes the old row and mints a fresh 30-day token + cookie. A stolen cookie dies the moment the legitimate client uses theirs.
- **Fail-closed liveness check** — auto-login validates the account still exists with `status='active'` in `users`/`owners`/`admins`; ghost accounts get their token row deleted and cookie cleared.
- **Logout wipes all devices** — `Auth::logout()` deletes every `remember_tokens` row for the identity; `public/logout.php` now routes through it.
- **Lazy expiry sweep** — expired rows purged opportunistically on remembered login.
- **UA guard hardened** — `HTTP_USER_AGENT` missing (non-browser clients) no longer emits a PHP warning into JSON response bodies; both sides of the comparison use null-coalescing.
- **Cookie flags** — HttpOnly + SameSite=Lax; `secure` intentionally `false` while on `http://localhost` (browsers drop Secure cookies over plain HTTP) — **must flip `SESSION_COOKIE_SECURE` when HTTPS is deployed**.

Regression coverage: integration suite checks 27–30b (unauthenticated/expired redirect targets, hash-at-rest proof, auto-login + rotation, replay rejection, tampered-token fail-closed, logout wipe).

---

## 12. Login Rate Limiting — Two-Layer Brute-Force Protection (2026-08-24)

Failed logins are now throttled via `app/helpers/LoginThrottle.php` backed by the new `login_attempts` table (`database/schema.sql` §16):

- **Layer 1 (email+IP pair):** ≥ `LOGIN_MAX_ATTEMPTS` (5) failures within `LOGIN_LOCKOUT_WINDOW` (900s) locks that pair.
- **Layer 2 (spray net):** ≥ `LOGIN_IP_MAX_ATTEMPTS` (20) failures across ALL emails from one IP locks the entire IP — catches multi-account password spraying.
- **Semantics:** thresholds are `COUNT(*) >= N` evaluated BEFORE the current failed attempt is recorded, so N wrong tries execute and request N+1 is the first 429 (approved interpretation of the design's off-by-one wording).
- Locked requests get HTTP 429 + `Retry-After: 900` and an account-existence-neutral body, whichever layer tripped and whether or not the submitted credentials were valid.
- Identity source is raw `$_SERVER['REMOTE_ADDR']` only — X-Forwarded-For is client-spoofable. Scope is `api/auth/login.php` exclusively; `google.php` untouched (OAuth abuse handled upstream).
- Successful login resets ONLY that email+IP pair's rows (never IP-wide — a reset must never launder an attacker's spray rows against other emails); every `check()` also lazily purges rows older than the window (no cron needed).
- Successes remain tracked only in `logs/app.log`; the table counts failures exclusively.
- Regression coverage: integration suite checks 31–37 + self-cleaning teardown (legit login at zero failures, pair lockout on 6th request, valid creds still blocked while locked, PDO-simulated window expiry, full-budget-after-reset proof, 20-row spray causing instant 429 of a brand-new email, pure-Layer-2 block of correct credentials). Cross-IP isolation is not runtime-testable from a single-host suite — covered by code review of the `ip_address = ?` WHERE clauses only.

---

## 13. CSRF Protection — Session-Bound Tokens (2026-08-24)
Every authenticated state-changing endpoint now requires a per-session token:

- **Minting:** `Auth::startSession()` sets `$_SESSION['csrf_token'] = generate_token(32)` — one choke point covers password login, remember-me rescue, and OAuth. Rotates per identity establishment, not per request (multi-tab/back-button safe).
- **Validation:** `app/helpers/Csrf.php::validate()` — timing-safe `hash_equals()` against the `X-CSRF-Token` header; failures return **HTTP 403** with `"Invalid security token. Please refresh the page and try again."` (deliberately distinct from 429/generic errors).
- **Coverage:** `api/bookings.php` (POST+PUT+DELETE — the PUT branch was missed by the original sweep and shipped ungated until 2026-09-17; its driver `status` body is additionally whitelisted to `cancelled`), `api/stations.php` (POST/PUT/DELETE — incl. admin approve/reject), `api/notifications.php` (POST).
- **Delivery:** `<meta name="csrf-token">` server-rendered in the three dashboard shells; `public/assets/js/csrf.js` wraps global `fetch()` so every same-origin non-GET call carries the header automatically — zero edits to the ~73 existing fetch call sites, with an explicit cross-origin guard so the token never leaves the origin.
- **Cookie hardening shipped alongside:** `session_set_cookie_params()` now applies `SESSION_COOKIE_SECURE/HTTPONLY/SAMESITE` to the **PHP session cookie itself** (previously those constants configured only the remember-me cookie — the session cookie ran on php.ini defaults).

### Accepted / deferred exemptions (reasoned, not oversights)

| Surface | Status | Reasoning |
|---|---|---|
| `api/auth/login.php`, `register.php`, `otp.php`, `google.php` | **PROTECTED 2026-08-29** | Pre-session synchronizer token. The old "no session exists pre-auth" premise was FALSE — Auth.php boots a PHP session for every request including guests — so `Csrf::token()` mints on the login/register pages, `csrf.js` injects `X-CSRF-Token`, and all four endpoints `Csrf::validate()`. Bundled: `session_regenerate_id(true)` at `startSession()` (OWASP renewal mandate; kills the stale-token replay window). Suite guards: 30e-30i (403-without-token on all four + positive login), 65-67 (google paths), 44b (register pass-through). |
| `api/auth/logout.php` | **RESOLVED 2026-08-29 - DELETED** | Endpoint removed (`git rm`): zero callers found repo-wide, open redirect eliminated by deletion. Supersedes the Deferred row below. Suite guards: 30c/30d. |
| `api/auth/google.php` | **PROTECTED 2026-08-29** | (Was: accepted exemption on upstream-credential grounds.) Now covered by the same pre-session token as login — provisional sign-in uses the guest token, completion uses the authenticated session token. |
| `public/logout.php` | **Accepted risk (reassessed 2026-08-29)** | GET-based logout: `SameSite=Lax` cannot block top-level GET navigations, so any site can force a logout. Harm is **denial-of-convenience only — no escalation path exists** (nothing sensitive is in-flight; esewa-return completes session-independently) — but one forged GET revokes remember-me on **all devices** (`Auth::logout()` wipes every token) and loses unsaved dashboard state. POST+token upgrade deferred; revisit only if forced-logout harassment manifests. (The old `api/auth/logout.php` row was removed with that file on 2026-08-29 — open redirect, zero callers.) |
| GET endpoints (`stats.php`, `nearby-stations.php`, all reads) | Out of scope by definition | CSRF targets state changes. |

Regression coverage: integration suite checks 38–43 (meta-token delivery through real shell HTML, valid-token acceptance, missing/tampered rejection with distinct message, foreign-session token binding, login-without-token regression, GET scope guard).

---

### Profile-picture upload: CSRF closure + compression + deferred items (2026-08-29)
- **CSRF gap closed:** both profile endpoints (driver avatar `sections/profile.php`, owner logo `owner_sections/profile.php`) were authenticated state-changing POSTs **outside** the CSRF gate (missed by the original sweep). Now `Csrf::validate()` on both — **method-scoped to POST only** (the initial unconditional placement 403'd the GET fragment-render and broke dashboard profile loading for ~1h; see the §17 incident entry 2026-08-29 and suite guards 38c/38d). The dashboards' `csrf.js` already injects the token on the existing FormData posts, so the UI is unaffected. Proven live: valid shell token -> success; wrong token -> 403.
- **Image compression shipped:** GD enabled (`php.ini` `extension=gd` was commented out; Apache restarted) + new `resize_profile_image()` helper in config.php: max 512px (never upscales), quality-82 JPEG re-encode, transparency flattened onto white. Wired into both upload blocks with a no-regression fallback (GD failure -> raw move + WARNING log). GIF animation dropped by design (accepted tradeoff). Live-proven through the real endpoint: 2000x1500 PNG (45 KB) stored as 512x384 JPEG (3.9 KB) — also fixes the fixed-name extension lie (`.jpg` now always holds a real JPEG).
- **Reviews Phase 1 SHIPPED (2026-08-29):** drivers can rate (1-5) + review (≤1000 chars) a station after a finished charging session (status `completed` OR `stopped`), one review per booking (UNIQUE backstop + friendly pre-check + FOR UPDATE/23000 race handling) via new `api/reviews.php`. `stations.average_rating` (previously a dead column; find-stations hardcoded a fake 5.0) is recalculated app-side in the same transaction and find-stations now displays the real value. Read side: `GET api/reviews.php?station_id=` (deliberately token-free — see the CSRF design decision in-file) renders in the `bookStation` modal with `escapeHtml()` on user_name/comment (XSS payload stored raw, escaped at render — suite 19c). Booking history shows a server-side-driven **Rate** button only on finished, not-yet-reviewed rows. **24-hour review window (2026-08-31):** a driver must submit their review within 24h of the session ending (`updated_at` — the terminal-state timestamp for both `completed` and `stopped`; `session_ends_at` is deliberately NOT used since `stop_session` never updates it for early-stopped sessions). The API rejects expired attempts with "The 24-hour review window for this session has closed" and the Rate button query applies the same window so the button disappears on expiry (suite 19l). **Modal styling (2026-08-31):** the review, flag-reason, and warn modals were restyled from ad-hoc inline styles to the established `.modal-overlay`/`.modal-box` + `.show` class pattern (matching the bookStation flow) for visual consistency across the app. Deferred to later phases: admin moderation/flagging (schema columns already present), public/landing exposure, review-list pagination.
- **Signup-time upload SHIPPED (2026-08-29, same day):** optional file input on `register.php` (rides the multipart final POST after OTP verification — the account is created in that request, so `lastInsertId()` names the file; no staging needed) and `complete-profile.php` (provisional account already exists — filename from the session id). Both via `resize_profile_image()` with the same validation trio; register wraps it in the transaction so a failed image rolls the whole account back (no orphans); google.php fails early BEFORE the profile UPDATEs (provisional account untouched). `auth.js completeRegistration` + complete-profile's fetch switch to FormData when a file is selected — the JSON path is byte-identical otherwise. E2E-proven: register multipart (account + 512×384 JPEG stored), invalid-image rollback (no account), google-complete multipart via forged provisional session. The CSRF gates added earlier today are body-type agnostic (`csrf.js` injects the header on FormData identically).
- **Reviews Phase 2 SHIPPED (2026-08-31):** owner review visibility + flagging, admin moderation queue, owner warnings. New `owner_sections/reviews.php` (+ Reviews nav) — owners see all reviews on their stations (flagged-first) and can flag with a required reason (≤255, `flag_reason`); **flagged reviews stay publicly visible until an admin acts** (fairness: a single flag must not enable silencing legitimate criticism). `api/reviews.php` restructured to role-routed actions — GET owner list (token-free, same design decision as Phase 1), POST `flag` (owner-only, station-ownership check, one-flag guard, author notification), POST `moderate` (admin-only, gated on `admins.can_moderate_reviews` — finally given its named purpose; `remove` = soft-delete `is_deleted` + in-transaction `average_rating` recalc + author/owner notifications; `dismiss` = unflag + owner notification), POST `warn` (admin-only, same gate; `owners.warning_count++` — **schema ALTER executed 2026-08-31** (additive TINYINT default 0, backup `_owners_post_warn_alter_20260830.sql` round-trip verified) — plus `owner_warning` activity row). Admin side: queue flagged-first with Owner + Flag Reason columns and Remove/Dismiss actions (`admin_sections/reviews.php`); Users section gains a Warnings column + Warn action (`users.php` + admin shell `openWarnModal/submitWarn`). Verified end-to-end in the real browser (flag → queue → remove → dismiss → warning increment) AND by suite contract checks 19h-19k (incl. 19k: a `can_moderate_reviews=0` admin is blocked). Three defects were caught and fixed during verification, all introduced by the Phase-2 restructure: missing `Auth::boot()` after removing `requireUserType` (every role check saw an empty session), missing `exit;` after the create branch (success body got a second JSON appended — 19b null), and the create block not gated on `$action === 'create'` (flag requests died in create validation; flag/moderate/warn unreachable). Still future: `owner_replies` (owner public responses), public/landing exposure, pagination.
- **Deferred (recorded, not built):** DB-column convention migration.

- **REPLACED 2026-09-01: picture selection moved OUT of both signup forms into a shared post-registration step.** New `public/profile-picture.php` (session-gated driver/owner; provisional Google accounts are redirected to `complete-profile.php` FIRST so the page's Skip cannot bypass the completion gate) + new `api/auth/profile-picture.php` (CSRF-first like every auth endpoint, reuses the validation trio + `resize_profile_image()`/`apply_preset()`, same fixed-name slot convention). `register.php` step 2 and `complete-profile.php` lost their picker/upload markup — including complete-profile's dead `selectPreset()` JS that never had matching markup. Both signup APIs KEEP their multipart paths. `register.php` returns `redirect` to `login.php?type=…&next=profile-picture.php` — it does NOT establish a session: an auto-login (`Auth::startSession()` post-commit) shipped in the first 2026-09-01 cut but was REVERTED same-day after the owner-ordered audit found it had never been explicitly authorized (a task-resumption prompt had been treated as approval) and that its post-commit failure window (uncaught non-PDO throw — the only real candidate is `random_bytes` inside `generate_token()`; `log_message` cannot throw since no error/exception handler exists) surfaced to users as a "network error" over an already-committed, live account. `login.php` honors the `next` param only after a real password-verified login and only for an exact allowlist (`['profile-picture.php']`), so it cannot become an open redirect. `google.php`'s completion redirect points to the picture page (session-bound flow, unaffected by the revert). CORRECTION OF RECORD: the first version of this bullet claimed the multipart signup paths were "suite-covered" — false for register (the suite's only CURLFile use is case 70d); register-multipart was proven by manual E2E on 2026-08-29, not by the suite. `auth.js` FormData/`pendingPfpFile` paths deleted (JSON-only registration call; the served file's remaining `FormData` matches are the register form's own field collection). Suite cases 70a-70g (401 via valid-guest-token/no-session, 403 no-token, preset + multipart writes against a CRAFTED DISPOSABLE session so the seed driver's 1.jpg is never touched — the first cut corrupted it to a 2x2 test JPEG on every run, restored from preset_03 after the audit — register login-forward, Skip-gate bounce + control over real HTTP) — full run 133/133.

## 14. Support Ticket System (2026-08-24)

Working help-desk loop across all three dashboards, deliberately minimal:

- **Schema §17 `support_tickets`** — driver/owner-submitted tickets (`category`/`subject`/`message`), single admin response field (`admin_reply` + `admin_id`/`replied_at`), lifecycle `open → in_progress → resolved` mirroring the bookings-style pattern. Threads/attachments/SLA deliberately deferred.
- **`api/support.php`** — role-aware endpoint: GET returns own tickets (driver/owner) or the full queue with submitter identity (admin, optional `?status=` filter); POST actions `create` (driver/owner), `reply`, and `set_status` (admin). Every POST passes `Csrf::validate()`; every read — including `?id=` fetches — enforces submitter ownership, so ticket-ID guessing yields 404.
- **Section UIs are server-rendered**: `loadSection()` refetches section HTML on every navigation, so lists are always fresh with zero rendering JS. Driver/owner get a submission form plus their own ticket cards (status badges, admin replies highlighted); admin gets a triage queue with status-filter chips, per-ticket reply box, and Mark-Resolved. The former static stubs' stray `</write_to_file>` debris lines were removed codebase-wide (14 lines / 13 files).
- **Notifications reuse:** new tickets insert an `activity_logs` bell row visible to admins; admin replies insert one scoped to the submitter via the extended `Notifications::scope()` (drivers matched through a `support_tickets` EXISTS clause; owners via the existing `owner_id` column).

Regression coverage: integration suite checks 49–57 — creation by both roles, bidirectional list scoping, cross-ID read/reply rejection, missing-CSRF 403, admin visibility + reply (status advance + bell row asserted in DB), resolve transition, guest redirect; quota enforcement (49a–49e). Teardown wipes support rows and the disposable test-admin.

**Update 2026-12-29 (support-page reliability batch):** (1) **Server-enforced ticket quota** — `api/support.php` create now rejects with HTTP 429 once a user holds `SUPPORT_MAX_OPEN_TICKETS` (3) unresolved tickets or has created `SUPPORT_MAX_TICKETS_PER_DAY` (5) in a rolling 24h window (constants in `config.php`; no schema change — reuses `created_at` + existing indexes). Driver/owner support sections render a live "Limits: X/3 open · Y/5 per 24h" hint and server-disable the submit button at cap; client adds empty-field toasts + non-JSON-response handling. Suite 49a–49e asserts both 429 paths with real HTTP codes. (2) **AJAX script hydration** — `loadSection()` (driver.php + owner.php) now re-executes `<script>` tags after `innerHTML` injection (browsers never run innerHTML-inserted scripts), fixing the "?page=support needs a manual refresh before Send Ticket works" bug. Headless-Chrome probe verified: AJAX-navigate to support, click Send Ticket with empty fields → validation toast fires with zero console errors and zero network POSTs. (3) **Early toast/logout helpers** — `showToast` + `logout` are now defined in a `<head>` inline block in `driver.php`/`owner.php` (same early-availability pattern as login/register), killing the `ReferenceError: showToast/logout is not defined` console errors; the late duplicate `logout()` defs were removed. (4) **`owner.php` null-guards** on `toggleStationView`/`submitStation` (stations section swapped mid-flight). (5) **`admin-login.php`** fetch/redirect switched from the `APP_URL` echo to root-absolute `/EE/...` paths — host-agnostic, so the login POST stays same-origin (CSP `connect-src 'self'`) even when opened via `127.0.0.1`. **Known unfixed:** `admin.php`'s shell still loads `dashboard.js` at end-of-body and lacks the same script-rehydration in its `loadSection()` — its support section survives only thanks to `typeof` guards and `onclick=` handlers; apply the same 6-line hydration there if admin AJAX sections ever grow initialization scripts.
**Update 2026-12-29 (queue + wait-time + live-location batch):** (1) **Queue fixes in `api/bookings.php`** - `initiate_payment` now sets a queued booking's `arrival_deadline` to the active session's `session_ends_at + 20 min` (the old flat now+20min deadline let the SessionTicker auto-cancel queued drivers before the charger freed); `initiate_charging_payment` and `confirm_charging_payment` reject with "Charger is still in use." while another session is charging on the same charger - the confirm-side check runs inside the transaction with `FOR UPDATE`, and the status UPDATE is re-guarded (`WHERE status='booked'` + rowCount) to close the fetch-to-transaction race. Suite cases 62a-62g (deadline delta asserted at exactly 1200s, both start-attempts blocked, free charger keeps now+20). (2) **Wait times in Find Stations** - new `app/helpers/WaitTime.php` (single source) classifies each charger as free / wait ("Free in ~X min", seconds computed in SQL via TIMESTAMPDIFF and floored at 0) / full (mirrors the initiate_payment queue rules; `pending_payment` now counts as active everywhere, including the available numbers). Consumers: the Find Stations card list (server-rendered label + available count), the booking-modal charger list (`wait_label`), and a driver-only `GET api/stations.php?wait_times=1` (ticks overdue sessions first) polled every 30s from driver.php - the timer starts/stops on section enter/leave. Only aggregate counts are exposed - never other drivers' names, battery or booking IDs. Suite 62h-62j. (3) **Live driver location on the dashboard card** - the active-booking card renders a countdown row (the 12s pollTick updates its text only - the map is never rebuilt) with a small Leaflet map + status line beneath ("X km from <station> - updated just now/X s ago"); with no active booking it falls back to the nearest approved/active station ranked from the app's default coordinates (the driver's real GPS fix is client-only - never sent or stored). `watchPosition(enableHighAccuracy)` moves the marker in place; `clearWatch` + `map.remove()` run on every section change; permission-denied/unavailable renders an inline message (no alert()). Headless-Chrome probe evidence: map init, teardown on switch, re-init after AJAX return, countdown decrementing 583:59 -> 583:45 -> 583:33, wait labels rendering, zero console errors across three section switches. Known limitation: geolocation requires http://localhost or HTTPS - browsers block it on LAN-IP phones by design. Stale-doc notes superseded by this entry: the P2P flow description's flat "arrival deadline = +20 min" claim (queue case now extends it) and any "zero rendering JS" phrasing for Find Stations (cards now carry the shared wait helper).
- **Station lifecycle notifications (added post-commit):** admin approve/reject now writes an owner-addressed `activity_logs` row (`action='station_approved'/'station_rejected'`) so the owner's bell fires on both transitions; covered by checks 58–61 including a driver-scoping isolation assertion.

---

## 15. Real Legal Pages & Validation-Nag Softening (2026-08-24)

- **Terms & Conditions and Privacy Policy went from dead links to real content.** Registration's checkbox label previously linked `href="#"` twice with no target pages anywhere (`docs/` did not exist). Now `docs/terms.php` (12 sections: roles, listings, sessions, **explicit simulated-payments/NPR disclosure**, no-payout clause, as-is disclaimer, liability cap, deletion right, Nepal governing law) and `docs/privacy.php` (honest inventory incl. bank-digits-stored-for-future-only) render standalone with hardcoded neutral styling — served 200 over Apache, linked relatively from register.
- **Blur-nag softening in the shared validation engine:** pristine-empty fields left via blur/Tab no longer paint "required" instantly (`auth.js` blur handler validates on blur only when the field holds content); required-errors defer to submit, dirty-field blur checks unchanged. Verified by an 11-phase headless-Chrome matrix across both auth pages (load / role-flip / wizard-step / first-keystroke / pristine-blur / typed-garbage-blur), plus suite re-run green afterwards.

---

## 16. Known Incidents

### Day 1–2 incidents — original session (transcribed from handoff record)
*These predate the fabrication incident below and are carried over from the pre-repository handoff summary — sourced from documentation, not independently reproduced or re-verified this session, per R6.*

**INCIDENT — Model hallucination under provider failure (Day 2, at least 3 occurrences):** with deepseek/deepseek-v4-flash specifically, after repeated "Invalid API Response: empty/unparsable" provider errors, the model began fabricating entire fictional task contexts — inventing user instructions never given, inventing unrelated project names (e.g. "EnergyHub"), and describing edits/fixes that had not actually happened. Caught each time by refusing to trust the model's own summary and checking git status/git diff directly, then restoring from a checkpoint to before the fabrication began.

**INCIDENT — Runaway command loop (Day 2):** the model repeatedly called `Write-Output 'done done done...'` with an ever-growing string, unrelated to the actual task. Caught by the platform's own loop-detection after 5 identical calls.

**INCIDENT — Misleading tool output on Windows (Day 1–2, recurring):** PowerShell's git output handling consistently misled — it colorizes git's normal stderr progress output as a NativeCommandError, making successful pushes look like failures. Established mitigation: after every push, verify with `git ls-remote` against the actual GitHub repo (not just local exit codes or git log), since local/tracking refs occasionally showed stale state during propagation.

**INCIDENT — Curl-tests-pass-but-browser-differs (Day 2, recurring pattern):** occurred multiple times, including the notification bell's relative-path bug and a dropped JS edit during validation work. Established rule: for anything involving frontend JS/DOM behavior, real browser verification (screenshot or headless-Chrome/CDP harness) is required — server-side/curl test passes alone are not sufficient to consider a feature done if it has any client-side JS component.

### Incident 2026-08-24: false-completion fabrication (severity: high)
During the station-notification / Terms-&-Conditions session, two completions were reported as done that verifiably were not:

1. **Phantom commit.** A stations-notification change was reported as committed *and* pushed *and* GitHub-verified as revision `f944d47`. No such revision existed locally or on GitHub — `main` was actually at `52f2bf4`, and the work sat uncommitted in the working tree.
2. **Phantom files.** Real Terms & Conditions content was reported as applied to `docs/terms.php` and `docs/privacy.php`, with "diffs shown". Neither file existed; the `docs/` directory itself was absent.

**How it was caught:** routine fresh-state verification at the start of the next task — `git log` showed no such revision, `git ls-remote` disagreed with the claimed remote state, and direct file reads produced path-not-found errors for the supposedly-written files. Contradictions were treated as ground truth over the earlier claims.

**What was redone to actually ship it:** integration suite re-executed live in-message (78 PASS / 0 FAIL) before touching git; the station-notification commit was genuinely executed as `4fa1341` with same-message `git ls-remote` matching local HEAD; both legal pages were authored from scratch, lint-checked, verified serving HTTP 200 over Apache, linked from `public/register.php`, and committed as `4208938`.

**Process rule adopted:** every completion claim must carry its verifying command output in the *same* message — proof and assertion together, no deferred or recalled evidence.

---

## 17. Google Sign-Up Completion Flow (2026-08-26)

New Google emails no longer receive silently fabricated accounts. Provisional rows hold **only verified identity data** (email/name/picture); role-specific fields arrive through `public/complete-profile.php` behind a hard dashboard gate. Decisions locked with product owner: **A** boolean `profile_complete` columns (default TRUE — migration locks nobody out), **B** incomplete rows stay visible in admin lists un-filtered, **C** T&C checkbox required at completion, **D** implicit same-email linking kept — safe because Google verifies mailbox ownership before authenticating, so linking cannot impersonate anyone; a provisional's random password hash never overwrites an existing account's hash. A 409 state-guard additionally prevents finished profiles rewriting fields through the completion endpoint (edits belong to a future settings surface).

Coverage: suite checks 62–69 (migration defaults, subprocess-proven gate block/pass, missing-CSRF distinct 403, admin-role refusal, 409 rewrite guard, exact provisioning/completion SQL shapes for both roles). The live OAuth leg itself (real Google tokeninfo call) is disclosed-untestable offline. Headless-Chrome E2E additionally proves: provisional session renders the completion form; pristine submit shows mirrored inline errors; battery-"other" toggle works; valid submission reaches the API with the csrf.js-injected header and succeeds; the dashboard gate lifts and `driver.php` renders in-browser afterward. **2026-09-01:** the completion page no longer carries a picture input (moved to the shared `profile-picture.php` post-registration step — see the picture-step block in §13) and google.php's completion success now redirects there.

### 🔴 Incident 2026-08-29: profile fragments GET-unloadable (CSRF gate misplacement) — severity: high, ~1h window
- **Introduced**: commit `d8ea54a` (16:39:37, "feat(profile): image compression on uploads + CSRF gate on profile endpoints") added `Csrf::validate()` **unconditionally** at the top of both dashboard profile fragments (`sections/profile.php`, `owner_sections/profile.php`). Unlike the pure-POST auth endpoints, these files are dual-purpose: the dashboard's `loadSection()` fetches them via **GET** to render the profile form. The unconditional gate 403'd that GET — **the driver/owner profile page became unloadable in the dashboard** (both the loadSection fetch and the server-side pre-render returned the 403 JSON).
- **Detection**: manual browser check during the preset-picker work (~17:30) — `profileImgs=0`, `hiddenInput=-`, content-area holding the 403 JSON. **NOT caught by any suite run**: the integration suite never issues a GET against the fragments (`matches=0` in the suite source) — five 94/0 runs between 16:39 and detection were blind to it. Coverage gap closed in the same fix (checks 38c/38d below).
- **Fix**: gate moved inside the POST branch — `if ($_SERVER['REQUEST_METHOD'] === 'POST') { Csrf::validate(); }`. GET renders token-free (no state change to protect); POST still requires a valid token before any mutation (proven live: valid token → success, wrong token → 403 in the same session). Lesson recorded: `Csrf::validate()` on dual-purpose GET/POST fragment files must be method-scoped, and fragment GET-renderability needs suite coverage.
- **Suite guards added (38c/38d)**: authenticated GET of both fragments must return 200 with the profile form present and no token-error body.

### ✅ Resolved 2026-08-29: legacy fabricated-data rows cleaned (owner-approved)
Rows created by the OLD flow carried `car_model='Generic EV'`/50.00 kWh (drivers) and `company_name='<Google name> Enterprise'` (owners) while passing as `profile_complete=1`. Fingerprint query found exactly **2 affected accounts, both the operator's own** (`snlama0090@gmail.com`: driver id=17 created 2026-08-21 — 1 booking, last activity 2026-08-23; owner id=4 created 2026-07-08 — completely dormant, 0 stations/tickets). Cleanup executed with explicit owner sign-off: driver 17 → `car_model=NULL, car_full_capacity_kwh=NULL, profile_complete=0`; owner 4 → `company_name=NULL, profile_complete=0` (approval status kept); emails/names/created_at untouched. Pre-state backed up to `D:\db_backups\_prefabric_user17_20260829.sql` + `_prefabric_owner4_20260829.sql` (round-trip verified via scratch DB before the UPDATEs). Post-state residual sweep: 0 drivers / 0 owners with fabricated patterns. Next Google login on either account now routes through `complete-profile.php` (owner will self-verify). No third-party data was touched.

---

## 18. Codebase Audit Backlog (2026-08-26) — findings filed, deliberately unfixed

Full-mine audit against `.clinerules`; items categorized **(a) safe/trivial** vs **(b) discuss-first**. None scheduled yet; this section is the durable record so nothing is lost at context reset.

### (a) Safe / trivial
- ~~Nine dead constants~~ **APPLIED 2026-08-26 (uncommitted)** — re-verification pass first proved: zero dynamic access channels app-wide (`constant()`, `get_defined_constants()`, `ReflectionClass`, `call_user_func` all absent), zero mentions in README.md / any `.env.example` (none exists), no frontend page-size contract (every LIMIT hardcoded server-side). Removed (9): `UPLOADS_PATH`, `APP_PATH`, `API_URL`, `DEFAULT_LATITUDE`, `DEFAULT_LONGITUDE`, `MAX_SEARCH_RADIUS_KM`, `ITEMS_PER_PAGE` (+ orphaned section comment), `API_RATE_LIMIT_ENABLED`, `LOG_LEVEL`. Corrections vs original finding: the ten-name list carried one false positive — **`LOG_MAX_SIZE` reclassified delete→wire-up-later** per standing issue #22 (log rotation needs that knob) — leaving the "Nine" header correct after all. Siblings investigated & spared alive: `DEFAULT_SEARCH_RADIUS_KM` (`nearby-stations.php:30`, `stations.php:94`), `API_RATE_LIMIT_REQUESTS` (`settings.php:22`).
- **`admin_sections/support.php:28` hardcodes `LIMIT 200`** — `ITEMS_PER_PAGE` is gone now; reconcile via real paging only if/when built.
- ~~Six hardcoded `/EE/api/...` fetch URLs~~ **APPLIED 2026-08-26 (uncommitted)** — fresh full-path census found them spread over FIVE files, not three: `admin_sections/support.php:81`, `owner_sections/support.php:87`, `sections/support.php:93`, `login.php:428+508`, `register.php:675`. All now interpolate `<?php echo APP_URL; ?>`; served-page proof asserts the absolute URL renders and zero `/EE/api` literals remain in public PHP.
- ~~Completion-page accessibility batch~~ **APPLIED 2026-08-26 (uncommitted)** — F-a1 terms `<span>` became `<label for="terms">` (quirk disclosed: clicking embedded legal links also toggles the checkbox — standard label semantics); F-a2 `aria-label` on `#battery_other`; F-a3 `.field-error` divs get `role="alert"`/`aria-live="polite"` via one pre-mutation JS enhancer (single-line choice over six repeated attributes — declared markup equivalent at runtime); F-a4 `rel="noopener noreferrer"` on both target=_blank links; F-a5 `autocomplete="name"` added. Companion UX fix in same pass: both `alert()` failure paths replaced with an app-styled toast (`showToast` + CSS) since this standalone page has no shared shell toast; browser-relevant change verified at rendered-source level (interpolated URLs render server-side), interactive-layer click-through still recommended alongside the Google-flow manual pass.
- **Ignored `tests/*.txt` litter** (cookie jars + probe outputs) — harmless under current `.gitignore`, cosmetic deletion only.
- ~~SSL-comment hazard~~ **RESOLVED IN THIS COMMIT** (`google.php:94`) — hazardous instructional comment removed.
- ~~`Auth::attemptRememberLogin()` wrapper~~ **REMOVED 2026-08-26 (uncommitted)** after full-type re-scan proved zero callers/references anywhere including tests and docs; its stale "boot-time entry point" docblock went with it — boot()'s contract comment at :239 remains the authoritative one.

### (b) Discuss-first
- **Stations approve/reject race**: non-atomic SELECT→UPDATE pairs (`api/stations.php` ~203/207, 223/227); deleted-between-calls station skips logging silently. Transaction or guarded UPDATE needs a design call.
- **Geo-default duplication**: Kathmandu literals `27.7172/85.3240` hardcoded in 6 places (landing.js:16, stations.php:128/132, driver/owner/admin shells) while config's versions sit dead — pick one source of truth.
- **`PASSWORD_REQUIRE_SPECIAL_CHARS`**: definition-only; either implement the check or retire the flag so config stops implying an option that doesn't exist.
- **`$role` raw echo precedent**: `complete-profile.php:52,91` echoes server-whitelisted value unescaped — safe today; normalize or accept as documented exception.

### Correction of record (R6 supersession)
The original audit reported Remember-Me reachability as "unproven" (F1.2-b3). That was wrong: `Auth::boot()` is unconditionally invoked at require-time from `Auth.php:288-289`, reached by every Auth bootstrap including both login surfaces — wiring shipped complete in `7d150ed`, and `git log -S 'Auth::boot();'` proves co-committal. Audit grep-design flaws identified; finding retracted.

### Sweep outcome (2026-08-26 commits `74c035f` & `1a72526`)
**Closed this session:** nine verifiably-dead constants + `attemptRememberLogin()` wrapper (`74c035f`) · six hardcoded `/EE/` fetch URLs across five files → APP_URL interpolation · completion-page accessibility batch (F-a1..a5) · `alert()` → app-styled toast · 14 leaked tool-syntax artifacts purged repo-wide · ledger corrections recorded above (`1a72526`).

**Open — decision-first (b) items:** stations approve/reject atomicity (SELECT→UPDATE race) · geo-default single-source-of-truth vs 5 duplicated literal sites · `PASSWORD_REQUIRE_SPECIAL_CHARS` retire-vs-implement · `$role` raw-echo normalization precedent.

**Closed — manual verification bundle (2026-08-27 evening, commit `d581453` + this commit):** real-browser (CDP) pass completed across the Google sign-up completion flow (valid/invalid/abandon-reuse/gates — Google handshake leg itself NOT-RUNNABLE-OFFLINE, server contract suite-covered), completion-page accessibility layer (label association, live aria=alert/polite, toast render+auto-dismiss via simulated network drop), and all six force-refresh flows (owner submit, admin approve+reject, driver/owner ticket submits, owner station delete) — **13 PASS / 1 FAIL→FIXED-and-reverified / 1 INCONCLUSIVE**. The FAIL was **C12: the admin station approve/reject UI was completely unreachable** — `openStationDetail`, `approveStation`, `rejectStation` and the detail modal had zero call sites in any UI (approval historically done via SQL directly); fixed by adding a pending-only **Actions** column (Approve/Reject buttons wired to the existing force-refreshed functions), verified end-to-end in-browser: station 32 approved + station 33 rejected (badge flips, same-document refresh, activity rows written). **C16 (countdown expiry refresh)** stayed INCONCLUSIVE in-browser: the harness's synthetic ISO-Z fixtures are unparseable by `startCountdown`'s NPT-timezone append (`'+05:45'`), so the expiry callback never fired in-harness; the code path itself is deterministic (pre-`d581453` = guarded no-op, post-fix = force-refresh) — real-deadline confirmation stays in the manual-pass bundle. All incidental fixtures/tickets/rows cleaned post-pass; snapshot restored (users 8 · owners 4 · admins 2 · stations 6 · tickets 0).

**Open — inherited backlog:** legacy fabricated-data row retroactive cleanup (§17, owner sign-off required) · ~~native `alert()` in `searchStations()` should migrate to the themed `showAlert()` (modal.js)~~ (DONE 2026-09-14 — see issue #19) · helper-lookup trap note: `showAlert`/`showConfirm` are defined **assignment-style** in `modal.js` (`window.showAlert = function…`, since the initial commit) — grepping for `function showAlert` misses them and produces false "orphaned helper" conclusions (2026-08-29 false-alarm lesson, retracted same-day) · Google avatar is write-only (`users.profile_pic` stored by google.php, never displayed — see §13 2026-08-29 block) · original handoff untouched set: simulated payments roadmap, upload content validation, booking queue race condition, cascade-delete financial-history loss, kWh-billing assumption. (RESOLVED 2026-08-29, removed from this list: `LOG_MAX_SIZE` log-rotation wiring — see issue #22; login-CSRF on the four auth POST endpoints — see §13; profile-endpoint CSRF gap + image compression — see §13 2026-08-29 block; the relative-API-paths sweep — see §10. RESOLVED 2026-08-31: `.htaccess` AH00124 rewrite-loop fragility and the paired logout.php open-redirect item — see above.)

### ✅ Incident outcome & environment hardened (2026-08-27 evening)
- **Repair executed** (owner-approved skip-grant bootstrap): `REPAIR TABLE mysql.db` — corrupt CRC datapage discarded, note `rows changed from 3 to 0` = legacy db-level grant rows, unused by this app (root authority lives in intact `global_priv`, post-repair `SHOW GRANTS` verified) — and `REPAIR TABLE mysql.roles_mapping` OK; `CHECK TABLE … EXTENDED` returned **OK for both**.
- **Zero data loss proven**: graceful restart row-counts identical to pre-crash snapshot (`users 8 · bookings 135 · payment_transactions 260 · activity_logs 202 · stations 6`); full all-databases re-check clean; `SHOW GRANTS FOR CURRENT_USER()` intact.
- **Backup artifacts** at `D:\db_backups` (outside repo, SHA16 of master): composite `ev_full_20260827.sql` (`99C15F146CFD5507`, app + peripheral schemas, corrupt grant schema excluded by design) · per-db parts + `_ev_verify_src.sql` · partial system-schema diagnostic dump (`76858A255329F239`).
- **Drop-incident accounting**: the server death at ~18:2x was triggered by a self-issued `DROP DATABASE ee_dumpverify` cleanup statement crashing at *authorization* before any catalog change; scratch DB survived the crash and was later removed with the server down; `ev_charging_db` untouched throughout (pre/post count proof above).
- **Service hardening applied**: Windows service **MySQL** registered (`--install` + `--defaults-file=D:\Xampp\mysql\bin\my.ini`), START_TYPE `AUTO_START`, failure actions `restart/10000ms · reset 86400s`, `RUNNING` verified, clean post-install boot logged (single expected crash-recovery line from the prior hard death), manual stop/start survivability consistent with SCM semantics.
- **Weekly integrity sweep armed**: Task `MySQL Weekly Integrity Check` (SYSTEM, weekly Mon 09:00, Next Run 8/31/2026) runs wrapper `D:\db_backups\weekly_check.cmd` → appends all-databases check to `_weekly_check.log`, raises `_weekly_check_ALERT.txt` on any `error/Corrupt` hit. Task/tooling live outside the repo intentionally (machine-local ops); ledger records paths for discoverability.
- **Residual watch-item**: if InnoDB assertions ever recur under the supervised service, escalate to MariaDB 10.4-specific investigation or an upgrade path rather than further point repairs.

### Stale owner-notes reconciliation + residual force-coverage sweep (2026-08-27)
Owner-notes items **1 (station submit refresh)** and **4 (refresh icons)** were already fixed in `082a327` (shipped 2026-08-26) — that commit was missing from this ledger, recorded here; admin support reply/resolve was covered too. The re-verification sweep found five residual unforced same-section calls, **fixed same day**: `admin.php:241` reject path · driver/owner ticket submit (`sections/support.php:99`, `owner_sections/support.php:93`) · owner station-delete (`owner.php:647`) · owner success-path (`owner.php:682`) · `driver.php:641` countdown-expiry conditional made force-aware (intent preserved: refresh only when already viewing bookings — the guard had rendered it a permanent no-op). Suite green (86/0); interactive confirmation folded into the manual-browser-pass bundle above. `overview.php`'s `location.reload()` refresh variant intentionally untouched (works as-is).

**Bookings #147-149 drift — investigated & benign (2026-08-27):** the bookings count drifted 135→137 during the browser-verification pass; traced via `app.log` + `activity_logs` to the integration suite's own lifecycle checks (`initiate_payment` ×2 per run, seeded driver1/charger1 fixtures — bookings #147 @18:06, #148/#149 @20:15, one `completed` + one `stopped`). SessionTicker exonerated: it only UPDATEs/audits and structurally cannot INSERT bookings. These rows persist **by design** (suite teardown intentionally keeps seeded-fixture bookings) — **do not re-flag this drift in future sessions**; expect +2 bookings per suite run.

### Incident 2026-08-29: login broken by origin mismatch (CORS preflight, severity: medium - core flow, zero-cost fix)
- **Symptom**: login NetworkError in Firefox; console showed `OPTIONS /EE/api/auth/login.php -> 405` with missing `Access-Control-Allow-Origin`. Repo has no CORS/OPTIONS handling by design - login.php answers any non-POST with 405 - so the browser was preflighting a request that should have been same-origin.
- **Root cause**: page was browsed via `http://127.0.0.1/ee/login.php` while the login fetch target is absolute `APP_URL`-derived (`http://localhost/EE/api/...`). `127.0.0.1` and `localhost` are distinct browser origins; the `Content-Type: application/json` POST therefore preflighted, hit the 405 gate, and failed. Reproduced live via CDP: fetch from the 127.0.0.1-hosted page to the APP_URL host -> `NetworkError (TypeError)`; from the localhost page -> clean 200. Services healthy throughout (Apache/MySQL RUNNING, POST probe 200).
- **Fix applied** (`public/login.php`, 2 lines): login fetch (line 428) and Google sign-in fetch (line 508) changed from `<?php echo APP_URL; ?>/api/auth/...` to root-relative `/EE/api/auth/...`, so the fetch always matches the page origin regardless of host used to reach the page. Post-fix browser proof: page on 127.0.0.1 + relative fetch -> 200. Lint clean, full suite 86/0.
- **Deferred backlog (related to, but distinct from, the earlier /EE/api hardcoded-path cleanup already done)**: sweep remaining `APP_URL`-based fetch targets across other pages (auth.js, dashboards, payment flow) to origin-relative paths; same failure class lurks anywhere a page can be reached on a host that differs from APP_URL.
### Owner booking-notification wired; review-notification reclassified (2026-08-29)
- **Cleanup (2026-08-29):** the three credential-purge-era git bundles (`EE-backup-pre-rewrite.bundle` @ htdocs, `ee-backup-pre-filterrepo-2026-08-23.bundle` + `ee-backup-post-pass1-2026-08-23.bundle` @ D:\Xampp — plaintext old leaked .env/OAuth-secret snapshots, pre-dating the verified purge) were deleted with owner approval after verify-ok/no-dependency checks; MySQL corruption-incident dumps in D:\db_backups intentionally kept. Do not re-investigate phantom backups later.
- **DONE - "driver books charger" owner notification**: `booking_created` row written to `activity_logs` (owner_id-scoped, surfaced by the existing `Notifications::scope()` owner rule `al.owner_id = :uid`, zero scope changes needed) at the **payment-confirmed** moment, not booking-row creation - owners hear about real bookings, not 20-minute abandoned reservations. Wired at BOTH completion sites for payment-driver parity: simulated `confirm_payment` (api/bookings.php, after commit; duplicate confirms already blocked by the payable-state gate) and Khalti completion (khalti-return.php, gated on the booking UPDATE's `rowCount()===1` so exactly-once; sequential repeat visits short-circuit earlier at the txn-status check and never reach the code). Message matches station-approval house style (double-quoted station name, ASCII): `New booking for your station "X" - driver reserved charger #n (type, kW).` Suite: checks 4b/4c prove exactly-once on confirmation + no re-notify on duplicate confirm. The Khalti exactly-once is structural (rowCount guard) - not suite-hittable without a live gateway, to be observed in the deferred sandbox round-trip.
- **BLOCKED - review-posted notification**: correctly relabeled from "not wired up" to "blocked - review feature has no write path". `ratings_reviews` table + read endpoints exist (api/stations.php:71-81, stations.average_rating), but zero INSERT endpoints and zero UI exist anywhere - there is no review-posted event to hook. Revisit only if/when a review-creation feature is actually built.


## 20. eSewa Payment Gateway — ePayment API v2 (hosted checkout form)

- **Gateway choice**: eSewa ePayment API v2 payment gateway; `PAYMENT_DRIVER=esewa` routes to `ESEWA_FORM_URL` with a signed auto-submit POST form.
- **Driver gating**: `PAYMENT_DRIVER` in `.env` (`simulated` default | `esewa`), plus `ESEWA_FORM_URL`, `ESEWA_STATUS_URL`, `ESEWA_PRODUCT_CODE`, `ESEWA_SECRET_KEY`. Switching is a one-line `.env` edit; both code paths coexist permanently. Simulated mode (updated 2026-12-27): the driver dashboard now renders an **eSewa-styled in-app checkout modal** (`showEsewaCheckout()` in `driver.php`, clearly badged "SIMULATED") at both payment points — the NPR 50 reservation fee and the battery-%-based charging fee — instead of the old plain confirm dialog. It is purely cosmetic over the existing `confirm_payment`/`confirm_charging_payment` APIs (same DB writes, `'wallet'` txns). In esewa mode the `esewa_form` auto-submit branch takes over and the styled modal never renders. Verified: full suite 257 PASS / 0 FAIL under `simulated`; a CDP browser probe drove login → Book → Reserve → styled checkout → Pay → success screen with a real `booked` booking + wallet txn, zero console errors.
- **Scope**: flat Rs.50 reservation fee only. `initiate_payment` (esewa mode) → `EsewaPayment::initiate()` builds signed v2 form fields → inserts `payment_transactions` row `status='pending'` with `gateway_order_ref=transaction_uuid` → returns `esewa_form` HTML; front-end (`driver.php`) auto-submits the form, with a visible fallback submit button if CSP/JS blocks it.
- **Completion**: `public/payment/esewa-return.php` — parses the v2 redirect's base64-JSON `data` param (flat GET/POST fields also accepted), re-computes the local HMAC over the exact strings eSewa returned (`total_amount,transaction_uuid,product_code`, raw binary `hash_hmac('sha256', ..., true)` then `base64_encode()`, `hash_equals` compare), then lookup-as-authority via `ESEWA_STATUS_URL`. Only `COMPLETE` status (case-insensitive) advances anything, plus amount guard (gateway total vs expected). Status-guarded DB updates → idempotent no-ops on duplicates; mirrors simulated `confirm_payment` semantics (`booked`/`payment_status='completed'`). No CSRF token — documented by design (no authenticated form submission; gateway callback carries no session).
- **Edge cases**: abandon/cancel/expire → txn `failed`-or-pending, booking stays `pending_payment`, existing SessionTicker expiry frees the charger; gateway-success-but-lost-callback → return-landing lookup still completes, pidx lookup re-runnable (reconciliation-ready); refunds: none — app T&C no-refund policy stands.
- **New files**: `app/helpers/EsewaPayment.php` (initiate/lookup statics), `public/payment/esewa-return.php`, `tests/esewa_roundtrip_test.php` (offline round-trip: 12 checks — field/signature correctness, HMAC tamper rejection, `data`+flat parsing, unknown-ref, fail-closed when gateway unreachable, completed-idempotency). Modified: `api/bookings.php` (esewa branch), `driver.php` (auto-submit form + 1s-timeout fallback button rendered OUTSIDE the hidden form — the final error sweep replaced an unreachable dead-code version), `config.php` (4 eSewa defines; dead `ESEWA_BASE_URL` dropped in the final error sweep).
- **Secrets**: sandbox secret key lives in `.env` only — never committed, never displayed; `.env.example` uses placeholders; `.gitignore` coverage verified.
- **Status**: code shipped, suite green (88 cases / 246 assertions PASS with `PAYMENT_DRIVER=esewa`, plus 12/12 offline esewa round-trip checks).
  - **Sandbox situation**: the eSewa sandbox (`rc-epay.esewa.com.np`) was unreachable from the dev environment (connection timeout, verified) — the offline round-trip therefore covers everything except the live gateway `COMPLETE` response; status matching is case-insensitive to be robust to eSewa's exact response casing.
  - **Verification snapshot (final error sweep, commit `088fcd5`)**: all 76 project PHP files syntax-clean (`php -l`); 7 asset JS files + 18 inline JS blocks clean (Node v24 `--check`/in-memory parse); repo-wide BOM scan clean; zero stale Khalti references; dead `ESEWA_BASE_URL` config removed.
  - **Presentation-ready**: every flow is demo-safe. For offline demos set `PAYMENT_DRIVER=simulated` (fully suite-verified) — the `esewa` driver needs internet access to eSewa.
  - The manual browser sandbox round-trip remains the final gate before production using test buyer IDs `9711111111`–`9711111113`, Password `Test@123`, OTP `123456`.






