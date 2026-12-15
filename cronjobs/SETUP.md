# Scheduled low-stock alerts (Windows Task Scheduler)

## 1. Replace / add the files
Copy these 3 files into your project's `cronjobs\` folder (overwrite `inventory_checker.php`):
- `inventory_checker.php`  (rewritten – now reuses the app's `notify_low_stock()`)
- `run_inventory_checker.bat`  (edit `PHP_EXE` if PHP isn't at `C:\xampp\php\php.exe`)
- `install_scheduled_task.ps1`

## 2. Test manually first
```
C:\xampp\php\php.exe "C:\xampp\htdocs\toner-management-system\cronjobs\inventory_checker.php" --force
```
Check `cronjobs\inventory_checker.log` and `storage\mail.log`. `--force` ignores the cooldown.

## 3. Register the task
Open PowerShell **as Administrator**:
```
cd "C:\xampp\htdocs\toner-management-system\cronjobs"
Set-ExecutionPolicy -Scope Process Bypass
.\install_scheduled_task.ps1 -EveryMinutes 60
```
It runs as SYSTEM (works with nobody logged in) and does one test run immediately.

## Prerequisites (the usual reasons it fails)
- **Email Configuration page**: SMTP host/user, Gmail App Password and Alert recipient must be saved.
  Your `storage\mail.log` currently shows "SMTP password not set" – re-enter it there.
- **CLI PHP extensions**: `pdo_sqlsrv` and `openssl` must be enabled in the php.ini used by `php.exe`
  (check with `php -m`). The script tells you if one is missing.
- **Same folder path**: the saved SMTP password is encrypted with a key derived from the `config` folder path.
  Run the task from the same folder the web app uses (or set env var `TONER_MAIL_ENC_KEY` system-wide).
- SQL Server `VMAPPS2` and the SMTP server must be reachable from the machine running the task.

## Behaviour
- Same cooldown file as the web app (`storage\low_stock_alerts.json`) → no duplicate emails.
- Task Scheduler "Last Run Result" = 0 on success, 1 on error (details in the log).
