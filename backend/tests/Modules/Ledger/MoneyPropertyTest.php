<?php

declare(strict_types=1);

use Tests\Support\Money\MoneyProperty;

/*
 * The money property (design 10.2): random postings, reversals, closes, reopens and replays through the real
 * Actions keep the books right after every step. Fixed seeds here; `composer test:nightly` (NIGHTLY=1) runs random
 * ones, and a failure names its seed (MoneyProperty::run(<seed>, <steps>) repeats it exactly). A run that mostly
 * refuses proves little, so each must do at least half its steps, and at least one post, reverse and close.
 */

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

    return ['seed 1' => [1, 80], 'seed 2027' => [2027, 80], 'seed 1415' => [1415, 80]];
}

it('property: random postings and reversals keep the books balanced', function (int $seed, int $steps): void {
    $summary = MoneyProperty::run($seed, $steps);

    expect($summary['taken'])->toBeGreaterThan(0, "seed {$seed}")
        ->and($summary['done'] * 2)->toBeGreaterThanOrEqual($summary['taken'], "seed {$seed}: fewer than half the steps were done")
        ->and($summary['done'] + $summary['refused'])->toBe($summary['taken']);
    foreach (['post a charge', 'reverse a document', 'close a month'] as $operation) {
        expect($summary['doneBy'][$operation] ?? 0)->toBeGreaterThan(0, "seed {$seed}: no {$operation} was done");
    }
})->with(moneySeeds());
