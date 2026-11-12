<?php

declare(strict_types=1);

use App\Platform\Identity\Phone;

it('normalizes', fn (string|int|float $in) => expect(Phone::normalize($in))->toBe('+97517123456'))
    ->with(['17.12.34.56', '17123456', '17 12 34 56', '17-123-456', '+97517123456', '975 17123456', '0097517123456', '(17) 123.456', '17123456.0', 17123456.0, 17123456]);

it('accepts TashiCell and 16 prefix', function () {
    expect(Phone::normalize('77123456'))->toBe('+97577123456')
        ->and(Phone::normalize('16123456'))->toBe('+97516123456');
});

it('rejects junk', fn (string|int|float|null $in) => expect(Phone::normalize($in))->toBeNull())
    ->with(['1234', '02123456', '171234567', 'abc', '', null, '+97517', '17123456x', 1.5, NAN, INF, -17123456, '++97517123456', '+16123456', '+17123456']);

it('keeps zeros inside dotted numbers', function () {
    expect(Phone::normalize('77.123.400'))->toBe('+97577123400')
        ->and(Phone::normalize('17.12.34.00'))->toBe('+97517123400')
        ->and(Phone::normalize('17.123.000'))->toBe('+97517123000')
        ->and(Phone::normalize('17123400.0'))->toBe('+97517123400');
});
