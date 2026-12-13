<?php

declare(strict_types=1);

use App\Platform\Identity\Models\User;
use App\Platform\Notifications\DevicePlatform;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\PushTokens;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/*
 * PushTokens::register runs again when another registration of the same token commits first and breaks the
 * token's unique index (PushTokenRaceTest shows the real race). Here the violation is made to happen on a set number
 * of saves, to pin how many times it tries: three in all, then the violation is the caller's.
 */

/** Makes the next $times saves of a device token break the unique index; counts every save in $saves. */
function breakTokenSaves(int $times, int &$saves): void
{
    DeviceToken::saving(function () use ($times, &$saves): void {
        $saves++;
        if ($saves <= $times) {
            throw new UniqueConstraintViolationException('pgsql', 'insert into device_tokens', [], new RuntimeException('duplicate key value'));
        }
    });
}

it('runs a registration again after a lost race, up to three times in all', function (): void {
    $user = User::factory()->create();
    $device = (string) Str::uuid7();
    $saves = 0;
    breakTokenSaves(2, $saves);

    app(PushTokens::class)->register($user, $device, 'fcm-token', DevicePlatform::Android, '1.0.0');

    expect($saves)->toBe(3)
        ->and(DeviceToken::query()->where('user_id', $user->id)->pluck('token')->all())->toBe(['fcm-token']);
});

it('gives the violation to the caller after the third lost race', function (): void {
    $user = User::factory()->create();
    $saves = 0;
    breakTokenSaves(3, $saves);

    expect(fn () => app(PushTokens::class)->register($user, (string) Str::uuid7(), 'fcm-token', DevicePlatform::Android, '1.0.0'))
        ->toThrow(UniqueConstraintViolationException::class);
    expect($saves)->toBe(3)
        ->and(DeviceToken::query()->where('user_id', $user->id)->count())->toBe(0);
});
