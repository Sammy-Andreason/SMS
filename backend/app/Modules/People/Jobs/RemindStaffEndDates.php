<?php

declare(strict_types=1);

namespace App\Modules\People\Jobs;

use App\Modules\People\Models\Staff;
use App\Modules\People\Queries\StaffEndReminders;
use App\Modules\People\StaffEndKind;
use App\Platform\Database\Transactions;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Hourly from SEND_HOUR to the end of the school's own day (routes/console.php, every active school; ruling T93):
 * reminds the principals of each contract and probation end of a not-archived staff member from the school's today to
 * DAYS_AHEAD days ahead (P5, T13).
 *
 * Once per staff member, kind and end date: the first run within the window writes its staff_end_reminders row
 * (on conflict do nothing) and only the run whose row is new tells anyone, so the day's later runs tell nobody again, a
 * missed run or a date set at short notice (even to today, after the morning's run) reminds on the next run, a
 * changed date reminds again, and a past date never does. Each reminder's row and
 * notices are one transaction: a failure leaves neither, and the next run tries again.
 *
 * Every principal gets an inbox notice and a push (the type names no email). The push carries only the type, the
 * school and the staff member's id (the Notifier, S9). A school with no principal writes nothing, so a principal
 * appointed later is still told (ruling T82).
 */
final class RemindStaffEndDates extends SchoolJob
{
    /** The schedule entry's name. */
    public const string SCHEDULE = 'people:remind-staff-end-dates';

    public const int DAYS_AHEAD = 30;

    /** The hour of the school's own day the reminders start: the principals' morning (ruling T86). */
    public const int SEND_HOUR = 7;

    /** The inbox notice's target: the app opens the staff member. */
    public const string TARGET_KIND = 'people.staff';

    /**
     * Whether it is SEND_HOUR or later in the current school's own day (ruling T93): the hourly schedule queues the job
     * from the school's morning to its midnight, whatever its zone, so a missed hour is caught within the day. Each
     * run after the first finds its reminders written and tells nobody.
     */
    public static function isDue(): bool
    {
        $clock = app(SchoolClock::class);

        return $clock->local($clock->now())->hour >= self::SEND_HOUR;
    }

    public function handle(SchoolClock $clock, Notifier $notifier, Audiences $audiences): void
    {
        $principals = $audiences->principals();
        if ($principals === []) {
            return;
        }

        $today = $clock->today();
        $from = $today->toDateString();
        $to = $today->addDays(self::DAYS_AHEAD)->toDateString();

        foreach (StaffEndKind::cases() as $kind) {
            $column = $kind->column();
            $staff = Staff::query()->active()->whereBetween($column, [$from, $to])->orderBy('id')->get(['id', 'name', $column]);

            foreach ($staff as $member) {
                $endsOn = match ($kind) {
                    StaffEndKind::Contract => $member->contract_ends_on,
                    StaffEndKind::Probation => $member->probation_ends_on,
                };
                if ($endsOn !== null) {
                    Transactions::run(fn () => $this->remind($notifier, $principals, $member, $kind, $endsOn->toDateString(), $from));
                }
            }
        }
    }

    /**
     * Writes the reminder of $member's $kind end on $date, and tells the principals only when the row is new.
     *
     * @param  list<Recipient>  $principals
     */
    private function remind(Notifier $notifier, array $principals, Staff $member, StaffEndKind $kind, string $date, string $today): void
    {
        if (! StaffEndReminders::insertNew($member->id, $kind, $date)) {
            return;
        }

        // From the two dates as written, each at midnight UTC: whole days, as the staff page counts them (T64).
        // A whole number of days as a float (Carbon 3): trans_choice() and the replacement read it as that number.
        $days = CarbonImmutable::parse($today, 'UTC')->diffInDays(CarbonImmutable::parse($date, 'UTC'));
        $values = [
            'name' => $member->name,
            'date' => CarbonImmutable::parse($date, 'UTC')->translatedFormat('j M Y'),
            // "today", "in 1 day" or "in N days", as the staff page words it (P5-m1).
            'when' => trans_choice('people.staff.ends_in', $days, ['days' => $days]),
        ];
        $notice = new AppNotice(
            __("people.notice.staff_{$kind->value}_ending.title", $values),
            __("people.notice.staff_{$kind->value}_ending.body", $values),
            self::TARGET_KIND,
            $member->id,
        );

        foreach ($principals as $principal) {
            $notifier->notify($kind->notificationType(), $principal, $notice);
        }
    }
}
