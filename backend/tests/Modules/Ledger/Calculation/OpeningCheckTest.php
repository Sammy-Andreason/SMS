<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\OpeningCheck;
use App\Platform\Money\Money;

/*
 * The opening check (design 3.16, plan M11): each account's figure typed from the old books against what the system
 * holds from its opening journals, as a debit balance (a credit one below zero), and what is still to enter; and what
 * is left on Opening balance equity, which must be nothing before the first month is closed.
 */

/**
 * A figure of $debit and $credit ngultrum.
 *
 * @return array{debit: Money, credit: Money}
 */
function checkSides(int $debit, int $credit): array
{
    return ['debit' => Money::ngultrum($debit), 'credit' => Money::ngultrum($credit)];
}

/**
 * Typed figures by account id, none control. PHP keys an id of digits as an int, which the declared type cannot say:
 * the rows must still give it back as text.
 *
 * @param  list<array{string, int, int}>  $figures  [account id, debit, credit ngultrum]
 * @return array<string, array{debit: Money, credit: Money, is_control: bool}>
 */
function checkTyped(array $figures): array
{
    $typed = [];
    foreach ($figures as [$id, $debit, $credit]) {
        $typed[$id] = [...checkSides($debit, $credit), 'is_control' => false];
    }

    return $typed;
}

it('typed receivable 50,000 against students opening 42,000 shows 8,000 still to enter', function (): void {
    $rows = OpeningCheck::rows(
        ['receivable' => [...checkSides(50_000, 0), 'is_control' => true], 'bank' => [...checkSides(120_000, 0), 'is_control' => false], 'unused' => [...checkSides(0, 0), 'is_control' => false]],
        ['receivable' => checkSides(42_000, 0), 'bank' => checkSides(120_000, 0)],
    );

    expect(array_map(fn (array $row): array => [$row['account_id'], $row['typed']->formatShort(), $row['system']->formatShort(), $row['difference']->formatShort(), $row['is_control']], $rows))->toBe([
        ['receivable', '50,000', '42,000', '8,000', true],
        ['bank', '120,000', '120,000', '0', false],
    ]);
});

it('signs a credit balance below zero, and shows an account the system holds but nothing was typed for', function (): void {
    $rows = OpeningCheck::rows(
        ['advance' => [...checkSides(0, 6_000), 'is_control' => true]],
        ['advance' => checkSides(1_000, 9_000), 'payable' => checkSides(0, 3_000)],
    );

    expect(array_map(fn (array $row): array => [$row['account_id'], $row['typed']->formatShort(), $row['system']->formatShort(), $row['difference']->formatShort(), $row['is_control']], $rows))->toBe([
        ['advance', '-6,000', '-8,000', '2,000', true],
        ['payable', '0', '-3,000', '3,000', false],
    ]);
});

it('leaves nothing on opening equity only when its balance is nothing, either way', function (): void {
    expect(OpeningCheck::left(Money::zero())->isZero())->toBeTrue()
        ->and(OpeningCheck::left(Money::ngultrum(8_000))->formatShort())->toBe('8,000')
        ->and(OpeningCheck::left(Money::zero()->minusAllowingNegative(Money::ngultrum(8_000)))->formatShort())->toBe('8,000');
});

it('is settled only when every row agrees and nothing is left on opening equity', function (): void {
    $agrees = OpeningCheck::rows(['bank' => [...checkSides(100, 0), 'is_control' => false]], ['bank' => checkSides(100, 0)]);
    $differs = OpeningCheck::rows(['receivable' => [...checkSides(5, 0), 'is_control' => true]], []);

    expect(OpeningCheck::settled($agrees, Money::zero()))->toBeTrue()
        ->and(OpeningCheck::settled([], Money::zero()))->toBeTrue()
        // Two errors that cancel on 3900 still leave a row that differs (review I-1).
        ->and(OpeningCheck::settled($differs, Money::zero()))->toBeFalse()
        ->and(OpeningCheck::settled($agrees, Money::ngultrum(1)))->toBeFalse()
        ->and(OpeningCheck::differing($differs))->toBe(1)
        ->and(OpeningCheck::differing($agrees))->toBe(0);
});

it('goes on past an account with nothing on it, and keeps an account id that reads as a number as text', function (): void {
    // Account ids are uuids, but the rows never take a key for a number: an id of digits stays a string.
    $rows = OpeningCheck::rows(checkTyped([['empty', 0, 0], ['42', 700, 0]]), ['held' => checkSides(0, 0), 'payable' => checkSides(0, 300)]);

    expect(array_map(fn (array $row): array => [$row['account_id'], $row['typed']->formatShort(), $row['system']->formatShort()], $rows))->toBe([
        ['42', '700', '0'],
        ['payable', '0', '-300'],
    ]);
});
