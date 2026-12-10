# School Roles Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task by task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** Each school creates, renames and edits its own staff roles and ticks what each may do; the five current staff roles become editable records that start with exactly today's permissions, and every permission check reads the school's roles.

**Architecture:** Two new school-scoped Platform tables, `school_roles` and `school_role_permissions`, owned by `Platform\Authorization`. `staff_roles` (People) gains `role_id` pointing at a `school_roles` row. `SchoolAccess` reads the permissions of the roles a person holds once per request into `AccessContext`, which answers every gate from that in-memory set; parent, student and support access stay as `PermissionRegistry` grants them. The module manifests' `roleGrants` become the defaults for the five built-in roles: seeded into every school at creation and by migration, and synced into built-in roles when a module adds a permission later, unless the school already decided. A new manifest key, `roleRules`, says which ticks are locked on the school admin, which permissions travel together or follow from others, and which pairs are money controls (the warning). The Roles screen is a Settings tab.

**Tech Stack:** Laravel 13, Livewire 4 (class components), the in-house UI kit, PostgreSQL with per-school RLS, Pest, PHPStan/Larastan at max. No new packages.

**Spec:** `docs/superpowers/specs/2026-12-10-school-roles-design.md` (approved, binding). `docs/ARCHITECTURE.md` stays binding (§5 already planned "custom roles later become data, not a rewrite"). `backend/CLAUDE.md` holds the code rules; the root `CLAUDE.md` holds the build workflow.

**Starts after:** HEAD `7ac5ab80`. The pre-build verification (`2026-12-10-school-roles-verify.md`) is applied.

**Build order:** Tasks 1 to 7, then **Task 9, then Task 8** (ruling R14). One writer at a time throughout: no two tasks run side by side.

## Global Constraints

- **Tenancy.** PostgreSQL row-level security per school. Every new table is created with `$table->tenant()`; every foreign key to a tenant table uses `$table->tenantForeign()` (`ON DELETE RESTRICT`). Every tenant model uses `BelongsToSchool` and carries `#[Classified(...)]`; Master and Config models use `Auditable` and get a morph-map alias. One school never sees or affects another's roles.
- **School setting.** Only `Platform\Tenancy` and `Platform\Database` touch `app.school_id` or `set_config` (ArchitectureTest). Code that works across schools uses `CurrentSchool::run`, outside any transaction.
- **Raw queries.** `DB::table`, `DB::statement` and query-builder writes on models live in `Platform` or a `Queries` directory only. Modules write through loaded models. Module migrations use `Schema` and the Blueprint macros only.
- **Additive migrations on the dev database.** Never `migrate:fresh`, `db:wipe` or a rollback against `sms`. Nothing is dropped: `staff_roles.role` stays (nullable, kept in step for built-in rows). Existing `staff_roles` rows keep working through the switch with no gap: `role_id` is added and backfilled before any code reads it. Run new migrations on the dev database with `php artisan migrate --database=pgsql_owner`.
- **Words.** "facilitator", never "teacher", in UI text, code and keys. No em dashes in any text a person reads (screens, translation files, docs). All user text goes through `__()` with its key in `lang/en.json`. Plain, non-technical wording on screens.
- **Code checks permissions, never role names.** The only role checked by key stays the built-in `school_admin` (last-admin rule, lock-out rules, first admin, own-role warning).
- **The maker-is-never-the-approver rule stays in code** (`ApprovalGuard`, `SameDayRule`) whatever the roles say.
- **Quality bars.** PHPStan max, no baseline; an ignore needs a comment saying why. Pest; tests first (write the failing test, see it fail, then implement). The guard rails in `tests/GuardRails` are never loosened to get a change through.
- **Packages.** None expected. If one is needed, install the latest version unpinned (`composer require vendor/package`).
- **Light gates per task** (root `CLAUDE.md` rule 4): `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test`, plus `npm run build` when a view or CSS changed. The serial run, seed sweeps and mutation testing run once, in Task 10.
- **Reviews** (root `CLAUDE.md` rule 3). A task marked **Decides permissions** changes who may do what (amounts, approvals or the close can follow from it) and gets its own task review, then one fix round for Critical and Important findings; Minor findings go on the phase's minors list in the ledger. Other tasks are covered by the whole-phase review.
- **Commits** stay on local `main`; the owner pushes. Each commit message ends with exactly this trailer line and no other (no Co-Authored-By line):
  `Claude-Session: https://claude.ai/code/session_01TXFTEZ2UgiHcmCYE5TCKUF`
- **Rulings.** A judgment call made while building goes in this plan's ledger (bottom of this file) with the cost if wrong, for the owner to confirm at the end.

## Review Focus

1. **A person whose only role is a custom one is staff.** "Website editor" alone must sign in to the staff web, reach a screen their ticks allow and be refused the rest; today `hasAnyRole()`, `isStaff()` and `SchoolAccess`'s `staffId` all key off enum roles and would refuse them. Pinned in Task 6 (access) and Task 9 (screen, end to end).
2. **A crafted save cannot take the school's control of roles or staff away.** A Livewire payload that drops a locked tick from the school admin role, or adds `school.roles.manage` to another role, or names another school's role id, is refused or corrected in the Action, not only hidden on the screen. A staff manager without `school.roles.manage` cannot give a stronger role, nor change the email or phone of, archive or restore a staff member whose roles are stronger than their own (no take-over of the school admin's record through identity binding). Pinned in Task 7 and Task 3.
3. **Deleting a custom role while someone is being given it.** Two requests race: one deletes a custom role, the other saves a staff member with it. One wins cleanly (the FK refuses the other), the loser is answered in words, never a raw database error and never a staff row pointing at nothing. Both orders are pinned in Task 7 (the delete that loses, and the staff save that loses).
4. **A permission the school took away stays away.** The deploy sync, run again and again, grants a newly added permission to the built-in roles of every school (inactive ones too) and never re-grants one a school removed. Pinned in Task 5.
5. **A change takes effect on the next request, for people already signed in.** No permission is remembered past the request (web, Livewire update and API token alike). Pinned in Task 6 (per-request lookup) and Task 7 (edit then next request).

---

## Plan notes: where the design met the code as built

Each is a ruling the owner can overturn; the cost if wrong is in the ledger.

| # | Conflict or gap | Resolution in this plan |
|---|-----------------|-------------------------|
| P1 | `sms_owner` is `NOBYPASSRLS` and every tenant table forces RLS, so a migration cannot write school rows without setting the school; migrations run in a transaction, where `CurrentSchool::run` refuses; module migrations cannot use `DB::`. | Data migrations set `public $withinTransaction = false;` and loop every school (active or not) through one new Platform helper, `EverySchool::each()` (Task 2: each school in `CurrentSchool::run` and `DB::transaction`; unlike `ActiveSchools::each`, a failure is not caught, so a failed migration is never recorded as run), calling Platform or model code. Each is idempotent, so a rerun after a failure finishes the job. Schema changes sit in their own transactional migrations. |
| P2 | `AccessContext::roles` is `list<Role>`; a custom-role-only holder would be refused by `ResolveSchool` (`hasAnyRole`), `SetSchoolTenant` and `StaffSchools` (`isStaff`), and `AuditWriter` writes `roles[0]->value` as `actor_role`. | `AccessContext` gains the granted permission set and a `staff` flag (true for any staff role, custom included). `roles` keeps the built-in `Role` cases held (by `built_in` key) plus Parent, Student, Support. `actor_role` is the first built-in key as today, or `staff` for a custom-only holder. |
| P3 | Platform owns the roles and the screen but may not import People (`staff_roles`, staff). | Contracts bound by People: `StaffRoleSource::roleIdsFor()` (changed return) and a new `RoleHolders`. People reads `SchoolRole` (a Platform model) freely. |
| P4 | Several grants are tied by hand today and a guard rail pins each: `approvals.view` is held by exactly the holders of a queue permission (`InboxTest:253`); `fees.reminder.schedule` is granted to holders of `fees.reminder.manage` or `settings.money.manage`; the four Fees approve permissions share one screen and must travel together (`ScreenPermissionsTest:511`); `platform.files.download` is every staff role's. Free ticks would break each. | Manifest `roleRules` (Task 4): `approvals.view` and `fees.reminder.schedule` are derived on every save and sync (not ticks); the four Fees approve permissions are one tick; `platform.files.download` is on every staff role (not a tick). Applying the rules to today's defaults changes nothing (tested). |
| P5 | `app.children.view` and `app.student.self` are parent and student permissions; `school.roles.manage` is "school admin only, kept there". | Neither app permission is offered. `school.roles.manage` is offered on no role but the built-in school admin, where it is locked on. Support does not get it (Support stays fixed). |
| P6 | "The staff management permission" is People's; Platform may not name it. | Manifest `roleRules.adminKeeps`: People declares `people.staff.view` and `people.staff.manage` (view too, or the admin loses the staff list that leads to the form); Platform declares `school.roles.manage`. |
| P7 | The money pairs live in five modules; Platform names no module. | Manifest `roleRules.moneyControls`, a list of `[maker, approver]` pairs. A guard rail derives the approver side from every `Approvable` model's `ApprovalRule` (and each requestable `AdjustmentKind`), so a new approval cannot ship without its pair. The four same-day void pairs are declared too (listed in Task 4). |
| P8 | `SchoolCommand --all-schools` walks active schools only; there is no deploy script. | The sync walks every school. It runs from a listener on `MigrationsEnded` and `NoPendingMigrations` (method `up`), so every `migrate` on deploy, with or without pending migrations, and the migration that adds a module all run it; also `php artisan roles:sync`. |
| P9 | `School::factory()` schools (thousands in the suite) would have no roles; ~15 test files build `new AccessContext(..., [Role::X], ...)`; tests, seeders and `CreateFirstAdmin` pass `Role` cases or keys to `SaveStaff`; `StaffRoleFactory` and `LivewireTenancyTest` use `role`. | One seam, no mass rewrite: a `School::created` listener seeds the built-ins (`createQuietly()` skips it for migration-path tests); `AccessContext`'s constructor keeps its shape and gains optional trailing arguments, defaulting to the registry's grants for the roles given (only `SchoolAccess` passes real grants; a guard rail keeps it that way); `SaveStaff` takes a role id, a built-in `Role` or its key; `StaffRoleFactory` maps a given `role` to the built-in's `role_id`; `staff_roles.role` is kept in step for built-in rows. A new `ActsInSchool::purgeRoles(School)` deletes the school's role rows before the school; `purgeFacts` and every test cleanup that deletes a committed school call it (Task 2 lists them). |
| P10 | The `staff_roles.role` backfill can't be pinned by a Pest test: the test database is migrated from scratch with no schools, and `role_id` is NOT NULL by then. | Task 3 verifies it on a dry-run copy of the dev database (`bin/dryrun-db.sh`) with SQL checks, then migrates the dev database. Pest covers the same logic through `BuiltInRoles` on a school created quietly. |
| P11 | Archived staff still have their `staff_roles` rows, which the FK protects. | The list shows active holders. A custom role is deleted only when no row points at it, archived holders included; the refusal says so. |
| P12 | Owner rulings O11, O14, O18 and O21 made some permissions "the school admin's alone", against support. | They stay tickable: the rulings kept them from support, which stays fixed. Defaults are unchanged. Listed in the ledger for the owner (R8), with `platform.support.manage`, the school admin's alone today, which also becomes tickable. |

---

## File Structure

Platform (`backend/app/Platform/`):
- `Authorization/Models/SchoolRole.php`, `Authorization/Models/SchoolRolePermission.php`: the two tables (Config, Auditable).
- `Authorization/SchoolRoles.php`: the current school's roles: built-in lookup, the grants of a set of role ids (one query).
- `Authorization/BuiltInRoles.php`: seeds the five built-ins of the current school from the registry, idempotent; every school.
- `Authorization/RoleRules.php`: reads `roleRules` from the manifests and Platform; what is offered, locked, tied, derived; money pairs held.
- `Authorization/SyncRolePermissions.php`, `Authorization/Console/SyncRolesCommand.php`, `Authorization/SyncRolesAfterMigrating.php` (listener).
- `Authorization/Actions/SaveSchoolRole.php`, `Authorization/Actions/DeleteSchoolRole.php`.
- `Authorization/Contracts/RoleHolders.php`; modify `Contracts/StaffRoleSource.php`, `AccessContext.php`, `SchoolAccess.php`, `PermissionRegistry.php`.
- `Settings/Livewire/Roles.php`, `Settings/Livewire/RoleForm.php`, their views; modify `Settings/SettingsPages.php`, `Settings/Routes/web.php`.
- `Modules/ModuleManifest.php` (`roleRules`); `Ui/Resources/views/field/checkboxes.blade.php` (locked options, live binding).
- `Audit/AuditWriter.php` (`actor_role`).
- `Tenancy/EverySchool.php` (new): every school, active or not, one at a time; failures propagate.

People (`backend/app/Modules/People/`): `Models/StaffRole.php`, `Database/Factories/StaffRoleFactory.php`, three migrations, `Authorization/StaffRoles.php`, `Authorization/RoleHolders.php` (new), `Actions/SaveStaff.php`, `Actions/ArchiveStaff.php`, `Actions/RestoreStaff.php`, `Actions/LastSchoolAdmin.php`, `Actions/WithinOwnRoles.php` (new), `Livewire/Staff/{Form,Index}.php`, `module.php`, `PeopleServiceProvider.php`.

Other modules: `module.php` of Fees, Ledger, Payables, Banking (`roleRules`).

Database (`backend/database/`): two Platform migrations, factories `SchoolRoleFactory.php`, `SchoolRolePermissionFactory.php`.

Tests: `tests/Platform/Authorization/{SchoolRolesTest,BuiltInRolesTest,RoleEquivalenceTest,AccessLookupTest,RoleRulesTest,SyncRolePermissionsTest,SaveSchoolRoleTest}.php`, `tests/Platform/Settings/RolesScreenTest.php`, `tests/GuardRails/MoneyControlsTest.php`, edits to `tests/Modules/People/{StaffActionsTest,StaffScreensTest}.php`, `tests/Platform/Authorization/PermissionRegistryTest.php`, `tests/Support/{ActsInSchool,Fixtures,RaceConnection,MutationScope}.php`, `tests/Platform/Settings/SettingsTest.php` (cleanup only).

---

### Task 1: The roles tables and the `school.roles.manage` permission

**Decides permissions** (adds a grant to the school admin): per-task review.

**Files:**
- Create: `backend/database/migrations/2027_01_05_000001_create_school_roles_tables.php` (dated after the newest migration, `2027_01_04_000001`, so a fresh database and the dev database run them in the same order), `backend/app/Platform/Authorization/Models/{SchoolRole,SchoolRolePermission}.php`, `backend/database/factories/{SchoolRoleFactory,SchoolRolePermissionFactory}.php`
- Modify: `backend/app/Platform/Authorization/PermissionRegistry.php`, `backend/app/Providers/AppServiceProvider.php` (morph map), `backend/lang/en.json`
- Test: `backend/tests/Platform/Authorization/SchoolRolesTest.php`, `backend/tests/Platform/Authorization/PermissionRegistryTest.php`

**Interfaces:**
- Produces:
  - Table `school_roles`: `tenant()`, `name text`, `description text null`, `built_in` = `enum_check('built_in', Role::class, 'staff')->nullable()`, `unique(['school_id', 'built_in'])` (NULLs distinct, so any number of custom roles); a unique index `school_roles_name_unique` on `(school_id, lower(name))` (raw statement, allowed in a Platform migration), so "Editor" and "editor" clash in the database too; `immutableColumns(['built_in'])`, as the last-admin rule, the locked ticks and the delete refusal all hang on it.
  - Table `school_role_permissions`: `tenant()`, `tenantForeign('role_id', 'school_roles')`, `permission text`, `granted boolean`, `unique(['school_id', 'role_id', 'permission'])`. A row is the school's decision for that role and permission: `granted = true` holds it, `false` records that the school took it away (the sync reads this, Task 5). No row means never decided.
  - `SchoolRole` (`#[Classified(DataClass::Config)]`, `Auditable`, `BelongsToSchool`, `HasUuids`, morph `platform.school_role`): `@property string $name`, `?string $description`, `?Role $built_in` (cast `Role::class`; not in `$fillable`, set only by `BuiltInRoles`); `permissions(): HasMany<SchoolRolePermission>`; `isBuiltIn(): bool`; `grantedKeys(): list<string>` (sorted).
  - `SchoolRolePermission` (Config, Auditable, morph `platform.school_role_permission`): `role_id`, `permission`, `granted` (bool cast); `role(): BelongsTo<SchoolRole>`.
  - `PermissionRegistry::ROLES_MANAGE = 'school.roles.manage'`, in `PLATFORM_PERMISSIONS` (label `permission.school.roles.manage`) and `PLATFORM_GRANTS['school_admin']`. Not support's.
  - Lang: `"permission.school.roles.manage": "Create staff roles and choose what each one can do"`.

- [ ] **Step 1: Write the failing tests**

```php
// SchoolRolesTest.php (runs as sms_app, the default connection)
it('keeps a school\'s roles and their permissions from another school, through Eloquent and raw SQL', function (): void {
    // role + permission row made in A; from B: SchoolRole::count() === 0, dbRows('select * from school_roles') === [],
    // dbRows('select * from school_role_permissions') === []
});
it('refuses a role or a permission row written with another school\'s school_id');        // QueryException
it('refuses a permission row whose role belongs to another school');                      // composite FK
it('allows one built-in role of each key per school and any number of custom roles');    // second 'principal' fails
it('refuses two roles with the same name in one school, also in another case');          // 'Editor' then 'editor': QueryException on school_roles_name_unique
it('refuses changing built_in on a saved role');                                         // immutableColumns: QueryException

// PermissionRegistryTest.php: update the pinned map
// 'school_admin' gains 'school.roles.manage'; support's array_diff list gains 'school.roles.manage';
// the permission key list gains 'school.roles.manage'.
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Authorization/SchoolRolesTest.php tests/Platform/Authorization/PermissionRegistryTest.php`. Expected: FAIL (no table, map differs).
- [ ] **Step 3: Implement** the migration, models, factories (a factory role is custom: `built_in` null, a unique name), the registry constant and grant, morph aliases, the label. Run the migration on the dev database.
- [ ] **Step 4: Run** the light gates. Expected: PASS (the guard rails `ModelIsolationTest`, `AuditCoverageTest`, `SchemaConventionsTest` walk the new models and tables on their own).
- [ ] **Step 5: Commit** `feat(platform): school roles and their permissions as school-scoped tables; school.roles.manage for the school admin`, trailer line only.

---

### Task 2: Every school gets the five built-in roles

**Decides permissions** (the seeded rows become everyone's permissions in Task 6): per-task review.

**Files:**
- Create: `backend/app/Platform/Authorization/{BuiltInRoles,SchoolRoles}.php`, `backend/app/Platform/Tenancy/EverySchool.php`, `backend/database/migrations/2027_01_05_000002_seed_built_in_school_roles.php`
- Modify: `backend/app/Providers/AppServiceProvider.php` (the `School::created` listener), `backend/tests/Support/ActsInSchool.php` (`purgeRoles`, called from `purgeFacts`), and the cleanups that delete a committed school: `backend/tests/Support/RaceConnection.php:71`, `backend/tests/Modules/People/StaffActionsTest.php:244` and `:325`, `backend/tests/Platform/Settings/SettingsTest.php:395`. `tests/GuardRails/DefinerFunctionsTest.php:44` needs nothing: its schools are inserted raw on the owner connection, so no event fires and they have no roles (checked).
- Test: `backend/tests/Platform/Authorization/BuiltInRolesTest.php`

**Interfaces:**
- Consumes: Task 1 tables and models; `PermissionRegistry::map()`.
- Produces:
  - `BuiltInRoles::seed(): void`: for the current school (`CurrentSchool::require()`), inserts each `Role::staff()` built-in that is missing (name `__('role.<key>')`, description null) and, for a role it inserts, one `granted = true` row per permission in `PermissionRegistry::map()[<key>]`. Two bulk inserts (query builder on the models, Platform; ids by `Str::uuid7()`, `school_id` and timestamps set explicitly, as a bulk insert skips `HasUuids` and `BelongsToSchool`), no audit rows (the defaults are not a person's change; `CreateSchool` already records `owner.school.created`). Idempotent: a school with all five is left as it is.
  - `BuiltInRoles::seedFor(School $school): void`: `seed()` directly when `$school` is the current school, else `CurrentSchool::run($school, ...)` (which refuses inside a transaction: a programming error, loud).
  - `EverySchool::each(Closure(School): void $each): int` (`Platform\Tenancy`, public): every school, active or not, in slug order, each in `CurrentSchool::run` and one `DB::transaction`; asserts it can switch first; returns how many schools it ran. A throw is **not** caught (unlike `ActiveSchools::each`): it stops the run and propagates, so a data migration that fails in one school is not recorded as run and its rerun finishes the job (ruling R18). Used by `seedEverySchool`, `SyncRolePermissions::syncEverySchool` and People migration 000004.
  - `BuiltInRoles::seedEverySchool(): int`: through `EverySchool::each`; returns how many schools gained roles.
  - `SchoolRoles::builtIn(Role $role): SchoolRole` (current school; `LogicException` when missing), `SchoolRoles::all(): Collection<int, SchoolRole>` (built-ins in `Role::staff()` order, then custom by name).
  - Listener in `AppServiceProvider::boot`: `School::created(fn (School $school) => app(BuiltInRoles::class)->seedFor($school))`. `CreateSchool` saves the school inside `CurrentSchool::run`, so its built-ins exist before `FirstAdminCreator` runs. The listener's rule, for the builder: a school created inside a transaction while it is not the current school throws `SchoolSwitchInTransaction`. Nothing in `app/` does that (`CreateSchool` makes the school current first; `DevSetupSeeder:40` is outside a transaction); `ScrubbedFailureTest:21` creates one inside `DB::transaction` but fails on the slug before the event fires, so it is unaffected.
  - `ActsInSchool::purgeRoles(School $school): void`: owner connection, school set, deletes the school's `staff_roles` (where the table still has rows), `school_role_permissions`, then `school_roles`. `purgeFacts` calls it, and so does each cleanup listed under Files, before the school is deleted.
  - `CurrentSchool::observeForTests` now hears every school the listener switches to, so the money tests' after-each `ledger:verify` also runs for schools a test only created. Expected; if it slows the suite measurably, `seedFor` switches without notifying and the choice goes in the ledger.
  - Migration `..._seed_built_in_school_roles.php`: `$withinTransaction = false`; `up()` calls `app(BuiltInRoles::class)->seedEverySchool()`; `down()` does nothing.

- [ ] **Step 1: Write the failing tests**

```php
it('seeds the five built-in roles with exactly the registry\'s permissions for each', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    foreach (Role::staff() as $role) {
        expect(app(SchoolRoles::class)->builtIn($role)->grantedKeys())->toBe(app(PermissionRegistry::class)->map()[$role->value]);
    }
    expect(SchoolRole::query()->count())->toBe(5)
        ->and(SchoolRolePermission::query()->where('granted', false)->count())->toBe(0);
});
it('names the built-in roles as the role labels do');                    // 'School admin', 'Principal', ...
it('seeds a school made by CreateSchool before its first admin is saved'); // owner signed in as OwnerAreaTest does; bind a
                                                                           // FirstAdminCreator spy that records SchoolRole::count() when called: 5
it('seeds a school made quietly when the migration\'s seedEverySchool runs, and leaves a seeded school alone', function (): void {
    $quiet = School::factory()->createQuietly();
    $seeded = School::factory()->create();
    expect(app(BuiltInRoles::class)->seedEverySchool())->toBe(1);
    // $quiet now has 5 roles matching the map; $seeded still has its 5 (no duplicates); a second run returns 0
});
it('seeds an inactive school too');
it('writes no audit events while seeding');
it('stops EverySchool at the first school that throws, rolls that school back and lets the error out'); // later schools not run
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Authorization/BuiltInRolesTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Add `ActsInSchool::purgeRoles` and call it from `purgeFacts` and the four cleanups under Files, so race tests that commit a school still clean up. Run the migration on the dev database and check in full (tinker, owner connection, each school in `CurrentSchool::run`): for every school and every `Role::staff()`, `SchoolRoles::builtIn($role)->grantedKeys() === PermissionRegistry::map()[$role->value]`, and no `granted = false` row exists. Record the result in the ledger.
- [ ] **Step 4: Run** the light gates. Expected: PASS.
- [ ] **Step 5: Commit** `feat(platform): every school, existing and new, gets the five built-in roles with today's permissions`.

---

### Task 3: `staff_roles` points at the school's roles

**Decides permissions** (who holds which role; the last-admin rule): per-task review.

**Files:**
- Create: `backend/app/Modules/People/Database/Migrations/2027_01_05_000003_add_role_id_to_staff_roles.php`, `..._000004_link_staff_roles_to_school_roles.php`, `..._000005_require_role_id_on_staff_roles.php`, `backend/app/Modules/People/Actions/WithinOwnRoles.php`
- Modify: `backend/app/Modules/People/Models/StaffRole.php`, `Database/Factories/StaffRoleFactory.php`, `Actions/SaveStaff.php`, `Actions/ArchiveStaff.php`, `Actions/RestoreStaff.php`, `Actions/LastSchoolAdmin.php`, `Authorization/StaffRoles.php`, `Owner/CreateFirstAdmin.php` (unchanged call; check it still passes), `backend/lang/en.json`. `Livewire/Staff/Form.php` is not touched: it still sends keys, and its own-admin check reads the legacy `role` column, kept in step.
- Test: `backend/tests/Modules/People/StaffActionsTest.php`

**Interfaces:**
- Consumes: Task 2 `SchoolRoles::builtIn()`, `SchoolRoles::all()`.
- Produces:
  - Migration 000003 (transactional): `tenantForeign('role_id', 'school_roles', nullable: true)` on `staff_roles`.
  - Migration 000004 (`$withinTransaction = false`, idempotent): every school through `EverySchool::each` (Task 2; People may not query across schools itself); each `StaffRole` with `role_id` null is loaded and saved with `role_id = SchoolRoles::builtIn($row->role)->id` (through the model, so each change is audited as `people.staff_role.updated`).
  - Migration 000005 (transactional): `role_id` NOT NULL (`->change()`); `role` made nullable with `$table->text('role')->nullable()->change()`; `unique(['school_id', 'staff_id', 'role_id'])`. Laravel's Postgres grammar writes `comment ... is NULL` for any `->change()` that does not restate the comment, which would drop the `enum:App\Platform\Authorization\Role::staff` comment `SchemaInspector` reads. So, after that `Schema::table`, a second, separate `Schema::table('staff_roles', fn (Blueprint $table) => $table->replaceEnumCheck('role', Role::class, 'staff'))` rebuilds the CHECK and writes the comment again (separate, so the comment is written after the change whatever order the commands compile in). `tests/Platform/Tenancy/EnumCheckTest.php` must stay green untouched.
  - `StaffRole`: fillable `staff_id`, `role_id`, `role`; `schoolRole(): BelongsTo<SchoolRole, $this>`; a `saving` hook sets `role` to the role's `built_in` (null for a custom role), so the legacy column never disagrees.
  - `StaffRoleFactory::definition()`: `'role_id' => fn (array $attributes): string => app(SchoolRoles::class)->builtIn(self::roleOf($attributes['role'] ?? Role::Facilitator))->id`, so `->create(['staff_id' => ..., 'role' => Role::Accountant])` keeps working; state `forRole(SchoolRole $role)`.
  - `SaveStaff` `roles`: a list whose items are each a `school_roles` id, a built-in `Role`, or a built-in key; resolved to `list<SchoolRole>` of the current school (RLS hides another school's id, which is refused as `roles|people.staff.role_invalid`); synced by `role_id`, one model delete or create per change (audited as today). The last-admin check runs when the list lacks the built-in school admin.
  - **No self-escalation (rulings R11, R12, R13): a person may not change a staff record that is stronger than they are.** One People helper, `WithinOwnRoles` (as `LastSchoolAdmin` is), used by `SaveStaff`, `ArchiveStaff` and `RestoreStaff` (none of which checks a permission itself today; only the Livewire form does):
    - `WithinOwnRoles::applies(): bool`: false when `AccessContext::current()` is null (console, seeders, `CreateFirstAdmin`, the owner's `CreateSchool`: fails open by design, R13; the staff form, the only web path, always has an access bound), false when the access `has(Role::Support)` (R12), false when it `can(ROLES_MANAGE)`; true otherwise.
    - `WithinOwnRoles::beyond(SchoolRole $role): bool`: the role's `grantedKeys()` holds a permission the access cannot (`AccessContext::can`). The stored rows are read from Task 3 on, so Task 6 changes nothing here.
    - `WithinOwnRoles::assertMayGiveOrTake(list<SchoolRole> $changed): void`: when it applies and any is beyond, `FieldError('roles', 'people.staff.role_beyond_own')`.
    - `WithinOwnRoles::assertMayChange(Staff $staff, list<SchoolRole> $asked, string $key): void`: when it applies and any role the record holds now, or any in `$asked`, is beyond, `FieldError('roles', $key)`.
    - `SaveStaff`, inside its transaction before anything is written: `assertMayGiveOrTake()` on the roles given or taken (the difference between held and asked); and, when an existing record's `email` or `phone` changes, `assertMayChange($staff, $asked, 'people.staff.role_beyond_own')`, so nobody is bound to a stronger record by `IdentityBinder::contactChanged`.
    - `ArchiveStaff` and `RestoreStaff`: `assertMayChange($staff, [], 'people.staff.beyond_own')` first in their transaction.
  - `LastSchoolAdmin`: locks and counts `staff_roles` rows whose `role_id` is the built-in school admin's (same lock order and READ COMMITTED reasoning as today).
  - `StaffRoles::rolesFor()` (unchanged contract this task): the built-in `Role` of each held row (custom rows, none yet, are skipped). Task 6 replaces it.
  - Lang: `"people.staff.role_beyond_own": "Ask a school admin to do this: it involves a role that can do more than yours."`, `"people.staff.beyond_own": "Ask a school admin to archive or restore this person: their role can do more than yours."`

- [ ] **Step 1: Write the failing tests** (in `StaffActionsTest.php`)

```php
it('saves roles given as school role ids, built-in roles or built-in keys, all to the same rows');
it('gives a staff member a custom role of their own school');                   // role_id = custom id, role null
it('refuses a role id of another school as role_invalid and writes nothing');
it('keeps the legacy role column in step: the built-in key for a built-in role, null for a custom one');
it('still refuses removing the school admin role from the last active admin, also when it was renamed');
it('lets the first admin of a new school hold the built-in school admin role');
// The tests below bind an access (a custom role holding people.staff.view and people.staff.manage, or a built-in one);
// with none bound the rule is skipped.
it('refuses a staff manager without roles.manage giving the school admin role, to themselves or anyone, and writes nothing');
it('refuses giving a role that grants a permission the acting person lacks; allows one within their own permissions');
it('refuses a staff manager without roles.manage changing the email or phone of a school admin, and binds nobody'); // role_beyond_own; no identity bound to the admin's record
it('allows the same change on a staff member whose roles are within the actor\'s own');
it('refuses the same person archiving or restoring a school admin');                     // people.staff.beyond_own; archived_at unchanged
it('lets a roles manager give any role, change any contact and archive or restore anyone');
it('lets support still give the school admin role');                                     // R12
it('with no access bound, any role may be given (first admin, seeders)');               // R13
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/People/StaffActionsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Then prove the backfill on a copy of the dev data, before the dev database:
  1. Before migrating the dev database for this task, `pg_dump` `sms` (it has Tasks 1 and 2 applied, `staff_roles` in its old shape); `bin/dryrun-db.sh sms_dryrun_roles`; restore the dump into it as `sms_owner`.
  2. Migrate it the way the script prints: `APP_ENV=dryrun php artisan migrate --database=pgsql_owner --force`, with the dry-run environment file `backend/.env.dryrun` (copied from `.env.dryrun.example`) pointing at `sms_dryrun_roles`.
  3. Per school (`CurrentSchool::run` in tinker): `StaffRole::whereNull('role_id')->count() === 0`, and every row's `schoolRole->built_in === role`; the dev data's staff still sign in with the same permissions (spot check one admin, one accountant with `app(SchoolAccess::class)->resolve()`).
  4. `bin/dryrun-db.sh sms_dryrun_roles --drop`. Then migrate the dev database.
- [ ] **Step 4: Run** the light gates. Expected: PASS (`LivewireTenancyTest` still reads `role`, kept in step; `EnumCheckTest` passes untouched).
- [ ] **Step 5: Commit** `feat(people): staff roles point at the school's roles; existing rows backfilled with no gap`.

---

### Task 4: Role rules in the manifests: locked, tied, derived, money pairs

**Decides permissions** (what can and cannot be ticked, what follows from a tick): per-task review.

**Files:**
- Create: `backend/app/Platform/Authorization/RoleRules.php`, `backend/tests/Platform/Authorization/RoleRulesTest.php`, `backend/tests/GuardRails/MoneyControlsTest.php`
- Modify: `backend/app/Platform/Modules/ModuleManifest.php` (`roleRules`), `backend/app/Platform/Authorization/PermissionRegistry.php` (Platform's own rules), `backend/app/Modules/{People,Fees,Ledger,Payables,Banking}/module.php`, `backend/lang/en.json`

**Interfaces:**
- Produces:
  - Manifest key `roleRules` (optional, checked by `fromArray`; every key is one of the module's own permissions, except that a `derived` source and a `moneyControls` approver may also be a Platform permission, as `settingsOf` allows): `adminKeeps: list<string>`, `together: list<array{permissions: list<string>, labelKey: string}>`, `derived: array<string, list<string>>` (permission => held when any of these is), `moneyControls: list<array{0: string, 1: string}>` (maker, approver). `ModuleManifest::$roleRules` typed as that shape, default empty.
  - Platform's own, as constants on `PermissionRegistry`: `ADMIN_KEEPS = [ROLES_MANAGE]`, `ADMIN_ONLY = [ROLES_MANAGE]` (offered on the built-in school admin only), `EVERY_STAFF_ROLE = [FILES_DOWNLOAD]`, `NOT_OFFERED = ['app.children.view', 'app.student.self']` (**check at build**: Platform holds the two keys as strings only, the way `PLATFORM_GRANTS` names roles; if the architecture test objects, move them to People's `roleRules` as `notOffered`). `approvals.view` is derived from every registered approval queue's `permission()` (read through `ModuleList`, as `ApprovalQueues` does).
  - Module declarations:
    - People: `adminKeeps: ['people.staff.view', 'people.staff.manage']`.
    - Fees: `together: [['permissions' => ['fees.concession.approve', 'fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve'], 'labelKey' => 'permission.fees.approve_all']]`; `derived: ['fees.reminder.schedule' => ['fees.reminder.manage', 'settings.money.manage']]`; `moneyControls`: `[fees.concession.manage, fees.concession.approve]`, `[fees.charge.adjust, fees.cancellation.approve]`, `[fees.writeoff.request, fees.writeoff.approve]`, `[fees.refund.request, fees.refund.approve]`, `[fees.payment.record, fees.payment.void]`.
    - Ledger: `[ledger.journal.post, ledger.control.override]`, `[ledger.budget.manage, ledger.budget.approve]`, `[ledger.journal.post, settings.money.manage]` (the money settings switch manual journal approval off).
    - Payables: `[payables.bill.manage, payables.bill.approve]`, `[payables.bill.pay, payables.bill.approve]`, `[payables.pettycash.spend, payables.bill.approve]`, `[payables.bill.manage, settings.money.manage]` (the money settings set the bill approval limit; `ApprovalGuard` stops only the person who last moved it, not a colleague in the same role).
    - Banking: `[banking.transfer.create, banking.transfer.void]`.
    - Where each comes from: the first approver of each module is an `ApprovalRule` (`JournalDraft`, `Budget`, `Bill`, `FeeConcession`, `FeeAdjustmentRequest` per kind, `FeeRefund`), its maker the permission the submit, propose, request or cancel Action requires (`SubmitJournalDraft`/`SaveJournalDraft`, `SubmitBudget`, `SubmitBill`, `ProposeConcession`, `CancelCharge`, `RequestWriteOff`, `RequestRefund`). The void pairs are `SameDayRule`'s (`VoidPayment`, `VoidTransfer` and `VoidBankAdjustment`, `VoidBillPayment`, `VoidPettyCashVoucher`). The two `settings.money.manage` pairs follow the Ledger manifest's comment and accounting plan M9: the maker never holds the money settings.
  - A `together` set is one decision for the sync (Task 5) and for `normalise`: its first permission speaks for the set (ruling R16).
  - Lang: `"permission.fees.approve_all": "Approve concessions, charge cancellations, write-offs and refunds"`.
  - `RoleRules` (singleton built from `ModuleList` and `PermissionRegistry`, like `PermissionRegistry`):
    - `offered(SchoolRole $role): array<string, list<string>>`: group key (`platform` or the module key, in `ModuleList` order, Platform first) => tick keys, a `together` set shown as its first permission; leaves out derived, every-staff-role, not-offered, and admin-only unless `$role` is the built-in school admin.
    - `locked(SchoolRole $role): list<string>`: `ADMIN_KEEPS` and every `adminKeeps` for the built-in school admin, else `[]`.
    - `normalise(SchoolRole $role, list<string> $ticked): list<string>`: what is stored as granted: ticked keys that are offered, a `together` set expanded, locked keys added, `EVERY_STAFF_ROLE` added, each derived key added exactly when one of its sources is held; sorted. A key not offered is dropped (the Action refuses it first, Task 7).
    - `ticksOf(SchoolRole $role): list<string>`: the stored grants as the form's ticks (offered keys only; a `together` set as its first key when all of it is held).
    - `moneyPairsHeld(list<string> $granted): list<array{maker: string, approver: string}>` (given normalised grants).

- [ ] **Step 1: Write the failing tests**

```php
// RoleRulesTest.php
it('changes nothing when applied to today\'s defaults', function (): void {
    foreach (Role::staff() as $role) {   // in a seeded school
        $builtIn = app(SchoolRoles::class)->builtIn($role);
        expect(app(RoleRules::class)->normalise($builtIn, $builtIn->grantedKeys()))->toBe($builtIn->grantedKeys());
    }
});
it('locks school.roles.manage, people.staff.view and people.staff.manage on the built-in school admin only');
it('offers school.roles.manage on the school admin role and on no other');
it('never offers app.children.view, app.student.self, approvals.view, fees.reminder.schedule or platform.files.download');
it('grants approvals.view exactly when the role can decide an approval queue');
it('ticks the four Fees approve permissions together');
it('groups the ticks by module, Platform first, each in a module that declares them');
it('refuses a manifest whose roleRules name another module\'s permission');   // ModuleManifest::fromArray

// GuardRails/MoneyControlsTest.php
it('declares a money control pair for every approval rule in the app', function (): void {
    // every Approvable model (ModelWalker, as ApprovalsTest does): (new $class)->approvalRule()->permission is the approver
    // of a declared pair; FeeAdjustmentRequest once per AdjustmentKind::requestable()
});
it('declares the four same-day void pairs and the two money settings pairs');
it('declares a pair for the two permissions of every same-day void in the app', function (): void {
    // source scan (SourceFile) of app/Modules: each `sameDay->permission(` call's two permission constants, resolved
    // to their values, are a declared [maker, approver] pair; today the five callers give four distinct pairs
});
it('declares only pairs whose two permissions are registered and different');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Authorization/RoleRulesTest.php tests/GuardRails/MoneyControlsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the light gates. Expected: PASS.
- [ ] **Step 5: Commit** `feat(platform): role rules: ticks locked on the school admin, tied and derived permissions, money control pairs`.

---

### Task 5: New permissions reach the built-in roles, unless the school decided

**Decides permissions**: per-task review.

**Files:**
- Create: `backend/app/Platform/Authorization/{SyncRolePermissions,SyncRolesAfterMigrating}.php`, `Authorization/Console/SyncRolesCommand.php`
- Modify: `backend/app/Providers/AppServiceProvider.php` (command, listener), `backend/tests/Support/Fixtures.php` (`bindManifests`: forget `RoleRules` with the other built singletons, then sync after `defineGates()`), `backend/lang/en.json`
- Test: `backend/tests/Platform/Authorization/SyncRolePermissionsTest.php`

**Interfaces:**
- Consumes: Task 2 `BuiltInRoles`, Task 4 `RoleRules::normalise()`.
- Produces:
  - `SyncRolePermissions::syncCurrentSchool(): list<array{role: string, permission: string}>`: seeds missing built-ins first (`BuiltInRoles::seed()`); then for each built-in role and each permission `PermissionRegistry::map()` grants it, creates a `granted = true` row only where no row exists for that role and permission (a `false` row is the school's decision and is left alone). For a `together` set the set's first permission decides: a `false` row there means the school decided for the whole set, and a new member of the set is stored `false` (R16). Then, add-only, re-applies the rules to **every** role of the school, built-in and custom, on each run (ruling R19): the locked keys on the built-in school admin, `EVERY_STAFF_ROLE`, and each derived key where one of its sources is held, each granted where it is missing or stored `false`. It never removes or unticks anything (a derived key whose sources are gone is dropped only by `SaveSchoolRole`'s `normalise`). So a later release that adds an `adminKeeps` key or a derived rule reaches every school. Writes through the models, so each new or changed row is audited, and records one `platform.school_role.permissions_synced` event per school that changed (`after: ['granted' => [...]]`). Custom roles gain no tick (only rule-given keys).
  - `SyncRolePermissions::syncEverySchool(): int` (schools changed): through `EverySchool::each` (Task 2), every school, active or not.
  - `php artisan roles:sync` (`SyncRolesCommand`, `Platform\Authorization\Console`): runs `syncEverySchool()`, prints the count (`console.roles_synced`).
  - `SyncRolesAfterMigrating`: listens to `Illuminate\Database\Events\MigrationsEnded` and `NoPendingMigrations` (the migrator fires the second, not the first, when nothing is pending, so a deploy that adds a permission with no migration still syncs); when `$event->method === 'up'`, `($event->options['pretend'] ?? false)` is not true, and the `school_role_permissions` table exists, runs `syncEverySchool()`. This is the deploy step and the "migration that adds the module" step: a module's new permission and `roleGrants` reach every school when its migrations run.
  - `Fixtures::bindManifests()` adds `RoleRules::class` to the singletons it forgets and calls `syncEverySchool()` after `defineGates()`, so a fixture module's grants reach schools made before `Fixtures::enable()`.

- [ ] **Step 1: Write the failing tests**

```php
it('grants a newly declared permission to the built-in roles its manifest names, in every school, inactive ones too', function (): void {
    // two schools, one inactive; bind a ModuleList with an extra manifest granting 'website.manage' to 'principal'
    // (as Fixtures::bindManifests does); syncEverySchool() === 2; principal holds it in both; the facilitator does not
});
it('never grants it again to a role the school took it from', function (): void {
    // granted row set false; syncEverySchool() === 0 and the row is still false
});
it('gives a custom role no tick');                       // only platform.files.download and derived keys, which it already had
it('is idempotent: a second run changes nothing and records no event'); // also after the rules are re-applied to every role
it('re-derives approvals.view when the synced permission is an approval queue\'s');
it('grants a locked key stored false on the school admin role again');  // school.roles.manage row set false; after sync: true
it('stores a new member of a tied set false where the school unticked the set'); // fixture adds a fifth Fees approve key
it('runs after migrations go up, also when none were pending, and not after a rollback or a pretend run');
    // MigrationsEnded('up'), NoPendingMigrations('up'): runs; MigrationsEnded('down'), MigrationsEnded('up', ['pretend' => true]): does not
it('audits each school it changed as platform.school_role.permissions_synced with the permissions granted');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Authorization/SyncRolePermissionsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the light gates. Expected: PASS (the fixture guard rails in `RouteAuthorisationTest` and `ScreenPermissionsTest` now depend on the sync in `Fixtures`).
- [ ] **Step 5: Commit** `feat(platform): sync new permissions into built-in roles on every migrate, keeping each school's decisions`.

---

### Task 6: Permission checks read the school's roles

**Decides permissions** (every gate): per-task review.

**Files:**
- Modify: `backend/app/Platform/Authorization/{AccessContext,SchoolAccess,SchoolRoles}.php`, `Contracts/StaffRoleSource.php`, `backend/app/Modules/People/Authorization/StaffRoles.php`, `backend/app/Platform/Audit/AuditWriter.php`
- Test: `backend/tests/Platform/Authorization/{RoleEquivalenceTest,AccessLookupTest}.php`, `SchoolAccessTest.php` (custom role cases), `backend/tests/Platform/Audit/AuditWriterTest.php`

**Interfaces:**
- Consumes: Tasks 1 to 5 (the sync in `Fixtures` keeps the fixture guard rails' grants in the school's roles once gates read them).
- Produces:
  - `StaffRoleSource::roleIdsFor(string $staffId): list<string>` (replaces `rolesFor`): the `school_roles` ids the staff record holds; empty when archived or not in the current school.
  - `SchoolRoles::grantsOf(list<string> $roleIds): array{builtIns: list<Role>, permissions: list<string>}`: one query, starting from the roles (`school_roles` where id in the list, left join `school_role_permissions` on `granted = true`), so a built-in role with no granted row still counts in `builtIns`; `builtIns` in `Role` case order, `permissions` sorted, unique.
  - `AccessContext::__construct(string $userId, array $roles, ?string $staffId, array $guardianIds, ?string $studentId, PermissionRegistry $permissions, ?array $granted = null, ?bool $staff = null)`. `$granted` (`list<string>`) is the permission set; null means "the registry's grants for `$roles`" (`none()`, `support()` and tests). `$staff` null means "any of `$roles` is a staff role". `can()` is a lookup in a set built once in the constructor (`array<string, true>`); it never queries.
  - `AccessContext::hasAnyRole()`: `$roles !== [] || $this->staff`. `isStaff()`: `$this->staff || $this->has(Role::Support)`.
  - `SchoolAccess::resolve()`: for a staff binding, `roleIdsFor()`; when non-empty, `staffId` is set and the ids are collected. After the loop, one `grantsOf()` for all staff role ids; `roles` = its `builtIns` plus Parent and Student as today (Role case order); `granted` = its permissions plus the registry's grants for Parent and Student when held; `staff` = any staff role id held. Support is unchanged.
  - `AuditWriter`: `actor_role` = first of `roles` as today, else `'staff'` when the access holds only custom roles.
  - Guard rail (in `AccessLookupTest`): in `app/`, only `AccessContext.php` and `SchoolAccess.php` construct `AccessContext` (source scan with `SourceFile`).

- [ ] **Step 1: Write the failing tests**

```php
// RoleEquivalenceTest.php: the switch changes no answer.
it('answers every gate for every built-in role exactly as the permission registry maps it', function (string $made): void {
    $school = $made === 'create' ? schoolMadeByCreateSchool() : schoolSeededLikeTheMigration(); // createQuietly + seedEverySchool
    $registry = app(PermissionRegistry::class);
    foreach (Role::staff() as $role) {
        $user = ActsInSchool::userWithRole($school, $role);
        ActsInSchool::signedIn($school, $user);
        foreach (array_keys($registry->permissions()) as $permission) {
            expect(Gate::forUser($user)->allows($permission))->toBe($registry->allows($role, $permission), "{$role->value} {$permission}");
        }
        $access = AccessContext::current();
        expect($access->roles)->toBe([$role])
            ->and($access->staffId)->toBe(/* the user's staff record id */)
            ->and($access->isStaff())->toBeTrue()
            ->and($access->hasAnyRole())->toBeTrue()
            ->and($access->isSupportOnly())->toBeFalse();
        ActsInSchool::none();
    }
})->with(['create', 'migration']);
it('leaves parent, student and support exactly as the registry grants them');   // same walk for Role::Parent, Student, Support;
                                                                                 // parent and student: isStaff() false, hasAnyRole() true
it('gives a person holding two built-in roles the union of both');
it('gives a person with a staff role and a parent role in one school both roles, in Role case order, and the union of permissions');
it('ignores a granted key that no manifest declares: it opens no gate and breaks no resolve');

// AccessLookupTest.php
it('looks up a person\'s permissions in a fixed number of queries, however many roles they hold'); // DB::listen count for 1 role === for 4 roles
it('resolves a one-role staff user in exactly one query more than before this task');               // pin the absolute count
it('answers 500 gate checks without a single query', function (): void {
    // resolve, bind, then DB::listen; loop Gate::allows over every permission 5 times; expect query count 0
});
it('sees a permission removed from a role on the very next resolve, with no cache');
it('only SchoolAccess and AccessContext construct an AccessContext in app/');

// SchoolAccessTest.php additions
it('treats a person whose only role is custom as staff, with exactly that role\'s ticks', function (): void {
    // custom role with 'people.student.view'; hasAnyRole, isStaff true; staffId set; can('people.student.view') true;
    // can('people.staff.view') false; roles === []
});
it('gives a custom role held by an archived staff record nothing');
it('writes actor_role staff for a custom-only holder and the built-in key otherwise');  // AuditWriterTest
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Authorization tests/Platform/Audit/AuditWriterTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** No test file that builds `new AccessContext(..., [Role::X], ...)` needs changing (the defaults path).
- [ ] **Step 4: Run** the light gates. Expected: PASS, including `InboxTest`, `ScreenPermissionsTest`, `RouteAuthorisationTest` (they walk real users through the new path).
- [ ] **Step 5: Check the dev database in full** before the commit (tinker, owner connection, each school in `CurrentSchool::run`): for every school and every `Role::staff()`, `SchoolRoles::builtIn($role)->grantedKeys() === PermissionRegistry::map()[$role->value]` and no `granted = false` row exists; and every non-archived staff member's resolved permission set (`SchoolAccess::resolve()`) equals the union of the registry's grants for their `role` values. If a school's rows differ (a permission added since Task 2), run `php artisan roles:sync` and check again. Record the result in the ledger.
- [ ] **Step 6: Commit** `feat(platform): permission checks read the school's roles once per request; custom-role holders are staff`.

---

### Task 7: Saving and deleting a role

**Decides permissions** (writes them; lock-out; delete): per-task review.

**Files:**
- Create: `backend/app/Platform/Authorization/Actions/{SaveSchoolRole,DeleteSchoolRole}.php`, `Authorization/Contracts/RoleHolders.php`, `backend/app/Modules/People/Authorization/RoleHolders.php`
- Modify: `backend/app/Modules/People/PeopleServiceProvider.php` (bind), `backend/app/Modules/People/Actions/SaveStaff.php` (the save that loses the race), `backend/lang/en.json`
- Test: `backend/tests/Platform/Authorization/SaveSchoolRoleTest.php`

**Interfaces:**
- Consumes: Task 4 `RoleRules`; Task 1 models.
- Produces:
  - `RoleHolders` (Platform contract, People binding): `activeCounts(): array<string, int>` (role id => non-archived staff holding it), `isHeld(string $roleId): bool` (any `staff_roles` row, archived staff included).
  - `SaveSchoolRole::handle(array $data, ?SchoolRole $role = null): SchoolRole`. `AccessContext::require(PermissionRegistry::ROLES_MANAGE)`. Keys: `name` (required, trimmed, at most 60 characters, unique in the school ignoring case: `name|settings.roles.name_taken`, also when the unique index wins a race, caught as `Violation::is($e, 'school_roles_name_unique')`), `description` (optional, at most 200), `permissions` (`list<string>`; a key not in `RoleRules::offered($role)` is refused as `permissions|settings.roles.permission_invalid`, before anything is written). In one transaction, which first locks an existing role's row (`lockForUpdate`) so two saves of one role run one after the other: saves the role (a new one is custom, `built_in` null); stores `RoleRules::normalise()` of the ticks: a newly granted key gets a row or its `false` row set `true`; a key no longer granted has its row set `false` (never deleted, so the decision is kept for the sync); records `platform.school_role.permissions_changed` with `after: ['added' => [...], 'removed' => [...]]` when either is non-empty. Name and description changes are audited by the model (`platform.school_role.created`/`.updated`).
  - `DeleteSchoolRole::handle(SchoolRole $role): void`. `ROLES_MANAGE`. In one transaction that first locks the role row (`lockForUpdate`): refuses a built-in role (`role|settings.roles.delete_built_in`) and a held one (`role|settings.roles.delete_held`, archived holders included). Deletes its permission rows then the role through the models (each audited; the role's `deleted` event is the delete record). A `staff_roles` row added by a racing request makes the FK refuse; that is caught (`Violation::is($e, 'staff_roles_school_id_role_id_foreign')`) and answered as `delete_held`.
  - `SaveStaff::handle` (the other order): when the delete commits first, the `staff_roles` insert fails on the same foreign key; caught with `Violation::is($e, 'staff_roles_school_id_role_id_foreign')` beside the existing `staff_no` catch and answered as `roles|people.staff.role_invalid`. (The constraint name is Laravel's default for `tenantForeign('role_id', ...)` on `staff_roles`; confirm it in the migrated schema.)
  - Lang: `settings.roles.name_required`, `settings.roles.name_taken` ("Another role already has this name."), `settings.roles.permission_invalid`, `settings.roles.delete_built_in` ("A built-in role can be renamed and edited, not deleted."), `settings.roles.delete_held` ("Take this role off everyone who holds it first, archived staff included.").

- [ ] **Step 1: Write the failing tests**

```php
it('creates a custom role holding exactly the ticked permissions');
it('refuses anyone without school.roles.manage, support included');
it('keeps the locked ticks on the school admin role whatever is sent', function (): void {
    // save the built-in school admin with permissions [] : still holds school.roles.manage, people.staff.view, people.staff.manage
});
it('refuses school.roles.manage on any other role and writes nothing');
it('refuses app.children.view, a derived key and an unknown key');
it('records a removed permission as taken away, not deleted');           // row granted = false
it('audits the permissions added and removed in one event, with who did it');
it('renames a built-in role and keeps its built-in key');
it('refuses a second role with the same name in another case');
it('refuses deleting a built-in role, and a custom role still held by an archived staff member');
it('deletes an unheld custom role and its permission rows, audited');
it('answers a delete that loses the race to a staff save as held, and leaves both rows consistent'); // two connections, as BillRace
it('answers a staff save that loses the race to a role delete as role_invalid, with no staff_roles row left');
it('runs two saves of one role one after the other, both answered without a raw error');       // lockForUpdate
it('still stops the maker approving their own bill when one custom role holds both sides', function (): void {
    // custom role with payables.bill.manage + payables.bill.approve; the same user submits then approves: ApprovalRefused::MAKER
});
it('takes effect on the holder\'s next request', function (): void {
    // holder resolved: can('people.student.view'); untick; resolve again: cannot
});
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Authorization/SaveSchoolRoleTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the light gates. Expected: PASS.
- [ ] **Step 5: Commit** `feat(platform): save and delete school roles, with locked ticks, decisions kept and every change audited`.

---

### Task 8: The Roles screen in Settings

Screens only: covered by the whole-phase review. Built **after Task 9**, not beside it: both edit `lang/en.json` and may touch `ScreenPermissionsTest.php` (root `CLAUDE.md` rule 5; ruling R14).

**Files:**
- Create: `backend/app/Platform/Settings/Livewire/{Roles,RoleForm}.php`, `backend/app/Platform/Settings/Resources/views/livewire/{roles,role-form}.blade.php`
- Modify: `backend/app/Platform/Settings/SettingsPages.php`, `Settings/Routes/web.php`, `backend/app/Platform/Ui/Resources/views/field/checkboxes.blade.php`, `backend/lang/en.json`, the screen lists of `tests/GuardRails/ScreenPermissionsTest.php` if it keeps one (**check at build**)
- Test: `backend/tests/Platform/Settings/RolesScreenTest.php`

**Interfaces:**
- Consumes: Tasks 4 and 7 (`RoleRules`, `SaveSchoolRole`, `DeleteSchoolRole`, `RoleHolders`).
- Produces:
  - `SettingsPages::PAGES['roles'] = ['route' => 'platform.settings.roles', 'label' => 'settings.tabs.roles', 'permission' => PermissionRegistry::ROLES_MANAGE]`, after `money`.
  - Routes in the settings group, each `can:school.roles.manage`: `/settings/roles` `Roles` (`platform.settings.roles`), `/settings/roles/create` `RoleForm` (`platform.settings.roles.create`), `/settings/roles/{role}/edit` `RoleForm` (`platform.settings.roles.edit`, `{role}` bound to `SchoolRole`, so another school's id is not found).
  - `Roles`: a kit table over `SchoolRole` (built-ins first in `Role` order, then custom by name): name (links to edit), description, "People" (`RoleHolders::activeCounts()`), "Built in" badge; row action `delete` (`permission(ROLES_MANAGE)`, confirm `settings.roles.delete_confirm`, visible for custom roles only, handled by `DeleteSchoolRole`; a refusal shows its message). "Add a role" button.
  - `RoleForm`: `#[Locked] public ?string $recordId`, `public string $name`, `public string $description`, `/** @var list<string> */ public array $permissions` (bound live). Mount and save `requirePermission(ROLES_MANAGE)`. Renders one checkbox group per `RoleRules::offered()` group (legend `settings.roles.group.<key>`; the permissions of a module the school has switched off are offered too, ruling R17), each option labelled by its `permission.*` key (`permission.fees.approve_all` for the tied set), and `RoleRules::locked()` options checked and disabled with the hint `settings.roles.locked_hint`. Mount turns stored grants back into ticks with `RoleRules::ticksOf($role)` (granted keys that are offered; a `together` set as its first key when all of it is held), so an unchanged save sends nothing the Action refuses. Below, when `RoleRules::moneyPairsHeld(RoleRules::normalise($role, $permissions))` is not empty (normalised, so a tied tick counts for every permission it stands for), a warning panel (`settings.roles.money_warning_title`) listing each pair as `settings.roles.money_warning_pair` with both labels. Saving is allowed. Saved message `settings.roles.saved`.
  - `x-ui::field.checkboxes` gains `locked` (`list<string>`: shown checked, `disabled`, not bound) and `live` (bool: `wire:model.live`).
  - Lang: `settings.tabs.roles` "Roles"; `settings.roles.title`, `.subtitle`, `.add`, `.edit` (":name"), `.name`, `.description`, `.people`, `.built_in`, `.save`, `.saved`, `.delete`, `.delete_confirm`, `.locked_hint` ("The school admin role always keeps this, so the school can always manage its staff and roles."), `.money_warning_title` ("This role holds both sides of a money check"), `.money_warning_pair` (":maker, and :approver."), `.money_warning_body` ("Anyone holding this role can do both. The system still never lets a person approve or void their own entry, but the check is weaker when one role holds both."), `.group.platform` ("School settings"), `.group.school` ("Years, classes and subjects"), `.group.people` ("Students and staff"), `.group.ledger`, `.group.fees`, `.group.payables`, `.group.banking`. No em dashes.

- [ ] **Step 1: Write the failing tests**

```php
it('lists the school\'s roles with how many active people hold each');
it('shows the Roles tab and opens the screens only for the school admin', function (): void {
    // principal, accountant, facilitator, librarian, support: 403 on the three routes; no 'roles' tab for them
});
it('creates a role from grouped ticks and shows it in the list');
it('shows the school admin\'s locked ticks checked and disabled, and keeps them on save');
it('warns, naming the pair, when a role holds bills entry and bills approval, and still saves');
it('warns about refunds, write-offs and cancellations when the one Fees approve tick is held with their request permissions');
it('saves the Principal role unchanged from its form without a refusal or a change');
it('shows no warning for a role holding only one side');
it('offers delete for a custom role nobody holds, and refuses it in words for a held one');
it('does not find another school\'s role');                                  // 404 on /settings/roles/{id}/edit
it('says facilitator, never the other word, and has every label in lang/en.json');
it('has a settings.roles.group.<key> label for every module that declares a permission, and for platform'); // walks ModuleList, so a new module cannot ship an unlabelled group
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Settings/RolesScreenTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the light gates and `npm run build`. Expected: PASS (`RouteAuthorisationTest`, `ScreenPermissionsTest`, `LivewireNamesTest`, `KitTablesTest` walk the new screens).
- [ ] **Step 5: Commit** `feat(settings): Roles screen: list with holders, grouped ticks, locked school admin ticks, money warning`.

---

### Task 9: Staff screens choose from the school's roles

Screens only: covered by the whole-phase review (the rules are `SaveStaff`'s, Task 3). Built **before Task 8**, straight after Task 7 (R14): until this task the staff form sends built-in keys and `SaveStaff` syncs exactly, so a save would take a custom role off its holder; nobody outside tests can hold one before now.

**Files:**
- Modify: `backend/app/Modules/People/Livewire/Staff/{Form,Index}.php`, `backend/app/Modules/People/Resources/views/livewire/staff-form.blade.php` if needed
- Test: `backend/tests/Modules/People/StaffScreensTest.php`

**Interfaces:**
- Consumes: Task 2 `SchoolRoles::all()`, `builtIn()`; Task 3 `SaveStaff`.
- Produces:
  - `Staff\Form`: `roleOptions` = `SchoolRoles::all()` as id => name; `$roles` holds role ids (mount fills them from `$staff->roles`); `removesOwnAdminRole()` compares with the built-in school admin's id.
  - `Staff\Index`: the roles column lists the names of the roles held (eager `roles.schoolRole`, same order as `SchoolRoles::all()`); the role filter's options are `SchoolRoles::all()` (id => name, as literal labels: `SelectFilter`'s literal mode, since role names are the school's own text) and filters on `role_id`.

- [ ] **Step 1: Write the failing tests**

```php
it('offers the school\'s roles, built-in and custom, on the staff form, by their current names');
it('saves a custom role on a staff member from the form');
it('shows renamed and custom role names in the staff list and filters by a custom role');
it('still asks before the signed-in admin takes the school admin role off themselves');
it('lets a person holding only a custom role sign in and open a screen their ticks allow, and refuses the rest', function (): void {
    // custom role with people.student.view: GET students list 200; staff list 403; via the real web middleware
});
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/People/StaffScreensTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the light gates and `npm run build` if the view changed. Expected: PASS.
- [ ] **Step 5: Commit** `feat(people): the staff form and list use the school's roles`.

---

### Task 10: Phase end

**Files:**
- Modify: `docs/ARCHITECTURE.md` (§5: roles are per-school data; the defaults, the sync, the rules), `docs/HANDOFF.md` (state and the dev database steps), `backend/tests/Support/MutationScope.php`, this plan's ledger. **Not** `docs/PRD.md`: it holds the owner's uncommitted edits, and staging it would commit them (ruling R15). The two changed PRD passages (§2 and §12: custom roles now, not later) are written into the ledger as proposed text for the owner.

- [ ] **Step 1: Simplify** the whole phase's diff once (`/simplify`), then the light gates.
- [ ] **Step 2: Full gates:** `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`; the seed sweeps (`php artisan db:seed` paths as `DemoSeedTest` and `DevSetupSeeder` use them, on `sms_test`); mutation testing over `Platform/Authorization`: add `'App\Platform\Authorization'` to `MutationScope::NAMESPACES` and confirm `MutationScopeTest` (the unlisted money directories check) still passes; if the whole namespace is too slow, run `composer mutate` with a path for the four named classes instead and record the choice in the ledger. Expected: PASS, no surviving mutant in `RoleRules`, `SchoolAccess`, `AccessContext::can`, `SyncRolePermissions`.
- [ ] **Step 3: Dev database:** `php artisan migrate --database=pgsql_owner` is already applied (Tasks 1 to 3); run `php artisan roles:sync` and check it reports 0 schools changed.
- [ ] **Step 4: Docs** as listed, plain words, no em dashes; the PRD text goes in the ledger, not the file.
- [ ] **Step 5: Whole-phase review by Fable**, then one fix wave. Commit (`git add` the named files only, never `docs/PRD.md`) `docs: school roles in the architecture and handoff; PRD text proposed in the ledger`.

---

## Ledger

### Rulings made while writing this plan, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| R1 | `staff_roles.role` is kept, nullable, in step for built-in rows; nothing is dropped (dev database is additive only). | A redundant column until a go-live cleanup drops it; nothing reads it in `app/` after Task 9 (until then `Staff\Form` and `Staff\Index` do). |
| R2 | Seeding and the sync write without a person; seeding writes no audit rows (the defaults), the sync writes one event per school changed. | If the owner wants every seeded row audited: one more audit insert per school created. |
| R3 | `actor_role` is `staff` for a person holding only custom roles, also when they are a parent here too (phase end, minor T6-m1: their staff work is not recorded as a parent's). A person holding a built-in staff role is recorded by it, as before. | Audit readers see a generic value; the custom role's name is not recorded (it can change). |
| R4 | `school.roles.manage` is the built-in school admin's only and cannot be given to another role; support does not hold it. | A school that wants a second role managing roles must make that person a school admin. The gap that a staff manager could make someone school admin, or take over the admin's record, is closed by R11 as completed by the verification (B1). |
| R11 | (controller, completed by the verification) A person may not change a staff record stronger than they are: without `school.roles.manage` they may not give or take a role that grants a permission they lack, nor change the email or phone of, archive or restore a staff member holding such a role. Enforced in `WithinOwnRoles`, used by `SaveStaff`, `ArchiveStaff` and `RestoreStaff`, Task 3. | A staff manager cannot assign a stronger role or edit a stronger colleague's contact details; the school admin does it. |
| R5 | The school admin role always keeps `people.staff.view` as well as `people.staff.manage` and `school.roles.manage`. | One more locked tick than the design names. |
| R6 | `approvals.view` and `fees.reminder.schedule` are derived, not ticked; the four Fees approve permissions are one tick; `platform.files.download` is on every staff role. | A school cannot give, say, refund approval without concession approval; today's screens could not serve that anyway. |
| R7 | Money pairs: the seven approval pairs, the four after-the-day void pairs, and the money settings held with journal posting, bill entry or petty cash spending (switching journal approval off, moving the bill limit, moving the petty cash voucher limit and float: a voucher has no approval, so the limit is its only control; added in the Task 4 fix round). Month close and reopen is not listed: it is not a maker and approver pair. | A warning the owner may find too eager, or a missing one for close and reopen. |
| R8 | Reopening a year, re-admitting, editing closed sections, health and partnership views (O11, O14, O18, O21) are tickable on any role; only support is kept from them, as before. | A school could hand those to a role the owner meant to keep them from. Also tickable: `platform.support.manage`, the school admin's alone today. `people.staff.manage` is the one tick that would be dangerous without R11 as completed (B1). |
| R9 | The list counts active holders; delete is refused while any holder, archived included, remains. | An archived holder must have the role taken off (restore, edit, archive) before the role can go. |
| R10 | `SaveStaff` takes a role id, a built-in `Role` or its key. | Two input shapes to keep; the screen sends ids only. |
| R12 | Support is exempt from R11: it can still give any role (school admin included) and edit any staff record, as today. It acts for the school admin, every support request is already audited, and the owner can make a school with any admin anyway. The other answer (support refused, in words) would quietly cut what support can do, against "support stays fixed". | If the owner wants support held to R11 too: one condition removed from `WithinOwnRoles::applies()` and one test turned round. |
| R13 | With no access bound (console, seeders, `CreateFirstAdmin`, the owner's `CreateSchool`), R11 is skipped: it fails open by design, as `SaveStaff` checks no permission today. The web paths (the staff form, and the staff list's archive and restore) always have an access bound. | A future web path that calls `SaveStaff` without binding an access would skip the rule; the Livewire and route guard rails make that unlikely. |
| R14 | Tasks 8 and 9 run one after the other, Task 9 first, not side by side (they share `lang/en.json` and maybe `ScreenPermissionsTest.php`; root `CLAUDE.md` rule 5). | Some lost time on two screen tasks. |
| R15 | Task 10 leaves `docs/PRD.md` untouched (it holds the owner's uncommitted edits); the two changed passages go in the ledger as proposed text. | The owner pastes two passages by hand, or the PRD stays stale until they do. |
| R16 | A `together` set is one decision for the sync: its first permission speaks for the set, so a new member joins as `false` where the school unticked the set. | If the first permission's row were ever split from the rest by hand, the sync would follow the first. |
| R17 | The Roles form offers the permissions of a module the school has switched off (the simple reading of the design). | A school may tick permissions it cannot use yet; harmless, and ready when the module is switched on. Hiding them would mean a role saved while a module is off silently keeps its old ticks. |
| R18 | `EverySchool::each` lets a failure out and stops, unlike `ActiveSchools::each`, which reports and carries on. A data migration or sync that fails in one school is then not recorded as run, and its rerun finishes. | One broken school blocks a deploy's migrate until it is fixed; the alternative leaves a school without roles while the migration is marked done. |
| R19 | The sync re-applies the locked, every-staff-role and derived keys to every role of the school on each run, add-only (it never unticks or removes). | A derived key whose sources a school removed by hand outside the screen would stay until the role is next saved. |
| R20 | (controller, Task 4) When a release adds a permission to a `together` set, the sync (Task 5) grants it to every role, custom included, that holds the set, so a set is never held in part and a later save never drops it. A custom role keeps what the school gave it. Since R21 "holds the set" means every recorded member of the set is true. R20 and R21 cover a set gaining permissions that are new in the same release only (phase review M3): tying two existing permissions together needs its own data step or guard rail, as ARCHITECTURE §5.4 says. | A custom role gains a new member of a set it already holds (the same screen it already uses). |
| R21 | (controller, Task 5 fix round) A `together` set's decision for a role is read from the role's existing rows for the set's members, not from whichever permission is first now: any recorded member false means the set is off (a new member is stored false and nothing in the set is granted again); members recorded, all true, means it is on (a new member is granted, R20, custom roles included); no member recorded means the manifest defaults decide. So a release that adds a permission at the front of a set, or reorders it, cannot give back approvals a school took away. A set split by hand (some members false) is read as off. Replaces R16's "the first speaks for the set" for the sync. | A set with a member recorded false is read as off, so a set the school holds in part is not completed: the new member is stored false and the form shows the set unticked; a hand-split set stays off until the school ticks it again. (A set whose other members simply have no row, the rest true, reads as on and is completed, R20.) |
| R22 | (Task 8) The Roles list shows the built-in roles first in their fixed order, then the school's own by name. The kit cannot sort that in SQL (`built_in` is nullable, and the kit sorts only NOT NULL columns), so `Roles` orders each page in PHP through a new `TableView::withRows()`; a page holds 100 roles. No column is sortable. | A school with more than 100 roles sees the rest on a second page, each page in that order. |
| R23 | (Task 8) The Roles list has no permission check of its own on mount, like every other kit list: the route needs `school.roles.manage`, and the kit checks the delete action's permission on every call. | None found: the route refuses everyone else with 403 (ScreenPermissionsTest walks it). |
| R24 | (Task 8) The edit page's title is just the role's name (`settings.roles.edit` is `:name`, as the brief gave it); other screens say "Edit :name". | A wording change if the owner prefers "Edit Principal". |
| R25 | (Task 8) A refusal of the ticks shows once, above the save button, and the locked-ticks hint shows once above the groups, not under every group. | None; one line moves if the owner wants it per group. |
| R26 | (Task 8) The groups on the Roles form come in `RoleRules::offered()` order: School settings first, then the modules by key (Banking; Fees; Accounts and books; Bills, suppliers and petty cash; Students and staff; Years, classes and subjects). | A school-first order needs a change in RoleRules. |
| R27 | (Task 10) Mutation testing covers the four classes that decide who may do what (`AccessContext`, `RoleRules`, `SchoolAccess`, `SyncRolePermissions`), named one by one in a new `MutationScope::FILES`. The whole `App\Platform\Authorization` namespace was not attempted: the four alone took about 13 minutes a run and needed restructuring to reach 100%. Not mutated, though the suite runs them: `SaveSchoolRole` and `DeleteSchoolRole` (where Review Focus 2 is pinned), `PermissionRegistry`, `SchoolRoles`, `BuiltInRoles`, the models, the console command, the listener and the middleware. | A mutant in one of those goes unseen by the mutation job; adding the namespace later means a longer CI job and a round of test work, most likely on the two role Actions first. |
| R28 | (Task 10) The seed sweeps of this phase are the two seeders on a fresh `sms_test`: `DemoSeeder` (`--env=testing`) and `DevSetupSeeder` (local only, so run with `DB_DATABASE=sms_test`, checked to reach `sms_test` on both connections first), then `roles:sync` and `ledger:verify --all-schools` on the result. The money harness's random-seed sweep (hours, used in the accounting phases) was not run: this phase changes who may act, not what is posted; its fixed seeds run in every `composer test`. | A money path that only a random seed reaches, changed by this phase, would be missed until the next nightly run. |
| R29 | (controller, phase fix wave; phase review I1) Saving any role, built-in or custom, stores `granted = false` for every offered tick left off (a together set, all its members) that has no row yet, not only for keys the role held, so what the form showed at save is what is stored and the sync (which grants a tick only where there is no row) can never tick it later: neither when a release makes an existing permission a default for a built-in role, nor when a save ran before the sync. Locked, every-staff-role and derived keys follow `RoleRules::normalise` as before and get no false row. The audit summary still names only what the role gained or lost; each new false row is audited by the model. Roles saved before this change have no such rows; they appear on each role's next save (no data migration: no school had saved a role yet). | More rows per role (one per offered permission). A role saved in the window between new code going live and its migrate does not receive that release's new default (fail closed: the tick is on the screen to switch on). A custom role cannot receive a new default anyway. |
| R30 | (fix wave; phase review M4, M1, M2) The Roles form sends the grants it read at mount, and `SaveSchoolRole` refuses, in words (`settings.roles.changed`), a save on a role whose grants changed since (another admin's save, or a deploy's sync), writing nothing. With it: the sync locks each role as a save does before reading its rows (M1), and its step 1 grants only what a tick stands for, leaving derived keys to arrive with a source (M2). | An admin whose Roles tab stays open across another save or a deploy's sync must reload and redo their ticks. The sync holds each role's lock for the length of its school's run, so a role save during a migrate waits for it. |

### Minors list (filled during the build)

Fixed together at the phase end (root `CLAUDE.md` rule 1). "Fixed" means commit `d442cb03` unless another is named.

| Minor | What | Outcome |
|-------|------|---------|
| T1-m1 | A permission row's role and key could be changed after insert. | Fixed: trigger `school_role_permissions_immutable` (migration 2027_01_06_000001); only `granted` changes. |
| T1-m2 | A blank role name was allowed in the database; the name index ignores trailing spaces. | Fixed in part: CHECK `school_roles_name_not_blank`. The index is left as it is (nothing is dropped on dev); SaveSchoolRole trims before it checks, so "Editor " and "editor" already clash there. |
| T1-m3 | `grantedKeys()` runs one query per call. | Left: no screen calls it per row (the list reads holders with `RoleHolders::activeCounts()`, the form one role). |
| T1-m4 | Permission keys are not checked against the registry when stored. | Left, already covered: SaveSchoolRole stores only keys `RoleRules::offered()` offers, and the sync only keys from the registry and the rules. |
| T2-m1 | `purgeFacts` docblock ran past the line width. | Fixed. |
| T2-m2 | Two copies of the quiet-schools helper. | Fixed: one `quietSchools()` in `tests/Pest.php`. |
| T2-m3 | EverySchool tests lived in an Authorization test file. | Fixed: `tests/Platform/Tenancy/EverySchoolTest.php`. |
| T3-m1 | The role check and the write read different snapshots. | Fixed: SaveStaff, ArchiveStaff and RestoreStaff lock the staff row first (`WithinOwnRoles::lock`), before LastSchoolAdmin's admin rows; pinned for all three and the admin path. |
| T3-m2 | WithinOwnRoles said the staff form was the only web path. | Fixed (docblock and R13): the staff list's archive and restore are web paths too, and bound. |
| T3-m3 | A deploy gap between migrations 000004 and 000005. | Fixed in the docs: HANDOFF says to run the first real deploy of these migrations with `php artisan down`. Not in code: the backfill is a data loop that cannot sit in a schema migration (P1), and 000005 has already run on dev. |
| T3-m4 | `assertMayChange` took a string used as an enum. | Fixed: `assertMayChangeContact()` and `assertMayArchiveOrRestore()`. |
| T3-m5 | A refused contact change is shown under roles, not the email or phone. | Left: screen wording; the refusal is about the person's roles, and moving it needs a decision on which field to blame when both change. For the owner's screen pass. |
| T4-m1 | The three RoleRules refusals had no test. | Fixed: one test per refusal. |
| T4-m2 | RoleRules missed clashes between kinds of rule. | Fixed: a derived key that is also tied, kept by the admin, on every staff role or never offered is refused, and so is an approval queue permission that is itself derived. |
| T4-m3 | The money rail did not cover limit settings. | Fixed: MoneyControlsTest names the four limit settings and checks a pair for every permission that moves each. |
| T4-m4 | Exact counts with no note. | Fixed: a comment at each count. |
| T5-m1 | `migrate --pretend` with nothing pending still syncs. | Left: the sync is add-only and adds only what a real migrate would; documented in SyncRolesAfterMigrating. |
| T5-m2 | Rejoining a split set needed a ruling. | Fixed by rulings R20 and R21 (in this ledger). |
| T5-m3 | A failing school was not named. | Fixed in the Task 5 fix round (`0eec507a`): `console.school_failed` names the slug; a test pins the stop and rollback. |
| T5-m4 | Fixtures' sync seeds quiet schools without saying so. | Fixed: docblock. |
| T5-m5 | `syncCurrentSchool()` did not open its own transaction. | Fixed in the Task 5 fix round (`0eec507a`). |
| T5-m6 | R21's cost line. | Fixed in this ledger (docs commit). |
| T6-m1 | A custom-role holder who is also a parent was audited as parent. | Fixed: recorded as `staff` (R3 amended). |
| T6-m2 | No test that `grantsOf` ignores another school's role id. | Fixed: test added. |
| T6-m3 | Sign-in query count pinned at exactly 6. | Left on purpose: the plan asks for the pin; a change in the count should be looked at. |
| T6-m4 | A `DB::listen` counter that is never removed. | Fixed: `queriesRunBy()` uses the query log, switched on and emptied around the call. |
| T7-m1 | No test for another school's role or a role deleted before save. | Fixed: two tests (save and delete each answer `settings.roles.gone`, nothing changes). |
| T7-m2 | An absent description cleared the stored one. | Fixed: absent leaves it, blank or null clears it (SaveStaff's convention). |
| T7-m3 | Ticks checked against the caller's copy, normalised against the locked one. | Fixed: checked on the locked copy, still before any write. |
| T7-m4 | Saving a role took FOR UPDATE, blocking staff saves giving it. | Fixed: FOR NO KEY UPDATE; delete keeps FOR UPDATE. |
| T8-m1 | RoleForm reads the role on every render. | Left: it is one read per request; keeping the role in the component between requests is what Review Focus 5 rules out. |
| T8-m2 | The Roles list reads `SchoolRoles::all()` per render. | Fixed in the simplify pass (`22506769`): the page is sorted with `SchoolRoles::compare()`, no extra read. |
| T9-m1 | The staff list read the school's roles twice per request. | Fixed: read once per request (a private property, never kept between requests). |
| T9-m2 | Old `?filterValues[role]=<key>` links show everyone. | Left: the app never built such links. |
| PR-I1 | (phase review, Important) A tick left off on a saved role was not recorded, so the sync could later tick it. | Fixed in the fix wave by ruling R29: every offered tick left off is stored false on save. |
| PR-M1 | The sync did not lock a role before reading its rows, so it could race a role save to the same row. | Fixed: the sync locks each role `FOR NO KEY UPDATE` and reads its rows after the lock, as the save does; a two-connection test pins it. |
| PR-M2 | Step 1 of the sync granted a default derived key without looking at its sources. | Fixed: step 1 grants only what a tick stands for (`RoleRules::tickPermissions`); derived, every-staff-role and locked keys come from step 3. |
| PR-M3 | A release that ties two existing permissions into a set is read wrongly by R20/R21. | Fixed in the docs: ARCHITECTURE §5.4 and R20 say a set may only gain permissions new in the same release; anything else needs its own data step. No such release exists. |
| PR-M4 | The Roles form saved the ticks it loaded at mount, over a change made meanwhile. | Fixed: the form sends the grants it read (`held`); SaveSchoolRole compares them under the lock and refuses a changed role in words (`settings.roles.changed`). |
| PR-M5 | `WithinOwnRoles::applies()` trusted whatever access was bound. | Fixed: an access bound for someone other than the signed-in user is refused (AuthorizationException), never skipped; no access bound still skips (R13). |
| PR-M6 | R13 fails open with no rail. | Fixed: `tests/GuardRails/StaffActionCallersTest.php` lists every caller of SaveStaff, ArchiveStaff and RestoreStaff in `app/`; a new one fails until judged. |
| PR-M7 | A failed first deploy between migrations 000004 and 000005 is not self-healing. | Left: it would edit a migration already run on dev, the failure cannot be reproduced by the suite, and the HANDOFF `php artisan down` note covers the one pilot deploy (T3-m3, P1). |
| PR-M8 | The money warning is per role, not per person: two roles together can hold a pair with no warning on the staff form. | Left, for the owner: not a regression, and the maker-is-not-the-approver rule still holds in code. A per-person warning on the staff form is a small later change if wanted. |
| PR-M9 | Add the guard classes left out by R27 to the mutation job. | Left for the next phase end, as the review suggests (R27 kept). A fix-wave run of `SaveSchoolRole`, `DeleteSchoolRole`, `SchoolRoles`, `RoleRules` and `SyncRolePermissions` against `tests/Platform` made 306 mutants: 301 killed or timed out, 5 untested, all in the first three (orderings and list shapes at `SaveSchoolRole.php:111, 112, 196`, `$role->exists = false` in DeleteSchoolRole, the empty-list return in `SchoolRoles::grantsOf`), none deciding who may do what. Adding the files now would fail the `--min=100` job until those are tidied, a test round outside this wave. `RoleRules` and `SyncRolePermissions`, changed here, had no survivor. |

### PRD text proposed for the owner (R15: `docs/PRD.md` is not edited here)

The plan names "PRD §2 and §12"; in today's PRD the passages that say roles are fixed are §3, §5 and §9. Proposed wording, to paste by hand:

1. **§3 Non-goals:** delete the line "Custom, school-defined user roles." (built now).
2. **§5 Users and roles:** replace "Fixed roles for now **[Call]**:" with:
   > Each school starts with five staff roles: school admin, principal, accountant, facilitator and librarian. A school admin can rename them, change what each may do, and add the school's own roles (for example a website editor), choosing what each may do from a list of plain-language ticks. The school admin always keeps the right to manage staff and roles, so a school cannot lock itself out. The screen warns when one role could both make and approve the same money entry; the system still stops one person approving their own work. Parent, student and the platform owner's support access stay fixed. The table shows the roles as planned; the HR officer and staff rows come with their modules **[Call]**:
3. **§9 Later:** delete the line "Custom roles." (built now).

### Paused / resumed (filled during the build)

---

## Self-review notes

- Spec coverage: data model (T1, T3), seeding for existing and new schools (T2), permission checks and the equivalence test (T6), new permissions later with the school's decision (T5), screen with holder counts, grouped plain-language ticks and locked ticks (T8), delete only unheld custom roles (T7, T8), lock-out and last admin (T3, T4, T7), money warning with pairs from the code's approval rules (T4, T8), staff form from the school's roles (T9), audit (T7, T5, T3), RLS isolation as `sms_app` (T1, T3), per-request lookup with no query per gate check (T6).
- Pre-build verification applied: B1 and I1 to I9, M1 to M12, all in their tasks; new rulings R12 to R19.
- Non-goals respected: parent, student and support stay registry-fixed; no cross-school roles; no owner screen; no per-person permissions; the mobile app reads the same permissions.
