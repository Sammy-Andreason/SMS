<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;

/**
 * The section a placement is about to be written into, read again under a share lock inside the caller's
 * transaction: a voided section takes no placements (owner decision O12), and VoidSection, which locks the row
 * for update, cannot void it until the placement is committed (then VoidSection sees it and refuses).
 */
final class PlacementTarget
{
    /** The section as stored; FieldError on $field when it is gone or void. */
    public static function lock(Section $section, string $field = 'section_id'): Section
    {
        $fresh = Section::query()->whereKey($section->id)->sharedLock()->first()
            ?? throw new FieldError($field, 'people.enrolment.section_not_found');

        return $fresh->status === SectionStatus::Active ? $fresh : throw new FieldError($field, 'people.enrolment.section_void');
    }
}
