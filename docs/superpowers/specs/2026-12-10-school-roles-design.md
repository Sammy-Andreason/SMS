# School roles: create, edit and grant permissions (design)

**Date:** 2026-12-10. **Status:** approved by the owner in conversation ("approved, go ahead").

## Intent

The owner wants each school to create its own staff roles, choose what each role can do, and edit the existing roles. The first use is a "Website editor" role for the coming website module, so staff other than the principal and school admin can post news, events and photos. This brings forward "custom, school-defined roles", which the PRD lists as later (PRD §2 and §12); ARCHITECTURE §5 already planned for it ("custom roles later become data, not a rewrite").

## Goals

- A school admin can add a role, rename it, describe it, and tick its permissions, grouped by area in plain words.
- The five current staff roles (school admin, principal, accountant, facilitator, librarian) become editable records that start with exactly the permissions they have today.
- Staff are given roles on the staff form as now, choosing from the school's roles.
- A change takes effect on the next request and is audited.

## Non-goals

- Parent, student and support access stay fixed. They come from guardian and student records and the owner's support grant, not from staff roles.
- No roles shared across schools, and no system-owner screen for roles.
- No per-person permissions outside a role.
- No change to how the mobile app decides what to show beyond the permissions it already reads.

## Anti-goals (a failure even if it works)

- Anyone can lock the school out of managing roles or staff.
- A role change quietly weakens the money controls with no sign. The maker-is-never-the-approver rule (journals, bills, budgets and other approvals) stays enforced in code whatever the roles say.
- One school's roles affect another school.
- A permission check that used to pass for a built-in role fails after the switch, or the reverse.

## Constraints

- Postgres with per-school RLS (`tenant()`/`tenantForeign()`); the new tables are school-scoped. Laravel 13, Livewire 4, the in-house UI kit, PHPStan max, Pest, tests first. No em dashes in user text; the product says "facilitator".
- Today: `App\Platform\Authorization\Role` is an enum; `PermissionRegistry` builds role-to-permission maps from each module manifest's `roleGrants`; `staff_roles.role` has a CHECK built from `Role::staff()`; `StaffRoleSource` gives a person's roles per request; `LastSchoolAdmin` keeps at least one school admin. Only `Role::SchoolAdmin` is checked by name in code (the last-admin guard, `SaveStaff`, the staff form, `CreateFirstAdmin`).
- Dev database: additive migrations only. Existing staff role rows must keep working through the migration with no gap.

## Approach

Considered:
1. **Roles as per-school records, seeded from today's roles (chosen).** Meets "edit existing roles"; each school independent; the manifests' `roleGrants` become the defaults.
2. Keep the five roles in code and add custom roles on top as data. Rejected: the existing roles could not be edited.
3. Roles defined once for all schools. Rejected: one school's change would hit every school, and there is one school now.

## Design (as approved)

- **Data.** A school-scoped `roles` table (name, description, a `built_in` key for the five seeded roles, null for custom roles) and a `role_permissions` table (role, permission key). Staff hold roles through `staff_roles`, which points at a `roles` row instead of the enum value. Each school gets the five built-in roles seeded with the permissions the manifests grant today; this runs for existing schools in the migration and for every new school at creation.
- **Permission checks.** Code keeps checking permissions only. A person's permissions in a school come from the roles they hold there (database), plus parent, student and support access as today (fixed). The gate result for every built-in role and permission must equal today's map: a test compares the seeded data against `PermissionRegistry`'s map for every role and permission.
- **New permissions later.** When a module adds a permission (for example `website.manage`), its manifest `roleGrants` still says which built-in roles get it by default. A sync step (run on deploy and in the migration that adds the module) grants it to those built-in roles in every school, and only if the school has not already decided about that permission for that role (record the decision so a school that removed it does not get it back). Custom roles get nothing until ticked.
- **Screen.** Settings, Roles (school admin only, a new permission `school.roles.manage` held by the school admin role and kept there): a list of roles with how many people hold each; a form with name, description and the permission ticks grouped by module area, using the existing `permission.*` labels in plain words. Built-in roles can be renamed and edited, not deleted; a custom role can be deleted once nobody holds it.
- **No lock-out.** The school admin role always keeps `school.roles.manage` and the staff management permission; those ticks are shown checked and locked. The existing rule that the school keeps at least one school admin stays.
- **Money warning.** When a role holds both sides of a money control (for example entering and approving bills, posting and approving journals, entering and approving budgets, entering and approving fee concessions or write-offs), the form shows a plain warning naming each pair. Saving is still allowed.
- **Staff form.** The role choices come from the school's roles.
- **Audit.** Creating, renaming, editing the permissions of, and deleting a role are audited with who, when, and the permissions added and removed.

## Left to the builder

- Table and column names, the exact migration path for `staff_roles` (keeping existing rows valid throughout), and how per-request permission lookups are cached.
- How the `Role` enum is kept or narrowed: it may stay for the built-in keys and for parent, student and support.
- The full list of money-control pairs for the warning, taken from the approval rules in the code.
- Where "Roles" sits in the Settings menu.
