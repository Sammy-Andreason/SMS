<?php

declare(strict_types=1);

use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\MarkStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Support\AttendanceSync as S;

it('pushes the same batch three times and ends in identical state and answers', function (): void {
    Event::fake([AttendanceBatchApplied::class]);
    $f = S::school();
    [$morning, $third] = [S::id(), S::id()];
    [$absent, $back, $zeko, $left, $refused] = [S::id(), S::id(), S::id(), S::id(), S::id()];
    // Two marks of one student in one batch (absent, then present after all), a period exception, a refusal.
    $body = S::body([S::morning($morning, $f['a']), S::period($third, $f['a'], 3)], [
        S::mark($absent, $morning, $f['tashi'], 'absent', '2026-05-06T03:40:00Z'),
        S::mark($zeko, $morning, $f['zeko'], 'absent', '2026-05-06T03:41:00Z'),
        S::mark($back, $morning, $f['tashi'], 'present', '2026-05-06T03:50:00Z'),
        S::mark($left, $third, $f['choki'], 'left_early', '2026-05-06T03:52:00Z', 3),
        S::mark($refused, $morning, $f['choki'], 'left_early', '2026-05-06T03:53:00Z', 3),
    ]);

    $first = S::json(S::push($f['school'], $f['karma'], $body)->assertOk());
    $state = S::state($f['school']);

    // Later, the answer to the first push lost: the phone sends it again, twice.
    Carbon::setTestNow('2026-05-06 04:05:00');
    $second = S::json(S::push($f['school'], $f['karma'], $body)->assertOk());
    $thirdPush = S::json(S::push($f['school'], $f['karma'], $body)->assertOk());

    expect($second)->toBe($first)
        ->and($thirdPush)->toBe($first)
        ->and(S::state($f['school']))->toBe($state);

    // Each answer gives the mark as the batch left it: Tashi present after all, for both of Tashi's events.
    expect(S::byEvent($first, 'outcome'))->toBe([
        $absent => 'applied', $zeko => 'applied', $back => 'applied', $left => 'applied', $refused => 'rejected',
    ])
        ->and(S::byEvent($first, 'mark')[$absent])->toBe(['status' => 'present', 'left_at_period' => null])
        ->and(S::byEvent($first, 'mark')[$back])->toBe(['status' => 'present', 'left_at_period' => null])
        ->and(S::markOf($f['school'], $morning, $f['tashi'])?->status)->toBe(MarkStatus::Present)
        ->and($first['cursor'])->toBe('7');

    // One batch applied, once: a replay tells nobody again.
    Event::assertDispatchedTimes(AttendanceBatchApplied::class, 1);
    Event::assertDispatched(AttendanceBatchApplied::class, fn (AttendanceBatchApplied $e): bool => $e->eventIds === [$absent, $zeko, $back, $left]);
});

it('answers a stored event id with its stored outcome even inside a different batch', function (): void {
    $f = S::school();
    $session = S::id();
    [$absent, $later] = [S::id(), S::id()];
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark($absent, $session, $f['tashi'], 'absent')]))->assertOk();
    S::push($f['school'], $f['deki'], S::body([], [S::mark($later, $session, $f['tashi'], 'leave', '2026-05-06T03:58:00Z')]))->assertOk();
    $tashi = S::markIn($f['school'], $session, $f['tashi'])->only(['status', 'winning_event_id', 'change_seq']);

    // The same id, now claiming present and recorded last of all, inside a batch with a new event.
    $fresh = S::id();
    $response = S::push($f['school'], $f['karma'], S::body([], [
        S::mark($absent, $session, $f['tashi'], 'present', '2026-05-06T03:59:59Z'),
        S::mark($fresh, $session, $f['zeko'], 'absent'),
    ]))->assertOk();

    expect(S::answer($response, $absent))->toBe(['id' => $absent, 'outcome' => 'applied', 'code' => null, 'mark' => ['status' => 'leave', 'left_at_period' => null]])
        ->and(S::answer($response, $fresh)['outcome'])->toBe('applied')
        ->and(S::eventOf($f['school'], $absent)?->status)->toBe(MarkStatus::Absent)
        ->and(S::markOf($f['school'], $session, $f['tashi'])?->status)->toBe(MarkStatus::Leave);

    // Nothing of Tashi's changed: only Zeko's new mark moved the counter.
    $after = S::state($f['school']);
    expect($after['counter'])->toBe(['attendance' => 6])
        ->and(S::markIn($f['school'], $session, $f['tashi'])->only(['status', 'winning_event_id', 'change_seq']))->toBe($tashi);
});
