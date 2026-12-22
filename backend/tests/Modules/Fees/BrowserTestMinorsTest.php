<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Livewire\Approvals\DepositReleases as DepositApprovals;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Livewire\Refunds\DepositReleases;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Fees\Reports\SecurityDepositsHeld;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases as DepositReleaseFixtures;

/*
 * The pilot browser test's minor findings that are small and safe (its issues 10, 11, 16, 17 and 19): each screen says
 * what an action did, an empty list never asks to clear a search it has not, the deposits report's count sits on its
 * own row label, the deposit form warns of waiting payment proof with the same number, and Record payment opens for the
 * student whose fees tab it was pressed on.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('says "Approved." and "Rejected." on the deposit releases tab, and its empty list asks to clear no search (issues 10, 11)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();
    // One request open at a time: the first rejected, then a second approved.
    $first = DepositReleaseFixtures::ask($studentId, 4_000, 0, 0);
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(DepositApprovals::class)->call('runRowAction', 'reject_deposit_release', $first->id, 'Not yet')->assertSee(__('ui.table.rejected'));
    ActsInSchool::signedIn($school, $accountant);
    $second = DepositReleaseFixtures::ask($studentId, 4_000, 0, 0);
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(DepositApprovals::class)->call('runRowAction', 'approve_deposit_release', $second->id)->assertSee(__('ui.table.approved'))
        ->assertSee(__('ui.table.empty_title'))->assertDontSee(__('ui.table.empty_body'));
});

it('puts the count of students with no deposit yet on the Total row\'s own label, not under Admission no. (issue 16)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal] = DepositReleaseFixtures::school();
    ActsInSchool::signedIn($school, $principal);
    app(SaveSetting::class)->handle('fees.deposit.amount', 12_500_00);
    ActsInSchool::signedIn($school, $accountant);

    $rows = array_values([...app(ReportRegistry::class)->get(FeeReports::DEPOSITS_HELD)->rows(['show' => SecurityDepositsHeld::NONE])]);
    $total = end($rows);
    $count = count($rows) - 1;
    expect($total['name'] ?? null)->toBe(trans_choice('fees.reports.deposits_held.total_students', $count, ['count' => $count]))
        ->and($total)->not->toHaveKey('admission_no');
});

it('warns on the deposit form that payment proof from a parent waits with the same journal number (issue 17)', function (): void {
    ['student' => $studentId] = DepositReleaseFixtures::school();
    $student = Student::query()->findOrFail($studentId);
    FeePaymentClaim::factory()->create(['student_id' => $studentId, 'sent_by_guardian_id' => Guardian::factory()->create()->id,
        'journal_number' => '7729 0415', 'journal_key' => '77290415']);

    Livewire::test(StudentFees::class, ['student' => $student])->call('openDeposit')->set('depositMethod', 'mbob')
        ->set('depositRef', '1111 2222')->assertDontSee(__('fees.student.deposit_form.claim_waiting'))
        ->set('depositRef', '7729-0415')->assertSee(__('fees.student.deposit_form.claim_waiting'));
});

it('opens the payment form for the student whose fees tab Record payment was pressed on (issue 19)', function (): void {
    ['school' => $school, 'student' => $studentId] = DepositReleaseFixtures::school();

    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($studentId)])
        ->assertSeeHtml(e(route('fees.payments.record', ['school' => $school, 'student' => $studentId])));
    Livewire::withQueryParams(['student' => $studentId])->test(Record::class)->assertSet('studentId', $studentId);
    // An id that is no student chooses nobody.
    Livewire::withQueryParams(['student' => 'nobody'])->test(Record::class)->assertSet('studentId', null);
});

it('says "Release voided." once a deposit release is voided on the deposit releases tab, as Mark paid says what it did (browser re-check, minor 1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();
    $release = DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant);

    Livewire::test(DepositReleases::class)->call('runRowAction', 'void_release', $release->id, 'Asked by mistake')
        ->assertSee(__('fees.refunds.deposit.voided'))->assertSee('Release voided.')->assertHasNoErrors();
    expect($release->fresh()?->status)->toBe(DepositReleaseStatus::Void);
});

it('offers a waiting release "Withdraw", and an approved one "Void" (pilot browser test, minor 15)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $studentId] = DepositReleaseFixtures::school();
    $waiting = DepositReleaseFixtures::ask($studentId, 4_000, 0, 0);

    Livewire::test(DepositReleases::class)->assertSeeHtml("askRowAction('withdraw_release', '{$waiting->id}')")->assertDontSeeHtml("askRowAction('void_release', '{$waiting->id}')")
        ->assertSee(__('fees.refunds.withdraw'))->assertSee('Withdraw');
    Livewire::test(DepositReleases::class)->call('runRowAction', 'withdraw_release', $waiting->id, 'Asked by mistake')
        ->assertSee(__('fees.refunds.deposit.withdrawn'))->assertSee('Request withdrawn.');
    expect($waiting->fresh()?->status)->toBe(DepositReleaseStatus::Void);

    $approved = DepositReleaseFixtures::approved($school, $studentId, $principal, $accountant, 4_000, 0, 0);
    Livewire::test(DepositReleases::class)->assertSeeHtml("askRowAction('void_release', '{$approved->id}')")->assertDontSeeHtml("askRowAction('withdraw_release', '{$approved->id}')");
    // Withdraw is for a waiting release only.
    Livewire::test(DepositReleases::class)->call('runRowAction', 'withdraw_release', $approved->id, 'Not this one')->assertForbidden();
    expect($approved->fresh()?->status)->toBe(DepositReleaseStatus::Approved);
});

it('says on the payment form which charge has a write-off waiting for the principal (pilot browser test, minor 18)', function (): void {
    ['student' => $studentId] = DepositReleaseFixtures::school();
    $charge = FeeCharge::query()->where('student_id', $studentId)->orderBy('due_on')->orderBy('id')->firstOrFail();
    $note = __('fees.payments.record.write_off_waiting', ['amount' => 'Nu. 5,000.00']);

    Livewire::withQueryParams(['student' => $studentId])->test(Record::class)->assertDontSee($note);
    app(RequestWriteOff::class)->handle($charge, Money::ngultrum(5_000), 'The family cannot pay');
    Livewire::withQueryParams(['student' => $studentId])->test(Record::class)
        ->assertSee($note)->assertSee('Write-off of Nu. 5,000.00 waiting for the principal');
});
