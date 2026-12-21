<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Contracts\LeavingDayWatcher;
use App\Modules\People\Models\Enrolment;
use Carbon\CarbonImmutable;

/** People's own LeavingDayWatcher: nothing of People's hangs on a leaving day recorded in advance. */
final class NoLeavingDayWatcher implements LeavingDayWatcher
{
    public function moved(Enrolment $enrolment, CarbonImmutable $from): void {}
}
