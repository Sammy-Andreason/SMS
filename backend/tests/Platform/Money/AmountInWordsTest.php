<?php

declare(strict_types=1);

use App\Platform\Money\AmountInWords;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;

it('writes an amount in words for the receipt', function (): void {
    $words = static fn (int $chhetrum): string => AmountInWords::english(Money::chhetrum($chhetrum));

    expect($words(1_400_000))->toBe('Ngultrum fourteen thousand only')
        ->and($words(1_400_050))->toBe('Ngultrum fourteen thousand and fifty chhetrum only')
        ->and($words(16_800_000))->toBe('Ngultrum one hundred sixty-eight thousand only')
        ->and($words(8_400_000))->toBe('Ngultrum eighty-four thousand only')
        ->and($words(123_456_701))->toBe('Ngultrum one million two hundred thirty-four thousand five hundred sixty-seven and one chhetrum only')
        ->and($words(100))->toBe('Ngultrum one only')
        ->and($words(1_000_000_000))->toBe('Ngultrum ten million only')
        ->and($words(11_900))->toBe('Ngultrum one hundred nineteen only')
        ->and($words(20_000))->toBe('Ngultrum two hundred only')
        ->and($words(99_900))->toBe('Ngultrum nine hundred ninety-nine only')
        ->and($words(2_000))->toBe('Ngultrum twenty only')
        ->and($words(2_100))->toBe('Ngultrum twenty-one only')
        ->and($words(0))->toBe('Ngultrum zero only')
        ->and($words(75))->toBe('Ngultrum zero and seventy-five chhetrum only')
        ->and($words(PHP_INT_MAX))->toStartWith('Ngultrum ninety-two quadrillion two hundred thirty-three trillion');

    // A receipt is never for a negative amount.
    expect(fn () => $words(-100))->toThrow(InvalidAmount::class)
        ->and(fn () => $words(-1))->toThrow(InvalidAmount::class);
});
