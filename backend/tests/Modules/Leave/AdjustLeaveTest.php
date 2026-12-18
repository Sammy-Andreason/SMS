<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Livewire\Balances\Staff as StaffBalances;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use Illuminate\Auth\Access\AuthorizationException;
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

it('adds and removes days with a required note and refuses going below the waiting days', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::setupAdmin($a);
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    $adjust = fn (float $days, string $note = 'Opening balance') => app(AdjustLeaveBalance::class)->handle($staff, $casual, $days, $note);

    $adjust(4.5);
    $adjust(-2, '  Correction  ');
    LeaveLedgers::waiting($staff, $casual, '2027-04-05', '2027-04-09', 5, 2027);
    expect([LeaveLedgers::balance($staff, $casual, 2027)->balance, LeaveLedgers::balance($staff, $casual, 2027)->available])->toBe([12.5, 7.5]);

    // Down to the waiting days, not below.
    expect(refusedWith(fn () => $adjust(-8)))->toBe('days|leave.adjust.below_waiting');
    $adjust(-7.5);
    expect(LeaveLedgers::balance($staff, $casual, 2027)->available)->toBe(0.0)
        ->and(refusedWith(fn () => $adjust(-0.5)))->toBe('days|leave.adjust.below_waiting');

    foreach ([0.0, 0.3, 366.5, -367.0, 1.25] as $days) {
        expect(refusedWith(fn () => $adjust($days)))->toBe('days|leave.adjust.days_invalid');
    }
    expect(refusedWith(fn () => $adjust(1, '   ')))->toBe('note|leave.adjust.note_required')
        ->and(refusedWith(fn () => $adjust(1, str_repeat('a', 201))))->toBe('note|leave.adjust.note_required');

    $lines = LeaveLedgerLine::query()->where('staff_id', $staff->id)->where('kind', LedgerKind::Adjust)->orderBy('created_at')->orderBy('id')->get();
    expect($lines->map(fn (LeaveLedgerLine $line): array => [$line->days, $line->note, $line->leave_year, $line->recorded_by_user_id])->all())->toBe([
        [4.5, 'Opening balance', 2027, $admin->id],
        [-2.0, 'Correction', 2027, $admin->id],
        [-7.5, 'Opening balance', 2027, $admin->id],
    ]);

    // From the screen: the days typed, signed, with the note; a refusal under its field.
    $page = Livewire::test(StaffBalances::class, ['staff' => $staff])
        ->set('adjustType', $casual->id)->set('adjustDays', '+3')->set('adjustNote', 'Carried from paper records')
        ->call('saveAdjustment');
    $page->assertHasNoErrors();
    $page->assertSee(__('leave.adjust.saved', ['type' => 'Casual leave', 'name' => $staff->name]));
    $page->set('adjustType', $casual->id)->set('adjustDays', '2.25')->set('adjustNote', 'x')->call('saveAdjustment');
    $page->assertHasErrors(['adjustDays' => __('leave.adjust.days_invalid')]);
    $page->set('adjustType', '')->set('adjustDays', '1')->call('saveAdjustment');
    $page->assertHasErrors(['adjustType' => __('leave.adjust.type_required')]);
    $page->set('adjustType', $casual->id)->set('adjustDays', '-10')->set('adjustNote', 'Too many')->call('saveAdjustment');
    $page->assertHasErrors(['adjustDays' => __('leave.adjust.below_waiting')]);
    expect(LeaveLedgers::balance($staff, $casual, 2027)->balance)->toBe(8.0);
});

it('refuses an adjustment to a facilitator and before the year is opened', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $staff = Staff::factory()->create();
    app(StartingLeaveTypes::class)->seedIfNone();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);

    // Not opened yet: no balance to adjust.
    expect(refusedWith(fn () => app(AdjustLeaveBalance::class)->handle($staff, $casual, 2, 'Opening balance')))->toBe('days|leave.adjust.not_opened');
    LeaveLedgers::grantNow();
    // A type added since, not opened until the next run.
    $study = LeaveType::factory()->create();
    expect(refusedWith(fn () => app(AdjustLeaveBalance::class)->handle($staff, $study, 2, 'Opening balance')))->toBe('days|leave.adjust.not_opened');

    // A facilitator holds no leave.balance.adjust (nor sees the balances); the principal sees them but does not adjust.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Facilitator));
    expect(fn () => app(AdjustLeaveBalance::class)->handle($staff, $casual, 2, 'Opening balance'))->toThrow(AuthorizationException::class);
    Livewire::test(StaffBalances::class, ['staff' => $staff])->assertForbidden();

    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    expect(fn () => app(AdjustLeaveBalance::class)->handle($staff, $casual, 2, 'Opening balance'))->toThrow(AuthorizationException::class);
    Livewire::test(StaffBalances::class, ['staff' => $staff])->assertOk()->assertDontSee(__('leave.adjust.title', ['year' => 2027]))
        ->set('adjustType', $casual->id)->set('adjustDays', '2')->set('adjustNote', 'Opening balance')->call('saveAdjustment')->assertForbidden();

    expect(LeaveLedgerLine::query()->where('kind', LedgerKind::Adjust)->count())->toBe(0);
});

it('lets a correction add days to a balance already below its waiting days, and still refuses taking more away (T136)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    // 12 days taken of 10 (over the balance, as no Action allows): -2, with nothing waiting.
    LeaveLedgers::takeOverBalance(LeaveLedgers::waiting($staff, $casual, '2027-04-05', '2027-04-20', 12, 2027));
    expect(LeaveLedgers::balance($staff, $casual, 2027)->balance)->toBe(-2.0);

    // +1 still leaves it below 0, yet a correction upwards is always allowed.
    app(AdjustLeaveBalance::class)->handle($staff, $casual, 1, 'Correction');
    expect(LeaveLedgers::balance($staff, $casual, 2027)->balance)->toBe(-1.0)
        ->and(refusedWith(fn () => app(AdjustLeaveBalance::class)->handle($staff, $casual, -0.5, 'Correction')))->toBe('days|leave.adjust.below_waiting');
});

it('refuses an adjustment for an archived staff member or an archived type (T137)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    $medical = LeaveLedgers::type(LeaveSystemKey::Medical);
    $adjust = fn (Staff $who, LeaveType $type) => refusedWith(fn () => app(AdjustLeaveBalance::class)->handle($who, $type, 2, 'Opening balance'));

    // The type archived after its year was opened: the year is opened, the type is not in use.
    app(ArchiveLeaveType::class)->handle($medical);
    expect($adjust($staff, $medical))->toBe('type|leave.type_unavailable');

    $archived = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $archived->forceFill(['archived_at' => now()])->save();
    expect($adjust($archived, $casual))->toBe('staff|leave.adjust.staff_archived')
        ->and(LeaveLedgerLine::query()->where('kind', LedgerKind::Adjust)->count())->toBe(0);

    // From the screen: the type's refusal under the type, the staff member's above the form.
    Livewire::test(StaffBalances::class, ['staff' => $staff])
        ->set('adjustType', $medical->id)->set('adjustDays', '2')->set('adjustNote', 'Opening balance')->call('saveAdjustment')
        ->assertHasErrors(['adjustType' => __('leave.type_unavailable')]);
    Livewire::test(StaffBalances::class, ['staff' => $archived])
        ->set('adjustType', $casual->id)->set('adjustDays', '2')->set('adjustNote', 'Opening balance')->call('saveAdjustment')
        ->assertHasErrors(['formError' => __('leave.adjust.staff_archived')]);
});
