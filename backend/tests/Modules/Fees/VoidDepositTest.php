<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Ledger\FeesSubledgerChecks;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;
use Tests\Support\LockOrder;
use Tests\Support\Periods;

/*
 * Voiding a security deposit (pilot plan B2.2b; spec 4.1, "a deposit received may be voided ... as fee payments, D20"):
 * the accountant on the school day it was recorded (fees.deposit.record), the principal after (fees.deposit.approve);
 * its P24 reversed under `voided` on its entry date while that month is open, else today; the void columns set once,
 * `fees.deposit.voided` written with the reason; the DEP- number kept, the bank journal number free again.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A deposit recorded by the accountant: by default Nu. 12,500 by bank transfer into the bank on 12 March 2026, BT-5001. */
function vdpRecord(string $studentId, string $on = '2026-03-12', ?string $ref = 'BT-5001', bool $postOnToday = false, int $ngultrum = 12_500): FeeDeposit
{
    return app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $studentId, Money::ngultrum($ngultrum), CarbonImmutable::parse($on), PaymentMethod::BankTransfer, FeePayments::account(), $ref, postOnToday: $postOnToday));
}

/**
 * The deposit's journals as [event, entry date, kind], in the order posted.
 *
 * @return list<array{string, string, string}>
 */
function vdpJournals(FeeDeposit $deposit): array
{
    return array_values(Journal::query()->where('source_type', DepositReceived::SOURCE_TYPE)->where('source_id', $deposit->id)->orderBy('journal_seq')->get()
        ->map(fn (Journal $journal): array => [$journal->source_event, $journal->entry_date->toDateString(), $journal->kind->value])->all());
}

function vdpSignIn(School $school, Role $role): void
{
    ActsInSchool::none();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
}

it('voids a deposit with a reason: the accountant on the day it was recorded, the principal after; P24 is reversed and the number kept', function (): void {
    ['school' => $school, 'pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $deposit = vdpRecord($pema->student_id);

    expect(app(VoidDeposit::class)->allows($deposit))->toBeTrue();
    app(VoidDeposit::class)->handle($deposit, '  Entered against the wrong student  ');

    // The caller's model is the voided row; the number kept.
    expect([$deposit->voided_at?->toDateTimeString(), $deposit->voided_by_user_id, $deposit->void_reason, $deposit->receipt_no])
        ->toBe(['2026-11-15 10:00:00', $accountant->id, 'Entered against the wrong student', 'DEP-2026-000001'])
        ->and($deposit->refresh()->void_reason)->toBe('Entered against the wrong student')
        ->and(vdpJournals($deposit))->toBe([['recorded', '2026-03-12', 'normal'], ['voided', '2026-03-12', 'reversal']]);

    $event = AuditEvent::query()->where('action', VoidDeposit::AUDIT)->sole();
    expect($event->subject_id)->toBe($deposit->id)
        ->and($event->reason)->toBe('Entered against the wrong student')
        ->and($event->after)->toMatchArray(['receipt_no' => 'DEP-2026-000001', 'amount' => 1_250_000, 'student_id' => $pema->student_id]);

    // Another, recorded today: tomorrow only the principal voids it.
    $second = vdpRecord($pema->student_id, ref: 'BT-5002');
    Carbon::setTestNow('2026-11-16 10:00:00');
    vdpSignIn($school, Role::Principal);
    expect(app(VoidDeposit::class)->allows($second))->toBeTrue();
    app(VoidDeposit::class)->handle($second, 'The transfer was returned');
    expect($second->refresh()->receipt_no)->toBe('DEP-2026-000002')
        ->and($second->voided_at)->not->toBeNull()
        ->and(vdpJournals($second))->toBe([['recorded', '2026-03-12', 'normal'], ['voided', '2026-03-12', 'reversal']]);
});

it('refuses a blank reason, a second void, the accountant on the day after, and a facilitator at any time', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $deposit = vdpRecord($pema->student_id);

    // Blank, or longer than any reason may be.
    foreach (['', "  \n ", str_repeat('x', 256)] as $blank) {
        expect(refusedWith(fn () => app(VoidDeposit::class)->handle($deposit, $blank)))->toBe('reason|fees.deposit.void.reason_required');
    }
    expect($deposit->refresh()->voided_at)->toBeNull()
        ->and(DB::table('journals')->where('kind', 'reversal')->count())->toBe(0);

    // A facilitator holds neither permission, on the day or after.
    vdpSignIn($school, Role::Facilitator);
    expect(app(VoidDeposit::class)->allows($deposit))->toBeFalse()
        ->and(fn () => app(VoidDeposit::class)->handle($deposit, 'Entered twice'))->toThrow(AuthorizationException::class);

    // The accountant the day after: only the principal now.
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    ActsInSchool::none();
    ActsInSchool::signedIn($school, $accountant);
    $stale = FeeDeposit::query()->findOrFail($deposit->id);
    app(VoidDeposit::class)->handle($deposit, 'Entered twice');
    // A second void (a page that still showed it standing) finds it voided under the lock.
    expect(refusedWith(fn () => app(VoidDeposit::class)->handle($stale, 'Entered twice')))->toBe('deposit|fees.deposit.void.already_voided')
        ->and(DB::table('journals')->where('kind', 'reversal')->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', VoidDeposit::AUDIT)->count())->toBe(1);

    $other = vdpRecord($pema->student_id, ref: 'BT-5002');
    Carbon::setTestNow('2026-11-16 10:00:00');
    expect(app(VoidDeposit::class)->allows($other))->toBeFalse()
        ->and(fn () => app(VoidDeposit::class)->handle($other, 'Entered twice'))->toThrow(AuthorizationException::class)
        ->and($other->refresh()->voided_at)->toBeNull();
    vdpSignIn($school, Role::Facilitator);
    expect(fn () => app(VoidDeposit::class)->handle($other, 'Entered twice'))->toThrow(AuthorizationException::class);
});

it('lands the reversal on the deposit\'s entry date while that month is open, and on today when it is closed', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $march = vdpRecord($pema->student_id);
    $april = vdpRecord($pema->student_id, '2026-04-02', 'BT-5003');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    // Its bank date in March, closed: posted on today, 15 November, which is its entry date.
    $moved = vdpRecord($pema->student_id, ref: 'BT-5002', postOnToday: true);
    expect($moved->entry_date->toDateString())->toBe('2026-11-15');

    Carbon::setTestNow('2026-11-20 10:00:00');
    vdpSignIn($school, Role::Principal);
    foreach ([$march, $april, $moved] as $deposit) {
        app(VoidDeposit::class)->handle($deposit, 'Entered twice');
    }

    // March is closed: today. April is open: its own date. The moved one follows its entry date, not the bank's.
    expect(vdpJournals($march))->toBe([['recorded', '2026-03-12', 'normal'], ['voided', '2026-11-20', 'reversal']])
        ->and(vdpJournals($april))->toBe([['recorded', '2026-04-02', 'normal'], ['voided', '2026-04-02', 'reversal']])
        ->and(vdpJournals($moved))->toBe([['recorded', '2026-11-15', 'normal'], ['voided', '2026-11-15', 'reversal']]);
});

it('frees the journal number for a new deposit of the same student', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $first = vdpRecord($pema->student_id);
    expect(refusedWith(fn () => vdpRecord($pema->student_id)))->toBe('bank_ref|fees.deposit.reference_used');

    app(VoidDeposit::class)->handle($first, 'Entered with the wrong amount');

    $again = vdpRecord($pema->student_id, ngultrum: 15_000);
    expect($again->receipt_no)->toBe('DEP-2026-000002')
        ->and($again->bank_ref_key)->toBe('BT5001')
        ->and(DepositsHeld::available($pema->student_id)->format())->toBe('Nu. 15,000.00');
});

it('keeps the deposits tie at nothing after the void', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $deposit = vdpRecord($pema->student_id);

    app(VoidDeposit::class)->handle($deposit, 'Entered twice');

    expect(DepositsHeld::perStudent())->toBe([])
        ->and(DepositsHeld::available($pema->student_id)->format())->toBe('Nu. 0.00')
        ->and(app(PartyBalances::class)->balance(DepositReceived::HELD, PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 0.00')
        ->and(array_filter(app(LedgerVerifier::class)->run()->lines(), fn (string $line): bool => str_contains($line, FeesSubledgerChecks::DEPOSIT)))->toBe([])
        ->and(app(LedgerVerifier::class)->run()->lines())->toBe([]);
});

it('takes its locks in the house order', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $deposit = vdpRecord($pema->student_id);

    $locks = LockOrder::record(fn () => app(VoidDeposit::class)->handle($deposit, 'Entered twice'));

    // Design 5.5: the student, every fee enrolment, the deposit (step 6), its number's lock (6a), then the month (7).
    expect($locks)->toBe(['students key share', 'fee_enrolments update', 'fee_deposits update', 'bank reference', 'fiscal_periods share']);
});
