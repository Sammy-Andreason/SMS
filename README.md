# School SaaS

A multi-school school-management system: one database, many schools, kept apart by row-level security. The backend
(Laravel 13, Livewire, PostgreSQL) is in `backend/`; its rules for changing code are in `backend/AGENTS.md` and the
spec is `docs/ARCHITECTURE.md`. The mobile app comes with Stage 2 (Task 18), and so does its part of this file.

Every command below runs in `backend/`.

## 1. The database roles

You need PHP 8.3 or newer, Composer, Node and a local PostgreSQL 17 (what CI runs; `composer test`
refuses anything older than 16) that you can reach as a superuser.

```sh
cp .env.example .env
cp .env.testing.example .env.testing
composer setup        # installs, runs bin/setup-db.sh, migrates `sms`, builds the assets
```

`bin/setup-db.sh` (safe to run again; run it as a Postgres superuser, or set `SMS_DB_SUPERUSER`, `SMS_DB_HOST`,
`SMS_DB_PORT`) creates the databases `sms` (development) and `sms_test` (tests only) and three roles:

| Role | Used for |
|---|---|
| `sms_owner` | Owns the tables and runs migrations (connection `pgsql_owner`). |
| `sms_app` | The app, the queue workers and the tests. No bypass of row-level security. |
| `sms_definer` | Owns the five cross-school lookup functions. Cannot log in. |

Migrations always run as the owner, and on `sms` only ever forward:

```sh
php artisan migrate --database=pgsql_owner
```

## 2. Run the backend

```sh
composer dev
```

starts the web server, both queue workers, the log viewer and Vite, but not the scheduler: start
`php artisan schedule:work` beside it when you need dues generation, fee reminders or the nightly check. Or run
each part by hand:

```sh
php artisan serve                                              # http://localhost:8000
php artisan queue:work --queue=notifications,default,imports   # login codes, imports, fees jobs
php artisan queue:work reports --queue=reports                 # heavy report exports, on their own connection
php artisan schedule:work                                      # the scheduler: runs schedule:run every minute
```

In production the scheduler is a cron entry, `* * * * * php artisan schedule:run`, and both workers run under a
supervisor. Nearly every scheduled entry only queues jobs (dues generation, fee reminders, the nightly
`ledger:verify`, clean-ups; two clean-up commands run in the scheduler itself), so little runs without the first
worker.

## 3. Sign in

There are no passwords. Open `/s/<school-slug>/login` (staff) or `/login` (the platform owner, whose area is `/owner`),
give your email or phone, and type the six-digit code. Locally nothing is sent: an emailed code is written to
`storage/logs/laravel.log` (look for "login code is"), a texted one to `storage/logs/sms.log`.

To make a platform owner: `php artisan sms:make-owner "Your Name" --email=you@example.com`.

## 4. The demo seed

```sh
php artisan db:seed --class=DemoSeeder
```

Local and testing environments only. It adds **Demo Pilot School** (`/s/demo-pilot-school`, with Books and Fees
set up) and **Second Demo School** (`/s/second-demo-school`, people only), does nothing once they exist, and refuses
a seed that stopped midway. Everyone in it is invented. What it holds is listed in
`backend/database/seeders/DemoSeeder.php`. The sign-ins: the owner `owner@demo-sms.example`; in the pilot
`admin@demo-pilot-school.example`, `accounts@demo-pilot-school.example` and `principal@demo-pilot-school.example`; in
the second school `admin@second-demo-school.example`.

`php artisan ledger:verify --school=demo-pilot-school` should say the books check out.

## 5. The gates

Every change ends with all of these passing:

```sh
composer test                    # migrates sms_test from scratch, then runs Pest (it refuses any other database)
composer test -- --parallel
composer analyse                 # PHPStan / Larastan at max level
vendor/bin/pint --test
composer mutate                  # mutation testing of the money code: 100% or it fails
npm run build
```

`composer test -- tests/Feature/DemoSeedTest.php` runs one file.
