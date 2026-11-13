<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Jobs\SendFirstSignInNotice;
use App\Platform\Identity\Jobs\SendNewDeviceNotice;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use Illuminate\Contracts\Foundation\Application;

/**
 * The passwordless sign-in flow behind /api/v1/auth. Its answers never depend on whether an identifier is
 * known: request-code answers the same way and leaves the known/unknown decision until after the response
 * is sent, and every verify (live code or none) costs a counter hit, a locked lookup and an UPDATE.
 */
final class SignIn
{
    public function __construct(
        private readonly Application $app,
        private readonly OtpLimiter $limiter,
        private readonly LoginCodeService $codes,
        private readonly ContactDirectory $directory,
        private readonly IdentityBinder $binder,
    ) {}

    /**
     * Counts the request now (a cap throws for known and unknown alike) and defers the rest until the
     * response has gone: whether the identifier is known, and issuing the code.
     *
     * @throws TooManyCodeRequests
     */
    public function requestCode(Identifier $id, string $ip): void
    {
        $this->limiter->hit($id, $ip);

        // Terminating callbacks are never cleared, and a test (or a long-lived worker) may terminate the same
        // application more than once: run this request's work exactly once.
        $done = false;

        $this->app->terminating(function () use (&$done, $id): void {
            if ($done) {
                return;
            }

            $done = true;

            // Nothing about the outcome may reach the client, which already has its 202.
            rescue(function () use ($id): void {
                if ($this->isKnown($id)) {
                    $this->codes->issue($id);
                }
            }, report: true);
        });
    }

    /**
     * Checks the code and, if right, binds the user's records and issues a token for the device: no abilities,
     * named by the device id, replacing that device's earlier token. Null for a wrong code.
     *
     * @throws TooManyCodeRequests
     */
    public function verify(Identifier $id, string $code, string $deviceId, string $deviceName, string $ip): ?SignedIn
    {
        $this->limiter->hitVerify($id, $ip);

        if (! $this->codes->verify($id, $code)) {
            return null;
        }

        // Read before onVerified, which stamps last_login_at.
        $before = $this->verifiedOwner($id);
        $signedInBefore = $before !== null && ($before->last_login_at !== null || $before->tokens()->exists());
        $newDevice = $signedInBefore && ! $before->tokens()->where('name', $deviceId)->exists();

        // Outside any transaction: it switches school per match.
        $user = $this->binder->onVerified($id);

        $user->tokens()->where('name', $deviceId)->delete();
        $token = $user->createToken($deviceId, []);
        // For the user's own device list only; never put into a message to anyone.
        $token->accessToken->forceFill(['device_name' => $deviceName])->save();

        $signedInAt = now('UTC')->format('Y-m-d H:i').' UTC';

        if ($newDevice) {
            SendNewDeviceNotice::dispatch($user->id, $id->type, $id->value, $signedInAt);
        } elseif (! $signedInBefore) {
            // A first-ever sign-in: tell the other contact on each record it just bound (email only).
            SendFirstSignInNotice::dispatch($user->id, $id->type, $id->value, $signedInAt);
        }

        return new SignedIn($token->plainTextToken, $user);
    }

    private function isKnown(Identifier $id): bool
    {
        if ($this->directory->isKnown($id)) {
            return true;
        }

        $user = $this->verifiedOwner($id);

        // A verified identifier counts only for someone who can still reach something: a platform owner, or a user
        // with a binding at an active school (identity_schools_for_user already filters on is_active).
        return $user !== null && ($user->is_platform_owner || $this->directory->schoolsFor($user) !== []);
    }

    private function verifiedOwner(Identifier $id): ?User
    {
        return UserIdentifier::query()
            ->where('type', $id->type)
            ->where('value', $id->value)
            ->whereNotNull('verified_at')
            ->first()
            ?->user;
    }
}
