<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Support\PlacementTarget;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * Corrects a student who was enrolled in the wrong class (owner decision O9): the enrolment takes $to's class and
 * its one placement moves into $to, in one transaction. It is a correction, not an event: nothing is dated, the
 * same enrolment and placement rows stay (fees, attendance and results keep pointing at them), and the year
 * cannot change. $to may also be another section of the same class (owner decision O15). A section change that
 * really happened on a day is ChangeSection.
 *
 * Refused with a FieldError on section_id, before any write:
 *  - the enrolment is not active, or has no open placement;
 *  - $to is of another academic year, or is void;
 *  - $to is the section the student is already in;
 *  - the enrolment has more than one placement (a section change already happened; which of them was "wrong" is
 *    not this Action's to guess, so staff put it right by hand).
 *
 * The enrolment row is locked and read again first (PromoteYear's order: enrolment, then placement). It is also
 * written first: the placement trigger compares the placement's section with the enrolment as it is then. The
 * enrolment's own check of its placements waits for the end of the transaction, which is what lets the two rows
 * change together while a lone class change is refused (2026_11_18_000002).
 */
final readonly class ChangeClass
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(Enrolment $enrolment, Section $to): Enrolment
    {
        $this->current->require();

        return DB::transaction(function () use ($enrolment, $to): Enrolment {
            $fresh = Enrolment::query()->whereKey($enrolment->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== EnrolmentStatus::Active) {
                throw new FieldError('section_id', 'people.enrolment.not_active');
            }

            if ($to->academic_year_id !== $fresh->academic_year_id) {
                throw new FieldError('section_id', 'people.enrolment.class_change_other_year');
            }

            $to = PlacementTarget::lock($to);
            $placements = EnrolmentPlacement::query()->where('enrolment_id', $fresh->id)->orderBy('starts_on')->lockForUpdate()->get();

            if ($placements->count() > 1) {
                throw new FieldError('section_id', 'people.enrolment.class_change_many_placements');
            }

            $placement = $placements->first();

            if ($placement === null || $placement->ends_on !== null) {
                throw new FieldError('section_id', 'people.enrolment.not_placed');
            }

            if ($placement->section_id === $to->id) {
                throw new FieldError('section_id', 'people.enrolment.same_section');
            }

            $fresh->fill(['class_id' => $to->class_id])->save();
            $placement->fill(['section_id' => $to->id])->save();

            // The caller's copy shows what was saved.
            $enrolment->setRawAttributes($fresh->getAttributes(), true);

            return $fresh;
        });
    }
}
