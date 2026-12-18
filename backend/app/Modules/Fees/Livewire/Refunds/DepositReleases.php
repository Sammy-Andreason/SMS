<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\Refunds;

use App\Modules\Fees\Actions\MarkDepositReleasePaid;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\RefundMethod;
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
 * The releases of security deposits (pilot plan B2.6), on two routes (ruling R132): `/fees/refunds/deposits`, the
 * Deposit releases tab of Refunds and write-offs, the accountant's (fees.deposit.record), and
 * `/fees/approvals/deposits/all`, the principal's (fees.deposit.approve), so a release paid or decided on an earlier day
 * can be voided by its approver (VoidDepositRelease, D20, ruling C-8). A kit table of every release, newest first: the
 * student, the three parts, the reason, who asked, its status, and once paid its RF- number, day, method and reference.
 *
 * Row actions, each under the permission its Action checks, and shown only where the Action would let the user through:
 * - Mark paid (fees.deposit.record) on an approved release with a refund part: this screen's dialog for the method, the
 *   account the method takes, the reference and the day (MarkDepositReleasePaid), as on the fee refunds tab;
 * - Void (fees.deposit.record) where VoidDepositRelease::allows() says so: a waiting release, or one decided or paid
 *   today;
 * - Void (fees.deposit.approve) on a decided or paid release, where VoidDepositRelease::allows() says so, for one who
 *   holds no fees.deposit.record (else the first Void is theirs): the principal's, after the day.
 * Each Void asks for a reason in the kit's dialog. The Actions check everything again.
 */
#[Layout('ui::layouts.school')]
class DepositReleases extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission, WithDataTable;

    /** The Mark paid dialog: the method (a RefundMethod value), the account (an id among the method's), the reference and the day, as typed. */
    public string $payMethod = '';

    public string $payAccount = '';

    public string $payReference = '';

    public string $payOn = '';

    /** @return Builder<FeeDepositRelease> */
    protected function query(): Builder
    {
        return FeeDepositRelease::query()->with(['student', 'maker']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $student = Column::make('student', 'fees.refunds.student')->format(fn (FeeDepositRelease $row): string => $row->student->fullName());

        return [
            $this->may(FeesPermission::STATUS_VIEW) ? $student->link(fn (FeeDepositRelease $row): string => route('fees.students.show', ['school' => $school, 'student' => $row->student_id])) : $student,
            Column::make('refund_amount', 'fees.refunds.deposit.refund')->format(fn (FeeDepositRelease $row): string => $row->refund_amount->format()),
            Column::make('damages_amount', 'fees.refunds.deposit.damages')->format(fn (FeeDepositRelease $row): string => $row->damages_amount->format()),
            Column::make('fees_amount', 'fees.refunds.deposit.fees')->format(fn (FeeDepositRelease $row): string => $row->fees_amount->format()),
            Column::make('reason', 'fees.refunds.reason'),
            Column::make('maker', 'fees.refunds.asked_by')->format(fn (FeeDepositRelease $row): string => $row->maker->display_name),
            Column::make('status', 'fees.refunds.status_label')->format(fn (FeeDepositRelease $row): string => (string) __('fees.student.deposits.release_status.'.$row->status->value))
                ->badge(fn (FeeDepositRelease $row): string => match ($row->status) {
                    DepositReleaseStatus::Paid => 'good',
                    DepositReleaseStatus::Approved => 'warn',
                    DepositReleaseStatus::Requested => 'mute',
                    DepositReleaseStatus::Rejected, DepositReleaseStatus::Void => 'bad',
                }),
            // Why the principal rejected it (final review A, N4): the request's own reason is the column above.
            Column::make('decision_reason', 'fees.refunds.rejected_because')->format(fn (FeeDepositRelease $row): string => $row->status === DepositReleaseStatus::Rejected ? (string) $row->decision_reason : ''),
            Column::make('paid', 'fees.refunds.paid')->format(fn (FeeDepositRelease $row): string => $row->paid_on === null ? '' : (string) __('fees.refunds.paid_detail', [
                'voucher' => $row->refund_no, 'day' => $row->paid_on->translatedFormat(Column::DATE_FORMAT),
                'method' => __('fees.refund.method.'.$row->method?->value), 'reference' => $row->reference ?? '',
            ])),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        $allows = fn (FeeDepositRelease $row): bool => app(VoidDepositRelease::class)->allows($row);
        $void = fn (FeeDepositRelease $row, ?string $reason) => app(VoidDepositRelease::class)->handle($row, (string) $reason);

        return [
            RowAction::make('mark_release_paid', 'fees.refunds.mark_paid')->permission(FeesPermission::DEPOSIT_RECORD)
                ->visible(fn (FeeDepositRelease $row): bool => $row->status === DepositReleaseStatus::Approved && $row->refund_amount->isPositive())
                ->handle(fn (FeeDepositRelease $row) => $this->ask('pay', $row->id)),
            RowAction::make('void_release', 'fees.refunds.void')->permission(FeesPermission::DEPOSIT_RECORD)
                ->visible(fn (FeeDepositRelease $row): bool => in_array($row->status, DepositReleaseStatus::holding(), true))->offeredWhen($allows)
                ->confirm('fees.refunds.deposit.void_confirm', reason: true)->tone('danger')->warning(fn (FeeDepositRelease $row): string => (string) __('fees.refunds.deposit.void_warning'))
                ->handle($void),
            RowAction::make('void_paid_release', 'fees.refunds.void')->permission(FeesPermission::DEPOSIT_APPROVE)
                ->visible(fn (FeeDepositRelease $row): bool => in_array($row->status, DepositReleaseStatus::posted(), true))
                ->offeredWhen(fn (FeeDepositRelease $row): bool => ! $this->may(FeesPermission::DEPOSIT_RECORD) && $allows($row))
                ->confirm('fees.refunds.deposit.void_confirm', reason: true)->tone('danger')->warning(fn (FeeDepositRelease $row): string => (string) __('fees.refunds.deposit.void_warning'))
                ->handle($void),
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
     * Marks the refund part of the release the dialog is open for paid (MarkDepositReleasePaid). A refusal that is not
     * one of the dialog's fields (the release voided or paid meanwhile) closes the dialog and shows above the table.
     */
    public function confirmPay(): void
    {
        $this->requirePermission(FeesPermission::DEPOSIT_RECORD);
        $releaseId = $this->asked('pay');
        if ($releaseId === null) {
            return;
        }
        $release = FeeDepositRelease::query()->findOrFail($releaseId);

        $paid = $this->attempt(function () use ($release): void {
            $method = RefundMethod::tryFrom($this->payMethod) ?? throw new FieldError('method', 'fees.refund.method_invalid');
            if (! FieldInput::isDate($this->payOn)) {
                throw new FieldError('paid_on', 'fees.refund.paid_on_invalid');
            }
            app(MarkDepositReleasePaid::class)->handle($release, $method, $this->payAccount, $this->payReference, CarbonImmutable::parse($this->payOn));
        }, fields: ['method' => 'payMethod', 'paid_from_account_id' => 'payAccount', 'reference' => 'payReference', 'paid_on' => 'payOn']);

        if ($paid) {
            $this->stopAsking();
            session()->flash('status', __('fees.refunds.deposit.paid_now', ['voucher' => $release->refund_no, 'amount' => $release->refund_amount->format()]));
        } elseif ($this->refusedField === 'formError') {
            $this->stopAsking();
            $this->addError('rowAction', (string) $this->refusedMessage);
        }
    }

    public function render(): View
    {
        $asked = $this->asking === 'pay' ? FeeDepositRelease::query()->with('student')->find($this->askingAbout) : null;
        $accounts = [];
        $method = RefundMethod::tryFrom($this->payMethod);
        if ($asked !== null && $method !== null) {
            $accounts = app(DepositAccounts::class)->forRefund($method);
            if (! isset($accounts[$this->payAccount])) {
                $this->payAccount = (string) array_key_first($accounts);
            }
        }

        return view('fees::livewire.deposit-releases', [
            'table' => $this->table(),
            // The refunds tabs for one who may open them (the accountant); the principal's route has none.
            'tabs' => $this->may(FeesPermission::REFUND_REQUEST) && $this->may(FeesPermission::DEPOSIT_RECORD),
            'asked' => $asked === null ? null : ['amount' => $asked->refund_amount->format(), 'student' => $asked->student->fullName()],
            'methodOptions' => Options::fromEnum(RefundMethod::class, 'fees.refund.method.'),
            'accountOptions' => $accounts,
            'needsReference' => $method?->needsReference() ?? true,
        ])->title(__('fees.refunds.deposits'));
    }
}
