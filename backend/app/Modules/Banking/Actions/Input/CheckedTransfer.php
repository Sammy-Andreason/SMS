<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions\Input;

use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Support\ReferenceKey;
use Carbon\CarbonImmutable;

/**
 * A transfer as RecordTransfer takes it, checked on its own before any lock (as Payables' CheckedPettyCashVoucher): the
 * form's id a UUID (`form|banking.transfer.id_invalid`); the two accounts different
 * (`to_account|banking.transfer.same_account`); what it was for given (`description|banking.transfer.description_required`,
 * trimmed, at most FieldInput::MAX_LONG_TEXT); the reference optional, trimmed, at most FieldInput::MAX_TEXT
 * (`reference|banking.transfer.too_long`), and none when it holds nothing ReferenceKey keeps; the amount above nothing
 * (`amount|banking.transfer.amount_required`); the day as a calendar day. hash() is what the form's id is replayed
 * against.
 */
final readonly class CheckedTransfer
{
    private function __construct(
        public string $id,
        public string $fromAccountId,
        public string $toAccountId,
        public CarbonImmutable $transferredOn,
        public Money $amount,
        public ?string $reference,
        public ?string $referenceKey,
        public string $description,
        public bool $postToday,
    ) {}

    /** @throws FieldError */
    public static function of(string $id, string $fromAccountId, string $toAccountId, CarbonImmutable $transferredOn, Money $amount, ?string $reference, string $description, bool $postToday): self
    {
        $id = FormId::newOrValid($id, new FieldError('form', 'banking.transfer.id_invalid'));
        if ($fromAccountId === $toAccountId) {
            throw new FieldError('to_account', 'banking.transfer.same_account');
        }
        $description = FieldInput::requiredText($description, new FieldError('description', 'banking.transfer.description_required'), FieldInput::MAX_LONG_TEXT);
        $reference = FieldInput::text($reference, new FieldError('reference', 'banking.transfer.too_long', ['max' => (string) FieldInput::MAX_TEXT]));
        $key = ReferenceKey::of($reference);
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'banking.transfer.amount_required');
        }

        return new self($id, $fromAccountId, $toAccountId, CarbonImmutable::parse($transferredOn->toDateString(), 'UTC'), $amount, $key === null ? null : $reference, $key, $description, $postToday);
    }

    /** What was submitted under the form's id. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'from_account_id' => $this->fromAccountId,
            'to_account_id' => $this->toAccountId,
            'transferred_on' => $this->transferredOn->toDateString(),
            'amount' => $this->amount->chhetrum,
            'reference' => $this->reference,
            'description' => $this->description,
            'post_today' => $this->postToday,
        ]));
    }
}
