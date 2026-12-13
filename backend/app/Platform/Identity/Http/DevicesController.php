<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\PushTokens;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** /api/v1/me/devices: the devices the user is signed in on (one Sanctum token each), and signing one out. */
#[Group('Me')]
final class DevicesController
{
    public function __construct(private readonly PushTokens $pushTokens) {}

    /**
     * My signed-in devices.
     *
     * Every device the user is signed in on, newest sign-in first; `current` marks the one this request came from.
     *
     * @response array{data: list<array{device_id: string, device_name: string|null, last_used_at: string|null, created_at: string|null, current: bool}>}
     */
    public function index(Request $request): JsonResponse
    {
        $tokens = self::user($request)->tokens()->orderByDesc('created_at')->orderByDesc('id')->get();

        return new JsonResponse(['data' => DeviceResource::collection($tokens)->resolve($request)]);
    }

    /**
     * Sign out one of my devices.
     *
     * Revokes that device's token and drops its push token. A device id that is not one of the user's answers 404.
     *
     * @throws Problem 404 resource.not_found
     */
    public function destroy(Request $request, string $deviceId): Response
    {
        $user = self::user($request);
        $token = Str::isUuid($deviceId)
            ? $user->tokens()->where('name', Str::lower($deviceId))->first()
            : null;

        if ($token === null) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        // The device's push token goes with it (S11), first: a failure between the two leaves a signed-in device
        // with no push, never a signed-out one that is still pushed to.
        $this->pushTokens->forget($user, $token->name);
        $token->delete();

        return response()->noContent();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }
}
