<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\Fees\Support\SchedulePrices;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;

/**
 * What dues generation reads once per run rather than once per enrolment (the nightly job, "Generate now", the close
 * check): the school's live heads and fee settings (the leaver rule among them, pilot plan F3.1), and per academic year its published prices, its calendar (a
 * plain read; GenerateDues reads it again FOR SHARE under its locks) and its fee months. Made for one run in one
 * school and dropped after it: a change committed meanwhile is picked up by the next run, and the locked part of
 * GenerateDues re-reads what it writes from.
 */
final class DuesContext
{
    /** @var array<string, FeeHead>|null the live heads, by id, in the school's order */
    private ?array $heads = null;

    /** @var array<string, PriceBook> by academic year id */
    private array $prices = [];

    /** @var array<string, bool> by academic year id */
    private array $published = [];

    /** @var array<string, list<InstalmentFacts>> by academic year id */
    private array $calendars = [];

    /** @var array<string, list<CarbonImmutable>> by academic year id */
    private array $feeMonths = [];

    private ?CarbonImmutable $startMonth = null;

    private bool $startRead = false;

    private ?LeaverChargedThrough $leaverRule = null;

    /** @return array<string, FeeHead> */
    public function heads(): array
    {
        if ($this->heads === null) {
            $this->heads = [];
            foreach (FeeHead::query()->live()->orderBy('position')->orderBy('code')->get() as $head) {
                $this->heads[$head->id] = $head;
            }
        }

        return $this->heads;
    }

    /** Whether a live head is charged on admission (only then does a student's first enrolment matter). */
    public function hasAdmissionHead(): bool
    {
        return array_any($this->heads(), fn (FeeHead $head): bool => $head->basis === FeeBasis::OnceOnAdmission);
    }

    public function prices(string $yearId): PriceBook
    {
        return $this->prices[$yearId] ??= SchedulePrices::forYear($yearId);
    }

    /** Whether the year has a published schedule version: without one nothing can be priced (ruling C5b R-b). */
    public function hasPublished(string $yearId): bool
    {
        return $this->published[$yearId] ??= FeeScheduleVersion::query()->where('academic_year_id', $yearId)->where('status', ScheduleStatus::Published)->exists();
    }

    /** @return list<InstalmentFacts> the year's calendar, a plain read */
    public function calendar(string $yearId): array
    {
        return $this->calendars[$yearId] ??= self::calendarRows($yearId, lock: false);
    }

    /** @return list<CarbonImmutable> */
    public function feeMonths(AcademicYear $year): array
    {
        return $this->feeMonths[$year->id] ??= FeeMonths::forYear($year);
    }

    /** The fees start month as read at the run's start (frozen once any fee enrolment exists, ruling C1). */
    public function startMonth(): ?CarbonImmutable
    {
        if (! $this->startRead) {
            $this->startMonth = app(Settings::class)->dateOrNull(FeesStartState::START_MONTH);
            $this->startRead = true;
        }

        return $this->startMonth;
    }

    public function lateIssueDueDays(): int
    {
        return app(Settings::class)->int('fees.late_issue_due_days');
    }

    public function rounding(): RoundingMode
    {
        return RoundingMode::from(app(Settings::class)->string('fees.rounding'));
    }

    /** How far a leaver is charged (pilot plan F3.1), as read at the run's start. */
    public function leaverRule(): LeaverChargedThrough
    {
        return $this->leaverRule ??= LeaverChargedThrough::current();
    }

    /**
     * The school's fixed last day to earn a discount in the year that starts on $yearStartsOn (PlanDiscountLastDay), or
     * null where it has none.
     */
    public function offerLastDay(CarbonImmutable $yearStartsOn): ?CarbonImmutable
    {
        return PlanDiscountLastDay::inYear($yearStartsOn, PlanDiscountLastDay::stored());
    }

    public function defaultPlan(): FeePlan
    {
        return FeePlan::from(app(Settings::class)->string('fees.default_plan'));
    }

    /**
     * The year's calendar rows as the calculation reads them, in plan and seq order; with $lock, held FOR SHARE until
     * the transaction ends.
     *
     * @return list<InstalmentFacts>
     */
    public static function calendarRows(string $yearId, bool $lock): array
    {
        $query = FeePlanInstalment::query()->where('academic_year_id', $yearId)->orderBy('plan')->orderBy('seq');

        return array_values(($lock ? $query->sharedLock() : $query)->get()
            ->map(fn (FeePlanInstalment $row): InstalmentFacts => new InstalmentFacts($row->id, $row->plan, $row->covers_from, $row->covers_to, $row->issue_on, $row->due_on))
            ->all());
    }
}
