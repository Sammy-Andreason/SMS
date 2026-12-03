<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Voids an enrolment made by mistake (owner decision O12), in one transaction: its status becomes void, as an
 * audited update (the row, its placements and its leaving date, if any, stay), and its open placement ends on $on
 * (the school's today by default), or on the placement's first day if $on is before it. A void enrolment is not
 * the student's current enrolment, does not count towards one enrolment per student per year (the student can be
 * enrolled again that year) and is never promoted. An enrolment that is already void is left alone.
 *
 * Every module that hangs records on an enrolment may refuse (Contracts\EnrolmentChangeGate, design 4.3): the gate is
 * asked right after the enrolment is locked and read again, before anything is written, and its refusal is thrown
 * as it is (Fees refuses while money hangs on the enrolment). Every void goes through here, the coming-year void of
 * a leave (SaveStudent) and of a re-admission (ReadmitStudent) included.
 *
 * The enrolment row is locked and read again first, then what the gate locks (Fees: the fee enrolment), then its
 * open placement (PromoteYear's order).
 */
final readonly class VoidEnrolment
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private EnrolmentChangeGate $gate,
    ) {}

    public function handle(Enrolment $enrolment, ?CarbonImmutable $on = null): void
    {
        $this->current->require();
        $on = ($on ?? $this->clock->today())->toDateString();

        DB::transaction(function () use ($enrolment, $on): void {
            $fresh = Enrolment::query()->whereKey($enrolment->id)->lockForUpdate()->first()
                ?? throw new FieldError('enrolment_id', 'people.enrolment.not_found');

            if ($fresh->status !== EnrolmentStatus::Void) {
                $refusal = $this->gate->refusalToVoid($fresh);
                if ($refusal !== null) {
                    throw $refusal;
                }

                foreach (EnrolmentPlacement::query()->where('enrolment_id', $fresh->id)->whereNull('ends_on')->lockForUpdate()->get() as $open) {
                    $open->fill(['ends_on' => max($on, $open->starts_on->toDateString())])->save();
                }

                $fresh->fill(['status' => EnrolmentStatus::Void])->save();
            }

            // The caller's copy shows what is stored.
            $enrolment->setRawAttributes($fresh->getAttributes(), true);
        });
    }
}
