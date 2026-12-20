<?php

declare(strict_types=1);

namespace App\Modules\People\Contracts;

use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * Lets a module that hangs records on an enrolment refuse voiding it (design 4.3, O12; plan A7), or correcting its
 * joining day (full test fix round). VoidEnrolment asks
 * it inside its transaction, right after it locks the enrolment and before it writes anything, about the enrolment
 * as stored then; a refusal is thrown as it is and nothing is written. People's own binding allows every void
 * (Support\AllowEnrolmentChange, bound only when no other is); Fees binds one that refuses while money hangs on it.
 * People never imports the module behind it.
 */
interface EnrolmentChangeGate
{
    /** The refusal to void $enrolment (locked by the caller), or null to let it be voided. */
    public function refusalToVoid(Enrolment $enrolment): ?FieldError;

    /**
     * The refusal to correct $enrolment's joining day to $to (ChangeJoiningDay; the enrolment is locked by the caller
     * and still carries the day as stored), or null to let it move. Asked inside the caller's transaction, before
     * anything is written.
     */
    public function refusalToMoveJoiningDay(Enrolment $enrolment, CarbonImmutable $to): ?FieldError;
}
