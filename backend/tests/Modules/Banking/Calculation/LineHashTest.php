<?php

declare(strict_types=1);

use App\Modules\Banking\Calculation\LineHash;
use App\Modules\Banking\Parsers\ParsedLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/*
 * A statement line's hash (design 3.10; plan F2; Review Focus 2): SHA-256 of its date, money in, money out, reference
 * key (or the reference when it has no key), description and its ordinal among identical lines that day.
 */

function lhLine(string $date = '2026-11-20', int $in = 0, int $out = 2000, ?string $reference = 'FT-1', string $description = 'ATM fee', ?int $balance = null): ParsedLine
{
    return new ParsedLine(CarbonImmutable::parse($date), $description, $reference, Money::chhetrum($in), Money::chhetrum($out), $balance === null ? null : Money::chhetrum($balance));
}

it('is the SHA-256 of the line\'s parts and its ordinal', function (): void {
    expect(LineHash::of(lhLine(), 0))->toBe(hash('sha256', '["2026-11-20",0,2000,"FT1","atm fee"]|0'))
        ->and(LineHash::of(lhLine(), 1))->toBe(hash('sha256', '["2026-11-20",0,2000,"FT1","atm fee"]|1'))
        ->and(LineHash::of(lhLine(reference: null, description: 'Fees for Class 5'), 0))->toBe(hash('sha256', '["2026-11-20",0,2000,null,"fees for class 5"]|0'))
        ->and(LineHash::of(lhLine(reference: '--'), 0))->toBe(hash('sha256', '["2026-11-20",0,2000,"--","atm fee"]|0'))
        // Text other than ASCII is hashed as written, not as \\u escapes, and folded case by case.
        ->and(LineHash::of(lhLine(description: 'CAFÉ Fee'), 0))->toBe(hash('sha256', '["2026-11-20",0,2000,"FT1","café fee"]|0'));
});

it('reads the description and a reference with no key as the same text however they are spaced or cased (review I2)', function (): void {
    $base = LineHash::of(lhLine(description: 'ATM fee Thimphu'), 0);

    foreach (['  ATM fee Thimphu ', "ATM  fee\tThimphu", 'atm FEE thimphu', "ATM\u{00A0}fee Thimphu"] as $description) {
        expect(LineHash::of(lhLine(description: $description), 0))->toBe($base);
    }
    expect(LineHash::of(lhLine(reference: ' -- '), 0))->toBe(LineHash::of(lhLine(reference: '--'), 0))
        ->and(LineHash::of(lhLine(reference: '— –'), 0))->not->toBe(LineHash::of(lhLine(reference: '--'), 0))
        ->and(LineHash::of(lhLine(description: 'ATM fee Paro'), 0))->not->toBe($base);
});

it('changes with every part and the ordinal, and not with the running balance or how the reference is spaced', function (): void {
    $base = LineHash::of(lhLine(), 0);

    foreach ([lhLine(date: '2026-11-21'), lhLine(in: 1), lhLine(out: 2001), lhLine(reference: 'FT-2'), lhLine(reference: null), lhLine(description: 'ATM fees')] as $other) {
        expect(LineHash::of($other, 0))->not->toBe($base);
    }
    expect(LineHash::of(lhLine(), 1))->not->toBe($base)
        ->and(LineHash::of(lhLine(reference: 'ft 1'), 0))->toBe($base)
        ->and(LineHash::of(lhLine(description: 'atm FEE'), 0))->toBe($base)
        ->and(LineHash::of(lhLine(balance: 500), 0))->toBe($base);
});

it('counts each line\'s ordinal among the identical lines before it in the file', function (): void {
    $twin = lhLine();
    $other = lhLine(description: 'Service charge');

    expect(LineHash::all([$twin, $other, $twin, $twin]))->toBe([
        LineHash::of($twin, 0),
        LineHash::of($other, 0),
        LineHash::of($twin, 1),
        LineHash::of($twin, 2),
    ])->and(LineHash::all([]))->toBe([]);
});
