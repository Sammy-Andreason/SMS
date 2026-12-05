<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\ArchiveSupplier;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Livewire\Bills\Show as BillShow;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Queries\BillApprovals;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\FeeConcessions;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * Voiding a supplier's bill (design 3.14; plan E2b, A4): an approved bill is voided by a holder of
 * payables.bill.approve who is none of its makers, with a reason; its P11 journal is reversed under `voided`, dated the
 * journal's day while that month is open, else today. A bill still waiting (or a draft) is withdrawn by one of its own
 * makers (payables.bill.manage), posting nothing. Audited `payables.bill.voided` with the reason.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * $journal's lines as [code, debit, credit, party id].
 *
 * @return list<array{string, string, string, ?string}>
 */
function voidJournalLines(Journal $journal): array
{
    $codes = [];
    foreach (LedgerAccount::query()->get(['id', 'code']) as $account) {
        $codes[$account->id] = $account->code;
    }

    return array_values($journal->lines()->orderBy('line_no')->get()->map(fn (JournalLine $line): array => [
        $codes[$line->account_id] ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id,
    ])->all());
}

it('voiding a bill reverses its journal', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $bill = Bills::draft($druk, [Bills::line('5120', 3_000), Bills::line('5230', 1_500, 'Door hinge')]);
    $bill = app(SubmitBill::class)->handle($bill);
    expect($bill->status)->toBe(BillStatus::Approved)
        ->and(BillReads::owedBySupplier())->toHaveKey($druk->id);

    // The principal, none of its makers, voids it with a reason.
    $principal = Bills::principal($school);
    $voided = app(VoidBill::class)->handle($bill, 'Entered against the wrong supplier');

    $original = Journal::query()->where('source_type', 'payables.bill')->where('source_id', $bill->id)->where('source_event', 'approved')->sole();
    $reversal = Journal::query()->where('source_type', 'payables.bill')->where('source_id', $bill->id)->where('source_event', 'voided')->sole();
    expect($voided->status)->toBe(BillStatus::Void)
        ->and($voided->voided_by_user_id)->toBe($principal->id)
        ->and($voided->void_reason)->toBe('Entered against the wrong supplier')
        ->and($voided->voided_at)->not->toBeNull()
        // The entry date stays, as the CHECK keeps it for a bill approved then voided.
        ->and($voided->entry_date?->toDateString())->toBe('2026-11-10')
        // The mirror of P11, on the original's day (its month is open), the same accounts and supplier.
        ->and($reversal->reverses_journal_id)->toBe($original->id)
        ->and($reversal->entry_date->toDateString())->toBe('2026-11-10')
        ->and(voidJournalLines($reversal))->toBe([
            ['5120', 'Nu. 0.00', 'Nu. 3,000.00', null],
            ['5230', 'Nu. 0.00', 'Nu. 1,500.00', null],
            ['2000', 'Nu. 4,500.00', 'Nu. 0.00', $druk->id],
        ])
        // Nothing is owed on a void bill, so the supplier may be archived.
        ->and(BillReads::owedBySupplier())->toBe([])
        ->and(AuditEvent::query()->where('action', 'payables.bill.voided')->where('subject_id', $bill->id)->sole()->reason)->toBe('Entered against the wrong supplier');

    ActsInSchool::signedIn($school, ActsInSchool::accountant($school));
    expect(refusedWith(fn () => app(ArchiveSupplier::class)->handle($druk)))->toBeNull();

    // Once only.
    Bills::principal($school);
    expect(refusedWith(fn () => app(VoidBill::class)->handle($bill->fresh() ?? $bill, 'Again')))->toBe('form|payables.bill.not_voidable');
});

it('voids an approved bill only by an approver who is none of its makers, and with a reason', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500);

    // The accountant who made it holds no approve permission.
    expect(fn () => app(VoidBill::class)->handle($bill, 'Mine'))->toThrow(AuthorizationException::class);

    // A colleague holding both roles who made it is a maker, so never voids it either.
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $theirs = Bills::submitted(Bills::supplier('Tashi Hardware'), 3_000);
    expect($theirs->status)->toBe(BillStatus::Approved)
        ->and(refusedWith(fn () => app(VoidBill::class)->handle($theirs, 'Mine')))->toBe('decision|'.ApprovalRefused::MAKER);

    // A principal who made none of it, but not without a reason.
    Bills::principal($school);
    expect(refusedWith(fn () => app(VoidBill::class)->handle($bill, '  ')))->toBe('reason|payables.bill.void_reason_required')
        ->and(app(VoidBill::class)->handle($theirs, 'Not ours')->status)->toBe(BillStatus::Void)
        ->and(Journal::query()->where('source_id', $theirs->id)->count())->toBe(2)
        ->and($bill->fresh()?->status)->toBe(BillStatus::Approved);
});

it('a maker withdraws their own bill while it waits, posting nothing; nobody else does', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $waiting = Bills::submitted($druk, 40_000);
    $draft = Bills::draft($druk, number: 'INV-102');
    expect($waiting->status)->toBe(BillStatus::Submitted);

    // Another accountant made none of it; the principal decides a waiting bill, never withdraws it.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    expect(refusedWith(fn () => app(VoidBill::class)->handle($waiting, 'Not mine')))->toBe('form|payables.bill.not_your_bill')
        ->and(refusedWith(fn () => app(VoidBill::class)->handle($draft, 'Not mine')))->toBe('form|payables.bill.not_your_bill')
        ->and(app(VoidBill::class)->allows($draft))->toBeFalse();
    Bills::principal($school);
    expect(fn () => app(VoidBill::class)->handle($waiting, 'Withdrawn'))->toThrow(AuthorizationException::class);

    // Its maker withdraws it, and their own draft too: void, and nothing posted.
    ActsInSchool::signedIn($school, $accountant);
    $withdrawn = app(VoidBill::class)->handle($waiting, 'The supplier sent a corrected bill');
    expect($withdrawn->status)->toBe(BillStatus::Void)
        ->and($withdrawn->voided_by_user_id)->toBe($accountant->id)
        ->and(app(VoidBill::class)->handle($draft, 'Typed twice')->status)->toBe(BillStatus::Void)
        ->and(Journal::query()->whereIn('source_id', [$waiting->id, $draft->id])->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'payables.bill.voided')->count())->toBe(2)
        // The principal no longer sees it waiting, and approving it now is refused.
        ->and(BillApprovals::waitingFor(Bills::principal($school)->id))->toBe([])
        ->and(refusedWith(fn () => app(ApproveBill::class)->handle($waiting)))->toBe('decision|payables.bill.not_submitted');
});

it('a rejected bill is never voided', function (): void {
    [$school] = Bills::books();
    $bill = Bills::submitted(Bills::supplier(), 40_000);
    Bills::principal($school);
    app(RejectBill::class)->handle($bill, 'Not ordered');

    expect(refusedWith(fn () => app(VoidBill::class)->handle($bill, 'Gone')))->toBe('form|payables.bill.not_voidable');
});

it('a void of a bill whose month is closed is reversed on today, and refused when today is closed too', function (): void {
    Carbon::setTestNow('2026-11-25 10:00:00');
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500, 'INV-1', '2026-11-20');
    $other = Bills::submitted($druk, 3_000, 'INV-2', '2026-11-21');

    Carbon::setTestNow('2026-12-15 10:00:00');
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    Bills::principal($school);
    app(VoidBill::class)->handle($bill, 'Paid twice by mistake');

    expect(Journal::query()->where('source_id', $bill->id)->where('source_event', 'voided')->sole()->entry_date->toDateString())->toBe('2026-12-15');

    // Today's month closed as well: there is no open month for the reversal, and the bill stays approved.
    ActsInSchool::signedIn($school, $accountant);
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-12-01')->sole());
    Bills::principal($school);
    expect(refusedWith(fn () => app(VoidBill::class)->handle($other, 'Wrong')))->toBe('entry_date|ledger.period_closed')
        ->and($other->fresh()?->status)->toBe(BillStatus::Approved)
        // So the page does not offer it (review m4).
        ->and(app(VoidBill::class)->allows($other))->toBeFalse();
    Livewire::test(BillShow::class, ['bill' => $other])->assertDontSee(__('payables.bills.void'));
});

it('the database lets a waiting or approved bill be voided with its void details, and then holds it', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the bills are voided past the Actions, so their journals stand');
    Bills::books();
    $druk = Bills::supplier();
    $approved = Bills::submitted($druk, 4_500);
    $waiting = Bills::submitted($druk, 40_000, 'INV-2');
    $void = fn (Bill $bill): array => ['status' => 'void', 'voided_at' => now(), 'voided_by_user_id' => $bill->submitted_by_user_id, 'void_reason' => 'Wrong'];

    // Half a void is refused; a whole one goes through as sms_app, from approved and from waiting.
    expectViolation(fn () => DB::table('bills')->where('id', $approved->id)->update(['status' => 'void']), 'bills_void_complete');
    DB::table('bills')->where('id', $approved->id)->update($void($approved));
    DB::table('bills')->where('id', $waiting->id)->update($void($waiting));

    // A bill not approved never moves to void carrying an approval (review m6).
    $draft = Bills::draft($druk, number: 'INV-3');
    expectViolation(fn () => DB::table('bills')->where('id', $draft->id)->update([...$void($approved), 'decision' => 'approved', 'decided_by_user_id' => $approved->submitted_by_user_id, 'decided_at' => now(), 'entry_date' => '2026-11-10']), 'bills_void_keeps_decision');

    // A void bill keeps what it says, and does not come back.
    expectViolation(fn () => DB::table('bills')->where('id', $approved->id)->update(['void_reason' => 'Other']), 'bills_freeze');
    expectViolation(fn () => DB::table('bills')->where('id', $waiting->id)->update(['status' => 'submitted', 'voided_at' => null, 'voided_by_user_id' => null, 'void_reason' => null]), 'bills_freeze');
    expect(Bill::query()->whereKey([$approved->id, $waiting->id])->pluck('status')->all())->toBe([BillStatus::Void, BillStatus::Void]);
});

it('offers Void on the bill page to the principal for an approved bill, and Withdraw to its maker while it waits', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $approved = Bills::submitted($druk, 4_500, 'INV-1');
    $waiting = Bills::submitted($druk, 40_000, 'INV-2');
    $other = Bills::draft($druk, number: 'INV-3');

    // The accountant who made them: no Void on the approved one, Withdraw on the waiting one.
    Livewire::test(BillShow::class, ['bill' => $approved])->assertDontSee(__('payables.bills.void'))->assertSee(__('payables.bill.open_photo'));
    $withdraw = Livewire::test(BillShow::class, ['bill' => $waiting])->assertSee(__('payables.bills.withdraw'))->call('askVoid');
    $withdraw->call('void')->assertHasErrors(['reason']);
    $withdraw->set('reason', 'The supplier sent a corrected bill')->call('void')->assertHasNoErrors();
    expect($waiting->fresh()?->status)->toBe(BillStatus::Void);

    // The principal reads the approved bill's page, and voids it there with a reason.
    Bills::principal($school);
    $void = Livewire::test(BillShow::class, ['bill' => $approved])->assertSee(__('payables.bills.void'))->call('askVoid');
    $void->set('reason', 'Entered against the wrong supplier')->call('void')->assertHasNoErrors();
    $void->assertSee(__('payables.bill.state.void'))->assertSee('Entered against the wrong supplier');
    expect($approved->fresh()?->status)->toBe(BillStatus::Void);

    // The school admin reads a bill and records nothing: no Void, no photo, no Edit; asking to void is refused.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    Livewire::test(BillShow::class, ['bill' => $approved])->assertOk()->assertDontSee(__('payables.bill.open_photo'))->call('openPhoto')->assertForbidden();
    Livewire::test(BillShow::class, ['bill' => $other])->assertDontSee(__('payables.bills.withdraw'))->call('askVoid')->assertForbidden();
});
