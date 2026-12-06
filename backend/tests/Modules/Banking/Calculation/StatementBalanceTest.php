<?php

declare(strict_types=1);

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Calculation\StatementBalance;
use App\Modules\Banking\Parsers\ParsedLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/*
 * Whether a statement adds up (plan F2): the opening balance plus money in less money out is the closing balance, an
 * overdrawn balance counting below nothing.
 */

function sbLine(int $in, int $out): ParsedLine
{
    return new ParsedLine(CarbonImmutable::parse('2026-11-02'), 'Line', null, Money::chhetrum($in), Money::chhetrum($out), null);
}

it('adds money in and takes money out from the opening balance', function (): void {
    $lines = [sbLine(250000, 0), sbLine(0, 15000)];

    expect(StatementBalance::agrees(Money::ngultrum(10000), BalanceSign::Credit, $lines, Money::ngultrum(12350), BalanceSign::Credit))->toBeTrue()
        ->and(StatementBalance::agrees(Money::ngultrum(10000), BalanceSign::Credit, $lines, Money::chhetrum(1235001), BalanceSign::Credit))->toBeFalse()
        ->and(StatementBalance::agrees(Money::ngultrum(10000), BalanceSign::Credit, $lines, Money::chhetrum(1234999), BalanceSign::Credit))->toBeFalse()
        // Money in and money out the other way round.
        ->and(StatementBalance::agrees(Money::ngultrum(10000), BalanceSign::Credit, [sbLine(0, 250000), sbLine(15000, 0)], Money::ngultrum(12350), BalanceSign::Credit))->toBeFalse();
});

it('counts an overdrawn balance below nothing, at the opening and at the closing', function (): void {
    expect(StatementBalance::agrees(Money::ngultrum(500), BalanceSign::Overdrawn, [sbLine(100000, 0)], Money::ngultrum(500), BalanceSign::Credit))->toBeTrue()
        ->and(StatementBalance::agrees(Money::ngultrum(500), BalanceSign::Credit, [sbLine(100000, 0)], Money::ngultrum(500), BalanceSign::Credit))->toBeFalse()
        ->and(StatementBalance::agrees(Money::ngultrum(200), BalanceSign::Credit, [sbLine(0, 50000)], Money::ngultrum(300), BalanceSign::Overdrawn))->toBeTrue()
        ->and(StatementBalance::agrees(Money::ngultrum(200), BalanceSign::Credit, [sbLine(0, 50000)], Money::ngultrum(300), BalanceSign::Credit))->toBeFalse();
});

it('reads nothing the same either way, and a statement of no lines keeps its balance', function (): void {
    expect(StatementBalance::agrees(Money::zero(), BalanceSign::Overdrawn, [sbLine(5000, 0), sbLine(0, 5000)], Money::zero(), BalanceSign::Credit))->toBeTrue()
        ->and(StatementBalance::agrees(Money::ngultrum(7), BalanceSign::Credit, [], Money::ngultrum(7), BalanceSign::Credit))->toBeTrue()
        ->and(StatementBalance::agrees(Money::ngultrum(7), BalanceSign::Credit, [], Money::ngultrum(7), BalanceSign::Overdrawn))->toBeFalse();
});
