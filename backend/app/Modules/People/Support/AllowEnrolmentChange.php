<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldError;

/** People's own EnrolmentChangeGate: nothing of People's stops a void, so every void is allowed. */
final class AllowEnrolmentChange implements EnrolmentChangeGate
{
    public function refusalToVoid(Enrolment $enrolment): ?FieldError
    {
        return null;
    }
}
