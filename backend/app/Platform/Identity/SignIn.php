<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Jobs\SendFirstSignInNotice;
use App\Platform\Identity\Jobs\SendNewDeviceNotice;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use Closure;
use Illuminate\Contracts\Foundation\Application;

/**
 * The passwordless sign-in behind /api/v1/auth and the staff web (OtpLogin). Its answers never depend on whether an
 * identifier is known: request-code decides that after the response, and every verify costs the same work.
 */
final class SignIn
{
    /** Longest code input either sign-in accepts; anything longer is refused before it is checked. */
    public const int MAX_CODE_LENGTH = 32;

    public function __construct(
        private readonly Application $app,
        private readonly OtpLimiter $limiter,
        private readonly LoginCodeService $codes,
        private readonly ContactDirectory $directory,
        private readonly IdentityBinder $binder,
    ) {}

    /**
     * What was typed at sign-in as an identifier a code can be sent to, or null: an email, or a phone number too
     * while the platform sends SMS (SmsSwitch).
     */
    public static function identifier(string $raw): ?Identifier
    {
        $id = mb_strlen($raw) > Identifier::MAX_RAW_LENGTH ? null : Identifier::parse($raw);

        return $id !== null && self::reachable($id) ? $id : null;
    }

    /** Whether a code can be sent to this kind of identifier at all. */
    private static function reachable(Identifier $id): bool
    {
        return $id->type === IdentifierType::Email || SmsSwitch::on();
    }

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
                if ($this->wouldSendCode($id)) {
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
        $proof = $this->prove($id, $code, $ip, fn (User $before): bool => $before->tokens()->where('name', $deviceId)->exists());

        if ($proof === null) {
            return null;
        }

        $user = $proof->user;
        $user->tokens()->where('name', $deviceId)->delete();
        $token = $user->createToken($deviceId, []);
        // For the user's own device list only; never put into a message to anyone.
        $token->accessToken->forceFill(['device_name' => $deviceName])->save();

        $this->notify($proof, $id);

        return new SignedIn($token->plainTextToken, $user);
    }

    /**
     * The staff web's verify: the same counters, code check, binding and notices as verify(), without a token.
     * The browser is the device: $knownBrowser says whether this browser has signed this user in before
     * (KnownBrowsers), and a browser it has not is a new device. The caller signs the user into the session.
     *
     * @param  Closure(User): bool  $knownBrowser
     *
     * @throws TooManyCodeRequests
     */
    public function verifyForWeb(Identifier $id, string $code, string $ip, Closure $knownBrowser): ?User
    {
        $proof = $this->prove($id, $code, $ip, $knownBrowser);

        if ($proof === null) {
            return null;
        }

        $this->notify($proof, $id);

        return $proof->user;
    }

    /**
     * The part of a verify every client shares: the verify counter, the code check, what the user had before
     * (for the notices), then binding the user's records (IdentityBinder::onVerified). Null for a wrong code.
     *
     * @param  Closure(User): bool  $knownDevice  whether the user (as they were before) has used this device
     *
     * @throws TooManyCodeRequests
     */
    private function prove(Identifier $id, string $code, string $ip, Closure $knownDevice): ?SignInProof
    {
        $this->limiter->hitVerify($id, $ip);

        if (! $this->codes->verify($id, $code)) {
            return null;
        }

        // Read before onVerified, which stamps last_login_at.
        $before = $this->verifiedOwner($id);
        $signedInBefore = $before !== null && ($before->last_login_at !== null || $before->tokens()->exists());
        $newDevice = $signedInBefore && ! $knownDevice($before);

        // Outside any transaction: it switches school per match.
        $user = $this->binder->onVerified($id);

        return new SignInProof($user, $signedInBefore, $newDevice);
    }

    private function notify(SignInProof $proof, Identifier $id): void
    {
        $signedInAt = now('UTC')->format('Y-m-d H:i').' UTC';

        if ($proof->newDevice) {
            SendNewDeviceNotice::dispatch($proof->user->id, $id->type, $id->value, $signedInAt);
        } elseif (! $proof->signedInBefore) {
            // A first-ever sign-in: tell the other contact on each record it just bound (email only).
            SendFirstSignInNotice::dispatch($proof->user->id, $id->type, $id->value, $signedInAt);
        }
    }

    /** Whether request-code would issue a code to this identifier: who may sign in at all (also LocalSignIn's test). */
    public function wouldSendCode(Identifier $id): bool
    {
        if (! self::reachable($id)) {
            return false;
        }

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
