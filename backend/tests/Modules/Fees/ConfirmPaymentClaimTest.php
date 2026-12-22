<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ConfirmPaymentClaim;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\ClaimJournal;
use App\Modules\Fees\Support\ClaimAccounts;
use App\Modules\Fees\Support\ReceiptNumbers;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Money\Money;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeClaims;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Periods;
use Tests\Support\RaceHolder;

/*
 * Accounts confirm a parent's payment proof (F5; P17 to P19, P22): the claim becomes a payment through RecordPayment
 * itself, exactly as the web form would record it, and the child's guardians are told. A second confirm, at the same
 * moment or later, finds the claim checked already.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    app()->forgetInstance(AccessContext::class);
    ActsInSchool::none();
});

/**
 * FeePayments::school() (books and fees from 1 March 2026, the accountant signed in) with Pema and Dawa in V-A, each
 * charged Nu. 14,000 tuition for March and for April. Deki Dorji is Pema's primary guardian (with an email).
 *
 * @return array{school: School, accountant: User, pema: Student, dawa: Student, deki: Guardian}
 */
function cpcSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $section, 'pema' => $pemaEnrolment] = FeePayments::school();
    $dawaEnrolment = FeeEnrolments::enrol($section, 'Dawa');
    // Each month charged as it came, so both children's charges fall due on the same days.
    FeeDues::generate($dawaEnrolment, '2026-03-01');
    FeeDues::generate($pemaEnrolment, '2026-04-01');
    FeeDues::generate($dawaEnrolment, '2026-04-01');

    $pema = Student::query()->findOrFail($pemaEnrolment->student_id);

    return [
        'school' => $school, 'accountant' => $accountant, 'pema' => $pema,
        'dawa' => Student::query()->findOrFail($dawaEnrolment->student_id),
        'deki' => FeeClaims::guardian('Deki Dorji', $pema, 'deki@example.com'),
    ];
}

/**
 * A waiting claim for $student: Nu. 14,000 by mBoB, journal 77290415, paid on 14 November 2026, sent by $sender (a
 * new guardian when null), unless $attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function cpcClaim(Student $student, ?Guardian $sender = null, array $attributes = []): FeePaymentClaim
{
    return FeePaymentClaim::factory()->create($attributes + [
        'student_id' => $student->id,
        'sent_by_guardian_id' => $sender->id ?? Guardian::factory()->create()->id,
        'journal_number' => '77290415',
        'journal_key' => '77290415',
    ]);
}

/** Confirms $claim into $account (the bank, 1100, when null) as the signed-in user. */
function cpcConfirm(FeePaymentClaim $claim, ?string $account = null, bool $postOnToday = false): FeePayment
{
    return app(ConfirmPaymentClaim::class)->handle($claim, $account ?? FeePayments::account(), $postOnToday);
}

/**
 * What $payment wrote, without what differs by nature between two payments: its id, receipt number, time, journal
 * number and the hash of the form, with $student and the charges named by their place, not their ids.
 *
 * @return array<string, mixed>
 */
function cpcShape(FeePayment $payment, Student $student): array
{
    $swap = fn (mixed $value): mixed => match ($value) {
        $student->id => 'the student',
        $payment->id => 'the payment',
        default => $value,
    };
    $row = $payment->fresh();
    assert($row instanceof FeePayment);

    return [
        'payment' => array_map($swap, Arr::except($row->getAttributes(), ['id', 'receipt_no', 'recorded_at', 'bank_ref', 'bank_ref_key', 'payload_hash', 'created_at', 'updated_at'])),
        'lines' => FeePaymentLine::query()->where('fee_payment_id', $payment->id)->get()
            ->map(fn (FeePaymentLine $line): array => [$swap($line->student_id), $line->amount->chhetrum])->all(),
        'allocations' => FeeAllocation::query()->whereIn('fee_payment_line_id', FeePaymentLine::query()->where('fee_payment_id', $payment->id)->select('id'))
            ->with('charge')->get()->sortBy(fn (FeeAllocation $a): string => $a->charge->due_on->toDateString())->values()
            ->map(fn (FeeAllocation $a): array => [$a->amount->chhetrum, $a->charge->due_on->toDateString(), $a->charge->description, $a->allocated_on->toDateString(), $a->at_receipt, $a->by_user_id])->all(),
        'journals' => Journal::query()->where('source_id', $payment->id)->orderBy('journal_seq')->get()
            ->map(fn (Journal $j): array => [
                $j->kind->value, $j->source_type, $j->source_event, $j->entry_date->toDateString(), $j->total_amount->chhetrum, str_replace($row->receipt_no, 'the receipt', $j->description),
                JournalLine::query()->where('journal_id', $j->id)->orderBy('line_no')->get()
                    ->map(fn (JournalLine $l): array => [$l->line_no, $l->account_id, $l->debit_amount->chhetrum, $l->credit_amount->chhetrum, $l->party_kind?->value, $swap($l->party_id), str_replace($row->receipt_no, 'the receipt', (string) $l->memo)])->all(),
            ])->all(),
    ];
}

/**
 * The inbox rows of $type, as "kind:id title / body".
 *
 * @return array<int, string>
 */
function cpcInbox(string $type): array
{
    return InboxNotification::query()->where('type', $type)->orderBy('id')->get()
        ->map(fn (InboxNotification $n): string => "{$n->recipient_kind->value}:{$n->recipient_id} {$n->title} / {$n->body}")->values()->all();
}

/**
 * Signs in $user with $roles and the guardian records $guardianIds, as the tenant middleware would bind them.
 *
 * @param  list<Role>  $roles
 * @param  list<string>  $guardianIds
 * @param  list<string>|null  $granted
 */
function cpcAs(User $user, array $roles, array $guardianIds = [], ?array $granted = null): void
{
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, $roles, null, $guardianIds, null, app(PermissionRegistry::class), $granted));
}

it('posts a confirmed claim exactly as the web form posts the same payment', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();

    // Pema's family paid at the counter's form; Dawa's sent the same payment from the app, with its own journal number.
    $web = FeePayments::record([[$pema->id, 30_000]], on: '2026-11-14', ref: '7729 0416');
    $claim = cpcClaim($dawa, attributes: ['amount' => Money::ngultrum(30_000), 'journal_number' => '7729 0415', 'journal_key' => '77290415']);
    $confirmed = cpcConfirm($claim);

    expect(cpcShape($confirmed, $dawa))->toBe(cpcShape($web, $pema))
        // The rest is the claim's: its journal number as typed, and the form's fields the app has none of.
        ->and([$confirmed->bank_ref, $confirmed->bank_ref_key, $confirmed->payer_name, $confirmed->note])->toBe(['7729 0415', '77290415', null, null])
        ->and([$confirmed->method, $confirmed->received_on->toDateString(), $confirmed->entry_date->toDateString()])->toBe([PaymentMethod::Mbob, '2026-11-14', '2026-11-14'])
        ->and(AuditEvent::query()->where('action', RecordPayment::AUDIT)->count())->toBe(2);
});

it('settles the oldest dues first and holds the rest as advance', function (): void {
    ['dawa' => $dawa] = cpcSchool();

    $payment = cpcConfirm(cpcClaim($dawa, attributes: ['amount' => Money::ngultrum(50_000)]));

    $allocations = FeeAllocation::query()->whereIn('fee_payment_line_id', $payment->lines()->select('id'))->with('charge')->get()
        ->sortBy(fn (FeeAllocation $a): string => $a->charge->due_on->toDateString())->values()
        ->map(fn (FeeAllocation $a): array => [$a->charge->covers_from?->toDateString(), $a->amount->chhetrum])->all();

    // March, then April, in full; Nu. 22,000 left over is Dawa's advance.
    expect($allocations)->toBe([['2026-03-01', 1_400_000], ['2026-04-01', 1_400_000]])
        ->and($payment->amount->chhetrum)->toBe(5_000_000)
        ->and(FeePaymentLine::query()->where('fee_payment_id', $payment->id)->sole()->amount->chhetrum)->toBe(5_000_000);
});

it('links the claim to its payment, with the next receipt number, and stores the receipt after commit', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: '11111');
    $claim = cpcClaim($dawa);

    $payment = cpcConfirm($claim);
    // The caller, as the queue screen does, stores the receipt once the confirm has committed.
    app(RenderReceipt::class)->handle($payment);

    $claim->refresh();
    expect($payment->receipt_no)->toBe('RCT-2026-000002')
        ->and($claim->status)->toBe(ClaimStatus::Confirmed)
        ->and($claim->fee_payment_id)->toBe($payment->id)
        ->and($claim->payment?->receipt_no)->toBe('RCT-2026-000002')
        ->and($payment->fresh()?->receipt_file_id)->not->toBeNull()
        ->and(AuditEvent::query()->where('action', 'fees.claim.confirmed')->sole()->subject_id)->toBe($claim->id)
        ->and(AuditEvent::query()->where('action', 'fees.claim.updated')->count())->toBe(0);
});

it('uses the account the clerk chose, not the default', function (): void {
    ['dawa' => $dawa] = cpcSchool();
    $bank = FeePayments::account('1100');
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    SchoolSetting::query()->create(['key' => 'fees.claims.mbob_account', 'value' => $bank]);

    $payment = cpcConfirm(cpcClaim($dawa), $other->id);

    expect(app(ClaimAccounts::class)->defaultFor(PaymentMethod::Mbob))->toBe($bank)
        ->and($payment->deposit_account_id)->toBe($other->id);
});

it('defaults to the account set for the method only while that account is offered for it', function (): void {
    cpcSchool();
    $accounts = app(ClaimAccounts::class);

    // Nothing set: the clerk picks.
    expect($accounts->defaultFor(PaymentMethod::Mbob))->toBeNull()
        ->and($accounts->defaultFor(PaymentMethod::Mpay))->toBeNull();

    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    SchoolSetting::query()->create(['key' => 'fees.claims.mbob_account', 'value' => FeePayments::account('1100')]);
    SchoolSetting::query()->create(['key' => 'fees.claims.mpay_account', 'value' => $other->id]);
    $accounts = app(ClaimAccounts::class);

    expect($accounts->defaultFor(PaymentMethod::Mbob))->toBe(FeePayments::account('1100'))
        ->and($accounts->defaultFor(PaymentMethod::Mpay))->toBe($other->id)
        // Neither setting is read for a method parents cannot claim.
        ->and($accounts->defaultFor(PaymentMethod::BankTransfer))->toBeNull()
        ->and($accounts->defaultFor(PaymentMethod::Cash))->toBeNull();

    // Cash on hand is not offered for mBoB: never the default, though it is set.
    SchoolSetting::query()->where('key', 'fees.claims.mbob_account')->firstOrFail()->update(['value' => FeePayments::account('1010')]);

    expect(app(ClaimAccounts::class)->defaultFor(PaymentMethod::Mbob))->toBeNull()
        ->and(app(ClaimAccounts::class)->defaultFor(PaymentMethod::Mpay))->toBe($other->id);
});

it('refuses a paid date in a closed month, then posts on today\'s date when asked, keeping the paid date', function (): void {
    ['dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa, attributes: ['paid_on' => '2026-10-20']);
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-10-01')->sole());

    // Refused as the web form refuses it; the claim still waits, and no receipt number is taken.
    expect(refusedWith(fn () => cpcConfirm($claim)))->toBe('received_on|'.RecordPayment::PERIOD_CLOSED)
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0)
        ->and(DB::table('document_counters')->where('counter_key', ReceiptNumbers::COUNTER)->count())->toBe(0);

    // "Post on today's date instead": in the books today, the paid date kept on the receipt.
    $payment = cpcConfirm($claim, postOnToday: true);

    expect([$payment->received_on->toDateString(), $payment->entry_date->toDateString()])->toBe(['2026-10-20', '2026-11-15'])
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Confirmed);
});

it('passes up RecordPayment\'s refusal of a number already on a payment into the same account, leaving the claim waiting', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: '7729-0415');
    $claim = cpcClaim($dawa);

    expect(refusedWith(fn () => cpcConfirm($claim)))->toBe('bank_ref|fees.payment.duplicate_reference')
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(1);
});

it('refuses a number standing on a payment into another account, under its own check, until that payment is voided', function (): void {
    // Review Focus 2 on the clerk's side (P81, P82): RecordPayment refuses a repeat into the same account only, so the
    // confirm itself refuses one school-wide, whatever the screen showed or did not show.
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $web = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', method: PaymentMethod::BankTransfer, account: $other->id, ref: '7729 0415');
    $claim = cpcClaim($dawa);

    $refusal = null;
    try {
        cpcConfirm($claim);
    } catch (FieldError $e) {
        $refusal = $e;
    }

    expect($refusal?->field.'|'.$refusal?->messageKey)->toBe('bank_ref|fees.claim.journal_used_elsewhere')
        // The clerk is told which receipt holds it, and when it was paid (the clerk's side may name it, N5).
        ->and($refusal?->message())->toContain($web->receipt_no)->toContain('10 Nov 2026')
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(1);

    // Voided, it holds nothing; nor does a cheque with the same number (a cheque's number is not a journal number).
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(VoidPayment::class)->handle($web, 'Typed against the wrong family');
    ActsInSchool::signedIn($school, $accountant);
    FeePayments::record([[$pema->id, 14_000]], on: '2026-11-11', method: PaymentMethod::Cheque, account: $other->id, ref: '77290415');

    expect(cpcConfirm($claim)->deposit_account_id)->toBe(FeePayments::account())
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Confirmed);
});

it('refuses an account that is no id as RecordPayment refuses an account it does not take', function (): void {
    ['dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa);

    expect(refusedWith(fn () => cpcConfirm($claim, 'nope')))->toBe('deposit_account_id|fees.payment.deposit_account_invalid')
        ->and(refusedWith(fn () => cpcConfirm($claim, '')))->toBe('deposit_account_id|fees.payment.deposit_account_invalid')
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0);
});

it('confirms once when two clerks confirm at the same moment', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = Student::query()->findOrFail($r->enrolment('Pema')->student_id);
        $claim = cpcClaim($pema);
        $other = [
            'school' => $r->school->id, 'claim' => $claim->id, 'payment' => (string) Str::uuid7(), 'line' => (string) Str::uuid7(),
            'student' => $pema->id, 'account' => LedgerChart::account('1100')->id, 'user' => $r->user->id,
        ];

        // The other clerk confirms first, in the same lock order: the claim, then the payment, and has not committed.
        $holder = RaceHolder::start('fees_claim_confirm_holder', <<<'PHP'
            $pdo->prepare("select id from fee_payment_claims where id = ? for update")->execute([$c['claim']]);
            $pdo->prepare("insert into fee_payments (id, school_id, receipt_no, received_on, entry_date, method, deposit_account_id, bank_ref, bank_ref_key, amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at) values (?, ?, 'RCT-2026-000901', '2026-11-14', '2026-11-14', 'mbob', ?, '77290415', '77290415', 1400000, ?, now(), 'other', now(), now())")
                ->execute([$c['payment'], $c['school'], $c['account'], $c['user']]);
            $pdo->prepare("insert into fee_payment_lines (id, school_id, fee_payment_id, student_id, amount, created_at, updated_at) values (?, ?, ?, ?, 1400000, now(), now())")
                ->execute([$c['line'], $c['school'], $c['payment'], $c['student']]);
            $pdo->prepare("update fee_payment_claims set status = 'confirmed', fee_payment_id = ?, checked_by_user_id = ?, checked_at = now() where id = ?")
                ->execute([$c['payment'], $c['user'], $c['claim']]);
            echo 'confirmed';
            PHP, $other);

        $started = microtime(true);
        $refusal = refusedWith(fn () => cpcConfirm($claim));
        $waited = microtime(true) - $started;

        // This clerk waited on the claim's row, then found it confirmed: one payment, no journal or receipt number here.
        expect($holder->output())->toBe('confirmed')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe('form|fees.claim.not_waiting')
            ->and(FeePayment::query()->pluck('id')->all())->toBe([$other['payment']])
            ->and(DB::table('journals')->count())->toBe(0)
            ->and(DB::table('document_counters')->where('counter_key', ReceiptNumbers::COUNTER)->count())->toBe(0);
    });
});

it('locks the claim before anything RecordPayment locks', function (): void {
    ['dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa);

    $locks = LockOrder::record(fn () => cpcConfirm($claim));

    expect($locks[0])->toBe('fee_payment_claims update')
        ->and($locks)->toContain('students key share');
});

it('refuses a claim already confirmed or rejected with fees.claim.not_waiting', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa);
    cpcConfirm($claim);
    $rejected = FeePaymentClaim::factory()->rejected()->create(['student_id' => $pema->id, 'sent_by_guardian_id' => Guardian::factory()->create()->id]);

    // Again on the claim confirmed (the model as the clerk loaded it, still waiting), and on one rejected.
    expect(refusedWith(fn () => cpcConfirm($claim)))->toBe('form|fees.claim.not_waiting')
        ->and(refusedWith(fn () => cpcConfirm($claim->fresh() ?? $claim)))->toBe('form|fees.claim.not_waiting')
        ->and(refusedWith(fn () => cpcConfirm($rejected)))->toBe('form|fees.claim.not_waiting')
        ->and(FeePayment::query()->count())->toBe(1)
        ->and($rejected->fresh()?->status)->toBe(ClaimStatus::Rejected);
});

it('records who checked the claim and when in checked_by_user_id and checked_at', function (): void {
    ['accountant' => $accountant, 'dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa);
    Carbon::setTestNow('2026-11-15 11:30:00');

    cpcConfirm($claim);

    $claim->refresh();
    expect($claim->checked_by_user_id)->toBe($accountant->id)
        ->and($claim->checked_at?->toIso8601String())->toBe('2026-11-15T11:30:00+00:00')
        ->and($claim->reject_reason)->toBeNull();
});

it('refuses a clerk who sent the claim as a parent', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'deki' => $deki] = cpcSchool();
    $claim = cpcClaim($pema, $deki);

    // The accountant is Deki herself: her own claim is checked by someone else.
    cpcAs($accountant, [Role::Accountant, Role::Parent], [$deki->id]);
    expect(refusedWith(fn () => cpcConfirm($claim)))->toBe('form|fees.claim.own');

    // Bound to Deki's record though her link to Pema has ended since: still her own.
    ActsInSchool::signedIn($school, $accountant);
    bindLogin(SubjectKind::Guardian, $deki->id, $accountant);
    GuardianStudent::query()->where('guardian_id', $deki->id)->firstOrFail()->forceFill(['ended_at' => now(), 'ended_by_user_id' => $accountant->id, 'end_reason' => 'Moved away'])->save();
    $access = ActsInSchool::signedIn($school, $accountant);

    expect($access->guardianIds)->toBe([])
        ->and(refusedWith(fn () => cpcConfirm($claim)))->toBe('form|fees.claim.own')
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0);
});

it('refuses a holder of fees.claim.verify without fees.payment.record', function (): void {
    ['dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa);
    $clerk = User::factory()->create();

    cpcAs($clerk, [], granted: ['fees.claim.verify']);
    expect(fn () => cpcConfirm($claim))->toThrow(AuthorizationException::class);

    // Nor anyone without fees.claim.verify, though they may record payments.
    cpcAs($clerk, [], granted: ['fees.payment.record']);
    expect(fn () => cpcConfirm($claim))->toThrow(AuthorizationException::class)
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0);
});

it('tells every current guardian, and not the student, in the inbox, by push and by email', function (): void {
    ['pema' => $pema, 'deki' => $deki, 'dawa' => $dawa] = cpcSchool();
    $sonam = FeeClaims::guardian('Sonam Dorji', $pema, 'sonam@example.com');
    $gone = FeeClaims::guardian('Ugyen Dorji', $pema, 'ugyen@example.com');
    GuardianStudent::query()->where('guardian_id', $gone->id)->firstOrFail()->forceFill(['ended_at' => now(), 'ended_by_user_id' => User::factory()->create()->id, 'end_reason' => 'Moved away'])->save();
    FeeClaims::guardian('Kinley Wangmo', $dawa, 'kinley@example.com');
    // Deki and Pema herself sign in to the app on a phone each.
    $dekiUser = bindLogin(SubjectKind::Guardian, $deki->id);
    DeviceToken::factory()->create(['user_id' => $dekiUser->id, 'token' => 'deki-phone']);
    $pemaUser = bindLogin(SubjectKind::Student, $pema->id);
    DeviceToken::factory()->create(['user_id' => $pemaUser->id, 'token' => 'pema-phone']);
    $claim = cpcClaim($pema, $deki);

    cpcConfirm($claim);

    $body = 'Nu. 14,000.00 for Pema is confirmed. Receipt RCT-2026-000001.';
    expect(cpcInbox('fees.claim_confirmed'))->toBe(collect([
        "guardian:{$deki->id} Payment confirmed / {$body}",
        "guardian:{$sonam->id} Payment confirmed / {$body}",
    ])->sort()->values()->all())
        ->and(NotificationDelivery::query()->where('type', 'fees.claim_confirmed')->where('channel', Channel::Push)->pluck('recipient_id')->all())->toBe([$deki->id])
        ->and(NotificationDelivery::query()->where('type', 'fees.claim_confirmed')->where('channel', Channel::Email)->orderBy('to_value')->pluck('to_value')->all())->toBe(['deki@example.com', 'sonam@example.com']);

    $row = InboxNotification::query()->where('recipient_id', $deki->id)->sole();
    expect([$row->target_kind, $row->target_id, $row->student_id])->toBe(['fees.claim', $claim->id, $pema->id]);
});

it('writes only an inbox row for a guardian with no email and no login', function (): void {
    ['pema' => $pema] = cpcSchool();
    $tashi = FeeClaims::guardian('Tashi Dorji', $pema);

    $payment = cpcConfirm(cpcClaim($pema, $tashi));

    // Tashi reads it when she signs in later; Deki, with an email, is emailed besides.
    expect(InboxNotification::query()->where('recipient_id', $tashi->id)->get()->map(fn (InboxNotification $n): string => "{$n->type} {$n->body}")->all())
        ->toBe(["fees.claim_confirmed Nu. 14,000.00 for Pema is confirmed. Receipt {$payment->receipt_no}."])
        ->and(NotificationDelivery::query()->where('recipient_id', $tashi->id)->count())->toBe(0)
        ->and(NotificationDelivery::query()->where('type', 'fees.claim_confirmed')->pluck('to_value')->all())->toBe(['deki@example.com']);
});

it('keeps the claim confirmed and frees its number when its payment is voided', function (): void {
    ['school' => $school, 'dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa);
    $payment = cpcConfirm($claim);
    expect(ClaimJournal::firstUse('77290415')?->toDateString())->toBe('2026-11-14');

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(VoidPayment::class)->handle($payment, 'The transfer was reversed');

    expect($claim->fresh()?->status)->toBe(ClaimStatus::Confirmed)
        ->and($claim->fresh()?->fee_payment_id)->toBe($payment->id)
        ->and(ClaimJournal::firstUse('77290415'))->toBeNull();
});

it('names the earliest standing payment when the number stands in two other accounts', function (): void {
    // F6 re-review m3: the later-dated payment is saved first, so only the order by bank date names the earlier one.
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    $second = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $third = app(AddBankAccount::class)->handle('Druk PNB Bank');
    FeePayments::record([[$pema->id, 14_000]], on: '2026-11-12', method: PaymentMethod::BankTransfer, account: $third->id, ref: '77290415');
    $earliest = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-08', method: PaymentMethod::BankTransfer, account: $second->id, ref: '77290415');
    $claim = cpcClaim($dawa);

    $refusal = null;
    try {
        cpcConfirm($claim);
    } catch (FieldError $e) {
        $refusal = $e;
    }

    expect($refusal?->messageKey)->toBe('fees.claim.journal_used_elsewhere')
        ->and($refusal?->replace)->toBe(['receipt' => $earliest->receipt_no, 'date' => '8 Nov 2026']);
});

it('asks about the number only once the claim is locked and still waiting', function (): void {
    // F6 re-review m3: the check runs under the claim's lock, after the waiting check. A claim already rejected whose
    // number stands in another account is answered as not waiting, never as a number used elsewhere.
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', method: PaymentMethod::BankTransfer, account: $other->id, ref: '77290415');
    $rejected = FeePaymentClaim::factory()->rejected()->create([
        'student_id' => $dawa->id, 'sent_by_guardian_id' => Guardian::factory()->create()->id, 'journal_number' => '77290415', 'journal_key' => '77290415',
    ]);

    expect(refusedWith(fn () => cpcConfirm($rejected)))->toBe('form|fees.claim.not_waiting');
});

it('ignores another school\'s payment with the same number', function (): void {
    // F6 re-review m2: the school-wide check is this school's only (SchoolScope, and RLS under it).
    ['dawa' => $dawa] = cpcSchool();
    FeeClaims::takenInAnotherSchool('77290415');
    $claim = cpcClaim($dawa);

    expect(cpcConfirm($claim)->deposit_account_id)->toBe(FeePayments::account())
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Confirmed);
});

it('passes up RecordPayment\'s refusal of an account that takes no payment of the claim\'s kind', function (): void {
    // F4+F5 review minor 6: cash on hand takes no mBoB payment.
    ['dawa' => $dawa] = cpcSchool();
    $claim = cpcClaim($dawa);

    expect(refusedWith(fn () => cpcConfirm($claim, FeePayments::account('1010'))))->toBe('deposit_account_id|fees.payment.deposit_account_kind')
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0);
});

it('posts nothing when another clerk rejects the claim at the same moment', function (): void {
    // F4+F5 review minor 6: confirm and reject take the same single lock, so the confirm waits, then finds it rejected.
    FeeRace::run(function (FeeRace $r): void {
        $pema = Student::query()->findOrFail($r->enrolment('Pema')->student_id);
        $claim = cpcClaim($pema);

        $holder = RaceHolder::start('fees_claim_reject_holder', <<<'PHP'
            $pdo->prepare("select id from fee_payment_claims where id = ? for update")->execute([$c['claim']]);
            $pdo->prepare("update fee_payment_claims set status = 'rejected', reject_reason = 'Not on the statement', checked_by_user_id = ?, checked_at = now() where id = ?")
                ->execute([$c['user'], $c['claim']]);
            echo 'rejected';
            PHP, ['school' => $r->school->id, 'claim' => $claim->id, 'user' => $r->user->id]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => cpcConfirm($claim));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('rejected')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe('form|fees.claim.not_waiting')
            ->and(FeePayment::query()->count())->toBe(0)
            ->and(DB::table('journals')->count())->toBe(0)
            ->and(DB::table('document_counters')->where('counter_key', ReceiptNumbers::COUNTER)->count())->toBe(0);
    });
});

/**
 * A security deposit of Nu. 12,500 for $student by bank transfer into $account (the bank, 1100, when null) with
 * journal number 7729 0415, received on 10 November 2026.
 */
function cpcDeposit(Student $student, ?string $account = null): FeeDeposit
{
    return app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $student->id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-11-10'),
        PaymentMethod::BankTransfer, $account ?? FeePayments::account(), '7729 0415'));
}

it('refuses a number standing on a security deposit into the same account, naming the deposit, and books nothing (merge review I1)', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    $deposit = cpcDeposit($pema);
    $claim = cpcClaim($dawa);

    $refusal = null;
    try {
        cpcConfirm($claim);
    } catch (FieldError $e) {
        $refusal = $e;
    }

    expect($refusal?->field.'|'.$refusal?->messageKey)->toBe('bank_ref|fees.claim.journal_on_deposit')
        ->and($refusal?->message())->toContain($deposit->receipt_no)->toContain('10 Nov 2026')
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0);
});

it('refuses a number standing on a security deposit into another account: one transfer is never booked twice (merge review I1)', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $deposit = cpcDeposit($pema, $other->id);
    $claim = cpcClaim($dawa);

    $refusal = null;
    try {
        cpcConfirm($claim);
    } catch (FieldError $e) {
        $refusal = $e;
    }

    expect($refusal?->field.'|'.$refusal?->messageKey)->toBe('bank_ref|fees.claim.journal_on_deposit')
        ->and($refusal?->message())->toContain($deposit->receipt_no)
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting)
        ->and(FeePayment::query()->count())->toBe(0)
        // The parent's side counts it too: the number's first use is the deposit's day.
        ->and(ClaimJournal::firstUse('77290415')?->toDateString())->toBe('2026-11-10');
});

it('lets a claim be confirmed over a voided security deposit\'s number', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = cpcSchool();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $deposit = cpcDeposit($pema, $other->id);
    $claim = cpcClaim($dawa);
    // The accountant who recorded it voids it the same day.
    app(VoidDeposit::class)->handle($deposit, 'Typed against the wrong family');

    expect(cpcConfirm($claim)->deposit_account_id)->toBe(FeePayments::account())
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Confirmed);
});
