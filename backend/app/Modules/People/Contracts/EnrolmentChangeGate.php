<?php

declare(strict_types=1);

namespace App\Modules\People\Contracts;

use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldError;

/**
 * Lets a module that hangs records on an enrolment refuse voiding it (design 4.3, O12; plan A7). VoidEnrolment asks
 * it inside its transaction, right after it locks the enrolment and before it writes anything, about the enrolment
 * as stored then; a refusal is thrown as it is and nothing is written. People's own binding allows every void
 * (Support\AllowEnrolmentChange, bound only when no other is); Fees binds one that refuses while money hangs on it.
 * People never imports the module behind it.
 */
interface EnrolmentChangeGate
{
    /** The refusal to void $enrolment (locked by the caller), or null to let it be voided. */
    public function refusalToVoid(Enrolment $enrolment): ?FieldError;
}
