# WattPulse ⚡ — EV Charging Station Finder

A full-stack web application for finding, booking, and managing EV charging stations — a three-sided marketplace connecting drivers, station owners, and platform admins.

## Overview

Drivers search an interactive map for nearby chargers, reserve one with a flat fee, and pay a battery-%-based charging fee when they arrive. Station owners register stations and manage charger availability; admins moderate stations, users, and reviews. Built as a classic server-rendered PHP app with AJAX-loaded dashboard sections — no SPA framework.

> 📄 Full architecture report, workflows, schema notes, and audit findings: see [PROJECT_REPORT.md](PROJECT_REPORT.md)

## Tech Stack

- **Backend:** PHP 8.x (vanilla, PDO) — no framework
- **Database:** MySQL 8.x (`ev_charging_db`, 18 tables)
- **Frontend:** HTML5, CSS3, vanilla JavaScript (AJAX partial loads)
- **Maps:** Leaflet.js 1.9.4 + OpenStreetMap / Nominatim reverse geocoding
- **Charts:** Chart.js 4.4.7 (owner/admin analytics)
- **Auth:** Email/password (bcrypt) + Google OAuth (One Tap) + OTP email verification (PHPMailer via Gmail SMTP)
- **Server:** Apache / XAMPP

## Key Features

- 🗺️ **Map-based discovery** — searchable, sortable station list with live charger availability (public API, no auth required)
- 🔌 **Two-step booking flow** — flat reservation fee holds the charger; charging cost is quoted from current battery % and billed separately on arrival
- ⏱️ **Live countdowns** — 12-second polling shows "Arrive in M:SS" and "Charging ends in M:SS" timers
- 🛑 **Stop charging early** — driver-initiated termination, clearly marked "no refund"
- 👥 **Three role dashboards** — driver / owner / admin, each role-scoped with its own sidebar and data isolation
- ✅ **Admin moderation** — station approval/rejection workflow with activity logging
- 📧 **OTP registration** — hashed, expiring, attempt-limited email codes
- 🔔 **Notifications** — session started/stopped/expired events surfaced per-role
- 🎫 **Support tickets** — driver/owner ticket submission with admin triage and threaded replies
- ♻️ **Self-healing sessions** — `SessionTicker` auto-cancels expired bookings, recovers orphaned chargers, and auto-completes overdue sessions race-safely

## Setup

Requires [XAMPP](https://www.apachefriends.org/) (Apache + MySQL + PHP 8.x) and [Composer](https://getcomposer.org/).

1. **Clone into XAMPP's web root:**
   ```bash
   git clone https://github.com/snlama0090-collab/EE.git C:/xampp/htdocs/EE
   ```

2. **Install dependencies** (PHPMailer for OTP email, phpdotenv for config):
   ```bash
   cd C:/xampp/htdocs/EE
   composer install
   ```

3. **Create the database** — import the schema via phpMyAdmin (`http://localhost/phpmyadmin`) or CLI:
   ```bash
   mysql -u root -e "CREATE DATABASE IF NOT EXISTS ev_charging_db CHARACTER SET utf8mb4;"
   mysql -u root ev_charging_db < database/schema.sql
   ```
   The app connects with defaults (`root`, empty password, port 3306) or the `DB_*` environment variables defined in `app/config/config.php` — the same code runs on local XAMPP or in the Docker/PandaStack deployment (see [DEPLOYMENT.md](DEPLOYMENT.md)).

4. **Create a `.env` file** in the project root with your Gmail credentials (used for OTP emails):
   ```ini
   GMAIL_USER=youraddress@gmail.com
   GMAIL_APP_PASSWORD=your-16-char-app-password
   ```
   > Use a Google [App Password](https://myaccount.google.com/apppasswords), not your normal password. These are the only two environment variables required — no OAuth secrets are needed at runtime.

5. **Start Apache and MySQL** from the XAMPP Control Panel.

6. **Open the app:** <http://localhost/EE/public/>

## Known Limitations

Honest "next steps" — the app is beyond prototype stage but not production-ready:

- 💳 **eSewa ePay v2 integrated** — `PAYMENT_DRIVER=esewa` routes to sandbox checkout form; `simulated` default unchanged (switching = one `.env` line). Simulated mode renders an eSewa-styled in-app checkout modal (badged "SIMULATED") so offline demos mirror the real flow. HMAC-SHA256 signed checkout, lookup-as-authority verification via `ESEWA_STATUS_URL`, idempotent `esewa-return.php` callback. Offline round-trip test included (`tests/esewa_roundtrip_test.php`, 12/12 PASS); the real gateway round-trip needs internet access to eSewa's sandbox — for offline demos set `PAYMENT_DRIVER=simulated` (fully suite-verified). Manual browser sandbox round-trip recommended before production.
- 🏁 ~~Booking queue race condition~~ — **fixed 2026-09-01**: `initiate_payment` count query now uses `SELECT ... FOR UPDATE` inside the existing transaction, serializing concurrent bookings per charger. The 2-booking cap can no longer be exceeded under load.
- 🔒 ~~No CSRF protection or login rate limiting~~ — **both shipped 2026-08-24**: two-layer login throttle (LOGIN_MAX_ATTEMPTS/IP spray net) + session-bound CSRF tokens (`app/helpers/Csrf.php`) enforced on all state-changing endpoints. ~~Remaining security backlog: file-upload content validation~~ — **shipped 2026-08-22**: `getimagesize()` content checks + move-failure handling on every upload; server-side GD re-encode since 2026-08-29.
- 🔋 ~~kWh billing assumes 100% charge~~ — **early-stop billing fixed 2026-08-31** (audit #8): `stop_session` captures the driver's actual end-battery % and recalculates kWh/cost on the real delta. The 100% approximation remains only for sessions that run to full timer expiry (`complete_session`/`SessionTicker`), where no end reading exists.
- ⚠️ ~~Google OAuth auto-approves new owner accounts~~ — **fixed 2026-09-03**: Google owner sign-ups now omit `approval_status` on INSERT, falling through to the schema default `'pending'`. All owner accounts (Google and regular) require admin approval before dashboard access.
- 🗑️ ~~Cascade-delete on stations destroys financial history (no soft-delete)~~ — **fixed 2026-09-03**: stations with booking/payment history can no longer be hard-deleted (API returns 409 with a clear message). Owners/admins must **deactivate** such stations instead, which preserves all financial history while blocking new bookings. Deactivated stations are hidden from public discovery and booking flows but remain visible (labeled) in owner/admin dashboards. Deactivation is reversible via reactivate.

See [PROJECT_REPORT.md §11](PROJECT_REPORT.md) for the full audit matrix and roadmap.

## Documentation

- [PROJECT_REPORT.md](PROJECT_REPORT.md) — architecture, file-by-file breakdown, critical workflows, schema notes, financial logic, audit matrix & roadmap
- [database/schema.sql](database/schema.sql) — full DDL for all 18 tables + sample data

## License

This project is licensed under the MIT License — see the [LICENSE](LICENSE) file for details.
