<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\DevicePlatform;
use App\Platform\Notifications\PushTokens;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/** PUT /api/v1/me/devices/current/push-token: the FCM token of the device this request came from. */
#[Group('Me')]
final class PushTokenController
{
    /** The longest FCM registration token taken (they are about 160 characters today). */
    public const int TOKEN_MAX = 4096;

    public const int APP_VERSION_MAX = 50;

    public function __construct(private readonly PushTokens $tokens) {}

    /**
     * Register this device's push token.
     *
     * Saves the FCM registration token of the device this request is signed in on, replacing the one it had. A token
     * that another device row holds (the same phone signed in by someone else before) is moved to this one, so a
     * phone gets each push once and only for whoever registered it last. Call it after each sign-in and whenever FCM
     * gives the app a new token. A request not made with a device's sign-in token answers 404.
     *
     * @throws Problem 404 resource.not_found
     */
    public function update(Request $request): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $request->validate([
            'token' => ['required', 'string', 'max:'.self::TOKEN_MAX],
            'platform' => ['required', 'string', Rule::enum(DevicePlatform::class)],
            'app_version' => ['required', 'string', 'max:'.self::APP_VERSION_MAX],
        ]);

        $deviceId = self::deviceId($user->currentAccessToken()) ?? throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);

        $this->tokens->register(
            $user,
            $deviceId,
            $request->string('token')->value(),
            DevicePlatform::from($request->string('platform')->value()),
            $request->string('app_version')->value(),
        );

        return response()->noContent();
    }

    /**
     * The device id of the request's token: the name of a Sanctum personal access token (S119). Sanctum declares the
     * token a PersonalAccessToken, but a session or a transient token (Sanctum::actingAs) is something else at run
     * time, and no device; hence mixed.
     */
    private static function deviceId(mixed $token): ?string
    {
        return $token instanceof PersonalAccessToken && Str::isUuid($token->name) ? $token->name : null;
    }
}
