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

it('takes a landline only where landlines are asked for (a supplier: E1 review M3)', function () {
    expect(Phone::normalize('02-322456'))->toBeNull()
        ->and(Phone::normalizeWithLandline('02-322456'))->toBe('+9752322456')
        ->and(Phone::normalizeWithLandline('+975 8 271234'))->toBe('+9758271234')
        ->and(Phone::normalizeWithLandline('17123456'))->toBe('+97517123456')
        ->and(preg_match('/'.Phone::STORED_WITH_LANDLINE_PATTERN.'/', '+9752322456'))->toBe(1)
        ->and(preg_match('/'.Phone::STORED_WITH_LANDLINE_PATTERN.'/', '+97517123456'))->toBe(1);
});

it('reads 77 and five digits as a mobile missing a digit, not a landline, unless its 0 is typed (Phase E review, end of plan)', function () {
    expect(Phone::normalizeWithLandline('7712345'))->toBeNull()
        ->and(Phone::normalizeWithLandline('77 123 45'))->toBeNull()
        ->and(Phone::normalizeWithLandline('+975 7712345'))->toBeNull()
        // An area 07 landline is still taken with its leading 0, and other areas as before.
        ->and(Phone::normalizeWithLandline('07-712345'))->toBe('+9757712345')
        ->and(Phone::normalizeWithLandline('7212345'))->toBe('+9757212345')
        ->and(Phone::normalizeWithLandline('2322456'))->toBe('+9752322456');
});

it('refuses what is neither a mobile nor a landline', fn (string|int|null $in) => expect(Phone::normalizeWithLandline($in))->toBeNull())
    ->with(['01-322456', '2322', '232245678', '09-322456', 'abc', '', null, '+16123456']);
