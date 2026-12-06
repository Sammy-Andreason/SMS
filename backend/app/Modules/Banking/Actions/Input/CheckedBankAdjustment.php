<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions\Input;

use App\Modules\Banking\AdjustmentDirection;
use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A bank adjustment as RecordBankAdjustment takes it, checked on its own before any lock: the form's id a UUID
 * (`form|banking.adjustment.id_invalid`); what it was for given (`description|banking.adjustment.description_required`,
 * trimmed, at most FieldInput::MAX_LONG_TEXT); the amount above nothing (`amount|banking.adjustment.amount_required`);
 * the day as a calendar day. hash() is what the form's id is replayed against, the counter account as chosen (none for
 * the default).
 */
final readonly class CheckedBankAdjustment
{
    private function __construct(
        public string $id,
        public string $bankAccountId,
        public CarbonImmutable $entryDate,
        public AdjustmentDirection $direction,
        public ?string $counterAccountId,
        public Money $amount,
        public string $description,
    ) {}

    /** @throws FieldError */
    public static function of(string $id, string $bankAccountId, CarbonImmutable $entryDate, AdjustmentDirection $direction, ?string $counterAccountId, Money $amount, string $description): self
    {
        $id = FormId::newOrValid($id, new FieldError('form', 'banking.adjustment.id_invalid'));
        $description = FieldInput::requiredText($description, new FieldError('description', 'banking.adjustment.description_required'), FieldInput::MAX_LONG_TEXT);
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'banking.adjustment.amount_required');
        }

        return new self($id, $bankAccountId, CarbonImmutable::parse($entryDate->toDateString(), 'UTC'), $direction, $counterAccountId === '' ? null : $counterAccountId, $amount, $description);
    }

    /** What was submitted under the form's id. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'bank_ledger_account_id' => $this->bankAccountId,
            'entry_date' => $this->entryDate->toDateString(),
            'direction' => $this->direction->value,
            'counter_account_id' => $this->counterAccountId,
            'amount' => $this->amount->chhetrum,
            'description' => $this->description,
        ]));
    }
}
