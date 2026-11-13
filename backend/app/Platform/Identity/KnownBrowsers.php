<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Which users have signed in on this browser: the staff web's "device" for the new-device notice (SignIn::
 * verifyForWeb). Kept in a long-lived cookie, which EncryptCookies encrypts, so the browser can neither read nor
 * forge it. A browser without it (a new one, or one whose cookies were cleared) is a new device. No token or
 * database row stands for a browser.
 */
final readonly class KnownBrowsers
{
    public const string COOKIE = 'sms_browser';

    /** Five years: as long as a phone keeps its token. */
    private const int MINUTES = 60 * 24 * 365 * 5;

    /** A shared computer remembers this many users, the most recent first. */
    private const int MAX_USERS = 10;

    public function __construct(private Request $request) {}

    public function knows(User $user): bool
    {
        return in_array($user->id, $this->users(), true);
    }

    public function remember(User $user): void
    {
        $users = array_slice(array_values(array_unique([$user->id, ...$this->users()])), 0, self::MAX_USERS);

        Cookie::queue(Cookie::make(self::COOKIE, (string) json_encode($users), self::MINUTES, httpOnly: true, sameSite: 'lax'));
    }

    /** @return list<string> */
    private function users(): array
    {
        $raw = $this->request->cookie(self::COOKIE);
        $users = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($users) ? array_values(array_filter($users, is_string(...))) : [];
    }
}
