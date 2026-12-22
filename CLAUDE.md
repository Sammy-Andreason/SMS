# SMS project rules

Code rules for the Laravel app are in `backend/CLAUDE.md`. Project state and past decisions are in `docs/HANDOFF.md`. This file holds the build workflow.

## Build workflow (owner's ruling, 2026-12-07)

Plans are built task by task with subagents, tests first. The owner asked for a faster loop on 2026-12-07; these rules replace the heavier per-task process used before that date.

1. **One fix round per task, serious findings only.** After a task review, fix Critical and Important findings in a single round. Minor findings go on the phase's minors list in the ledger and are fixed together at the end of the phase. Re-review a fix only when it touched code that posts money.
2. **Simplify once per phase.** Run the simplify pass on the whole phase's diff after its last task, not after each task.
3. **Full task review only where money is posted.** A task that posts to the ledger, or changes amounts, balances, numbering or approvals, gets its own review. So does a task that decides what blocks or passes the month close, even when it posts nothing (added 2026-12-07 after the Phase F review). Other screens, lists and reports skip the per-task review and are covered by the whole-phase review.
4. **Light gates per task, full gates per phase.** Every task ends with `composer test -- --parallel`, `composer analyse` and `vendor/bin/pint --test` green, plus `npm run build` if views or CSS changed. The serial test run, the seed sweeps and mutation testing run once at the end of each phase.
5. **Independent tasks may be built side by side.** Two builders may run at once, each in its own git worktree, only when their tasks share no files. Otherwise one writer at a time.
6. **Hardening against crafted files waits for go-live.** Upload hardening beyond the first fix round goes on the go-live hardening list, to be done with real sample files.

Not changed:

- Tests are written first.
- Each phase ends with a whole-phase review by Fable and one fix wave.
- Judgment calls are recorded as rulings in the plan's ledger, with the cost if wrong, for the owner to confirm at the end.
- Commits stay on local `main`. The owner pushes.
