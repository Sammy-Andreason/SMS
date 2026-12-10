# School Roles Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task by task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** Each school creates, renames and edits its own staff roles and ticks what each may do; the five current staff roles become editable records that start with exactly today's permissions, and every permission check reads the school's roles.

**Architecture:** Two new school-scoped Platform tables, `school_roles` and `school_role_permissions`, owned by `Platform\Authorization`. `staff_roles` (People) gains `role_id` pointing at a `school_roles` row. `SchoolAccess` reads the permissions of the roles a person holds once per request into `AccessContext`, which answers every gate from that in-memory set; parent, student and support access stay as `PermissionRegistry` grants them. The module manifests' `roleGrants` become the defaults for the five built-in roles: seeded into every school at creation and by migration, and synced into built-in roles when a module adds a permission later, unless the school already decided. A new manifest key, `roleRules`, says which ticks are locked on the school admin, which permissions travel together or follow from others, and which pairs are money controls (the warning). The Roles screen is a Settings tab.

**Tech Stack:** Laravel 13, Livewire 4 (class components), the in-house UI kit, PostgreSQL with per-school RLS, Pest, PHPStan/Larastan at max. No new packages.

**Spec:** `docs/superpowers/specs/2026-12-10-school-roles-design.md` (approved, binding). `docs/ARCHITECTURE.md` stays binding (§5 already planned "custom roles later become data, not a rewrite"). `backend/CLAUDE.md` holds the code rules; the root `CLAUDE.md` holds the build workflow.

**Starts after:** HEAD `4329a2ea`.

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
2. **A crafted save cannot take the school's control of roles or staff away.** A Livewire payload that drops a locked tick from the school admin role, or adds `school.roles.manage` to another role, or names another school's role id, is refused or corrected in the Action, not only hidden on the screen. Pinned in Task 7 and Task 3.
3. **Deleting a custom role while someone is being given it.** Two requests race: one deletes a custom role, the other saves a staff member with it. One wins cleanly (the FK refuses the other), the loser is answered in words, never a raw database error and never a staff row pointing at nothing. Pinned in Task 7.
4. **A permission the school took away stays away.** The deploy sync, run again and again, grants a newly added permission to the built-in roles of every school (inactive ones too) and never re-grants one a school removed. Pinned in Task 5.
5. **A change takes effect on the next request, for people already signed in.** No permission is remembered past the request (web, Livewire update and API token alike). Pinned in Task 6 (per-request lookup) and Task 7 (edit then next request).

---

## Plan notes: where the design met the code as built

Each is a ruling the owner can overturn; the cost if wrong is in the ledger.

| # | Conflict or gap | Resolution in this plan |
|---|-----------------|-------------------------|
| P1 | `sms_owner` is `NOBYPASSRLS` and every tenant table forces RLS, so a migration cannot write school rows without setting the school; migrations run in a transaction, where `CurrentSchool::run` refuses; module migrations cannot use `DB::`. | Data migrations set `public $withinTransaction = false;` and loop every school (active or not) with `CurrentSchool::run($school, fn () => DB::transaction(...))`, calling Platform or model code. Each is idempotent, so a rerun after a failure finishes the job. Schema changes sit in their own transactional migrations. |
| P2 | `AccessContext::roles` is `list<Role>`; a custom-role-only holder would be refused by `ResolveSchool` (`hasAnyRole`), `SetSchoolTenant` and `StaffSchools` (`isStaff`), and `AuditWriter` writes `roles[0]->value` as `actor_role`. | `AccessContext` gains the granted permission set and a `staff` flag (true for any staff role, custom included). `roles` keeps the built-in `Role` cases held (by `built_in` key) plus Parent, Student, Support. `actor_role` is the first built-in key as today, or `staff` for a custom-only holder. |
| P3 | Platform owns the roles and the screen but may not import People (`staff_roles`, staff). | Contracts bound by People: `StaffRoleSource::roleIdsFor()` (changed return) and a new `RoleHolders`. People reads `SchoolRole` (a Platform model) freely. |
| P4 | Several grants are tied by hand today and a guard rail pins each: `approvals.view` is held by exactly the holders of a queue permission (`InboxTest:253`); `fees.reminder.schedule` is granted to holders of `fees.reminder.manage` or `settings.money.manage`; the four Fees approve permissions share one screen and must travel together (`ScreenPermissionsTest:511`); `platform.files.download` is every staff role's. Free ticks would break each. | Manifest `roleRules` (Task 4): `approvals.view` and `fees.reminder.schedule` are derived on every save and sync (not ticks); the four Fees approve permissions are one tick; `platform.files.download` is on every staff role (not a tick). Applying the rules to today's defaults changes nothing (tested). |
| P5 | `app.children.view` and `app.student.self` are parent and student permissions; `school.roles.manage` is "school admin only, kept there". | Neither app permission is offered. `school.roles.manage` is offered on no role but the built-in school admin, where it is locked on. Support does not get it (Support stays fixed). |
| P6 | "The staff management permission" is People's; Platform may not name it. | Manifest `roleRules.adminKeeps`: People declares `people.staff.view` and `people.staff.manage` (view too, or the admin loses the staff list that leads to the form); Platform declares `school.roles.manage`. |
| P7 | The money pairs live in five modules; Platform names no module. | Manifest `roleRules.moneyControls`, a list of `[maker, approver]` pairs. A guard rail derives the approver side from every `Approvable` model's `ApprovalRule` (and each requestable `AdjustmentKind`), so a new approval cannot ship without its pair. The four same-day void pairs are declared too (listed in Task 4). |
| P8 | `SchoolCommand --all-schools` walks active schools only; there is no deploy script. | The sync walks every school. It runs from a listener on `MigrationsEnded` and `NoPendingMigrations` (method `up`), so every `migrate` on deploy, with or without pending migrations, and the migration that adds a module all run it; also `php artisan roles:sync`. |
| P9 | `School::factory()` schools (thousands in the suite) would have no roles; ~15 test files build `new AccessContext(..., [Role::X], ...)`; tests, seeders and `CreateFirstAdmin` pass `Role` cases or keys to `SaveStaff`; `StaffRoleFactory` and `LivewireTenancyTest` use `role`. | One seam, no mass rewrite: a `School::created` listener seeds the built-ins (`createQuietly()` skips it for migration-path tests); `AccessContext`'s constructor keeps its shape and gains optional trailing arguments, defaulting to the registry's grants for the roles given (only `SchoolAccess` passes real grants; a guard rail keeps it that way); `SaveStaff` takes a role id, a built-in `Role` or its key; `StaffRoleFactory` maps a given `role` to the built-in's `role_id`; `staff_roles.role` is kept in step for built-in rows. `ActsInSchool::purgeFacts` deletes the school's role rows before the school. |
| P10 | The `staff_roles.role` backfill can't be pinned by a Pest test: the test database is migrated from scratch with no schools, and `role_id` is NOT NULL by then. | Task 3 verifies it on a dry-run copy of the dev database (`bin/dryrun-db.sh`) with SQL checks, then migrates the dev database. Pest covers the same logic through `BuiltInRoles` on a school created quietly. |
| P11 | Archived staff still have their `staff_roles` rows, which the FK protects. | The list shows active holders. A custom role is deleted only when no row points at it, archived holders included; the refusal says so. |
| P12 | Owner rulings O11, O14, O18 and O21 made some permissions "the school admin's alone", against support. | They stay tickable: the rulings kept them from support, which stays fixed. Defaults are unchanged. Listed in the ledger for the owner. |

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

People (`backend/app/Modules/People/`): `Models/StaffRole.php`, `Database/Factories/StaffRoleFactory.php`, three migrations, `Authorization/StaffRoles.php`, `Authorization/RoleHolders.php` (new), `Actions/SaveStaff.php`, `Actions/LastSchoolAdmin.php`, `Livewire/Staff/{Form,Index}.php`, `module.php`, `PeopleServiceProvider.php`.

Other modules: `module.php` of Fees, Ledger, Payables, Banking (`roleRules`).

Database (`backend/database/`): two Platform migrations, factories `SchoolRoleFactory.php`, `SchoolRolePermissionFactory.php`.

Tests: `tests/Platform/Authorization/{SchoolRolesTest,BuiltInRolesTest,RoleEquivalenceTest,AccessLookupTest,RoleRulesTest,SyncRolePermissionsTest,SaveSchoolRoleTest}.php`, `tests/Platform/Settings/RolesScreenTest.php`, `tests/GuardRails/MoneyControlsTest.php`, edits to `tests/Modules/People/{StaffActionsTest,StaffScreensTest}.php`, `tests/Platform/Authorization/PermissionRegistryTest.php`, `tests/Support/{ActsInSchool,Fixtures}.php`.

---

### Task 1: The roles tables and the `school.roles.manage` permission

**Decides permissions** (adds a grant to the school admin): per-task review.

**Files:**
- Create: `backend/database/migrations/2026_12_10_000001_create_school_roles_tables.php`, `backend/app/Platform/Authorization/Models/{SchoolRole,SchoolRolePermission}.php`, `backend/database/factories/{SchoolRoleFactory,SchoolRolePermissionFactory}.php`
- Modify: `backend/app/Platform/Authorization/PermissionRegistry.php`, `backend/app/Providers/AppServiceProvider.php` (morph map), `backend/lang/en.json`
- Test: `backend/tests/Platform/Authorization/SchoolRolesTest.php`, `backend/tests/Platform/Authorization/PermissionRegistryTest.php`

**Interfaces:**
- Produces:
  - Table `school_roles`: `tenant()`, `name text`, `description text null`, `built_in` = `enum_check('built_in', Role::class, 'staff')->nullable()`, `unique(['school_id', 'built_in'])` (NULLs distinct, so any number of custom roles), `unique(['school_id', 'name'])`.
  - Table `school_role_permissions`: `tenant()`, `tenantForeign('role_id', 'school_roles')`, `permission text`, `granted boolean`, `unique(['school_id', 'role_id', 'permission'])`. A row is the school's decision for that role and permission: `granted = true` holds it, `false` records that the school took it away (the sync reads this, Task 5). No row means never decided.
  - `SchoolRole` (`#[Classified(DataClass::Config)]`, `Auditable`, `BelongsToSchool`, `HasUuids`, morph `platform.school_role`): `@property string $name`, `?string $description`, `?Role $built_in` (cast `Role::class`); `permissions(): HasMany<SchoolRolePermission>`; `isBuiltIn(): bool`; `grantedKeys(): list<string>` (sorted).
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
it('refuses two roles with the same name in one school');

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
- Create: `backend/app/Platform/Authorization/{BuiltInRoles,SchoolRoles}.php`, `backend/database/migrations/2026_12_10_000002_seed_built_in_school_roles.php`
- Modify: `backend/app/Providers/AppServiceProvider.php` (the `School::created` listener), `backend/tests/Support/ActsInSchool.php` (`purgeFacts`, `purgeAudit` callers)
- Test: `backend/tests/Platform/Authorization/BuiltInRolesTest.php`

**Interfaces:**
- Consumes: Task 1 tables and models; `PermissionRegistry::map()`.
- Produces:
  - `BuiltInRoles::seed(): void`: for the current school (`CurrentSchool::require()`), inserts each `Role::staff()` built-in that is missing (name `__('role.<key>')`, description null) and, for a role it inserts, one `granted = true` row per permission in `PermissionRegistry::map()[<key>]`. Two bulk inserts (query builder on the models, Platform; ids by `Str::uuid7()`, `school_id` and timestamps set explicitly, as a bulk insert skips `HasUuids` and `BelongsToSchool`), no audit rows (the defaults are not a person's change; `CreateSchool` already records `owner.school.created`). Idempotent: a school with all five is left as it is.
  - `BuiltInRoles::seedFor(School $school): void`: `seed()` directly when `$school` is the current school, else `CurrentSchool::run($school, ...)` (which refuses inside a transaction: a programming error, loud).
  - `BuiltInRoles::seedEverySchool(): int`: every school (active or not), each in `CurrentSchool::run` + `DB::transaction`; returns how many schools gained roles.
  - `SchoolRoles::builtIn(Role $role): SchoolRole` (current school; `LogicException` when missing), `SchoolRoles::all(): Collection<int, SchoolRole>` (built-ins in `Role::staff()` order, then custom by name).
  - Listener in `AppServiceProvider::boot`: `School::created(fn (School $school) => app(BuiltInRoles::class)->seedFor($school))`. `CreateSchool` saves the school inside `CurrentSchool::run`, so its built-ins exist before `FirstAdminCreator` runs.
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
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Authorization/BuiltInRolesTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Update `ActsInSchool::purgeFacts` to delete `staff_roles`, `school_role_permissions`, `school_roles` (children first) before the school, so race tests that commit a school still clean up. Run the migration on the dev database and check: `select s.slug, count(r.*) from schools s left join school_roles r on r.school_id = s.id group by 1` gives 5 per school (as `sms_owner` with each school set, or through `php artisan tinker` in `CurrentSchool::run`).
- [ ] **Step 4: Run** the light gates. Expected: PASS.
- [ ] **Step 5: Commit** `feat(platform): every school, existing and new, gets the five built-in roles with today's permissions`.

---

### Task 3: `staff_roles` points at the school's roles

**Decides permissions** (who holds which role; the last-admin rule): per-task review.

**Files:**
- Create: `backend/app/Modules/People/Database/Migrations/2026_12_10_000003_add_role_id_to_staff_roles.php`, `..._000004_link_staff_roles_to_school_roles.php`, `..._000005_require_role_id_on_staff_roles.php`
- Modify: `backend/app/Modules/People/Models/StaffRole.php`, `Database/Factories/StaffRoleFactory.php`, `Actions/SaveStaff.php`, `Actions/LastSchoolAdmin.php`, `Authorization/StaffRoles.php`, `Owner/CreateFirstAdmin.php` (unchanged call; check it still passes). `Livewire/Staff/Form.php` is not touched: it still sends keys, and its own-admin check reads the legacy `role` column, kept in step.
- Test: `backend/tests/Modules/People/StaffActionsTest.php`

**Interfaces:**
- Consumes: Task 2 `SchoolRoles::builtIn()`, `SchoolRoles::all()`.
- Produces:
  - Migration 000003 (transactional): `tenantForeign('role_id', 'school_roles', nullable: true)` on `staff_roles`.
  - Migration 000004 (`$withinTransaction = false`, idempotent): every school in `CurrentSchool::run` + `DB::transaction`; each `StaffRole` with `role_id` null is loaded and saved with `role_id = SchoolRoles::builtIn($row->role)->id` (through the model, so each change is audited as `people.staff_role.updated`).
  - Migration 000005 (transactional): `role_id` NOT NULL (`->change()`); `role` nullable, keeping its column comment `enum:App\Platform\Authorization\Role::staff` that `SchemaInspector` reads (**check at build** that `->change()` keeps or restates the comment; `SchemaConventionsTest` fails if not); `unique(['school_id', 'staff_id', 'role_id'])`.
  - `StaffRole`: fillable `staff_id`, `role_id`, `role`; `schoolRole(): BelongsTo<SchoolRole, $this>`; a `saving` hook sets `role` to the role's `built_in` (null for a custom role), so the legacy column never disagrees.
  - `StaffRoleFactory::definition()`: `'role_id' => fn (array $attributes): string => app(SchoolRoles::class)->builtIn(self::roleOf($attributes['role'] ?? Role::Facilitator))->id`, so `->create(['staff_id' => ..., 'role' => Role::Accountant])` keeps working; state `forRole(SchoolRole $role)`.
  - `SaveStaff` `roles`: a list whose items are each a `school_roles` id, a built-in `Role`, or a built-in key; resolved to `list<SchoolRole>` of the current school (RLS hides another school's id, which is refused as `roles|people.staff.role_invalid`); synced by `role_id`, one model delete or create per change (audited as today). The last-admin check runs when the list lacks the built-in school admin.
  - **No self-escalation (controller's ruling R11):** `SaveStaff` refuses to give or take a role unless the acting person holds `school.roles.manage` or holds every permission that role grants (after Task 4's derived rules), as `roles|people.staff.role_beyond_own`. So whoever only manages staff cannot hand anyone (themselves included) the school admin role or any role stronger than their own. Owner bootstrap paths with no acting staff person (`CreateFirstAdmin`, seeders) are exempt. Task 6 makes the check read the school's roles; until then it reads the built-in grants.
  - `LastSchoolAdmin`: locks and counts `staff_roles` rows whose `role_id` is the built-in school admin's (same lock order and READ COMMITTED reasoning as today).
  - `StaffRoles::rolesFor()` (unchanged contract this task): the built-in `Role` of each held row (custom rows, none yet, are skipped). Task 6 replaces it.

- [ ] **Step 1: Write the failing tests** (in `StaffActionsTest.php`)

```php
it('saves roles given as school role ids, built-in roles or built-in keys, all to the same rows');
it('gives a staff member a custom role of their own school');                   // role_id = custom id, role null
it('refuses a role id of another school as role_invalid and writes nothing');
it('keeps the legacy role column in step: the built-in key for a built-in role, null for a custom one');
it('still refuses removing the school admin role from the last active admin, also when it was renamed');
it('lets the first admin of a new school hold the built-in school admin role');
it('refuses a staff manager without roles.manage giving the school admin role, to themselves or anyone, and writes nothing');
it('refuses giving a role that grants a permission the acting person lacks; allows one within their own permissions');
it('lets a roles manager give any role');
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/People/StaffActionsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Then prove the backfill on a copy of the dev data, before the dev database:
  1. Before migrating the dev database for this task, `pg_dump` `sms` (it has Tasks 1 and 2 applied, `staff_roles` in its old shape); `bin/dryrun-db.sh sms_dryrun_roles`; restore the dump into it as `sms_owner`.
  2. Migrate it the way the script prints: `APP_ENV=dryrun php artisan migrate --database=pgsql_owner --force`, with the dry-run environment pointing at `sms_dryrun_roles`.
  3. Per school (`CurrentSchool::run` in tinker): `StaffRole::whereNull('role_id')->count() === 0`, and every row's `schoolRole->built_in === role`; the dev data's staff still sign in with the same permissions (spot check one admin, one accountant with `app(SchoolAccess::class)->resolve()`).
  4. `bin/dryrun-db.sh sms_dryrun_roles --drop`. Then migrate the dev database.
- [ ] **Step 4: Run** the light gates. Expected: PASS (`LivewireTenancyTest` still reads `role`, kept in step).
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
  - `SyncRolePermissions::syncCurrentSchool(): list<array{role: string, permission: string}>`: seeds missing built-ins first (`BuiltInRoles::seed()`); then for each built-in role and each permission `PermissionRegistry::map()` grants it, creates a `granted = true` row only where no row exists for that role and permission (a `false` row is the school's decision and is left alone); then re-applies `RoleRules::normalise()` to every role whose grants changed (so a derived permission follows). Writes through the models, so each new row is audited, and records one `platform.school_role.permissions_synced` event per school that changed (`after: ['granted' => [...]]`). Custom roles gain nothing.
  - `SyncRolePermissions::syncEverySchool(): int` (schools changed): every school, active or not, each in `CurrentSchool::run` + `DB::transaction`.
  - `php artisan roles:sync` (`SyncRolesCommand`, `Platform\Authorization\Console`): runs `syncEverySchool()`, prints the count (`console.roles_synced`).
  - `SyncRolesAfterMigrating`: listens to `Illuminate\Database\Events\MigrationsEnded` and `NoPendingMigrations` (the migrator fires the second, not the first, when nothing is pending, so a deploy that adds a permission with no migration still syncs); when `$event->method === 'up'` and the `school_role_permissions` table exists, runs `syncEverySchool()`. This is the deploy step and the "migration that adds the module" step: a module's new permission and `roleGrants` reach every school when its migrations run.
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
it('gives a custom role nothing');
it('is idempotent: a second run changes nothing and records no event');
it('re-derives approvals.view when the synced permission is an approval queue\'s');
it('runs after migrations go up, also when none were pending, and not after a rollback'); // MigrationsEnded('up'), NoPendingMigrations('up'), MigrationsEnded('down')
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
  - `SchoolRoles::grantsOf(list<string> $roleIds): array{builtIns: list<Role>, permissions: list<string>}`: one query (`school_role_permissions` joined to `school_roles`, `granted = true`); `builtIns` in `Role` case order, `permissions` sorted, unique.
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
        ActsInSchool::none();
    }
})->with(['create', 'migration']);
it('leaves parent, student and support exactly as the registry grants them');   // same walk for Role::Parent, Student, Support
it('gives a person holding two built-in roles the union of both');

// AccessLookupTest.php
it('looks up a person\'s permissions in a fixed number of queries, however many roles they hold'); // DB::listen count for 1 role === for 4 roles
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
- [ ] **Step 5: Commit** `feat(platform): permission checks read the school's roles once per request; custom-role holders are staff`.

---

### Task 7: Saving and deleting a role

**Decides permissions** (writes them; lock-out; delete): per-task review.

**Files:**
- Create: `backend/app/Platform/Authorization/Actions/{SaveSchoolRole,DeleteSchoolRole}.php`, `Authorization/Contracts/RoleHolders.php`, `backend/app/Modules/People/Authorization/RoleHolders.php`
- Modify: `backend/app/Modules/People/PeopleServiceProvider.php` (bind), `backend/lang/en.json`
- Test: `backend/tests/Platform/Authorization/SaveSchoolRoleTest.php`

**Interfaces:**
- Consumes: Task 4 `RoleRules`; Task 1 models.
- Produces:
  - `RoleHolders` (Platform contract, People binding): `activeCounts(): array<string, int>` (role id => non-archived staff holding it), `isHeld(string $roleId): bool` (any `staff_roles` row, archived staff included).
  - `SaveSchoolRole::handle(array $data, ?SchoolRole $role = null): SchoolRole`. `AccessContext::require(PermissionRegistry::ROLES_MANAGE)`. Keys: `name` (required, trimmed, at most 60 characters, unique in the school ignoring case: `name|settings.roles.name_taken`, also when the unique index wins a race), `description` (optional, at most 200), `permissions` (`list<string>`; a key not in `RoleRules::offered($role)` is refused as `permissions|settings.roles.permission_invalid`, before anything is written). In one transaction: saves the role (a new one is custom, `built_in` null); stores `RoleRules::normalise()` of the ticks: a newly granted key gets a row or its `false` row set `true`; a key no longer granted has its row set `false` (never deleted, so the decision is kept for the sync); records `platform.school_role.permissions_changed` with `after: ['added' => [...], 'removed' => [...]]` when either is non-empty. Name and description changes are audited by the model (`platform.school_role.created`/`.updated`).
  - `DeleteSchoolRole::handle(SchoolRole $role): void`. `ROLES_MANAGE`. Refuses a built-in role (`role|settings.roles.delete_built_in`) and a held one (`role|settings.roles.delete_held`, archived holders included). Deletes its permission rows then the role through the models (each audited; the role's `deleted` event is the delete record). A `staff_roles` row added by a racing request makes the FK refuse; that is caught and answered as `delete_held`.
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

Screens only: covered by the whole-phase review. May run beside Task 9 in its own worktree (no shared files but `lang/en.json`: merge by hand).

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
  - `RoleForm`: `#[Locked] public ?string $recordId`, `public string $name`, `public string $description`, `/** @var list<string> */ public array $permissions` (bound live). Mount and save `requirePermission(ROLES_MANAGE)`. Renders one checkbox group per `RoleRules::offered()` group (legend `settings.roles.group.<key>`), each option labelled by its `permission.*` key (`permission.fees.approve_all` for the tied set), and `RoleRules::locked()` options checked and disabled with the hint `settings.roles.locked_hint`. Mount turns stored grants back into ticks with `RoleRules::ticksOf($role)` (granted keys that are offered; a `together` set as its first key when all of it is held), so an unchanged save sends nothing the Action refuses. Below, when `RoleRules::moneyPairsHeld(RoleRules::normalise($role, $permissions))` is not empty (normalised, so a tied tick counts for every permission it stands for), a warning panel (`settings.roles.money_warning_title`) listing each pair as `settings.roles.money_warning_pair` with both labels. Saving is allowed. Saved message `settings.roles.saved`.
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
```

- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Settings/RolesScreenTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the light gates and `npm run build`. Expected: PASS (`RouteAuthorisationTest`, `ScreenPermissionsTest`, `LivewireNamesTest`, `KitTablesTest` walk the new screens).
- [ ] **Step 5: Commit** `feat(settings): Roles screen: list with holders, grouped ticks, locked school admin ticks, money warning`.

---

### Task 9: Staff screens choose from the school's roles

Screens only: covered by the whole-phase review (the rules are `SaveStaff`'s, Task 3).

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
- Modify: `docs/ARCHITECTURE.md` (§5: roles are per-school data; the defaults, the sync, the rules), `docs/HANDOFF.md` (state and the dev database steps), `docs/PRD.md` (§2 and §12: custom roles now, not later; the file has uncommitted owner edits, so change only those lines), this plan's ledger.

- [ ] **Step 1: Simplify** the whole phase's diff once (`/simplify`), then the light gates.
- [ ] **Step 2: Full gates:** `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`; the seed sweeps (`php artisan db:seed` paths as `DemoSeedTest` and `DevSetupSeeder` use them, on `sms_test`); mutation testing over `Platform/Authorization` (`composer mutate`, adding the namespace to `MutationScope::NAMESPACES` if it is not walked). Expected: PASS, no surviving mutant in `RoleRules`, `SchoolAccess`, `AccessContext::can`, `SyncRolePermissions`.
- [ ] **Step 3: Dev database:** `php artisan migrate --database=pgsql_owner` is already applied (Tasks 1 to 3); run `php artisan roles:sync` and check it reports 0 schools changed.
- [ ] **Step 4: Docs** as listed, plain words, no em dashes.
- [ ] **Step 5: Whole-phase review by Fable**, then one fix wave. Commit `docs: school roles in the architecture, handoff and PRD`.

---

## Ledger

### Rulings made while writing this plan, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| R1 | `staff_roles.role` is kept, nullable, in step for built-in rows; nothing is dropped (dev database is additive only). | A redundant column until a go-live cleanup drops it; nothing reads it in `app/`. |
| R2 | Seeding and the sync write without a person; seeding writes no audit rows (the defaults), the sync writes one event per school changed. | If the owner wants every seeded row audited: one more audit insert per school created. |
| R3 | `actor_role` is `staff` for a person holding only custom roles. | Audit readers see a generic value; the custom role's name is not recorded (it can change). |
| R4 | `school.roles.manage` is the built-in school admin's only and cannot be given to another role; support does not hold it. | A school that wants a second role managing roles must make that person a school admin. The gap that a staff manager could make someone school admin is closed by R11. |
| R11 | (controller) A person may give or take a role only when they manage roles or hold every permission that role grants (no self-escalation). Enforced in `SaveStaff`, Task 3. | A staff manager cannot assign a stronger role; the school admin does it. |
| R5 | The school admin role always keeps `people.staff.view` as well as `people.staff.manage` and `school.roles.manage`. | One more locked tick than the design names. |
| R6 | `approvals.view` and `fees.reminder.schedule` are derived, not ticked; the four Fees approve permissions are one tick; `platform.files.download` is on every staff role. | A school cannot give, say, refund approval without concession approval; today's screens could not serve that anyway. |
| R7 | Money pairs: the seven approval pairs, the four after-the-day void pairs, and the money settings held with journal posting or bill entry (switching journal approval off, moving the bill limit). Month close and reopen is not listed: it is not a maker and approver pair. | A warning the owner may find too eager, or a missing one for close and reopen. |
| R8 | Reopening a year, re-admitting, editing closed sections, health and partnership views (O11, O14, O18, O21) are tickable on any role; only support is kept from them, as before. | A school could hand those to a role the owner meant to keep them from. |
| R9 | The list counts active holders; delete is refused while any holder, archived included, remains. | An archived holder must have the role taken off (restore, edit, archive) before the role can go. |
| R10 | `SaveStaff` takes a role id, a built-in `Role` or its key. | Two input shapes to keep; the screen sends ids only. |

### Minors list (filled during the build)

### Paused / resumed (filled during the build)

---

## Self-review notes

- Spec coverage: data model (T1, T3), seeding for existing and new schools (T2), permission checks and the equivalence test (T6), new permissions later with the school's decision (T5), screen with holder counts, grouped plain-language ticks and locked ticks (T8), delete only unheld custom roles (T7, T8), lock-out and last admin (T3, T4, T7), money warning with pairs from the code's approval rules (T4, T8), staff form from the school's roles (T9), audit (T7, T5, T3), RLS isolation as `sms_app` (T1, T3), per-request lookup with no query per gate check (T6).
- Non-goals respected: parent, student and support stay registry-fixed; no cross-school roles; no owner screen; no per-person permissions; the mobile app reads the same permissions.
