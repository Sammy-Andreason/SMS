<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * The three fixed guardian slots of the admission form (owner decision O22): a student has at most one of each.
 * Links made before the slots existed have none.
 */
enum GuardianRole: string
{
    case Father = 'father';
    case Mother = 'mother';
    case Guardian = 'guardian';

    /** The slot's name on the form. */
    public function label(): string
    {
        return __('people.students.slot.'.$this->value);
    }
}
