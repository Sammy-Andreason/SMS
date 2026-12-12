<?php

declare(strict_types=1);

use App\Platform\Identity\Phone;

/*
 * Phone::normalizeAny (website plan W11, N11, N23): the number a visitor of a school's website types on a form. A Bhutan
 * mobile or landline is stored as normalizeWithLandline stores it; a number from abroad written with + or 00 is stored
 * with +; 9 to 15 digits typed without a country code are kept as typed (N23); 7 or 8 digits typed without one that are
 * not a Bhutan number are refused, as a mistyped Bhutan number (WR104, owner decision 2026-12-12), and so is a number
 * written with +975 or 00975 that is not one (WR107); isMistypedBhutan says so. Everything stored matches
 * STORED_ANY_PATTERN, the database CHECK.
 */

it('normalises Bhutan mobiles and landlines, +44 and 0044 numbers, keeps 9812345678 as typed, and refuses letters, too few digits, a short number without a country code and a +975 number that is not a Bhutan one', function (): void {
    $stored = [
        // Bhutan, as normalizeWithLandline stores it.
        '17123456' => '+97517123456',
        '+975 17 12 34 56' => '+97517123456',
        '0097577123456' => '+97577123456',
        '02-322456' => '+9752322456',
        '+975 8 271234' => '+9758271234',
        '2322456' => '+9752322456',
        '07-712345' => '+9757712345',
        '1712 3456' => '+97517123456',
        '77 12 34 56' => '+97577123456',
        '16123456' => '+97516123456',
        // From abroad, with + or 00: stored with +; spaces, dots, dashes and brackets ignored.
        '+44 20 7946 0958' => '+442079460958',
        '0044 (20) 7946-0958' => '+442079460958',
        '+91 98123 45678' => '+919812345678',
        '+1.212.555.0100' => '+12125550100',
        // Typed without a country code: 9 to 15 digits, kept as typed (digits only, no +; N23: staff may have to guess
        // its country).
        '9812345678' => '9812345678',
        '98123 45678' => '9812345678',
        '07946 095812' => '07946095812',
        '123456789' => '123456789',
        '123456789012345' => '123456789012345',
        // 975 typed without + or 00 is not read as a country code here: 10 digits may be an Indian mobile (WR107).
        '9751712345' => '9751712345',
        '975 171234567' => '975171234567',
        // With another country code, 7 to 15 digits.
        '+1712345' => '+1712345',
        '+99123456' => '+99123456',
        '0099123456' => '+99123456',
    ];

    foreach ($stored as $typed => $expected) {
        expect(Phone::normalizeAny($typed))->toBe($expected, (string) $typed)
            ->and(Phone::isMistypedBhutan($typed))->toBeFalse((string) $typed)
            ->and(preg_match('/'.Phone::STORED_ANY_PATTERN.'/', $expected))->toBe(1, $expected);
    }

    // 7 or 8 digits typed without a country code that are not a Bhutan mobile or landline: a mistyped Bhutan number far
    // more often than one from abroad (WR104). Refused, and isMistypedBhutan tells the form to say so.
    foreach (['1712345', '77 12345', '7712345', '1812 3456', '99123456', '12345678', '0123456', '(181) 234-56', 17123450 / 10, '00123456'] as $short) {
        expect(Phone::normalizeAny($short))->toBeNull(var_export($short, true))
            ->and(Phone::isMistypedBhutan($short))->toBe($short !== '00123456', var_export($short, true));
    }

    // Written with the Bhutan country code (+975 or 00975) but not a Bhutan mobile or landline: a digit missing or one
    // too many, or too few to be any number (WR107). Refused, and isMistypedBhutan says so.
    foreach (['+975 1712345', '00975 1712345', '+975 171234567', '+975-1712-3456-7', '+975 12', '0097512', '+975', '00975', '+97577 12345'] as $mistyped) {
        expect(Phone::normalizeAny($mistyped))->toBeNull($mistyped)
            ->and(Phone::isMistypedBhutan($mistyped))->toBeTrue($mistyped);
    }

    // Numbers as a spreadsheet or a JSON body might hand them over.
    expect(Phone::normalizeAny(17123456))->toBe('+97517123456')
        ->and(Phone::normalizeAny(9812345678))->toBe('9812345678')
        ->and(Phone::normalizeAny(9812345678.0))->toBe('9812345678');

    foreach ([
        null, '', '   ', 'abc', '17123456x', 'call me', '98123 4567 ext 2',
        // Too few digits, with or without a country code, and too many.
        '12345', '+44 1234', '0044 1234', '1234567890123456', '+1234567890123456',
        '123456', '+0975 17123456', '+975 17123456 x',
        // A + anywhere but first, two of them, or a + then 00.
        '44+2079460958', '++442079460958', '+0044 2079460958',
        // A negative or fractional number.
        -9812345678, 1.5, NAN, INF,
    ] as $junk) {
        expect(Phone::normalizeAny($junk))->toBeNull(var_export($junk, true))
            ->and(Phone::isMistypedBhutan($junk))->toBeFalse(var_export($junk, true));
    }
});

it('reads a number as a spreadsheet or a person might hand it over: signs, spaces round a +, and a doubled country code', function (): void {
    // A negative whole number is refused, never read as its digits, as a float too.
    expect(Phone::normalize(-17123456.0))->toBeNull()
        ->and(Phone::normalizeWithLandline(-2322456.0))->toBeNull()
        ->and(Phone::normalizeAny(-9812345678.0))->toBeNull()
        // Spaces round the whole number go before anything else is read.
        ->and(Phone::normalizeAny(" +44 20 7946 0958 \t"))->toBe('+442079460958')
        ->and(Phone::normalize(' 17123456.0 '))->toBe('+97517123456')
        // A space inside the country code is a separator like any other.
        ->and(Phone::normalize('+ 975 17 12 34 56'))->toBe('+97517123456')
        // The country code is taken off once: 975 typed twice is not a Bhutan number.
        ->and(Phone::normalize('0097597517123456'))->toBeNull()
        ->and(Phone::normalize('97597517123456'))->toBeNull();
});
