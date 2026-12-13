<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;

/*
 * Every parent has an email (owner, 2026-12-12): the app signs a parent in with a code sent to it. SaveGuardian
 * refuses any save that leaves the guardian without one, and the import refuses a slot with no email. Guardians
 * already stored without one are left as they are until someone edits them.
 */

it('refuses a new guardian without an email in words', function (): void {
    [$a] = twoSchools();

    $error = guardianError($a, ['name' => 'Karma Dorji', 'phone' => '17112233']);

    expect($error?->field)->toBe('email')
        ->and($error?->messageKey)->toBe('people.guardian.email_required')
        ->and(__('people.guardian.email_required'))->toBe("Add the parent's email. The app signs in with a code sent to it.")
        ->and(guardianError($a, ['name' => 'Karma Dorji', 'phone' => '17112233', 'email' => '  ']))->not->toBeNull()
        ->and(inSchool($a, fn (): int => Guardian::query()->count()))->toBe(0);
});

it('refuses editing an existing guardian without an email until one is added', function (): void {
    [$a] = twoSchools();
    $old = inSchool($a, fn (): Guardian => Guardian::factory()->create(['name' => 'Karma Dorji', 'phone' => '+97517112233']));

    $error = guardianError($a, ['occupation' => 'Farmer'], $old);
    expect($error?->field)->toBe('email')
        ->and($error?->messageKey)->toBe('people.guardian.email_required')
        ->and(inSchool($a, fn (): ?string => Guardian::query()->find($old->id)?->occupation))->toBeNull();

    $saved = saveGuardian($a, ['occupation' => 'Farmer', 'email' => 'Karma@Example.com'], inSchool($a, fn (): Guardian => Guardian::query()->findOrFail($old->id)));
    expect($saved->email)->toBe('karma@example.com')->and($saved->occupation)->toBe('Farmer');

    // An email once given cannot be blanked again.
    expect(guardianError($a, ['email' => ''], $saved)?->messageKey)->toBe('people.guardian.email_required');
});

it('refuses a guardian matched by phone onto a record with no email when none is given', function (): void {
    [$a] = twoSchools();
    $old = inSchool($a, fn (): Guardian => Guardian::factory()->create(['name' => 'Karma Dorji', 'phone' => '+97517112233']));

    expect(guardianError($a, ['name' => 'Karma', 'phone' => '17112233'])?->messageKey)->toBe('people.guardian.email_required');

    // Given an email, the match is reused and the email filled in.
    $reused = saveGuardian($a, ['name' => 'Karma', 'phone' => '17112233', 'email' => 'karma@example.com']);
    expect($reused->id)->toBe($old->id)->and($reused->email)->toBe('karma@example.com');
});

it('accepts a guardian reused by email', function (): void {
    [$a] = twoSchools();
    $first = saveGuardian($a, ['name' => 'Dechen Wangmo', 'email' => 'dechen@example.com']);

    $again = saveGuardian($a, ['name' => 'Dechen W.', 'email' => 'Dechen@Example.com', 'phone' => '17445566']);

    expect($again->id)->toBe($first->id)
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and($again->phone)->toBe('+97517445566');
});

it('leaves existing guardians without email untouched until edited', function (): void {
    [$a] = twoSchools();
    $link = inSchool($a, fn (): GuardianStudent => GuardianStudent::factory()->create());

    $guardian = inSchool($a, fn (): ?Guardian => Guardian::query()->find($link->guardian_id));

    // No data migration fills or refuses them: they stay, and stay linked, until someone saves them.
    expect($guardian)->not->toBeNull()
        ->and($guardian?->email)->toBeNull()
        ->and(inSchool($a, fn (): int => GuardianStudent::query()->current()->count()))->toBe(1);
});
