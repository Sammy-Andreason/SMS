<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Contracts\SectionPlacements;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * Voids a section made by mistake (owner decision O12): the row stays, with status void, as an audited update;
 * nothing deletes it; the reason, when given, is written on that audit event. Refused with a FieldError on section_id while an enrolment that is not void has, or had, a
 * placement in it (void that enrolment first, or move the student). A section that is already void is left alone.
 * A section of a closed year is voided by a school admin only (owner decision O18; ClosedYearSections).
 *
 * The section row is locked first. A placement written at the same moment either holds its own lock on the
 * section (the share lock the placing Actions take, or the foreign key's) until it commits, so this Action waits
 * and then sees it, or comes after and finds the section void.
 */
final readonly class VoidSection
{
    public function __construct(
        private CurrentSchool $current,
        private SectionPlacements $placements,
    ) {}

    public function handle(Section $section, ?string $reason = null): void
    {
        $this->current->require();

        DB::transaction(function () use ($section, $reason): void {
            $fresh = Section::query()->whereKey($section->id)->lockForUpdate()->first()
                ?? throw new FieldError('section_id', 'school.section.not_found');

            if ($fresh->status === SectionStatus::Void) {
                $section->setRawAttributes($fresh->getAttributes(), true);

                return;
            }

            ClosedYearSections::assertEditable($fresh);

            if ($this->placements->inUse($fresh->id)) {
                throw new FieldError('section_id', 'school.section.in_use');
            }

            $fresh->status = SectionStatus::Void;
            $fresh->withAuditReason($reason)->save();
            $section->setRawAttributes($fresh->getAttributes(), true);
        });
    }
}
