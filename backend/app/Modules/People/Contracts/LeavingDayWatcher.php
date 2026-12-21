<?php

declare(strict_types=1);

namespace App\Modules\People\Contracts;

use App\Modules\People\Models\Enrolment;
use Carbon\CarbonImmutable;

/**
 * Lets a module that acted on a leaving day recorded in advance put that right when the day is changed or taken away
 * (SaveStudent, CancelLeavingDay): Fees undoes a settlement it made for that day. Told inside the caller's
 * transaction, after the enrolment is written, with the enrolment locked by the caller; what it throws refuses the
 * change, and nothing is written. Not told when the day is first recorded, nor when it passes (the day stays the
 * day). People's own binding does nothing (Support\NoLeavingDayWatcher, bound only when no other is). People never
 * imports the module behind it.
 */
interface LeavingDayWatcher
{
    /** $enrolment's leaving day in advance was $from, and is now another day or none (as the enrolment says). */
    public function moved(Enrolment $enrolment, CarbonImmutable $from): void;
}
