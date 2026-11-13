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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Moves an active enrolment to another section of its own year and class from $on: the open placement ends the
 * day before and a new one opens on $on. The enrolment row is not touched (fees, attendance and results keep
 * pointing at it). Refused with a FieldError before any write:
 *  - section_id: $to is of another year or class, is void, is the section the student is already in, or the
 *    enrolment is not active or has no open placement;
 *  - on: $on is on or before the open placement's start (it would leave an empty or inverted placement), or
 *    outside the enrolment's academic year.
 * The enrolment row is locked and read again first, so the decision is made on its state now (not on what the
 * caller loaded), and the locks are taken in PromoteYear's order: enrolment, then placement. The database (one
 * open placement, no overlap, matching year and class) is the backstop.
 */
final readonly class ChangeSection
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(Enrolment $enrolment, Section $to, CarbonImmutable $on): EnrolmentPlacement
    {
        $this->current->require();

        return DB::transaction(function () use ($enrolment, $to, $on): EnrolmentPlacement {
            $enrolment = Enrolment::query()->whereKey($enrolment->id)->lockForUpdate()->first();

            if ($enrolment === null || $enrolment->status !== EnrolmentStatus::Active) {
                throw new FieldError('section_id', 'people.enrolment.not_placed');
            }

            if ($to->academic_year_id !== $enrolment->academic_year_id || $to->class_id !== $enrolment->class_id) {
                throw new FieldError('section_id', 'people.enrolment.section_mismatch');
            }

            $to = PlacementTarget::lock($to);

            $open = EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->lockForUpdate()->first();

            if ($open === null) {
                throw new FieldError('section_id', 'people.enrolment.not_placed');
            }

            if ($on->toDateString() <= $open->starts_on->toDateString()) {
                throw new FieldError('on', 'people.enrolment.change_date_invalid');
            }

            $year = $enrolment->academicYear;
            if ($on->toDateString() < $year->starts_on->toDateString() || $on->toDateString() > $year->ends_on->toDateString()) {
                throw new FieldError('on', 'people.enrolment.change_date_outside_year');
            }

            if ($open->section_id === $to->id) {
                throw new FieldError('section_id', 'people.enrolment.same_section');
            }

            // Close first: the database allows only one open placement per enrolment.
            $open->fill(['ends_on' => $on->subDay()->toDateString()])->save();

            return EnrolmentPlacement::query()->create([
                'enrolment_id' => $enrolment->id,
                'section_id' => $to->id,
                'starts_on' => $on->toDateString(),
            ]);
        });
    }
}
