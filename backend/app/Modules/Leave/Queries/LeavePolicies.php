<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Support\LeaveYear;
use App\Platform\Database\Transactions;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The current school's leave year and the policy in force for a leave type and a year (T14, T17). */
final readonly class LeavePolicies
{
    public const string START_MONTH = 'leave.year_start_month';

    public function __construct(private Settings $settings, private SchoolClock $clock, private CurrentSchool $current) {}

    /** The version with the greatest effective year at or before $year, or null when none is. */
    public function for(LeaveType $type, int $year): ?LeavePolicyVersion
    {
        return LeavePolicyVersion::query()
            ->where('leave_type_id', $type->id)
            ->where('effective_year', '<=', $year)
            ->orderByDesc('effective_year')
            ->first();
    }

    /**
     * Whether $year was opened for $type for anyone (a leave_year_openings row, ruling T113): its grants are made, so
     * SaveLeaveType then refuses to change that year's policy, whether the version in force is the year's own or one
     * carried from an earlier year.
     */
    public function isOpened(LeaveType $type, int $year): bool
    {
        return LeaveYearOpening::query()->where('leave_type_id', $type->id)->where('leave_year', $year)->exists();
    }

    /**
     * Whether leave year $year is closed for $staffId's $typeId: the year after it was opened for them, which carried
     * its free days forward or let them lapse (OpenLeaveYear). Only a request waiting when it closed is still charged
     * to it (T19); nothing new is (ruling T138).
     */
    public function isClosedFor(string $staffId, string $typeId, int $year): bool
    {
        return $this->isOpenedFor($staffId, $typeId, $year + 1);
    }

    /**
     * Whether $staffId's $typeId in leave year $year holds a return lapse: they came back to it after a year or more
     * away (LapseLeaveOnReturn, owner decision D30). Such a year carries nothing when it closes, so days it gets back
     * later (a request turned down or cancelled, a late record) lapse too (review I2).
     */
    public function lapsedOnReturn(string $staffId, string $typeId, int $year): bool
    {
        return LeaveLedgerLine::query()->where('staff_id', $staffId)->where('leave_type_id', $typeId)->where('leave_year', $year)
            ->where('kind', LedgerKind::Lapse)->whereNull('opening_id')->whereNull('leave_request_id')->exists();
    }

    /** Whether any leave year was ever opened in the school: its first Grant now was pressed (GrantLeaveYear). */
    public function everOpened(): bool
    {
        return LeaveYearOpening::query()->exists();
    }

    /** Whether leave year $year was opened for anyone, of any type. */
    public function isOpenedForAnyone(int $year): bool
    {
        return LeaveYearOpening::query()->where('leave_year', $year)->exists();
    }

    /** Whether leave year $year was opened for $staffId's $typeId (OpenLeaveYear): its days are granted to them. */
    public function isOpenedFor(string $staffId, string $typeId, int $year): bool
    {
        return LeaveYearOpening::query()->where('staff_id', $staffId)->where('leave_type_id', $typeId)->where('leave_year', $year)->exists();
    }

    /**
     * The leave years a balances screen offers: the current one and every year opened before, for $staffId or for
     * anyone, newest first.
     *
     * @return list<int>
     */
    public function shownYears(?string $staffId = null): array
    {
        $opened = LeaveYearOpening::query()->when($staffId !== null, fn ($query) => $query->where('staff_id', $staffId))
            ->distinct()->get(['leave_year'])->map(fn (LeaveYearOpening $opening): int => $opening->leave_year)->all();
        // rsort() numbers the list afresh.
        $years = array_unique([$this->currentYear(), ...$opened]);
        rsort($years);

        return $years;
    }

    /** The month the school's leave year starts on the first of. */
    public function startMonth(): int
    {
        return $this->settings->int(self::START_MONTH);
    }

    /**
     * Holds the leave year start still until this transaction ends (a shared, transaction-scoped advisory lock: an
     * opening takes it, and many openings take it at once) and answers the month as committed. SaveLeaveYearStart
     * takes the same lock alone, so a change of the start and an opening take turns (L2 review m2): the change sees
     * the opening, or the opening reads the changed month. Throws NotInTransaction outside a transaction.
     */
    public function holdStartMonth(): int
    {
        Transactions::requireTransaction('LeavePolicies::holdStartMonth()');
        DB::select('select pg_advisory_xact_lock_shared(hashtext(?))', [$this->startMonthLock()]);

        return $this->settings->fresh(self::START_MONTH)->int(self::START_MONTH);
    }

    /**
     * The lock holdStartMonth() shares, taken alone until this transaction ends: by SaveLeaveYearStart only. Answers
     * the month as committed.
     */
    public function lockStartMonth(): int
    {
        Transactions::requireTransaction('LeavePolicies::lockStartMonth()');
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [$this->startMonthLock()]);

        return $this->settings->fresh(self::START_MONTH)->int(self::START_MONTH);
    }

    /** The leave year today falls in, in the school's time zone. */
    public function currentYear(): int
    {
        return LeaveYear::containing($this->clock->today(), $this->startMonth());
    }

    /**
     * The leave year just ended while days may still be recorded against it (the first 30 days of the current one,
     * D27), else null.
     */
    public function lateYear(): ?int
    {
        return self::lateYearOn($this->clock->today(), $this->startMonth());
    }

    /**
     * The leave year before the one $today falls in, while $today is within its first 30 days (D27), else null. Dates
     * are compared as Y-m-d text, so no time zone counts.
     */
    public static function lateYearOn(CarbonImmutable $today, int $startMonth): ?int
    {
        $before = LeaveYear::containing($today, $startMonth) - 1;

        return $today->toDateString() <= LeaveYear::lateRecordUntil($before, $startMonth)->toDateString() ? $before : null;
    }

    private function startMonthLock(): string
    {
        return 'leave_year_start:'.$this->current->require()->id;
    }
}
