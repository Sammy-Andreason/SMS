<?php

declare(strict_types=1);

use App\Modules\Leave\StaffDayStatus;
use App\Modules\School\ClosedFor;
use App\Modules\School\ClosureKind;
use App\Modules\School\Models\SchoolClosure;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\OverviewApi as O;
use Tests\Support\StaffBoard;

/*
 * Staff in the principal's today (G2): who is present (with the time they came in, or the office's mark), on leave
 * (with the type and last day), absent and not marked yet, read through Part 2's StaffToday contract only inside
 * Overview's StaffTodayFeed (P38). On StaffBoard's school: Wednesday 10 March 2027, 10:00 in Thimphu; Karma Dorji has
 * casual leave approved for 10 to 12 March; Pema Choden is the principal who asks.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('lists staff present with check-in time, on leave with type and last day, and not marked', function (): void {
    $board = StaffBoard::school();
    $board->dekiChecksInAt0752();

    $json = O::today($board->leave->school, $board->leave->principal)->assertOk();

    expect($json->json('staff'))->toBe([
        'present' => [
            ['staff_id' => $board->leave->adminStaff->id, 'name' => 'Deki Wangmo', 'position' => 'School administrator', 'checked_in_at' => '2027-03-10T01:52:00+00:00', 'marked_by_office' => false],
        ],
        'on_leave' => [
            ['staff_id' => $board->leave->karmaStaff->id, 'name' => 'Karma Dorji', 'position' => null, 'leave_type' => 'Casual leave', 'until' => '2027-03-12'],
        ],
        'not_marked' => [
            ['staff_id' => $board->leave->principalStaff->id, 'name' => 'Pema Choden', 'position' => null],
            ['staff_id' => $board->tshering->id, 'name' => 'Tshering Wangdi', 'position' => null],
        ],
        'absent' => [],
    ]);
});

it('shows an office mark as such', function (): void {
    $board = StaffBoard::school();
    $board->mark($board->tshering, StaffDayStatus::Present);
    $board->mark($board->leave->principalStaff, StaffDayStatus::Leave);

    $json = O::today($board->leave->school, $board->leave->principal)->assertOk();

    // Marked present by the office: no check-in time. Marked on leave by the office: no request, so no type or last day.
    expect($json->json('staff.present'))->toBe([
        ['staff_id' => $board->tshering->id, 'name' => 'Tshering Wangdi', 'position' => null, 'checked_in_at' => null, 'marked_by_office' => true],
    ])->and($json->json('staff.on_leave'))->toBe([
        ['staff_id' => $board->leave->karmaStaff->id, 'name' => 'Karma Dorji', 'position' => null, 'leave_type' => 'Casual leave', 'until' => '2027-03-12'],
        ['staff_id' => $board->leave->principalStaff->id, 'name' => 'Pema Choden', 'position' => null, 'leave_type' => null, 'until' => null],
    ])->and($json->collect('staff.not_marked')->pluck('name')->all())->toBe(['Deki Wangmo']);
});

it('counts a staff member on approved leave today as on leave, not as not marked', function (): void {
    $board = StaffBoard::school();
    // Tshering's leave, approved, today only.
    $board->leaveOf($board->tshering, '2027-03-10', '2027-03-10');

    $json = O::today($board->leave->school, $board->leave->principal)->assertOk();

    expect($json->collect('staff.on_leave')->pluck('name')->all())->toBe(['Karma Dorji', 'Tshering Wangdi'])
        ->and($json->collect('staff.on_leave')->pluck('until')->all())->toBe(['2027-03-12', '2027-03-10'])
        ->and($json->collect('staff.not_marked')->pluck('name')->all())->toBe(['Deki Wangmo', 'Pema Choden']);

    // Monday 15 March, Karma's leave is over: he is not marked yet.
    Carbon::setTestNow('2027-03-15 04:00:00');
    $json = O::today($board->leave->school, $board->leave->principal)->assertOk();
    expect($json->json('staff.on_leave'))->toBe([])
        ->and($json->collect('staff.not_marked')->pluck('name')->all())->toBe(['Deki Wangmo', 'Karma Dorji', 'Pema Choden', 'Tshering Wangdi']);
});

it('lists a staff member the office marked absent under absent', function (): void {
    $board = StaffBoard::school();
    $board->mark($board->tshering, StaffDayStatus::Absent);

    $json = O::today($board->leave->school, $board->leave->principal)->assertOk();

    expect($json->json('staff.absent'))->toBe([
        ['staff_id' => $board->tshering->id, 'name' => 'Tshering Wangdi', 'position' => null, 'marked_by_office' => true],
    ])->and($json->collect('staff.not_marked')->pluck('name')->all())->toBe(['Deki Wangmo', 'Pema Choden'])
        ->and($json->collect('staff')->keys()->all())->toBe(['present', 'on_leave', 'not_marked', 'absent']);
});

it('lists the staff who work during student breaks on a day students are away, with school_day false', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    inSchool($leave->school, fn () => SchoolClosure::factory()->create(['name' => 'Break', 'kind' => ClosureKind::Break, 'closed_for' => ClosedFor::Students, 'first_day' => '2027-03-22', 'last_day' => '2027-03-26']));
    Carbon::setTestNow('2027-03-24 04:00:00');

    $json = O::today($leave->school, $leave->principal)->assertOk();

    // `school_day` is about students. The staff lists still hold the office, not Karma the facilitator.
    expect($json->json('school_day'))->toBeFalse()
        ->and($json->json('roll_call'))->toBe([])
        ->and($json->json('staff'))->toBe([
            'present' => [],
            'on_leave' => [],
            'not_marked' => [
                ['staff_id' => $leave->adminStaff->id, 'name' => 'Deki Wangmo', 'position' => 'School administrator'],
                ['staff_id' => $leave->principalStaff->id, 'name' => 'Pema Choden', 'position' => null],
                ['staff_id' => $board->tshering->id, 'name' => 'Tshering Wangdi', 'position' => null],
            ],
            'absent' => [],
        ]);
});
