# School SaaS backend: rules for anyone (or any agent) changing this code

Laravel 13 + Livewire on PostgreSQL. One database, many schools, kept apart by row-level security.

Read before you change anything:

- `../docs/ARCHITECTURE.md` is the binding spec. Read the sections your task touches.
- `../docs/superpowers/plans/2026-11-08-stage-1-foundation.md` is the build plan. Build only the task you were given.

## Every change ends with these, all passing

```sh
composer test                 # migrates sms_test from scratch, then runs Pest
composer test -- --parallel
composer analyse              # PHPStan / Larastan at max level
vendor/bin/pint --test
```

- PHPStan stays at max with no baseline. An `ignoreErrors` entry or an inline `@phpstan-ignore` needs a comment saying why.
- Write the failing test first. The guard rails in `tests/GuardRails` check every new table, model, route and component automatically; never loosen one to get a change through.
- Tests use the `sms_test` database only. Never run `migrate:fresh`, `db:wipe` or a rollback against `sms`.

## Tenancy

- Every table that is not in `App\Platform\Database\GlobalTables::ALL` is created with `$table->tenant()`.
- Every foreign key to a tenant table uses `$table->tenantForeign()`. Foreign keys are `ON DELETE RESTRICT`.
- A text column limited to an enum uses `$table->enum_check()`. Contact columns use `$table->contacts()`.
  - The exception: `suppliers` (Payables) is not a login, so it has no lookup indexes and its phone may be a landline (`Phone::STORED_WITH_LANDLINE_PATTERN`). Its email and phone are checked by their own CHECKs.
- Every tenant model uses `BelongsToSchool` and carries `#[Classified(DataClass::...)]`. Master and Config models use `Auditable`.
- One school must never learn anything about another, including whether an email, phone or CID exists there.
- Modules write through loaded models, not query builders, and use the `DB` facade only for `transaction` and `afterCommit`. Raw queries live in `Platform` or a `Queries` directory.
- `Platform\` imports nothing from `Modules\`. A module reaches another only through its `Contracts\` or `Events\`.
- Every queued class extends `SchoolJob` or `PlatformJob`. Mailables and notifications are never queued themselves.

## Conventions

- Say **facilitator**, never "teacher": in UI text, in code, in keys. The role key is `facilitator`. A test fails on the other word.
- All user-facing text goes through `__()` with its key in `lang/en.json`.
- Keys are UUIDv7 (`HasUuids`). Time is UTC with `timestampsTz()`; business dates come from `SchoolClock::today()`.
- No passwords, no SoftDeletes, no polymorphic relations (audit subjects and Sanctum tokens are the two exceptions).
- Phones are stored as `+975` and 8 digits (prefixes 16, 17, 77); emails lowercase. Use `Phone::normalize` and `Identifier::normalizeEmail`.
- Livewire components are classes under a `Livewire` directory. No single-file or multi-file components.
- No Filament. The staff web is plain Livewire with the in-house UI kit.

## Packages

Install packages at their latest version with no constraint (`composer require vendor/package`). Do not pin a version unless the owner asks for one.
