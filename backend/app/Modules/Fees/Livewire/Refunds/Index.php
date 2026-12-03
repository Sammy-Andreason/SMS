<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Refunds;

use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\RefundStatus;
use App\Modules\Fees\Support\DepositAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/refunds` (design 7.1, C10b): the Refunds tab of Refunds and write-offs, the accountant's
 * (fees.refund.request; the route's, as for the setup lists, and each action's). A kit table of every refund of advance, newest first, paged: the student, the receipt it
 * is refunded from, the amount, the reason, who asked, its status, and once paid its voucher, day, method and
 * reference. Row actions: Mark paid on an approved refund, which opens this screen's own dialog for the method, the
 * account (those the method takes, as MarkRefundPaid does), the reference and the day (Platform\Ui\Forms\
 * AsksToConfirm: the kit's row-action dialog carries a reason only); and Void, with a reason, in the kit's dialog
 * (VoidRefund). Refunds are asked for on the student page, from a payment holding advance; the write-off requests
 * are the other tab (WriteOffs).
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission, WithDataTable;

    /** The Mark paid dialog: the method (a RefundMethod value), the account (an id among the method's), the reference and the day, as typed. */
    public string $payMethod = '';

    public string $payAccount = '';

    public string $payReference = '';

    public string $payOn = '';

    /** @return Builder<FeeRefund> */
    protected function query(): Builder
    {
        return FeeRefund::query()->with(['student', 'line.payment', 'maker']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('student', 'fees.refunds.student')->format(fn (FeeRefund $row): string => $row->student->fullName())
                ->link(fn (FeeRefund $row): string => route('fees.students.show', ['school' => $school, 'student' => $row->student_id])),
            Column::make('receipt', 'fees.refunds.receipt')->format(fn (FeeRefund $row): string => $row->line->payment->receipt_no),
            Column::make('amount', 'fees.refunds.amount')->format(fn (FeeRefund $row): string => $row->amount->format()),
            Column::make('reason', 'fees.refunds.reason'),
            Column::make('maker', 'fees.refunds.asked_by')->format(fn (FeeRefund $row): string => $row->maker->display_name),
            Column::make('status', 'fees.refunds.status_label')->format(fn (FeeRefund $row): string => (string) __('fees.refunds.status.'.$row->status->value))
                ->badge(fn (FeeRefund $row): string => match ($row->status) {
                    RefundStatus::Paid => 'good',
                    RefundStatus::Approved => 'warn',
                    RefundStatus::Submitted => 'mute',
                    RefundStatus::Rejected, RefundStatus::Void => 'bad',
                }),
            Column::make('paid', 'fees.refunds.paid')->format(fn (FeeRefund $row): string => $row->paid_on === null ? '' : (string) __('fees.refunds.paid_detail', [
                'voucher' => $row->voucher_no, 'day' => $row->paid_on->translatedFormat(Column::DATE_FORMAT),
                'method' => __('fees.refund.method.'.$row->method?->value), 'reference' => $row->reference ?? '',
            ])),
        ];
    }

    /**
     * Mark paid (an approved refund: this screen's dialog) and Void (one not yet void or rejected: the kit's, with a
     * reason), under the route's fees.refund.request; the Actions check again.
     *
     * @return list<RowAction>
     */
    protected function rowActions(): array
    {
        return [
            RowAction::make('mark_paid', 'fees.refunds.mark_paid')->permission(FeesPermission::REFUND_REQUEST)
                ->visible(fn (FeeRefund $row): bool => $row->status === RefundStatus::Approved)
                ->handle(fn (FeeRefund $row) => $this->ask('pay', $row->id)),
            RowAction::make('void', 'fees.refunds.void')->permission(FeesPermission::REFUND_REQUEST)
                ->visible(fn (FeeRefund $row): bool => in_array($row->status, RefundStatus::holding(), true))
                ->confirm('fees.refunds.void_confirm', reason: true)->tone('danger')->warning(fn (FeeRefund $row): string => (string) __('fees.refunds.void_warning'))
                ->handle(fn (FeeRefund $row, ?string $reason) => app(VoidRefund::class)->handle($row, (string) $reason)),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['id', 'desc'];
    }

    /** The Mark paid dialog opens on a transfer from the method's first account (render() picks it), today, with no reference. */
    protected function seedAsking(string $question): void
    {
        $this->payMethod = RefundMethod::BankTransfer->value;
        $this->payAccount = '';
        $this->payReference = '';
        $this->payOn = app(SchoolClock::class)->today()->toDateString();
    }

    /**
     * Marks the refund the dialog is open for paid (MarkRefundPaid). A refusal that is not one of the dialog's fields
     * (the refund voided or paid meanwhile, in another tab: review M1) closes the dialog and shows above the table.
     */
    public function confirmPay(): void
    {
        $this->requirePermission(FeesPermission::REFUND_REQUEST);
        $refundId = $this->asked('pay');
        if ($refundId === null) {
            return;
        }
        $refund = FeeRefund::query()->findOrFail($refundId);

        $paid = $this->attempt(function () use ($refund): void {
            $method = RefundMethod::tryFrom($this->payMethod) ?? throw new FieldError('method', 'fees.refund.method_invalid');
            if (! FieldInput::isDate($this->payOn)) {
                throw new FieldError('paid_on', 'fees.refund.paid_on_invalid');
            }
            app(MarkRefundPaid::class)->handle($refund, $method, $this->payAccount, $this->payReference, CarbonImmutable::parse($this->payOn));
        }, fields: ['method' => 'payMethod', 'paid_from_account_id' => 'payAccount', 'reference' => 'payReference', 'paid_on' => 'payOn']);

        if ($paid) {
            $this->stopAsking();
            session()->flash('status', __('fees.refunds.paid_now', ['voucher' => $refund->voucher_no, 'amount' => $refund->amount->format()]));
        } elseif ($this->refusedField === 'formError') {
            // Not one of the dialog's fields: shown where the kit table shows a row action's refusal, as the Action
            // worded it (its placeholders filled; C10b re-review N1), not its bare key.
            $this->stopAsking();
            $this->addError('rowAction', (string) $this->refusedMessage);
        }
    }

    public function render(): View
    {
        $asked = $this->asking === 'pay' ? FeeRefund::query()->with('student')->find($this->askingAbout) : null;
        $accounts = [];
        $method = RefundMethod::tryFrom($this->payMethod);
        if ($asked !== null && $method !== null) {
            // The accounts the method takes, read once a render; another method's account gives way to this one's first.
            $accounts = app(DepositAccounts::class)->forRefund($method);
            if (! isset($accounts[$this->payAccount])) {
                $this->payAccount = (string) array_key_first($accounts);
            }
        }

        return view('fees::livewire.refunds', [
            'tab' => 'refunds',
            'table' => $this->table(),
            'asked' => $asked === null ? null : ['amount' => $asked->amount->format(), 'student' => $asked->student->fullName()],
            'methodOptions' => Options::fromEnum(RefundMethod::class, 'fees.refund.method.'),
            'accountOptions' => $accounts,
            'needsReference' => $method?->needsReference() ?? true,
        ])->title(__('fees.refunds.title'));
    }
}
