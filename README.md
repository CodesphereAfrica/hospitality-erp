# Hospitality ERP

Multi-tenant hotel management for CodeSphere Africa. Laravel 13, Blade, Tailwind, Alpine, Chart.js, MySQL or MariaDB.

See `docs/STATUS.md` for what is built, what is only partly built and what is missing.

## Try it on your computer

You need PHP 8.3 or newer (with `pdo_mysql`, `mbstring`, `intl`, `gd`, `zip`, `sodium`), Composer, and MySQL 8 or MariaDB 10.6 or newer. Node is only needed if you change the CSS or JavaScript.

```bash
composer install
cp .env.example .env
php artisan key:generate
# create an empty database, then set DB_DATABASE, DB_USERNAME and DB_PASSWORD in .env
php artisan migrate --seed
php artisan db:seed --class=DemoSeeder      # optional: a fictional guest house with 30 days of activity
php artisan serve
```

Open http://localhost:8000. If a migration stops halfway, fix the cause and run `php artisan migrate:fresh --seed`, which empties the database and starts again. If MySQL reports error 1419 while migrating, set `log_bin_trust_function_creators=1`: the migration creates triggers.

Demo accounts. The password is `Demo-hotel-2026`, unless you set `DEMO_PASSWORD` in `.env` before loading the demo. When you do, `admin@demo.test` gets its own random password, shown once on screen, so you can share the other users safely:

| Sign in at | Account | Who |
|---|---|---|
| `/login` | `owner@demo.test` | Owner, sees everything |
| `/login` | `reception@demo.test` | Receptionist |
| `/login` | `housekeeping@demo.test` | Housekeeping supervisor |
| `/login` | `restaurant@demo.test` | Restaurant manager |
| `/login` | `finance@demo.test` | Finance manager |
| `/login` | `kigali@demo.test` | Receptionist who can only use the Kigali guest house |
| `/platform/login` | `admin@demo.test` | CodeSphere Africa administrator |

The booking site is at `/stay/imisozi-lakeside-guest-house/imisozi-lakeside-guest-house`. Guest pages open from Rooms > Room codes. Outside production, a "Test payment" method lets you try online payment without a provider account.

Two more commands keep things moving while you test: `php artisan schedule:work` and `php artisan queue:work`.

## Put a demo online

On a new Ubuntu 24.04 server with 2 GB of memory or more, after pointing the domain at its IP address:

```bash
apt-get update && apt-get install -y unzip
unzip hospitality-erp.zip && cd hospitality-erp
sudo bash deploy/setup-demo.sh demo.example.com you@example.com
```

It asks for the demo password, installs everything, loads the sample data and turns on HTTPS. Run the same command again to update the files. Add `--reload` to erase what visitors changed and start again; this also makes a new `admin@demo.test` password.

## Go live

1. A Linux server with PHP-FPM, Nginx, MySQL or MariaDB, and Supervisor. Redis is recommended for cache, sessions and queues.
2. Point Nginx at `public/`. Examples are in `deploy/`.
3. In `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, `SESSION_SECURE_COOKIE=true`, the database, a real `MAIL_*` server, and `BACKUP_KEY`.
4. Create the backup key with `php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"`. **Keep `APP_KEY` and `BACKUP_KEY` somewhere outside the server.** Without `APP_KEY`, identity numbers and provider keys cannot be read. Without `BACKUP_KEY`, backups cannot be restored.
5. Install:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force --seed
php artisan erp:admin you@company.com "Your Name"
php artisan optimize
```

6. Add the scheduler to cron: `* * * * * cd /var/www/hospitality-erp && php artisan schedule:run >> /dev/null 2>&1`
7. Run queue workers with Supervisor (`deploy/supervisor.conf`).
8. Sign in at `/platform/login`, turn on two-step sign-in, set plan prices, and add the payment account that receives subscriptions (System page).

Never run `DemoSeeder` on a live server. It refuses when `APP_ENV=production`.

Upgrading a copy you already use: replace the files, keep your `.env`, then run `php artisan migrate`. Your data stays. To add the second demo guest house to an existing demo: `php artisan db:seed --class=SecondPropertyDemoSeeder`.

To update: `php artisan down`, deploy the code, `composer install --no-dev`, `php artisan migrate --force`, `php artisan optimize`, `php artisan queue:restart`, `php artisan up`.

## Backups

`php artisan erp:backup` runs daily at 01:30 UTC and writes an encrypted copy of the database and uploaded files to `storage/app/private/backups`. **Copy that folder to another machine**; a backup on the same server does not survive losing the server. Practise a restore every month:

```bash
mysql -e "create database hms_check"
php artisan erp:restore /path/to/file.erpbak hms_check --files=/tmp/restored-files
```

## Tests

```bash
mysql -e "create database hms_test"
php artisan test
```

The database user needs permission to create databases, because one test restores a backup into a new one.

## How it is organized

- `app/Support/Tenancy.php`, `TenantScope.php`, `TenantSchema.php`: tenant isolation. A query with no tenant throws.
- `app/Services`: business rules. Controllers only validate and call these.
- `app/Services/AvailabilityService.php`: the only place that decides whether a room is free.
- `app/Services/LedgerService.php`: the only place that posts to the accounts.
- `app/Services/Payments`, `app/Services/Fiscal`, `app/Services/Messaging`: one adapter per provider.
- `app/Support/Resources.php`: definitions of the simple lists (rooms, suppliers, employees and so on).

## API

Create a token under Profile. Send it as `Authorization: Bearer ...`.

| Method | Path |
|---|---|
| GET | `/api/v1/properties` |
| GET | `/api/v1/availability?room_type_id=&arrival=&departure=` |
| GET | `/api/v1/reservations?updated_since=` |
| POST | `/api/v1/reservations` (needs an `Idempotency-Key` header) |
| GET | `/api/v1/reservations/{id}` |
| POST | `/api/v1/reservations/{id}/cancel` |
