# School roles plan: verification before building

**Plan checked:** `docs/superpowers/plans/2026-12-10-school-roles.md`
**Against:** the design `docs/superpowers/specs/2026-12-10-school-roles-design.md`, the root and backend `CLAUDE.md`, and the code at HEAD `7ac5ab80`.
**How:** read-only. The files the plan names were opened and its claims checked against them. No test, migration or dump was run, so anything about run-time behaviour below is read from the code, not observed.

## Verdict

**Ready after the listed changes.** 1 Blocker, 9 Important, 12 Minor.

The architecture is sound and matches the code as built: the names, paths, macros, events and signatures the plan relies on are real, the migration path is additive with no gap, RLS holds on both new tables, and the built-in roles keep their permissions at every commit. The one Blocker is a privilege escalation that ruling R11 leaves open. The Important findings are things the builder would otherwise have to guess or would hit as failing gates.

---

## Blocker

### B1. R11 guards the role list only; a staff manager can still become the school admin (Task 3, ruling R11)

`people.staff.manage` becomes a free tick on any custom role (it is locked on only for the school admin). `SaveStaff` ends with `IdentityBinder::contactChanged`, which binds whoever has verified the record's new email or phone to that staff record (`app/Platform/Identity/IdentityBinder.php:78-108`). So a person whose custom role holds `people.staff.manage` can open the school admin's staff record, put their own verified phone or email on it, save with the roles untouched, and is bound to the admin's record on the spot. R11 does not fire, because no role was given or taken. The same person can archive every admin but the last (`ArchiveStaff` has no check of its own), then take over the last one this way. Today this is harmless only because the school admin and support are the sole holders of `people.staff.manage`.

`SaveStaff`, `ArchiveStaff` and `RestoreStaff` check no permission themselves (`$this->current->require()` only); the Livewire form does.

**Change (Task 3, and R11's row in the ledger):** state the rule as "a person may not change a staff record that is stronger than they are", not "may not give or take a role":

- In `SaveStaff`, when an access is bound for the signed-in user and it lacks `school.roles.manage`: refuse, as `roles|people.staff.role_beyond_own`, (a) giving or taking a role that grants a permission the actor lacks (as planned), and (b) any change to `email` or `phone`, of a staff member who holds a role that grants a permission the actor lacks. The roles judged are the ones the record holds now plus the ones asked for.
- The same test in `ArchiveStaff` and `RestoreStaff` (new error key `people.staff.beyond_own`), so a staff manager cannot archive or bring back an admin.
- Add both Actions to Task 3's file list.
- Tests to add to Task 3: "refuses a staff manager without roles.manage changing the email or phone of a school admin, and binds nobody"; "allows the same change on a staff member whose roles are within the actor's own"; "refuses the same person archiving or restoring a school admin"; "a roles manager may do all three".

See also I1 and I2, which finish the same rule.

---

## Important

### I1. R11 silently changes what support can do (Task 3, R11, R4, P12)

Support holds `people.staff.manage` (`app/Modules/People/module.php:38`) and not `school.roles.manage`, and lacks several permissions every built-in role but facilitator and librarian holds. Under R11 as written, support can no longer give the school admin, principal or accountant role. Today it can. The design says support access stays fixed, and the plan does not mention this.

**Change:** add a ruling R12 for the owner with both answers and choose one in the plan. Proposed: support is exempt from R11 and from B1's rule (it acts for the school admin, every support request is already audited, and a platform owner can create a school with any admin anyway). Add a test either way: "support can still give the school admin role" or "support is refused, in words".

### I2. R11's exemption for bootstrap paths is not defined (Task 3)

"Owner bootstrap paths with no acting staff person are exempt" leaves the condition to the builder. `SaveStaff` is called with no access bound by `CreateFirstAdmin` (owner area, no school middleware), `DevSetupSeeder`, and most of `StaffActionsTest`.

**Change:** write the condition: the rule applies when `AccessContext::current()` is not null; with none bound (console, seeder, the owner's `CreateSchool`) it is skipped, as the Action has no permission check today. Say in the plan that this fails open by design and that the staff form, the only web path, always has an access bound. Add a test: "with no access bound, any role may be given (first admin, seeders)".

### I3. Every school now has role rows, and four test cleanups delete the school directly (Task 2, P9)

The plan updates `ActsInSchool::purgeFacts` only. With `ON DELETE RESTRICT`, these will fail as soon as the `School::created` listener exists, because they delete a committed school without its roles:

- `tests/Support/RaceConnection.php:71` (`$school->delete()`, shared by every race test that uses it)
- `tests/Modules/People/StaffActionsTest.php:244` and `:325`
- `tests/Platform/Settings/SettingsTest.php:395`
- `tests/GuardRails/DefinerFunctionsTest.php:44` (owner connection, `schools` deleted by id), if those schools are made with events

**Change:** add one helper, `ActsInSchool::purgeRoles(School $school)` (owner connection, school set, deletes `staff_roles` where still present, `school_role_permissions`, `school_roles`), call it from `purgeFacts` and from each place above before the school is deleted, and list the five files in Task 2.

Also state the listener's rule for the builder: a school created inside a transaction while it is not the current school throws `SchoolSwitchInTransaction`. Nothing in `app/` does that (`CreateSchool` makes the school current first; `DevSetupSeeder:40` is outside a transaction). `tests/Platform/Database/ScrubbedFailureTest.php:21` creates a school inside `DB::transaction`, but its insert fails on the slug before the event fires, so it is unaffected.

### I4. Migration 000005 will drop the `role` column's comment; give the exact fix instead of "check at build" (Task 3)

This is certain, not a risk: Laravel's `PostgresGrammar::compileComment` writes `comment ... is NULL` for any `->change()` that does not restate the comment (`vendor/laravel/framework/.../PostgresGrammar.php:755-764`). `SchemaInspector` reads that comment, and `tests/Platform/Tenancy/EnumCheckTest.php:64-67` pins it for `staff_roles.role`.

**Change:** in 000005, after the `Schema::table` that runs `$table->text('role')->nullable()->change()`, add a second `Schema::table('staff_roles', fn (Blueprint $table) => $table->replaceEnumCheck('role', Role::class, 'staff'))`, which rebuilds the CHECK and writes the comment again. A separate call, so the comment is written after the change, whatever order the commands compile in. Say in Task 3 that `EnumCheckTest` must stay green untouched.

### I5. The equality of the dev database's roles with the registry is never checked in full (Tasks 2, 3 and 6)

Task 2 checks only that each school has five roles. Task 3 spot-checks one admin and one accountant. Task 6 is the commit where every gate starts reading those rows, and the Pest equivalence test proves fresh schools only (P10 says so).

**Change:** add to Task 2 step 3, and again as a new step in Task 6 before the commit, a full check on the dev database (tinker, owner connection, each school in `CurrentSchool::run`): for every school and every `Role::staff()`, `SchoolRoles::builtIn($role)->grantedKeys() === PermissionRegistry::map()[$role->value]`, and no `granted = false` row exists. For Task 6 also: every non-archived staff member's resolved permission set equals the union of the registry's grants for their `role` values. Record the result in the ledger. If a school's rows differ at Task 6 (a permission added between the two tasks), run `roles:sync` and check again.

### I6. The equivalence test proves the gates but not the rest of the access (Task 6)

`RoleEquivalenceTest` compares `Gate::allows` with the registry for each role and permission, which is the right core. It does not pin what else code reads from the access, and those are the lines Task 6 rewrites: `roles` (`AuditWriter` takes `roles[0]`; `Shell` asks `has(Role::Support)`), `staffId`, `isStaff()`, `hasAnyRole()`, `isSupportOnly()`.

**Change:** in the same loop, assert for each built-in role `$access->roles === [$role]`, `staffId` is the staff record's id, `isStaff()` and `hasAnyRole()` are true and `isSupportOnly()` is false; for parent and student that `isStaff()` is false and `hasAnyRole()` true; for a user with a staff role and a parent role in one school that `roles` is both in `Role` case order and the permissions are the union. Add one negative case: a permission key that no manifest declares, stored as granted on a role, opens no gate and breaks no resolve.

### I7. The staff save that loses the race to a role delete is not handled or tested (Tasks 3 and 7, Review Focus 3)

Task 7 covers the delete that loses. The other order is the likelier raw error: `DeleteSchoolRole` holds the role row, `SaveStaff` inserts a `staff_roles` row for that role, waits on the foreign key, and gets a foreign key violation when the delete commits. `SaveStaff` catches only `UniqueConstraintViolationException` on `staff_no` today.

**Change:** in `SaveStaff::handle`, catch the foreign key violation on `role_id` (use `App\Platform\Database\Violation` as `CreateSchool` does) and answer `roles|people.staff.role_invalid`. Add to Task 7 the test "answers a staff save that loses the race to a role delete as role_invalid, with no staff_roles row left", and add `SaveStaff.php` to Task 7's files.

### I8. Tasks 8 and 9 may not run side by side (Tasks 8 and 9, root CLAUDE.md rule 5)

Rule 5 allows two builders only when their tasks share no files. The plan itself says both edit `lang/en.json` ("merge by hand"), and both may touch `tests/GuardRails/ScreenPermissionsTest.php`.

**Change:** run them one after the other, Task 9 first (it is the smaller, and it is what lets a custom role be given to anyone). Or move every `lang/en.json` key of both tasks into Task 7 so the two share nothing; then say so in both tasks.

### I9. Task 10 would commit the owner's uncommitted PRD edits (Task 10)

`docs/PRD.md` is modified and uncommitted in the working tree. Changing "only those lines" does not help: `git add docs/PRD.md` stages the owner's edits with them, and interactive staging is not available to the builder.

**Change:** Task 10 edits `ARCHITECTURE.md` and `HANDOFF.md` and commits those. For the PRD, write the two changed passages (section 2 and section 12) into the ledger as proposed text and leave `docs/PRD.md` untouched for the owner, or ask the owner to commit their PRD edits first.

---

## Minor

### M1. Migration names sort into the middle of history (Tasks 1 to 3)

The newest migration is `2027_01_04_000001_...`; about forty are dated after `2026_12_10`. On a fresh database the new five run before those, on the dev database after them. Nothing later touches `staff_roles`, so both orders work, but they differ. **Change:** name them `2027_01_05_000001` to `_000005` so the two orders agree.

### M2. "Starts after HEAD `4329a2ea`" is stale

HEAD is `7ac5ab80` (two docs commits later, plans only). **Change:** update the line.

### M3. The sync should not write during `migrate --pretend` (Task 5)

`MigrationsEnded` carries the options. **Change:** `SyncRolesAfterMigrating` returns early when `($event->options['pretend'] ?? false)` is true; add the case to the listener test.

### M4. The sync re-applies the rules only to roles whose grants changed (Task 5)

A later release that adds a key to `adminKeeps`, or a new derived rule, would not reach a school whose admin role the sync did not otherwise touch. **Change:** the sync re-applies the locked, every-staff-role and derived keys to every role of the school (built-in and custom) on each run, never removing a tick; "custom roles gain nothing" then reads "custom roles gain no tick". Add a test: a locked key stored `false` on the school admin role is `true` after a sync.

### M5. A tied set is one decision for the sync (Tasks 4 and 5)

If a fifth permission joins the Fees approve set after a school unticked the set, the sync would grant the new key alone (it has no row) and `normalise` would then drop it, with nothing saying what is stored. **Change:** state that for a `together` set the sync looks at the set's first permission: a `false` row there means the school decided for the whole set, and new members are stored `false`.

### M6. Role names are unique "ignoring case" in the Action but not in the index (Tasks 1 and 7)

`unique(['school_id', 'name'])` is case-sensitive, so "also when the unique index wins a race" does not hold for "Editor" and "editor" saved together. **Change:** in the Platform migration, replace it with a unique index on `(school_id, lower(name))` (a Platform migration may use a raw statement), and catch that constraint in `SaveSchoolRole`.

### M7. Protect `built_in` in the database (Task 1)

The last-admin rule, the locked ticks and the delete refusal all hang on `school_roles.built_in`. **Change:** add `$table->immutableColumns(['built_in'])` (the macro exists) and keep `built_in` out of the model's fillable list; one test that an update of it is refused.

### M8. Two saves of one role at once (Task 7)

Two admins adding the same tick insert the same `(role_id, permission)` row; the loser gets a raw unique violation. **Change:** `SaveSchoolRole` locks the role row (`lockForUpdate`) first inside its transaction; `DeleteSchoolRole` the same.

### M9. `grantsOf` should start from the roles (Task 6)

Joined from `school_role_permissions`, a built-in role with no granted row would vanish from `builtIns`. It cannot happen while `platform.files.download` is on every role, but the lookup should not depend on that. **Change:** select from `school_roles` left join `school_role_permissions` (granted), still one query. Also pin the absolute cost in `AccessLookupTest`: the resolve of a one-role staff user runs exactly one query more than before Task 6.

### M10. The void pairs have no guard rail (Task 4, P7)

`MoneyControlsTest` derives the approver side from `ApprovalRule` only. The void pairs come from the five callers of `SameDayRule::permission()` (checked: `VoidPayment`, `VoidTransfer`, `VoidBankAdjustment`, `VoidBillPayment`, `VoidPettyCashVoucher`; four distinct pairs, all as the plan lists them). **Change:** add a source scan (`SourceFile`) that every `sameDay->permission(` call's two permission constants are a declared pair, so a new void cannot ship without one.

### M11. Mutation scope (Task 10)

`MutationScope::NAMESPACES` lists money namespaces only, and a guard compares it with the money directories. **Change:** say exactly: add `'App\Platform\Authorization'` to `NAMESPACES`, and confirm the unlisted-directories check still passes; if the whole namespace is too slow, run `composer mutate` with a path for the four named classes and record the choice in the ledger.

### M12. Small things the builder would otherwise guess

- **People migration 000004 needs a loop over every school** and People may not query across schools itself. Name it: a public `Platform\Tenancy` helper (for example `EverySchool::each(callable)`, active or not, each in `CurrentSchool::run` and a transaction) used by `BuiltInRoles::seedEverySchool`, `SyncRolePermissions::syncEverySchool` and migration 000004.
- **Dry run (Task 3):** the environment file is `.env.dryrun`, copied from `.env.dryrun.example`; say so.
- **`CurrentSchool::observeForTests`** hears every school the seeding listener switches to, so the money tests' after-each `ledger:verify` will now also run for schools a test only created. Expect it; if it slows the suite, have `BuiltInRoles::seedFor` restore without notifying.
- **Roles screen group labels:** add a guard that every module declaring a permission has a `settings.roles.group.<key>` label, so the website module cannot ship an unlabelled group.
- **Between Tasks 7 and 9** the staff form still sends built-in keys and `SaveStaff` syncs exactly, so saving a staff member would take a custom role off them. Nobody can hold one before Task 9 except in tests; running Task 9 before Task 8 (I8) closes it.
- **Permissions of a module that is switched off** are offered on the form. That is the simple reading of the design; say it in Task 8 so it is a choice, not an accident.

---

## What was checked and holds

- **Names and signatures are real.** `tenant()`, `tenantForeign($column, $parent, bool $nullable)`, `enum_check(...)->nullable()` (used the same way by Ledger's `party_kind`), `immutableColumns`, `replaceEnumCheck`; `CurrentSchool::run` and its refusal inside a transaction; `Transactions::inTransaction`; `Auditable`; `ModuleManifest::fromArray` and `settingsOf`; `ApprovalQueues`; `SettingsPages::PAGES`; `Fixtures::bindManifests`; `bin/dryrun-db.sh`; `MigrationsEnded` and `NoPendingMigrations` both carry `method` and are fired by the migrator as P8 says.
- **Migrations as the owner.** `migrate --database=pgsql_owner` makes the owner connection the default for the whole run, the two events included, so `CurrentSchool` sets the school on the right session and the models write through it. The data migrations are idempotent and run outside a transaction, as P1 needs. There is no earlier data migration of this kind in the repository; these are the first.
- **`CreateSchool`** builds the school with its id, makes it current, then saves inside the transaction, so the listener seeds directly and the roles exist before `FirstAdminCreator` runs, as Task 2 says.
- **No gap for existing staff.** `role_id` is added nullable, backfilled, then required; `role` stays and is kept in step; `Staff\Form` and `Staff\Index` read `role` through `contains('role', ...)` and `where('role', ...)`, which type-check with a nullable `role`, so Task 3's gates do not depend on Task 9.
- **Defaults unchanged by the rules (P4, R6).** Checked against the manifests: every staff holder of `fees.reminder.manage` or `settings.money.manage` holds `fees.reminder.schedule`; only the principal holds the four Fees approve permissions and `approvals.view`; every staff role holds `platform.files.download`; no staff role holds `app.children.view` or `app.student.self`. No built-in role holds both sides of any listed money pair, so no default role shows the warning.
- **Money pairs (P7, R7).** Each maker matches the permission its submit, propose, request or cancel Action requires; each approver matches the model's `ApprovalRule`.
- **Nothing else reads roles by name.** Outside `Authorization`, the only role reads in `app/` are `Shell` (support), `AuditWriter`, `AuditSupportRequests`, `StaffSchools`, the two middlewares and the People files the plan already lists. No code asks the registry "which roles hold P". `audit_events.actor_role` is plain nullable text with no CHECK, so `staff` fits (R3).
- **RLS and other schools.** Both tables are tenant tables with composite foreign keys; `{role}` binds inside the school; `SaveStaff` resolves role ids under RLS; every cross-school loop sets one school at a time.
- **Lock-out.** The built-in school admin role cannot be deleted, always keeps `school.roles.manage`, `people.staff.view` and `people.staff.manage` (enforced in the Action through `normalise`, not only on the screen), and the last-admin rule moves to `role_id` with the same locking. With B1 fixed, no path found that leaves a school without someone who can manage roles and staff.
- **Per-request cost.** One extra query per request; every gate check is an in-memory lookup; nothing is cached across requests, so a change shows on the next request, Livewire updates included.
- **Design coverage.** Every part of the design maps to a task, as the plan's self-review says. Nothing in the design is missing from the plan.

---

## The plan's notes, P1 to P12

| # | Judgment |
|---|----------|
| P1 | Sound. Verified against the migrator. Add the named every-school helper (M12). |
| P2 | Sound. `actor_role` has no CHECK. Pin the rest of the access in the equivalence test (I6). |
| P3 | Sound. |
| P4 | Sound. Verified against today's grants and the two guard rails. Settle the tied set for the sync (M5). |
| P5 | Sound. `app.sections.view` (School, the facilitator's) stays a tick, rightly: it is a staff permission. |
| P6 | Sound. Keeping `people.staff.view` as well is right. |
| P7 | Sound. Add the void side to the guard rail (M10). |
| P8 | Sound. Events verified. Skip on `--pretend` (M3). |
| P9 | Sound in its approach; incomplete on cleanup (I3). |
| P10 | Sound. Make the dev database check complete, not a spot check (I5). |
| P11 | Sound. |
| P12 | The owner's call. Add `platform.support.manage` to the list put to the owner: it is the school admin's alone today and becomes tickable. |

## The plan's rulings, R1 to R11

| # | Judgment |
|---|----------|
| R1 | Sound. "Nothing reads it in `app/`" is true only after Task 9; until then `Staff\Form` and `Staff\Index` do. |
| R2 | Sound. |
| R3 | Sound. |
| R4 | Sound, given R11 is completed (B1). |
| R5 | Sound. |
| R6 | Sound. Verified to change no default. |
| R7 | Sound. No built-in role triggers the warning by default. Close and reopen left out is reasonable; keep it in front of the owner. |
| R8 | The owner's call. Say in the ledger that `people.staff.manage` is the one tick that is dangerous without B1, and add `platform.support.manage` (see P12). |
| R9 | Sound. The cost (restore, edit, archive to free a role) is real; the refusal text already says what to do. |
| R10 | Sound. |
| R11 | Right direction, incomplete: covers the role list only (B1), changes support without saying so (I1), exemption undefined (I2). |
