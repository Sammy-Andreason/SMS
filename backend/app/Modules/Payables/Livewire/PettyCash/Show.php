<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\PettyCash;

use App\Modules\Payables\Actions\VoidPettyCashVoucher;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\PettyCashReads;
use App\Modules\Payables\Support\SupplierAccounts;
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
 * `/payables/petty-cash/vouchers/{voucher}` (design 3.9, 7.2; plan E4): one petty cash voucher: its number and dates,
 * the float, who was paid and what for, the account charged, the amount, who recorded it, its journal, and the receipt's
 * photo (a fresh signed link each time it is opened; the accountant's and the approver's, as a bill's photo). Void (with
 * a reason, after a confirm) to whoever VoidPettyCashVoucher::allows() (D20: the accountant on the school day it was
 * recorded, the principal after); a voided voucher says when, by whom and why. Read by whoever holds
 * payables.report.view (its route), as a payment's page.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $voucherId = '';

    public function mount(PettyCashVoucher $voucher): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $this->voucherId = $voucher->id;
    }

    /** Opens the receipt's photo: a link signed now, for a few minutes. */
    public function openReceipt(): void
    {
        abort_unless($this->mayOpenReceipt(), 403);
        $receipt = $this->voucher()->receipt ?? abort(404);

        $this->redirect(app(FileStore::class)->temporaryUrl($receipt));
    }

    /** Opens the Void dialog, for one who may void the voucher now. */
    public function askVoid(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        abort_unless(app(VoidPettyCashVoucher::class)->allows($this->voucher()), 403);
        $this->ask('void');
    }

    /** The dialog's confirm: voids the voucher (VoidPettyCashVoucher, which checks who may again) with the reason typed. */
    public function void(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        if ($this->asked('void') === null) {
            return;
        }

        $voided = $this->handleFieldErrors(fn (): PettyCashVoucher => app(VoidPettyCashVoucher::class)->handle($this->voucher(), $this->reason), fields: ['voucher' => 'formError']);
        if ($voided !== null) {
            $this->stopAsking();
            session()->flash('status', __('payables.petty_cash.voided', ['voucher' => $voided->voucher_no]));
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $voucher = $this->voucher();
        $journal = app(PettyCashReads::class)->journal($voucher->id);
        $labels = app(SupplierAccounts::class)->labels([$voucher->petty_cash_account_id, $voucher->expense_account_id]);
        $spends = $this->may(PayablesPermission::PETTY_CASH);

        return view('payables::livewire.petty-cash.show', [
            'voucher' => $voucher,
            'float' => $labels[$voucher->petty_cash_account_id] ?? '',
            'expense' => $labels[$voucher->expense_account_id] ?? '',
            'voidedNote' => $voucher->voidedNote(app(SchoolClock::class)),
            'journal' => $journal,
            'journalUrl' => $journal !== null && app(RouteAccess::class)->mayOpen('ledger.journals.show') ? route('ledger.journals.show', ['school' => $school, 'journal' => $journal['id']]) : null,
            'canReceipt' => $voucher->receipt_file_id !== null && $this->mayOpenReceipt(),
            'canVoid' => app(VoidPettyCashVoucher::class)->allows($voucher),
            'voidConfirm' => __('payables.petty_cash.void_confirm', ['voucher' => $voucher->voucher_no, 'amount' => $voucher->amount->format()]),
            'backUrl' => route('payables.petty_cash', ['school' => $school]),
            'backLabel' => __('payables.petty_cash.back'),
        ])->title(__('payables.petty_cash.page_title', ['voucher' => $voucher->voucher_no]));
    }

    /** The receipt is the accountant's (who records petty cash) and the approver's, as a bill's photo. */
    private function mayOpenReceipt(): bool
    {
        return $this->may(PayablesPermission::PETTY_CASH) || $this->may(PayablesPermission::BILL_APPROVE);
    }

    private function voucher(): PettyCashVoucher
    {
        return PettyCashVoucher::query()->with(['receipt', 'recordedBy'])->findOrFail($this->voucherId);
    }
}
