<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\DuplicateBankReference;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Support\ReceiptNumbers;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * Payments at the same moment (design 5.2, 5.3, 5.5; Review Focus 4 and 5), on two real connections (the
 * second-process pattern): two clerks saving one bank journal number, the answers after a rollback (the number freed
 * meanwhile, the form id taken by another payload), two payments for one charge, two siblings' dues runs applying one
 * shared payment's advance, and (C6 review M12) a concession approved against a dues run and two adjustments of one
 * charge. The other side is a RaceHolder doing in SQL what the other Action does, in the same lock order.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Runs $race on FeeRace's committed school with Pema and Karma Dorji, each with a fee enrolment on the monthly plan;
 * the accountant ($user) acting. Cleans up after.
 *
 * @param  Closure(School, User, Enrolment, Enrolment, FeeHead): void  $race
 */
function paymentRace(Closure $race): void
{
    FeeRace::run(fn (FeeRace $r) => $race($r->school, $r->user, $r->enrolment('Pema'), $r->enrolment('Karma'), $r->tuition), ['Pema', 'Karma']);
}

/** Pema's payment as the form submits it: by mBoB into the bank on 12 March, journal number $ref. */
function prInput(Enrolment $enrolment, int $ngultrum, ?string $ref = 'MB-7001', ?string $id = null): RecordPaymentInput
{
    return new RecordPaymentInput($id ?? (string) Str::uuid7(), CarbonImmutable::parse('2026-03-12'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, $ref, null, null,
        [new PaymentLineInput($enrolment->student_id, Money::ngultrum($ngultrum))]);
}

/**
 * The other clerk's payment, saved in SQL as RecordPayment does (the payment, then its line, summing to it), held
 * open: $vars hold `payment`, `student`, `account`, `user`, `ref`, `key` and `receipt`.
 */
const PR_OTHER_CLERK = <<<'PHP'
    $pdo->prepare("insert into fee_payments (id, school_id, receipt_no, received_on, entry_date, method, deposit_account_id, bank_ref, bank_ref_key, amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at) values (?, ?, ?, '2026-03-11', '2026-03-11', 'mbob', ?, ?, ?, 500000, ?, now(), 'other', now(), now())")
        ->execute([$c['payment'], $c['school'], $c['receipt'], $c['account'], $c['ref'], $c['key'], $c['user']]);
    $pdo->prepare("insert into fee_payment_lines (id, school_id, fee_payment_id, student_id, amount, created_at, updated_at) values (?, ?, ?, ?, 500000, now(), now())")
        ->execute([$c['line'], $c['school'], $c['payment'], $c['student']]);
    echo 'saving';
    PHP;

/** @return array<string, string> the other clerk's payment for Karma: Nu. 5,000, receipt RCT-2026-000901 */
function prOtherClerk(School $school, User $user, Enrolment $karma, string $ref, ?string $id = null): array
{
    return [
        'school' => $school->id, 'payment' => $id ?? (string) Str::uuid7(), 'line' => (string) Str::uuid7(), 'student' => $karma->student_id,
        'account' => LedgerChart::account('1100')->id, 'user' => $user->id, 'ref' => $ref, 'key' => str_replace('-', '', $ref), 'receipt' => 'RCT-2026-000901',
    ];
}

it('two clerks, one wins', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema, Enrolment $karma): void {
        // The other clerk saves MB-7001 for Karma and has not committed: this clerk's own check cannot see it.
        $other = prOtherClerk($school, $user, $karma, 'MB-7001');
        $holder = RaceHolder::start('fees_two_clerks_holder', PR_OTHER_CLERK, $other);

        $started = microtime(true);
        try {
            app(RecordPayment::class)->handle(prInput($pema, 14_000, 'mb 7001'));
            $refusal = null;
        } catch (DuplicateBankReference $e) {
            $refusal = $e;
        }
        $waited = microtime(true) - $started;

        // The index made it wait for the other insert, and refused it once that committed: the winner's receipt.
        expect($holder->output())->toBe('saving')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal?->existing->id)->toBe($other['payment'])
            ->and($refusal?->replace)->toBe(['receipt' => 'RCT-2026-000901', 'date' => '11 Mar 2026', 'students' => 'Karma Dorji', 'amount' => 'Nu. 5,000.00', 'recorder' => 'Sonam Wangmo'])
            // Only the winner's payment, and the loser left no journal and no receipt number.
            ->and(FeePayment::query()->pluck('id')->all())->toBe([$other['payment']])
            ->and(DB::table('journals')->count())->toBe(0)
            ->and(DB::table('document_counters')->where('counter_key', ReceiptNumbers::COUNTER)->count())->toBe(0);
    });
});

it('a number the winner\'s payment frees before the loser reads it is answered with save again', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema, Enrolment $karma): void {
        $other = prOtherClerk($school, $user, $karma, 'MB-7001');
        // Between this clerk's rollback and its read of the winner, the winner is voided (C9), in another session.
        $voided = false;
        Event::listen(TransactionRolledBack::class, function () use (&$voided, $school, $other, $user): void {
            if ($voided) {
                return;
            }
            $voided = true;
            $owner = DB::connection('pgsql_owner');
            $owner->transaction(function () use ($owner, $school, $other, $user): void {
                $owner->select("select set_config('app.school_id', ?, true)", [$school->id]);
                $owner->table('fee_payments')->where('id', $other['payment'])->update(['voided_at' => now(), 'voided_by_user_id' => $user->id, 'void_reason' => 'Entered twice']);
            });
        });
        $holder = RaceHolder::start('fees_reference_freed_holder', PR_OTHER_CLERK, $other);

        expect(refusedWith(fn () => app(RecordPayment::class)->handle(prInput($pema, 14_000))))->toBe('bank_ref|fees.payment.reference_freed')
            ->and($holder->output())->toBe('saving')
            ->and($voided)->toBeTrue();

        // Saved again, it is recorded: the voided payment no longer holds the number.
        expect(app(RecordPayment::class)->handle(prInput($pema, 14_000))->bank_ref_key)->toBe('MB7001');
    });
});

it('another payload under the same form id, from another set of students, is refused as changed', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema, Enrolment $karma): void {
        // The same form id saved for Karma (whose fee enrolment this payment does not lock), not yet committed.
        $id = (string) Str::uuid7();
        $holder = RaceHolder::start('fees_same_form_id_holder', PR_OTHER_CLERK, prOtherClerk($school, $user, $karma, 'MB-7002', $id));

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(RecordPayment::class)->handle(prInput($pema, 14_000, 'MB-7003', $id)));

        // The primary key made it wait, then refused it; after the rollback the payment under the id reads as another.
        expect($refusal)->toBe('form|fees.payment.changed')
            ->and(microtime(true) - $started)->toBeGreaterThan(0.5)
            ->and($holder->output())->toBe('saving')
            ->and(FeePayment::query()->whereKey($id)->sole()->bank_ref_key)->toBe('MB7002')
            ->and(DB::table('journals')->count())->toBe(0);
    });
});

it('a form id another school holds is refused as invalid after the rollback', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $school = app(CurrentSchool::class)->require();
    $id = (string) Str::uuid7();
    $other = School::query()->whereKeyNot($school->id)->latest('id')->firstOrFail();
    // The other school's payment under the id (row-level security hides it here), with its line.
    inSchool($other, function () use ($id): void {
        $payment = FeePayment::factory()->create(['id' => $id]);
        FeePaymentLine::factory()->create(['fee_payment_id' => $payment->id, 'student_id' => Student::factory()->create()->id, 'amount' => $payment->amount]);
    });
    ActsInSchool::signedIn($school, User::query()->findOrFail(auth()->id()));

    expect(FeePayment::query()->find($id))->toBeNull()
        ->and(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], id: $id)))->toBe('form|fees.payment.id_invalid')
        ->and(FeePayment::query()->count())->toBe(0);
});

it('a student whose enrolment is voided while the payment waits for it is refused on their line', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema): void {
        // Dawa has no fee enrolment yet, so the payment reads her enrolment FOR SHARE before it makes one; People
        // voids that enrolment meanwhile (holding the row), and commits.
        $dawa = Enrolment::factory()->create(['student_id' => Student::factory()->create(['first_name' => 'Dawa', 'last_name' => 'Dorji'])->id,
            'academic_year_id' => $pema->academic_year_id, 'class_id' => $pema->class_id, 'joined_on' => '2026-03-01']);
        $holder = RaceHolder::start('fees_voided_enrolment_holder', <<<'PHP'
            $pdo->prepare("update enrolments set status = 'void', updated_at = now() where id = ?")->execute([$c['enrolment']]);
            echo 'voiding';
            PHP, ['school' => $school->id, 'enrolment' => $dawa->id]);

        $in = new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-03-12'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, 'MB-7004', null, null,
            [new PaymentLineInput($pema->student_id, Money::ngultrum(14_000)), new PaymentLineInput($dawa->student_id, Money::ngultrum(1_000))]);

        // Refused on Dawa's own line (the second on the form), as a student with no enrolment to take fees for.
        expect(refusedWith(fn () => app(RecordPayment::class)->handle($in)))->toBe('lines.1.student_id|fees.payment.student_not_enrolled')
            ->and($holder->output())->toBe('voiding')
            ->and(FeePayment::query()->count())->toBe(0)
            ->and(FeeEnrolment::query()->where('enrolment_id', $dawa->id)->exists())->toBeFalse();
    });
});

it('two payments for one charge settle it once and put the rest to advance', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema): void {
        app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-03-01'));
        $march = FeeCharge::query()->sole();
        $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();

        // The other clerk records Nu. 14,000 in cash for Pema as RecordPayment does: her fee enrolment locked, then
        // the payment, its line, and March settled, not yet committed.
        $holder = RaceHolder::start('fees_two_payments_holder', <<<'PHP'
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_payments (id, school_id, receipt_no, received_on, entry_date, method, deposit_account_id, amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at) values (?, ?, 'RCT-2026-000901', '2026-03-11', '2026-03-11', 'cash', ?, 1400000, ?, now(), 'other', now(), now())")
                ->execute([$c['payment'], $c['school'], $c['cash'], $c['user']]);
            $pdo->prepare("insert into fee_payment_lines (id, school_id, fee_payment_id, student_id, amount, created_at, updated_at) values (?, ?, ?, ?, 1400000, now(), now())")
                ->execute([$c['line'], $c['school'], $c['payment'], $c['student']]);
            $pdo->prepare("insert into fee_allocations (id, school_id, fee_payment_line_id, fee_charge_id, amount, allocated_on, at_receipt, by_user_id, created_at, updated_at) values (?, ?, ?, ?, 1400000, '2026-03-11', true, ?, now(), now())")
                ->execute([$c['allocation'], $c['school'], $c['line'], $c['charge'], $c['user']]);
            echo 'settling';
            PHP, ['school' => $school->id, 'fee_enrolment' => $fe->id, 'payment' => (string) Str::uuid7(), 'line' => (string) Str::uuid7(), 'allocation' => (string) Str::uuid7(),
            'cash' => LedgerChart::account('1010')->id, 'user' => $user->id, 'student' => $pema->student_id, 'charge' => $march->id]);

        $started = microtime(true);
        $payment = app(RecordPayment::class)->handle(prInput($pema, 14_000));
        $waited = microtime(true) - $started;

        // It waited for the other payment, then found March settled: all of its money is advance.
        expect($holder->output())->toBe('settling')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(FeeAllocation::query()->whereIn('fee_payment_line_id', $payment->lines()->select('id'))->count())->toBe(0)
            ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00')
            ->and(Outstanding::advancePerStudent())->toEqual([$pema->student_id => Money::ngultrum(14_000)]);
    });
});

it('two siblings\' dues runs applying one shared payment\'s advance at once both finish', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema, Enrolment $karma): void {
        foreach ([$pema, $karma] as $enrolment) {
            app(GenerateDues::class)->handle($enrolment->id, CarbonImmutable::parse('2026-03-01'));
        }
        // One transfer of Nu. 40,000 for both: each child's March settled, Nu. 6,000 each held in advance.
        $shared = app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-03-12'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, 'MB-8001', null, null,
            [new PaymentLineInput($pema->student_id, Money::ngultrum(20_000)), new PaymentLineInput($karma->student_id, Money::ngultrum(20_000))]));
        $karmaFe = FeeEnrolment::query()->where('enrolment_id', $karma->id)->sole();

        // Karma's April run, as GenerateDues takes its locks: her fee enrolment, the shared payment (step 6), and,
        // a moment later, the journal counter (step 8). Pema's run holds neither row of hers.
        $holder = RaceHolder::start('fees_sibling_advance_holder', <<<'PHP'
            $pdo->prepare("select set_config('application_name', ?, false)")->execute([$c['name']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->query('select pg_sleep(1)');
            $pdo->prepare("select id from document_counters where counter_key = 'journal' for update")->execute();
            echo 'applying';
            PHP, ['school' => $school->id, 'fee_enrolment' => $karmaFe->id, 'payment' => $shared->id]);

        $started = microtime(true);
        $result = app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-04-01'));
        $waited = microtime(true) - $started;

        // Pema's run waited for the shared payment before the month and the counter, so neither waited on the other
        // in a circle: both finished, and her April took her Nu. 6,000.
        expect($holder->output())->toBe('applying')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($result->charges)->toBe(1)
            ->and(FeeAllocation::query()->where('at_receipt', false)->get()->map(fn (FeeAllocation $a): array => [$a->charge->student_id, $a->amount->format()])->all())
            ->toBe([[$pema->student_id, 'Nu. 6,000.00']]);
    });
});

it('a concession approved while a dues run waits is written with the charge the run makes', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema, Enrolment $karma, FeeHead $tuition): void {
        $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
        $concession = FeeConcession::factory()->create(['fee_enrolment_id' => $fe->id, 'fee_head_id' => $tuition->id, 'submitted_by_user_id' => $user->id]);
        $principal = User::factory()->create();

        // The principal approves it as ApproveConcession does: the fee enrolment, then the concession, held open.
        $holder = RaceHolder::start('fees_approve_against_dues_holder', <<<'PHP'
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare('select id from fee_concessions where id = ? for update')->execute([$c['concession']]);
            $pdo->prepare("update fee_concessions set status = 'approved', decision = 'approved', decided_by_user_id = ?, decided_at = now(), updated_at = now() where id = ?")
                ->execute([$c['principal'], $c['concession']]);
            echo 'approving';
            PHP, ['school' => $school->id, 'fee_enrolment' => $fe->id, 'concession' => $concession->id, 'principal' => $principal->id]);

        try {
            $started = microtime(true);
            $result = app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-03-01'));
            $waited = microtime(true) - $started;

            // The run waited at the fee enrolment, then read the concession as approved: March carries its 25%.
            expect($holder->output())->toBe('approving')
                ->and($waited)->toBeGreaterThan(0.5)
                ->and($result->charges)->toBe(1)
                ->and(FeeConcession::query()->whereKey($concession->id)->sole()->status)->toBe(ConcessionStatus::Approved)
                ->and(FeeChargeAdjustment::query()->get()->map(fn (FeeChargeAdjustment $a): array => [$a->fee_concession_id, $a->amount->format(), $a->by_user_id])->all())
                ->toBe([[$concession->id, 'Nu. 3,500.00', $principal->id]]);
        } finally {
            // The adjustment names the principal: it goes with the school's rows, then the user.
            FeeRace::purge($school);
            $principal->delete();
        }
    });
});

it('two adjustments of one charge at once never take it below nothing', function (): void {
    paymentRace(function (School $school, User $user, Enrolment $pema): void {
        app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-03-01'));
        $march = FeeCharge::query()->sole();

        // Another session cancels Nu. 10,000 of March's Nu. 14,000 (the over-settlement trigger locks her fee
        // enrolment at the insert), not yet committed.
        $holder = RaceHolder::start('fees_two_adjustments_holder', <<<'PHP'
            $pdo->prepare("insert into fee_charge_adjustments (id, school_id, fee_charge_id, kind, amount, effective_on, reason, by_user_id, created_at, updated_at) values (?, ?, ?, 'cancellation', 1000000, '2026-03-01', 'Left early', ?, now(), now())")
                ->execute([$c['adjustment'], $c['school'], $c['charge'], $c['user']]);
            echo 'cancelling';
            PHP, ['school' => $school->id, 'adjustment' => (string) Str::uuid7(), 'charge' => $march->id, 'user' => $user->id]);

        $started = microtime(true);
        try {
            // This session's own cancellation of Nu. 10,000, as the app role.
            Transactions::run(fn () => FeeChargeAdjustment::query()->create([
                'fee_charge_id' => $march->id, 'kind' => AdjustmentKind::Cancellation, 'amount' => Money::ngultrum(10_000),
                'effective_on' => '2026-03-01', 'reason' => 'Entered twice', 'by_user_id' => $user->id,
            ]));
            $error = null;
        } catch (QueryException $e) {
            $error = $e;
        }
        $waited = microtime(true) - $started;

        // The second waited for the first, then saw it: Nu. 20,000 off a Nu. 14,000 charge is refused.
        expect($holder->output())->toBe('cancelling')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($error?->getMessage())->toContain('never settled beyond its amount')
            ->and(FeeChargeAdjustment::query()->count())->toBe(1);
    });
});
