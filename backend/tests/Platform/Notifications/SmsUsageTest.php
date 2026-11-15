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

/** @return array{count: int, cost: int} the school's stored usage for the month starting $month */
function storedUsage(string $month): array
{
    $row = dbRows('select count, cost_amount from sms_usage_monthly where month = ?', [$month])[0] ?? ['count' => 0, 'cost_amount' => 0];
    $count = $row['count'];
    $cost = $row['cost_amount'];

    return ['count' => is_int($count) ? $count : -1, 'cost' => is_int($cost) ? $cost : -1];
}

it('rebuilt usage equals incremental', function (): void {
    [$a, $b] = twoSchools();
    $a->forceFill(['sms_monthly_cap' => 5])->save();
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
    // Past the cap (4 of 5 used, two more asked): skipped, never counted.
    sendIn($a, str_repeat('b', 300));

    inSchool($a, function (): void {
        $month = app(SchoolClock::class)->today()->startOfMonth();
        // Last month's delivery belongs to last month only.
        NotificationDelivery::factory()->create(['created_at' => $month->subSecond()->utc(), 'segments' => 3, 'cost_amount' => Money::chhetrum(90)]);

        expect(NotificationDelivery::query()->count())->toBe(5);
        $incremental = storedUsage($month->toDateString());
        expect($incremental)->toBe(['count' => 4, 'cost' => 120]);

        expect(app(SmsUsage::class)->rebuild($month))->toBe($incremental)
            ->and(storedUsage($month->toDateString()))->toBe($incremental)
            ->and(app(SmsUsage::class)->rebuild($month->subMonth()))->toBe(['count' => 3, 'cost' => 90]);
    });

    inSchool($b, fn () => expect(app(SmsUsage::class)->rebuild(app(SchoolClock::class)->today()->startOfMonth()))->toBe(['count' => 1, 'cost' => 30]));
});

it('rebuilds a month that drifted and logs the difference', function (): void {
    [$a] = twoSchools();
    $a->forceFill(['sms_monthly_cap' => 100])->save();
    sendIn($a, 'One.');
    $log = Log::spy();

    inSchool($a, function (): void {
        $month = app(SchoolClock::class)->today()->startOfMonth()->toDateString();
        DB::table('sms_usage_monthly')->update(['count' => 7]);

        (new RebuildSmsUsageJob)->handle(app(SmsUsage::class), app(SchoolClock::class));

        expect(storedUsage($month))->toBe(['count' => 1, 'cost' => 30]);
    });

    $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'SMS usage')
        && $context['stored'] === ['count' => 7, 'cost' => 30] && $context['rebuilt'] === ['count' => 1, 'cost' => 30]);
});

it('logs nothing when the month agrees', function (): void {
    [$a] = twoSchools();
    $a->forceFill(['sms_monthly_cap' => 100])->save();
    sendIn($a, 'One.');
    $log = Log::spy();

    inSchool($a, fn () => (new RebuildSmsUsageJob)->handle(app(SmsUsage::class), app(SchoolClock::class)));

    $log->shouldNotHaveReceived('warning');
});

it('schedules the rebuild nightly as a fan-out of one job per active school', function (): void {
    [$a, $b] = twoSchools();
    $b->forceFill(['is_active' => false])->save();
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === 'sms:rebuild-usage');

    expect($event?->expression)->toBe('0 1 * * *');
    $event?->run(app());

    $schools = Queue::pushed(RebuildSmsUsageJob::class)->map(fn (mixed $job): string => $job instanceof RebuildSmsUsageJob ? $job->schoolId : '')->all();
    expect($schools)->toContain($a->id)
        ->and(in_array($b->id, $schools, true))->toBeFalse();
});
