<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Tenancy\SchoolClock;
use DateTimeInterface;

/**
 * Who voids a recorded payment (D20; the rule of Fees' VoidPayment and Payables' VoidBillPayment): on the school day it
 * was recorded, the recorder's permission (a typing mistake noticed at once), for one who holds it; otherwise, or for
 * anyone without it, the other permission (the principal's). Each Action names its own two permissions.
 */
final readonly class SameDayRule
{
    public function __construct(private SchoolClock $clock) {}

    /** $recordPermission on the school day of $recordedAt for one who holds it; $otherPermission otherwise. */
    public function permission(DateTimeInterface $recordedAt, string $recordPermission, string $otherPermission): string
    {
        $sameDay = $this->clock->local($recordedAt)->toDateString() === $this->clock->today()->toDateString();

        return $sameDay && AccessContext::currentCan($recordPermission) ? $recordPermission : $otherPermission;
    }
}
