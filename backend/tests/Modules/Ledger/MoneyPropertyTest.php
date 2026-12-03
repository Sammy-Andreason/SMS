<?php

declare(strict_types=1);

use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Money\MoneyProperty;
use Tests\Support\Money\Operation;
use Tests\Support\Money\Operations;

/*
 * The money property (design 10.2): random postings, reversals, closes, reopens and replays through the real
 * Actions keep the books right after every step. Fixed seeds here; `composer test:nightly` (NIGHTLY=1) runs random
 * ones, and a failure names its seed (MoneyProperty::run(<seed>, <steps>) repeats it exactly). A run that mostly
 * refuses proves little, so each must do at least half its steps; and across the fixed seeds every operation that
 * drives an Action (Operations::all(), so one added later is held to it too) must be done at least once, not only
 * picked: an operation that always refuses, or never finds anything to do, fails here.
 */

/** At least this many charges a run, so the fee operations are more than a token. */
const MONEY_CHARGES_FLOOR = 12;

/** @return array<string, array{int, int}> */
function moneySeeds(): array
{
    if (getenv('NIGHTLY') === '1') {
        $seeds = [];
        foreach (range(1, 10) as $ignored) {
            $seed = random_int(1, PHP_INT_MAX);
            $seeds["random seed {$seed}"] = [$seed, 300];
        }

        return $seeds;
    }

    // The seeds changed at C10a fix round 1 (one student pays half-yearly, the cancellations draw by month) and again
    // at C10b (the refund operations: 42 then made too few charges, and no earlier pair paid and voided a refund
    // together with the rest); 15, 16 and 13 do every operation and count together (checked over 30 candidates, run
    // in this order: a seed's run is not quite the same after another in the same process), and seed 1 stays for
    // its own sequence.
    // At C11 fix round 1 the leaver operations joined (leave, settle, come back, re-issue), and at fix round 3 an ad hoc
    // charge written with a concession: every seed's sequence changed. 2, 14, 17 and 1 do every operation and count
    // together (checked over seeds 1 to 17, in time-capped runs; 14 is the one that re-issues).
    // At C12 fix round 1 (review I2) "settle a returned student's months away" joined, and a student comes back after a
    // month away at least when the calendar allows: at 80 steps no seed of 1 to 14 settled months away (a return that
    // late, before the leaver is settled or paid up, is rare), so two longer runs: 15 and 16 at 160 steps do every
    // operation and count together, in this order (checked over seeds 15 to 21 in a time-capped run; 16 does both the
    // re-issue and the months away).
    // At C15 the opening operations joined (opening arrears and an opening credit, valid only while January 2027 is
    // open): 15 and 16 no longer settled a leaver. 3 and 6 at 160 steps do every operation and count together, in this
    // order (checked over seeds 1 to 8 in a time-capped run). At C15 fix round 1 (review M9) the opening operations
    // pick a student with no opening entry and alternate: 3 and 7 at 160 steps (checked over seeds 1 to 7).
    return ['seed 3' => [3, 160], 'seed 7' => [7, 160]];
}

/**
 * Fails unless every operation of Operations::all() that drives an Action was done in $done.
 *
 * @param  array<string, int>  $done
 */
function expectEveryOperationDone(array $done, string $where): void
{
    foreach (array_filter(Operations::all(), fn (Operation $operation): bool => $operation->action !== null) as $operation) {
        expect($done[$operation->name] ?? 0)->toBeGreaterThan(0, "no {$operation->name} was done {$where}");
    }
}

/**
 * Runs $seed and checks the run's own floor: something taken, at least half of it done, every step done or refused,
 * and dues generation made charges (a run that only ever finds its months closed proves nothing of P1).
 *
 * @return array<string, int> what was done, by operation, the concession adjustments the charges came with, and the
 *                            payments for siblings and those that left money in advance
 */
function moneyRun(int $seed, int $steps): array
{
    $summary = MoneyProperty::run($seed, $steps);

    expect($summary['taken'])->toBeGreaterThan(0, "seed {$seed}")
        ->and($summary['done'] * 2)->toBeGreaterThanOrEqual($summary['taken'], "seed {$seed}: fewer than half the steps were done")
        ->and($summary['done'] + $summary['refused'])->toBe($summary['taken'])
        ->and($summary['charges'])->toBeGreaterThanOrEqual(MONEY_CHARGES_FLOOR, "seed {$seed}: dues generation made too few charges");

    return [...$summary['doneBy'], ...$summary['counts']];
}

if (getenv('NIGHTLY') === '1') {
    // 300 steps a seed: each seed alone must do every operation.
    it('property: random postings and reversals keep the books balanced', function (int $seed, int $steps): void {
        expectEveryOperationDone(moneyRun($seed, $steps), "with seed {$seed}");
    })->with(moneySeeds());
} else {
    it('property: random postings and reversals keep the books balanced, and every operation is done', function (): void {
        // Each run checks its own school after every step and at its end (LedgerChecker); the after-each check would
        // read every run's school with the last run's fixture subledger.
        ChecksBooksAfterEach::leaveUnchecked('each run checks its own books after every step and at its end');
        $done = [];
        foreach (moneySeeds() as [$seed, $steps]) {
            foreach (moneyRun($seed, $steps) as $operation => $count) {
                $done[$operation] = ($done[$operation] ?? 0) + $count;
            }
        }

        expectEveryOperationDone($done, 'across the fixed seeds');
        // The concessions approved are written with later charges, and posted (P3), in some run at least.
        expect($done['concession adjustments'] ?? 0)->toBeGreaterThan(0, 'no concession was written with a charge across the fixed seeds')
            // A payment for siblings, and one that left money in advance (so the advance tie-out had something to tie).
            ->and($done['sibling payments'] ?? 0)->toBeGreaterThan(0, 'no payment for siblings across the fixed seeds')
            ->and($done['payments with advance'] ?? 0)->toBeGreaterThan(0, 'no payment left money in advance across the fixed seeds')
            // Advance used later (P8), and a payment for a closed month entered on today's date (D19).
            ->and($done['advance applied'] ?? 0)->toBeGreaterThan(0, 'no advance was applied across the fixed seeds')
            ->and($done['advance applied alone'] ?? 0)->toBeGreaterThan(0, 'the apply advance operation never applied any across the fixed seeds')
            ->and($done['payments posted on today'] ?? 0)->toBeGreaterThan(0, 'no payment was posted on today\'s date across the fixed seeds')
            // A void that reversed a later P8, and one that reversed a P9 of a release made while it stood (C9).
            ->and($done['voids reversing a P8'] ?? 0)->toBeGreaterThan(0, 'no void reversed an advance applied across the fixed seeds')
            ->and($done['voids reversing a P9'] ?? 0)->toBeGreaterThan(0, 'no void reversed a release across the fixed seeds')
            // A cancellation that released money paid, one that reversed a concession first, and a write-off (C10a).
            ->and($done['cancellations releasing'] ?? 0)->toBeGreaterThan(0, 'no cancellation released a payment across the fixed seeds')
            ->and($done['concessions reversed'] ?? 0)->toBeGreaterThan(0, 'no cancellation reversed a concession across the fixed seeds')
            ->and($done['write-offs'] ?? 0)->toBeGreaterThan(0, 'no write-off was approved across the fixed seeds')
            // A cancellation by month, a concession written again on a part kept, and released money put back on the
            // charge (C10a fix round 1: review M3, I2).
            ->and($done['cancellations by month'] ?? 0)->toBeGreaterThan(0, 'no charge was cancelled by month across the fixed seeds')
            ->and($done['concessions written again'] ?? 0)->toBeGreaterThan(0, 'no concession was written again across the fixed seeds')
            ->and($done['released money put back'] ?? 0)->toBeGreaterThan(0, 'no released money was put back across the fixed seeds')
            // A refund paid (P10), and a paid one voided, its journal reversed (C10b).
            ->and($done['refunds paid'] ?? 0)->toBeGreaterThan(0, 'no refund was paid across the fixed seeds')
            ->and($done['paid refunds voided'] ?? 0)->toBeGreaterThan(0, 'no paid refund was voided across the fixed seeds');
    });
}
