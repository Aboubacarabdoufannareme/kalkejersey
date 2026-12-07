# KalkeJersey

KalkeJersey is a PHP e-commerce application for a football-jersey shop.
Customers browse a catalog of jerseys, build a cart, check out with cash
on delivery, manual Mobile Money, bank transfer, or Paystack (card &
Ghana Mobile Money), and manage orders through a customer account area.
Administrators manage products, inventory, orders, payments, refunds,
shipping, customers, and custom jersey requests from a dedicated admin
panel.

## Features

### Customers

- Product catalog with categories, variants (size/fit), and images
- Shopping cart tied to the PHP session
- Guest checkout and customer accounts (register / login / addresses /
  order history / custom requests)
- Checkout with multiple payment methods:
  - Cash on delivery
  - Manual Mobile Money (admin-verified)
  - Bank transfer (admin-verified)
  - **Paystack** — hosted card & Mobile Money checkout in GHS, with
    server-verified settlement via callback and webhook
- Order confirmation and payment retry page (`pay.php`)
- Custom jersey requests with quote workflow

### Administrators

- Admin login with throttling (`kj_login_attempts`)
- Product, category, variant, image, and inventory management
- Order management: status transitions, manual payment verification for
  non-Paystack methods, payment attempt audit trail
- Refund workflow (initiate → processing → completed) — internal
  tracking only; Paystack refunds are performed manually via the
  Paystack dashboard
- Paystack payment attempts list, duplicate-charge (`review_required`)
  warnings, and reconciliation alerts for disputes/external refunds
- Customers, shipping zones/rates, reports, notifications, audit log

## Technology stack

- **PHP 8.1+** (developed on 8.2), no framework — plain PHP + PDO
- **MySQL / MariaDB** — all tables prefixed `kj_`
- **Apache** (XAMPP locally); no mod_rewrite required — every page is a
  physical `.php` file
- **Paystack** API (initialize / verify transaction, HMAC-SHA512 webhook
  signatures) — test mode during development
- No Composer, Node, or build step

Required PHP extensions: `pdo_mysql`, `curl`, `mbstring`, `fileinfo`,
`openssl`, `session`, and **`bcmath`** (refund calculations fail without
it).

## Local setup (XAMPP)

1. Copy the project to `C:\xampp\htdocs\kalkejersey` (or your web root).
2. Ensure Apache and MySQL are running in the XAMPP control panel.
3. Create the database and import a dump:

   ```bat
   C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE DATABASE kalkejersey_db CHARACTER SET utf8mb4"
   C:\xampp\mysql\bin\mysql.exe -u root kalkejersey_db < path\to\dump.sql
   ```

   There is no base schema file in the repo — obtain a dump from the
   team or export the dev database (`database/backup_db.bat`).
4. Browse to `http://localhost/kalkejersey/public/`.

The app connects with `root` / empty password on `127.0.0.1` by default
(`app/config/database.php`). For any non-local environment, set
`APP_ENV=production` plus `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`.

## Database setup overview

- 26 `kj_*` tables (orders, order items/status history, payments,
  refunds, products/variants/images, categories, carts, customers,
  addresses, custom requests/quotes, shipping, notifications, admin
  activity, login attempts, Paystack attempts/events, etc.).
- Schema changes are applied by the idempotent CLI scripts in
  `database/` (`migrate_*.php`, `create_custom_requests_table.php`,
  `add_payment_ref_unique.php`). They all refuse to run outside CLI.
- `database/create_admin.php` interactively creates an admin account.
- `database/backup_db.bat` produces timestamped `mysqldump` backups —
  see `database/BACKUP.md`.

## Paystack (test mode)

Paystack is optional at runtime: if credentials are missing or invalid,
the checkout simply hides the Paystack option — the rest of the store
keeps working.

1. Create `config/paystack_cred.php` (gitignored — **never commit it**)
   defining `PAYSTACK_SECRET_KEY` and `PAYSTACK_PUBLIC_KEY` with your
   **test** keys (`sk_test_…` / `pk_test_…`).
2. `config/paystack.php` holds the non-secret callback/webhook URLs —
   update them for your domain before going live.
3. In the Paystack dashboard (test mode), register the webhook URL
   `…/public/paystack/webhook.php` for `charge.success`,
   `charge.failed`, `charge.dispute.create`, `charge.dispute.resolve`,
   and `refund.processed`.
4. Test cards: `4084084084084081` (success), `4000000000000002`
   (declined).

> **SECURITY WARNING:** `config/paystack_cred.php` contains secret API
> keys. It is excluded by `.gitignore` and must never be committed,
> shared, or logged. Each environment (local, staging, production)
> keeps its own copy with appropriately-scoped keys.

See `docs/PAYSTACK_INTEGRATION.md` for the full architecture, flows,
and production checklist.

## Testing

CLI test suites live in `storage/` (all guarded to CLI-only, fixtures
are tagged and self-cleaning):

```bat
C:\xampp\php\php.exe storage\test_paystack_service.php
C:\xampp\php\php.exe storage\test_paystack_settlement.php
C:\xampp\php\php.exe storage\test_paystack_integration.php
C:\xampp\php\php.exe storage\test_paystack_audit_fixes.php
```

plus the pre-existing admin/auth/cart/payment/refund suites.

## Deployment prerequisites

- PHP ≥ 8.1 with the extensions listed above (confirm `bcmath`)
- MySQL/MariaDB with a `kj_`-prefixed schema (import a dump — there is
  no standalone schema installer)
- Web root pointed at `public/` so `app/`, `config/`, `database/`, and
  `storage/` are not web-accessible
- HTTPS (required for Paystack live mode and secure session cookies)
- `APP_ENV=production` + `DB_*` environment variables, or an equivalent
  server-level configuration mechanism
- `public/assets/images/products/` writable by PHP (product uploads)
- Live Paystack keys in a server-local `config/paystack_cred.php`
  (never committed) and HTTPS callback/webhook URLs

## Project layout

```
app/         config, helpers, models, services, views
config/      paystack.php (URLs) + paystack_cred.php (gitignored keys)
public/      web root — all entry-point .php pages, assets
database/    CLI migrations, admin creation, backup tooling
docs/        PAYSTACK_INTEGRATION.md
storage/     CLI test suites (.htaccess denies web access)
```

## First-time deploy after git clone
1. `cp config/database_cred.example.php config/database_cred.php` and fill in real DB creds
2. `cd database && php create_admin.php` (creates initial admin)
3. Run all migrations in order:
   php create_custom_requests_table.php
   php migrate_refunds_schema.php
   php migrate_inventory_schema.php
   php migrate_quotes_notifications.php
   php migrate_guest_quote_tokens.php
   php migrate_admin_management.php
   php migrate_paystack.php
   php migrate_paystack_attempts.php
   php migrate_paystack_attempt_review.php
   php migrate_admin_activity_nullable.php
   php migrate_l5_indexes.php
