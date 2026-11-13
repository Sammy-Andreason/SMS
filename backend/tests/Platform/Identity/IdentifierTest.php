<?php

declare(strict_types=1);

use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentifierType;

it('parses a mixed-case email to lowercase', function () {
    $id = Identifier::parse('  Pema.Dorji@Example.COM ') ?? throw new RuntimeException('Expected an identifier.');

    expect($id->type)->toBe(IdentifierType::Email)
        ->and($id->value)->toBe('pema.dorji@example.com');
});

it('parses any phone format to E.164', function (string $raw) {
    $id = Identifier::parse($raw) ?? throw new RuntimeException('Expected an identifier.');

    expect($id->type)->toBe(IdentifierType::Phone)
        ->and($id->value)->toBe('+97517123456');
})->with(['17123456', '17 12 34 56', '+975-17-123-456', '0097517123456']);

it('returns null for something that is neither', function (string $raw) {
    expect(Identifier::parse($raw))->toBeNull();
})->with(['', 'hello', 'not@an@email', '@', '1234', 'a@b']);

it('refuses an email longer than 254 characters and accepts one of exactly 254', function () {
    $email254 = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 61);

    expect(strlen($email254))->toBe(254)
        ->and(Identifier::parse($email254))->not->toBeNull()
        ->and(Identifier::parse($email254.'c'))->toBeNull()
        ->and(Identifier::parse(str_repeat('a', 300).'@example.com'))->toBeNull();
});

it('normalises an email the one way every caller uses', function () {
    expect(Identifier::normalizeEmail('  Pema@Example.COM '))->toBe('pema@example.com')
        ->and(Identifier::normalizeEmail('not-an-email'))->toBeNull()
        ->and(Identifier::normalizeEmail(''))->toBeNull()
        ->and(Identifier::normalizeEmail("pema@example.com\t"))->toBe('pema@example.com')
        ->and(Identifier::normalizeEmail('pe ma@example.com'))->toBeNull()
        ->and(Identifier::normalizeEmail(str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 62)))->toBeNull();

    // parse() and the staff form agree, because both call it.
    expect(Identifier::parse(' Pema@Example.com ')?->value)->toBe(Identifier::normalizeEmail(' Pema@Example.com '));
});
