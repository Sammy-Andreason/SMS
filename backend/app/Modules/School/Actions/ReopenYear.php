<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reopens a closed academic year (owner decision O11; permission school.year.reopen, the school admin's alone):
 * the year becomes current again and the current year, if any, goes back to upcoming, in one transaction. The
 * demoted year's enrolments, placements and sections stay exactly as they are, even though it has some (owner:
 * allowed). Refused with a FieldError on status, before any write, unless the year is closed and is the closed
 * year that ended last (an older one would sit behind a closed year that ended after it).
 *
 * The school's year rows are locked first, as MakeYearCurrent locks them, and the decision is made on that fresh
 * state, not on the caller's copy. The current year is demoted before this one is promoted: the database allows
 * one current year per school.
 */
final readonly class ReopenYear
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(AcademicYear $year): void
    {
        $this->current->require();

        DB::transaction(function () use ($year): void {
            $years = AcademicYear::query()->lockForUpdate()->get();

            $target = $years->firstWhere('id', $year->id) ?? throw new FieldError('status', 'school.year.not_found');

            if ($target->status !== AcademicYearStatus::Closed) {
                throw new FieldError('status', 'school.year.reopen_not_closed');
            }

            if (self::latestClosed($years)?->id !== $target->id) {
                throw new FieldError('status', 'school.year.reopen_not_latest');
            }

            foreach ($years->where('status', AcademicYearStatus::Current) as $replacing) {
                $replacing->status = AcademicYearStatus::Upcoming;
                $replacing->save();
            }

            $target->status = AcademicYearStatus::Current;
            $target->save();
            $year->setRawAttributes($target->getAttributes(), true);
        });
    }

    /**
     * The id of the one year handle() would accept now (the closed year that ended last), or null when no year is
     * closed. For screens deciding where to offer Reopen; handle() decides again on locked rows.
     */
    public static function reopenableId(): ?string
    {
        $id = AcademicYear::query()->where('status', AcademicYearStatus::Closed)->orderByDesc('ends_on')->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * The closed year that ended last: the order reopenableId() asks the database for (years never overlap).
     *
     * @param  Collection<int, AcademicYear>  $years
     */
    private static function latestClosed(Collection $years): ?AcademicYear
    {
        return $years->where('status', AcademicYearStatus::Closed)->sortByDesc(fn (AcademicYear $y): string => $y->ends_on->toDateString())->first();
    }
}
