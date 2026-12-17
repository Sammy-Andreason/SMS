<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\SendFeeReminders;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\RaceHolder;

/*
 * Two reminder runs at once for one school (two workers, or a run and its retry; C13 carry 12), on two real
 * connections (the second-process pattern). Each student's reminder is written under its claim (ReminderClaims, a
 * transaction-scoped advisory lock) taken before the day's row is looked for, so the second run waits for the first
 * to commit its row, then finds it and sends nothing.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    fakeSmsInstall();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('two runs at once send nothing twice', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-03-01'));
        $mother = Guardian::factory()->create(['phone' => '+97517000001']);
        GuardianStudent::factory()->create(['guardian_id' => $mother->id, 'student_id' => $pema->student_id, 'role' => GuardianRole::Mother, 'is_primary' => true]);
        $r->school->forceFill(['sms_monthly_cap' => 100])->save();
        SchoolSetting::query()->create(['key' => 'fees.reminders.channel', 'value' => 'sms']);
        // Reminders start off (owner decision D2): accounts switched them on.
        SchoolSetting::query()->create(['key' => 'fees.reminders.enabled', 'value' => true]);
        app()->forgetInstance(SmsUsage::class);
        $today = app(SchoolClock::class)->today();

        // The other run, as SendFeeReminders does: Pema's claim, then her day's reminder row, held open.
        $holder = RaceHolder::start('fees_reminder_race_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['fee_reminder:'.$c['student'].':'.$c['day']]);
            $pdo->prepare("insert into fee_reminders (id, school_id, student_id, guardian_id, reminder_date, step, overdue_amount, oldest_due_on, outcome, delivery_id, created_at, updated_at) values (?, ?, ?, ?, ?, 10, 1400000, '2026-03-10', 'sent', ?, now(), now())")
                ->execute([$c['reminder'], $c['school'], $c['student'], $c['guardian'], $c['day'], $c['delivery']]);
            echo 'reminding';
            PHP, ['school' => $r->school->id, 'student' => $pema->student_id, 'guardian' => $mother->id, 'day' => $today->toDateString(), 'reminder' => (string) Str::uuid7(), 'delivery' => (string) Str::uuid7()]);

        $started = microtime(true);
        $counts = app(SendFeeReminders::class)->handle($today);
        $waited = microtime(true) - $started;

        // It listed Pema (the other run's row was not committed yet), waited on her claim, then found the row.
        expect($holder->output())->toBe('reminding')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($counts)->toMatchArray(['due' => 1, 'sent' => 0, 'already' => 1])
            ->and(fakeSms()->sent)->toBe([])
            ->and(FeeReminder::query()->count())->toBe(1)
            ->and(NotificationDelivery::query()->count())->toBe(0);
    });
});
