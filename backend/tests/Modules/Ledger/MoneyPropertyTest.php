<?php

declare(strict_types=1);

use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Money\MoneyProperty;
use Tests\Support\Money\Operation;
use Tests\Support\Money\Operations;

/*
 * The money property (design 10.2): random fee operations, closes, reopens and replays through the real Actions keep
 * the books right after every step (LedgerChecker: every property of 10.2 that applies). Fixed seeds here;
 * `composer test:nightly` (NIGHTLY=1, the CI `nightly` job) runs random ones. A failure names its seed and the whole
 * batch: NIGHTLY_SEED_LIST=<the batch, in order> reruns it exactly, and MoneyProperty::run(<seed>, <steps>) repeats
 * one seed. Every operation that drives an Action (Operations::all(), so one added later is held to it too) must be
 * done at least once, not only picked: across the fixed seeds, and across a nightly batch (ruling C16: each random
 * seed is checked after every step, but "every operation done" is the batch's, and the run prints per seed the
 * operations it missed). An operation that always refuses, or never finds anything to do, fails here. The fixed seeds
 * must also each do at least half their steps and make twelve charges (a run that mostly refuses proves little); a
 * nightly seed is held to the invariants only (review N7).
 */

/** At least this many charges a fixed-seed run, so the fee operations are more than a token. */
const MONEY_CHARGES_FLOOR = 12;

/**
 * What the fixed seeds must have done between them, besides every operation: count => what it is.
 *
 * @var array<string, string>
 */
const MONEY_REQUIRED_COUNTS = [
    // The concessions approved are written with later charges, and posted (P3).
    'concession adjustments' => 'concession written with a charge',
    // A payment for siblings, and one that left money in advance (so the advance tie-out has something to tie).
    'sibling payments' => 'payment for siblings',
    'payments with advance' => 'payment that left money in advance',
    // Advance used later (P8), by the apply advance operation too, and a payment for a closed month entered on today's
    // date (D19).
    'advance applied' => 'advance applied',
    'advance applied alone' => 'advance applied by the apply advance operation',
    'payments posted on today' => 'payment posted on today\'s date',
    // A void that reversed a later P8, and one that reversed a P9 of a release made while it stood (C9).
    'voids reversing a P8' => 'void reversing an advance applied',
    'voids reversing a P9' => 'void reversing a release',
    // A cancellation that released money paid, one that reversed a concession first, and a write-off (C10a).
    'cancellations releasing' => 'cancellation releasing a payment',
    'concessions reversed' => 'concession reversed by a cancellation',
    'write-offs' => 'write-off approved',
    // A cancellation by month, a concession written again on a part kept, and released money put back (C10a fix 1).
    'cancellations by month' => 'cancellation by month',
    'concessions written again' => 'concession written again',
    'released money put back' => 'released money put back',
    // A refund paid (P10), and a paid one voided, its journal reversed (C10b).
    'refunds paid' => 'refund paid',
    'paid refunds voided' => 'paid refund voided',
    // A student back in the month they left, the month after, and later (C16 carry 4); a plan set for two (N7).
    'returns in the month left' => 'return in the month left',
    'returns the month after' => 'return the month after leaving',
    'returns later' => 'return after a month away',
    'plans set for two' => 'plan set for two students at once',
    // An instalment a published price change falls inside, issued as two charges (phase C review I2, re-review R3).
    'split instalments issued' => 'split instalment issued',
    // A bill at the limit, one approved when it was submitted, one sent to the principal, and one dated in a month
    // closed by the time it was approved, posted on today (E2a, ruling 5).
    'bills at the limit' => 'bill at the approval limit',
    'bills approved on submit' => 'bill approved when it was submitted',
    'bills sent to the principal' => 'bill sent to the principal',
    'bills posted on today' => 'bill posted on today\'s date',
    // An approved bill voided by the principal, its journal reversed; one waiting withdrawn by its maker; an opening
    // bill recorded (P12), and one voided while the switch-over month was open (E2b).
    'approved bills voided' => 'approved bill voided',
    'bills withdrawn' => 'waiting bill withdrawn by its maker',
    'opening bills' => 'opening bill recorded',
    'opening bills voided' => 'opening bill voided',
    // Bills paid: one, several at once, a part, with tax deducted, in cash and by cheque, and a paid day in a closed
    // month posted on today; a payment voided, and one whose month was closed by then, reversed on today (E3).
    'bill payments of one bill' => 'payment of one bill',
    'bill payments of several bills' => 'payment of several bills of one supplier',
    'bill part payments' => 'part payment of a bill',
    'bill payments with tax deducted' => 'bill payment with tax deducted',
    'bill payments in cash' => 'bill paid in cash',
    'bill payments by cheque' => 'bill paid by cheque',
    'bill payments posted on today' => 'bill payment posted on today\'s date',
    'bill payments voided' => 'bill payment voided',
    'bill payment voids reversed on today' => 'bill payment voided after its month closed',
    'petty cash vouchers' => 'petty cash voucher recorded',
    'petty cash vouchers posted on today' => 'petty cash voucher posted on today\'s date',
    'petty cash vouchers voided' => 'petty cash voucher voided',
    'petty cash voids reversed on today' => 'petty cash voucher voided after its month closed',
];

/**
 * The fixed seeds: a few that together do every operation and count, in this order. When the generator changes,
 * find another over a time-capped run of candidate seeds (the plan's as-built blocks say which were checked).
 *
 * @return array<string, array{int, int}>
 */
function moneySeeds(): array
{
    // L4 added the opening journal operations: 4 and 29. Seed 24 met a second re-issue refused as "not the return"
    // instead of "nothing to re-issue", fixed in Fees (L3 fix round 3). All of seeds 1 to 60 pass.
    // E2a added the bill operations (add, approve, reject), which changes what every seed does: seeds 1 to 60 (160
    // steps, each run on its own) all pass, and 4, 29 and 37 between them do every operation and count; 24 no longer
    // adds anything they do not, so 37 takes its place. E2a fix round 1 (every maker of a bill kept): seeds 1 to 60
    // checked again, all pass, and 4, 29 and 37 still do every operation and count.
    // E2b added "void a bill" and "add an opening bill": seeds 1 to 60 (160 steps, each in its own process) all pass,
    // and 6, 29 and 50 between them do every operation and count (4, 29 and 37 now miss four of the counts).
    // E3 added "pay bills" and "void a bill payment": seeds 1 to 60 at 160 steps (each in its own process) all pass, as
    // do 61 to 120 at 160 steps and 1 to 60 at 240. A split instalment, rare before (2 of 60 seeds), is reached by none
    // of those; a search from 121 at 160 steps first finds one at 148 (121 to 148 all pass). 1, 136 and 148 between
    // them do every operation and count (6, 29 and 50 now miss nine between them).
    // E4 added "spend petty cash" and "void a petty cash voucher": seeds 1 to 60 at 160 steps (each in its own process)
    // all pass. A split instalment is issued by 1 seed of the 60 (18), and no three seeds do every operation and count,
    // so the set is four: 18, 27, 29 and 36 (1, 136 and 148 no longer cover it).
    // Phase E fix wave item 5 added "confirm an opening bill", and payments of an opening bill above the limit wait
    // for it, which moved every seed: seeds 1 to 240 at 160 steps (each in its own test) all pass; a payment posted on
    // today's date is now rare (4 of the 240), and 97, 165, 172 and 209 between them do every operation and count.
    return ['seed 97' => [97, 160], 'seed 165' => [165, 160], 'seed 172' => [172, 160], 'seed 209' => [209, 160]];
}

/**
 * The operations of Operations::all() that drive an Action and were not done in $done.
 *
 * @param  array<string, int>  $done
 * @return list<string>
 */
function operationsMissed(array $done): array
{
    $driving = array_map(fn (Operation $operation): string => $operation->name, array_filter(Operations::all(), fn (Operation $operation): bool => $operation->action !== null));

    return array_values(array_diff($driving, array_keys(array_filter($done))));
}

/**
 * Runs each of $seeds in order, each checked after every step (MoneyProperty fails it on a broken invariant), with
 * $each given the seed and what it did; returns what they did between them, by operation and count.
 *
 * @param  iterable<array{int, int}>  $seeds
 * @param  Closure(int, array{taken: int, done: int, refused: int, charges: int}, array<string, int>): void  $each
 * @return array<string, int>
 */
function moneyRuns(iterable $seeds, Closure $each): array
{
    // Each run checks its own school after every step and at its end (LedgerChecker); the after-each check would read
    // only the last run's school.
    ChecksBooksAfterEach::leaveUnchecked('each run checks its own books after every step and at its end');
    $done = [];
    foreach ($seeds as [$seed, $steps]) {
        $summary = MoneyProperty::run($seed, $steps);
        expect($summary['done'] + $summary['refused'])->toBe($summary['taken'], "seed {$seed}: a step neither done nor refused");
        $ran = [...$summary['doneBy'], ...$summary['counts']];
        $each($seed, $summary, $ran);
        foreach ($ran as $name => $count) {
            $done[$name] = ($done[$name] ?? 0) + $count;
        }
    }

    return $done;
}

if (getenv('NIGHTLY') === '1') {
    it('property: random fee operations keep the books right, and every operation is done across the nightly seeds', function (): void {
        // Ten random seeds of 300 steps by default; NIGHTLY_SEEDS and NIGHTLY_STEPS change them (a short local run),
        // and NIGHTLY_SEED_LIST=a,b,c runs those seeds instead, in that order (a failed batch again, review I3).
        $steps = max(1, (int) (getenv('NIGHTLY_STEPS') ?: 300));
        $list = array_values(array_filter(array_map(intval(...), explode(',', (string) getenv('NIGHTLY_SEED_LIST')))));
        $seeds = $list !== [] ? $list : array_map(fn (): int => random_int(1, PHP_INT_MAX), range(1, max(1, (int) (getenv('NIGHTLY_SEEDS') ?: 10))));
        $again = 'NIGHTLY_SEED_LIST='.implode(',', $seeds)." NIGHTLY_STEPS={$steps} composer test:nightly";
        // Printed before any run, so a failure, or a run cut short, still names the batch.
        fwrite(STDERR, 'money property: seeds '.implode(', ', $seeds).", {$steps} steps each; to run this batch again: {$again}\n");

        try {
            $done = moneyRuns(array_map(fn (int $seed): array => [$seed, $steps], $seeds), function (int $seed, array $summary, array $ran): void {
                $missed = operationsMissed($ran);
                fwrite(STDERR, "  seed {$seed}: {$summary['done']} of {$summary['taken']} steps done; missed: ".($missed === [] ? 'none' : implode('; ', $missed))."\n");
            });
        } catch (Throwable $e) {
            fwrite(STDERR, "money property failed; to run this batch again: {$again}\n");

            throw $e;
        }

        expect(operationsMissed($done))->toBe([], 'operations not done across the '.count($seeds).' nightly seeds');
    });
} else {
    it('property: random fee operations keep the books right, and every operation is done across the fixed seeds', function (): void {
        $done = moneyRuns(moneySeeds(), function (int $seed, array $summary): void {
            expect($summary['taken'])->toBeGreaterThan(0, "seed {$seed}")
                ->and($summary['done'] * 2)->toBeGreaterThanOrEqual($summary['taken'], "seed {$seed}: fewer than half the steps were done")
                ->and($summary['charges'])->toBeGreaterThanOrEqual(MONEY_CHARGES_FLOOR, "seed {$seed}: dues generation made too few charges");
        });

        expect(operationsMissed($done))->toBe([], 'operations not done across the fixed seeds');
        foreach (MONEY_REQUIRED_COUNTS as $count => $what) {
            expect($done[$count] ?? 0)->toBeGreaterThan(0, "no {$what} across the fixed seeds");
        }
    });
}
