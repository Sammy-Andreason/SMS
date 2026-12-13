<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A sync push applied mark events (ApplySyncBatch), dispatched once its transaction commits, with the ids of the
 * events that became marks, in the batch's order. Never for a replay, which applies nothing, nor for a held event the
 * office accepts (DecideHeldEvent): so a decision never sends an absence alert. The absence alerts hook in here (B4).
 */
final readonly class AttendanceBatchApplied implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  list<string>  $eventIds */
    public function __construct(public array $eventIds) {}
}
