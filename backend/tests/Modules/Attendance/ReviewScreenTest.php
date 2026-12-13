<?php

declare(strict_types=1);

use App\Modules\Attendance\Livewire\Finalise;
use App\Modules\Attendance\Livewire\Review;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\ReviewDecision;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;

afterEach(function (): void {
    ActsInSchool::none();
});

it('lists held events and accepts or declines one from the screen', function (): void {
    Queue::fake();
    $f = S::school();
    // Friday 24 April's roll call, made on Monday 27 April with Tashi absent.
    $april24 = S::id();
    Carbon::setTestNow('2026-04-27 04:00:00');
    S::push($f['school'], $f['karma'], S::body([S::morning($april24, $f['a'], '2026-04-24')], [
        S::mark(S::id(), $april24, $f['tashi'], 'absent', '2026-04-24T02:00:00Z'),
    ], '2026-04-27T04:00:00Z'))->assertOk();

    // On 6 May two late changes arrive, Zeko's first (09:00 Thimphu), then Tashi's (10:00): both held.
    [$zeko, $tashi] = [S::id(), S::id()];
    Carbon::setTestNow('2026-05-06 03:00:00');
    S::push($f['school'], $f['karma'], S::body([], [S::mark($zeko, $april24, $f['zeko'], 'absent', '2026-04-24T03:55:00Z')], '2026-05-06T03:00:00Z'))->assertOk();
    Carbon::setTestNow(S::NOW);
    S::push($f['school'], $f['karma'], S::body([], [S::mark($tashi, $april24, $f['tashi'], 'present', '2026-04-24T03:00:00Z')]))->assertOk();

    // The pushes signed in through Sanctum; the screen is the web's.
    Auth::forgetGuards();
    Auth::shouldUse('web');
    ActsInSchool::signedIn($f['school'], $f['deki']);
    $screen = Livewire::test(Review::class);
    // Oldest first: student, section, date, the change, who recorded it, when it was recorded and received.
    $screen->assertSeeInOrder([
        'Zeko Wangmo', 'V · A', 'Fri 24 Apr 2026', __('attendance.review.change', ['to' => 'Absent', 'from' => 'present']), $f['karmaStaff']->name,
        'Tashi Wangmo', 'V · A', 'Fri 24 Apr 2026', __('attendance.review.change', ['to' => 'Present', 'from' => 'absent']), '24 Apr 2026, 09:00', '6 May 2026, 10:00',
    ]);

    // Accept Tashi's change: it is the latest recorded, so it becomes the mark.
    $screen->call('askAccept', $tashi)->assertSee(__('attendance.review.accept_confirm', ['student' => 'Tashi Wangmo']))
        ->call('confirmAccept')->assertSee(__('attendance.review.accepted'))->assertHasNoErrors();
    expect(S::markOf($f['school'], $april24, $f['tashi'])?->status)->toBe(MarkStatus::Present)
        ->and(S::eventOf($f['school'], $tashi)?->review_decision)->toBe(ReviewDecision::Accepted)
        ->and(S::eventOf($f['school'], $tashi)?->reviewed_by_user_id)->toBe($f['deki']->id);

    // Decline Zeko's: the mark stays.
    $screen->call('askDecline', $zeko)->call('confirmDecline')->assertSee(__('attendance.review.declined'))->assertHasNoErrors();
    expect(S::markOf($f['school'], $april24, $f['zeko'])?->status)->toBe(MarkStatus::Present)
        ->and(S::eventOf($f['school'], $zeko)?->review_decision)->toBe(ReviewDecision::Declined);

    // Nothing waits now; a decision sent again for a decided change is refused in words, and changes nothing.
    $screen->assertSee(__('attendance.review.none'))->assertDontSee('Zeko Wangmo');
    $screen->call('askDecline', $tashi)->call('confirmDecline')->assertSee(__('attendance.held_event_decided'));
    expect(S::eventOf($f['school'], $tashi)?->review_decision)->toBe(ReviewDecision::Accepted);

    // A row id that is not an id is refused; a confirm with no dialog open does nothing.
    $screen->call('askAccept', 'nonsense')->assertForbidden();
    Livewire::test(Review::class)->call('confirmAccept')->assertHasNoErrors();
});

it('refuses the review and finalise screens to a facilitator', function (): void {
    $f = S::school();
    $slug = $f['school']->slug;
    Auth::forgetGuards();

    // Over HTTP: the principal opens both; Karma, a facilitator, neither.
    http()->actingAs($f['deki'], 'web')->get("/s/{$slug}/attendance/review")->assertOk()->assertSee(__('attendance.review.title'));
    http()->actingAs($f['deki'], 'web')->get("/s/{$slug}/attendance/finalise")->assertOk()->assertSee(__('attendance.finalise.title'));
    http()->actingAs($f['karma'], 'web')->get("/s/{$slug}/attendance/review")->assertForbidden();
    http()->actingAs($f['karma'], 'web')->get("/s/{$slug}/attendance/finalise")->assertForbidden();

    ActsInSchool::signedIn($f['school'], $f['karma']);
    Livewire::test(Review::class)->assertForbidden();
    Livewire::test(Finalise::class)->assertForbidden();

    // Opened by the principal, then sent by the facilitator: refused on that request too.
    ActsInSchool::signedIn($f['school'], $f['deki']);
    $review = Livewire::test(Review::class)->call('askAccept', S::id());
    $finalise = Livewire::test(Finalise::class)->call('askFinalise', '2026-04');
    ActsInSchool::signedIn($f['school'], $f['karma']);
    $review->call('confirmAccept')->assertForbidden();
    $finalise->call('confirmFinalise')->assertForbidden();
});
