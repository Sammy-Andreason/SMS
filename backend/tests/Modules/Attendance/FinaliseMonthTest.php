<?php

declare(strict_types=1);

use App\Modules\Attendance\Actions\FinaliseMonth;
use App\Modules\Attendance\Livewire\Finalise;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\MonthFinalisation;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Sync\SyncCounter;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;

afterEach(function (): void {
    ActsInSchool::none();
});

/** FinaliseMonth as $user, signed in at $school, for the month of $month. */
function finaliseAs(School $school, User $user, string $month): MonthFinalisation
{
    Auth::forgetGuards();
    Auth::shouldUse('web');
    ActsInSchool::signedIn($school, $user);
    try {
        return app(FinaliseMonth::class)->handle(CarbonImmutable::parse($month));
    } finally {
        ActsInSchool::none();
    }
}

/** The FieldError FinaliseMonth refuses with, as "field|key", or null when it finalised. */
function finaliseRefusal(School $school, User $user, string $month): ?string
{
    try {
        finaliseAs($school, $user, $month);

        return null;
    } catch (FieldError $e) {
        return $e->field.'|'.$e->messageKey;
    }
}

it('holds an event for a finalised month even inside the window, and makes no new session there (S260)', function (): void {
    Queue::fake();
    $f = S::school();
    // Thursday 30 April's roll call, taken that day: four school days before Wednesday 6 May, inside the window.
    $april30 = S::id();
    Carbon::setTestNow('2026-04-30 04:00:00');
    S::push($f['school'], $f['karma'], S::body([S::morning($april30, $f['a'], '2026-04-30')], [], '2026-04-30T04:00:00Z'))->assertOk();
    Carbon::setTestNow(S::NOW);

    finaliseAs($f['school'], $f['deki'], '2026-04-01');

    // A change to the 30 April roll call, a first roll call for 29 April (not made: the month is finalised, S260) and
    // one for 5 May.
    [$april29, $may5] = [S::id(), S::id()];
    [$change, $first, $open] = [S::id(), S::id(), S::id()];
    $response = S::push($f['school'], $f['karma'], S::body(
        [S::morning($april29, $f['a'], '2026-04-29'), S::morning($may5, $f['a'], '2026-05-05')],
        [
            S::mark($change, $april30, $f['zeko'], 'absent', '2026-05-06T03:50:00Z'),
            S::mark($first, $april29, $f['zeko'], 'absent', '2026-04-29T03:55:00Z'),
            S::mark($open, $may5, $f['zeko'], 'absent', '2026-05-05T03:55:00Z'),
        ],
    ))->assertOk();

    expect(S::byEvent(S::json($response), 'outcome'))->toBe([$change => 'held_for_review', $first => 'rejected', $open => 'applied'])
        ->and(S::byEvent(S::json($response), 'code'))->toBe([$change => null, $first => 'month_finalised', $open => null])
        ->and(S::markOf($f['school'], $april30, $f['zeko'])?->status)->toBe(MarkStatus::Present)
        ->and(S::markOf($f['school'], $april29, $f['zeko']))->toBeNull()
        ->and(S::markOf($f['school'], $may5, $f['zeko'])?->status)->toBe(MarkStatus::Absent);
});

it('finalises a past month once and refuses the current month and a second time', function (): void {
    $f = S::school();

    // 23:00 on Thursday 30 April in Thimphu: April is not over yet. At 00:30 on 1 May (still 30 April in UTC) it is.
    Carbon::setTestNow('2026-04-30 17:00:00');
    expect(finaliseRefusal($f['school'], $f['deki'], '2026-04-01'))->toBe('month|attendance.finalise.not_over');
    Carbon::setTestNow('2026-04-30 18:30:00');
    $april = finaliseAs($f['school'], $f['deki'], '2026-04-01');
    Carbon::setTestNow(S::NOW);

    expect($april->month->toDateString())->toBe('2026-04-01')
        ->and($april->finalised_by_user_id)->toBe($f['deki']->id)
        ->and($april->finalised_at->toIso8601String())->toBe('2026-04-30T18:30:00+00:00');

    // Once only; the current month and a later one are not over; a date inside a month names that month.
    expect(finaliseRefusal($f['school'], $f['deki'], '2026-04-01'))->toBe('month|attendance.finalise.already')
        ->and(finaliseRefusal($f['school'], $f['deki'], '2026-04-17'))->toBe('month|attendance.finalise.already')
        ->and(finaliseRefusal($f['school'], $f['deki'], '2026-05-01'))->toBe('month|attendance.finalise.not_over')
        ->and(finaliseRefusal($f['school'], $f['deki'], '2026-06-01'))->toBe('month|attendance.finalise.not_over');
    $march = finaliseAs($f['school'], $f['deki'], '2026-03-20');
    expect($march->month->toDateString())->toBe('2026-03-01');

    // A facilitator may not.
    expect(fn () => finaliseAs($f['school'], $f['karma'], '2026-02-01'))->toThrow(AuthorizationException::class);

    inSchool($f['school'], function () use ($april): void {
        expect(MonthFinalisation::query()->count())->toBe(2)
            ->and(MonthFinalisation::isFinalised(CarbonImmutable::parse('2026-04-30')))->toBeTrue()
            ->and(MonthFinalisation::isFinalised(CarbonImmutable::parse('2026-03-01')))->toBeTrue()
            ->and(MonthFinalisation::isFinalised(CarbonImmutable::parse('2026-05-01')))->toBeFalse()
            ->and(MonthFinalisation::isFinalised(CarbonImmutable::parse('2026-02-28')))->toBeFalse();

        $audit = AuditEvent::query()->where('action', 'attendance.month.finalised')->orderBy('occurred_at')->get();
        expect($audit)->toHaveCount(2)
            ->and($audit->first()?->subject_id)->toBe($april->id)
            ->and($audit->first()?->after)->toMatchArray(['month' => '2026-04-01']);
    });

    // Another school's April is its own.
    $other = S::school();
    expect(inSchool($other['school'], fn (): bool => MonthFinalisation::isFinalised(CarbonImmutable::parse('2026-04-10'))))->toBeFalse();
});

it('shows how many held changes wait in a month before it is finalised', function (): void {
    Queue::fake();
    $f = S::school();
    // Friday 24 April's roll call, made on Monday 27 April; on 6 May two late changes to it are held.
    $april24 = S::id();
    Carbon::setTestNow('2026-04-27 04:00:00');
    S::push($f['school'], $f['karma'], S::body([S::morning($april24, $f['a'], '2026-04-24')], [], '2026-04-27T04:00:00Z'))->assertOk();
    Carbon::setTestNow(S::NOW);
    $response = S::push($f['school'], $f['karma'], S::body([], [
        S::mark(S::id(), $april24, $f['zeko'], 'absent', '2026-04-24T03:55:00Z'),
        S::mark(S::id(), $april24, $f['tashi'], 'leave', '2026-04-24T03:56:00Z'),
    ]))->assertOk();
    expect(array_values(S::byEvent(S::json($response), 'outcome')))->toBe(['held_for_review', 'held_for_review']);

    // The pushes signed in through Sanctum; the screen is the web's.
    Auth::forgetGuards();
    Auth::shouldUse('web');
    ActsInSchool::signedIn($f['school'], $f['deki']);
    $screen = Livewire::test(Finalise::class);
    $screen->assertSeeInOrder(['March 2026', 'April 2026', trans_choice('attendance.finalise.held_waiting', 2, ['count' => 2]), 'May 2026', __('attendance.finalise.not_over_yet')])
        ->assertSee('2 held changes are waiting');

    // The current month cannot be finalised; the refusal says why.
    $screen->call('askFinalise', '2026-05')->call('confirmFinalise')->assertSee(__('attendance.finalise.not_over'));
    expect(inSchool($f['school'], fn (): int => MonthFinalisation::query()->count()))->toBe(0);

    // April finalises with its held changes still waiting (S56); it then says who finalised it.
    $screen->call('askFinalise', '2026-04')->assertSee(__('attendance.finalise.confirm', ['month' => 'April 2026']))
        ->call('confirmFinalise')
        ->assertSee(__('attendance.finalise.done', ['month' => 'April 2026']))
        ->assertSee($f['deki']->display_name)
        ->assertHasNoErrors();
    expect(inSchool($f['school'], fn (): bool => MonthFinalisation::isFinalised(CarbonImmutable::parse('2026-04-24'))))->toBeTrue();

    // A month id that is not a month is refused.
    $screen->call('askFinalise', 'nonsense')->assertForbidden();
});

it('takes the attendance counter lock before it asks whether the month is finalised', function (): void {
    $f = S::school();

    $locks = lockingSelects(fn () => finaliseAs($f['school'], $f['deki'], '2026-04-10'));

    expect($locks[0] ?? null)->toBe(SyncCounter::LOCK);
});
