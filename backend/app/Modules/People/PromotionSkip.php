<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * Why PromoteYear left one of the year's active enrolments where it was (M12): the student is not active (has
 * left), already has an enrolment in the next year, was in no section on the year's last day, or was in a section
 * the map does not promote. Students the caller excepted (repeaters) are not skipped: they were never asked for.
 */
enum PromotionSkip: string
{
    case NotActive = 'not_active';
    case AlreadyEnrolled = 'already_enrolled';
    case NotPlaced = 'not_placed';
    case Unmapped = 'unmapped';

    public function labelKey(): string
    {
        return 'people.promotion.skip.'.$this->value;
    }

    public function label(): string
    {
        return __($this->labelKey());
    }
}
