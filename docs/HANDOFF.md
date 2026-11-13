# Handoff: continue Stage 1 at Task 10

**Written:** 2026-11-13, at the end of the session that built Tasks 1–9.
**Next session's job:** build **Task 10 (Academic structure)** of the Stage 1 plan, then keep going task by task as the owner directs. Ask the owner how far to go before starting; last time the instruction was "go till task 9".

## 0. Before anything else

1. **Work in `/Users/sam/Desktop/Sam/dev/SMS`.** The Laravel app is in `backend/`. Git is on `main`, local only. **Nothing has been pushed**, and the owner pushes when ready, so don't push.
2. **Check the tree is clean and green:**
   ```bash
   git status --short        # expect only ?? .playwright-mcp/
   git log --oneline -3
   cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test
   ```
   At handoff: **537 tests passing**, serial and parallel. PHPStan max: 0 errors. Pint: clean.
3. **Stuck process:** a leftover shell from an old subagent may still be alive (PIDs 92350/92352, a `cat > tests/GuardRails/SchemaConventionsTest.php` heredoc). If `ps -p 92350` shows it, ask the owner to run `! kill 92352 92350`. If that test file ever shows as modified, restore it: `git restore backend/tests/GuardRails/SchemaConventionsTest.php`.
4. **Two open items for the owner.** Raise these at the start; neither blocks Task 10's code.
   - **CI has never run.** It needs one push and one green run on Postgres 17 *and* latest (18). Two guard-rail checks read text that Postgres prints: SchemaInspector check 1 (now normalised) and check 7 (parses `pg_get_constraintdef`). Watch the first `latest` run.
   - **Inactive-school sign-in residual (O1).** A contact known only at inactive schools gets no code, but a *previously verified* identifier still does. The cause is that `SignIn::isKnown` short-circuits, and platform owners rely on that. The reviewer's proposed fix is in `.superpowers/sdd/2026-11-08-stage-1-foundation/final-rereview-report.md` (search "O1 residual"): a verified identifier counts only for a platform owner or a user with an active-school binding. Ask the owner yes/no, and if yes, build it as a small TDD change.

## 1. Read these, in this order

| File | Why |
|------|-----|
| `docs/superpowers/plans/2026-11-08-stage-1-foundation.md` | **The plan.** Tasks 1–9 are ticked; Task 10 is next. Task 11 carries a note from Task 7, the co-guardian notice test. |
| `docs/ARCHITECTURE.md` | Binding spec; ARCHITECTURE wins over the plan. Note the amendments: §2.2 adds the `sms_definer` role (2026-11-12); §3.12 and §11 record the owner decisions of 2026-11-13. |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/globals.md` | **Short summary of what exists in code** (classes, helpers, conventions) and the binding constraints. Give this to every implementer. |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/progress.md` | The ledger: every ruling, every deferred minor, and the carries. Its first line names the plan. Tasks 1–9 have `complete` lines. |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/final-fix-report.md` §7 | Carries for Task 12 and later. |
| `docs/PRD.md`, `docs/ROADMAP.md` | Product scope and stage dates. The roadmap's Stage 1 now has a Progress block. |

`.superpowers/` is git-ignored scratch, so it isn't in commits. Don't delete it; it holds the ledger for Tasks 10–21.

## 2. Decisions already made (don't re-ask)

- **Execution method:** subagent-driven (`superpowers:subagent-driven-development`):
  - one implementer per task, then a task review, then fix rounds, then a scoped re-review;
  - the workspace scripts live in that skill's `scripts/` (`task-brief`, `review-package`);
  - opus implementers and reviewers for security-heavy tasks, sonnet for the rest;
  - write each task's controller rulings into the dispatch, and ledger them.
- **Owner's extra rule:** after a batch of tasks, have **Claude Fable** (`model: fable`) do a whole-branch review and then fix all its findings.
- **PHPStan/Larastan at max level** over `app`, `tests` and `bin`, with no baseline.
- **Every task ends with all four commands green:** `composer test`, `composer test -- --parallel`, `composer analyse`, `vendor/bin/pint --test`.
- **Commit trailers, exactly:**
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: <the session link from that session's system reminder>
  ```
  Sonnet and Fable subagents have twice written their own model's line instead. Check each commit and fix the message with a message-only rewrite, since the commits are local and unpushed.
- **Owner decisions, 2026-11-13:**
  - no code to contacts known only at inactive schools;
  - a first-ever sign-in emails the other contact on the bound record;
  - **tokens never expire**;
  - per-identifier send exhaustion is accepted for Stage 1;
  - `backend/AGENTS.md` and `backend/CLAUDE.md` are now project rules; **don't install Laravel Boost**.
- **Locked from earlier:**
  - Postgres 17 stays locally for now;
  - "facilitator", never "teacher", including in code (an arch test bans it);
  - no Filament;
  - latest packages, unpinned;
  - the dev DB `sms` is additive migrations only (`php artisan migrate --database=pgsql_owner`), never fresh or wipe.

## 3. What the code gives Task 10+ (details in globals.md)

- **Tenant tables:**
  - `Schema::create` with `$table->tenant()`;
  - FKs via `$table->tenantForeign()`;
  - enums via `$table->enum_check()`;
  - People contacts via `$table->contacts()`.
- **Models:**
  - `BelongsToSchool`;
  - `#[Classified(DataClass::…)]`;
  - a factory;
  - `Auditable` if Master or Config;
  - a morph alias registered in the module's provider.
- **Guard rails that pick up new code automatically:** SchemaInspector, model isolation, route isolation and authorisation, architecture rules, audit coverage. **Migrations are discovered from the modules automatically now (I6);** no hand-edited path list.
- **Writes go through module Actions.** Module code may not write past the models, because writes must be audited (I7 arch rule). Contact or eligibility changes on People records reconcile logins via the `ReconcilesLogins` trait (I1).
- **Permissions:** declared in each `module.php` manifest. Routes use `->can('<permission>')`. API routes go under `/api/v1/schools/{school}` with the `school` middleware.

## 4. Carries into upcoming tasks

- **Task 11:**
  - add the real `NewDeviceTest` case "does not notify a co-guardian" (needs `guardian_students`);
  - student and guardian Actions must keep login reconciliation working (`login_enabled`, `status`, contacts).
- **Task 12 (web):**
  - add `SetSchoolTenant` to `RouteWalker::TENANT_MIDDLEWARE` and update the web-fixture canary;
  - add the "walker finds the known screens" floor;
  - put `user_id` into `Context` in the web middleware;
  - use class-based Livewire components only (an arch test bans single-file and multi-file components);
  - show each school's own record name, never `users.display_name`;
  - `ContactDirectory::schoolsFor` and the sign-in notices still read raw `school_logins`, so they can lag after an event-less write until the next reconcile.
- **Task 17:** the general API throttle (finding M14).
- **Stage 1A:** after-response work relies on PHP-FPM `fastcgi_finish_request` (request-code timing). Don't deploy behind `artisan serve` or a buffering proxy.

## 5. Still open (not needed for Task 10)

- **Stage 2:** fee rules (PRD §8a), the accountant's answers (PRD §8b; letter in `docs/questions-for-accountant.md`, maybe not sent), and who pays for SMS.
- **Stage 1A:** hosting provider, whether data must stay in Bhutan, the SMS provider, and when to upgrade local Postgres to 18.
- Whether Nazhoen Pelri School is the pilot (assumed).

## 6. Useful context

- The owner answers briefly, often mid-run, and may pause, resume or add scope. Update the PRD, roadmap and ARCHITECTURE when scope changes; docs come before code.
- The owner pushes to GitHub themselves, later.
- Prototype for Task 12's look: `cd prototype && python3 -m http.server 8765 --bind 127.0.0.1`.
