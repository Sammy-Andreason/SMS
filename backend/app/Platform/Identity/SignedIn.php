<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\User;

/** A successful verify: the device's new plain-text token (shown once) and its user. */
final readonly class SignedIn
{
    public function __construct(public string $token, public User $user) {}
}
