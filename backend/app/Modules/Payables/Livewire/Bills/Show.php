<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Bills;

use App\Modules\Payables\Actions\CopyBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Files\FileStore;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\RouteAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/payables/bills/{bill}` (design 3.9, 7.2; plan E2a): one bill as it stands: its supplier, number, dates, what it
 * still owes, its lines, who submitted and decided it (a rejection with its reason), the photo of the paper bill (a
 * fresh signed link each time it is opened) and, once approved, its journal. A draft offers Edit and Submit; a rejected
 * one Copy to a new draft (plan M8). payables.bill.manage.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $billId = '';

    public function mount(Bill $bill): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $this->billId = $bill->id;
    }

    /** Opens the photo of the bill: a link signed now, for a few minutes. */
    public function openPhoto(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $photo = $this->bill()->photo ?? abort(404);

        $this->redirect(app(FileStore::class)->temporaryUrl($photo));
    }

    /** Submits a draft (approved at once at or below the limit, else sent to the principal). */
    public function submit(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $bill = $this->bill();

        $submitted = $this->handleFieldErrors(fn (): Bill => app(SubmitBill::class)->handle($bill));
        if ($submitted !== null) {
            $this->finishSave(__($submitted->status === BillStatus::Approved ? 'payables.bills.approved' : 'payables.bills.submitted'), 'payables.bills.show', ['bill' => $bill->id]);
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

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $school = app(CurrentSchool::class)->require();
        $bill = $this->bill();
        $journal = BillReads::journal($bill->id);
        $lines = $bill->lines()->get();
        $accounts = app(SupplierAccounts::class)->labels(array_values($lines->map(fn (BillLine $line): string => $line->expense_account_id)->all()));
        $people = User::query()->whereKey(array_values(array_filter([$bill->submitted_by_user_id, $bill->decided_by_user_id], is_string(...))))->pluck('display_name', 'id')->all();

        return view('payables::livewire.bills.show', [
            'bill' => $bill,
            'lines' => array_values($lines->map(fn (BillLine $line): array => [
                'account' => $accounts[$line->expense_account_id] ?? '',
                'description' => $line->description,
                'amount' => $line->amount->format(),
            ])->all()),
            'owed' => (BillReads::owed([$bill->id])[$bill->id] ?? null)?->format(),
            'submittedBy' => $bill->submitted_by_user_id === null ? null : ($people[$bill->submitted_by_user_id] ?? null),
            'decidedBy' => $bill->decided_by_user_id === null ? null : ($people[$bill->decided_by_user_id] ?? null),
            'journal' => $journal,
            'journalUrl' => $journal !== null && app(RouteAccess::class)->mayOpen('ledger.journals.show') ? route('ledger.journals.show', ['school' => $school, 'journal' => $journal['id']]) : null,
            'editUrl' => $bill->status->isEditable() ? route('payables.bills.edit', ['school' => $school, 'bill' => $bill]) : null,
            'backUrl' => route('payables.bills', ['school' => $school]),
        ])->title($bill->description);
    }

    private function bill(): Bill
    {
        return Bill::query()->with(['supplier', 'photo'])->findOrFail($this->billId);
    }
}
