<?php

declare(strict_types=1);

namespace App\Modules\Overview\Actions;

use App\Modules\Overview\Models\RollCallReminder;
use App\Modules\Overview\OverviewPermission;
use App\Modules\Overview\Queries\TodayBoard;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\SchoolClock;

/**
 * The principal's "remind" on today's roll calls (G1, P29; `overview.roll_call.remind`): each section with no morning
 * roll call yet, whose taker is not the caller and was not reminded for it today (TodayBoard::toRemind) gets a
 * reminder row, once per section, day and taker (a stand-in after the taker reminded went on leave too, owner
 * decision D51); each of their takers is told once (`overview.roll_call_reminder`), naming their sections and
 * the caller. Refused on a day that is not a school day (409 overview.not_a_school_day) and when no section is left to
 * remind (409 overview.nothing_to_remind). A row another tap wrote first is left alone and told no one again.
 */
final readonly class RemindRollCall
{
    /** What the app opens from the notice: the roll call of its first section. */
    public const string TARGET_KIND = 'attendance.roll_call';

    public function __construct(private TodayBoard $board, private SchoolClock $clock, private Notifier $notifier, private Audiences $audiences) {}

    /** @return array{sections: list<string>, takers: int} the sections reminded, and how many of their takers were told */
    public function handle(): array
    {
        $access = AccessContext::require(OverviewPermission::ROLL_CALL_REMIND);
        $today = $this->clock->today();

        if (! $this->board->isSchoolDay($today)) {
            throw new Problem(409, ProblemCodes::OVERVIEW_NOT_A_SCHOOL_DAY);
        }

        return Transactions::run(function () use ($access, $today): array {
            $now = $this->clock->now();
            /** @var array<string, list<string>> $byTaker taker staff id => their sections reminded now */
            $byTaker = [];
            /** @var list<string> $reminded in the classes' order */
            $reminded = [];

            foreach ($this->board->toRemind($today, $access->staffId) as $due) {
                // On the day's unique key: a row another tap wrote first is found, not written again.
                $reminder = RollCallReminder::query()->createOrFirst(
                    ['reminder_date' => $today->toDateString(), 'section_id' => $due['section_id'], 'taker_staff_id' => $due['taker_staff_id']],
                    ['reminded_by_user_id' => $access->userId, 'reminded_at' => $now],
                );
                if ($reminder->wasRecentlyCreated) {
                    $byTaker[$due['taker_staff_id']][] = $due['section_id'];
                    $reminded[] = $due['section_id'];
                }
            }

            if ($byTaker === []) {
                throw new Problem(409, ProblemCodes::OVERVIEW_NOTHING_TO_REMIND);
            }

            $told = $this->tell($byTaker, $reminded, $today->format('D j M'), $this->callerName($access));

            return ['sections' => $reminded, 'takers' => $told];
        });
    }

    /**
     * Tells each taker of $byTaker; how many were told.
     *
     * @param  array<string, list<string>>  $byTaker
     * @param  list<string>  $sectionIds  every section of $byTaker
     */
    private function tell(array $byTaker, array $sectionIds, string $date, string $from): int
    {
        /** @var array<string, string> $labels section id => "V · A"; every id is a section here (toRemind read it) */
        $labels = Section::query()->with('schoolClass')->whereIn('id', $sectionIds)->get()
            ->mapWithKeys(fn (Section $section): array => [$section->id => $section->label()])->all();
        $told = 0;

        foreach ($byTaker as $takerId => $theirs) {
            // A taker archived since the list was read has no one to tell, and is not counted; their rows stand
            // (Phase G review M5).
            $to = $this->audiences->staff($takerId);
            if ($to === null) {
                continue;
            }

            $sections = implode(', ', array_map(fn (string $id): string => $labels[$id], $theirs));
            $told++;
            $this->notifier->notify('overview.roll_call_reminder', $to, new AppNotice(
                __('overview.notice.roll_call.title'),
                __('overview.notice.roll_call.body', ['sections' => $sections, 'date' => $date, 'name' => $from]),
                self::TARGET_KIND,
                $theirs[0],
            ));
        }

        return $told;
    }

    /** The caller's staff name, or their login's display name when they are no staff member here. */
    private function callerName(AccessContext $access): string
    {
        $name = $access->staffId === null ? null : Staff::query()->whereKey($access->staffId)->value('name');

        return is_string($name) ? $name : User::query()->findOrFail($access->userId)->display_name;
    }
}
