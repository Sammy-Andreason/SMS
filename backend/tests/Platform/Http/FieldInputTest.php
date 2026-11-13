<?php

declare(strict_types=1);

use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;

it('trims text, treats blank as none and refuses what is not text', function (): void {
    $invalid = new FieldError('name', 'x.invalid');

    expect(FieldInput::text('  Pema ', $invalid))->toBe('Pema')
        ->and(FieldInput::text('   ', $invalid))->toBeNull()
        ->and(FieldInput::text(null, $invalid))->toBeNull()
        ->and(fn () => FieldInput::text(['Pema'], $invalid))->toThrow($invalid);
});

it('refuses text longer than its maximum, counted in characters after trimming', function (): void {
    $invalid = new FieldError('name', 'x.invalid');

    expect(FieldInput::text(str_repeat('ད', 255).'  ', $invalid))->toBe(str_repeat('ད', 255))
        ->and(fn () => FieldInput::text(str_repeat('a', 256), $invalid))->toThrow($invalid)
        ->and(FieldInput::text(str_repeat('a', 32), $invalid, 32))->toBe(str_repeat('a', 32))
        ->and(fn () => FieldInput::text(str_repeat('a', 33), $invalid, 32))->toThrow($invalid);
});

it('reads a boolean the way a form or JSON sends it, and refuses anything else', function (): void {
    $invalid = new FieldError('archived', 'x.invalid');

    foreach ([true, '1', 'true', 1] as $yes) {
        expect(FieldInput::bool($yes, $invalid))->toBeTrue();
    }
    foreach ([false, '0', 'false', 0] as $no) {
        expect(FieldInput::bool($no, $invalid))->toBeFalse();
    }
    foreach (['yes please', 'archived', 2, null, []] as $junk) {
        expect(fn () => FieldInput::bool($junk, $invalid))->toThrow($invalid);
    }
});
