<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/** One student owed a reminder today (SendFeeReminders::due()): the step, what is overdue and since when. */
final readonly class ReminderDue
{
    public function __construct(
        public string $studentId,
        public int $step,
        public Money $amount,
        public CarbonImmutable $since,
    ) {}
}
