<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions\Input;

use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A petty cash voucher as RecordPettyCashVoucher takes it, checked on its own before any lock (as CheckedBillPayment):
 * the form's id a UUID (`form|payables.petty_cash.id_invalid`); the payee and what it was for given
 * (`payee|payables.petty_cash.payee_required`, `description|payables.petty_cash.description_required`), trimmed, at
 * most FieldInput::MAX_TEXT and MAX_LONG_TEXT characters; the amount above nothing
 * (`amount|payables.petty_cash.amount_required`); the spent date as a calendar day. hash() is what the form's id is
 * replayed against: every input but the receipt's photo (a file sent again is the same voucher's).
 */
final readonly class CheckedPettyCashVoucher
{
    private function __construct(
        public string $id,
        public string $accountId,
        public CarbonImmutable $spentOn,
        public string $payee,
        public string $description,
        public string $expenseAccountId,
        public Money $amount,
        public bool $postToday,
    ) {}

    /** @throws FieldError */
    public static function of(string $id, string $accountId, CarbonImmutable $spentOn, string $payee, string $description, string $expenseAccountId, Money $amount, bool $postToday): self
    {
        $id = FormId::newOrValid($id, new FieldError('form', 'payables.petty_cash.id_invalid'));
        $payee = FieldInput::requiredText($payee, new FieldError('payee', 'payables.petty_cash.payee_required'), FieldInput::MAX_TEXT);
        $description = FieldInput::requiredText($description, new FieldError('description', 'payables.petty_cash.description_required'), FieldInput::MAX_LONG_TEXT);
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'payables.petty_cash.amount_required');
        }

        return new self($id, $accountId, CarbonImmutable::parse($spentOn->toDateString(), 'UTC'), $payee, $description, $expenseAccountId, $amount, $postToday);
    }

    /** What was submitted under the form's id. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'petty_cash_account_id' => $this->accountId,
            'spent_on' => $this->spentOn->toDateString(),
            'payee' => $this->payee,
            'description' => $this->description,
            'expense_account_id' => $this->expenseAccountId,
            'amount' => $this->amount->chhetrum,
            'post_today' => $this->postToday,
        ]));
    }
}
