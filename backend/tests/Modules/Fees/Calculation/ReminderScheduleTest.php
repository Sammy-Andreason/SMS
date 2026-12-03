<?php

declare(strict_types=1);

use App\Modules\Fees\Calculation\ReminderSchedule;
use Carbon\CarbonImmutable;

/**
 * The step due on $today for a charge due on 10 March 2026, with D30's days (3, 10, 20, then every 30), or $days;
 * $taken the last reminder that took a step for that due day, $sent the last one sent, $gap the fewest days between
 * two sent (none by default here; the sender passes ReminderSettings::MIN_GAP_DAYS).
 *
 * @param  list<int>  $days
 */
function rsStep(string $today, ?string $taken = null, array $days = [3, 10, 20], int $repeat = 30, ?string $sent = null, int $gap = 0): ?int
{
    $day = fn (?string $on): ?CarbonImmutable => $on === null ? null : CarbonImmutable::parse($on);

    return ReminderSchedule::stepDue(CarbonImmutable::parse('2026-03-10'), CarbonImmutable::parse($today), $days, $repeat, $day($taken), $day($sent), $gap);
}

it('sends nothing before the first step\'s day', function (): void {
    expect(rsStep('2026-03-10'))->toBeNull()
        ->and(rsStep('2026-03-12'))->toBeNull()
        // A day before the due day too.
        ->and(rsStep('2026-03-01'))->toBeNull();
});

it('takes steps 3, 10 and 20 days after the oldest due day, each once', function (): void {
    expect(rsStep('2026-03-13'))->toBe(1)
        ->and(rsStep('2026-03-13', '2026-03-13'))->toBeNull()
        ->and(rsStep('2026-03-19', '2026-03-13'))->toBeNull()
        ->and(rsStep('2026-03-20', '2026-03-13'))->toBe(2)
        ->and(rsStep('2026-03-20', '2026-03-20'))->toBeNull()
        ->and(rsStep('2026-03-29', '2026-03-20'))->toBeNull()
        ->and(rsStep('2026-03-30', '2026-03-20'))->toBe(3)
        ->and(rsStep('2026-03-30', '2026-03-30'))->toBeNull()
        // A step taken late (the cap, a day the queue was down) is taken from its own day on.
        ->and(rsStep('2026-03-25', '2026-03-22'))->toBeNull();
});

it('repeats every 30 days after the last step', function (): void {
    // Day 20 is step 3; day 50 step 4, day 80 step 5; each day between owes nothing new.
    expect(rsStep('2026-04-28', '2026-03-30'))->toBeNull()
        ->and(rsStep('2026-04-29', '2026-03-30'))->toBe(4)
        ->and(rsStep('2026-04-29', '2026-04-29'))->toBeNull()
        ->and(rsStep('2026-05-28', '2026-04-29'))->toBeNull()
        ->and(rsStep('2026-05-29', '2026-04-29'))->toBe(5)
        // Another school's repeat: every 7 days after day 20.
        ->and(rsStep('2026-04-05', '2026-03-30', repeat: 7))->toBeNull()
        ->and(rsStep('2026-04-06', '2026-03-30', repeat: 7))->toBe(4)
        ->and(rsStep('2026-04-12', '2026-04-06', repeat: 7))->toBeNull()
        ->and(rsStep('2026-04-13', '2026-04-06', repeat: 7))->toBe(5);
});

it('owes only the latest step reached, so missed steps are not sent one a day', function (): void {
    // First seen at day 25 (a student whose reminders were off, or the cap stopped them): step 3 only.
    expect(rsStep('2026-04-04'))->toBe(3)
        ->and(rsStep('2026-04-05', '2026-04-04'))->toBeNull()
        // At day 12 with step 1 never taken: step 2.
        ->and(rsStep('2026-03-22'))->toBe(2)
        // At day 60 with nothing taken: step 4.
        ->and(rsStep('2026-05-09'))->toBe(4);
});

it('reads the school\'s own days, and one step alone repeats from it', function (): void {
    expect(rsStep('2026-03-15', days: [5]))->toBe(1)
        ->and(rsStep('2026-03-14', days: [5]))->toBeNull()
        ->and(rsStep('2026-04-14', '2026-03-15', days: [5]))->toBe(2)
        ->and(rsStep('2026-03-17', days: [7, 14]))->toBe(1)
        ->and(rsStep('2026-03-24', '2026-03-17', days: [7, 14]))->toBe(2);
});

it('keeps what was taken when the school changes its days (review M4)', function (): void {
    // Days 3, 10, 20 then every 30: taken on day 50 (29 April). Changed to 7, 14 then every 30: at day 60 the latest
    // step reached is day 44 (23 April), taken already by the reminder of 29 April; the next is day 74 (23 May),
    // not day 104 as counting steps by position would make it.
    expect(rsStep('2026-05-09', '2026-04-29', days: [7, 14]))->toBeNull()
        ->and(rsStep('2026-05-22', '2026-04-29', days: [7, 14]))->toBeNull()
        ->and(rsStep('2026-05-23', '2026-04-29', days: [7, 14]))->toBe(4);
});

it('holds a step until the fewest days since the last SMS have passed (review M3)', function (): void {
    // First seen on day 9 and sent step 1; step 2 (day 10) waits seven days from it, then goes on day 16.
    expect(rsStep('2026-03-20', '2026-03-19', sent: '2026-03-19', gap: 7))->toBeNull()
        ->and(rsStep('2026-03-25', '2026-03-19', sent: '2026-03-19', gap: 7))->toBeNull()
        ->and(rsStep('2026-03-26', '2026-03-19', sent: '2026-03-19', gap: 7))->toBe(2)
        // Step 3 (day 20) then waits for 2 April, seven days after the 26th.
        ->and(rsStep('2026-03-30', '2026-03-26', sent: '2026-03-26', gap: 7))->toBeNull()
        ->and(rsStep('2026-04-02', '2026-03-26', sent: '2026-03-26', gap: 7))->toBe(3)
        // The gap counts the last SMS sent for any charge: a new oldest due day (the oldest paid) starts its steps,
        // but not within it.
        ->and(rsStep('2026-03-13', sent: '2026-03-10', gap: 7))->toBeNull()
        ->and(rsStep('2026-03-17', sent: '2026-03-10', gap: 7))->toBe(1);
});

it('compares calendar days, whatever zone the dates carry', function (): void {
    // The school's 13 March begins at 18:00 UTC on the 12th in Thimphu: still day 3.
    $today = CarbonImmutable::parse('2026-03-13 00:00', 'Asia/Thimphu');
    $due = CarbonImmutable::parse('2026-03-10');

    expect(ReminderSchedule::stepDue($due, $today, [3, 10, 20], 30, null))->toBe(1)
        ->and(ReminderSchedule::stepDue($due, CarbonImmutable::parse('2026-03-12 23:59', 'Asia/Thimphu'), [3, 10, 20], 30, null))->toBeNull()
        // A step taken on the school's 13 March, read as a date column (midnight UTC): taken.
        ->and(ReminderSchedule::stepDue($due, $today, [3, 10, 20], 30, CarbonImmutable::parse('2026-03-13')))->toBeNull()
        ->and(ReminderSchedule::stepDue($due, CarbonImmutable::parse('2026-03-20 00:00', 'Asia/Thimphu'), [3, 10, 20], 30, null, CarbonImmutable::parse('2026-03-13'), 7))->toBe(2);
});
