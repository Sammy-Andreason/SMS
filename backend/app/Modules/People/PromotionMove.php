<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;

/** One student PromoteYear moves: their enrolment, its placement on the year's last day, and the target section. */
final readonly class PromotionMove
{
    public function __construct(
        public Enrolment $enrolment,
        public EnrolmentPlacement $placement,
        public string $toSectionId,
    ) {}
}
