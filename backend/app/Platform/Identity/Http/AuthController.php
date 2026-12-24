<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SignIn;
use App\Platform\Notifications\PushTokens;
use Closure;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/** /api/v1/auth: passwordless sign-in by a code sent by email (SignIn::identifier()), one Sanctum token per device. */
#[Group('Auth')]
final class AuthController
{
    public function __construct(private readonly SignIn $signIn, private readonly PushTokens $pushTokens) {}

    /**
     * Send a sign-in code.
     *
     * Always the same 202 for a parseable identifier, known or not.
     */
    public function requestCode(Request $request): JsonResponse
    {
        $request->validate(['identifier' => $this->identifierRules()]);
        $id = $this->identifier($request->string('identifier')->value());

        $this->signIn->requestCode($id, (string) $request->ip());

        return new JsonResponse(['message' => __('auth.code_sent_if_exists')], 202);
    }

    /**
     * Sign in with the code, for this device.
     *
     * @throws Problem 422 auth.invalid_code
     */
    public function verifyCode(Request $request): JsonResponse
    {
        $request->validate([
            'identifier' => $this->identifierRules(),
            'code' => ['required', 'string', 'max:'.SignIn::MAX_CODE_LENGTH],
            'device_id' => ['required', 'uuid'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $signedIn = $this->signIn->verify(
            $this->identifier($request->string('identifier')->value()),
            $request->string('code')->value(),
            $request->string('device_id')->lower()->value(),
            $request->string('device_name')->value(),
            (string) $request->ip(),
        ) ?? throw new Problem(422, ProblemCodes::AUTH_INVALID_CODE);

        $this->pushTokens->signedIn($signedIn->user, $request->string('device_id')->lower()->value());

        return new JsonResponse([
            'token' => $signedIn->token,
            'user' => ['id' => $signedIn->user->id, 'display_name' => $signedIn->user->display_name],
        ]);
    }

    /**
     * Sign out this device.
     *
     * Revokes only the token this request was made with, and drops its push token; the user's other devices stay
     * signed in.
     */
    public function logout(Request $request): Response
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        if ($user instanceof User && $token instanceof PersonalAccessToken) {
            // The device's push token first (S121), as DevicesController::destroy does: a signed-out phone is
            // never pushed to.
            $this->pushTokens->forget($user, $token->name);
            $token->delete();
        }

        return response()->noContent();
    }

    /**
     * @return list<mixed>
     */
    private function identifierRules(): array
    {
        return ['required', 'string', 'max:'.Identifier::MAX_RAW_LENGTH, function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || SignIn::identifier($value) === null) {
                $fail(__('auth.identifier_invalid'));
            }
        }];
    }

    private function identifier(string $raw): Identifier
    {
        return SignIn::identifier($raw)
            ?? throw ValidationException::withMessages(['identifier' => [__('auth.identifier_invalid')]]);
    }
}
