<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Refunds\Concerns;

use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\Support\DepositAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\Options;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The Mark paid dialog the refunds tab (Refunds\Index, MarkRefundPaid) and the deposit releases tab (Refunds\
 * DepositReleases, MarkDepositReleasePaid) share, with its view `fees::livewire.refunds.mark-paid-dialog`: the
 * method (a RefundMethod value), the account (an id among the method's), the reference and the day, as typed. It opens
 * on a transfer from the method's first account, today, with no reference. Each screen names its own Action, its own
 * success message and the dialog's wording. The using component uses AsksToConfirm and HandlesFieldErrors.
 */
trait MarksPaid
{
    public string $payMethod = '';

    public string $payAccount = '';

    public string $payReference = '';

    public string $payOn = '';

    /** The Mark paid dialog opens on a transfer from the method's first account (payOptions() picks it as the view is built), today, with no reference. */
    protected function seedAsking(string $question): void
    {
        $this->payMethod = RefundMethod::BankTransfer->value;
        $this->payAccount = '';
        $this->payReference = '';
        $this->payOn = app(SchoolClock::class)->today()->toDateString();
    }

    /**
     * $pay run with the dialog's method, account, reference and day, its refusals shown on the dialog's fields. A
     * refusal that is not one of them (the document voided or paid meanwhile, in another tab) closes the dialog and
     * shows where the kit table shows a row action's refusal, as the Action worded it. Whether it was paid.
     *
     * @param  Closure(RefundMethod, string, string, CarbonImmutable): void  $pay
     */
    private function payFromDialog(Closure $pay): bool
    {
        $paid = $this->attempt(function () use ($pay): void {
            $method = RefundMethod::tryFrom($this->payMethod) ?? throw new FieldError('method', 'fees.refund.method_invalid');
            if (! FieldInput::isDate($this->payOn)) {
                throw new FieldError('paid_on', 'fees.refund.paid_on_invalid');
            }
            $pay($method, $this->payAccount, $this->payReference, CarbonImmutable::parse($this->payOn));
        }, fields: ['method' => 'payMethod', 'paid_from_account_id' => 'payAccount', 'reference' => 'payReference', 'paid_on' => 'payOn']);

        if ($paid) {
            $this->stopAsking();
        } elseif ($this->refusedField === 'formError') {
            $this->stopAsking();
            $this->addError('rowAction', (string) $this->refusedMessage);
        }

        return $paid;
    }

    /**
     * The dialog's options while it is open ($open): the methods, the accounts the chosen method takes (read once a
     * render; another method's account gives way to this one's first) and whether it needs a reference.
     *
     * @return array{methodOptions: array<string, string>, accountOptions: array<string, string>, needsReference: bool}
     */
    private function payOptions(bool $open): array
    {
        $accounts = [];
        $method = RefundMethod::tryFrom($this->payMethod);
        if ($open && $method !== null) {
            $accounts = app(DepositAccounts::class)->forRefund($method);
            if (! isset($accounts[$this->payAccount])) {
                $this->payAccount = (string) array_key_first($accounts);
            }
        }

        return [
            'methodOptions' => Options::fromEnum(RefundMethod::class, 'fees.refund.method.'),
            'accountOptions' => $accounts,
            'needsReference' => $method?->needsReference() ?? true,
        ];
    }
}
