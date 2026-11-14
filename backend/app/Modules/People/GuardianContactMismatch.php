<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Platform\Http\FieldError;

/**
 * SaveGuardian was given contacts or a CID that point at different guardians of this school, or that differ from
 * the matched guardian's own. Only this school's own guardians are compared, so the school may be told. Never
 * carries the CID.
 */
final class GuardianContactMismatch extends FieldError
{
    private function __construct(string $field, string $messageKey)
    {
        parent::__construct($field, $messageKey);
    }

    /** The phone and the email belong to two guardians, or a given contact differs from the matched guardian's. */
    public static function onContact(): self
    {
        return new self('phone', 'people.guardian.contact_mismatch');
    }

    /** The CID belongs to a different guardian than the phone or email does, or the match has another CID. */
    public static function onCid(): self
    {
        return new self('cid', 'people.guardian.cid_mismatch');
    }
}
