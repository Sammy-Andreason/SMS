<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\People\Models\Staff;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;

/*
 * Balance integrity end to end (plan L2, L5; Review Focus 1): a seeded random run of asks, approvals, rejections,
 * cancels and adjustments, through the Actions, over the turn of the leave year (2027 to 2028, opened by the daily
 * run). After every step every balance is the sum of its ledger lines, its parts add up to it, its waiting days are
 * its waiting requests', it never falls below them, and each request has the line its state calls for. After the turn
 * some adjustments go to closed 2027 (D27). Once everything of 2027 is decided, 2027 ends at exactly 0. A refusal is a
 * normal step.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * One of $from, by the seeded random run.
 *
 * @template T
 *
 * @param  list<T>  $from
 * @return T
 */
function invariantPick(array $from): mixed
{
    return $from[mt_rand(0, count($from) - 1)];
}

/** Runs $act, answering whether it went through; an Action's refusal is not a failure. */
function invariantStep(Closure $act): bool
{
    try {
        $act();

        return true;
    } catch (Problem|FieldError|ValidationException) {
        return false;
    }
}

/**
 * Every balance of $people in $years, checked against the ledger, its parts and its waiting requests; and every
 * request's lines against its state. Returns the problems found.
 *
 * @param  list<Staff>  $people
 * @param  list<int>  $years
 * @param  array<string, true>  $closedAtDecision  request ids decided or cancelled after their year closed
 * @return list<string>
 */
function balanceProblems(array $people, array $years, array $closedAtDecision): array
{
    $problems = [];
    foreach ($people as $person) {
        foreach ([LeaveSystemKey::Casual, LeaveSystemKey::Medical, LeaveSystemKey::Earned] as $key) {
            foreach ($years as $year) {
                $b = LeaveLedgers::balance($person, $key, $year);
                $where = "{$person->name} {$key->value} {$year}";
                $sum = LeaveLedgers::ledgerSum($person, $key, $year);
                $waiting = (float) LeaveRequest::query()->where('staff_id', $person->id)->where('leave_type_id', $b->typeId)
                    ->where('leave_year', $year)->where('status', LeaveRequestStatus::Waiting)->sum('days') + 0.0;
                if ($b->balance !== $sum) {
                    $problems[] = "{$where}: balance {$b->balance}, lines {$sum}";
                }
                if ($b->granted + $b->carriedForward - $b->carriedOut + $b->adjusted - $b->taken - $b->lapsed !== $b->balance) {
                    $problems[] = "{$where}: the parts do not add up to {$b->balance}";
                }
                if ($b->waiting !== $waiting || $b->available !== $b->balance - $waiting) {
                    $problems[] = "{$where}: waiting {$b->waiting} (requests {$waiting}), available {$b->available}";
                }
                if ($b->available < 0) {
                    $problems[] = "{$where}: available {$b->available} is below 0";
                }
            }
        }
    }

    foreach (LeaveRequest::query()->get() as $request) {
        $lines = LeaveLedgerLine::query()->where('leave_request_id', $request->id)->get()
            ->map(fn (LeaveLedgerLine $line): array => [$line->kind, $line->days, $line->leave_year])->all();
        $expected = match (true) {
            $request->status === LeaveRequestStatus::Approved => [[LedgerKind::Taken, -$request->days, $request->leave_year]],
            $request->status !== LeaveRequestStatus::Waiting && isset($closedAtDecision[$request->id]) => [[LedgerKind::Lapse, -$request->days, $request->leave_year]],
            default => [],
        };
        if ($lines !== $expected) {
            $problems[] = "request {$request->id} ({$request->status->value}) has lines ".json_encode($lines);
        }
    }

    return $problems;
}

it('keeps every balance equal to the sum of its ledger lines through a random run of opens, asks, approvals, rejections, cancels and adjusts', function (int $seed): void {
    $f = LeaveAsks::school();
    // Seeded after the fixture: its factories draw from mt_rand too, and how many draws they make can depend on what
    // ran before in the same process, which made a seed's run differ between runs (seen in the mutation runs).
    mt_srand($seed);
    /** @var list<array{User, Staff}> $people */
    $people = [[$f->karma, $f->karmaStaff], [$f->principal, $f->principalStaff], [$f->admin, $f->adminStaff]];
    $deciders = [$f->principal, $f->admin];
    $types = [LeaveSystemKey::Casual, LeaveSystemKey::Medical, LeaveSystemKey::Earned];
    $staff = array_map(fn (array $p): Staff => $p[1], $people);
    $closedAtDecision = [];
    $done = ['ask' => 0, 'approve' => 0, 'reject' => 0, 'cancel' => 0, 'adjust' => 0];

    for ($step = 0; $step < 70; $step++) {
        if ($step === 35) {
            // The year turns with requests still waiting in 2027: the daily run opens 2028 and closes 2027.
            Carbon::setTestNow('2028-01-03 04:00:00');
            ActsInSchool::signedIn($f->school, $f->admin);
            LeaveLedgers::runDaily();
        }
        $today = CarbonImmutable::parse(Carbon::now())->startOfDay();
        $closed = $step >= 35;
        $waiting = array_values(LeaveRequest::query()->where('status', LeaveRequestStatus::Waiting)->orderBy('id')->get()->all());
        $action = invariantPick(['ask', 'ask', 'ask', 'approve', 'approve', 'reject', 'cancel', 'adjust']);

        $went = match ($action) {
            'ask' => invariantStep(function () use ($f, $people, $types, $today): void {
                [$user] = invariantPick($people);
                // Within 50 days ahead: after the turn, past the 2028 academic year's start on 14 February too.
                $first = $today->addDays(mt_rand(1, 50));
                $half = mt_rand(0, 5) === 0;
                $f->ask($user, ['type' => invariantPick($types), 'from_date' => $first->toDateString(), 'to_date' => $first->addDays($half ? 0 : mt_rand(0, 4))->toDateString(), 'half_day' => $half]);
            }),
            'approve', 'reject', 'cancel' => $waiting !== [] && invariantStep(function () use ($f, $waiting, $deciders, $people, $action, $closed, &$closedAtDecision): void {
                $request = invariantPick($waiting);
                if ($action === 'cancel') {
                    $owner = array_values(array_filter($people, fn (array $p): bool => $p[1]->id === $request->staff_id))[0][0];
                    ActsInSchool::signedIn($f->school, $owner);
                    app(CancelLeave::class)->handle($request);
                } elseif ($action === 'approve') {
                    $f->approve(invariantPick($deciders), $request);
                } else {
                    $f->reject(invariantPick($deciders), $request);
                }
                if ($closed && $request->leave_year === 2027) {
                    $closedAtDecision[$request->id] = true;
                }
            }),
            'adjust' => invariantStep(function () use ($f, $staff, $types, $closed, $done): void {
                ActsInSchool::signedIn($f->school, $f->admin);
                $days = invariantPick([-3.0, -1.5, -0.5, 0.5, 1.0, 2.0]);
                // After the turn, within its first 30 days, every other one goes to closed 2027, its close counted again
                // (D27). Chosen without a random draw, so each seed's run is otherwise the same as before.
                $year = $closed && $done['adjust'] % 2 === 0 ? 2027 : null;
                app(AdjustLeaveBalance::class)->handle(invariantPick($staff), LeaveLedgers::type(invariantPick($types)), $days, 'Correction', $year);
            }),
        };
        if ($went) {
            $done[$action]++;
        }

        expect(balanceProblems($staff, [2027, 2028], $closedAtDecision))->toBe([], "seed {$seed}, step {$step} ({$action})");
    }

    // Everything of 2027 still waiting is decided now; then 2027 ends at exactly 0 for everyone.
    foreach (LeaveRequest::query()->where('status', LeaveRequestStatus::Waiting)->where('leave_year', 2027)->orderBy('id')->get() as $request) {
        $decider = $request->staff_id === $f->principalStaff->id ? $f->admin : $f->principal;
        mt_rand(0, 1) === 0 ? $f->approve($decider, $request) : $f->reject($decider, $request);
        $closedAtDecision[$request->id] = true;
    }
    expect(balanceProblems($staff, [2027, 2028], $closedAtDecision))->toBe([]);
    foreach ($staff as $person) {
        foreach ($types as $key) {
            expect(LeaveLedgers::balance($person, $key, 2027)->balance)->toBe(0.0, "{$person->name} {$key->value} 2027");
        }
    }

    // The run did each kind of step.
    expect(array_filter($done, fn (int $n): bool => $n === 0))->toBe([]);
})->with([20271, 20272, 20273]);
