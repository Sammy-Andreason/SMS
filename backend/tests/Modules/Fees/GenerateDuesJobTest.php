<?php

declare(strict_types=1);

use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\People\EnrolmentStatus;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Settings\Models\SchoolModule;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('runs at 02:00 school time for every enrolment not void, and audits one event with counts', function (): void {
    ['section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $void = FeeEnrolments::enrol($section, 'Dawa');
    $void->forceFill(['status' => EnrolmentStatus::Void])->save();

    // 01:00 in Thimphu (19:00 UTC): the hourly run returns at once.
    Carbon::setTestNow('2026-03-04 19:00:00');
    GenerateDuesJob::dispatchSync();
    expect(FeeCharge::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', GenerateDuesJob::AUDIT)->count())->toBe(0);

    // 02:00 in Thimphu, 5 March: March's charge for each enrolment not void, as of the school's today.
    Carbon::setTestNow('2026-03-04 20:00:00');
    GenerateDuesJob::dispatchSync();

    expect(FeeDues::rows($pema))->toBe([['TUI', '2026-03-01..2026-03-31', 1, 'Nu. 14,000.00', '2026-03-01', '2026-03-15']])
        ->and(FeeDues::rows($karma))->toHaveCount(1)
        ->and(FeeDues::rows($void))->toBe([])
        ->and(AuditEvent::query()->where('action', GenerateDuesJob::AUDIT)->sole()->after)->toEqual([
            'enrolments' => 2, 'charges' => 2, 'total' => 2_800_000, 'no_open_month' => 0, 'refused' => [], 'as_of' => '2026-03-05',
        ]);

    // The next night adds nothing, and says so.
    Carbon::setTestNow('2026-03-05 20:00:00');
    GenerateDuesJob::dispatchSync();
    expect(FeeCharge::query()->count())->toBe(2)
        ->and(AuditEvent::query()->where('action', GenerateDuesJob::AUDIT)->latest('occurred_at')->firstOrFail()->after['charges'] ?? null)->toBe(0);
});

it('schedules GenerateDuesJob every hour for each school with fees on', function (): void {
    [$on, $off] = twoSchools();
    inSchool($on, fn () => SchoolModule::factory()->create(['module_key' => 'fees', 'enabled_at' => now()]));
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === GenerateDuesJob::SCHEDULE);

    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 * * * *');

    $event?->run(app());

    $schools = Queue::pushed(GenerateDuesJob::class)->map(fn (mixed $job): string => $job instanceof GenerateDuesJob ? $job->schoolId : '')->all();
    expect($schools)->toBe([$on->id]);
});
