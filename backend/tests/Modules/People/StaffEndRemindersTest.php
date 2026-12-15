<?php

declare(strict_types=1);

use App\Modules\People\Jobs\RemindStaffEndDates;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffEndReminder;
use App\Modules\People\StaffEndKind;
use App\Platform\Authorization\Role;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActsInSchool;

/**
 * Contract and probation end reminders (P5, T13): once per staff member, kind and end date, on the first daily run
 * within 30 days of the date, to every principal, inbox and push (Review Focus 5).
 */
beforeEach(function (): void {
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Sets the clock to $schoolDate at 02:00 in Thimphu, which is 20:00 UTC the day before: the school's today and the
 * UTC date differ, so a count from the UTC date is a day out.
 */
function endRemindersOn(string $schoolDate): void
{
    Carbon::setTestNow(CarbonImmutable::parse("{$schoolDate} 02:00", 'Asia/Thimphu'));
}

/** Runs the job in $school, as its worker would. */
function remindStaffEnds(School $school): void
{
    inSchool($school, fn () => app()->call([new RemindStaffEndDates, 'handle']));
}

/**
 * A principal of $school, signed in once (a login and a phone); returns their staff id.
 */
function endRemindersPrincipal(School $school, string $email, string $phone): string
{
    $user = ActsInSchool::userWithRole($school, Role::Principal, $email);

    return inSchool($school, function () use ($user, $email, $phone): string {
        DeviceToken::factory()->create(['user_id' => $user->id, 'token' => $phone]);

        return Staff::query()->where('email', $email)->firstOrFail()->id;
    });
}

/**
 * @param  array<string, mixed>  $data
 */
function endingStaff(School $school, array $data): Staff
{
    return inSchool($school, fn (): Staff => Staff::factory()->create(['name' => 'Karma Wangchuk', ...$data]));
}

/**
 * The inbox notices of $school, as "type recipient: title / body", sorted.
 *
 * @return list<string>
 */
function endReminderInbox(School $school): array
{
    return inSchool($school, fn (): array => array_values(InboxNotification::query()->orderBy('id')->get()
        ->map(fn (InboxNotification $n): string => "{$n->type} {$n->recipient_id}: {$n->title} / {$n->body}")
        ->sort()->values()->all()));
}

it('reminds every principal once, 30 days before a contract end, in the inbox and by push', function (): void {
    [$a, $b] = twoSchools();
    $ugyen = endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    $choki = endRemindersPrincipal($a, 'choki@example.com', 'choki-phone');
    $karma = endingStaff($a, ['contract_ends_on' => '2027-02-11']);
    // Another school's principal hears nothing of it.
    $other = endRemindersPrincipal($b, 'other@example.com', 'other-phone');

    // 31 days ahead: not yet.
    endRemindersOn('2027-01-11');
    remindStaffEnds($a);
    expect(endReminderInbox($a))->toBe([])
        ->and(fakePush()->sent())->toBe([]);

    // 30 days ahead, by the school's date (the UTC date is still the 11th).
    endRemindersOn('2027-01-12');
    remindStaffEnds($a);

    $body = "Karma Wangchuk's contract ends on 11 Feb 2027, in 30 days. Ask the office to renew it or record the change.";
    expect(endReminderInbox($a))->toBe([
        "people.staff_contract_ending {$ugyen}: Contract ends soon: Karma Wangchuk / {$body}",
        "people.staff_contract_ending {$choki}: Contract ends soon: Karma Wangchuk / {$body}",
    ]);

    $row = inSchool($a, fn (): InboxNotification => InboxNotification::query()->where('recipient_id', $ugyen)->firstOrFail());
    expect($row->target_kind)->toBe('people.staff')
        ->and($row->target_id)->toBe($karma->id)
        ->and($row->student_id)->toBeNull();

    // One push to each principal's phone, opening the staff member.
    $pushes = fakePush()->sent();
    expect($pushes)->toHaveCount(2)
        ->and(array_map(fn (array $push): ?string => $push['message']->recordId, $pushes))->toBe([$karma->id, $karma->id]);

    // The reminder is kept, once.
    $reminder = inSchool($a, fn (): StaffEndReminder => StaffEndReminder::query()->sole());
    expect($reminder->staff_id)->toBe($karma->id)
        ->and($reminder->kind)->toBe(StaffEndKind::Contract)
        ->and($reminder->ends_on->toDateString())->toBe('2027-02-11')
        ->and($reminder->sent_at->toIso8601String())->toBe(now()->toIso8601String());

    // The next days' runs tell nobody again.
    foreach (['2027-01-12', '2027-01-13', '2027-02-11'] as $day) {
        endRemindersOn($day);
        remindStaffEnds($a);
    }
    expect(endReminderInbox($a))->toHaveCount(2)
        ->and(fakePush()->sent())->toHaveCount(2)
        ->and(inSchool($a, fn (): int => StaffEndReminder::query()->count()))->toBe(1)
        ->and(endReminderInbox($b))->toBe([])
        ->and($other)->not->toBe($ugyen);

    // No email: the type names inbox and push only.
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('reminds on the next run when the scheduler missed the day 30 days before', function (): void {
    [$a] = twoSchools();
    $ugyen = endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    endingStaff($a, ['contract_ends_on' => '2027-02-11']);

    // No run on the 12th (30 days ahead) nor the 13th: the 14th reminds, with the days as they now are.
    endRemindersOn('2027-01-14');
    remindStaffEnds($a);

    expect(endReminderInbox($a))->toBe([
        "people.staff_contract_ending {$ugyen}: Contract ends soon: Karma Wangchuk / Karma Wangchuk's contract ends on 11 Feb 2027, in 28 days. Ask the office to renew it or record the change.",
    ]);
});

it('reminds at once for an end date set 10 days ahead, and never for a past date', function (): void {
    [$a] = twoSchools();
    $ugyen = endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    endingStaff($a, ['contract_ends_on' => '2027-01-22']);
    endingStaff($a, ['name' => 'Pema Lhamo', 'contract_ends_on' => '2027-01-11']);
    endingStaff($a, ['name' => 'Dorji Wangdi', 'contract_ends_on' => '2026-06-30']);

    endRemindersOn('2027-01-12');
    remindStaffEnds($a);

    expect(endReminderInbox($a))->toBe([
        "people.staff_contract_ending {$ugyen}: Contract ends soon: Karma Wangchuk / Karma Wangchuk's contract ends on 22 Jan 2027, in 10 days. Ask the office to renew it or record the change.",
    ])->and(inSchool($a, fn (): int => StaffEndReminder::query()->count()))->toBe(1);

    // A date ending today is still within the window: the run that day reminds.
    endingStaff($a, ['name' => 'Sonam Choden', 'contract_ends_on' => '2027-01-12']);
    remindStaffEnds($a);
    expect(endReminderInbox($a))->toHaveCount(2)
        ->and(implode("\n", endReminderInbox($a)))->toContain("Sonam Choden's contract ends on 12 Jan 2027, today.");
});

it('reminds again when the end date is changed, and not twice for the same date', function (): void {
    [$a] = twoSchools();
    $ugyen = endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    $karma = endingStaff($a, ['contract_ends_on' => '2027-02-11']);

    endRemindersOn('2027-01-12');
    remindStaffEnds($a);
    expect(endReminderInbox($a))->toHaveCount(1);

    // The contract is moved a week earlier: a new date, so a new reminder.
    inSchool($a, fn () => $karma->forceFill(['contract_ends_on' => '2027-02-04'])->save());
    remindStaffEnds($a);
    expect(endReminderInbox($a))->toHaveCount(2)
        ->and(implode("\n", endReminderInbox($a)))->toContain("Karma Wangchuk's contract ends on 4 Feb 2027, in 23 days.");

    // Moved back to the first date, already reminded: nothing more.
    inSchool($a, fn () => $karma->forceFill(['contract_ends_on' => '2027-02-11'])->save());
    remindStaffEnds($a);
    expect(endReminderInbox($a))->toHaveCount(2)
        ->and(inSchool($a, fn (): array => StaffEndReminder::query()->orderBy('ends_on')->get()->map(fn (StaffEndReminder $r): string => $r->ends_on->toDateString())->all()))
        ->toBe(['2027-02-04', '2027-02-11'])
        ->and($ugyen)->toBeString();
});

it('does the same for probation, and skips an archived staff member', function (): void {
    [$a] = twoSchools();
    $ugyen = endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    // Both ends in the window: two reminders, one of each kind.
    $karma = endingStaff($a, ['contract_ends_on' => '2027-02-11', 'probation_ends_on' => '2027-01-13']);
    $gone = endingStaff($a, ['name' => 'Pema Lhamo', 'contract_ends_on' => '2027-01-20', 'probation_ends_on' => '2027-01-20']);
    inSchool($a, fn () => $gone->forceFill(['archived_at' => now()])->save());

    endRemindersOn('2027-01-12');
    remindStaffEnds($a);

    expect(endReminderInbox($a))->toBe([
        "people.staff_contract_ending {$ugyen}: Contract ends soon: Karma Wangchuk / Karma Wangchuk's contract ends on 11 Feb 2027, in 30 days. Ask the office to renew it or record the change.",
        "people.staff_probation_ending {$ugyen}: Probation ends soon: Karma Wangchuk / Karma Wangchuk's probation ends on 13 Jan 2027, in 1 day.",
    ]);
    $kinds = inSchool($a, fn (): array => StaffEndReminder::query()->orderBy('kind')->get()
        ->map(fn (StaffEndReminder $r): string => "{$r->staff_id} {$r->kind->value} {$r->ends_on->toDateString()}")->all());
    expect($kinds)->toBe(["{$karma->id} contract 2027-02-11", "{$karma->id} probation 2027-01-13"]);

    // A principal who is archived is told nothing; a school with no principal keeps no reminder, so one appointed
    // later still hears of it (ruling T82).
    inSchool($a, fn () => Staff::query()->whereKey($ugyen)->firstOrFail()->forceFill(['archived_at' => now()])->save());
    endingStaff($a, ['name' => 'Sonam Choden', 'probation_ends_on' => '2027-01-30']);
    remindStaffEnds($a);
    expect(inSchool($a, fn (): int => StaffEndReminder::query()->count()))->toBe(2);

    $tashi = endRemindersPrincipal($a, 'tashi@example.com', 'tashi-phone');
    remindStaffEnds($a);
    expect(endReminderInbox($a))->toContain("people.staff_probation_ending {$tashi}: Probation ends soon: Sonam Choden / Sonam Choden's probation ends on 30 Jan 2027, in 18 days.")
        ->and(inSchool($a, fn (): int => StaffEndReminder::query()->count()))->toBe(3);
});

it('puts no name in the push', function (): void {
    [$a] = twoSchools();
    endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    $karma = endingStaff($a, ['probation_ends_on' => '2027-01-20']);

    endRemindersOn('2027-01-12');
    remindStaffEnds($a);

    $pushes = fakePush()->sent();
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]['message']->recordId)->toBe($karma->id);
    $payload = serialize($pushes[0]['message']);
    expect(str_contains($payload, 'Karma'))->toBeFalse()
        ->and(str_contains($payload, 'Wangchuk'))->toBeFalse()
        ->and(str_contains($payload, '2027-01-20'))->toBeFalse()
        ->and(str_contains($payload, '20 Jan'))->toBeFalse();
});

it('schedules the reminders every hour, queued for each active school from 07:00 in its own time zone', function (): void {
    [$a, $b] = twoSchools();
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === RemindStaffEndDates::SCHEDULE);
    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 * * * *');

    // 06:00 in Thimphu (00:00 UTC): none. From 07:00 (01:00 UTC, ruling T86) to the day's last hour (ruling T93): every
    // active school, once each hour; the job itself tells each end date once.
    Carbon::setTestNow(CarbonImmutable::parse('2027-01-12 06:00', 'Asia/Thimphu'));
    $event?->run(app());
    expect(Queue::pushed(RemindStaffEndDates::class))->toHaveCount(0);
    foreach (['2027-01-12 07:00', '2027-01-12 08:00', '2027-01-12 23:00'] as $at) {
        Carbon::setTestNow(CarbonImmutable::parse($at, 'Asia/Thimphu'));
        $event?->run(app());
    }
    $schools = Queue::pushed(RemindStaffEndDates::class)->map(fn (mixed $job): string => $job instanceof RemindStaffEndDates ? $job->schoolId : '')->all();
    expect(array_count_values($schools))->toMatchArray([$a->id => 3, $b->id => 3]);
});

it('is due from 07:00 in the school\'s own zone, whatever its offset from UTC', function (): void {
    [$a, $b] = twoSchools();
    // A half-hour zone: 07:00 there is 01:30 UTC, half an hour after Thimphu's.
    $b->update(['timezone' => 'Asia/Kolkata']);
    $due = fn (School $school, string $utc): bool => inSchool($school, function () use ($utc): bool {
        Carbon::setTestNow(CarbonImmutable::parse($utc, 'UTC'));

        return RemindStaffEndDates::isDue();
    });

    expect([$due($a, '2027-01-12 00:59'), $due($a, '2027-01-12 01:00'), $due($a, '2027-01-12 17:59')])->toBe([false, true, true])
        // 18:00 UTC is midnight in Thimphu: a new day, not yet 07:00.
        ->and($due($a, '2027-01-12 18:00'))->toBeFalse()
        ->and([$due($b, '2027-01-12 01:00'), $due($b, '2027-01-12 01:29'), $due($b, '2027-01-12 01:30'), $due($b, '2027-01-12 18:29')])->toBe([false, false, true, true])
        ->and($due($b, '2027-01-12 18:30'))->toBeFalse();
});

it('reminds of an end date set to today after the morning run, on a later run that day', function (): void {
    [$a] = twoSchools();
    $ugyen = endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    Carbon::setTestNow(CarbonImmutable::parse('2027-01-12 07:00', 'Asia/Thimphu'));
    remindStaffEnds($a);
    // At 10:00 the office records a contract that ends today; the 11:00 run tells the principal.
    $karma = endingStaff($a, ['contract_ends_on' => '2027-01-12']);
    Carbon::setTestNow(CarbonImmutable::parse('2027-01-12 11:00', 'Asia/Thimphu'));
    remindStaffEnds($a);

    expect(endReminderInbox($a))->toBe([
        "people.staff_contract_ending {$ugyen}: Contract ends soon: Karma Wangchuk / Karma Wangchuk's contract ends on 12 Jan 2027, today. Ask the office to renew it or record the change.",
    ])->and(inSchool($a, fn (): array => StaffEndReminder::query()->pluck('staff_id')->all()))->toBe([$karma->id]);
});

it('keeps no reminder when its notice fails, so the next run tells it', function (): void {
    [$a] = twoSchools();
    $ugyen = endRemindersPrincipal($a, 'ugyen@example.com', 'ugyen-phone');
    endingStaff($a, ['contract_ends_on' => '2027-02-11']);
    endRemindersOn('2027-01-12');

    // The inbox write fails once, after the reminder's row was inserted in the same transaction.
    $broken = true;
    DB::listen(function (QueryExecuted $query) use (&$broken): void {
        if ($broken && str_starts_with($query->sql, 'insert into "notifications"')) {
            $broken = false;
            throw new RuntimeException('The inbox is down.');
        }
    });
    expect(fn () => remindStaffEnds($a))->toThrow(RuntimeException::class, 'The inbox is down.')
        ->and(inSchool($a, fn (): int => StaffEndReminder::query()->count()))->toBe(0)
        ->and(endReminderInbox($a))->toBe([]);

    remindStaffEnds($a);
    expect(endReminderInbox($a))->toHaveCount(1)
        ->and(inSchool($a, fn (): int => StaffEndReminder::query()->count()))->toBe(1)
        ->and($ugyen)->not->toBe('');
});
