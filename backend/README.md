# School SaaS backend

Laravel 13 + Livewire on PostgreSQL. The spec is `../docs/ARCHITECTURE.md`; the rules for changing this code are in `AGENTS.md`.

## Set up

You need PHP 8.3 or newer, Composer, Node and a local PostgreSQL 16 or newer that you can reach as a superuser. (The list screens check a paging cursor with `pg_input_is_valid()`, which PostgreSQL 16 added; `composer test` refuses an older server.)

```sh
cp .env.example .env
cp .env.testing.example .env.testing
composer setup        # installs, creates the roles and databases, migrates `sms`, builds assets
```

`composer setup` runs `bin/setup-db.sh`, which creates three roles and two databases and is safe to run again:

| Role | Used for |
|---|---|
| `sms_owner` | Owns the tables and runs migrations (connection `pgsql_owner`). |
| `sms_app` | What the app, the queue worker and the tests connect as. Subject to row-level security. |
| `sms_definer` | Owns the few cross-school lookup functions. Cannot log in. |

Migrations always run as the owner:

```sh
php artisan migrate --database=pgsql_owner
```

## Run

```sh
composer dev
```

This starts the web server, the queue workers, the log viewer and Vite. The main worker serves `notifications`, `default` and `imports`; login codes travel on `notifications`. A second worker serves heavy report exports on their own `reports` connection, which allows a run up to 9 minutes. Locally, emailed codes go to `storage/logs/laravel.log` and texted codes to `storage/logs/sms.log`.

To run a worker by hand:

```sh
php artisan queue:work --queue=notifications,default,imports
php artisan queue:work reports --queue=reports
```

## Test

```sh
composer test                 # migrates sms_test from scratch, then runs Pest
composer test -- --parallel
composer test -- tests/Platform/Identity     # one directory or file
composer analyse              # PHPStan / Larastan at max level
vendor/bin/pint --test
```

`composer test` refuses to run unless every connection really reaches `sms_test`.
