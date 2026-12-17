<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\FeeYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Publishes a draft schedule version with the grid the publisher submitted ($lines, $planRates and $planPayBy, as
 * SaveScheduleDraft takes them), from $effectiveFrom (design 3.3; ruling I1): in one transaction under the draft's
 * lock, the grid is written into the draft and the draft published, so what is published is exactly what was
 * submitted. A draft save that got the lock first is overwritten by it; one that comes after finds the version
 * published and is refused. From then on it prices its year's months from that one on (until a later version), and
 * neither it, its lines nor its terms ever change again; a correction is a new version from a later fee month.
 *
 * Refused: a month that is not a first of month (`effective_from`, `fees.schedule.not_first_of_month`) or not among
 * the year's twelve fee months, from the month the year starts in (FeeYear, ruling R4; so a price can change for the
 * January and February tail too), `effective_from` / `fees.schedule.month_outside_year`; a month another published
 * version of the year has (`effective_from` / `fees.schedule.month_taken`; the partial unique index is the
 * backstop); a grid that prices nothing (`form`, `fees.schedule.no_lines`, ruling M3); a version no longer a draft
 * (`form`, `fees.schedule.not_draft`); and every refusal of SaveScheduleDraft. A refusal changes nothing.
 *
 * Needs fees.setup.manage. Auditable writes the lines' and terms' changes and `fees.schedule.published`, with the
 * month, the time and who published it.
 */
final readonly class PublishSchedule
{
    public function __construct(private CurrentSchool $current, private SaveScheduleDraft $save) {}

    /**
     * @param  array<array-key, array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @param  array<string, string>  $planRates
     * @param  array<string, int|string|null>  $planPayBy  a plan left out keeps the draft's days
     */
    public function handle(FeeScheduleVersion $draft, CarbonImmutable $effectiveFrom, array $lines, array $planRates, array $planPayBy = []): void
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::SETUP)->userId;

        if ($effectiveFrom->day !== 1) {
            throw new FieldError('effective_from', 'fees.schedule.not_first_of_month');
        }

        try {
            Transactions::run(function () use ($draft, $effectiveFrom, $lines, $planRates, $planPayBy, $userId): void {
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

                if ($this->save->apply($locked, $lines, $planRates, $planPayBy) === 0) {
                    throw new FieldError('form', 'fees.schedule.no_lines');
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
