<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Models\DeviceToken;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

it('lists my devices and marks the current one', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $phoneId = (string) Str::uuid();
    $tabletId = (string) Str::uuid();
    $phone = apiSignIn('pema@example.com', $phoneId, 'Pema phone');
    apiSignIn('pema@example.com', $tabletId, 'Pema tablet');

    $data = http()->withToken($phone)->getJson('/api/v1/me/devices')->assertOk()->json('data');

    expect($data)->toBeArray()->toHaveCount(2);
    $byId = apiRowsBy($data, 'device_id');
    expect(array_keys($byId))->toEqualCanonicalizing([$phoneId, $tabletId])
        ->and($byId[$phoneId]['device_name'])->toBe('Pema phone')
        ->and($byId[$phoneId]['current'])->toBeTrue()
        ->and($byId[$tabletId]['device_name'])->toBe('Pema tablet')
        ->and($byId[$tabletId]['current'])->toBeFalse()
        ->and(array_keys($byId[$phoneId]))->toEqualCanonicalizing(['device_id', 'device_name', 'last_used_at', 'created_at', 'current']);
});

it('signs out another of my devices and leaves this one signed in', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $phone = apiSignIn('pema@example.com', (string) Str::uuid());
    $tabletId = (string) Str::uuid();
    $tablet = apiSignIn('pema@example.com', $tabletId);
    $user = PersonalAccessToken::findToken($tablet)?->tokenable;
    expect($user)->toBeInstanceOf(User::class);
    $userId = $user instanceof User ? $user->id : '';
    // The signed-out device's push token goes with it (S11); the phone's stays.
    DeviceToken::factory()->create(['user_id' => $userId, 'device_id' => $tabletId, 'token' => 'tablet-push']);
    DeviceToken::factory()->create(['user_id' => $userId, 'device_id' => (string) Str::uuid(), 'token' => 'phone-push']);

    // An upper-case id names the same device: the token is named by the lower-case uuid.
    http()->withToken($phone)->deleteJson('/api/v1/me/devices/'.strtoupper($tabletId))->assertNoContent();

    expect(PersonalAccessToken::findToken($tablet))->toBeNull()
        ->and(PersonalAccessToken::findToken($phone))->not->toBeNull()
        ->and(DeviceToken::query()->where('user_id', $userId)->pluck('token')->all())->toBe(['phone-push']);

    Auth::forgetGuards();
    http()->withToken($tablet)->getJson('/api/v1/me')->assertStatus(401);
    Auth::forgetGuards();
    http()->withToken($phone)->getJson('/api/v1/me/devices')->assertOk()->assertJsonCount(1, 'data');
});

it('answers 404 for a device id that is not mine', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        Guardian::factory()->withChild()->create(['email' => 'pema@example.com']);
        Guardian::factory()->withChild()->create(['email' => 'dorji@example.com']);
    });
    $mine = apiSignIn('pema@example.com', (string) Str::uuid());
    $theirsId = (string) Str::uuid();
    $theirs = apiSignIn('dorji@example.com', $theirsId);

    foreach ([$theirsId, (string) Str::uuid(), 'not-a-uuid'] as $deviceId) {
        http()->withToken($mine)->deleteJson("/api/v1/me/devices/{$deviceId}")
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'resource.not_found');
    }

    expect(PersonalAccessToken::findToken($theirs))->not->toBeNull();
});
