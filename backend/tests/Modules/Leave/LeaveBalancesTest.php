<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Livewire\Balances\Index;
use App\Modules\Leave\Livewire\Balances\Staff as StaffBalances;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeaveBalance;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveLedgers;

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A balance as a list, every field in its declared order.
 *
 * @return list<mixed>
 */
function balanceRow(LeaveBalance $b): array
{
    return [$b->typeName, $b->isPaid, $b->counting, $b->year, $b->granted, $b->carriedForward, $b->carriedOut, $b->adjusted, $b->taken, $b->lapsed, $b->balance, $b->waiting, $b->available, $b->opened];
}

it('reports granted, carried, adjusted, taken, lapsed, balance, waiting and available per type', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $earned = LeaveLedgers::type(LeaveSystemKey::Earned);

    // 2027: 12 earned, 5 added, 4 taken, 2 waiting into the year's end; casual 10, 1.5 taken away.
    app(AdjustLeaveBalance::class)->handle($staff, $earned, 5, 'From the old register');
    app(AdjustLeaveBalance::class)->handle($staff, LeaveLedgers::type(LeaveSystemKey::Casual), -1.5, 'Correction');
    LeaveLedgers::approve(LeaveLedgers::waiting($staff, $earned, '2027-05-03', '2027-05-06', 4, 2027));
    LeaveLedgers::waiting($staff, $earned, '2027-12-30', '2027-12-31', 2, 2027);

    $before = array_map('balanceRow', app(LeaveBalances::class)->for($staff->id, 2027));
    expect($before)->toBe([
        ['Casual leave', true, LeaveCounting::SchoolDays, 2027, 10.0, 0.0, 0.0, -1.5, 0.0, 0.0, 8.5, 0.0, 8.5, true],
        ['Medical leave', true, LeaveCounting::SchoolDays, 2027, 10.0, 0.0, 0.0, 0.0, 0.0, 0.0, 10.0, 0.0, 10.0, true],
        ['Earned leave', true, LeaveCounting::SchoolDays, 2027, 12.0, 0.0, 0.0, 5.0, 4.0, 0.0, 13.0, 2.0, 11.0, true],
        ['Paternity leave', true, LeaveCounting::SchoolDays, 2027, 10.0, 0.0, 0.0, 0.0, 0.0, 0.0, 10.0, 0.0, 10.0, true],
        ['Maternity leave', true, LeaveCounting::CalendarDays, 2027, 180.0, 0.0, 0.0, 0.0, 0.0, 0.0, 180.0, 0.0, 180.0, true],
    ]);

    // 2028 opens: earned carries 13 - 2 = 11, the 2 stay; casual's 8.5 lapses.
    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();
    $closed = LeaveLedgers::balance($staff, $earned, 2027);
    $open = LeaveLedgers::balance($staff, $earned, 2028);
    expect(balanceRow($closed))->toBe(['Earned leave', true, LeaveCounting::SchoolDays, 2027, 12.0, 0.0, 11.0, 5.0, 4.0, 0.0, 2.0, 2.0, 0.0, true])
        ->and(balanceRow($open))->toBe(['Earned leave', true, LeaveCounting::SchoolDays, 2028, 12.0, 11.0, 0.0, 0.0, 0.0, 0.0, 23.0, 0.0, 23.0, true])
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2027)->lapsed)->toBe(8.5);

    // Every balance is the sum of its lines, and its parts add up to it.
    foreach ([2027, 2028] as $year) {
        foreach (app(LeaveBalances::class)->for($staff->id, $year) as $balance) {
            $type = LeaveType::query()->findOrFail($balance->typeId);
            expect($balance->balance)->toBe(LeaveLedgers::ledgerSum($staff, $type, $year))
                ->and($balance->granted + $balance->carriedForward - $balance->carriedOut + $balance->adjusted - $balance->taken - $balance->lapsed)->toBe($balance->balance)
                ->and($balance->available)->toBe($balance->balance - $balance->waiting);
        }
    }

    // A year not opened: zeros, opened false. An archived type with no line is left out; with lines, it stays.
    expect(balanceRow(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2029)))->toBe(['Casual leave', true, LeaveCounting::SchoolDays, 2029, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, false]);
    $unused = LeaveType::factory()->create(['name' => 'Unused leave', 'archived_at' => now()]);
    app(ArchiveLeaveType::class)->handle(LeaveLedgers::type(LeaveSystemKey::Paternity));
    $names = array_map(fn (LeaveBalance $b): string => $b->typeName, app(LeaveBalances::class)->for($staff->id, 2028));
    expect($names)->toBe(['Casual leave', 'Medical leave', 'Earned leave', 'Paternity leave', 'Maternity leave'])
        ->and(array_map(fn (LeaveBalance $b): string => $b->typeName, app(LeaveBalances::class)->for($staff->id, 2030)))->toBe(['Casual leave', 'Medical leave', 'Earned leave', 'Maternity leave'])
        ->and(LeaveLedgers::balance($staff, $unused, 2028)->balance)->toBe(0.0);
});

it('keeps each school and each staff member apart', function (): void {
    [$a, $b] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $mine = Staff::factory()->create();
    $colleague = Staff::factory()->create();
    LeaveLedgers::grantNow();
    app(AdjustLeaveBalance::class)->handle($mine, LeaveLedgers::type(LeaveSystemKey::Casual), 2, 'From the old register');
    LeaveLedgers::waiting($colleague, LeaveSystemKey::Casual, '2027-04-05', '2027-04-06', 2, 2027);

    ActsInSchool::setupAdmin($b);
    $other = Staff::factory()->create();
    LeaveLedgers::grantNow();
    app(AdjustLeaveBalance::class)->handle($other, LeaveLedgers::type(LeaveSystemKey::Casual), -4, 'Correction');

    expect(LeaveLedgers::balance($other, LeaveSystemKey::Casual, 2027)->balance)->toBe(6.0)
        // School B cannot see A's staff member's lines, nor A's types.
        ->and(app(LeaveBalances::class)->many([$mine->id], 2027)[$mine->id][0]->opened)->toBeFalse()
        ->and(app(LeaveBalances::class)->many([$mine->id], 2027)[$mine->id][0]->balance)->toBe(0.0)
        ->and(LeaveLedgerLine::query()->where('staff_id', $mine->id)->count())->toBe(0);

    ActsInSchool::setupAdmin($a);
    $many = app(LeaveBalances::class)->many([$mine->id, $colleague->id], 2027);
    expect([$many[$mine->id][0]->balance, $many[$mine->id][0]->waiting])->toBe([12.0, 0.0])
        ->and([$many[$colleague->id][0]->balance, $many[$colleague->id][0]->waiting, $many[$colleague->id][0]->available])->toBe([10.0, 2.0, 8.0]);

    // The screens: the list shows each name with its days, linking to their own page.
    Livewire::test(Index::class)->assertOk()
        ->assertSee($mine->name)->assertSee($colleague->name)->assertDontSee($other->name)
        ->assertSee('12 of 12')->assertSee('8 of 10')
        ->assertSee(route('leave.staff', ['school' => $a, 'staff' => $mine, 'year' => 2027]), escape: false);
    Livewire::test(StaffBalances::class, ['staff' => $mine])->assertOk()
        ->assertSee('Leave of '.$mine->name)->assertSee('From the old register')->assertSee(__('leave.ledger.kind.adjust_in'))
        ->assertSee(__('leave.ledger.kind.grant_in'));
    Livewire::test(StaffBalances::class, ['staff' => $colleague])->assertOk()->assertDontSee('From the old register');
    // Another school's staff member is not found.
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    ActsInSchool::none();
    http()->actingAs($admin);
    http()->get(route('leave.staff', ['school' => $a, 'staff' => $other->id]))->assertNotFound();
    http()->get(route('leave.staff', ['school' => $a, 'staff' => $mine->id]))->assertOk()->assertSee('From the old register');
    http()->get(route('leave.balances', ['school' => $a]))->assertOk()->assertSee(__('leave.nav.balances'));
});
