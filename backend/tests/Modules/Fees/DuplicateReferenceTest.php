<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\DuplicateFinding;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\DuplicateWarning;
use App\Modules\Ledger\Actions\AddBankAccount;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeClaims;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * The duplicate journal number check as the form asks it on leaving the field (design 5.2): the first receipt for a
 * number already standing on that account, which the save would refuse; and warnings that refuse nothing, for the
 * number on another account, on a voided payment, or on that account where either payment is a cheque (R6). The
 * unique index stays the real check.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The finding's warnings as [kind, receipt, message].
 *
 * @return list<array{string, string, string}>
 */
function drWarnings(DuplicateFinding $finding): array
{
    return array_map(fn (DuplicateWarning $w): array => [$w->kind->value, $w->document->receipt_no, $w->message()], $finding->warnings);
}

it('shows the first receipt for a number already used on that account', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $first = FeePayments::record([[$pema->student_id, 14_000]], ref: 'MB-1001');
    $bank = FeePayments::account();

    // Typed another way: the same key on the same account is the refusal the save would give, with the first receipt.
    $finding = DuplicateReference::lookup($bank, PaymentMethod::Mbob, ' mb 10-01 ');
    expect($finding->refusal?->existing->id)->toBe($first->id)
        ->and($finding->refusal?->field)->toBe('bank_ref')
        ->and($finding->refusal?->messageKey)->toBe('fees.payment.duplicate_reference')
        ->and($finding->refusal?->replace)->toBe(['receipt' => 'RCT-2026-000001', 'date' => '12 Mar 2026', 'students' => 'Pema Dorji', 'amount' => 'Nu. 14,000.00', 'recorder' => $accountant->display_name])
        ->and($finding->warnings)->toBe([])
        ->and($finding->isClear())->toBeFalse();

    // MPay and a bank transfer are refused the same way; a number not used, nothing typed, or cash: clear.
    expect(DuplicateReference::lookup($bank, PaymentMethod::BankTransfer, 'MB1001')->refusal?->existing->id)->toBe($first->id)
        ->and(DuplicateReference::lookup($bank, PaymentMethod::Mbob, 'MB-1002')->isClear())->toBeTrue()
        ->and(DuplicateReference::lookup($bank, PaymentMethod::Mbob, ' - ')->isClear())->toBeTrue()
        ->and(DuplicateReference::lookup($bank, PaymentMethod::Cash, 'MB1001')->isClear())->toBeTrue();
});

it('warns, without refusing, when the number is on another account or a voided payment', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $bank = FeePayments::account();
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $elsewhere = FeePayments::record([[$karma->student_id, 2_000]], account: $other->id, ref: 'MB-2002');
    $voided = FeePayments::record([[$pema->student_id, 3_000]], ref: 'MB-3003');
    // Voided: the number is free on that account again.
    app(VoidPayment::class)->handle($voided, 'Entered twice');

    $onOther = DuplicateReference::lookup($bank, PaymentMethod::Mbob, 'MB-2002');
    $onVoided = DuplicateReference::lookup($bank, PaymentMethod::Mbob, 'MB-3003');

    expect($onOther->refusal)->toBeNull()
        ->and(drWarnings($onOther))->toBe([['other_account', $elsewhere->receipt_no, "This journal number is also on receipt {$elsewhere->receipt_no} of 12 Mar 2026 (Karma Dorji, Nu. 2,000.00) into another account. Check it is not the same money."]])
        ->and($onVoided->refusal)->toBeNull()
        ->and(drWarnings($onVoided))->toBe([['voided', $voided->receipt_no, "This journal number was on receipt {$voided->receipt_no} of 12 Mar 2026 (Pema Dorji, Nu. 3,000.00), which is voided."]])
        ->and($onVoided->isClear())->toBeFalse()
        // The voided payment's own account and another's: a voided one is named as voided, wherever it was.
        ->and(drWarnings(DuplicateReference::lookup($other->id, PaymentMethod::Mbob, 'MB-3003'))[0][0])->toBe('voided');

    // And the save agrees: the number on the voided payment is recorded again (the index leaves voided rows out).
    expect(FeePayments::record([[$pema->student_id, 3_000]], ref: 'MB-3003')->bank_ref_key)->toBe('MB3003');
    // Now it stands on this account again: the refusal, with the voided one still warned of.
    $again = DuplicateReference::lookup($bank, PaymentMethod::Mbob, 'MB3003');
    expect($again->refusal?->existing->receipt_no)->toBe('RCT-2026-000003')
        ->and(array_column(drWarnings($again), 0))->toBe(['voided']);
});

it('warns, without refusing, when a cheque number is already on that account', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $bank = FeePayments::account();
    $cheque = FeePayments::record([[$pema->student_id, 14_000]], method: PaymentMethod::Cheque, ref: '004512');
    $mbob = FeePayments::record([[$karma->student_id, 1_000]], ref: 'MB-1001');

    // Another payer's cheque of the same number, or an mBoB number that reads as the cheque's: warned of (R6).
    $chequeAgain = DuplicateReference::lookup($bank, PaymentMethod::Cheque, '004512');
    expect($chequeAgain->refusal)->toBeNull()
        ->and(drWarnings($chequeAgain))->toBe([['cheque', $cheque->receipt_no, "This number is already on receipt {$cheque->receipt_no} of 12 Mar 2026 (Pema Dorji, Nu. 14,000.00), where one of the two is a cheque. Check it is not the same money."]])
        ->and(array_column(drWarnings(DuplicateReference::lookup($bank, PaymentMethod::Mbob, '004512')), 0))->toBe(['cheque'])
        // A cheque typed with an mBoB payment's number on that account: warned, not refused.
        ->and(DuplicateReference::lookup($bank, PaymentMethod::Cheque, 'MB1001')->refusal)->toBeNull()
        ->and(array_map(fn (array $w): array => [$w[0], $w[1]], drWarnings(DuplicateReference::lookup($bank, PaymentMethod::Cheque, 'MB1001'))))->toBe([['cheque', $mbob->receipt_no]]);
});

it('warns, without refusing, when payment proof with the number waits in the queue', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $bank = FeePayments::account();
    $deki = FeeClaims::guardian('Deki Dorji', $pema->student);
    FeePaymentClaim::factory()->create(['student_id' => $pema->student_id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '7729 0415', 'journal_key' => '77290415']);
    // A rejected proof holds nothing; nor does another school's waiting proof.
    FeePaymentClaim::factory()->rejected()->create(['student_id' => $pema->student_id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '55500011', 'journal_key' => '55500011']);
    FeeClaims::takenInAnotherSchool('66600022');
    $queued = __('fees.payment.reference_warning.claim_waiting');

    // Typed another way, by mBoB, MPay or a bank transfer: the warning, and no refusal (review I2, P105).
    foreach ([PaymentMethod::Mbob, PaymentMethod::Mpay, PaymentMethod::BankTransfer] as $method) {
        $finding = DuplicateReference::lookup($bank, $method, '77-29-04-15');
        expect($finding->refusal)->toBeNull()
            ->and($finding->warnings)->toBe([])
            ->and($finding->claimWaiting)->toBeTrue()
            ->and($finding->isClear())->toBeFalse()
            ->and($finding->warningMessages())->toBe([$queued]);
    }
    expect($queued)->toBe('Payment proof with this number is waiting in the queue. Confirm it there instead.')
        // A cheque number is no journal number: no proof is about it.
        ->and(DuplicateReference::lookup($bank, PaymentMethod::Cheque, '77290415')->isClear())->toBeTrue()
        ->and(DuplicateReference::lookup($bank, PaymentMethod::Mbob, '55500011')->isClear())->toBeTrue()
        ->and(DuplicateReference::lookup($bank, PaymentMethod::Mbob, '66600022')->isClear())->toBeTrue();

    // With a payment on another account as well: its warning first, then the queue's.
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');
    $elsewhere = FeePayments::record([[$pema->student_id, 1_000]], account: $other->id, ref: '77290415');
    $both = DuplicateReference::lookup($bank, PaymentMethod::Mbob, '77290415');
    expect(array_column(drWarnings($both), 0))->toBe(['other_account'])
        ->and($both->warningMessages())->toBe([$both->warnings[0]->message(), $queued])
        ->and($elsewhere->receipt_no)->toBe($both->warnings[0]->document->receipt_no);
});
