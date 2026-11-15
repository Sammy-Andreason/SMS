<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\FeeYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Publishes a draft schedule version from $effectiveFrom (design 3.3): from then on it prices its year's months
 * from that one on (until a later version), and neither it, its lines nor its terms ever change again. The month is
 * a first of month (`effective_from`, `fees.schedule.not_first_of_month`) among the year's twelve fee months, from
 * the month the year starts in (FeeYear, ruling R4; so a price can change for the January and February tail too),
 * or `effective_from` / `fees.schedule.month_outside_year`; and no other published version of the year has it
 * (`effective_from` / `fees.schedule.month_taken`; the partial unique index is the backstop).
 *
 * Needs fees.setup.manage. The draft is locked FOR UPDATE and must still be a draft (`form`,
 * `fees.schedule.not_draft`): a draft save holds it FOR SHARE (ScheduleTriggers), so what is published is what was
 * saved. Auditable writes `fees.schedule.published`, with the month, the time and who published it.
 */
final readonly class PublishSchedule
{
    public const string PERMISSION = 'fees.setup.manage';

    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeScheduleVersion $draft, CarbonImmutable $effectiveFrom): void
    {
        $this->current->require();
        $userId = AccessContext::require(self::PERMISSION)->userId;

        if ($effectiveFrom->day !== 1) {
            throw new FieldError('effective_from', 'fees.schedule.not_first_of_month');
        }

        try {
            Transactions::run(function () use ($draft, $effectiveFrom, $userId): void {
                $locked = SaveScheduleDraft::lockDraft($draft);

                if (! FeeYear::isFeeMonth($locked->academicYear, $effectiveFrom)) {
                    throw new FieldError('effective_from', 'fees.schedule.month_outside_year');
                }

                $taken = FeeScheduleVersion::query()
                    ->where('academic_year_id', $locked->academic_year_id)
                    ->where('status', ScheduleStatus::Published)
                    ->whereDate('effective_from', $effectiveFrom->toDateString())
                    ->exists();
                if ($taken) {
                    throw new FieldError('effective_from', 'fees.schedule.month_taken');
                }

                $locked->fill([
                    'effective_from' => $effectiveFrom->toDateString(),
                    'status' => ScheduleStatus::Published,
                    'published_at' => now(),
                    'published_by_user_id' => $userId,
                ])->save();
            });
        } catch (UniqueConstraintViolationException) {
            // Another draft of the year published for the same month at the same moment.
            throw new FieldError('effective_from', 'fees.schedule.month_taken');
        }

        $draft->refresh();
    }
}
