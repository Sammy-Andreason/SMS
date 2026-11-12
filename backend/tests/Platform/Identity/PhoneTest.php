<?php

declare(strict_types=1);

use App\Platform\Identity\Phone;

it('normalizes', fn (string|int|float $in) => expect(Phone::normalize($in))->toBe('+97517123456'))
    ->with(['17123456', '17 12 34 56', '17-123-456', '+97517123456', '975 17123456', '0097517123456', '(17) 123.456', '17123456.0', 17123456.0, 17123456]);

it('accepts TashiCell and 16 prefix', function () {
    expect(Phone::normalize('77123456'))->toBe('+97577123456')
        ->and(Phone::normalize('16123456'))->toBe('+97516123456');
});

it('rejects junk and never throws', fn (string|int|float|null $in) => expect(Phone::normalize($in))->toBeNull())
    ->with(['1234', '02123456', '171234567', 'abc', '', null, '+97517', '17123456x', 1.5, NAN, INF, -17123456, '++97517123456']);
