<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Platform\Http\FieldError;

/**
 * SaveGuardian was given a phone and an email that belong to two different guardians of this school, or a phone
 * whose guardian has another email. Only this school's own guardians are compared, so the school may be told.
 */
final class GuardianContactMismatch extends FieldError
{
    public function __construct()
    {
        parent::__construct('phone', 'people.guardian.contact_mismatch');
    }
}
