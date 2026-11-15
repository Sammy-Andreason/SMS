<?php

declare(strict_types=1);

use Tests\Support\Money\MoneyProperty;

/*
 * The money property (design 10.2): random postings, reversals, closes, reopens and replays through the real
 * Actions keep the books right after every step. Fixed seeds here; NIGHTLY=1 runs random ones, and a failure names
 * its seed (MoneyProperty::run(<seed>, <steps>) repeats it exactly).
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
    MoneyProperty::run($seed, $steps);

    expect(true)->toBeTrue();
})->with(moneySeeds());
