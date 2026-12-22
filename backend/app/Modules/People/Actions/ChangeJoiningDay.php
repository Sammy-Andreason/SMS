<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Corrects the day a student joined their class in an enrolment's year (full test walk 1 M5, walk 2 Major 3): a
 * student brought in by import joined on the day of the import unless the file said otherwise, and fees are billed
 * from the joining month at the earliest. It is a correction, not an event: the enrolment's joining day and its
 * first placement's first day move together, in one transaction, and the same rows stay.
 *
 * Refused with a FieldError on joined_on, before any write:
 *  - the enrolment is void (a mistake; nothing of it is corrected);
 *  - $to is outside the enrolment's academic year (EnrolStudent's own rule);
 *  - $to is after the day the student left;
 *  - $to is after the last day of the first placement (the student had moved section by then);
 *  - a module that hangs records on the enrolment refuses (Contracts\EnrolmentChangeGate; Fees, while a month is
 *    billed or charged before $to's month).
 *
 * The enrolment row is locked and read again first, then what the gate locks (Fees: the fee enrolment), then its
 * placements (VoidEnrolment's order).
 */
final readonly class ChangeJoiningDay
{
    public function __construct(
        private CurrentSchool $current,
        private EnrolmentChangeGate $gate,
    ) {}

    public function handle(Enrolment $enrolment, CarbonImmutable $to): Enrolment
    {
        $this->current->require();
        $day = $to->toDateString();

        return DB::transaction(function () use ($enrolment, $to, $day): Enrolment {
            $fresh = Enrolment::query()->whereKey($enrolment->id)->lockForUpdate()->first()
                ?? throw new FieldError('joined_on', 'people.enrolment.not_found');

            if ($fresh->status === EnrolmentStatus::Void) {
                throw new FieldError('joined_on', 'people.enrolment.joining.void');
            }

            if ($fresh->joined_on->toDateString() !== $day) {
                if (! $fresh->academicYear->contains($day)) {
                    throw new FieldError('joined_on', 'people.enrolment.date_outside_year');
                }

                if ($fresh->left_on !== null && $day > $fresh->left_on->toDateString()) {
                    throw new FieldError('joined_on', 'people.enrolment.joining.after_leaving');
                }

                $refusal = $this->gate->refusalToMoveJoiningDay($fresh, $to);
                if ($refusal !== null) {
                    throw $refusal;
                }

                $first = EnrolmentPlacement::query()->where('enrolment_id', $fresh->id)->orderBy('starts_on')->lockForUpdate()->first();
                if ($first !== null && $first->ends_on !== null && $day > $first->ends_on->toDateString()) {
                    throw new FieldError('joined_on', 'people.enrolment.joining.after_first_section');
                }

                $fresh->fill(['joined_on' => $day])->save();
                $first?->fill(['starts_on' => $day])->save();
            }

            // The caller's copy shows what is stored.
            $enrolment->setRawAttributes($fresh->getAttributes(), true);

            return $fresh;
        });
    }
}
