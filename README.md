# Smart Building Management

A full-stack PHP 8+ & MySQL/MariaDB web application for single-building property, resident, billing, maintenance, and payment operations, architected with `building_id` isolation for future Multi-Building SaaS expansion.

## Technology Stack
- **Frontend:** HTML5, CSS3, Bootstrap 5.3, Bootstrap Icons, Vanilla JavaScript (AJAX), Chart.js 4
- **Backend:** PHP 8+ (strict types, PDO prepared statements, bcrypt password hashing, pure-PHP PDF 1.4 receipt generator)
- **Database:** MySQL 8.0+ / MariaDB 10.4+ (`rentease_db`)

## Implemented Phases & Modules (Phases 1–6)
- **Phase 1 — Authentication & Role-Based Dashboards:** Separate Admin, Tenant, and Caretaker login portals, hardened sessions (`rentease_sid`), CSRF protection, notification bell with AJAX mark-read, and live database-driven dashboards.
- **Phase 2 — Tenant & Flat Management:** Searchable/filterable flat and tenant directories, transactional tenant + user account provisioning, one-time temporary credentials, automatic flat occupancy sync, and safe deactivation/archiving.
- **Phase 3 — Complaint, Maintenance & Caretaker Management:** Tenant complaint submission with validated photo uploads, Admin assignment & internal/public response timeline, maintenance task scheduling with deadlines and repair costs, Caretaker task queue & completion photo uploads, and Caretaker workload tracking.
- **Phase 4 — Notice Board, Visitor Management & Expense Management:** Priority/pinned/scheduled/expiring notices, building visitor check-in/check-out with duplicate active entry prevention and tenant flat-scoped visitor log, and building expense tracking with receipt uploads and Chart.js monthly/category analytics.
- **Phase 5 — Rent & Utility Bill Management:** Individual and bulk monthly rent bill generation with flat rent auto-lookup, discount/adjustment/late fee calculation, category-based utility bills with optional `bill_reference`, overdue status detection, and Tenant **My Bills** portal.
- **Phase 6 — Payment Management & Digital Receipts:** Full and partial payments across Cash, Bank Transfer, bKash, Nagad, Rocket, and Other; duplicate transaction reference & overpayment prevention; transactional bill balance updates; printable HTML digital receipts and downloadable PDF receipts; and Tenant **Payments & Receipts** portal.

## Project Structure
```text
SMART BUILDING MANAGEMENT/
├── admin/                  # Admin management pages (30 files)
├── assets/
│   ├── css/style.css       # Custom theme, mobile responsive & @media print styles
│   ├── images/logo.svg     # Brand emblem
│   └── js/app.js           # Sidebar toggle & AJAX notification handler
├── auth/
│   ├── login_process.php   # Role-enforced POST login handler
│   └── notifications_read.php # AJAX mark-all-read endpoint
├── caretaker/              # Caretaker dashboard & assigned task pages
├── config/
│   ├── config.php          # App constants & auto-detected BASE_URL
│   └── database.php        # PDO MySQL connection singleton
├── database/
│   ├── database.sql        # Base 14-table schema & seed data
│   ├── phase2_migration.sql
│   ├── phase3_migration.sql
│   ├── phase4_migration.sql
│   ├── phase5_migration.sql
│   └── phase6_migration.sql
├── includes/               # Auth, CSRF, session, functions, PDF helper, layout partials
├── receipts/               # Printable HTML receipt & PDF download endpoints
├── tenant/                 # Tenant dashboard, bills, payments, complaints, notices, visitors
├── uploads/                # Protected image uploads (.htaccess blocks script execution)
├── index.php               # Entry redirector
├── login.php               # Multi-portal login (Admin / Tenant / Caretaker)
├── logout.php              # CSRF-protected session termination
└── README.md
```

## Database Installation & Migration Order
1. Start **Apache** and **MySQL** in the **XAMPP Control Panel**.
2. Open **phpMyAdmin** (`http://localhost/phpmyadmin`) or use the MySQL CLI.
3. Import the base schema first, then apply the Phase 2–6 migrations in exact order:
   1. `database/database.sql`
   2. `database/phase2_migration.sql`
   3. `database/phase3_migration.sql`
   4. `database/phase4_migration.sql`
   5. `database/phase5_migration.sql`
   6. `database/phase6_migration.sql`

### MySQL CLI Example
```powershell
C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE p:/SMART BUILDING MANAGEMENT/database/database.sql;"
C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE p:/SMART BUILDING MANAGEMENT/database/phase2_migration.sql;"
C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE p:/SMART BUILDING MANAGEMENT/database/phase3_migration.sql;"
C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE p:/SMART BUILDING MANAGEMENT/database/phase4_migration.sql;"
C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE p:/SMART BUILDING MANAGEMENT/database/phase5_migration.sql;"
C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE p:/SMART BUILDING MANAGEMENT/database/phase6_migration.sql;"
```

## Running with XAMPP
1. Copy or symlink this folder to `C:\xampp\htdocs\SmartBuilding` (or configure an Apache `Alias /SmartBuilding "p:/SMART BUILDING MANAGEMENT"`).
2. Verify database settings in `config/database.php` (defaults: host `127.0.0.1`, port `3306`, db `rentease_db`, user `root`, password empty).
3. Open `http://localhost/SmartBuilding/` in your browser.

## Seeded Test Credentials
| Role | Portal Tab | Email | Password |
| :--- | :--- | :--- | :--- |
| **Admin / Owner** | Admin | `admin@rentease.local` | `Admin@123` |
| **Tenant (Flat 1A)** | Tenant | `nusrat@rentease.local` | `Tenant@123` |
| **Tenant (Flat 2A)** | Tenant | `rafiqul@rentease.local` | `Tenant@123` |
| **Caretaker** | Caretaker | `caretaker@rentease.local` | `Caretaker@123` |
