<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/** People's own EnrolmentChangeGate: nothing of People's stops a void or a corrected joining day, so each is allowed. */
final class AllowEnrolmentChange implements EnrolmentChangeGate
{
    public function refusalToVoid(Enrolment $enrolment): ?FieldError
    {
        return null;
    }

    public function refusalToMoveJoiningDay(Enrolment $enrolment, CarbonImmutable $to): ?FieldError
    {
        return null;
    }
}
