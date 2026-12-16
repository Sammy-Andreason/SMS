<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\Actions\MarkStaffDay;
use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Contracts\StaffTodayRow;
use App\Modules\Leave\Contracts\StaffTodayView;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffPosition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * The staff board's school (Stage 2 part 2 D1), on LeaveAsks' school: Karma Dorji (a facilitator) with casual leave
 * approved for Wednesday 10 to Friday 12 March 2027, Pema Choden (the principal), Deki Wangmo (the school admin, a
 * "School administrator" since January and a "Vice principal" only from April) and Tshering Wangdi (no login). Built
 * on Monday 1 March; the clock is then left at Wednesday 10 March, 10:00 in Thimphu (04:00 UTC), with Deki signed in.
 */
final readonly class StaffBoard
{
    private function __construct(public LeaveAsks $leave, public Staff $tshering, public LeaveRequest $karmaLeave) {}

    public static function school(): self
    {
        Carbon::setTestNow('2027-03-01 04:00:00');
        $leave = LeaveAsks::school();
        $request = $leave->approve($leave->principal, $leave->ask($leave->karma, ['from_date' => '2027-03-10', 'to_date' => '2027-03-12']));

        $tshering = inSchool($leave->school, function () use ($leave): Staff {
            StaffPosition::factory()->create(['staff_id' => $leave->adminStaff->id, 'title' => 'School administrator', 'effective_from' => '2027-01-04']);
            StaffPosition::factory()->create(['staff_id' => $leave->adminStaff->id, 'title' => 'Vice principal', 'effective_from' => '2027-04-01']);

            return Staff::factory()->create(['name' => 'Tshering Wangdi']);
        });

        Carbon::setTestNow('2027-03-10 04:00:00');
        ActsInSchool::signedIn($leave->school, $leave->admin);

        return new self($leave, $tshering, $request);
    }

    /** Deki checks in at 07:52 in Thimphu (01:52 UTC) today; the clock goes back to 10:00 after. Deki stays signed in. */
    public function dekiChecksInAt0752(): StaffAttendanceDay
    {
        $now = Carbon::now();
        Carbon::setTestNow('2027-03-10 01:52:00');
        ActsInSchool::signedIn($this->leave->school, $this->leave->admin);
        $day = app(CheckIn::class)->handle();
        Carbon::setTestNow($now);

        return $day;
    }

    /** Deki, the school admin, marks $staff's $day (today when null). Leaves Deki signed in. */
    public function mark(Staff $staff, StaffDayStatus $status, ?string $day = null): StaffAttendanceDay
    {
        ActsInSchool::signedIn($this->leave->school, $this->leave->admin);

        return app(MarkStaffDay::class)->handle($staff, self::day($day), $status);
    }

    /** The board on $day (today when null), as part 3 reads it. */
    public function on(?string $day = null): StaffTodayView
    {
        return inSchool($this->leave->school, fn (): StaffTodayView => app(StaffToday::class)->on(self::day($day)));
    }

    /**
     * The names in each list of $view.
     *
     * @return array{present: list<string>, on_leave: list<string>, absent: list<string>, not_marked: list<string>}
     */
    public static function names(StaffTodayView $view): array
    {
        return ['present' => self::of($view->present), 'on_leave' => self::of($view->onLeave), 'absent' => self::of($view->absent), 'not_marked' => self::of($view->notMarked)];
    }

    /**
     * @param  list<StaffTodayRow>  $rows
     * @return list<string>
     */
    private static function of(array $rows): array
    {
        return array_map(fn (StaffTodayRow $row): string => $row->name, $rows);
    }

    /** $day, or today in Thimphu when null. */
    private static function day(?string $day): CarbonImmutable
    {
        return $day === null ? CarbonImmutable::now('Asia/Thimphu')->startOfDay() : CarbonImmutable::parse($day);
    }
}
