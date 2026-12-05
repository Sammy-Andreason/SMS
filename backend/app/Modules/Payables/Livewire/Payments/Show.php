<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Payments;

use App\Modules\Payables\Actions\StoreVoucher;
use App\Modules\Payables\Actions\VoidBillPayment;
use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Files\FileStore;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\RouteAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/payables/payments/{payment}` (design 3.9, 7.2; plan E3): one payment as its voucher shows it (Documents\VoucherPdf's
 * contents): its number and dates, the supplier and their bank by the account's last four characters only, each bill
 * paid (opening the bill), what it settles, the tax deducted and the amount, the method and reference, who recorded it,
 * and its journal. Open voucher gives the stored PDF (stored now if the render after the commit failed). Void (with a
 * reason, after a confirm) to whoever VoidBillPayment::allows() (D20: the accountant on the school day it was recorded,
 * the principal after); a voided payment says when, by whom and why. Read by whoever holds payables.report.view (its
 * route), as a bill's page.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $paymentId = '';

    public function mount(BillPayment $payment): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $this->paymentId = $payment->id;
    }

    /** Opens the voucher PDF: a link signed now, for a few minutes; stored first if it was not. */
    public function openVoucher(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $file = app(StoreVoucher::class)->store($this->payment()) ?? abort(404);

        $this->redirect(app(FileStore::class)->temporaryUrl($file));
    }

    /** Opens the Void dialog, for one who may void the payment now. */
    public function askVoid(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        abort_unless(app(VoidBillPayment::class)->allows($this->payment()), 403);
        $this->ask('void');
    }

    /** The dialog's confirm: voids the payment (VoidBillPayment, which checks who may again) with the reason typed. */
    public function void(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        if ($this->asked('void') === null) {
            return;
        }

        $voided = $this->handleFieldErrors(fn (): BillPayment => app(VoidBillPayment::class)->handle($this->payment(), $this->reason), fields: ['payment' => 'formError']);
        if ($voided !== null) {
            $this->stopAsking();
            session()->flash('status', __('payables.payments.voided', ['voucher' => $voided->voucher_no]));
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $payment = $this->payment();
        $journal = BillReads::paymentJournal($payment->id);
        $pays = $this->may(PayablesPermission::BILL_PAY);

        return view('payables::livewire.payments.show', [
            'payment' => $payment,
            'voucher' => app(VoucherPdf::class)->contents($payment),
            'school' => $school,
            'account' => app(PaymentAccounts::class)->all()[$payment->paid_from_account_id] ?? '',
            'journal' => $journal,
            'journalUrl' => $journal !== null && app(RouteAccess::class)->mayOpen('ledger.journals.show') ? route('ledger.journals.show', ['school' => $school, 'journal' => $journal['id']]) : null,
            'voidedNote' => $payment->voidedNote(app(SchoolClock::class)),
            'canVoid' => app(VoidBillPayment::class)->allows($payment),
            'voidConfirm' => __('payables.payments.void_confirm', ['voucher' => $payment->voucher_no, 'amount' => $payment->amount->format()]),
            'backUrl' => $pays ? route('payables.payments', ['school' => $school]) : route('school.home', ['school' => $school]),
            'backLabel' => $pays ? __('payables.payments.back') : __('payables.bills.back_home'),
        ])->title(__('payables.payments.page_title', ['voucher' => $payment->voucher_no]));
    }

    private function payment(): BillPayment
    {
        return BillPayment::query()->with(['supplier', 'allocations.bill', 'recordedBy'])->findOrFail($this->paymentId);
    }
}
