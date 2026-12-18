<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RejectDepositRelease;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Livewire\Refunds\DepositReleases;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Navigation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases as DepositReleaseFixtures;
use Tests\Support\FeeConcessions;
use Tests\Support\FeePayments;

/*
 * The security deposit on the screens (pilot plan B2.6): on the student's fees tab, what the school holds beside what
 * is owed, overdue and in advance, Record deposit and Release deposit for fees.deposit.record, the deposit's history
 * with each receipt to print and Void where VoidDeposit allows it; and the deposit releases list, where an approved
 * release's refund is marked paid and a release is voided where VoidDepositRelease allows it.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Fees on for $school, so its routes answer (the `module:fees` middleware). */
function dsFeesOn(School $school): void
{
    inSchool($school, fn () => SchoolModule::query()->updateOrCreate(['module_key' => 'fees'], ['enabled_at' => now()]));
}

/** The school's standard deposit set to Nu. 12,500, by the principal (settings.money.manage), $back signed in again. */
function dsStandardAmount(School $school, User $principal, User $back): void
{
    ActsInSchool::signedIn($school, $principal);
    app(SaveSetting::class)->handle('fees.deposit.amount', 12_500_00);
    ActsInSchool::signedIn($school, $back);
}

it('shows "Deposit held: Nu. 12,500" beside owed, overdue and advance, with the deposit\'s history', function (): void {
    ['school' => $school, 'student' => $studentId, 'deposit' => $deposit] = DepositReleaseFixtures::school();
    $student = Student::query()->findOrFail($studentId);
    $print = route('fees.deposits.print', ['school' => $school, 'deposit' => $deposit]);

    Livewire::test(StudentFees::class, ['student' => $student])
        ->assertSeeInOrder([__('fees.student.balance.owed'), __('fees.student.balance.overdue'), __('fees.student.balance.advance'), __('fees.student.balance.deposit'), 'Nu. 12,500.00'])
        ->assertSee(__('fees.student.deposits.title'))
        ->assertSee('DEP-2026-000001')->assertSee(__('fees.student.deposits.status.standing'))
        ->assertSeeHtml('href="'.e($print).'"');

    // A school with no deposits account, and a student with no deposit: no figure, no history, no buttons.
    ['school' => $other, 'pema' => $pema] = FeePayments::school();
    inSchool($other, fn () => AccountMapping::query()->where('mapping_key', DepositReceived::HELD)->sole()->delete());
    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)])
        ->assertDontSee(__('fees.student.balance.deposit'))->assertDontSee(__('fees.student.deposits.title'))
        ->assertDontSeeHtml('wire:click="openDeposit"');
});

it('offers Record deposit and Release deposit only with fees.deposit.record, the amount pre-filled with the school\'s Nu. 12,500', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeePayments::school();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $student = Student::query()->findOrFail($pema->student_id);

    // No standard amount: the form opens blank; nothing held, so no Release deposit.
    Livewire::test(StudentFees::class, ['student' => $student])->assertSeeHtml('wire:click="openDeposit"')->assertDontSeeHtml('wire:click="openRelease"')
        ->call('openDeposit')->assertSet('depositAmount', '')->assertSet('depositOn', '2026-11-15')->assertSet('depositMethod', 'mbob');

    dsStandardAmount($school, $principal, $accountant);
    Livewire::test(StudentFees::class, ['student' => $student])->call('openDeposit')->assertSet('depositAmount', '12500.00');

    // The principal and support see the figure, never the buttons.
    foreach ([$principal, ActsInSchool::userWithRole($school, Role::Support)] as $viewer) {
        ActsInSchool::signedIn($school, $viewer);
        Livewire::test(StudentFees::class, ['student' => $student])->assertSee(__('fees.student.balance.deposit'))
            ->assertDontSeeHtml('wire:click="openDeposit"')->assertDontSeeHtml('wire:click="openRelease"');
    }
});

it('records, releases, marks paid and voids from the screens, and refuses each to a role that may only view', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeePayments::school();
    dsFeesOn($school);
    $principal = FeeConcessions::userWith($school, Role::Principal);
    dsStandardAmount($school, $principal, $accountant);
    $student = Student::query()->findOrFail($pema->student_id);

    // Record: a transfer needs its number; then the school's Nu. 12,500 by transfer, and Nu. 1,000 in cash.
    $page = Livewire::test(StudentFees::class, ['student' => $student]);
    $page->call('openDeposit')->set('depositMethod', 'bank_transfer')->assertSet('depositAccount', FeePayments::account('1100'))
        ->call('saveDeposit')->assertHasErrors('depositRef');
    $page->set('depositRef', 'BT-9001')->call('saveDeposit')->assertSet('depositing', false)->assertSee('DEP-2026-000001')->assertHasNoErrors();
    $page->call('openDeposit')->set('depositAmount', '1000')->set('depositMethod', 'cash')->assertSet('depositAccount', FeePayments::account('1010'))
        ->call('saveDeposit')->assertHasNoErrors();
    $cash = FeeDeposit::query()->where('receipt_no', 'DEP-2026-000002')->sole();
    $page->assertSee('Nu. 13,500.00');

    // Release: what is held and owed shown; a part above what is held refused; then Nu. 10,000 back and Nu. 2,500 kept.
    $page->call('openRelease')->assertSee(__('fees.student.release.held', ['amount' => 'Nu. 13,500.00']))
        ->set('releaseRefund', '20000')->set('releaseReason', 'Leaving at the end of the year')->call('saveRelease')->assertHasErrors('formError');
    $page->set('releaseRefund', '10000')->set('releaseDamages', '2500')->call('saveRelease')->assertSet('releasing', false)
        ->assertSee(__('fees.student.deposits.release_status.requested'))->assertHasNoErrors();
    $release = FeeDepositRelease::query()->sole();
    FeeConcessions::decideAs($school, $principal, $accountant, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle($release));

    // The releases list: Mark paid on the approved one, by transfer from the bank.
    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/refunds/deposits")->assertOk()->assertSee(__('fees.refunds.deposits'));
    ActsInSchool::signedIn($school, $accountant);
    $list = Livewire::test(DepositReleases::class);
    $list->assertSeeHtml("askRowAction('mark_release_paid', '{$release->id}')")->assertSeeHtml("askRowAction('void_release', '{$release->id}')")->assertDontSeeHtml("askRowAction('void_paid_release'");
    $list->call('askRowAction', 'mark_release_paid', $release->id)->assertSet('asking', 'pay')->assertSet('payAccount', FeePayments::account('1100'))
        ->call('confirmPay')->assertHasErrors('payReference');
    $list->set('payReference', 'TR-7701')->call('confirmPay')->assertSet('asking', '')->assertHasNoErrors();
    expect($release->refresh()->status)->toBe(DepositReleaseStatus::Paid)
        ->and($release->refund_no)->toBe('RF-2026-000001');

    // A viewer (support) is refused every write, on the page and the list.
    $support = ActsInSchool::userWithRole($school, Role::Support);
    ActsInSchool::signedIn($school, $support);
    Livewire::test(DepositReleases::class)->call('runRowAction', 'mark_release_paid', $release->id, null)->assertForbidden();
    foreach ([['openDeposit'], ['saveDeposit'], ['openRelease'], ['saveRelease'], ['askVoidDeposit', $cash->id]] as $call) {
        Livewire::test(StudentFees::class, ['student' => $student])->call(...$call)->assertForbidden();
    }
    http()->actingAs($support, 'web')->get("/s/{$school->slug}/fees/refunds/deposits")->assertForbidden();
    http()->actingAs($support, 'web')->get("/s/{$school->slug}/fees/approvals/deposits/all")->assertForbidden();

    // The next day: the accountant may no longer void the cash deposit or the paid release; the principal voids both.
    Carbon::setTestNow('2026-11-16 10:00:00');
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(StudentFees::class, ['student' => $student])->assertDontSeeHtml("askVoidDeposit('{$cash->id}')")
        ->call('askVoidDeposit', $cash->id)->assertForbidden();
    Livewire::test(DepositReleases::class)->assertDontSeeHtml("askRowAction('void_release', '{$release->id}')");

    ActsInSchool::signedIn($school, $principal);
    Livewire::test(StudentFees::class, ['student' => $student])->assertSeeHtml("askVoidDeposit('{$cash->id}')")
        ->call('askVoidDeposit', $cash->id)->set('reason', 'Entered twice')->call('confirmVoidDeposit')
        ->assertSee(__('fees.student.deposits.status.voided'))->assertHasNoErrors();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/approvals/deposits/all")->assertOk();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/refunds/deposits")->assertForbidden();
    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/approvals/deposits/all")->assertForbidden();
    ActsInSchool::signedIn($school, $principal);
    $list = Livewire::test(DepositReleases::class);
    $list->assertDontSeeHtml("askRowAction('mark_release_paid'")->assertSeeHtml("askRowAction('void_paid_release', '{$release->id}')");
    $list->call('askRowAction', 'void_paid_release', $release->id)->set('reason', 'Paid to the wrong family')->call('confirmRowAction')->assertHasNoErrors();

    expect($cash->refresh()->voided_at)->not->toBeNull()
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Void);
    DepositReleaseFixtures::assertTied($pema->student_id);
});

it('prints the deposit receipt from the history', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'deposit' => $deposit] = DepositReleaseFixtures::school();
    dsFeesOn($school);

    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/deposits/{$deposit->id}/receipt/print")
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('DEP-2026-000001')->assertSee('Nu. 12,500.00');
    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/deposits/".Str::uuid7().'/receipt/print')->assertNotFound();
    http()->actingAs(ActsInSchool::userWithRole($school, Role::Facilitator), 'web')->get("/s/{$school->slug}/fees/deposits/{$deposit->id}/receipt/print")->assertForbidden();
});

it('gives a custom role with fees.deposit.record but not fees.refund.request a menu entry to Deposit releases, and the accountant none beside Refunds and write-offs (final review C, C6)', function (): void {
    ['school' => $school, 'accountant' => $accountant] = FeePayments::school();
    dsFeesOn($school);
    $routes = fn (): array => collect(app(Navigation::class)->for(AccessContext::current() ?? throw new LogicException))->pluck('route')->all();

    // The accountant reaches it by the tab of Refunds and write-offs: one entry, not two.
    ActsInSchool::signedIn($school, $accountant);
    expect($routes())->toContain('fees.refunds')->and(in_array('fees.refunds.deposits', $routes(), true))->toBeFalse();

    // A bursar who records deposits only: no Refunds and write-offs, and Deposit releases in the menu, with no tabs.
    $bursar = ActsInSchool::userWithCustomRole($school, ['fees.deposit.record', 'fees.status.view'], 'Bursar');
    ActsInSchool::signedIn($school, $bursar);
    expect($routes())->toContain('fees.refunds.deposits')->and(in_array('fees.refunds', $routes(), true))->toBeFalse();
    http()->actingAs($bursar)->get("/s/{$school->slug}/fees/refunds/deposits")->assertOk()->assertDontSeeText(__('fees.refunds.write_offs'));
});

it('shows the accountant why a release was rejected, on the deposit releases list (final review A, N4)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleaseFixtures::school();
    $release = DepositReleaseFixtures::ask($student);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectDepositRelease::class)->handle($release, 'Damages not yet assessed'));

    Livewire::test(DepositReleases::class)->assertOk()->assertSee(__('fees.refunds.rejected_because'))->assertSee('Damages not yet assessed');
});

it('shows a deposit released in full as released, with its voucher and day, and offers no Void while a release stands (pilot browser test, Major 3)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();
    $student = Student::query()->findOrFail($studentId);

    // Nothing asked back: its pill says "Held".
    Livewire::test(StudentFees::class, ['student' => $student])->assertSeeHtml('ui-pill-good">'.__('fees.student.deposits.status.standing').'</span>');

    // Asked back in part: still held in part, and no Void (VoidDeposit would refuse it).
    $release = DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant, 4_000, 0, 0);
    Livewire::test(StudentFees::class, ['student' => $student])
        ->assertSee(__('fees.student.deposits.status.part_released'))
        ->assertDontSeeHtml('wire:click="askVoidDeposit(');

    // Released in full and paid: "Released", naming the voucher and its day; still no Void.
    app(VoidDepositRelease::class)->handle($release, 'Asked for the wrong amount');
    $whole = DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant, 10_000, 2_500, 0);
    DepositReleaseFixtures::markPaid($whole->refresh());
    Livewire::test(StudentFees::class, ['student' => $student])
        ->assertSee(__('fees.student.deposits.status.released', ['voucher' => 'RF-2026-000001', 'date' => '15 Nov 2026']))
        // No deposit's pill says "Held" ("Held in advance" elsewhere on the tab is the advance).
        ->assertDontSeeHtml('ui-pill-good">'.__('fees.student.deposits.status.standing').'</span>')
        ->assertDontSeeHtml('wire:click="askVoidDeposit(');
});

it('shows the principal\'s reason beside a rejected release on the student\'s fees tab (pilot browser test, Minor 12)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();
    $release = DepositReleaseFixtures::ask($studentId);
    FeeConcessions::decideAs($school, $principal, $accountant, fn (): FeeDepositRelease => app(RejectDepositRelease::class)->handle($release, 'Damages not yet assessed'));

    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($studentId)])
        ->assertSee(__('fees.student.deposits.release_status.rejected'))
        ->assertSee('Damages not yet assessed');
});

/**
 * The fees tab's deposits, newest first, as [status words, Void offered].
 *
 * @return list<array{string, bool}>
 */
function dsDeposits(string $studentId): array
{
    $data = Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($studentId)])->viewData('deposit');
    $rows = is_array($data) && is_array($data['deposits'] ?? null) ? $data['deposits'] : [];

    return array_values(array_map(fn (mixed $row): array => [
        is_array($row) && is_string($row['status'] ?? null) ? $row['status'] : '',
        is_array($row) && ($row['canVoid'] ?? false) === true,
    ], $rows));
}

it('words a deposit by the release that took it: asked back while waiting, held again once rejected or voided (browser fix review I1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();

    // Asked back in whole and waiting for the principal.
    $asked = DepositReleaseFixtures::ask($studentId, 12_500, 0, 0);
    expect(dsDeposits($studentId))->toBe([[__('fees.student.deposits.status.asked_back'), false]]);

    // Rejected: held again, and Void offered again.
    FeeConcessions::decideAs($school, $principal, $accountant, fn (): FeeDepositRelease => app(RejectDepositRelease::class)->handle($asked, 'Not yet'));
    expect(dsDeposits($studentId))->toBe([[__('fees.student.deposits.status.standing'), true]]);

    // Approved with its refund still to pay: says so.
    $approved = DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant, 12_500, 0, 0);
    expect(dsDeposits($studentId))->toBe([[__('fees.student.deposits.status.approved_to_pay'), false]]);

    // Voided: held again.
    app(VoidDepositRelease::class)->handle($approved, 'Asked for the wrong amount');
    expect(dsDeposits($studentId))->toBe([[__('fees.student.deposits.status.standing'), true]]);
});

it('words a deposit kept whole for damages as released on the day it was approved, never "asked back" (browser fix review I1 a)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();

    // No refund part: it posts on approval and is never marked paid.
    DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant, 0, 12_500, 0);
    expect(dsDeposits($studentId))->toBe([[__('fees.student.deposits.status.released_on', ['date' => '15 Nov 2026']), false]]);
});

it('words a deposit by the newer release still waiting, not by an older one already paid (browser fix review I1 b)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();

    $first = DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant, 4_000, 0, 0);
    DepositReleaseFixtures::markPaid($first->refresh());
    expect(dsDeposits($studentId))->toBe([[__('fees.student.deposits.status.part_released'), false]]);

    DepositReleaseFixtures::ask($studentId, 8_500, 0, 0);
    expect(dsDeposits($studentId))->toBe([[__('fees.student.deposits.status.asked_back'), false]]);
});

it('offers Void only on a deposit with none of it asked back, the older one taken first (browser fix review m2)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $studentId, Money::ngultrum(5_000), CarbonImmutable::parse('2026-04-01'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-5002'));

    DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant, 3_000, 0, 0);
    // Newest first: the 5,000 is held and may be voided; the older 12,500 is part released and may not.
    expect(dsDeposits($studentId))->toBe([
        [__('fees.student.deposits.status.standing'), true],
        [__('fees.student.deposits.status.part_released'), false],
    ]);
});
