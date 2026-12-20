<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Bills;

use App\Modules\Payables\Actions\SaveBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\DuplicateBillNumber;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\SupplierOptions;
use App\Modules\Payables\Support\BillPostingDay;
use App\Modules\Payables\Support\SupplierAccounts;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/payables/bills/new` and `/payables/bills/{bill}/edit` (design 3.9, 7.2; plan E2a): a supplier's bill as the
 * accountant types it from the paper: the supplier, their bill number, the bill date, when it is due (blank: the
 * supplier's terms), a description, the photo of the bill, and its lines (account, what it was for, amount) with their
 * running total. Save keeps it as a draft (SaveBill); Submit saves it, then submits it (SubmitBill): approved at once at
 * or below the school's limit, else sent to the principal. A bill date in a closed month is allowed (the bill is posted on
 * the day it is approved): the form says so under the date as soon as it is typed (BillPostingDay). Both open the bill's page. A bill that is no longer a draft
 * is not saved here (its page shows it). A supplier's bill number already on another bill is refused with a link to
 * that bill. payables.bill.manage.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['supplier_id' => 'supplier', 'file' => 'photo'];

    #[Locked]
    public string $billId = '';

    /** A supplier id, or '' while none is chosen. Named without `Id`: picked, not a bound record. */
    public string $supplier = '';

    public string $supplierBillNo = '';

    public string $billDate = '';

    /** Blank: the bill date and the supplier's terms. */
    public string $dueOn = '';

    public string $description = '';

    /** The photo of the paper bill, while it is being chosen; null keeps the one the bill has. */
    public ?TemporaryUploadedFile $photo = null;

    /**
     * The lines: each one's own key (stable across removals, for wire:key), account id, what it was for, and amount as
     * typed.
     *
     * @var list<array{key: string, account: string, description: string, amount: string}>
     */
    public array $lines = [];

    /** The bill a refused number is already on, to link to it; '' when none. */
    #[Locked]
    public string $duplicateOf = '';

    /** This request's read of the bill (false: not read yet); private, so never kept between requests. */
    private Bill|false|null $bill = false;

    public function mount(?Bill $bill = null): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);

        if ($bill?->exists) {
            $this->billId = $bill->id;
            $this->supplier = $bill->supplier_id;
            $this->supplierBillNo = $bill->supplier_bill_no ?? '';
            $this->billDate = $bill->bill_date->toDateString();
            $this->dueOn = $bill->due_on->toDateString();
            $this->description = $bill->description;
            $this->lines = array_values($bill->lines->map(fn (BillLine $line): array => [
                ...self::blankLine(),
                'account' => $line->expense_account_id,
                'description' => $line->description,
                'amount' => $line->amount->formatShort(),
            ])->all());

            return;
        }

        $this->billDate = app(SchoolClock::class)->today()->toDateString();
        $this->lines = [self::blankLine()];
    }

    public function addLine(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $this->lines[] = self::blankLine();
    }

    public function removeLine(int $index): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);
        $this->lines = array_values(array_filter($this->lines, fn (int $at): bool => $at !== $index, ARRAY_FILTER_USE_KEY));
    }

    /** A new supplier: their usual account for a first line not yet given one. */
    public function updatedSupplier(): void
    {
        $default = app(SupplierOptions::class)->defaultAccount($this->supplier);
        if ($default !== null && isset($this->lines[0]) && $this->lines[0]['account'] === '') {
            $this->lines[0]['account'] = $default;
        }
    }

    /** A line's amount as the person leaves it (live test M11, review minor 8): one that is not an amount says so under it. */
    public function updatedLines(mixed $value, ?string $key = null): void
    {
        if ($key !== null && str_ends_with($key, '.amount')) {
            $this->checkAmountTyped("lines.{$key}");
        }
    }

    /** Saves the bill as a draft, and opens its page. */
    public function save(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);

        $bill = $this->saveBill();
        if ($bill !== null) {
            $this->finishSave(__('payables.bills.saved'), 'payables.bills.show', ['bill' => $bill->id]);
        }
    }

    /** Saves the bill, then submits it, and opens its page. */
    public function submit(): void
    {
        $this->requirePermission(PayablesPermission::BILL_MANAGE);

        if ($this->current() === null) {
            // A new bill is saved and submitted as one: a refused submit leaves no draft behind (live test M10).
            if (! $this->typedWell()) {
                return;
            }
            $submitted = $this->handleFieldErrors(fn (): Bill => Transactions::run(fn (): Bill => app(SubmitBill::class)->handle($this->saveTyped())), fields: self::FIELDS);
            $this->photo = $submitted === null ? $this->photo : null;
        } else {
            $bill = $this->saveBill();
            $submitted = $bill === null ? null : $this->handleFieldErrors(fn (): Bill => app(SubmitBill::class)->handle($bill), fields: self::FIELDS);
        }
        if ($submitted !== null) {
            $this->finishSave(BillPostingDay::posted($submitted, 'payables.bills.approved_on_today') ?? __($submitted->status->submittedMessageKey($submitted->approval_tier)), 'payables.bills.show', ['bill' => $submitted->id]);
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $bill = $this->current();
        $title = $bill === null ? __('payables.bills.new') : __('payables.bills.edit', ['description' => $bill->description]);
        [$total, $unreadable] = $this->total();

        return view('payables::livewire.bills.form', [
            'title' => $title,
            'suppliers' => app(SupplierOptions::class)->live() + ($bill === null ? [] : [$bill->supplier_id => $bill->supplier->name]),
            'accounts' => app(SupplierAccounts::class)->billOptions(),
            'total' => $total->format(),
            'totalUnreadable' => $unreadable,
            // A bill date in a closed month: the bill is posted on the day it is approved, said before Submit (walk 2, Major 5).
            'postingNotice' => app(BillPostingDay::class)->notice($this->billDate),
            'hasPhoto' => $bill?->photo_file_id !== null,
            'duplicateUrl' => $this->duplicateOf === '' ? null : route('payables.bills.show', ['school' => $school, 'bill' => $this->duplicateOf]),
            'backUrl' => $bill === null ? route('payables.bills', ['school' => $school]) : route('payables.bills.show', ['school' => $school, 'bill' => $bill]),
        ])->title($title);
    }

    /** The bill this page is bound to, read once a request; null on a new one. */
    private function current(): ?Bill
    {
        if ($this->bill === false) {
            $this->bill = $this->billId === '' ? null : Bill::query()->with('supplier')->findOrFail($this->billId);
        }

        return $this->bill;
    }

    /**
     * Marks at once every field left out or typed wrong (live test M8), with SaveBill's own messages: the supplier, the
     * dates, what it is for, and each line's account and amount. True when none is.
     */
    private function typedWell(): bool
    {
        $checks = [
            fn () => Str::isUuid($this->supplier) || throw new FieldError('supplier_id', 'payables.bill.supplier_invalid'),
            fn () => FieldInput::requiredDate($this->billDate, new FieldError('billDate', 'payables.bill.date_invalid')),
            fn () => trim($this->dueOn) === '' || FieldInput::requiredDate($this->dueOn, new FieldError('dueOn', 'payables.bill.date_invalid')),
            fn () => FieldInput::requiredText($this->description, new FieldError('description', 'payables.bill.description_required')),
        ];
        $any = false;
        foreach ($this->lines as $index => $line) {
            if (trim($line['account']) === '' && trim($line['amount']) === '' && trim($line['description']) === '') {
                continue;
            }
            $any = true;
            $checks[] = fn () => trim($line['account']) !== '' || throw new FieldError("lines.{$index}.account", 'payables.bill.account_required');
            $checks[] = fn () => $this->money("lines.{$index}.amount");
        }
        if (! $any) {
            $checks[] = fn () => throw new FieldError('lines', 'payables.bill.no_lines');
        }

        return $this->checkAll($checks, self::FIELDS);
    }

    /** Saves the form (SaveBill); a refusal shows under its field, and the result is null. */
    private function saveBill(): ?Bill
    {
        if (! $this->typedWell()) {
            return null;
        }
        $bill = $this->handleFieldErrors(fn (): Bill => $this->saveTyped(), fields: self::FIELDS);
        if ($bill !== null) {
            $this->billId = $bill->id;
            $this->bill = $bill;
            $this->photo = null;
        }

        return $bill;
    }

    /**
     * The form saved as the page's bill (SaveBill), or a new one; a refusal is thrown (a number the supplier's bill
     * already has also notes that bill, to link it). A new bill's submit runs it inside its own transaction, so a
     * refused submit rolls the new bill back (live test M10); a photo stored meanwhile stays in the file store unused.
     */
    private function saveTyped(): Bill
    {
        $this->duplicateOf = '';
        try {
            return app(SaveBill::class)->handle(
                $this->current(),
                $this->supplier,
                $this->supplierBillNo,
                CarbonImmutable::parse(FieldInput::requiredDate($this->billDate, new FieldError('billDate', 'payables.bill.date_invalid'))),
                trim($this->dueOn) === '' ? null : CarbonImmutable::parse(FieldInput::requiredDate($this->dueOn, new FieldError('dueOn', 'payables.bill.date_invalid'))),
                $this->description,
                $this->linesTyped(),
                $this->photo,
            );
        } catch (DuplicateBillNumber $e) {
            $this->duplicateOf = $e->firstBillId;

            throw $e;
        }
    }

    /**
     * The lines as SaveBill takes them, leaving out a line left wholly blank. A missing account, or an amount that is
     * not one, is refused under its line.
     *
     * @return list<array{expense_account_id: string, description: string, amount: Money}>
     */
    private function linesTyped(): array
    {
        $typed = [];
        foreach ($this->lines as $index => $line) {
            if (trim($line['account']) === '' && trim($line['amount']) === '' && trim($line['description']) === '') {
                continue;
            }
            if (trim($line['account']) === '') {
                throw new FieldError("lines.{$index}.account", 'payables.bill.account_required');
            }
            $typed[] = [
                'expense_account_id' => $line['account'],
                'description' => $line['description'],
                'amount' => $this->money("lines.{$index}.amount"),
            ];
        }

        return $typed;
    }

    /**
     * The running total of the lines, read leniently (an amount not yet readable is left out), and whether one was left
     * out, which the total then says (live test M11).
     *
     * @return array{Money, bool}
     */
    private function total(): array
    {
        $total = Money::zero();
        $unreadable = false;
        foreach ($this->lines as $line) {
            try {
                $total = $total->plus(trim($line['amount']) === '' ? Money::zero() : Money::parse(trim($line['amount'])));
            } catch (InvalidAmount) {
                $unreadable = true;
            }
        }

        return [$total, $unreadable];
    }

    /** @return array{key: string, account: string, description: string, amount: string} */
    private static function blankLine(): array
    {
        return ['key' => (string) Str::uuid7(), 'account' => '', 'description' => '', 'amount' => ''];
    }
}
