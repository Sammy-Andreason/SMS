<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Platform\Http\FieldError;

/**
 * SaveGuardian was given a phone and an email that belong to two different guardians of this school, or a phone
 * whose guardian has another email (field phone); or a CID that belongs to a different guardian than the phone or
 * email does, or differs from the matched guardian's own (field cid). Only this school's own guardians are
 * compared, so the school may be told. Never carries the CID.
 */
final class GuardianContactMismatch extends FieldError
{
    public function __construct(string $field = 'phone')
    {
        parent::__construct($field, $field === 'cid' ? 'people.guardian.cid_mismatch' : 'people.guardian.contact_mismatch');
    }

    public static function onCid(): self
    {
        return new self('cid');
    }
}
