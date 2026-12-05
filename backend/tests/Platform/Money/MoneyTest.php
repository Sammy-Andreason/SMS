<?php

declare(strict_types=1);

use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Money\RoundingMode;
use Illuminate\Database\Eloquent\Model;

covers(Money::class, MoneyCast::class, RoundingMode::class, InvalidAmount::class);

/**
 * @param  list<int>  $weights
 * @return list<int>
 */
function allocatedChhetrum(Money $amount, array $weights): array
{
    return array_map(fn (Money $part): int => $part->chhetrum, $amount->allocate($weights));
}

it('adds and subtracts without floats', function (): void {
    $a = Money::chhetrum(1_400_050);
    $b = Money::ngultrum(84_000);

    expect($a->plus($b)->chhetrum)->toBe(9_800_050)
        ->and($b->minus($a)->chhetrum)->toBe(6_999_950)
        ->and($a->times(12)->chhetrum)->toBe(16_800_600)
        ->and(Money::zero()->isZero())->toBeTrue()
        ->and($a->isPositive())->toBeTrue()
        ->and(Money::zero()->isPositive())->toBeFalse()
        ->and(Money::chhetrum(1)->isPositive())->toBeTrue()
        ->and(Money::chhetrum(-1)->isPositive())->toBeFalse()
        ->and(Money::sum([$a, $b, Money::chhetrum(1)])->chhetrum)->toBe(9_800_051)
        ->and(Money::sum([])->isZero())->toBeTrue();

    expect($a->compare($b))->toBe(-1)
        ->and($b->compare($a))->toBe(1)
        ->and($a->compare(Money::chhetrum(1_400_050)))->toBe(0)
        ->and($a->equals(Money::chhetrum(1_400_050)))->toBeTrue()
        ->and($a->equals($b))->toBeFalse()
        ->and($a->min($b))->toEqual($a)
        ->and($a->max($b))->toEqual($b)
        ->and($b->min($a))->toEqual($a)
        ->and($b->max($a))->toEqual($b)
        ->and($a->min(Money::chhetrum(1_400_050)))->toEqual($a)
        ->and($a->max(Money::chhetrum(1_400_050)))->toEqual($a);

    // An int that would overflow becomes a float in PHP; Money refuses instead.
    expect(fn () => Money::chhetrum(PHP_INT_MAX)->plus(Money::chhetrum(1)))->toThrow(OverflowException::class)
        ->and(fn () => Money::chhetrum(PHP_INT_MAX)->times(2))->toThrow(OverflowException::class)
        ->and(fn () => Money::ngultrum(PHP_INT_MAX))->toThrow(OverflowException::class)
        ->and(fn () => Money::sum([Money::chhetrum(PHP_INT_MAX), Money::chhetrum(1)]))->toThrow(OverflowException::class);
});

it('rounds a percentage half-up to the ngultrum', function (): void {
    $tuition = Money::ngultrum(14_000);

    // 1,400,000 x 0.333333 = 466,666.2 chhetrum = Nu. 4,666.662, half-up to Nu. 4,667.
    expect($tuition->percentage('0.333333', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(466_700)
        ->and($tuition->percentage('0.333333', RoundingMode::DownNgultrum)->chhetrum)->toBe(466_600)
        ->and($tuition->percentage('0.333333', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(466_666)
        ->and($tuition->percentage('0.250000', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(350_000)
        ->and($tuition->percentage('1', RoundingMode::HalfUpNgultrum))->toEqual($tuition)
        ->and($tuition->percentage('0', RoundingMode::HalfUpNgultrum)->isZero())->toBeTrue();

    // Exactly half goes up; just under half goes down. Rounded once, from the exact product: Nu. 4,666.495
    // would become 4,667 if it were first rounded to the chhetrum (4,666.50).
    expect(Money::chhetrum(1_000)->percentage('0.050000', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(100)
        ->and(Money::chhetrum(999)->percentage('0.050000', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(0)
        ->and(Money::chhetrum(46_664_950)->percentage('0.010000', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(466_600)
        ->and(Money::chhetrum(3)->percentage('0.500000', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(2)
        // Symmetric for a negative amount, as roundTo: half away from zero, down toward zero.
        ->and(Money::chhetrum(-150)->percentage('1', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(-200)
        ->and(Money::chhetrum(-149)->percentage('1', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(-100)
        ->and(Money::chhetrum(-199)->percentage('1', RoundingMode::DownNgultrum)->chhetrum)->toBe(-100)
        ->and(Money::chhetrum(-3)->percentage('0.500000', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(-2);

    expect(Money::chhetrum(1_400_050)->roundTo(RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(1_400_100)
        ->and(Money::chhetrum(1_400_049)->roundTo(RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(1_400_000)
        ->and(Money::chhetrum(1_400_099)->roundTo(RoundingMode::DownNgultrum)->chhetrum)->toBe(1_400_000)
        ->and(Money::chhetrum(1_400_099)->roundTo(RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(1_400_099)
        // Symmetric for a negative amount: half away from zero, down toward zero.
        ->and(Money::chhetrum(-150)->roundTo(RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(-200)
        ->and(Money::chhetrum(-199)->roundTo(RoundingMode::DownNgultrum)->chhetrum)->toBe(-100)
        ->and(Money::chhetrum(-149)->roundTo(RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(-100)
        ->and(Money::chhetrum(-1_400_099)->roundTo(RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(-1_400_099);

    // A rate is a plain decimal of at most six places, never negative, never a float or an exponent.
    foreach (['-0.1', '0.1234567', '1e3', '', 'abc', ' 0.5', '.5', "0.5\n"] as $rate) {
        expect(fn () => $tuition->percentage($rate, RoundingMode::HalfUpNgultrum))->toThrow(InvalidArgumentException::class, null, $rate);
    }
    // The whole int range is money, and nothing past either end of it.
    expect(fn () => Money::chhetrum(PHP_INT_MAX)->percentage('2', RoundingMode::HalfUpChhetrum))->toThrow(OverflowException::class)
        ->and(fn () => Money::chhetrum(PHP_INT_MIN)->percentage('2', RoundingMode::HalfUpChhetrum))->toThrow(OverflowException::class)
        ->and(Money::chhetrum(PHP_INT_MAX)->percentage('1', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(PHP_INT_MAX)
        ->and(Money::chhetrum(PHP_INT_MIN)->percentage('1', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(PHP_INT_MIN)
        // Past 2^53 a float cannot hold every int, so no step may go through one.
        ->and(Money::chhetrum(1_234_567_890_123_456_789)->percentage('1', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(1_234_567_890_123_456_789)
        ->and(Money::chhetrum(1_234_567_890_123_456_789)->percentage('1', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(1_234_567_890_123_456_800);
});

it('takes a rate off an amount, rounding the rest once', function (): void {
    // What is left after a discount, rounded once from the exact product: Nu. 101 at a half off is 50.50, so 51
    // half-up (never 101 less a rounded 51), 50 rounding down, 50.50 to the chhetrum.
    expect(Money::ngultrum(101)->percentageOff('0.5', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(5_100)
        ->and(Money::ngultrum(101)->percentageOff('0.500000', RoundingMode::DownNgultrum)->chhetrum)->toBe(5_000)
        ->and(Money::ngultrum(101)->percentageOff('0.5', RoundingMode::HalfUpChhetrum)->chhetrum)->toBe(5_050)
        // A rate of six places exactly: Nu. 1,000,000 at 0.000001 off is Nu. 999,999.
        ->and(Money::ngultrum(1_000_000)->percentageOff('0.000001', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(99_999_900)
        ->and(Money::ngultrum(14_000)->percentageOff('0', RoundingMode::HalfUpNgultrum)->chhetrum)->toBe(1_400_000)
        ->and(Money::ngultrum(14_000)->percentageOff('1', RoundingMode::HalfUpNgultrum)->isZero())->toBeTrue()
        ->and(Money::ngultrum(14_000)->percentageOff('1.000000', RoundingMode::HalfUpNgultrum)->isZero())->toBeTrue();

    // A rate off is from 0 to 1, of at most six places.
    foreach (['', 'five', '1.5', '-0.1', '1.0000001', '0.1234567', '2', '1.000001', '.5'] as $rate) {
        expect(fn () => Money::ngultrum(100)->percentageOff($rate, RoundingMode::HalfUpNgultrum))->toThrow(InvalidArgumentException::class, null, $rate);
    }
});

it('formats and parses ngultrum', function (): void {
    expect(Money::ngultrum(14_000)->format())->toBe('Nu. 14,000.00')
        ->and(Money::chhetrum(1_234_567_805)->format())->toBe('Nu. 12,345,678.05')
        ->and(Money::chhetrum(5)->format())->toBe('Nu. 0.05')
        ->and(Money::zero()->format())->toBe('Nu. 0.00')
        ->and(Money::chhetrum(-1_400_050)->format())->toBe('-Nu. 14,000.50')
        ->and(Money::ngultrum(14_000)->formatPlain())->toBe('14000.00')
        ->and(Money::chhetrum(-5)->formatPlain())->toBe('-0.05')
        ->and(Money::chhetrum(-1)->format())->toBe('-Nu. 0.01')
        ->and(Money::chhetrum(PHP_INT_MIN)->formatPlain())->toBe('-92233720368547758.08')
        // Short, for an SMS (C13 simplify #11): grouped, no symbol, the chhetrum only when there are some.
        ->and(Money::ngultrum(14_000)->formatShort())->toBe('14,000')
        ->and(Money::chhetrum(1_400_050)->formatShort())->toBe('14,000.50')
        ->and(Money::chhetrum(1_234_567_805)->formatShort())->toBe('12,345,678.05')
        ->and(Money::chhetrum(5)->formatShort())->toBe('0.05')
        ->and(Money::zero()->formatShort())->toBe('0')
        ->and(Money::chhetrum(-1_400_000)->formatShort())->toBe('-14,000');

    expect(Money::parse('14000')->chhetrum)->toBe(1_400_000)
        ->and(Money::parse('14,000')->chhetrum)->toBe(1_400_000)
        ->and(Money::parse('14000.50')->chhetrum)->toBe(1_400_050)
        ->and(Money::parse('14000.5')->chhetrum)->toBe(1_400_050)
        ->and(Money::parse(' 1,400,000.05 ')->chhetrum)->toBe(140_000_005)
        // Lakh grouping, as many Bhutanese clerks write it, reads the same.
        ->and(Money::parse('1,40,000')->chhetrum)->toBe(14_000_000)
        ->and(Money::parse('0')->isZero())->toBeTrue()
        ->and(Money::parse('014000')->chhetrum)->toBe(1_400_000)
        ->and(Money::parse(Money::chhetrum(1_234_567_805)->formatPlain())->chhetrum)->toBe(1_234_567_805);

    foreach (['', ' ', '-5', '14000.505', '14k', 'Nu. 14', '1,4,000', '14,0000', '1,400,00', ',14', '14,', '14.', '.5', '1e3', "14\n5", '99999999999999999',
        // Only spaces are trimmed here; the form trims other whitespace before it parses, and a NUL is never text.
        "14000\n", "14000\r\n", "\t14000\x0B", "14000\0", "\x0014000", "\f14000"] as $typed) {
        expect(fn () => Money::parse($typed))->toThrow(InvalidAmount::class, null, $typed);
    }
});

it('refuses a negative result from minus', function (): void {
    expect(fn () => Money::chhetrum(100)->minus(Money::chhetrum(101)))->toThrow(InvalidAmount::class);

    expect(Money::chhetrum(100)->minusAllowingNegative(Money::chhetrum(101))->chhetrum)->toBe(-1)
        ->and(Money::chhetrum(100)->minus(Money::chhetrum(100))->isZero())->toBeTrue();
});

it('gives an amount without its sign', function (): void {
    expect(Money::chhetrum(-150)->abs()->chhetrum)->toBe(150)
        ->and(Money::chhetrum(150)->abs()->chhetrum)->toBe(150)
        ->and(Money::zero()->abs()->isZero())->toBeTrue();
});

it('allocates an amount into parts without losing a chhetrum', function (): void {
    expect(allocatedChhetrum(Money::chhetrum(100), [1, 1, 1]))->toBe([34, 33, 33])
        ->and(allocatedChhetrum(Money::chhetrum(101), [1, 1, 1]))->toBe([34, 34, 33])
        ->and(allocatedChhetrum(Money::ngultrum(168_000), [1, 1]))->toBe([8_400_000, 8_400_000])
        ->and(allocatedChhetrum(Money::chhetrum(5), [0, 1, 1]))->toBe([0, 3, 2])
        ->and(allocatedChhetrum(Money::chhetrum(1_000), [7, 2, 1]))->toBe([700, 200, 100])
        ->and(allocatedChhetrum(Money::zero(), [1, 2]))->toBe([0, 0])
        ->and(allocatedChhetrum(Money::chhetrum(PHP_INT_MAX), [PHP_INT_MAX, 1]))->toBe([PHP_INT_MAX, 0])
        // A share whose product overflows, with weights whose total does not, is worked in bcmath too.
        ->and(allocatedChhetrum(Money::chhetrum(PHP_INT_MAX), [2, 1]))->toBe([6_148_914_691_236_517_205, 3_074_457_345_618_258_602]);

    // Whatever the weights, the parts add back to the whole.
    mt_srand(20261115);
    for ($run = 0; $run < 200; $run++) {
        $amount = Money::chhetrum(mt_rand(0, 100_000_000));
        $weights = array_map(fn (): int => mt_rand(0, 50), range(1, mt_rand(1, 12)));
        $weights[0] += 1;
        expect(Money::sum($amount->allocate($weights)))->toEqual($amount);
    }

    expect(fn () => Money::chhetrum(100)->allocate([]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::chhetrum(100)->allocate([0, 0]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::chhetrum(100)->allocate([1, -1, 2]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::chhetrum(-100)->allocate([1, 1]))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::chhetrum(-1)->allocate([1, 1]))->toThrow(InvalidAmount::class);
});

it('casts a bigint column to Money and back', function (): void {
    $cast = new MoneyCast;
    $model = new class extends Model {};

    expect($cast->get($model, 'amount', 1_400_000, []))->toEqual(Money::ngultrum(14_000))
        ->and($cast->get($model, 'amount', '1400000', []))->toEqual(Money::ngultrum(14_000))
        ->and($cast->get($model, 'amount', null, []))->toBeNull()
        ->and($cast->set($model, 'amount', Money::chhetrum(5), []))->toBe(5)
        ->and($cast->set($model, 'amount', null, []))->toBeNull();

    // A bare number is not money: the caller says which unit it means.
    expect(fn () => $cast->set($model, 'amount', 1_400_000, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $cast->get($model, 'amount', '14000.50', []))->toThrow(UnexpectedValueException::class);
});
