# RentEase – Smart Building Management System

A full-stack PHP 8+ & MySQL web application for single-building property, tenant, billing, maintenance, and financial operations, architected with `building_id` isolation for seamless future expansion into a Multi-Building SaaS platform.

## Technology Stack
- **Frontend:** HTML5, CSS3, Bootstrap 5.3, Bootstrap Icons, Vanilla JavaScript (AJAX), Chart.js 4
- **Backend:** PHP 8+ (strict types, PDO prepared statements, bcrypt password hashing)
- **Database:** MySQL 8.0+ / MariaDB 10.4+ (`rentease_db`)

## Project Structure
```text
RentEase/
├── admin/
│   └── dashboard.php          # Admin / Owner KPIs, Chart.js analytics, approvals, flats
├── assets/
│   ├── css/style.css          # Custom dashboard & auth theme
│   ├── images/logo.svg        # Brand emblem
│   └── js/app.js              # Sidebar toggle & AJAX notification handler
├── auth/
│   ├── login_process.php      # Role-enforced POST login handler
│   └── notifications_read.php # AJAX endpoint to mark notifications read
├── caretaker/
│   └── dashboard.php          # Caretaker assigned complaints & maintenance queue
├── config/
│   ├── config.php             # App constants & auto-detected BASE_URL
│   └── database.php           # PDO MySQL connection singleton
├── database/
│   └── database.sql           # Normalized 14-table schema + evergreen seed data
├── includes/
│   ├── auth.php               # Authentication & role authorization guards
│   ├── csrf.php               # CSRF token generation & validation
│   ├── footer.php             # Shared HTML footer & JS bundles
│   ├── functions.php          # Escaping, formatting, badges, notification helpers
│   ├── header.php             # Shared HTML head & CSS links
│   ├── session.php            # Hardened PHP session initialization
│   ├── sidebar.php            # Role-aware sidebar navigation
│   └── topbar.php             # Responsive topbar, notification bell, profile menu
├── tenant/
│   └── dashboard.php          # Tenant-isolated flat info, bills, payments & notices
├── uploads/
│   ├── .htaccess              # Blocks script execution in uploads
│   ├── avatars/
│   └── complaints/
├── index.php                  # Entry redirector
├── login.php                  # Multi-portal login (Admin / Tenant / Caretaker)
├── logout.php                 # CSRF-protected session termination
└── README.md
```

## Database Installation
1. Start **Apache** and **MySQL** in the **XAMPP Control Panel**.
2. Open **phpMyAdmin** at `http://localhost/phpmyadmin` (or use the MySQL CLI).
3. Import `database/database.sql` — it automatically creates the `rentease_db` database, all 14 normalized tables, foreign keys, indexes, and sample seed data.

### MySQL CLI Alternative
```powershell
C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE p:/SMART BUILDING MANAGEMENT/database/database.sql;"
```

## Running with XAMPP
1. Place or symlink the project directory inside `C:\xampp\htdocs\RentEase` (or configure an Apache Alias / VirtualHost pointing to this project folder).
2. Verify database settings in `config/database.php` (defaults: host `127.0.0.1`, db `rentease_db`, user `root`, password empty).
3. Open `http://localhost/RentEase/` in your browser.

## Seeded Test Credentials
| Role | Portal Tab | Email | Password |
| :--- | :--- | :--- | :--- |
| **Admin / Owner** | Admin | `admin@rentease.local` | `Admin@123` |
| **Tenant (Flat 1A)** | Tenant | `nusrat@rentease.local` | `Tenant@123` |
| **Tenant (Flat 2A)** | Tenant | `rafiqul@rentease.local` | `Tenant@123` |
| **Caretaker** | Caretaker | `caretaker@rentease.local` | `Caretaker@123` |

## Development Roadmap
- **Phase 1 (Complete):** Project structure, 14-table `rentease_db` schema, hardened auth & CSRF/XSS/SQLi protection, role-isolated Admin/Tenant/Caretaker dashboards.
- **Phase 2:** Tenant & Flat Management CRUD.
- **Phase 3:** Rent Billing, Utility Bills & Manual Payment Verification.
- **Phase 4:** Complaints, Maintenance Tasks & Caretaker Management.
- **Phase 5:** Notice Board, Visitors, Expenses & Notifications.
- **Phase 6:** PDF Receipts, Financial Reports, Security & Responsive QA.
