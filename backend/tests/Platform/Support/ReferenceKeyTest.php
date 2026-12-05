<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\BankRefKey;
use App\Platform\Support\ReferenceKey;

// The one rule a bank journal number, a cheque number or a transfer reference is compared by (plan M2, E3): what was
// typed, trimmed, upper-cased, with every space and dash taken out; nothing typed is no key.

it("reads 'fts-12 345' and 'FTS12345' as the same number", function (): void {
    expect(ReferenceKey::of('fts-12 345'))->toBe('FTS12345')
        ->and(ReferenceKey::of('FTS12345'))->toBe('FTS12345')
        ->and(ReferenceKey::of("  ab\u{2013}12\t34 "))->toBe('AB1234')
        ->and(ReferenceKey::of(null))->toBeNull()
        ->and(ReferenceKey::of(''))->toBeNull()
        ->and(ReferenceKey::of(' - '))->toBeNull()
        // Fees' bank journal numbers are keyed by the same rule.
        ->and(BankRefKey::normalise('fts-12 345'))->toBe(ReferenceKey::of('FTS12345'));
});
