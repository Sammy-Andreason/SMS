<?php

declare(strict_types=1);

use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

it('creates an owner with a verified identifier', function () {
    Carbon::setTestNow('2026-11-12 09:00:00');

    expect(Artisan::call('sms:make-owner', ['name' => 'Sam Owner', '--email' => ' Owner@Example.COM ', '--phone' => '17 12 34 56']))->toBe(0);

    $user = User::query()->sole();
    expect($user->display_name)->toBe('Sam Owner')
        ->and($user->is_platform_owner)->toBeTrue();
    expect($user->identifiers()->orderBy('type')->get()->map(fn (UserIdentifier $i): array => [
        $i->type, $i->value, $i->verified_at?->toIso8601String(),
    ])->all())->toBe([
        [IdentifierType::Email, 'owner@example.com', Carbon::now()->toIso8601String()],
        [IdentifierType::Phone, '+97517123456', Carbon::now()->toIso8601String()],
    ]);
});

it('is idempotent when re-run', function () {
    Artisan::call('sms:make-owner', ['name' => 'Sam Owner', '--email' => 'owner@example.com']);
    expect(Artisan::call('sms:make-owner', ['name' => 'Sam Owner', '--email' => 'OWNER@example.com']))->toBe(0);

    expect(User::query()->count())->toBe(1)
        ->and(UserIdentifier::query()->count())->toBe(1);
});

it('flags an existing user who owns the identifier', function () {
    $existing = UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'pema@example.com']);

    expect(Artisan::call('sms:make-owner', ['name' => 'Pema', '--email' => 'pema@example.com', '--phone' => '77123456']))->toBe(0);

    expect(User::query()->count())->toBe(1)
        ->and(User::query()->sole()->is_platform_owner)->toBeTrue()
        ->and(User::query()->sole()->id)->toBe($existing->user_id)
        ->and(UserIdentifier::query()->where('user_id', $existing->user_id)->pluck('value')->sort()->values()->all())
        ->toBe(['+97577123456', 'pema@example.com']);
});

it('refuses unparseable input, a missing contact, and contacts held by two users', function () {
    expect(Artisan::call('sms:make-owner', ['name' => 'X', '--email' => 'not-an-email']))->not->toBe(0);
    expect(Artisan::call('sms:make-owner', ['name' => 'X', '--phone' => '12345']))->not->toBe(0);
    expect(Artisan::call('sms:make-owner', ['name' => 'X', '--email' => '17123456']))->not->toBe(0); // a phone in the email option
    expect(Artisan::call('sms:make-owner', ['name' => 'X']))->not->toBe(0);
    expect(User::query()->count())->toBe(0);

    UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'a@example.com']);
    UserIdentifier::factory()->phone()->create(['value' => '+97517000001']);
    expect(Artisan::call('sms:make-owner', ['name' => 'X', '--email' => 'a@example.com', '--phone' => '17000001']))->not->toBe(0);
    expect(User::query()->where('is_platform_owner', true)->count())->toBe(0);
});

it('never makes the holder of an unverified claim the owner', function () {
    $claim = UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'boss@example.com', 'verified_at' => null]);

    expect(Artisan::call('sms:make-owner', ['name' => 'Real Owner', '--email' => 'boss@example.com']))->toBe(0);

    $owner = User::query()->where('is_platform_owner', true)->sole();
    expect($owner->id)->not->toBe($claim->user_id)
        ->and(User::query()->findOrFail($claim->user_id)->is_platform_owner)->toBeFalse()
        ->and(UserIdentifier::query()->where('value', 'boss@example.com')->sole()->user_id)->toBe($owner->id)
        ->and(UserIdentifier::query()->where('value', 'boss@example.com')->sole()->verified_at)->not->toBeNull();
});

it('cannot be made a platform owner, or merged into another user, by mass assignment', function () {
    $other = User::factory()->create();
    $user = User::query()->create(['display_name' => 'Pema', 'is_platform_owner' => true, 'merged_into_user_id' => $other->id]);
    $user->update(['is_platform_owner' => true, 'merged_into_user_id' => $other->id]);

    expect($user->refresh()->is_platform_owner)->toBeFalse()
        ->and($user->merged_into_user_id)->toBeNull();
});
