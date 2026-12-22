<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RejectDepositRelease;
use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Livewire\Approvals\DepositReleases;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\FeeApprovals;
use App\Modules\Fees\Queries\FeeCollections;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\Schema\DepositTriggers;
use App\Modules\Fees\RefundMethod;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Support\CloseChecklist;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases as DepositReleaseFixtures;
use Tests\Support\FeeConcessions;
use Tests\Support\FeePayments;
use Tests\Support\LockOrder;
use Tests\Support\Money\FeeDocumentChecks;
use Tests\Support\Periods;
use Tests\Support\Postings;

/*
 * A release of a student's security deposit, asked and decided (pilot plan B2.4b; spec 4.1; Review Focus 3): up to
 * three parts (a refund, a part kept for damages, a part used for fees) asked by the accountant, holding its parts
 * from then on, decided by the principal and never by its maker. On approval the damages part posts (P21) and the
 * fees part becomes a payment "From the security deposit" numbered DEP (P22) that pays the oldest charges at once.
 * The held figure never goes below nothing, per student, in the books and in the subledger alike.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeePayments::school() with Pema paying Nu. 1,500 of her March tuition (so she owes Nu. 12,500) and her deposit of
 * Nu. 12,500 recorded (DEP-2026-000001); a principal to decide, and the accountant signed in.
 *
 * @return array{school: School, accountant: User, principal: User, student: string, deposit: FeeDeposit}
 */
function dlrSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeePayments::school();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    FeePayments::record([[$pema->student_id, 1_500]]);
    $deposit = dlrDeposit($pema->student_id);

    return ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $pema->student_id, 'deposit' => $deposit];
}

function dlrDeposit(string $studentId, int $ngultrum = 12_500, string $ref = 'BT-5001'): FeeDeposit
{
    return app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $studentId, Money::ngultrum($ngultrum), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, FeePayments::account(), $ref));
}

/** Asks, as the signed-in user, to release the parts given in ngultrum. */
function dlrAsk(string $studentId, int $refund = 8_000, int $damages = 2_500, int $fees = 2_000, string $reason = 'The student has left', ?string $id = null): FeeDepositRelease
{
    return app(RequestDepositRelease::class)->handle($studentId, Money::ngultrum($refund), Money::ngultrum($damages), Money::ngultrum($fees), $reason, $id);
}

/** $release approved by $decider, then $back signed in again. */
function dlrApprove(School $school, FeeDepositRelease $release, User $decider, User $back): FeeDepositRelease
{
    return FeeConcessions::decideAs($school, $decider, $back, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle($release));
}

/** @return list<string> ledger:verify's findings */
function dlrVerify(): array
{
    return app(LedgerVerifier::class)->run()->lines();
}

/** The three ties at nothing: ledger:verify clean, and the books' figures each equal to the subledger's for $studentId. */
function dlrTied(string $studentId): void
{
    $balances = app(PartyBalances::class);
    expect(dlrVerify())->toBe([])
        ->and($balances->balance(DepositReceived::HELD, PartyKind::Student, $studentId)->chhetrum)->toBe((DepositsHeld::perStudent()[$studentId] ?? Money::zero())->chhetrum)
        ->and($balances->balance(PaymentRecorded::ADVANCE, PartyKind::Student, $studentId)->chhetrum)->toBe((Outstanding::advancePerStudent()[$studentId] ?? Money::zero())->chhetrum)
        ->and($balances->balance('fees.receivable', PartyKind::Student, $studentId)->chhetrum)->toBe((Outstanding::perStudent()[$studentId] ?? Money::zero())->chhetrum)
        ->and(FeeDocumentChecks::problems())->toBe([]);
}

/**
 * A journal's lines as [account code, debit, credit, student].
 *
 * @return list<array{string, string, string, string|null}>
 */
function dlrJournal(string $sourceType, string $id, string $event): array
{
    $journal = app(SourceJournals::class)->journal($sourceType, $id, $event);

    return array_values(JournalLine::query()->where('journal_id', $journal?->id)->with('account:id,code')->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [$line->account->code ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all());
}

it('asks to release Nu. 12,500 as Nu. 8,000 refund, Nu. 2,500 kept for damages and Nu. 2,000 used for fees: nothing posts, and nothing of the deposit is free for another release', function (): void {
    ['student' => $student, 'accountant' => $accountant] = dlrSchool();
    $journals = DB::table('journals')->count();

    $release = dlrAsk($student, reason: '  The student has left  ');

    expect([$release->status, $release->refund_amount->format(), $release->damages_amount->format(), $release->fees_amount->format(), $release->reason])
        ->toBe([DepositReleaseStatus::Requested, 'Nu. 8,000.00', 'Nu. 2,500.00', 'Nu. 2,000.00', 'The student has left'])
        ->and([$release->requested_on->toDateString(), $release->submitted_by_user_id, $release->entry_date, $release->fee_payment_id])->toBe(['2026-11-15', $accountant->id, null, null])
        ->and(DB::table('journals')->count())->toBe($journals)
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 0.00')
        // The books still hold all of it until it is decided.
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00')
        ->and(AuditEvent::query()->where('action', 'fees.deposit_release.created')->sole()->subject_id)->toBe($release->id);

    // Sent twice: the same release; another payload under its id is refused.
    expect(dlrAsk($student, reason: 'The student has left', id: $release->id)->id)->toBe($release->id)
        ->and(refusedWith(fn () => dlrAsk($student, refund: 7_000, id: $release->id)))->toBe('form|fees.deposit.release.changed')
        ->and(refusedWith(fn () => dlrAsk($student, id: 'not-a-uuid')))->toBe('form|fees.deposit.release.id_invalid')
        ->and(FeeDepositRelease::query()->count())->toBe(1);
    dlrTied($student);
});

it('refuses parts that add up to more than is held, counting a release that still holds, and a release of nothing', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();

    expect(refusedWith(fn () => dlrAsk($student, 0, 0, 0)))->toBe('form|fees.deposit.release.nothing')
        ->and(refusedWith(fn () => dlrAsk($student, -1, 2_500, 0)))->toBe('refund_amount|fees.deposit.release.amount_negative')
        ->and(refusedWith(fn () => dlrAsk($student, 8_000, 2_500, 2_000, '   ')))->toBe('reason|fees.deposit.release.reason_required')
        ->and(refusedWith(fn () => app(RequestDepositRelease::class)->handle($student, Money::chhetrum(1_250_001), Money::zero(), Money::zero(), 'Left')))->toBe('form|fees.deposit.release.more_than_held');

    // Nu. 10,000 kept and approved still holds: only Nu. 2,500 is free.
    dlrApprove($school, dlrAsk($student, 0, 10_000, 0), $principal, $accountant);
    expect(refusedWith(fn () => dlrAsk($student, 2_501, 0, 0)))->toBe('form|fees.deposit.release.more_than_held')
        ->and(dlrAsk($student, 2_500, 0, 0)->status)->toBe(DepositReleaseStatus::Requested)
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 0.00')
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 2,500.00');

    // A student with no deposit holds nothing; one the school does not have is refused as not enrolled.
    expect(refusedWith(fn () => dlrAsk((string) Str::uuid7(), 1, 0, 0)))->toBe('student_id|fees.deposit.student_not_enrolled');
    dlrTied($student);
});

it('refuses a fees part above what the student owes now, and a second request while one waits', function (): void {
    ['student' => $student] = dlrSchool();

    // She owes Nu. 12,500 of March.
    expect(refusedWith(fn () => app(RequestDepositRelease::class)->handle($student, Money::zero(), Money::zero(), Money::chhetrum(1_250_001), 'Left')))->toBe('form|fees.deposit.release.more_than_held');
    FeePayments::record([[$student, 4_000]], ref: 'MB-1002');
    // Now Nu. 8,500.
    expect(refusedWith(fn () => app(RequestDepositRelease::class)->handle($student, Money::zero(), Money::zero(), Money::chhetrum(850_001), 'Left')))->toBe('fees_amount|fees.deposit.release.more_than_owed');

    dlrAsk($student, 0, 0, 8_500);
    // Nu. 4,000 is still free: a second request for it waits its turn; one for more than that is the held figure first.
    expect(refusedWith(fn () => dlrAsk($student, 1_000, 0, 0)))->toBe('form|fees.deposit.release.open_request')
        ->and(refusedWith(fn () => dlrAsk($student, 4_001, 0, 0)))->toBe('form|fees.deposit.release.more_than_held')
        ->and(FeeDepositRelease::query()->count())->toBe(1);
});

it('refuses a damages part while the school has no Deposits kept for damages account', function (): void {
    ['student' => $student] = dlrSchool();
    AccountMapping::query()->where('mapping_key', DepositKept::INCOME)->sole()->delete();

    expect(refusedWith(fn () => dlrAsk($student)))->toBe('damages_amount|fees.deposit.release.kept_account_missing')
        // A refund alone needs no such account.
        ->and(dlrAsk($student, 8_000, 0, 0)->status)->toBe(DepositReleaseStatus::Requested);
});

it('approves: P21 credits Deposits kept for damages Nu. 2,500; P22 moves Nu. 2,000 to the student\'s advance as a payment "From the security deposit" numbered DEP; the oldest charge is Nu. 2,000 less owed the same day', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = dlrAsk($student);

    dlrApprove($school, $release, $principal, $accountant);

    $payment = FeePayment::query()->findOrFail($release->fee_payment_id);
    expect([$release->status, $release->entry_date?->toDateString(), $release->decided_by_user_id])->toBe([DepositReleaseStatus::Approved, '2026-11-15', $principal->id])
        ->and([$payment->method, $payment->receipt_no, $payment->amount->format(), $payment->received_on->toDateString(), $payment->entry_date->toDateString(), $payment->deposit_account_id, $payment->bank_ref, $payment->recorded_by_user_id])
        ->toBe([PaymentMethod::Deposit, 'DEP-2026-000002', 'Nu. 2,000.00', '2026-11-15', '2026-11-15', null, null, $principal->id])
        ->and($payment->lines()->sole()->student_id)->toBe($student)
        ->and(dlrJournal(DepositKept::SOURCE_TYPE, $release->id, DepositKept::EVENT))->toBe([
            ['2400', 'Nu. 2,500.00', 'Nu. 0.00', $student],
            ['4295', 'Nu. 0.00', 'Nu. 2,500.00', null],
        ])
        ->and(dlrJournal(PaymentRecorded::SOURCE_TYPE, $payment->id, PaymentRecorded::EVENT))->toBe([
            ['2400', 'Nu. 2,000.00', 'Nu. 0.00', $student],
            ['2100', 'Nu. 0.00', 'Nu. 2,000.00', $student],
        ]);

    // The new line settled March the same day (P8): Nu. 10,500 still owed, nothing held in advance.
    $march = FeeCharge::query()->where('student_id', $student)->sole();
    $applied = FeeAllocation::query()->where('fee_charge_id', $march->id)->where('at_receipt', false)->sole();
    expect([$applied->amount->format(), $applied->allocated_on->toDateString(), $applied->line->fee_payment_id])->toBe(['Nu. 2,000.00', '2026-11-15', $payment->id])
        ->and(Outstanding::perStudent()[$student]->format())->toBe('Nu. 10,500.00')
        ->and(Outstanding::advancePerStudent())->toBe([])
        // Not money received: no receipt, out of the collections, and nothing renders one.
        ->and(FeeCollections::received()->whereKey($payment->id)->exists())->toBeFalse()
        ->and(app(RenderReceipt::class)->store($payment))->toBeNull()
        ->and($payment->refresh()->receipt_file_id)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'fees.deposit_release.approved')->sole()->subject_id)->toBe($release->id);
    dlrTied($student);
});

it('still holds Nu. 8,000 for the student in the books after approval, until the refund is marked paid', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    dlrApprove($school, dlrAsk($student), $principal, $accountant);

    expect(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 8,000.00')
        ->and(app(PartyBalances::class)->balance(DepositReceived::HELD, PartyKind::Student, $student)->format())->toBe('Nu. 8,000.00')
        // None of it is free for another release.
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 0.00');
    dlrTied($student);
});

it('never lets the maker approve or reject their own release, even as principal, and refuses a second decision', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);

    // The accountant may not decide at all.
    $release = dlrAsk($student, 1_000, 0, 0);
    expect(refusedWith(fn () => app(ApproveDepositRelease::class)->handle($release)))->toBe('decision|'.ApprovalRefused::PERMISSION);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectDepositRelease::class)->handle($release, 'Not yet'));

    ActsInSchool::signedIn($school, $both);
    $own = dlrAsk($student, 1_000, 0, 0);
    expect(refusedWith(fn () => app(ApproveDepositRelease::class)->handle($own)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectDepositRelease::class)->handle($own, 'No')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(FeeApprovals::depositReleases()->count())->toBe(0)
        ->and($own->refresh()->status)->toBe(DepositReleaseStatus::Requested);

    // The principal decides it once; a second approval or a rejection after it finds it decided.
    $stale = FeeDepositRelease::query()->findOrFail($own->id);
    dlrApprove($school, $own, $principal, $both);
    expect(refusedWith(fn () => FeeConcessions::decideAs($school, $principal, $both, fn () => app(ApproveDepositRelease::class)->handle($stale))))->toBe('decision|fees.deposit.release.not_requested')
        ->and(refusedWith(fn () => FeeConcessions::decideAs($school, $principal, $both, fn () => app(RejectDepositRelease::class)->handle($stale, 'Late'))))->toBe('decision|fees.deposit.release.not_requested')
        ->and(AuditEvent::query()->where('action', 'fees.deposit_release.approved')->count())->toBe(1);
});

it('rejects with a required reason and frees the whole deposit again', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = dlrAsk($student);
    $journals = DB::table('journals')->count();

    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(RejectDepositRelease::class)->handle($release, '  ')))->toBe('reason|fees.deposit.release.reject_reason_required');
    app(RejectDepositRelease::class)->handle($release, 'Damages not yet assessed');

    expect([$release->status, $release->decision_reason, $release->entry_date])->toBe([DepositReleaseStatus::Rejected, 'Damages not yet assessed', null])
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 12,500.00')
        ->and(DB::table('journals')->count())->toBe($journals)
        ->and(AuditEvent::query()->where('action', 'fees.deposit_release.rejected')->sole()->reason)->toBe('Damages not yet assessed');
    ActsInSchool::signedIn($school, $accountant);
    expect(dlrAsk($student, 12_500, 0, 0)->status)->toBe(DepositReleaseStatus::Requested);
    dlrTied($student);
});

it('refuses approval on a day whose month is closed', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = dlrAsk($student);
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    expect(refusedWith(fn () => dlrApprove($school, $release, $principal, $accountant)))->toBe('entry_date|ledger.period_closed')
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Requested)
        ->and(FeePayment::query()->where('method', PaymentMethod::Deposit)->count())->toBe(0)
        ->and(DB::table('document_counters')->where('counter_key', 'deposit')->value('next_value'))->toBe(2);
});

it('refuses approval when the fees part is now more than the student owes, so the accountant asks again', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = dlrAsk($student, 0, 0, 12_500);
    // Fees paid meanwhile: she owes Nu. 2,500.
    FeePayments::record([[$student, 10_000]], ref: 'MB-1002');

    expect(refusedWith(fn () => dlrApprove($school, $release, $principal, $accountant)))->toBe('decision|fees.deposit.release.more_than_owed_now')
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Requested);
});

it('refuses voiding a deposit when a release that holds would be left with less than it took', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant, 'deposit' => $deposit] = dlrSchool();
    $second = dlrDeposit($student, 5_000, 'BT-5002');
    dlrAsk($student, 10_000, 0, 0);

    // Nu. 17,500 held, Nu. 10,000 asked: the Nu. 12,500 deposit cannot go, the Nu. 5,000 one can.
    expect(refusedWith(fn () => app(VoidDeposit::class)->handle($deposit, 'Entered twice')))->toBe('deposit|fees.deposit.void.released');
    app(VoidDeposit::class)->handle($second, 'Entered twice');
    expect($second->refresh()->voided_at)->not->toBeNull()
        ->and($deposit->refresh()->voided_at)->toBeNull();

    // Approved, it still holds: the principal's void the next day is refused too.
    $release = FeeDepositRelease::query()->sole();
    dlrApprove($school, $release, $principal, $accountant);
    Carbon::setTestNow('2026-11-16 10:00:00');
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(VoidDeposit::class)->handle($deposit, 'Entered twice')))->toBe('deposit|fees.deposit.void.released');
    dlrTied($student);
});

it('refuses at the database a release that would take the student\'s deposit below nothing', function (): void {
    ['student' => $student, 'deposit' => $deposit] = dlrSchool();

    expectViolation(fn () => FeeDepositRelease::factory()->createOne(['student_id' => $student, 'refund_amount' => Money::chhetrum(1_250_001)]), DepositTriggers::HELD);
    // Two that fit apart but not together.
    FeeDepositRelease::factory()->createOne(['student_id' => $student, 'refund_amount' => Money::ngultrum(10_000)]);
    expectViolation(fn () => FeeDepositRelease::factory()->createOne(['student_id' => $student, 'refund_amount' => Money::ngultrum(2_501)]), DepositTriggers::HELD);
    // And a void of the deposit under it, past VoidDeposit.
    expectViolation(fn () => $deposit->markVoided((string) $deposit->recorded_by_user_id, 'Entered twice')->save(), DepositTriggers::HELD);
});

it('refuses at the database a change of entry_date or fee_payment_id on a release that ended at approved, and lets it be paid and voided', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = dlrApprove($school, dlrAsk($student), $principal, $accountant);

    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['entry_date' => '2026-11-14']), 'fee_deposit_releases_freeze');
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['fee_payment_id' => null]), 'fee_deposit_releases_freeze');
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['reason' => 'Changed']), 'fee_deposit_releases_freeze');
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['status' => 'requested', 'decision' => null, 'decided_at' => null, 'decided_by_user_id' => null, 'entry_date' => null]), 'fee_deposit_releases_decided');
    // Marking it paid (B2.5) is still open to it, and then its void.
    // The cash is in the box before it is paid out (the cash guard).
    Postings::cashReceived(20_000, '2026-11-14');
    DepositReleaseFixtures::markPaid($release, RefundMethod::Cash);
    expect(FeeDepositRelease::query()->findOrFail($release->id)->status)->toBe(DepositReleaseStatus::Paid);
    app(VoidDepositRelease::class)->handle($release, 'Entered by mistake');
    expect($release->status)->toBe(DepositReleaseStatus::Void);
    dlrTied($student);
});

it('counts a waiting release in the principal\'s inbox as "Deposit releases", never the maker\'s own', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal] = dlrSchool();
    $release = dlrAsk($student, 1_000, 0, 0);
    expect(FeeApprovals::depositReleases()->count())->toBe(0);

    ActsInSchool::signedIn($school, $principal);
    expect(FeeApprovals::depositReleases()->pluck('id')->all())->toBe([$release->id])
        ->and(__('approvals.queue.fees.deposit_releases'))->toBe('Deposit releases');
    Livewire::test(DepositReleases::class)->assertOk()
        ->assertSee('Pema Dorji')->assertSee('Nu. 12,500.00')->assertSee('Nu. 1,000.00')->assertSee('The student has left')
        ->call('runRowAction', 'approve_deposit_release', $release->id);
    expect($release->refresh()->status)->toBe(DepositReleaseStatus::Approved);
    http()->actingAs($principal)->get(route('fees.approvals.deposits', ['school' => $school]))->assertOk()->assertSee(__('fees.approvals.tabs.deposits'));
});

it('warns the month close while a release asked in that month still waits', function (): void {
    ['student' => $student] = dlrSchool();
    $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();
    $approvals = fn (FiscalPeriod $month): CloseCheckResult => collect(app(CloseChecklist::class)->run($month))->firstWhere('name', FeesCloseChecks::APPROVALS_WAITING) ?? throw new LogicException('No approvals check.');

    expect($approvals($november)->passed)->toBeTrue();
    dlrAsk($student);
    $warning = $approvals($november);
    expect([$warning->passed, $warning->blocks])->toBe([false, false])
        ->and($warning->message)->toBe(trans_choice('fees.close.approvals_waiting', 1, ['count' => 1]))
        ->and($approvals(FiscalPeriod::query()->where('starts_on', '2026-10-01')->sole())->passed)->toBeTrue();
});

it('keeps the three ties, receivable, advance and deposits, at nothing after every step', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    dlrTied($student);
    $first = dlrAsk($student, 0, 2_500, 0);
    dlrTied($student);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectDepositRelease::class)->handle($first, 'Not assessed'));
    dlrTied($student);
    $second = dlrAsk($student, 0, 2_500, 10_000);
    dlrTied($student);
    dlrApprove($school, $second, $principal, $accountant);
    dlrTied($student);
    expect(Outstanding::perStudent()[$student]->format())->toBe('Nu. 2,500.00')
        ->and(DepositsHeld::perStudent())->toBe([]);
});

it('takes the deposit number before any journal number when it approves, the same order as RecordDeposit', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    // Pema holds Nu. 500 in advance (put on no charge), so the payment holding it is locked too (ApplyAdvance::lockHeld).
    FeePayments::record([new PaymentLineInput($student, Money::ngultrum(500), [])], ref: 'MB-1002');
    $release = dlrAsk($student, 0, 2_500, 2_000);

    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        if (preg_match('/for (key share|share|update)\s*$/', $query->sql, $match) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
            $seen[] = "{$table[1]} {$match[1]}";
        } elseif (str_contains($query->sql, 'insert into document_counters')) {
            $counter = $query->bindings[2] ?? null;
            $seen[] = 'counter '.(is_string($counter) ? $counter : '?');
        }
    });
    dlrApprove($school, $release, $principal, $accountant);
    $locks = [];
    foreach ($seen as $lock) {
        if (end($locks) !== $lock) {
            $locks[] = $lock;
        }
    }

    // Design 5.5: the student, the fee enrolments, the release, the payments holding advance, the month; then the
    // deposit number before the first journal's (review I7), as RecordDeposit takes them.
    expect(array_slice($locks, 0, 8))->toBe(['students key share', 'fee_enrolments update', 'fee_deposit_releases update', 'fee_payments update', 'fiscal_periods share', 'counter deposit', 'fiscal_periods share', 'counter journal'])
        ->and(array_count_values($locks)['counter deposit'])->toBe(1)
        // The advance held went first (the older payment), then the deposit's money: Nu. 2,500 in all on March.
        ->and(Outstanding::perStudent()[$student]->format())->toBe('Nu. 10,000.00');
    dlrTied($student);
});

it('takes the advance the student holds off what a fees part may be, when it is asked and again when it is approved (B2.4b review F1, F2)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    // Nu. 12,500 of March open, and Nu. 500 held in advance (put on no charge): Nu. 12,000 owed now.
    FeePayments::record([new PaymentLineInput($student, Money::ngultrum(500), [])], ref: 'MB-1002');

    expect(refusedWith(fn () => app(RequestDepositRelease::class)->handle($student, Money::zero(), Money::zero(), Money::chhetrum(1_200_001), 'Left')))->toBe('fees_amount|fees.deposit.release.more_than_owed');
    $release = dlrAsk($student, 0, 0, 12_000);
    expect($release->status)->toBe(DepositReleaseStatus::Requested);

    // Nu. 1 more held after it was asked: Nu. 11,999 owed now, which the principal's screen shows, and approval refuses.
    FeePayments::record([new PaymentLineInput($student, Money::ngultrum(1), [])], ref: 'MB-1003');
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(DepositReleases::class)->assertOk()->assertSee('Nu. 11,999.00');
    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => dlrApprove($school, $release, $principal, $accountant)))->toBe('decision|fees.deposit.release.more_than_owed_now')
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Requested);
    dlrTied($student);
});

it('refuses at the database any change of a rejected release (B2.4b review F4)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = dlrAsk($student);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectDepositRelease::class)->handle($release, 'Not assessed'));

    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['reason' => 'Changed']), 'fee_deposit_releases_freeze');
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['requested_on' => '2026-11-14']), 'fee_deposit_releases_freeze');
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['fee_payment_id' => FeePayment::query()->value('id')]), 'fee_deposit_releases_freeze');
    expect($release->refresh()->reason)->toBe('The student has left');
});

it('refuses at the database the paid columns on a release voided before it was ever paid (B2.5 review F2a)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = dlrApprove($school, dlrAsk($student), $principal, $accountant);
    app(VoidDepositRelease::class)->handle($release, 'Entered by mistake');

    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update([
        'paid_on' => '2026-11-15', 'paid_at' => now(), 'method' => 'cash', 'paid_from_account_id' => FeePayments::account('1010'), 'refund_no' => 'RF-2026-000999',
    ]), DepositTriggers::PAID_AFTER_VOID);
    expect($release->refresh()->paid_on)->toBeNull();
    dlrTied($student);
});

it('refuses at the database a void release made approved or paid again, a rejected one voided and a paid one rejected (B2.5 review F2b)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $void = dlrApprove($school, dlrAsk($student, 1_000, 0, 0), $principal, $accountant);
    app(VoidDepositRelease::class)->handle($void, 'Entered by mistake');
    $rejected = dlrAsk($student, 1_000, 0, 0);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectDepositRelease::class)->handle($rejected, 'Not assessed'));
    $paid = dlrApprove($school, dlrAsk($student, 1_000, 0, 0), $principal, $accountant);
    // The cash is in the box before it is paid out (the cash guard).
    Postings::cashReceived(20_000, '2026-11-14');
    DepositReleaseFixtures::markPaid($paid, RefundMethod::Cash);
    $update = fn (FeeDepositRelease $release, array $values): Closure => fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY));

    expectViolation($update($void, ['status' => 'approved']), 'fee_deposit_releases_void_complete');
    expectViolation($update($void, ['status' => 'paid']), 'fee_deposit_releases_paid_as_marked');
    expectViolation($update($rejected, ['status' => 'void', 'voided_at' => now(), 'voided_by_user_id' => $accountant->id, 'void_reason' => 'Changed']), 'fee_deposit_releases_status_as_decided');
    expectViolation($update($paid, ['status' => 'rejected']), 'fee_deposit_releases_paid_as_marked');
    expect([$void->refresh()->status, $rejected->refresh()->status, $paid->refresh()->status])->toBe([DepositReleaseStatus::Void, DepositReleaseStatus::Rejected, DepositReleaseStatus::Paid]);
});

it('approves a fees part exactly equal to what the student owes now (B2.5 review F2c)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    // Nu. 12,500 of March open, and Nu. 500 held in advance: Nu. 12,000 owed now, asked and approved to the chhetrum.
    FeePayments::record([new PaymentLineInput($student, Money::ngultrum(500), [])], ref: 'MB-1002');
    $release = dlrApprove($school, dlrAsk($student, 0, 0, 12_000), $principal, $accountant);

    expect($release->status)->toBe(DepositReleaseStatus::Approved)
        ->and((Outstanding::perStudent()[$student] ?? Money::zero())->format())->toBe('Nu. 0.00');
    dlrTied($student);
});

it('takes its locks in the documented order when a release is asked and when it is refused (final review A, m18)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = dlrSchool();
    $release = null;

    // Asked: the student, then the fee enrolments (design 5.5); the deposits are read under them, not locked.
    $ask = LockOrder::record(function () use ($student, &$release): void {
        $release = dlrAsk($student, 0, 2_500, 0);
    });
    // Refused: the student and the fee enrolments first, as an approval takes them, then the release.
    $reject = FeeConcessions::decideAs($school, $principal, $accountant, fn (): array => LockOrder::record(fn () => app(RejectDepositRelease::class)->handle($release ?? throw new LogicException, 'Not yet')));

    expect($ask)->toBe(['students key share', 'fee_enrolments update'])->and($reject)->toBe(['students key share', 'fee_enrolments update', 'fee_deposit_releases update']);
});
