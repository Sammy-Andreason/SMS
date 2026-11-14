<?php

declare(strict_types=1);

namespace App\Platform\Owner\Contracts;

use App\Platform\Http\FieldError;

/**
 * Makes a new school's first school admin: a staff record with the school_admin role, in the current school
 * (bound by People). It creates no user: the admin signs in by proving the contact, which binds the record then.
 */
interface FirstAdminCreator
{
    /**
     * Runs inside the caller's transaction, in the new school.
     *
     * @throws FieldError on `name`, `email` or `phone`
     */
    public function create(string $name, ?string $email, ?string $phone): void;
}
