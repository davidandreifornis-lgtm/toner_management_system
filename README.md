# Toner Inventory

PHP + vanilla JS app on **SQL Server** (PDO sqlsrv). Tracks toner/ink stock: MRR deliveries (looked up from the ERP),
stock issuance to departments/locations, defective returns (flag → send to supplier → replacement), low-stock email alerts.

## Setup
1. Create database `toner_inventory` and run `sql/schema.sql` (idempotent; also adds `toner_app_settings` and `toner_defective_units`, which otherwise create themselves on first use). Optional demo rows: `sql/seed_data.sql`.
2. Edit `config/database.php` (server, **database name**, credentials). Check `/api/health.php` shows `status: up`.
3. Sign in, open **Email alerts**, enter SMTP settings once.
4. Schedule `cronjobs/run_inventory_checker.bat` (daily, e.g. 07:00). See `cronjobs/SETUP.md`.

## Changing the look (only needed if you edit colours/markup)
The UI has no CDN dependencies. Colours live in `tools/tailwind.config.js`; component styles in `assets/css/app.css`.
```
cd tools && npm install && npm run build:css   # regenerates assets/css/tailwind.css
```

## Layout
```
api/        one file per endpoint (JSON)        config/   db, auth, mailer, activity log
assets/js/  core/ services/ views/ modals/      partials/ PHP fragments (layout + views + modals)
sql/        schema.sql, seed_data.sql           cronjobs/ low-stock checker
storage/    runtime only (mail log, cooldown, mail key) - never commit
```
Roles: every user is an admin. Dates are stored UTC (`created_at`) and shown in Asia/Manila.
