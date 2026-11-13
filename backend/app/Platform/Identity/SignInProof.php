<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\User;

/** A verified code (SignIn): the user it proved, and what decides which sign-in notice goes out. */
final readonly class SignInProof
{
    public function __construct(
        public User $user,
        public bool $signedInBefore,
        public bool $newDevice,
    ) {}
}
