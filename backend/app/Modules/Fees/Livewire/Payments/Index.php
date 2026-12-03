<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Payments;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\PaymentSearch;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Fees\Support\ReceiptLinks;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\Models\User;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/payments` (design 7.1): every payment, newest bank date first, with its students, method, journal number,
 * the account it was paid into, its amount and who recorded it; filtered by the bank's date (from, to), method,
 * deposit account and clerk; searched by receipt number, journal number or student (Queries\PaymentSearch). A voided
 * payment is struck through. Each receipt number opens the receipt. fees.status.view.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** The first bank date shown, Y-m-d; anything else filters nothing. */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** @var array<string, string>|null this request's money accounts, by id */
    private ?array $accounts = null;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::STATUS_VIEW);
    }

    /** @return Builder<FeePayment> */
    protected function query(): Builder
    {
        $query = FeePayment::query()->with(['lines.student', 'recordedBy']);
        PaymentSearch::apply($query, $this->search);
        if (FieldInput::isDate($this->from)) {
            $query->where('received_on', '>=', $this->from);
        }
        if (FieldInput::isDate($this->to)) {
            $query->where('received_on', '<=', $this->to);
        }

        return $query;
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('receipt_no', 'fees.payments.receipt_no')->sortable()->link(ReceiptLinks::page(...)),
            Column::date('received_on', 'fees.payments.received_on')->sortable(),
            Column::make('students', 'fees.payments.students')
                ->format(fn (FeePayment $row): string => $row->lines->sortBy('id')->map(fn (FeePaymentLine $line): string => $line->student->fullName())->implode(', ')),
            Column::make('method', 'fees.payments.method')->format(fn (FeePayment $row): string => (string) __('fees.payment.method.'.$row->method->value)),
            Column::make('bank_ref', 'fees.payments.reference'),
            Column::make('deposit_account_id', 'fees.payments.account')->format(fn (FeePayment $row): string => $this->accounts()[(string) $row->deposit_account_id] ?? ''),
            Column::make('amount', 'fees.payments.amount')->format(fn (FeePayment $row): string => $row->amount->format()),
            Column::make('recorded_by_user_id', 'fees.payments.clerk')->format(fn (FeePayment $row): string => $row->recordedBy->display_name),
            Column::make('voided_at', 'fees.payments.status')
                ->format(fn (FeePayment $row): string => (string) __($row->voided_at === null ? 'fees.payments.standing' : 'fees.payments.voided'))
                ->badge(fn (FeePayment $row): string => $row->voided_at === null ? 'good' : 'mute'),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['received_on', 'desc'];
    }

    protected function rowClass(Model $row): ?string
    {
        return $row instanceof FeePayment && $row->voided_at !== null ? 'line-through text-muted' : null;
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make('method', 'fees.payments.method', fn (): array => PaymentMethod::options(), fn (Builder $query, string $value) => $query->where('method', $value))->literalLabels(),
            SelectFilter::make('account', 'fees.payments.account', fn (): array => $this->accounts(), fn (Builder $query, string $value) => $query->where('deposit_account_id', $value))->literalLabels(),
            SelectFilter::make('clerk', 'fees.payments.clerk', fn (): array => self::clerks(), fn (Builder $query, string $value) => $query->where('recorded_by_user_id', $value))->literalLabels(),
        ];
    }

    public function render(): View
    {
        return view('fees::livewire.payments.index', [
            'table' => $this->table(),
            'recordUrl' => $this->addUrlFor(FeesPermission::PAYMENT_RECORD, 'fees.payments.record'),
        ])->title(__('fees.payments.title'));
    }

    /** @return array<string, string> every money account of the school, by id */
    private function accounts(): array
    {
        return $this->accounts ??= app(DepositAccounts::class)->all();
    }

    /** @return array<string, string> who has recorded a payment here, by user id, by name */
    private static function clerks(): array
    {
        return User::query()->whereIn('id', FeePayment::query()->select('recorded_by_user_id'))->orderBy('display_name')->get(['id', 'display_name'])
            ->mapWithKeys(fn (User $user): array => [(string) $user->id => $user->display_name])->all();
    }
}
