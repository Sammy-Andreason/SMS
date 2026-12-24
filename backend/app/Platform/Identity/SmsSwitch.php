<?php

declare(strict_types=1);

namespace App\Platform\Identity;

/**
 * Whether the platform sends SMS at all (`sms.enabled`, off by default: owner, 2026-12-07 and 2026-12-24). Off, sign-in
 * and its notices go by email alone, whoever signs in needs an email, fee reminders go by the app and by email, and no
 * screen speaks of SMS. The SMS code stays for a platform that sets up a gateway.
 */
final class SmsSwitch
{
    public static function on(): bool
    {
        return config('sms.enabled') === true;
    }
}
