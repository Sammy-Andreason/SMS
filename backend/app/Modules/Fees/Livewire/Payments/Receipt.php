<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Payments;

use App\Modules\Fees\Actions\ReprintReceipt;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Support\ReceiptLinks;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Forms\VoidsFromDialog;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/fees/payments/{payment}/receipt` (design 7.1): one payment's receipt, the stored PDF shown in the page (the print
 * view from its rows while none is stored). Print, only for the receipt just recorded in this session (the first
 * print, not a copy); Reprint, a copy of the stored file, with `fees.receipt.reprinted` in the audit log
 * (ReprintReceipt). Void (C9), with a reason, offered to whoever VoidPayment::allows() (D20: the accountant on the
 * school day it was recorded, the principal after); the Action checks again. A voided payment's frame shows its VOID
 * copy (the print route), and the page says when, by whom and why. An opening credit and a payment from the security
 * deposit (pilot plan B2.4a) are no money received: the page says what each is, with no receipt to print; the latter
 * is offered no Void (VoidPayment::allows(), R20). fees.status.view.
 */
#[Layout('ui::layouts.school')]
class Receipt extends Component
{
    use HandlesFieldErrors, RequiresPermission, VoidsFromDialog;

    /** The session key naming the payment just recorded here (Record), whose first print is not a reprint. */
    public const string JUST_RECORDED = 'fees.receipt.just_recorded';

    #[Locked]
    public string $paymentId = '';

    public function mount(FeePayment $payment): void
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
        $this->paymentId = $payment->id;
    }

    /**
     * Reprint: the stored PDF, audited (ReprintReceipt). When this stored the first PDF (the page showed the print
     * view until now), the frame is reloaded and prints once it has loaded (`reload`).
     */
    public function reprint(): void
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
        $payment = FeePayment::query()->findOrFail($this->paymentId);
        $stored = $payment->receipt_file_id !== null;

        if ($this->attempt(fn () => app(ReprintReceipt::class)->handle($payment))) {
            $this->dispatch('receipt-print', url: ReceiptLinks::print($payment), reload: ! $stored);
        }
    }

    protected function requireVoidPage(): void
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
    }

    /** Voids the payment (VoidPayment, which checks who may); the frame then shows the VOID copy. */
    protected function voidWith(string $reason): string
    {
        $payment = FeePayment::query()->findOrFail($this->paymentId);
        app(VoidPayment::class)->handle($payment, $reason);
        if ($payment->hasReceipt()) {
            $this->dispatch('receipt-voided', url: ReceiptLinks::print($payment));
        }

        return (string) __('fees.payments.receipt.voided_now', ['receipt' => $payment->receipt_no]);
    }

    /** @return array<string, string> */
    protected function voidFields(): array
    {
        return ['payment' => 'formError'];
    }

    public function render(): View
    {
        $payment = FeePayment::query()->findOrFail($this->paymentId);

        $title = match (true) {
            $payment->isOpeningCredit() => __('fees.opening.credit_page_title', ['number' => $payment->receipt_no]),
            $payment->isFromDeposit() => __('fees.payment.from_deposit.page_title', ['number' => $payment->receipt_no]),
            default => __('fees.payments.receipt.title', ['receipt' => $payment->receipt_no]),
        };

        return view('fees::livewire.payments.receipt', [
            'payment' => $payment,
            'title' => (string) $title,
            'received' => $payment->hasReceipt(),
            'notReceivedNote' => (string) __($payment->isFromDeposit() ? 'fees.payment.from_deposit.not_a_receipt' : 'fees.opening.credit_not_a_receipt'),
            'printUrl' => $payment->hasReceipt() ? ReceiptLinks::print($payment) : null,
            'justRecorded' => session(self::JUST_RECORDED) === $payment->id,
            'canVoid' => $payment->voided_at === null && app(VoidPayment::class)->allows($payment),
            'voidedNote' => $payment->voidedNote(app(SchoolClock::class)),
            'amount' => $payment->amount->format(),
            'backUrl' => route('fees.payments', ['school' => app(CurrentSchool::class)->require()]),
        ])->title($title);
    }
}
