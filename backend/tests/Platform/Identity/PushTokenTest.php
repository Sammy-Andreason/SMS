<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/**
 * PUT this device's push token with $token (the API token).
 *
 * @param  array<mixed>  $body
 * @return TestResponse<Response>
 */
function putPushToken(string $token, array $body): TestResponse
{
    // A fresh guard per call: the test app keeps the user the previous request's token resolved.
    Auth::forgetGuards();

    return http()->withToken($token)->putJson('/api/v1/me/devices/current/push-token', $body);
}

function userOfToken(string $token): User
{
    $user = PersonalAccessToken::findToken($token)?->tokenable;

    return $user instanceof User ? $user : throw new LogicException('No user for the token.');
}

/** @return list<array{user_id: string, device_id: string, token: string, platform: string|null, app_version: string|null}> */
function deviceTokenRows(): array
{
    return array_values(DeviceToken::query()->orderBy('user_id')->orderBy('device_id')->get()
        ->map(fn (DeviceToken $row): array => [
            'user_id' => $row->user_id,
            'device_id' => $row->device_id,
            'token' => $row->token,
            'platform' => $row->platform?->value,
            'app_version' => $row->app_version,
        ])->all());
}

it('registers this device\'s push token and moves a token another device row held', function (): void {
    [$a] = twoSchools();
    $pemaGuardian = inSchool($a, fn (): Guardian => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $karmaGuardian = inSchool($a, fn (): Guardian => Guardian::factory()->withChild()->create(['email' => 'karma@example.com']));
    $pemaDevice = (string) Str::uuid();
    $pema = apiSignIn('pema@example.com', $pemaDevice);
    $pemaUser = userOfToken($pema);

    putPushToken($pema, ['token' => 'fcm-one', 'platform' => 'android', 'app_version' => '1.0.0'])->assertNoContent();
    expect(deviceTokenRows())->toBe([
        ['user_id' => $pemaUser->id, 'device_id' => $pemaDevice, 'token' => 'fcm-one', 'platform' => 'android', 'app_version' => '1.0.0'],
    ]);

    // A new token for the same device replaces it (one row per user and device), and last_seen_at moves.
    Carbon::setTestNow(now()->addHour());
    putPushToken($pema, ['token' => 'fcm-two', 'platform' => 'android', 'app_version' => '1.0.1'])->assertNoContent();
    $row = DeviceToken::query()->sole();
    expect($row->token)->toBe('fcm-two')
        ->and($row->app_version)->toBe('1.0.1')
        ->and($row->last_seen_at->diffInSeconds(now(), true))->toBeLessThan(5.0);

    // A shared phone: Karma signs in on it (a new Sanctum token, another user) and registers the same FCM token.
    // The token moves: Pema's row is cleared, so the phone is pushed once, and never Pema's notices again (S120).
    $karmaDevice = (string) Str::uuid();
    $karma = apiSignIn('karma@example.com', $karmaDevice);
    $karmaUser = userOfToken($karma);
    putPushToken($karma, ['token' => 'fcm-two', 'platform' => 'ios', 'app_version' => '2.0.0'])->assertNoContent();

    expect(deviceTokenRows())->toBe([
        ['user_id' => $karmaUser->id, 'device_id' => $karmaDevice, 'token' => 'fcm-two', 'platform' => 'ios', 'app_version' => '2.0.0'],
    ]);

    // What that means for a push: a notice to Pema reaches no phone; one to Karma reaches the phone once.
    Fixtures::enableNotifications();
    $notice = new AppNotice('Absence', 'Marked absent today.', 'attendance.day', (string) Str::uuid7());
    inSchool($a, fn () => app(Notifier::class)->notify('notice.ping', new Recipient('guardian', $pemaGuardian->id), $notice));
    expect(fakePush()->sent())->toBe([]);
    inSchool($a, fn () => app(Notifier::class)->notify('notice.ping', new Recipient('guardian', $karmaGuardian->id), $notice));
    expect(array_column(fakePush()->sent(), 'token'))->toBe(['fcm-two']);

    // Another of the same user's devices holding it (a reinstall under a new sign-in) loses it too.
    $tabletDevice = (string) Str::uuid();
    $tablet = apiSignIn('karma@example.com', $tabletDevice);
    putPushToken($tablet, ['token' => 'fcm-two', 'platform' => 'ios', 'app_version' => '2.0.0'])->assertNoContent();
    expect(array_column(deviceTokenRows(), 'device_id'))->toBe([$tabletDevice]);

    // Another token of another device is untouched.
    putPushToken($pema, ['token' => 'fcm-three', 'platform' => 'android', 'app_version' => '1.0.1'])->assertNoContent();
    expect(DeviceToken::query()->count())->toBe(2);
});

// Phase A M4: a shared phone where the first user never signed out. The second user's sign-in on that install takes
// the phone from the first user's push row at once, even if the second never registers a push token.
it('drops another user\'s push row for this install when someone signs in on it', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'karma@example.com']));
    $phone = (string) Str::uuid();
    $pema = apiSignIn('pema@example.com', $phone);
    putPushToken($pema, ['token' => 'fcm-pema', 'platform' => 'android', 'app_version' => '1.0.0'])->assertNoContent();
    // Pema's other phone keeps its push row.
    $other = (string) Str::uuid();
    putPushToken(apiSignIn('pema@example.com', $other), ['token' => 'fcm-pema-2', 'platform' => 'android', 'app_version' => '1.0.0'])->assertNoContent();

    // Pema signing in again on the same phone keeps her own row.
    apiSignIn('pema@example.com', $phone);
    expect(array_column(deviceTokenRows(), 'token'))->toEqualCanonicalizing(['fcm-pema', 'fcm-pema-2']);

    apiSignIn('karma@example.com', strtoupper($phone));

    expect(array_column(deviceTokenRows(), 'token'))->toBe(['fcm-pema-2']);
});

it('checks the push token body', function (array $body): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    putPushToken($token, $body)->assertUnprocessable()->assertJsonPath('code', 'validation.failed');
    expect(DeviceToken::query()->count())->toBe(0);
})->with([
    'no token' => [['platform' => 'android', 'app_version' => '1.0.0']],
    'token too long' => [['token' => str_repeat('a', 4097), 'platform' => 'android', 'app_version' => '1.0.0']],
    'unknown platform' => [['token' => 'fcm-one', 'platform' => 'web', 'app_version' => '1.0.0']],
    'no app version' => [['token' => 'fcm-one', 'platform' => 'ios']],
]);

it('takes a token of 4096 characters', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    putPushToken($token, ['token' => str_repeat('a', 4096), 'platform' => 'android', 'app_version' => '1.0.0'])->assertNoContent();
    expect(DeviceToken::query()->sole()->token)->toHaveLength(4096);
});

it('answers 401 signed out and 404 with no device token behind the request', function (): void {
    http()->putJson('/api/v1/me/devices/current/push-token', ['token' => 'x', 'platform' => 'ios', 'app_version' => '1'])
        ->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    http()->putJson('/api/v1/me/devices/current/push-token', ['token' => 'x', 'platform' => 'ios', 'app_version' => '1'])
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    expect(DeviceToken::query()->count())->toBe(0);
});

it('drops this device\'s push token when it signs out', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $phone = apiSignIn('pema@example.com', (string) Str::uuid());
    $tabletDevice = (string) Str::uuid();
    $tablet = apiSignIn('pema@example.com', $tabletDevice);
    putPushToken($phone, ['token' => 'fcm-phone', 'platform' => 'android', 'app_version' => '1.0.0'])->assertNoContent();
    putPushToken($tablet, ['token' => 'fcm-tablet', 'platform' => 'android', 'app_version' => '1.0.0'])->assertNoContent();

    Auth::forgetGuards();
    http()->withToken($phone)->postJson('/api/v1/auth/logout')->assertNoContent();

    expect(array_column(deviceTokenRows(), 'token'))->toBe(['fcm-tablet']);
});
