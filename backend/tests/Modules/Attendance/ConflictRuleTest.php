<?php

declare(strict_types=1);

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Sync\ConflictRule;
use App\Modules\Attendance\Sync\IncomingEvent;
use App\Modules\Attendance\Sync\Verdict;
use Carbon\CarbonImmutable;

/** An incoming event with the given times (UTC), its effective time worked out by the rule. */
function incoming(string $id, string $recorded, string $sent, string $received): IncomingEvent
{
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');

    return new IncomingEvent(
        id: $id,
        sessionId: '0196a000-0000-7000-8000-00000000aaaa',
        enrolmentId: '0196a000-0000-7000-8000-00000000bbbb',
        status: MarkStatus::Absent,
        leftAtPeriod: null,
        recordedAtDevice: $at($recorded),
        deviceSentAt: $at($sent),
        receivedAt: $at($received),
        effective: ConflictRule::effective($at($recorded), $at($sent), $at($received)),
    );
}

it('corrects a phone clock three hours slow and three hours fast', function (string $recorded, string $sent, string $received, string $effective): void {
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');

    expect(ConflictRule::effective($at($recorded), $at($sent), $at($received))->format('Y-m-d H:i:s.u'))->toBe($effective);
})->with([
    // The phone's clock says 06:55 for a mark made at 09:55; it sends at its 07:00, the server receives at 10:00.
    'three hours slow' => ['2026-05-06 06:55:00', '2026-05-06 07:00:00', '2026-05-06 10:00:00', '2026-05-06 09:55:00.000000'],
    'three hours fast' => ['2026-05-06 12:55:00', '2026-05-06 13:00:00', '2026-05-06 10:00:00', '2026-05-06 09:55:00.000000'],
    'right, and two days offline' => ['2026-05-04 08:10:00', '2026-05-06 09:59:58', '2026-05-06 10:00:00', '2026-05-04 08:10:02.000000'],
    'to the microsecond' => ['2026-05-06 09:55:00.250000', '2026-05-06 09:59:59.500000', '2026-05-06 10:00:00.125000', '2026-05-06 09:55:00.875000'],
    'across midnight backwards' => ['2026-05-06 23:59:00', '2026-05-07 00:01:00', '2026-05-06 00:02:00', '2026-05-06 00:00:00.000000'],
]);

it('clamps an effective time to the moment received', function (string $recorded, string $sent, string $effective): void {
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC');

    expect(ConflictRule::effective($at($recorded), $at($sent), $at('2026-05-06 10:00:00'))->format('Y-m-d H:i:s.u'))->toBe($effective);
})->with([
    // Marked "after" it was sent (the clock was moved back in between): never later than received.
    'recorded after sent' => ['2026-05-06 09:10:00', '2026-05-06 09:00:00', '2026-05-06 10:00:00.000000'],
    'one microsecond after sent' => ['2026-05-06 09:00:00.000001', '2026-05-06 09:00:00', '2026-05-06 10:00:00.000000'],
    'exactly at sent' => ['2026-05-06 09:00:00', '2026-05-06 09:00:00', '2026-05-06 10:00:00.000000'],
    'one microsecond before sent' => ['2026-05-06 08:59:59.999999', '2026-05-06 09:00:00', '2026-05-06 09:59:59.999999'],
]);

it('answers the effective time in UTC whatever zone the times come in', function (): void {
    $effective = ConflictRule::effective(
        CarbonImmutable::parse('2026-05-06 09:55:00', 'Asia/Thimphu'),
        CarbonImmutable::parse('2026-05-06 10:00:00', 'Asia/Thimphu'),
        CarbonImmutable::parse('2026-05-06 04:00:00', 'UTC'),
    );

    expect($effective->format('Y-m-d H:i:s.u e'))->toBe('2026-05-06 03:55:00.000000 UTC');
});

it('breaks a tie on effective time by received time, then by the greater id', function (IncomingEvent $a, IncomingEvent $b, bool $aWins): void {
    expect(ConflictRule::beats($a, $b))->toBe($aWins)
        // Never both: one strict order.
        ->and(ConflictRule::beats($b, $a))->toBe(! $aWins && $a->id !== $b->id);
})->with([
    'later effective wins' => fn (): array => [incoming('01', '09:56:00', '10:00:00', '10:00:00'), incoming('02', '09:55:00', '10:00:00', '10:00:00'), true],
    'one microsecond later effective wins' => fn (): array => [incoming('01', '09:55:00.000001', '10:00:00', '10:00:00'), incoming('02', '09:55:00', '10:00:00', '10:00:00'), true],
    'earlier effective loses though received later' => fn (): array => [incoming('09', '09:50:00', '10:05:00', '10:05:00'), incoming('01', '09:55:00', '10:00:00', '10:00:00'), false],
    'same effective: later received wins' => fn (): array => [incoming('01', '09:55:00', '10:00:00', '10:00:01'), incoming('02', '09:55:00', '10:00:00', '10:00:00'), true],
    'same effective, received one microsecond later wins' => fn (): array => [incoming('01', '09:55:00', '10:00:00.000001', '10:00:00.000001'), incoming('02', '09:55:00', '10:00:00', '10:00:00'), true],
    'same effective and received: greater id wins' => fn (): array => [incoming('0196a000-0000-7000-8000-000000000002', '09:55:00', '10:00:00', '10:00:00'), incoming('0196a000-0000-7000-8000-000000000001', '09:55:00', '10:00:00', '10:00:00'), true],
    'same effective and received: smaller id loses' => fn (): array => [incoming('0196a000-0000-7000-8000-00000000000a', '09:55:00', '10:00:00', '10:00:00'), incoming('0196a000-0000-7000-8000-00000000000b', '09:55:00', '10:00:00', '10:00:00'), false],
    'ids are compared in lower case: "B" beats "a"' => fn (): array => [incoming('0196A000-0000-7000-8000-00000000000B', '09:55:00', '10:00:00', '10:00:00'), incoming('0196a000-0000-7000-8000-00000000000a', '09:55:00', '10:00:00', '10:00:00'), true],
    'ids are compared in lower case: "a" loses to "B"' => fn (): array => [incoming('0196a000-0000-7000-8000-00000000000a', '09:55:00', '10:00:00', '10:00:00'), incoming('0196A000-0000-7000-8000-00000000000B', '09:55:00', '10:00:00', '10:00:00'), false],
    'the same event does not beat itself' => fn (): array => [incoming('01', '09:55:00', '10:00:00', '10:00:00'), incoming('01', '09:55:00', '10:00:00', '10:00:00'), false],
]);

it('lets any event beat a default mark', function (): void {
    $old = incoming('01', '2026-01-01 00:00:00', '2026-05-06 10:00:00', '2026-05-06 10:00:00');

    expect(ConflictRule::beats($old, null))->toBeTrue()
        ->and(ConflictRule::verdict($old, null, held: false))->toBe(Verdict::Applied);
});

it('holds an event older than the window in school days, and one in a finalised month', function (int $daysAgo, int $window, bool $finalised, bool $held): void {
    expect(ConflictRule::mustHold($daysAgo, $window, $finalised))->toBe($held);
})->with([
    'today' => [0, 7, false, false],
    'yesterday' => [1, 7, false, false],
    'exactly the window' => [7, 7, false, false],
    'one past the window' => [8, 7, false, true],
    'a window of one, two days ago' => [2, 1, false, true],
    'a window of one, yesterday' => [1, 1, false, false],
    'today, in a finalised month' => [0, 7, true, true],
    'past the window and finalised' => [9, 7, true, true],
]);

it('does not hold an event five calendar days old that is three school days old', function (): void {
    // Friday 1 May to Wednesday 6 May: five calendar days, three school days after it (Monday to Wednesday).
    expect(ConflictRule::mustHold(3, 2, false))->toBeTrue()
        ->and(ConflictRule::mustHold(3, 3, false))->toBeFalse()
        ->and(ConflictRule::mustHold(3, 7, false))->toBeFalse();
});

it('gives the verdict: held before anything, else applied when it beats the winner, else superseded', function (): void {
    $later = incoming('02', '09:56:00', '10:00:00', '10:00:00');
    $earlier = incoming('01', '09:55:00', '10:00:00', '10:00:00');

    expect(ConflictRule::verdict($later, $earlier, held: false))->toBe(Verdict::Applied)
        ->and(ConflictRule::verdict($earlier, $later, held: false))->toBe(Verdict::Superseded)
        ->and(ConflictRule::verdict($later, $earlier, held: true))->toBe(Verdict::Held)
        ->and(ConflictRule::verdict($later, null, held: true))->toBe(Verdict::Held)
        ->and(Verdict::Applied->outcome())->toBe(EventOutcome::Applied)
        ->and(Verdict::Superseded->outcome())->toBe(EventOutcome::Superseded)
        ->and(Verdict::Held->outcome())->toBe(EventOutcome::HeldForReview);
});

it('keeps the conflict rule free of the database', function (): void {
    $source = (string) file_get_contents(app_path('Modules/Attendance/Sync/ConflictRule.php'));
    preg_match_all('/^use\s+([^;]+);/m', $source, $imports);

    foreach ($imports[1] as $import) {
        expect($import)->not->toStartWith('Illuminate\\')
            ->and($import)->not->toContain('\\Models\\')
            ->and($import)->not->toContain('\\Queries\\');
    }
    expect($source)->not->toContain('DB::')->and($source)->not->toContain('::query(');
});
