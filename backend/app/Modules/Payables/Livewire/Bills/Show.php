<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Bills;

use App\Modules\Payables\Actions\CopyBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Support\BillPostingDay;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Files\FileStore;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\OpensFiles;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Forms\VoidsFromDialog;
use App\Platform\Ui\RouteAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/payables/bills/{bill}` (design 3.9, 7.2; plan E2a): one bill as it stands: its supplier, number, dates, what it
 * still owes, its lines, who submitted and decided it (a rejection with its reason), the photo of the paper bill (a
 * fresh signed link each time it is opened) and, once approved, its journal. A draft offers Edit and Submit; a rejected
 * one Copy to a new draft (plan M8); Void (plan E2b, with a reason, after a confirm) to whoever VoidBill lets void it as it
 * stands: an approved bill the principal (none of its makers, and while no payment stands on it, E3), a waiting bill or a
 * draft its own maker ("Withdraw"). The payments that stand on it are listed, each opening its page (E3).
 * Read by whoever holds payables.report.view (its route); each action asks its own permission, and the photo is the
 * accountant's and the approver's.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use HandlesFieldErrors, OpensFiles, RequiresPermission, VoidsFromDialog;

    #[Locked]
    public string $billId = '';

    /** How long the picture shown in the page, and its link, stay open after the page is drawn. */
    private const int PHOTO_MINUTES = 60;

    public function mount(Bill $bill): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $this->billId = $bill->id;
    }

    /** Opens the photo of the bill: a link signed now, for a few minutes. */
    public function openPhoto(): void
    {
        abort_unless(array_filter([PayablesPermission::BILL_MANAGE, ...BillApprovalTier::permissions()], $this->may(...)) !== [], 403);
        $photo = $this->bill()->photo ?? abort(404);

        $this->openFileInTab($photo);
    }

    /** Submits a draft (approved at once at or below the limit, else sent to whoever decides its tier). */
    public function submit(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $bill = $this->bill();

        $submitted = $this->handleFieldErrors(fn (): Bill => app(SubmitBill::class)->handle($bill));
        if ($submitted !== null) {
            $this->finishSave(BillPostingDay::posted($submitted, 'payables.bills.approved_on_today') ?? __($submitted->status->submittedMessageKey($submitted->approval_tier)), 'payables.bills.show', ['bill' => $bill->id]);
        }
    }

    /** A rejected bill copied to a new draft (plan M8), which then opens to be corrected. */
    public function copy(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $bill = $this->bill();

        $copy = $this->handleFieldErrors(fn (): Bill => app(CopyBill::class)->handle($bill));
        if ($copy !== null) {
            $this->finishSave(__('payables.bills.copied'), 'payables.bills.edit', ['bill' => $copy->id]);
        }
    }

    protected function requireVoidPage(): void
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
    }

    /** Void is opened by one who may void the bill as it stands. */
    protected function mayAskVoid(): bool
    {
        return app(VoidBill::class)->allows($this->bill());
    }

    /** Voids the bill (VoidBill, which checks who may again) with the reason typed. */
    protected function voidWith(string $reason): string
    {
        app(VoidBill::class)->handle($this->bill(), $reason);

        return (string) __('payables.bills.voided');
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $bill = $this->bill();
        $journal = BillReads::journal($bill->id);
        $lines = $bill->lines;
        $accounts = app(SupplierAccounts::class)->labels(array_values($lines->map(fn (BillLine $line): string => $line->expense_account_id)->all()));
        $people = User::query()->whereKey(array_values(array_filter([$bill->submitted_by_user_id, $bill->decided_by_user_id, $bill->voided_by_user_id, $bill->confirmed_by_user_id], is_string(...))))->pluck('display_name', 'id')->all();
        $manages = $this->may(PayablesPermission::BILL_MANAGE);

        return view('payables::livewire.bills.show', [
            'bill' => $bill,
            'lines' => array_values($lines->map(fn (BillLine $line): array => [
                'account' => $accounts[$line->expense_account_id] ?? '',
                'description' => $line->description,
                'amount' => $line->amount->format(),
            ])->all()),
            'owed' => BillReads::owedOn($bill)?->format(),
            // The payments that stand on it (E3), each opening its page.
            'payments' => array_map(fn (array $payment): array => [
                'voucher' => $payment['voucher_no'],
                'paidOn' => $payment['paid_on'],
                'amount' => $payment['amount']->format(),
                'url' => route('payables.payments.show', ['school' => $school, 'payment' => $payment['id']]),
            ], BillReads::paymentsOf($bill->id)),
            'submittedBy' => $bill->submitted_by_user_id === null ? null : ($people[$bill->submitted_by_user_id] ?? null),
            'decidedBy' => $bill->decided_by_user_id === null ? null : ($people[$bill->decided_by_user_id] ?? null),
            'voidedBy' => $bill->voided_by_user_id === null ? null : ($people[$bill->voided_by_user_id] ?? null),
            // An opening bill above the limit: waiting to be confirmed before it is paid, or who confirmed it (review I1).
            'awaitsConfirmation' => $bill->awaitsConfirmation(),
            'confirmedBy' => $bill->confirmed_by_user_id === null ? null : ($people[$bill->confirmed_by_user_id] ?? null),
            'journal' => $journal,
            // The day it is, or was, posted on when its bill date's month is closed (walk 2, Major 5).
            'postingNotice' => in_array($bill->status, [BillStatus::Draft, BillStatus::Submitted], true) ? app(BillPostingDay::class)->notice($bill->bill_date) : null,
            'postedOnToday' => $bill->status === BillStatus::Approved ? BillPostingDay::posted($bill, 'payables.bill.state.posted_on_today') : null,
            'journalUrl' => $journal !== null && app(RouteAccess::class)->mayOpen('ledger.journals.show') ? route('ledger.journals.show', ['school' => $school, 'journal' => $journal['id']]) : null,
            'editUrl' => $manages && $bill->status->isEditable() ? route('payables.bills.edit', ['school' => $school, 'bill' => $bill]) : null,
            'canCopy' => $manages && $bill->status === BillStatus::Rejected,
            'canVoid' => app(VoidBill::class)->allows($bill),
            // An approved bill is voided (its journal reversed); a draft or one waiting is withdrawn.
            'voidLabel' => $bill->status === BillStatus::Approved ? __('payables.bills.void') : __('payables.bills.withdraw'),
            'voidConfirm' => __($bill->status === BillStatus::Approved ? 'payables.bills.void_confirm' : 'payables.bills.withdraw_confirm', ['amount' => $bill->total_amount->format()]),
            'canPhoto' => $canPhoto = $manages || array_filter(BillApprovalTier::permissions(), $this->may(...)) !== [],
            // A picture shows in the page, linked to the full file in a new tab (live test M6); a PDF opens in one.
            'photoUrl' => $canPhoto && $bill->photo !== null && str_starts_with($bill->photo->mime, 'image/')
                ? app(FileStore::class)->temporaryUrl($bill->photo, self::PHOTO_MINUTES, inline: true) : null,
            // The accountant goes back to the bills list, which is theirs; anyone else to the school's home.
            'backUrl' => $manages ? route('payables.bills', ['school' => $school]) : route('school.home', ['school' => $school]),
            'backLabel' => $manages ? __('payables.bills.back') : __('payables.bills.back_home'),
        ])->title($bill->description);
    }

    private function bill(): Bill
    {
        // What the payments that stand put on it is loaded once: owedOn() and VoidBill::allows() read it.
        return BillReads::withPaid(Bill::query()->with(['supplier', 'photo', 'lines']))->findOrFail($this->billId);
    }
}
