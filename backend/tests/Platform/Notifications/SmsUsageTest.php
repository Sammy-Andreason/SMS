<?php

declare(strict_types=1);

use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Money\Money;
use App\Platform\Notifications\Jobs\RebuildSmsUsageJob;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use App\Platform\Notifications\SmsCapReached;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enableNotifications();
    fakeSmsInstall();
    config(['sms.segment_cost_amount' => 30]);
});

function sendIn(School $school, string $text): void
{
    inSchool($school, function () use ($text): void {
        app()->forgetInstance(SmsUsage::class);

        try {
            app(Notifier::class)->send('notice.reminder', new Recipient('guardian', (string) Str::uuid7(), '+97517123456'), $text);
        } catch (SmsCapReached) {
        }
    });
}

/** @return array{count: int, segments: int, cost: int} the school's stored usage for the month starting $month */
function storedUsage(string $month): array
{
    $row = dbRows('select count, segments, cost_amount from sms_usage_monthly where month = ?', [$month])[0] ?? ['count' => 0, 'segments' => 0, 'cost_amount' => 0];
    $int = fn (mixed $value): int => is_int($value) ? $value : -1;

    return ['count' => $int($row['count']), 'segments' => $int($row['segments']), 'cost' => $int($row['cost_amount'])];
}

it('rebuilt usage equals incremental', function (): void {
    [$a, $b] = twoSchools();
    $a->forceFill(['sms_monthly_cap' => 3])->save();
    $b->forceFill(['sms_monthly_cap' => 100])->save();

    sendIn($a, 'One segment.');
    sendIn($a, str_repeat('a', 300)); // two segments
    sendIn($b, 'Another school.');
    // A failed send stays counted.
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function send(string $e164, string $message): void
        {
            throw new RuntimeException('Gateway down.');
        }
    });
    sendIn($a, 'Failed.');
    // Past the cap (3 of 3 messages used): skipped, never counted.
    sendIn($a, str_repeat('b', 300));

    inSchool($a, function (): void {
        $month = app(SchoolClock::class)->today()->startOfMonth();
        // Last month's delivery belongs to last month only.
        NotificationDelivery::factory()->create(['created_at' => $month->subSecond()->utc(), 'segments' => 3, 'cost_amount' => Money::chhetrum(90)]);

        expect(NotificationDelivery::query()->count())->toBe(5);
        $incremental = storedUsage($month->toDateString());
        expect($incremental)->toBe(['count' => 3, 'segments' => 4, 'cost' => 120]);

        // What it read under its lock, and what it wrote: the same, so the meter had not drifted.
        expect(app(SmsUsage::class)->rebuild($month))->toBe(['stored' => $incremental, 'rebuilt' => $incremental])
            ->and(storedUsage($month->toDateString()))->toBe($incremental)
            // Any instant in the month names it.
            ->and(app(SmsUsage::class)->rebuild($month->addDays(20))['rebuilt'])->toBe($incremental)
            // Last month had no row: it gets one, from its delivery.
            ->and(app(SmsUsage::class)->rebuild($month->subMonth()))->toBe(['stored' => ['count' => 0, 'segments' => 0, 'cost' => 0], 'rebuilt' => ['count' => 1, 'segments' => 3, 'cost' => 90]])
            ->and(storedUsage($month->subMonth()->toDateString()))->toBe(['count' => 1, 'segments' => 3, 'cost' => 90]);
    });

    inSchool($b, fn () => expect(app(SmsUsage::class)->rebuild(app(SchoolClock::class)->today())['rebuilt'])->toBe(['count' => 1, 'segments' => 1, 'cost' => 30]));
});

it('rebuilds this month and last month when they drifted, and logs each difference', function (): void {
    [$a] = twoSchools();
    $a->forceFill(['sms_monthly_cap' => 100])->save();
    sendIn($a, 'One.');
    $log = Log::spy();

    inSchool($a, function () use ($a): void {
        $month = app(SchoolClock::class)->today()->startOfMonth();
        $last = $month->subMonth()->toDateString();
        DB::table('sms_usage_monthly')->update(['count' => 7, 'segments' => 8]);
        // Last month's row counts SMS no delivery shows (sent late on its last day, say, then drifted).
        DB::table('sms_usage_monthly')->insert(['id' => (string) Str::uuid7(), 'school_id' => $a->id, 'month' => $last, 'count' => 9, 'segments' => 9, 'cost_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);

        (new RebuildSmsUsageJob)->handle(app(SmsUsage::class), app(SchoolClock::class));

        expect(storedUsage($month->toDateString()))->toBe(['count' => 1, 'segments' => 1, 'cost' => 30])
            ->and(storedUsage($last))->toBe(['count' => 0, 'segments' => 0, 'cost' => 0]);
    });

    $log->shouldHaveReceived('warning')->twice();
    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'SMS usage')
        && $context['stored'] === ['count' => 7, 'segments' => 8, 'cost' => 30] && $context['rebuilt'] === ['count' => 1, 'segments' => 1, 'cost' => 30]);
    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['stored'] === ['count' => 9, 'segments' => 9, 'cost' => 0] && $context['rebuilt'] === ['count' => 0, 'segments' => 0, 'cost' => 0]);
});

it('logs nothing when the months agree, and leaves a last month with no SMS without a row', function (): void {
    [$a] = twoSchools();
    $a->forceFill(['sms_monthly_cap' => 100])->save();
    sendIn($a, 'One.');
    $log = Log::spy();

    inSchool($a, fn () => (new RebuildSmsUsageJob)->handle(app(SmsUsage::class), app(SchoolClock::class)));

    $log->shouldNotHaveReceived('warning');
    expect(inSchool($a, fn (): int => DB::table('sms_usage_monthly')->count()))->toBe(1);
});

it('schedules the rebuild nightly as one job per active school', function (): void {
    [$a, $b] = twoSchools();
    $b->forceFill(['is_active' => false])->save();
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'sms:rebuild-usage'));

    expect($event?->expression)->toBe('0 1 * * *')
        ->and((string) $event?->command)->toContain('--all-schools');

    Artisan::call('sms:rebuild-usage', ['--all-schools' => true]);

    $schools = Queue::pushed(RebuildSmsUsageJob::class)->map(fn (mixed $job): string => $job instanceof RebuildSmsUsageJob ? $job->schoolId : '')->all();
    expect($schools)->toContain($a->id)
        ->and(in_array($b->id, $schools, true))->toBeFalse();
});
