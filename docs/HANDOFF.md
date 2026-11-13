# Handoff: continue Stage 1 at Task 12

**Written:** 2026-11-13 (evening), at the end of the session that built O1 and Tasks 10–11.
**Next session's job:** build the owner-decisions task in §3, then **Task 12 (School web: UI kit, shell, tenancy and OTP sign-in)**, then continue as the owner directs. Ask the owner how far to go before starting. This session's instruction was "Tasks 10–11".

## 0. Before anything else

1. **Work in `/Users/sam/Desktop/Sam/dev/SMS`.** The Laravel app is in `backend/`. Git is on `main`, local only. **Nothing has been pushed**, and the owner pushes when ready, so don't push.
2. **Check the tree is clean and green:**
   ```bash
   git status --short        # expect only ?? .playwright-mcp/
   git log --oneline -3
   cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test
   ```
   At handoff there are **628 tests passing**, serial and parallel. PHPStan max: 0 errors. Pint: clean. The dev DB `sms` has every migration run.
3. **CI fix needed before the first push (finding N1, Important; build it in the §3 task).** `.github/workflows/ci.yml` runs `composer install` before it creates `.env`. With no `APP_ENV`, Laravel assumes production, and `package:discover` boots `PeopleServiceProvider`, whose production CID-key check throws. So the first CI run would go red at install.
   - **Smallest fix:** set `APP_ENV: testing` and a dummy `CID_HMAC_KEY` in the job's `env`, before install.
   - The owner decided console commands do **not** skip the check (O16).
   - Do the fix as its own small reviewed commit, before Task 12 or as its first commit.
4. **CI has never run.** It needs one push and one green run on Postgres 17 *and* latest (18). Two guard-rail checks read text that Postgres prints, so watch the first run on `latest`.

## 1. Read these, in this order

| File | Why |
|------|-----|
| `docs/superpowers/plans/2026-11-08-stage-1-foundation.md` | **The plan.** Tasks 1–11 are ticked; Task 12 is next. |
| `docs/ARCHITECTURE.md` | Binding spec; ARCHITECTURE wins over the plan. Note §1.2 (modules may read core-module models), §3.6 (leaving, class correction) and §11 (owner decisions O1–O10). |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/globals.md` | Short summary of what exists in code, and the binding constraints. Give it to every implementer. It now covers Tasks 10–11. |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/progress.md` | The ledger: every ruling, every deferred minor, and the carries. Tasks 1–11 have `complete` lines. |
| `.superpowers/sdd/2026-11-08-stage-1-foundation/final-review-2-report.md`, `final-fix-2-report.md`, `final-rereview-2-report.md` | The O1 + Tasks 10–11 batch review, its fixes, and what is left open. |
| `docs/PRD.md`, `docs/ROADMAP.md` | Product scope and stage dates. The roadmap's Stage 1 Progress block is current. |

`.superpowers/` is git-ignored scratch, so it isn't in commits. Don't delete it; it holds the ledger for Tasks 12–21.

## 2. Decisions already made (don't re-ask)

- **Execution method:** subagent-driven (`superpowers:subagent-driven-development`):
  - one implementer per task, then a task review, fix rounds and a scoped re-review;
  - opus for security-heavy work, sonnet for the rest;
  - rulings go in the dispatch and in the ledger.
- **Owner's extra rule:** after a batch of tasks, **Claude Fable** (`model: fable`) does a whole-branch review, then a fixer fixes all its findings.
- **Every task ends with all four commands green**, with PHPStan at max level and no baseline.
- **Commit trailers, exactly:**
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: <the session link from that session's system reminder>
  ```
  Fable subagents write their own model's line, even when told not to: the fix wave of 2026-11-13 did it again. Check each commit, and fix it with a message-only rewrite (`git filter-branch --msg-filter` over the unpushed range; check the tree is identical). Also update the `Claude-Session` line in `globals.md` at the start of each session.
- **Owner decisions, 2026-11-13** (ARCHITECTURE §11):
  - **O1–O6:** no code for contacts known only at inactive schools, including previously verified identifiers (fixed this session); the first sign-in emails the other contact; tokens never expire; send exhaustion accepted; AGENTS.md and CLAUDE.md are project rules; don't install Laravel Boost.
  - **O7:** marking a student as left closes the current enrolment (status `left`, `left_on`) and ends the placement.
  - **O8:** one guardian per phone per school stays. The Task 14 screen must confirm before reusing a record (`SaveGuardian` exposes `wasRecentlyCreated`).
  - **O9:** class correction is allowed: the `ChangeClass` Action, same year, single placement only. A section's year and class, and an enrolment's student and year, are immutable, with DB triggers as the backstop.
  - **O10:** CID is free text: spaces stripped, at most 32 characters.
- **Locked from earlier:**
  - Postgres 17 locally;
  - "facilitator", never "teacher" (an arch test bans it);
  - no Filament;
  - latest packages, unpinned;
  - the dev DB `sms` is additive migrations only (`php artisan migrate --database=pgsql_owner`), never fresh or wipe.

## 3. First task next session: build the owner decisions of 2026-11-13 (evening)

The owner answered the open questions; they are in ARCHITECTURE §11 as O11–O16 and §3.4. Build them as **one small reviewed task, before Task 12**:
- **CI fix (N1, O16):** set `APP_ENV: testing` and a test `CID_HMAC_KEY` in the CI job env, before `composer install`. The CID-key check is **not** skipped for console commands.
- **Void, never delete (O12):**
  - add a `void` status to sections and enrolments;
  - a voided enrolment frees the one-enrolment-per-year rule (partial unique `WHERE status <> 'void'`), so the student can be enrolled again that year;
  - voided rows are hidden from lists and pickers;
  - no Action that a screen calls hard-deletes anything.
- **Leaver with a coming-year enrolment (O13):** leaving offers to close that enrolment (`left`) or void it.
- **Re-admission (O14):** a school admin re-admits a left student. The student becomes active again, the same year's enrolment returns to `active` (`left_on` cleared), and a new placement starts on the return date. Make it admin-only, with its own permission.
- **Reopen a closed year (O11):** school admin only, with its own permission. The year that replaced it goes back to `upcoming`. Define what happens if that year already has enrolments: refuse is the safe default; record it as a ruling.
- **O15:** `ChangeClass` into another section of the same class stays allowed; leaving dates are not limited. No code change, only tests if they're missing.

## 4. Carries into upcoming tasks

- **Task 12 (web):**
  - **the CI fix in §0.3, if not done already;**
  - add `SetSchoolTenant` to `RouteWalker::TENANT_MIDDLEWARE` and update the web-fixture canary;
  - add the "walker finds the known screens" floor;
  - put `user_id` into `Context` in the web middleware;
  - use class-based Livewire components only;
  - show each school's own record name, never `users.display_name`;
  - `ContactDirectory::schoolsFor` and the sign-in notices read raw `school_logins`;
  - the Http/Livewire import rule must allow core-module models, the same §1.2 ruling as for modules;
  - keep CID out of flashed input and Livewire state (`dontFlash` and similar; final-fix-2 M4).
- **Task 13 (setup and staff screens):**
  - the section facilitator picker offers only active staff (`SaveSection` accepts archived staff);
  - the year screen's reopen button (O11, admin only);
  - closed-year or archived-class enrolment rules (final-fix-2 M11).
- **Task 14 (student and guardian screens):**
  - confirm before reusing a guardian (O8);
  - enrol and promotion screens pass an explicit date within the year;
  - `PromoteYear` returns only a count, so the screen needs the skipped students (M12);
  - the leave/enrol race: lock the student row (N2);
  - test `SaveGuardian`'s update-collision branch (M10);
  - a guardian with no remaining children keeps the parent role;
  - several primary guardians per student (M11).
- **Task 17:** the general API throttle (finding M14 of the first review).
- **Stage 1A:**
  - after-response work relies on PHP-FPM `fastcgi_finish_request`;
  - production php.ini sets `zend.exception_ignore_args=On` (also set at boot now);
  - `CID_HMAC_KEY` must be set in production (the app refuses to boot without it).

## 5. Still open (not needed for Task 12)

- **Stage 2:** fee rules (PRD §8a), the accountant's answers (PRD §8b; letter in `docs/questions-for-accountant.md`), and who pays for SMS.
- **Stage 1A:** hosting provider, whether data must stay in Bhutan, the SMS provider, and when to upgrade local Postgres to 18.
- Whether Nazhoen Pelri School is the pilot (assumed).

## 6. Useful context

- The owner answers briefly, often mid-run, and may pause, resume or add scope. When they pause, tell the running subagent to stop at a clean point and write its state to its report file.
- Update the PRD, roadmap and ARCHITECTURE when scope changes; docs come before code.
- Prototype for Task 12's look: `cd prototype && python3 -m http.server 8765 --bind 127.0.0.1`.
