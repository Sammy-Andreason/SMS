<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions\Input;

use App\Modules\Payables\PayMethod;
use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Support\ReferenceKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * A payment to a supplier as PayBills takes it, checked on its own before any lock (as Fees' CheckedPayment): the form's
 * id a UUID (`form|payables.payment.id_invalid`); at least one bill (`bills|payables.payment.no_bills`), each key an id
 * (`bills|payables.payment.bill_not_payable`: the form never offered it) with an amount above nothing
 * (`bills|payables.payment.amount_required`), in bill id order; the tax deducted not below nothing
 * (`withheld|payables.payment.withheld_negative`) and below what is settled (`withheld|payables.payment.withheld_too_much`);
 * the reference trimmed, at most REFERENCE_MAX characters (`reference|payables.payment.reference_too_long`), and none
 * when only spaces and dashes were typed; the paid date as a calendar day. hash() is what the form's id is replayed
 * against.
 */
final readonly class CheckedBillPayment
{
    /** The longest transfer or cheque number taken, as the pay screen limits it. */
    public const int REFERENCE_MAX = 50;

    /**
     * @param  array<string, Money>  $billAmounts  bill id => what this payment settles of it, in bill id order
     */
    private function __construct(
        public string $id,
        public string $supplierId,
        public array $billAmounts,
        public PayMethod $method,
        public string $paidFromAccountId,
        public ?string $reference,
        public CarbonImmutable $paidOn,
        public Money $withheld,
        public bool $postToday,
    ) {}

    /**
     * @param  array<string, Money>  $billAmounts
     *
     * @throws FieldError
     */
    public static function of(string $id, string $supplierId, array $billAmounts, PayMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn, Money $withheld, bool $postToday): self
    {
        $id = FormId::newOrValid($id, new FieldError('form', 'payables.payment.id_invalid'));
        if ($billAmounts === []) {
            throw new FieldError('bills', 'payables.payment.no_bills');
        }
        $amounts = [];
        foreach ($billAmounts as $billId => $amount) {
            if (! Str::isUuid((string) $billId)) {
                throw new FieldError('bills', 'payables.payment.bill_not_payable');
            }
            if (! $amount->isPositive()) {
                throw new FieldError('bills', 'payables.payment.amount_required');
            }
            $amounts[(string) $billId] = $amount;
        }
        ksort($amounts);
        if ($withheld->compare(Money::zero()) < 0) {
            throw new FieldError('withheld', 'payables.payment.withheld_negative');
        }
        if ($withheld->compare(Money::sum($amounts)) >= 0) {
            throw new FieldError('withheld', 'payables.payment.withheld_too_much');
        }
        $reference = FieldInput::text($reference, new FieldError('reference', 'payables.payment.reference_too_long'), self::REFERENCE_MAX);

        return new self($id, $supplierId, $amounts, $method, $paidFromAccountId, ReferenceKey::of($reference) === null ? null : $reference,
            CarbonImmutable::parse($paidOn->toDateString(), 'UTC'), $withheld, $postToday);
    }

    /** The reference normalised (Platform\Support\ReferenceKey), as a statement line meets it; null with none. */
    public function referenceKey(): ?string
    {
        return ReferenceKey::of($this->reference);
    }

    /** What it settles of the bills: their amounts, the tax deducted included. */
    public function settled(): Money
    {
        return Money::sum($this->billAmounts);
    }

    /** What leaves the money account: what it settles less the tax deducted. */
    public function amount(): Money
    {
        return $this->settled()->minus($this->withheld);
    }

    /** @return list<string> the bills' ids, in id order */
    public function billIds(): array
    {
        return array_map(strval(...), array_keys($this->billAmounts));
    }

    /** What was submitted under the form's id: every input, the bill amounts in bill id order. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'supplier_id' => $this->supplierId,
            'bills' => array_map(fn (Money $amount): int => $amount->chhetrum, $this->billAmounts),
            'method' => $this->method->value,
            'paid_from_account_id' => $this->paidFromAccountId,
            'reference' => $this->reference,
            'paid_on' => $this->paidOn->toDateString(),
            'withheld' => $this->withheld->chhetrum,
            'post_today' => $this->postToday,
        ]));
    }
}
