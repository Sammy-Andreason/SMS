# Handoff: start building Stage 1, Task 1

**Written:** 2026-11-12, at the end of the planning session.
**Next session's job:** check the Mac's tools, then build **Part 1, Task 1** of the Stage 1 plan (repository, Laravel skeleton, Postgres roles, test database, Larastan). Stop after Task 1 and report to the owner before starting Task 2.

## 0. Before anything else

1. **Work in `/Users/sam/Desktop/Sam/dev/SMS`.** The project was moved here from `/Users/sam/Dev/laravel/SMS` on 2026-11-12. If the session started anywhere else, tell the owner and stop.
2. **Clean up the old folder, if the owner agrees.** The planning session left two leftovers at the old path:
   - `/Users/sam/Dev/laravel/SMS/` holds only a `.remember/` folder;
   - `~/.claude/projects/-Users-sam-Dev-laravel-SMS/` holds the old memory and history.

   Do this:
   1. Append the old `.remember/today-2026-11-12.md` to the new one.
   2. Copy any `*.jsonl` that is newer than the copies in `~/.claude/projects/-Users-sam-Desktop-Sam-dev-SMS/`.
   3. Confirm with the owner before deleting.
   4. Delete both old folders.
3. **Check the tools** before writing any code: PHP, Composer, PostgreSQL (and that a local server is running), Node/npm, Git, Flutter. Report what is missing and offer to install it. Use the latest stable versions; the owner's standing rule is no version constraints when installing packages.

## 1. Read these, in this order

| File | Why |
|------|-----|
| `docs/superpowers/plans/2026-11-08-stage-1-foundation.md` | **The plan to execute.** 21 tasks, TDD steps with checkboxes. Task 1 is the start. |
| `docs/ARCHITECTURE.md` | Approved architecture. The plan follows it; when they disagree, ARCHITECTURE wins and you tell the owner. |
| `docs/PRD.md` | Product requirements (v2). Stage 1 is §5, §6, §8 row 1. |
| `docs/ROADMAP.md` | Stages and dates. Stage 1 is about 22 build days (4–5 weeks). |

You don't need `prototype/index.html` for Task 1. It's the approved look for the screens in Task 12.

## 2. Decisions already made (don't re-ask)

- **The plan is approved.** The owner asked to start Task 1 on 2026-11-12, which counts as approval of the rewritten Stage 1 plan.
- **One shared multi-school system** with strict isolation: Postgres row-level security under a non-owner `sms_app` role, composite foreign keys, and the fail-closed Eloquent scope (ARCHITECTURE §2).
- **Keys and data types:**
  - UUIDv7 keys everywhere; money as `bigint` chhetrum;
  - UTC `timestamptz` instants with `date` business dates, and the school's time zone on the school;
  - no SoftDeletes.
- **Tests run on PostgreSQL,** not SQLite.
- **No Filament.** The staff web is plain Livewire with an in-house UI kit (ARCHITECTURE §1.6).
- **Larastan (PHPStan) at the maximum level** from Task 1, with no baseline. Every task ends with `composer test && composer analyse`.
- **Say "facilitator", never "teacher":** in the UI, the docs and the code (role key `facilitator`). An architecture test will ban "teacher" in code.
- **Laravel + Livewire** for the backend and staff web; **Flutter** for the mobile app. No other framework.
- **Who does what:** Claude writes the code. The owner reviews, decides, tests on devices and deploys.

## 3. How to work

- **Execution method has not been chosen.** Ask the owner once at the start: subagent-driven (recommended in the earlier session) or inline. Then load the matching skill (`superpowers:subagent-driven-development` or `superpowers:executing-plans`).
- **Follow each task's steps exactly:**
  1. Write the failing tests.
  2. Run them and see them fail.
  3. Implement.
  4. Run the tests and Larastan, and see both pass.
  5. Commit.

  Tick the plan's checkboxes as you go.
- **Mark "(verify at build)" items.** Where the plan marks something "(verify at build)", check it against current docs (context7) before relying on it. If the docs differ, keep the plan's stated behaviour and adapt the mechanism, then note it for the owner.
- **Git:** Task 1 runs `git init`, because there is no repository yet. Commit only as the plan's steps say. End every commit message with the attribution lines given in that session's system reminder.
- **Stop at the end of Task 1.** Summarise what was built, what the tests prove and anything that deviated from the plan, then wait for the owner.

## 4. Still open (not needed for Task 1)

- **For Stage 2:**
  - Fee rules (PRD §8a).
  - The accountant's answers (PRD §8b). The letter is drafted in `docs/questions-for-accountant.md`, but it may not have been sent yet.
  - Who pays for SMS.
- **For Stage 1A:**
  - Hosting provider.
  - Whether data must be hosted in Bhutan.
  - SMS provider.
- Whether Nazhoen Pelri School is the pilot; assumed, not confirmed.
- The PRD's `[Call]` items are drafting decisions the owner hasn't explicitly confirmed.

## 5. Useful context

- The owner answers briefly and often adds new scope mid-conversation. Update the PRD and roadmap when scope changes; docs come before code.
- The prototype can be served with `cd prototype && python3 -m http.server 8765 --bind 127.0.0.1`.
