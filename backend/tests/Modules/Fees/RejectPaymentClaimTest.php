<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ConfirmPaymentClaim;
use App\Modules\Fees\Actions\RejectPaymentClaim;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Http\Api\V1\Resources\ClaimResource;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Queries\ClaimJournal;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeClaims;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * Accounts reject a parent's payment proof that does not match the bank (F5; P36, P22): with a reason the parent
 * reads, the child's guardians told, and the journal number free for the corrected claim.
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
 * FeePayments::school() (the accountant signed in) with Pema, whose primary guardian Deki Dorji has an email and the
 * app on a phone, and whose other guardian Tashi Dorji has neither.
 *
 * @return array{school: School, accountant: User, pema: Student, deki: Guardian, tashi: Guardian}
 */
function rpcSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'pema' => $enrolment] = FeePayments::school();
    $pema = Student::query()->findOrFail($enrolment->student_id);
    $deki = FeeClaims::guardian('Deki Dorji', $pema, 'deki@example.com');
    $tashi = FeeClaims::guardian('Tashi Dorji', $pema, null);
    DeviceToken::factory()->create(['user_id' => bindLogin(SubjectKind::Guardian, $deki->id)->id, 'token' => 'deki-phone']);

    return ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'deki' => $deki, 'tashi' => $tashi];
}

/** A waiting claim for $student sent by $sender: Nu. 14,000 by mBoB, journal 7729 0415. */
function rpcClaim(Student $student, Guardian $sender): FeePaymentClaim
{
    return FeePaymentClaim::factory()->create([
        'student_id' => $student->id, 'sent_by_guardian_id' => $sender->id, 'journal_number' => '7729 0415', 'journal_key' => '77290415',
    ]);
}

function rpcReject(FeePaymentClaim $claim, string $reason = 'The journal number is not on the bank statement.'): void
{
    app(RejectPaymentClaim::class)->handle($claim, $reason);
}

it('rejects with a reason, tells the guardians and frees the journal number', function (): void {
    ['accountant' => $accountant, 'pema' => $pema, 'deki' => $deki, 'tashi' => $tashi] = rpcSchool();
    $claim = rpcClaim($pema, $deki);
    expect(ClaimJournal::firstUse('77290415'))->not->toBeNull();
    Carbon::setTestNow('2026-11-15 11:30:00');

    rpcReject($claim, '  The journal number is not on the bank statement.  ');

    $claim->refresh();
    expect($claim->status)->toBe(ClaimStatus::Rejected)
        ->and($claim->reject_reason)->toBe('The journal number is not on the bank statement.')
        ->and($claim->checked_by_user_id)->toBe($accountant->id)
        ->and($claim->checked_at?->toIso8601String())->toBe('2026-11-15T11:30:00+00:00')
        ->and($claim->fee_payment_id)->toBeNull()
        ->and(FeePayment::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'fees.claim.rejected')->sole()->subject_id)->toBe($claim->id);

    // Each current guardian, in the inbox; by push and email where they have them.
    $body = 'Accounts could not match Nu. 14,000.00 (journal 7729 0415) for Pema: The journal number is not on the bank statement. Check the journal number and send it again, or call accounts.';
    expect(InboxNotification::query()->where('type', 'fees.claim_rejected')->orderBy('recipient_id')->get()
        ->map(fn (InboxNotification $n): array => [$n->recipient_id, $n->title, $n->body, $n->target_kind, $n->target_id, $n->student_id])->all())
        ->toBe(collect([
            [$deki->id, 'Payment proof not matched', $body, 'fees.claim', $claim->id, $pema->id],
            [$tashi->id, 'Payment proof not matched', $body, 'fees.claim', $claim->id, $pema->id],
        ])->sortBy(0)->values()->all())
        ->and(NotificationDelivery::query()->where('type', 'fees.claim_rejected')->orderBy('channel')->get()
            ->map(fn (NotificationDelivery $d): array => [$d->channel, $d->recipient_id])->all())
        ->toBe([[Channel::Email, $deki->id], [Channel::Push, $deki->id]]);

    // The number is free again: the family sends the corrected claim with it.
    expect(ClaimJournal::firstUse('77290415'))->toBeNull();
    $again = rpcClaim($pema, $deki);
    expect($again->status)->toBe(ClaimStatus::Waiting);
});

it('refuses an empty reason, a checked claim and the sender\'s own claim', function (): void {
    ['accountant' => $accountant, 'pema' => $pema, 'deki' => $deki, 'tashi' => $tashi] = rpcSchool();
    $claim = rpcClaim($pema, $deki);

    // A reason of 3 to 500 characters once trimmed.
    foreach (['', '   ', ' ab ', str_repeat('a', 501)] as $reason) {
        expect(refusedWith(fn () => rpcReject($claim, $reason)))->toBe('reason|fees.claim.reason_required');
    }
    expect($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);

    rpcReject($claim, ' abc ');
    expect($claim->fresh()?->reject_reason)->toBe('abc');
    $long = rpcClaim($pema, $tashi);
    rpcReject($long, str_repeat('a', 500));
    expect($long->fresh()?->reject_reason)->toBe(str_repeat('a', 500));

    // Checked already: rejected, or confirmed.
    $confirmed = FeePaymentClaim::factory()->confirmed(FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10'))->create(['student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id]);
    expect(refusedWith(fn () => rpcReject($claim)))->toBe('form|fees.claim.not_waiting')
        ->and(refusedWith(fn () => rpcReject($confirmed)))->toBe('form|fees.claim.not_waiting')
        ->and($claim->fresh()?->reject_reason)->toBe('abc');

    // The accountant is Deki herself: her own claim is checked by someone else, whatever the reason.
    $own = rpcClaim($pema, $deki);
    Auth::guard('web')->setUser($accountant);
    app()->instance(AccessContext::class, new AccessContext($accountant->id, [Role::Accountant, Role::Parent], null, [$deki->id], null, app(PermissionRegistry::class)));
    expect(refusedWith(fn () => rpcReject($own)))->toBe('form|fees.claim.own')
        ->and(refusedWith(fn () => rpcReject($own, '')))->toBe('form|fees.claim.own')
        ->and($own->fresh()?->status)->toBe(ClaimStatus::Waiting);

    // Rejecting needs fees.claim.verify only; without it, nothing.
    app()->instance(AccessContext::class, new AccessContext($accountant->id, [], null, [], null, app(PermissionRegistry::class), ['fees.claim.verify']));
    rpcReject($own);
    $last = rpcClaim($pema, $tashi);
    app()->instance(AccessContext::class, new AccessContext($accountant->id, [], null, [], null, app(PermissionRegistry::class), ['fees.payment.record']));
    expect(fn () => rpcReject($last))->toThrow(AuthorizationException::class)
        ->and($own->fresh()?->status)->toBe(ClaimStatus::Rejected)
        ->and($last->fresh()?->status)->toBe(ClaimStatus::Waiting);
});

it('refuses a clerk bound to the sending guardian though their link to the child has ended', function (): void {
    // F4+F5 review minor 6: the reject side of P73.
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'deki' => $deki] = rpcSchool();
    $claim = rpcClaim($pema, $deki);
    bindLogin(SubjectKind::Guardian, $deki->id, $accountant);
    GuardianStudent::query()->where('guardian_id', $deki->id)->firstOrFail()->forceFill(['ended_at' => now(), 'ended_by_user_id' => $accountant->id, 'end_reason' => 'Moved away'])->save();
    $access = ActsInSchool::signedIn($school, $accountant);

    expect($access->guardianIds)->toBe([])
        ->and(refusedWith(fn () => rpcReject($claim)))->toBe('form|fees.claim.own')
        ->and($claim->fresh()?->status)->toBe(ClaimStatus::Waiting);
});

it('ends the reason with a full stop in the notice only when the clerk left it off', function (string $typed, string $shown): void {
    // F5-m1: the notice goes on "Check the journal number...", so the reason must end as a sentence. What is kept is
    // the reason as typed (trimmed), which the queue, the app and the audit show.
    ['pema' => $pema, 'deki' => $deki] = rpcSchool();
    $claim = rpcClaim($pema, $deki);

    rpcReject($claim, $typed);

    expect($claim->fresh()?->reject_reason)->toBe(trim($typed))
        ->and(InboxNotification::query()->where('type', 'fees.claim_rejected')->where('recipient_id', $deki->id)->sole()->body)
        ->toBe("Accounts could not match Nu. 14,000.00 (journal 7729 0415) for Pema: {$shown} Check the journal number and send it again, or call accounts.");
})->with([
    'no full stop' => ['Not on the statement', 'Not on the statement.'],
    'a full stop' => ['Not on the statement.', 'Not on the statement.'],
    'a question' => ['  Which account? ', 'Which account?'],
    'an exclamation' => ['Wrong amount!', 'Wrong amount!'],
]);

it('tells the family their payment is already recorded when its number stands on a payment for the child', function (): void {
    ['pema' => $pema, 'deki' => $deki, 'tashi' => $tashi] = rpcSchool();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    // The office typed the payment in while the proof waited (review I2, P105): into another account, by its number.
    $web = FeePayments::record([[$pema->id, 14_000]], account: $other->id, on: '2026-11-14', ref: '7729-0415');
    $claim = rpcClaim($pema, $deki);

    rpcReject($claim, 'Already recorded');

    // Still rejected with the clerk's reason, and the payment it stands on kept with it (m2, P123); the family is told
    // it is in, with the receipt and the clerk's reason, and not to send again.
    $claim->refresh();
    $body = "Your payment for Pema (journal 7729 0415) is already recorded: Nu. 14,000.00 on receipt {$web->receipt_no}. Accounts said: Already recorded.";
    expect($claim->status)->toBe(ClaimStatus::Rejected)
        ->and($claim->reject_reason)->toBe('Already recorded')
        ->and($claim->recorded_payment_id)->toBe($web->id)
        ->and($claim->fee_payment_id)->toBeNull()
        ->and(FeePayment::query()->count())->toBe(1)
        ->and(InboxNotification::query()->where('type', 'fees.claim_rejected')->get()
            ->map(fn (InboxNotification $n): array => [$n->recipient_id, $n->title, $n->body])->sortBy(0)->values()->all())
        ->toBe(collect([[$deki->id, 'Payment already recorded', $body], [$tashi->id, 'Payment already recorded', $body]])->sortBy(0)->values()->all());
});

it('names the amount recorded for the child, not the amount claimed, with the clerk\'s reason', function (): void {
    // Phase F re-review m1: the parent claimed Nu. 14,000; the bank line was Nu. 1,400, and the office recorded that,
    // in one payment with Karma's Nu. 600. The notice gives Pema's line (1,400), never the claim's 14,000 nor the
    // payment's 2,000, which would tell of another child's money.
    ['pema' => $pema, 'deki' => $deki] = rpcSchool();
    $karma = Student::query()->findOrFail(FeeEnrolments::enrol(Section::query()->firstOrFail(), 'Karma')->student_id);
    $web = FeePayments::record([[$pema->id, 1_400], [$karma->id, 600]], on: '2026-11-14', ref: '77290415');
    $claim = rpcClaim($pema, $deki);

    rpcReject($claim, 'The bank shows Nu. 1,400, not 14,000');

    expect($claim->fresh()?->recorded_payment_id)->toBe($web->id)
        ->and(FeePayment::query()->count())->toBe(1)
        ->and(InboxNotification::query()->where('type', 'fees.claim_rejected')->where('recipient_id', $deki->id)->sole()->body)
        ->toBe("Your payment for Pema (journal 7729 0415) is already recorded: Nu. 1,400.00 on receipt {$web->receipt_no}. Accounts said: The bank shows Nu. 1,400, not 14,000.");
});

it('keeps the recorded payment on the claim when that payment is voided just after, and the app reads a plain rejection (Phase G review M9, P125)', function (): void {
    // recordedFor reads the payment without a lock, so a void may commit just after the rejection: the claim keeps the
    // payment (its freeze trigger), the notice already said "already recorded", and nothing is posted by the claim.
    ['pema' => $pema, 'deki' => $deki] = rpcSchool();
    $web = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-14', ref: '77290415');
    $claim = rpcClaim($pema, $deki);

    rpcReject($claim, 'Already recorded');
    app(VoidPayment::class)->handle($web, 'Entered against the wrong number');

    $claim->refresh();
    expect($claim->recorded_payment_id)->toBe($web->id)
        ->and($claim->fee_payment_id)->toBeNull()
        ->and($web->fresh()?->voided_at)->not->toBeNull()
        ->and(FeePayment::query()->count())->toBe(1)
        ->and((new ClaimResource($claim))->toArray(request()))->toMatchArray(['status' => 'rejected', 'receipt_no' => null, 'payment_voided' => false, 'reject_reason' => 'Already recorded'])
        ->and(InboxNotification::query()->where('type', 'fees.claim_rejected')->where('recipient_id', $deki->id)->sole()->title)->toBe('Payment already recorded');
});

it('keeps the not-matched notice when the number stands only on a voided payment or on another child\'s payment', function (): void {
    ['pema' => $pema, 'deki' => $deki] = rpcSchool();
    $karma = Student::query()->findOrFail(FeeEnrolments::enrol(Section::query()->firstOrFail(), 'Karma')->student_id);
    // A payment for Pema with the number, voided; and one for Karma alone with the next number.
    $voided = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-14', ref: '77290415');
    app(VoidPayment::class)->handle($voided, 'Entered twice');
    FeePayments::record([[$karma->id, 14_000]], on: '2026-11-14', ref: '77290416');
    $first = rpcClaim($pema, $deki);
    $second = FeePaymentClaim::factory()->create(['student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '77290416', 'journal_key' => '77290416']);

    rpcReject($first, 'Voided');
    rpcReject($second, 'For Karma');

    expect($first->fresh()?->recorded_payment_id)->toBeNull()
        ->and($second->fresh()?->recorded_payment_id)->toBeNull();
    expect(InboxNotification::query()->where('recipient_id', $deki->id)->orderBy('created_at')->orderBy('id')->pluck('title')->all())
        ->toBe(['Payment proof not matched', 'Payment proof not matched']);
});

it('needs a school to confirm or reject, before anything else is asked', function (): void {
    ['accountant' => $accountant, 'pema' => $pema, 'deki' => $deki] = rpcSchool();
    $own = rpcClaim($pema, $deki);
    // The clerk is Deki herself, which would be refused as her own claim: without a school, the school is asked first.
    Auth::guard('web')->setUser($accountant);
    app()->instance(AccessContext::class, new AccessContext($accountant->id, [Role::Accountant, Role::Parent], null, [$deki->id], null, app(PermissionRegistry::class)));
    app(CurrentSchool::class)->clear();

    expect(fn () => rpcReject($own))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(ConfirmPaymentClaim::class)->handle($own, (string) Str::uuid7()))->toThrow(MissingSchoolContext::class);
});
