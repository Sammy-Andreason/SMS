<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\Payments;

use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\PayMethod;
use App\Modules\Payables\Queries\SupplierOptions;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/payables/payments` (design 7.2; plan E3): the payments to suppliers, newest paid date first, with the voucher
 * number (opening the payment's page), the supplier, the method and reference, the account it left, the tax deducted,
 * the amount, and whether it was voided; filtered by supplier, method and standing or voided, searched by voucher number
 * or reference. Pay bills opens the pay screen. payables.bill.pay: the accountant's.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @var array<string, string>|null this request's money accounts, by id */
    private ?array $accounts = null;

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::BILL_PAY);
    }

    /** @return Builder<BillPayment> */
    protected function query(): Builder
    {
        return BillPayment::query()->with('supplier');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('voucher_no', 'payables.payment.voucher_no')->sortable()->searchable('reference')
                ->link(fn (BillPayment $row): string => route('payables.payments.show', ['school' => $school, 'payment' => $row])),
            Column::date('paid_on', 'payables.payment.paid_on')->sortable(),
            Column::make('supplier_id', 'payables.bill.supplier')->format(fn (BillPayment $row): string => $row->supplier->name),
            Column::make('method', 'payables.payment.method')->format(fn (BillPayment $row): string => (string) __('payables.payment.method.'.$row->method->value)),
            Column::make('reference', 'payables.payment.reference')->format(fn (BillPayment $row): string => $row->reference ?? ''),
            Column::make('paid_from_account_id', 'payables.payment.paid_from')->format(fn (BillPayment $row): string => ($this->accounts ??= app(PaymentAccounts::class)->all())[$row->paid_from_account_id] ?? ''),
            Column::make('withheld_amount', 'payables.payment.withheld')->format(fn (BillPayment $row): string => $row->withheld_amount->isPositive() ? $row->withheld_amount->format() : ''),
            Column::make('amount', 'payables.payment.amount')->format(fn (BillPayment $row): string => $row->amount->format()),
            Column::make('voided_at', 'payables.payment.state')
                ->format(fn (BillPayment $row): string => (string) __($row->voided_at === null ? 'payables.payment.state.standing' : 'payables.payment.state.voided'))
                ->badge(fn (BillPayment $row): string => $row->voided_at === null ? 'good' : 'mute'),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['paid_on', 'desc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        $methods = [];
        foreach (PayMethod::cases() as $method) {
            $methods[$method->value] = 'payables.payment.method.'.$method->value;
        }

        return [
            SelectFilter::make('supplier', 'payables.bill.supplier', fn (): array => app(SupplierOptions::class)->all(), fn (Builder $query, string $value) => $query->where('supplier_id', $value))->literalLabels(),
            SelectFilter::make('method', 'payables.payment.method', fn (): array => $methods, fn (Builder $query, string $value) => $query->where('method', $value)),
            SelectFilter::make('state', 'payables.payment.state', fn (): array => ['standing' => 'payables.payment.state.standing', 'voided' => 'payables.payment.state.voided'],
                fn (Builder $query, string $value) => $value === 'voided' ? $query->whereNotNull('voided_at') : $query->whereNull('voided_at')),
        ];
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::BILL_PAY);

        return view('ui::livewire.table-screen', [
            'eyebrow' => 'payables.eyebrow',
            'title' => 'payables.payments.title',
            'subtitle' => 'payables.payments.intro',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(PayablesPermission::BILL_PAY, 'payables.pay'),
            'addLabel' => 'payables.pay.title',
        ])->title(__('payables.payments.title'));
    }
}
