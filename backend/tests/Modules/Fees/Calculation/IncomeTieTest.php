<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\IncomeTie;
use App\Platform\Money\Money;

/*
 * The fee income tie's arithmetic (C14 review M1): what Fees says each account moved, and the differences to the books
 * added by size.
 */

/** @return array{charged: Money, cancelled: Money, conceded: Money} */
function itFigures(int $charged, int $cancelled = 0, int $conceded = 0): array
{
    return ['charged' => Money::ngultrum($charged), 'cancelled' => Money::ngultrum($cancelled), 'conceded' => Money::ngultrum($conceded)];
}

/**
 * @param  array<string, Money>  $amounts
 * @return array<string, string>
 */
function itShown(array $amounts): array
{
    return array_map(fn (Money $amount): string => $amount->format(), $amounts);
}

it('says what each account moved: two heads on one income account, every head\'s concessions on one contra account', function (): void {
    $accounts = [
        'tuition' => ['income' => 'a4010', 'concession' => 'a4100'],
        'lab' => ['income' => 'a4010', 'concession' => 'a4100'],
        'bus' => ['income' => 'a4040', 'concession' => 'a4100'],
        // A head with nothing in the range still names its account, at nothing.
        'hostel' => ['income' => 'a4050', 'concession' => 'a4100'],
    ];
    $figures = ['tuition' => itFigures(28_000, 14_000, 3_500), 'lab' => itFigures(2_000), 'bus' => itFigures(1_000, 0, 250)];

    expect(itShown(IncomeTie::expected($figures, $accounts)))->toBe([
        'a4010' => 'Nu. 16,000.00',
        'a4100' => '-Nu. 3,750.00',
        'a4040' => 'Nu. 1,000.00',
        'a4050' => 'Nu. 0.00',
    ])->and(IncomeTie::expected([], []))->toBe([]);
});

it('gives each account\'s difference to the books and adds them by size', function (): void {
    $expected = ['a4010' => Money::ngultrum(16_000), 'a4100' => Money::zero()->minusAllowingNegative(Money::ngultrum(3_750)), 'a4020' => Money::zero()];
    // The books: 4010 short by 500, 4100 as Fees says, 4020 with 500 Fees knows nothing of, 4090 not asked about.
    $books = ['a4010' => Money::ngultrum(15_500), 'a4100' => Money::zero()->minusAllowingNegative(Money::ngultrum(3_750)), 'a4020' => Money::ngultrum(500), 'a4090' => Money::ngultrum(9)];

    $tie = IncomeTie::differences($expected, $books);
    expect(array_map(fn (array $line): array => itShown($line), $tie['lines']))->toBe([
        'a4010' => ['fees' => 'Nu. 16,000.00', 'books' => 'Nu. 15,500.00', 'difference' => 'Nu. 500.00'],
        'a4100' => ['fees' => '-Nu. 3,750.00', 'books' => '-Nu. 3,750.00', 'difference' => 'Nu. 0.00'],
        'a4020' => ['fees' => 'Nu. 0.00', 'books' => 'Nu. 500.00', 'difference' => '-Nu. 500.00'],
    ])
        // +500 and −500 add to 1,000, never to nothing.
        ->and($tie['total']->format())->toBe('Nu. 1,000.00');

    // An account the books have nothing for is at nothing there; all tied, the total is nothing.
    $tied = IncomeTie::differences(['a4010' => Money::ngultrum(100)], []);
    expect($tied['lines']['a4010']['books']->format())->toBe('Nu. 0.00')->and($tied['total']->format())->toBe('Nu. 100.00')
        ->and(IncomeTie::differences(['a4010' => Money::ngultrum(100)], ['a4010' => Money::ngultrum(100)])['total']->isZero())->toBeTrue();
});
