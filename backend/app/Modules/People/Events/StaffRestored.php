<?php

declare(strict_types=1);

namespace App\Modules\People\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An archived staff member brought back (RestoreStaff), dispatched inside its transaction with the staff row locked,
 * with when they had been archived. Leave hooks in here: after a year or more away, the leave left from before lapses
 * (owner decision D30). A listener's failure undoes the restore.
 */
final readonly class StaffRestored
{
    use Dispatchable;

    public function __construct(public string $staffId, public CarbonImmutable $archivedAt) {}
}
