# IMS — Inventory Management System
**Version:** 1.0 | **Stack:** PHP 8+, MySQL, Tailwind CSS, Vanilla JS

---

## Setup Instructions

### 1. Create the database
```sql
CREATE DATABASE ims_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### 2. Run the migration
```bash
mysql -u root -p ims_db < database/migrations/001_create_tables.sql
```

### 3. Configure the application
Edit `config/config.php` and set:
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'ims_db');
define('DB_USER', 'your_db_user');
define('DB_PASS', 'your_db_password');
define('BASE_URL', 'http://localhost/ims/public');  // no trailing slash
```

### 4. Set document root
Point your web server document root to the **`public/`** directory.

For Apache virtual host:
```apache
<VirtualHost *:80>
    ServerName ims.local
    DocumentRoot /path/to/ims/public
    <Directory /path/to/ims/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

For XAMPP/WAMP: place the entire `ims/` folder inside `htdocs/` and set `BASE_URL` to `http://localhost/ims/public`.

### 5. Set upload directory permissions
```bash
chmod 755 public/uploads/
```

### 6. Login
- **URL:** `http://your-domain/` (or `http://localhost/ims/public/`)
- **Username:** `admin`
- **Password:** `admin123`
- **Change the password immediately** after first login via your MySQL client:
  ```sql
  UPDATE users SET password_hash = '$2y$10$YOUR_BCRYPT_HASH' WHERE username='admin';
  ```
  Generate a hash in PHP: `password_hash('your_new_password', PASSWORD_BCRYPT)`

---

## Project Structure

```
ims/
├── .htaccess                    # Blocks direct access to src/config
├── config/
│   └── config.php               # Database, paths, session settings
├── database/
│   └── migrations/
│       └── 001_create_tables.sql
├── logs/                        # Application error logs (auto-created)
├── public/                      # WEB ROOT — point server here
│   ├── .htaccess
│   ├── index.php                # Dashboard
│   ├── login.php
│   ├── logout.php
│   ├── products.php
│   ├── categories.php
│   ├── inventory.php
│   ├── opening_stock.php
│   ├── closing_stock.php
│   ├── sales.php
│   ├── expenses.php
│   ├── financial.php
│   ├── reports.php
│   ├── css/                     # Reserved for custom CSS
│   ├── js/                      # Reserved for custom JS
│   └── uploads/                 # Product images
└── src/
    ├── bootstrap.php            # Autoloader + session + headers
    ├── Helpers/
    │   ├── Database.php         # PDO singleton wrapper
    │   └── helpers.php          # Auth, CSRF, Flash, Sanitize, helpers
    ├── Models/
    │   ├── CategoryModel.php
    │   ├── ProductModel.php
    │   ├── InventoryModel.php
    │   ├── SaleModel.php
    │   ├── StockModel.php       # OpeningStockModel + ClosingStockModel
    │   └── FinancialModel.php   # ExpenseModel + FinancialModel
    └── Views/
        ├── layouts/
        │   └── main.php         # Sidebar layout + header + flash
        └── view_helper.php      # renderView(), paginationHtml(), sortLink()
```

---

## Features

| Module | Capabilities |
|---|---|
| **Dashboard** | 6 KPI cards, 30-day bar/line charts (Chart.js), low stock alerts |
| **Products** | Full CRUD, image upload, soft delete, margin %, reorder alerts |
| **Categories** | CRUD, product count, deletion guard |
| **Inventory** | Consolidated view, manual adjustments with notes, full movement history |
| **Opening Stock** | Bulk daily entry, auto-populated from previous closing |
| **Closing Stock** | Bulk entry, live variance calculation, colour-coded variance display |
| **Sales** | Multi-line sale builder with live totals, COGS tracking, void (same-day) |
| **Expenses** | 7 predefined categories, CRUD, category summary |
| **Financial** | P&L by date range, daily summary, CSV export |
| **Reports** | 5 report types (Inventory, Sales, Expenses, Movements, Reconciliation), all with CSV export |

---

## Security
- Bcrypt password hashing
- CSRF tokens on all forms
- Prepared statements (SQL injection prevention)
- Session idle timeout (1 hour default)
- Account lockout after 5 failed login attempts (15 min)
- Upload directory script execution blocked
- Security response headers (X-Frame-Options, X-Content-Type-Options)

---

## Requirements
- PHP 8.0+
- MySQL 8.0+
- Apache (mod_rewrite) or Nginx
- Internet access for CDN assets (Tailwind CSS, Chart.js, Alpine.js)
