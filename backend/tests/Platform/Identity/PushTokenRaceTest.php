<?php

declare(strict_types=1);

use App\Platform\Identity\Models\User;
use App\Platform\Notifications\DevicePlatform;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\PushTokens;
use Illuminate\Support\Str;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * Two registrations of one FCM token at once (A8-m1), on two real connections outside the test's wrapping transaction.
 * The other process has registered the token for its own user and device and has not committed; this one must wait,
 * then take the token over (the latest registration wins, S120), not fail on the token's unique index.
 */
it('lets the later of two simultaneous registrations of one push token take it, without an error', function (bool $sameDevice): void {
    $users = [];
    $holder = null;

    try {
        RaceConnection::open();
        $users[] = $theirs = User::factory()->create();
        $users[] = $mine = $sameDevice ? $theirs : User::factory()->create();
        $token = 'fcm-'.Str::random(40);
        $theirDevice = (string) Str::uuid7();
        $myDevice = $sameDevice ? $theirDevice : (string) Str::uuid7();

        $holder = RaceHolder::start('push_token_race_holder', <<<'PHP'
            $pdo->prepare("insert into device_tokens (id, user_id, device_id, token, platform, app_version, last_seen_at, created_at, updated_at)
                values (?, ?, ?, ?, 'android', '1.0.0', now(), now(), now())")
                ->execute([$c['id'], $c['user'], $c['device'], $c['token']]);
            PHP, ['school' => (string) Str::uuid7(), 'id' => (string) Str::uuid7(), 'user' => $theirs->id, 'device' => $theirDevice, 'token' => $token]);

        $started = microtime(true);
        app(PushTokens::class)->register($mine, $myDevice, $token, DevicePlatform::Ios, '2.0.0');
        $waited = microtime(true) - $started;
        $holder->output();

        $rows = DeviceToken::query()->where('token', $token)->get();
        expect($waited)->toBeGreaterThan(0.3) // it waited for the other registration's commit
            ->and($rows)->toHaveCount(1)
            ->and($rows->first()?->user_id)->toBe($mine->id)
            ->and($rows->first()?->device_id)->toBe($myDevice)
            ->and($rows->first()?->app_version)->toBe('2.0.0');
    } finally {
        $holder?->close();
        foreach ($users as $user) {
            DeviceToken::query()->where('user_id', $user->id)->delete();
        }
        collect($users)->unique('id')->each(fn (User $user) => $user->delete());
        RaceConnection::close(null, fn () => null);
    }
})->with([
    'two users on one phone' => [false],
    'one device registering twice' => [true],
]);
