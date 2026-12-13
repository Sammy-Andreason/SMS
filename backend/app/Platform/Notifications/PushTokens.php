<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Models\DeviceToken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registers a device's FCM token (PUT /api/v1/me/devices/current/push-token). One row per user and device (S11), and
 * one device row per FCM token (S120): FCM tokens are per app install, so a token another row holds (the same phone
 * signed in by someone else, or the same user's old sign-in on it) is moved here. The phone is then pushed once,
 * and only for whoever registered last; never the notices of a user who signed in before on a shared phone.
 */
final class PushTokens
{
    /** How many times a registration runs when another one of the same token commits first. */
    private const int ATTEMPTS = 3;

    /**
     * Two registrations of one token at once (two users on a shared phone, A8-m1): the second waits on the first's
     * uncommitted row and then breaks the token's unique index. It runs again, now seeing the first's row, and moves
     * the token to itself: the later registration wins, as S120 says, and the app never sees a 500.
     */
    public function register(User $user, string $deviceId, string $token, DevicePlatform $platform, string $appVersion): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->registerOnce($user, $deviceId, $token, $platform, $appVersion);

                return;
            } catch (UniqueConstraintViolationException $violation) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $violation;
                }
            }
        }
    }

    private function registerOnce(User $user, string $deviceId, string $token, DevicePlatform $platform, string $appVersion): void
    {
        DB::transaction(function () use ($user, $deviceId, $token, $platform, $appVersion): void {
            DeviceToken::query()
                ->where('token', $token)
                ->where(fn ($held) => $held->where('user_id', '!=', $user->id)->orWhere('device_id', '!=', $deviceId))
                ->delete();

            DeviceToken::query()->updateOrCreate(
                ['user_id' => $user->id, 'device_id' => $deviceId],
                ['token' => $token, 'platform' => $platform, 'app_version' => $appVersion, 'last_seen_at' => now()],
            );
        });
    }

    /**
     * Drops every other user's push token on the install $deviceId: $user has just signed in on it (Phase A M4). A
     * shared phone whose earlier user never signed out stops getting that user's pushes at once, even if $user never
     * registers a push token of their own.
     */
    public function signedIn(User $user, string $deviceId): void
    {
        // Only from AuthController::verifyCode, whose rules require device_id to be a uuid (the column's type).
        DeviceToken::query()->where('device_id', $deviceId)->where('user_id', '!=', $user->id)->delete();
    }

    /** Drops the push token of $user's device $deviceId (the device signed out). */
    public function forget(User $user, string $deviceId): void
    {
        // device_id is a uuid column: a token not named by a device id (none the app makes) holds no push token.
        if (! Str::isUuid($deviceId)) {
            return;
        }

        DeviceToken::query()->where('user_id', $user->id)->where('device_id', $deviceId)->delete();
    }
}
