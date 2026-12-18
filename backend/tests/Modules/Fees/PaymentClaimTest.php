<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SendPaymentClaim;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Http\Api\V1\ClaimsController;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\ClaimJournal;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeClaims;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRace;
use Tests\Support\Pdf;
use Tests\Support\RaceHolder;

/*
 * Payment proof from the parent app (F4; P11 to P15): a parent sends a screenshot and the bank's journal number as a
 * claim, which waits for accounts. A journal number is taken once school-wide: a standing web payment by mBoB, MPay or
 * bank transfer into any account, or another waiting claim, holds it, and the refusal names only the date.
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
 * FeePayments::school() (books and fees from 1 March 2026) with Pema and Dawa of two families in V-A: Deki is Pema's
 * parent, Kinley Dawa's. The accountant is signed in.
 *
 * @return array{school: School, accountant: User, pema: Student, dawa: Student, deki: Guardian, kinley: Guardian}
 */
function pcSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $section, 'pema' => $pemaEnrolment] = FeePayments::school();
    $dawaEnrolment = FeeEnrolments::enrol($section, 'Dawa');
    $pema = Student::query()->findOrFail($pemaEnrolment->student_id);
    $dawa = Student::query()->findOrFail($dawaEnrolment->student_id);

    return [
        'school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa,
        'deki' => FeeClaims::guardian('Deki Dorji', $pema), 'kinley' => FeeClaims::guardian('Kinley Wangmo', $dawa),
    ];
}

/** Signs in a parent bound to $guardians, as the app's request would (the tenant middleware's access). */
function pcAs(Guardian ...$guardians): User
{
    $user = User::factory()->create();
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Parent], null, array_values(array_map(fn (Guardian $g): string => $g->id, $guardians)), null, app(PermissionRegistry::class)));

    return $user;
}

function pcBack(School $school, User $accountant): void
{
    ActsInSchool::signedIn($school, $accountant);
}

/** A screenshot as the phone sends it: a PNG made by GD. */
function pcShot(string $name = 'screenshot.png'): UploadedFile
{
    $image = imagecreatetruecolor(400, 800);
    imagefilledrectangle($image, 0, 0, 399, 799, (int) imagecolorallocate($image, 0, 196, 248));
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

/**
 * A claim sent for $student by the signed-in parent: Nu. 14,000 by mBoB, journal 77290415, paid yesterday, unless
 * $input says otherwise.
 *
 * @param  array<string, mixed>  $input
 */
function pcSend(Student $student, array $input = [], ?UploadedFile $shot = null, bool $withShot = true): FeePaymentClaim
{
    return app(SendPaymentClaim::class)->handle($student, $input + [
        'amount' => '14000', 'method' => 'mbob', 'journal_number' => '77290415', 'paid_on' => '2026-11-14',
    ], $withShot ? ($shot ?? pcShot()) : null);
}

/** "field|key" of a FieldError, or "409|code|first_used_on" of the duplicate refusal, or null. */
function pcRefusal(Closure $send): ?string
{
    try {
        return refusedWith($send);
    } catch (Problem $e) {
        return $e->getStatusCode().'|'.$e->problemCode.'|'.json_encode($e->extra);
    }
}

it('stores a waiting claim with the screenshot re-encoded and the sender recorded', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    // The same person is two guardian records of Pema (entered twice): the first by id is the sender.
    $again = FeeClaims::guardian('Deki Dorji', $pema);
    $first = min($deki->id, $again->id);
    pcAs($deki, $again);
    $shot = pcShot();
    $sent = hash_file('sha256', (string) $shot->getRealPath());

    $claim = pcSend($pema, ['journal_number' => ' 7729-0415 ', 'amount' => '14,000.50', 'note' => '  For November.  '], $shot);

    $claim->refresh();
    $file = StoredFile::query()->findOrFail($claim->screenshot_file_id);
    expect($claim->status)->toBe(ClaimStatus::Waiting)
        ->and($claim->student_id)->toBe($pema->id)
        ->and($claim->sent_by_guardian_id)->toBe($first)
        ->and($claim->amount->equals(Money::chhetrum(1_400_050)))->toBeTrue()
        ->and($claim->method)->toBe(PaymentMethod::Mbob)
        ->and($claim->journal_number)->toBe('7729-0415')
        ->and($claim->journal_key)->toBe('77290415')
        ->and($claim->paid_on->toDateString())->toBe('2026-11-14')
        ->and($claim->note)->toBe('For November.')
        ->and($claim->sent_at->toIso8601String())->toBe(now()->toIso8601String())
        ->and($claim->checked_at)->toBeNull()
        ->and($claim->fee_payment_id)->toBeNull()
        ->and($claim->reject_reason)->toBeNull()
        ->and($file->mime)->toBe('image/png')
        ->and($file->path)->toContain('/fees/')
        ->and($file->sha256)->not->toBe($sent)
        ->and($claim->screenshot->is($file))->toBeTrue()
        ->and($claim->student->is($pema))->toBeTrue()
        ->and($claim->sentBy->id)->toBe($first)
        ->and($claim->payment)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'fees.claim.created')->where('subject_id', $claim->id)->count())->toBe(1);
});

it('refuses a method other than mBoB or MPay, an amount that is not positive, and a long note; takes more than is owed', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    pcAs($deki);

    foreach (['cash', 'cheque', 'bank_transfer', 'opening', '', null] as $method) {
        expect(pcRefusal(fn () => pcSend($pema, ['method' => $method])))->toBe('method|fees.claim.method_invalid');
    }
    foreach (['0', '0.00', '-5', 'abc', '', null, '1.234'] as $amount) {
        expect(pcRefusal(fn () => pcSend($pema, ['amount' => $amount])))->toBe('amount|fees.claim.amount_invalid');
    }
    expect(pcRefusal(fn () => pcSend($pema, ['note' => str_repeat('a', 501)])))->toBe('note|fees.claim.note_too_long')
        ->and(FeePaymentClaim::query()->count())->toBe(0);

    // Far more than Pema owes (the rest becomes advance when accounts confirm it), by MPay, with a note of 500.
    $claim = pcSend($pema, ['amount' => '500000', 'method' => 'mpay', 'note' => str_repeat('a', 500)]);
    expect($claim->amount->equals(Money::ngultrum(500_000)))->toBeTrue()
        ->and($claim->method)->toBe(PaymentMethod::Mpay);
});

it('refuses a journal number that is not 5 to 12 digits, and reads 7729-0415 as 77290415', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    pcAs($deki);

    foreach (['1234', '1234567890123', 'MB-12345', '12345a', '١٢٣٤٥', '12.345', '', null, '   ', '12345'.str_repeat('-', 36)] as $typed) {
        expect(pcRefusal(fn () => pcSend($pema, ['journal_number' => $typed])))->toBe('journal_number|fees.claim.journal_invalid');
    }
    expect(FeePaymentClaim::query()->count())->toBe(0);

    $dashed = pcSend($pema, ['journal_number' => '7729-0415']);
    $shortest = pcSend($pema, ['journal_number' => '12345']);
    $longest = pcSend($pema, ['journal_number' => '1234 5678 9012']);
    expect([$dashed->journal_key, $shortest->journal_key, $longest->journal_key])->toBe(['77290415', '12345', '123456789012'])
        ->and($longest->journal_number)->toBe('1234 5678 9012');
});

it('refuses a paid date in the future, more than 120 days ago, or before the books start', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    pcAs($deki);

    expect(pcRefusal(fn () => pcSend($pema, ['paid_on' => '2026-11-16'])))->toBe('paid_on|fees.claim.paid_on_future')
        ->and(pcRefusal(fn () => pcSend($pema, ['paid_on' => '2026-07-17'])))->toBe('paid_on|fees.claim.paid_on_too_old')
        ->and(pcRefusal(fn () => pcSend($pema, ['paid_on' => '15/11/2026'])))->toBe('paid_on|fees.claim.paid_on_invalid')
        ->and(pcRefusal(fn () => pcSend($pema, ['paid_on' => null])))->toBe('paid_on|fees.claim.paid_on_invalid')
        ->and(pcRefusal(fn () => pcSend($pema, ['paid_on' => '2026-11-15', 'journal_number' => '11111'])))->toBeNull()
        ->and(pcRefusal(fn () => pcSend($pema, ['paid_on' => '2026-07-18', 'journal_number' => '22222'])))->toBeNull();

    // Six weeks after the books start (1 March 2026): a day before them is inside 120 days but refused.
    Carbon::setTestNow('2026-04-15 10:00:00');
    expect(pcRefusal(fn () => pcSend($pema, ['paid_on' => '2026-02-28', 'journal_number' => '33333'])))->toBe('paid_on|fees.claim.paid_before_books')
        ->and(pcRefusal(fn () => pcSend($pema, ['paid_on' => '2026-03-01', 'journal_number' => '33333'])))->toBeNull();
});

it('refuses a journal number on a standing web payment into any bank account, naming only the date', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa, 'kinley' => $kinley] = pcSchool();
    // Review Focus 2: Pema's family paid on the web, by transfer into another bank account, as 77290415.
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', method: PaymentMethod::BankTransfer, account: $other->id, ref: '77290415');
    FeePayments::record([[$pema->id, 1_000]], on: '2026-11-11', method: PaymentMethod::Mpay, ref: '55555 66');
    pcAs($kinley);

    // Typed with a space, by another family: refused, with the date only.
    try {
        pcSend($dawa, ['journal_number' => '7729 0415']);
        $refusal = null;
    } catch (Problem $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(Problem::class);
    assert($refusal instanceof Problem);
    $body = (string) $refusal->toResponse()->getContent();
    $detail = json_decode($body, true);
    $named = array_filter(['Pema', $payment->receipt_no, '14000', '14,000'], fn (string $secret): bool => str_contains($body, $secret));
    expect($refusal->getStatusCode())->toBe(409)
        ->and($refusal->problemCode)->toBe(ProblemCodes::FEES_DUPLICATE_JOURNAL_NUMBER)
        ->and($refusal->extra)->toBe(['first_used_on' => '2026-11-10'])
        ->and(is_array($detail) ? $detail['detail'] : null)->toBe('This journal number was already used on 10 Nov 2026. Check the number on your mBoB or MPay screenshot.')
        ->and($named)->toBe([])
        ->and(pcRefusal(fn () => pcSend($dawa, ['journal_number' => '555-5566', 'method' => 'mpay'])))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-11"}')
        ->and(FeePaymentClaim::query()->count())->toBe(0)
        ->and(StoredFile::query()->count())->toBe(0);

    // The rule reads the key alone: the payment's own account, or none, makes no difference.
    pcBack($school, $accountant);
    expect(ClaimJournal::firstUse('77290415')?->toDateString())->toBe('2026-11-10')
        ->and(ClaimJournal::firstUse('77290416'))->toBeNull();
});

it('refuses a journal number on another family\'s waiting claim, naming only the date', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa, 'deki' => $deki, 'kinley' => $kinley] = pcSchool();
    // Sent at 8 pm UTC on 12 November: the 13th in Thimphu, the school's day.
    Carbon::setTestNow('2026-11-12 20:00:00');
    pcAs($kinley);
    pcSend($dawa, ['journal_number' => '77290415', 'paid_on' => '2026-11-12']);

    Carbon::setTestNow('2026-11-15 10:00:00');
    pcAs($deki);

    expect(pcRefusal(fn () => pcSend($pema, ['journal_number' => '7729-0415'])))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-13"}')
        ->and(FeePaymentClaim::query()->count())->toBe(1);

    // The family's own second try is refused the same way: one waiting claim per number.
    pcAs($kinley);
    expect(pcRefusal(fn () => pcSend($dawa, ['journal_number' => '77290415'])))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-13"}');

    // A web payment of an earlier bank date with the number too: the earlier of the two is named.
    pcBack($school, $accountant);
    FeePayments::record([[$pema->id, 14_000]], on: '2026-11-09', ref: '77290415');
    pcAs($deki);
    expect(pcRefusal(fn () => pcSend($pema, ['journal_number' => '77290415'])))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-09"}');
});

it('takes a number whose payment was voided or whose claim was rejected', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa, 'deki' => $deki, 'kinley' => $kinley] = pcSchool();
    $voided = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: '77290415');
    app(VoidPayment::class)->handle($voided, 'Entered against the wrong family');
    FeePaymentClaim::factory()->rejected()->create(['student_id' => $dawa->id, 'sent_by_guardian_id' => $kinley->id, 'journal_number' => '88880001', 'journal_key' => '88880001']);
    // A confirmed claim holds its number through its payment, and frees it when that payment is voided.
    $confirmedPayment = FeePayments::record([[$pema->id, 1_000]], on: '2026-11-11', ref: '99990001');
    FeePaymentClaim::factory()->confirmed($confirmedPayment)->create(['student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '99990001', 'journal_key' => '99990001']);
    pcAs($deki);

    expect(pcRefusal(fn () => pcSend($pema, ['journal_number' => '7729 0415'])))->toBeNull()
        ->and(pcRefusal(fn () => pcSend($pema, ['journal_number' => '8888-0001'])))->toBeNull()
        ->and(pcRefusal(fn () => pcSend($pema, ['journal_number' => '99990001'])))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-11"}');

    pcBack($school, $accountant);
    app(VoidPayment::class)->handle($confirmedPayment, 'The transfer bounced');
    pcAs($deki);
    expect(pcRefusal(fn () => pcSend($pema, ['journal_number' => '99990001'])))->toBeNull()
        ->and(FeePaymentClaim::query()->where('status', 'waiting')->count())->toBe(3);
});

it('does not refuse a number used only by a cheque', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', method: PaymentMethod::Cheque, ref: '77290415');
    FeePayments::record([[$pema->id, 500]], on: '2026-11-10', method: PaymentMethod::Cash, ref: null);
    pcAs($deki);

    expect(pcRefusal(fn () => pcSend($pema, ['journal_number' => '77290415'])))->toBeNull();
});

it('refuses a second waiting claim with the same number sent at the same moment', function (): void {
    $parent = null;

    try {
        FeeRace::run(function (FeeRace $r) use (&$parent): void {
            $pema = Student::query()->findOrFail($r->enrolment('Pema')->student_id);
            $karma = Student::query()->findOrFail($r->enrolment('Karma')->student_id);
            $deki = FeeClaims::guardian('Deki Dorji', $pema);
            $kinley = FeeClaims::guardian('Kinley Wangmo', $karma);
            $shot = StoredFile::factory()->create();

            // Another phone's claim for Karma with the same number, sent and not yet committed.
            $holder = RaceHolder::start('fees_claim_journal_holder', <<<'PHP'
                $pdo->prepare("insert into fee_payment_claims (id, school_id, student_id, sent_by_guardian_id, amount, method, journal_number, journal_key, paid_on, screenshot_file_id, status, sent_at, created_at, updated_at) values (gen_random_uuid(), ?, ?, ?, 1400000, 'mbob', '77290415', '77290415', '2026-11-14', ?, 'waiting', ?, now(), now())")
                    ->execute([$c['school'], $c['student'], $c['guardian'], $c['file'], $c['sent_at']]);
                echo 'sent';
                PHP, ['school' => $r->school->id, 'student' => $karma->id, 'guardian' => $kinley->id, 'file' => $shot->id, 'sent_at' => now()->toIso8601String()]);

            // Deki's phone, through the route's own code: the number is free when read, and taken when saved.
            $parent = pcAs($deki);
            $request = Request::create('/claims', 'POST', ['id' => (string) Str::uuid7(), 'amount' => '14000', 'method' => 'mbob', 'journal_number' => '7729 0415', 'paid_on' => '2026-11-14'], [], ['screenshot' => pcShot()]);
            $started = microtime(true);
            try {
                app(ClaimsController::class)->store($request, $r->school, $pema, app(SendPaymentClaim::class));
                $refusal = null;
            } catch (Problem $e) {
                $refusal = $e;
            }
            $waited = microtime(true) - $started;

            expect($holder->output())->toBe('sent')
                ->and($waited)->toBeGreaterThan(0.5)
                ->and($refusal?->getStatusCode())->toBe(409)
                ->and($refusal?->problemCode)->toBe(ProblemCodes::FEES_DUPLICATE_JOURNAL_NUMBER)
                ->and($refusal?->extra)->toBe(['first_used_on' => '2026-11-15'])
                ->and(FeePaymentClaim::query()->pluck('student_id')->all())->toBe([$karma->id])
                // Deki's screenshot went with her refused claim.
                ->and(StoredFile::query()->pluck('id')->all())->toBe([$shot->id]);
        }, ['Pema', 'Karma']);
    } finally {
        $parent?->delete();
    }
});

it('refuses a claim without a screenshot and a PDF given as one', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    pcAs($deki);

    expect(pcRefusal(fn () => pcSend($pema, withShot: false)))->toBe('screenshot|fees.claim.screenshot_required')
        ->and(pcRefusal(fn () => pcSend($pema, shot: UploadedFile::fake()->createWithContent('screenshot.jpg', Pdf::bytes('bank slip')))))->toBe('screenshot|files.not_an_image')
        ->and(FeePaymentClaim::query()->count())->toBe(0)
        ->and(StoredFile::query()->count())->toBe(0);

    // The journal number is checked first: a duplicate with no screenshot is the duplicate.
    pcSend($pema);
    expect(pcRefusal(fn () => pcSend($pema, withShot: false)))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-15"}');
});

it('freezes a claim once it is checked', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    $waiting = FeePaymentClaim::factory()->create(['student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id]);
    $rejected = FeePaymentClaim::factory()->rejected()->create(['student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id]);

    // A waiting claim is still the accountant's to check; a checked one never changes again, for the app role.
    $waiting->forceFill(['note' => 'Seen'])->save();
    expect($waiting->refresh()->note)->toBe('Seen');

    // Nor is the payment it stands on (m2, P123) set afterwards; and only a rejected claim may name one.
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: '11110001');
    expect(fn () => DB::transaction(fn () => DB::table('fee_payment_claims')->where('id', $waiting->id)->update(['recorded_payment_id' => $payment->id])))
        ->toThrow(QueryException::class, 'recorded_when_rejected');

    foreach ([['reject_reason' => 'Another reason'], ['status' => 'waiting', 'checked_at' => null, 'checked_by_user_id' => null, 'reject_reason' => null], ['note' => 'Changed'], ['recorded_payment_id' => $payment->id]] as $change) {
        $refused = false;
        try {
            DB::transaction(fn () => DB::table('fee_payment_claims')->where('id', $rejected->id)->update($change));
        } catch (QueryException $e) {
            $refused = str_contains($e->getMessage(), 'fee_payment_claims_freeze');
        }
        expect($refused)->toBeTrue('changed '.implode(', ', array_keys($change)));
    }
    expect($rejected->refresh()->status)->toBe(ClaimStatus::Rejected);
});

it('reads the waiting claims before the payments, so a confirm committing between the two reads is never missed by both', function (): void {
    // Review F4+F5 minor 1: under READ COMMITTED each statement sees its own snapshot. Claims first: a confirm that
    // commits after the claims read left its claim waiting there; one that commits before it shows its payment next.
    pcSchool();
    DB::flushQueryLog();
    DB::enableQueryLog();
    ClaimJournal::firstUse('77290415');
    DB::disableQueryLog();

    $reads = collect(DB::getQueryLog())->map(fn (array $q): ?string => match (true) {
        str_contains($q['query'], '"fee_payment_claims"') => 'claims',
        str_contains($q['query'], '"fee_payments"') => 'payments',
        default => null,
    })->filter()->values()->all();

    expect($reads)->toBe(['claims', 'payments']);
});

it('ignores another school\'s payment and waiting claim with the same number', function (): void {
    ['pema' => $pema, 'deki' => $deki] = pcSchool();
    FeeClaims::takenInAnotherSchool('77290415');

    pcAs($deki);

    expect(ClaimJournal::firstUse('77290415'))->toBeNull()
        ->and(pcSend($pema)->status)->toBe(ClaimStatus::Waiting);
});

/** The 409 detail $send is refused with, or null when it is not refused so. */
function pcDetail(Closure $send): ?string
{
    try {
        $send();
    } catch (Problem $e) {
        $body = json_decode((string) $e->toResponse()->getContent(), true);

        return is_array($body) && is_string($body['detail'] ?? null) ? $body['detail'] : null;
    }

    return null;
}

it('tells a parent who sent proof with the number already to call accounts, and nobody else', function (): void {
    ['pema' => $pema, 'dawa' => $dawa, 'deki' => $deki, 'kinley' => $kinley] = pcSchool();
    // Deki is the parent of Dawa too: one transfer paid for both (review I3, P106).
    GuardianStudent::factory()->create(['guardian_id' => $deki->id, 'student_id' => $dawa->id, 'is_primary' => false]);
    $tashi = FeeClaims::guardian('Tashi Dorji', $pema);
    pcAs($deki);
    pcSend($pema, ['journal_number' => '77290415', 'paid_on' => '2026-11-14']);
    $own = 'You already sent proof with this number. If one transfer paid for more than one child, call accounts.';
    $generic = 'This journal number was already used on 15 Nov 2026. Check the number on your mBoB or MPay screenshot.';

    // Her own proof holds it: the same code and date, and words that say what to do.
    expect(pcRefusal(fn () => pcSend($dawa, ['journal_number' => '7729 0415'])))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-15"}')
        ->and(pcDetail(fn () => pcSend($dawa, ['journal_number' => '7729 0415'])))->toBe($own)
        ->and(pcDetail(fn () => pcSend($pema, ['journal_number' => '77290415'])))->toBe($own);

    // Pema's other parent, another guardian record, and another family: the plain refusal, naming nobody.
    pcAs($tashi);
    expect(pcDetail(fn () => pcSend($pema, ['journal_number' => '77290415'])))->toBe($generic);
    pcAs($kinley);
    expect(pcDetail(fn () => pcSend($dawa, ['journal_number' => '77290415'])))->toBe($generic)
        ->and(FeePaymentClaim::query()->count())->toBe(1);
});

it('answers a save that broke the waiting-number index as the check would, and rethrows anything else', function (): void {
    ['pema' => $pema, 'deki' => $deki, 'kinley' => $kinley] = pcSchool();
    FeePaymentClaim::factory()->create(['student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '77290415', 'journal_key' => '77290415']);
    $action = app(SendPaymentClaim::class);
    $broke = fn (?string $index): UniqueConstraintViolationException => (new UniqueConstraintViolationException('pgsql', 'insert', [], new RuntimeException('duplicate')))->setIndex($index);
    $mine = new FeePaymentClaim(['journal_key' => '77290415']);
    $free = new FeePaymentClaim(['journal_key' => '77290416']);
    $rethrown = function (Closure $refuse): ?string {
        try {
            $refuse();
        } catch (UniqueConstraintViolationException $e) {
            return $e->index ?? 'none';
        }

        return null;
    };

    // Another index, or no claim: the save's own failure stands.
    pcAs($deki);
    expect($rethrown(fn () => $action->refuseTaken($broke('other_index'), $mine)))->toBe('other_index')
        ->and($rethrown(fn () => $action->refuseTaken($broke(SendPaymentClaim::WAITING_JOURNAL_ONCE), null)))->toBe(SendPaymentClaim::WAITING_JOURNAL_ONCE)
        // The other claim was rejected in between: nothing to name.
        ->and($rethrown(fn () => $action->refuseTaken($broke(SendPaymentClaim::WAITING_JOURNAL_ONCE), $free)))->toBe(SendPaymentClaim::WAITING_JOURNAL_ONCE);

    // The number is held: Deki is told it is her own proof; Kinley gets the plain refusal.
    expect(pcDetail(fn () => $action->refuseTaken($broke(SendPaymentClaim::WAITING_JOURNAL_ONCE), $mine)))->toBe('You already sent proof with this number. If one transfer paid for more than one child, call accounts.');
    pcAs($kinley);
    expect(pcRefusal(fn () => $action->refuseTaken($broke(SendPaymentClaim::WAITING_JOURNAL_ONCE), $mine)))->toBe('409|fees.duplicate_journal_number|{"first_used_on":"2026-11-15"}')
        ->and(pcDetail(fn () => $action->refuseTaken($broke(SendPaymentClaim::WAITING_JOURNAL_ONCE), $mine)))->toBe('This journal number was already used on 15 Nov 2026. Check the number on your mBoB or MPay screenshot.');
});
