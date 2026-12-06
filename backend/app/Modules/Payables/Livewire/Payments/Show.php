<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Payments;

use App\Modules\Payables\Actions\StoreVoucher;
use App\Modules\Payables\Actions\VoidBillPayment;
use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Jobs\RenderVoucherJob;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Files\FileStore;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\RouteAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * `/payables/payments/{payment}` (design 3.9, 7.2; plan E3): one payment as its voucher shows it (Documents\VoucherPdf's
 * contents): its number and dates, the supplier and their bank by the account's last four characters only, each bill
 * paid (opening the bill), what it settles, the tax deducted and the amount, the method and reference, who recorded it,
 * and its journal. Open voucher gives the stored PDF (stored now, by a holder of payables.bill.pay or .approve, if the
 * render after the commit failed), or a voided payment's VOID copy; just after Save and print it opens once. Void (with a
 * reason, after a confirm) to whoever VoidBillPayment::allows() (D20: the accountant on the school day it was recorded,
 * the principal after); a voided payment says when, by whom and why. Read by whoever holds payables.report.view (its
 * route), as a bill's page.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /** The session key naming the payment just recorded on the pay screen, whose voucher the page opens once to print. */
    public const string JUST_PAID = 'payables.payment.just_paid';

    #[Locked]
    public string $paymentId = '';

    public function mount(BillPayment $payment): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $this->paymentId = $payment->id;
    }

    /**
     * Opens the voucher PDF. A payment that stands: its stored voucher, by a link signed now for a few minutes; stored
     * first when the render after its commit failed, but only by one who records or decides payments
     * (StoreVoucher::mayStore(); a reader of the books writes nothing, and for them there is nothing to open yet). When
     * it cannot be stored now, the page says the voucher is being prepared and RenderVoucherJob stores it: the payment
     * stands, never an error page right after Save and print. A voided payment: its VOID copy, rendered now, never
     * stored.
     */
    public function openVoucher(): ?StreamedResponse
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $payment = $this->payment();
        if ($payment->voided_at !== null) {
            $bytes = app(VoucherPdf::class)->render($payment);

            return response()->streamDownload(function () use ($bytes): void {
                echo $bytes;
            }, VoucherPdf::fileName($payment), ['Content-Type' => 'application/pdf']);
        }
        if ($payment->voucher_file_id === null && ! StoreVoucher::mayStore()) {
            abort(404);
        }
        try {
            $file = app(StoreVoucher::class)->store($payment);
        } catch (AuthorizationException $refused) {
            throw $refused;
        } catch (Throwable $e) {
            // The voucher cannot be stored now (the files disk or the PDF renderer down): the payment stands, the
            // page says so, and the retry job stores it; Open voucher gives it once it is.
            report(ScrubbedFailure::of("Voucher of bill payment [{$payment->id}]", $e));
            RenderVoucherJob::dispatch($payment->id);
            session()->now('status', __('payables.payments.voucher_preparing'));

            return null;
        }
        // Voided while it was opened: there is no original to give (and nothing is being prepared).
        if ($file === null) {
            abort(404);
        }
        $this->redirect(app(FileStore::class)->temporaryUrl($file));

        return null;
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
            'canVoid' => app(VoidBillPayment::class)->allows($payment),
            'canOpen' => $payment->voided_at !== null || $payment->voucher_file_id !== null || StoreVoucher::mayStore(),
            // Just recorded on the pay screen ("Save and print"): the voucher is opened once, to print.
            'printNow' => session(self::JUST_PAID) === $payment->id,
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
